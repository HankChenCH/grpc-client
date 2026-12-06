---
id: 20261206-5f53
created: 2026-12-06
---
# gRPC 协议与其他语言实现参考调研：大消息收发与 keepalive 探活参照

> 谱系：need 20261206-bedf 定稿前补充调研（用户拍板 2026-12-06），姊妹报告 need20261206-bedf-20261206-00ff（大消息空白根因）。检索日期 2026-12-06。
> 核验记录：支撑映射的关键结论已由主会话经 raw.githubusercontent.com 抽验原文——grpc-go defaults.go 默认值、keepalive.go 钳制与 PermitWithoutStream、C-core grpc_types.h 消息上限、connection-backoff.md 参数、A8 提案倍增条款、keepalive.md 默认表与 too_many_pings 说明，均与代理带回一致。

## 调研问题与用途

- **RQ-2a/2b/2c 要回答什么**：gRPC over HTTP/2 对大消息收发的规范要求（LPM 分帧、流控义务、消息大小定位）；grpc-go / grpc-java / grpc-python(C-core) 的大消息收发处理（帧解析模型、流控窗口管理、默认消息上限与超限行为）；三者 keepalive 探活参数模型与假死检测/自动重连机制。
- **为什么重要**：堵着 FR-4 修复路径形态与 FR-2 探活机制的 spec 实现决策；回馈上游 PR 需与其他官方实现对齐的证据。
- **影响**：need 20261206-bedf 的 FR-4、FR-2 参照；不改 need 的 FR/场景，只作实现参照。

## 结论速览

1. **事实**：gRPC 规范明确"DATA 帧边界与 Length-Prefixed-Message 边界无关联，实现不得假设对齐"——接收端必须跨帧累积缓冲按消息边界解析。（来源 1）
2. **事实**：流控完全由 HTTP/2 承载（gRPC 规范无流控条款）；初始窗口 65535；"何时发 WINDOW_UPDATE"是实现自由度，但接收方不发则对端停发、吞吐被限制在窗口大小。（来源 1、2、3）
3. **事实**：规范不限制消息总大小；4MB 是各实现的默认选择（C-core `GRPC_DEFAULT_MAX_RECV_MESSAGE_LENGTH = 4MB`、发送 -1 不限），超限统一返回 RESOURCE_EXHAUSTED。（来源 1、4、5、6、7）
4. **事实**：三大官方实现的大消息保障 = **跨帧累积 + 长度前置解析**：grpc-go parser 循环读满消息体；grpc-java MessageDeframer 状态机跨帧攒字节；C-core deframer 攒不够即 Pending 挂起。流控回补策略：grpc-go 消费满 1/4 窗口批量回补 + BDP 估计自动扩窗；grpc-java 委托 Netty（默认窗口 1MB、消费过半回补）。（来源 5、6、7、8、9、10）
5. **事实**：三大官方客户端 keepalive **默认全部禁用**（grpc-go `infinity`、grpc-java `Long.MAX_VALUE`、C-core `INT_MAX`）；Timeout 一致默认 20s；Time 下限钳 10s；`PermitWithoutStream` 默认 false。服务器默认 2h。（来源 11、12、13、14）
6. **事实**：假死检测语义 = "以最近一次读活动计时发 PING，超时未 ACK 立即断开连接、在途调用统一 UNAVAILABLE"；配套指数退避重连（INITIAL_BACKOFF=1s、MULTIPLIER=1.6、MAX_BACKOFF=120s、JITTER=0.2、MIN_CONNECT_TIMEOUT=20s）；被服务端 too_many_pings 掐断后把 KEEPALIVE_TIME 翻倍用于新连接（A8 提案增值惩罚）。（来源 15、16、17、18、19）
7. **判断**：本库 FR-2/FR-4 修复的官方对齐参照齐备——FR-4 = 跨帧累积解析 + 窗口回补（1/4 阈值或 0.5 比例）+ 超限 RESOURCE_EXHAUSTED 预检；FR-2 = PING 超时即断 + backoff 重连 + too_many_pings 惩罚。**注意张力**：官方生态 keepalive 默认禁用，本 need D1 拍板"默认开启"是有意分歧，回馈上游评审时需主动论证（见映射要点）。

## RQ-2a 协议规范

**事实**（来源 1，`doc/PROTOCOL-HTTP2.md`，master 实测位于 doc/ 目录）：

> "The repeated sequence of **Length-Prefixed-Message** items is delivered in DATA frames … DATA frame boundaries have no relation to **Length-Prefixed-Message** boundaries and implementations should make no assumptions about their alignment."

LPM 结构 = Compressed-Flag(1B) + Message-Length(4B big-endian) + Message；EOS 由最后 DATA 帧的 END_STREAM 表示。规范无流控章节、无消息总大小条款（仅头 8 KiB 建议上限）。

**事实**（来源 2，RFC 7540；来源 3，RFC 9113 同文）：初始流控窗口 65,535 octets（新流与连接级同）；发送方 MUST NOT 超窗口发送；接收方消费数据后应发 WINDOW_UPDATE（流级与连接级分别发）；何时发/发多少是实现自由度；窗口上限 2^31-1。RFC 9113 补充："Sending timely WINDOW_UPDATE frames can improve performance"，不回补则吞吐受限于窗口。

**判断**：规范把"窗口回补策略"留白给实现——官方实现的共同答案是"按窗口比例批量回补（1/4 或 1/2）+ 动态扩窗"。这解释了报告 00ff 的机制：Swoole 旧默认初始窗口 (1<<31)-1 使"等待回补"失真（窗口值异常大），服务端按 64K 停发。

## RQ-2b 各语言实现（大消息收发）

**grpc-go**（来源 5、6）：
- 事实：消息重组在 `rpc_util.go` `parser.recvMsg`——先读 5B 头取长度，再**循环读满整个消息体**；帧层 `http2_client.go` 只投递字节，消息边界由应用层 parser 维护。
- 事实：默认 `defaultClientMaxReceiveMessageSize = 4MB`（clientconn.go），发送 `MaxInt32`；超限 `codes.ResourceExhausted`："grpc: received message larger than max (%d vs. %d)"。
- 事实：流控（`flowcontrol.go`，master 无 `trickFlowControl`）：连接级 `trInFlow.onData` 与流级 `inFlow.onRead` 均攒到 **limit/4** 才发 WINDOW_UPDATE；`maybeAdjust` 消息超窗口时按整条消息扩窗；`bdp_estimator.go` 以专用 PING 估带宽时延积并经 `updateFlowControl` 主动扩窗 + 发 SETTINGS_INITIAL_WINDOW_SIZE。
- 事实：默认窗口 65535（`defaults.go` `defaultWindowSize`，主会话抽验一致）。

**grpc-java**（来源 7、8、9）：
- 事实：`MessageDeframer` 状态机（HEADER/BODY）把每帧字节 append 进缓冲，跨帧读满 requiredLength 才继续；Compressed-Flag 非 0/1 报 INTERNAL "gRPC frame header malformed"。
- 事实：默认 `DEFAULT_MAX_MESSAGE_SIZE = 4MB`（GrpcUtil.java）；超限 `Status.RESOURCE_EXHAUSTED` "gRPC message exceeds maximum size %d: %d"。
- 事实：流控委托 Netty `DefaultHttp2LocalFlowController`（auto-refill，`DEFAULT_WINDOW_UPDATE_RATIO = 0.5f` 消费过半即回补）；grpc-java 默认流控窗口 **1MB**（`NettyChannelBuilder.DEFAULT_FLOW_CONTROL_WINDOW = 1024*1024`，远大于 HTTP/2 初始 64KB）。

**grpc-python / C-core**（来源 4、10）：
- 事实：Python 无独立实现，用 C-core。`frame_data.cc` `grpc_deframe_unprocessed_incoming_frames` 从跨帧累积的 `frame_storage` 读 5B 头、按 big-endian 取长度，**消息体攒不够返回 Pending 挂起等后续 DATA 帧**。
- 事实：`GRPC_DEFAULT_MAX_RECV_MESSAGE_LENGTH (4 * 1024 * 1024)`、发送 -1（grpc_types.h，主会话抽验一致）；经 `grpc.max_receive_message_length` channel arg 可配（负数不限）。超限两处均 RESOURCE_EXHAUSTED：deframer 内 fail-fast（读到 4B 长度即判）与压缩过滤器。

**判断**：跨帧累积 + 长度前置校验是三家共同形态；超限 fail-fast 都发生在读满消息体之前。FR-4 的库内修复（尤其 streaming pipeline 路径合并）可直接对标 MessageDeframer/parser 形态。

## RQ-2c keepalive 探活与自动重连

**参数模型**（来源 11、12、13、14）：
- 事实（grpc-go `keepalive.go`，抽验一致）：`Time`（无活动多久发 PING；**<10s 钳到 10s**；服务端因 enforcement 掐断后自动加倍）、`Timeout`（PING 后等 ACK 超时即断连接，**默认 20s**）、`PermitWithoutStream`（无活跃流是否仍探活，**默认 false**）。
- 事实：三家客户端默认值一致为**禁用**——grpc-go `defaultClientKeepaliveTime = infinity`（defaults.go 抽验）、grpc-java `KEEPALIVE_TIME_NANOS_DISABLED = Long.MAX_VALUE`、C-core `g_default_client_keepalive_time = Infinity`；官方默认表 keepalive.md：客户端 `GRPC_ARG_KEEPALIVE_TIME_MS = INT_MAX (disabled)`、服务端 7200000 (2h)。
- 事实：服务端防护参数：`GRPC_ARG_HTTP2_MIN_RECV_PING_INTERVAL_WITHOUT_DATA_MS = 300000 (5min)`、`GRPC_ARG_HTTP2_MAX_PING_STRIKES = 2`；客户端 ping 过频被 GOAWAY(too_many_pings) 掐断。

**惩罚与假死语义**（来源 15、16、17、18、19）：
- 事实（A8 提案，抽验一致）：收到 ENHANCE_YOUR_CALM + "too_many_pings" → 默认级日志 + **新连接 KEEPALIVE_TIME 加倍**；grpc-go `clientconn.go adjustParams` 落地 `2 * Time`。
- 事实：PING 超时 ⇒ 断开——协议规范："An expired client initiated PING will cause all calls to be closed with an UNAVAILABLE status"；grpc-go keepalive() 协程 `connectionErrorf → t.Close`；grpc-java KeepAliveManager 状态机 IDLE→PING_SCHEDULED→PING_SENT→DISCONNECTED，`onPingTimeout` → `shutdownNow(UNAVAILABLE "Keepalive failed. The connection is likely gone")`；C-core `close_transport_locked(UnavailableError("keepalive timeout"))`。任何读数据/ACK 即取消 watchdog。
- 事实（backoff，`doc/connection-backoff.md`，抽验存在）：标准重连退避 = INITIAL_BACKOFF 1s、MULTIPLIER 1.6、MAX_BACKOFF 120s、JITTER 0.2、MIN_CONNECT_TIMEOUT 20s；grpc-go `backoff.DefaultConfig` 同值；收到 SETTINGS 帧重置退避。
- 事实（A8 可选优化）："when keepalive timeout is exceeded, don't kill the connection. Instead, start a new connection…"——先建新连接再弃旧连接。

**判断**：官方模式 = "keepalive（读活动计时 + PING 超时即断、在途调用 UNAVAILABLE）+ 指数退避自动重连"成对出现；与 need FR-2/FR-3/FR-6 的语义（探活重建、限时明确错误、旧流报错新流可用）逐条对得上。

## 对本项目的映射要点

- **FR-4 修复参照（回答了 00ff 的修复路径选项）**：路径 A（PHP 层合并）对标 grpc-java MessageDeframer / grpc-go parser / C-core deframer 的"跨帧累积 + 消息边界解析"形态；路径 C（超限预检）对标三家的 4MB 默认 + RESOURCE_EXHAUSTED + 读满前 fail-fast；窗口回补参照 grpc-go 1/4 阈值或 Netty 0.5 比例。生产 Swoole 已含 #5005 修复（默认窗口 65535）→ 版本要求声明为主（need 已拍板），无需库内再下发窗口配置。
- **FR-2/FR-3/FR-6 探活参照**：PING 超时即断（在途调用 UNAVAILABLE）= FR-3"限时明确错误"的官方语义；backoff 参数组（1s/1.6/120s/0.2/20s）= 自动重建节奏参照；too_many_pings 增值惩罚 = 默认开启探活后的必备自保护（防止本库探活频率触发服务端 GOAWAY 反复掐连接）。
- **D1 张力（事实呈报，不改拍板）**：三大官方客户端 keepalive 默认全部禁用、PermitWithoutStream 默认 false；本 need D1 拍板"探活默认开启"是有意分歧——理由（调用方零改动）成立，但回馈上游评审时这是预期质疑点，spec 需给出论证（默认值选型、钳制下限 10s、惩罚机制配套）。
- **否掉/修正**：无新增否决；修正一个检索假设——grpc-go master 无 `trickFlowControl`（现行 1/4 阈值 + BDP）。
- **遗留**：无。两份报告（00ff + 本报告）已覆盖 FR-4 与 FR-2 的实现参照需求。

## 来源清单（检索日期 2026-12-06）

1. gRPC over HTTP/2 协议规范（master，doc/ 目录）：<https://github.com/grpc/grpc/blob/master/doc/PROTOCOL-HTTP2.md>
2. RFC 7540（HTTP/2，流控条款）：<https://www.rfc-editor.org/rfc/rfc7540.txt>
3. RFC 9113（HTTP/2 现行标准）：<https://www.rfc-editor.org/rfc/rfc9113.txt>
4. C-core 消息大小默认值 `include/grpc/impl/grpc_types.h`：<https://github.com/grpc/grpc/blob/master/include/grpc/impl/grpc_types.h>（抽验一致）
5. grpc-go `rpc_util.go`（parser/recvMsg、超限错误）：<https://github.com/grpc/grpc-go/blob/master/rpc_util.go>；`clientconn.go`（默认 4MB、adjustParams）：<https://github.com/grpc/grpc-go/blob/master/clientconn.go>
6. grpc-go `internal/transport/`：`defaults.go`（抽验一致）、`flowcontrol.go`、`bdp_estimator.go`、`http2_client.go`（handleData/keepalive）：<https://github.com/grpc/grpc-go/blob/master/internal/transport/>
7. grpc-java `core/src/main/java/io/grpc/internal/MessageDeframer.java`：<https://github.com/grpc/grpc-java/blob/master/core/src/main/java/io/grpc/internal/MessageDeframer.java>
8. grpc-java `GrpcUtil.java`（默认值/超限）：<https://github.com/grpc/grpc-java/blob/master/core/src/main/java/io/grpc/internal/GrpcUtil.java>
9. grpc-java `NettyChannelBuilder.java`（1MB 窗口）：<https://github.com/grpc/grpc-java/blob/master/netty/src/main/java/io/grpc/netty/NettyChannelBuilder.java>；Netty `DefaultHttp2LocalFlowController.java`（0.5 ratio）：<https://github.com/netty/netty/blob/4.1/codec-http2/src/main/java/io/netty/handler/codec/http2/DefaultHttp2LocalFlowController.java>
10. C-core `frame_data.cc`（deframer Pending）：<https://github.com/grpc/grpc/blob/master/src/core/ext/transport/chttp2/transport/frame_data.cc>；`compression_filter.cc`（RESOURCE_EXHAUSTED）：<https://github.com/grpc/grpc/blob/master/src/core/ext/filters/http/message_compress/compression_filter.cc>
11. grpc-go `keepalive/keepalive.go`（抽验一致）：<https://github.com/grpc/grpc-go/blob/master/keepalive/keepalive.go>
12. grpc-java `KeepAliveManager.java`（钳制/状态机）：<https://github.com/grpc/grpc-java/blob/master/core/src/main/java/io/grpc/internal/KeepAliveManager.java>
13. C-core `chttp2_transport.cc`（keepalive 默认/超时断开）：<https://github.com/grpc/grpc/blob/master/src/core/ext/transport/chttp2/transport/chttp2_transport.cc>
14. keepalive 官方文档（默认表/too_many_pings，抽验一致）：<https://github.com/grpc/grpc/blob/master/doc/keepalive.md>
15. A8 提案（倍增惩罚，抽验一致）：<https://github.com/grpc/proposal/blob/master/A8-client-side-keepalive.md>
16. 连接退避官方算法（抽验一致）：<https://github.com/grpc/grpc/blob/master/doc/connection-backoff.md>
17. grpc-go `backoff/backoff.go`：<https://github.com/grpc/grpc-go/blob/master/backoff/backoff.go>
18. grpc-java `NettyClientHandler.java`（too_many_pings 识别）：<https://github.com/grpc/grpc-java/blob/master/netty/src/main/java/io/grpc/netty/NettyClientHandler.java>
19. grpc-java `ClientKeepAlivePinger`（onPingTimeout → UNAVAILABLE）：见 grpc-java core 源码树 `io/grpc/internal/`

检索方法说明：全部结论来自当日 raw.githubusercontent.com / rfc-editor.org 原文抓取与本地核对；代理实测修正了三处检索假设（PROTOCOL-HTTP2.md 位置、无 trickFlowControl、compression_filter.cc 改名），报告按 master 实测为准——实现时请复核当时的 master 状态（快照意识）。
