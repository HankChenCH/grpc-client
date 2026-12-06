---
id: 20261206-00ff
created: 2026-12-06
---
# gRPC 大消息空白响应根因调研：>16KB 消息空白机制与修复路径

> 谱系：need 20261206-bedf 开放问题 Q-1 的就地联动调研。检索日期 2026-12-06。
> 核验记录：支撑 FR-4 的关键结论（#4998 作者结论原文、PR #5005 合并状态、swoole 文档 read() 语义、master swoole_config.h 常量、hyperf #7721/#7722 状态）已由主会话经 GitHub API 与 raw.githubusercontent.com 逐条回原文核验，与本报告一致。

## 调研问题与用途

- **RQ-1 要回答什么**：在 Swoole + hyperf/grpc-client 3.2 栈上，单消息 >16KB（约 >100 条 repeated 字段）的 gRPC 调用，请求与响应双向是否都触发空白响应？确切阈值/边界？根因在哪一层（本库 PHP 层 vs Swoole 扩展层）？可行修复路径有哪些？
- **为什么重要**：堵着 FR-4 的范围划定与轮次划分——若根因在扩展层且不可库内修，FR-4 范围需调整。
- **影响**：need 20261206-bedf 的 FR-4、假设 A-1、round 1 靶心。

## 结论速览

1. **事实**：非 pipeline 路径（unary，`usePipelineRead=false`）下，Swoole 在 C 层把同一 stream 的全部 DATA 帧聚合到 END_STREAM 才返回一个完整 Response——"本库只 pop 首帧导致 unary 空白"的机制**不成立**。（来源 1、2）
2. **判断（一手证据链背书）**：unary 空白最可能机制是 HTTP/2 流控窗口协商缺陷——Swoole 4.8.13 时代默认初始窗口为 `(1<<31)-1`，grpc 系服务端只接受 ≤64K 窗口，服务端发满 64K 后停发 → 客户端等不到 END_STREAM → `recv()` 阻塞 → Channel pop 超时返回 false → `UnaryCall` 报 `GRPC_ERROR_NO_RESPONSE`（"No response"，呈现为空白）。官方作者 matyhtf 在 swoole-src #4998 给出该根因结论，PR #5005 已把默认初始窗口改为 65535（4.8.13 之后合入）。（来源 3、4、5）
3. **事实**：请求方向 `send()` 按 `local_settings.max_frame_size`（16384，协议下限）自动分帧，无请求体大小上限检查，源码无截断逻辑；未找到发送侧截断的一手 issue。（来源 2、5）
4. **事实**：pipeline 路径（streaming，`usePipelineRead=true`）每帧返回一个 Response；hyperf `StreamingCall::recv()`（本地 src/StreamingCall.php:118-140）单次 pop、不循环合并 pipeline 帧——大流式消息存在按帧部分解析的问题。hyperf #7721 报告同一族缺陷（Length-Prefixed-Message 边界未显式拆解），修复 PR #7722 尚未合并。（来源 6、7、8）
5. **修复路径（各有官方背书或一手证据）**：① PHP 层循环合并 pipeline 帧（#4998 官方样板、hyperf #7722 样式）；② 窗口配置 `Coroutine::set(['http2_init_window_size' => 64*1024])`（#4998 作者建议）或声明依赖 swoole ≥ #5005 修复版本（默认窗口已是 65535）；③ 对 Length-Prefixed-Message 长度做预检并显式报错（规范合规的实现选择，阈值需自定）。（来源 3、4、7、9、10）

## Swoole recv()/read() 帧聚合语义

**事实**（官方文档，来源 1）：`read()` 一节原文——"和`recv()`基本一致, 区别在于对于`pipeline`类型的响应, `read`可以分多次读取……而`recv`总是将所有帧拼接成一个完整响应后才会返回。"

**事实**（源码 swoole_http2_client_coro.cc，来源 2）：DATA 帧分支 `stream->buffer->append(...)` 后仅在 `end || pipeline_read` 时 `return_response(...)`；`pipeline_read` 需流以 pipeline 模式打开。即非 pipeline 流跨帧数据在 stream 缓冲聚合，END_STREAM 时一次返回完整 `data`。

**对本项目的含义**（判断）：hyperf `GrpcClient::openStream()` 对 unary 调用不设 `usePipelineRead`（src/GrpcClient.php:177-195），走非 pipeline 聚合路径；need 草稿背景节原先"接收协程把每帧当独立 Response 推入 channel"的描述对 unary 不成立，对 streaming（`src/StreamingCall.php:89,109` 传 `usePipelineRead=true`）成立。

## 流控窗口协商缺陷（#4998 证据链）

**事实**（swoole-src #4998，closed，来源 3）：报告者用 swoole 4.8.13 经 grpc 访问 etcd 偶现 protobuf 解析错误。matyhtf 结论原文（2026-12-06 经 GitHub API 抓取核验）：

> "原因是 etcd grpc 不接受超过 65536 的窗口设置，这样导致了一个协商错误，swoole 这里认为窗口是够的，因此不会发送 window update，但 grpc 没有接受 swoole 设定的窗口尺寸，还是按照 64K 来处理的，发送到一定程度之后，就会停止发送……只发送了部分数据，而 swoole/grpc 未合并数据，直接投递 protobuf 协议解析器，导致出现错误。"

同 issue 给出两条修复：PHP 层 `while ($pipeline->pipeline) { ... $response->data .= $pipeline->data; }` 循环合并；或 `Coroutine::set(['http2_init_window_size' => 64 * 1024])`。

**事实**（PR #5005 "Adjust http2 default setting values"，merged 2023-03-10，来源 4）：`SW_HTTP2_DEFAULT_INIT_WINDOW_SIZE` 改为 `((1 << 16) - 1)`（65535）。master swoole_config.h 现值经 raw 抓取核验一致：`SW_HTTP2_DEFAULT_INIT_WINDOW_SIZE ((1 << 16) - 1)`、`SW_HTTP2_DEFAULT_MAX_FRAME_SIZE (1u << 14)`。（来源 5）

**事实**（源码，来源 2）：4.8.13 tag 的该常量为 `((1u << 31) - 1)`——触发 #4998 的配置形态；客户端发送方向 4.8.13 无流控等待逻辑。

**判断**：>100 条 repeated（量级越过 64K 窗口）触发服务端停发 → 无 END_STREAM → pop 超时 → "No response"，与用户生产症状（>100 条返回空白）吻合；阈值由窗口（64K）而非帧（16KB）决定。生产 Swoole 版本是否已含 #5005 修复决定该机制是否仍在——此为环境事实，need 定稿时向用户确认。

## 请求方向 send() 分帧

**事实**（源码 4.8.13 `send_data()`，来源 2）：`while (len > 0) { send_len = min(len, local_settings.max_frame_size); ... }` 逐帧累进，无上限检查、无截断。RFC 7540 规定 SETTINGS_MAX_FRAME_SIZE 下限 16384，按 16384 分帧恒不超过对端上限。（来源 9）

**判断**："空白响应"不源于发送侧丢帧；未找到发送截断的一手 issue。

## hyperf 侧已知 issue

- **事实**（来源 7）：hyperf#7721（open，2026-03）"[BUG] GRPC Streaming message frames are not parsed explicitly"——`Parser::deserializeMessage()` 未按 gRPC framing 拆解 buffer，一个 buffer 含多条消息时只解析第一条。配套 PR #7722（open，未合并）新增 `Parser::parseStreamMessage()` 按 5 字节前缀循环拆消息。
- **事实**（来源 8）：hyperf#3417（closed 无结论）"字符串长度较长时才会出错"；#6021/#5072（open）response >64K 经 nginx `grpc_pass` 代理超时无响应——与 64K 窗口量级吻合但未定位代码级根因。
- **事实**（swoole 服务端侧）：#6409（closed）"HTTP/2 server does not send WINDOW_UPDATE, so responses larger than 64 KiB are reset by the peer"，已在 6.2.x/6.3.0 修复；PR #6424（未合并）服务端 stream 模式。（来源 8）

## 修复路径选项与证据

| 路径 | 证据 | 层级 |
|---|---|---|
| A. PHP 层循环合并 pipeline 帧 | #4998 官方样板；hyperf #7722 样式；本地 StreamingCall 现状缺该合并 | 本库可修 |
| B. 窗口配置/版本要求 | #4998 作者建议 `http2_init_window_size=64K`；#5005 默认值修复（65535） | Swoole 配置或版本依赖，库内可文档化/默认下发 |
| C. Length-Prefixed 长度预检显式报错 | gRPC PROTOCOL-HTTP2.md：DATA 帧边界与消息边界无关联、Message-Length 4B 前缀；规范不限消息总大小 | 本库可修（合规选择） |
| 否掉：调大 max_frame_size | 16384 是协议下限，调大只影响出站帧粒度，与空白无关 | — |

## 对本项目的映射要点

- **消解 A-1**：根因不在"本库 unary 帧聚合缺失"（被源码事实证伪）；修正为双机制——unary 空白 = 窗口协商缺陷 + 无 END_STREAM + pop 超时（路径 B 可解）；streaming 部分消息 = PHP 层未合并 pipeline 帧（路径 A 可修）。两机制均在库内/配置层可修，FR-4 范围无需裁剪，round 划分不变。
- **修正 need 背景节**症状 ③ 的机制描述（原"recv() 只取首帧无聚合"只对 streaming 成立）。
- **新增确认项**：生产 Swoole 版本（是否已含 #5005 默认窗口修复）——决定路径 B 走配置下发还是版本要求声明。
- **否掉的方案**：调大 `max_frame_size`（见上表）。
- **遗留（判断的残余不确定度）**：未找到与用户症状完全同题（"空白响应"）的一手 issue，机制结论含"判断"成分，实现时以复现实验复核（对照 #4998 环境参数：Swoole 版本、服务端 grpc 实现）。

## 来源清单（检索日期 2026-12-06）

1. swoole 官方文档 http2_client（内容源仓库 swoole/docs）：<https://github.com/swoole/docs/blob/main/public/zh-cn/coroutine_client/http2_client.md>（read()/recv() 语义原文经 raw 抓取核验）
2. swoole-src 源码 swoole_http2_client_coro.cc：<https://github.com/swoole/swoole-src/blob/master/ext-src/swoole_http2_client_coro.cc> 与 <https://github.com/swoole/swoole-src/blob/v4.8.13/ext-src/swoole_http2_client_coro.cc>（DATA 聚合分支、send_data 分帧、recv C 层实现）
3. swoole-src issue #4998"4.8.13 使用grpc偶现解析错误"：<https://github.com/swoole/swoole-src/issues/4998>（matyhtf 根因结论与两条修复建议经 GitHub API 抓取核验）
4. swoole-src PR #5005"Adjust http2 default setting values"（merged 2023-03-10）：<https://github.com/swoole/swoole-src/pull/5005>
5. swoole-src swoole_config.h（master 现值经 raw 抓取核验）：<https://github.com/swoole/swoole-src/blob/master/include/swoole_config.h>
6. hyperf/grpc-client 本地源码：src/GrpcClient.php、src/UnaryCall.php、src/StreamingCall.php（3.2 分支，本仓库）
7. hyperf#7721（open）：<https://github.com/hyperf/hyperf/issues/7721>；PR #7722（open，未合并）：<https://github.com/hyperf/hyperf/pull/7722>
8. hyperf#3417（closed 无结论）：<https://github.com/hyperf/hyperf/issues/3417>；#6021：<https://github.com/hyperf/hyperf/issues/6021>；#5072：<https://github.com/hyperf/hyperf/issues/5072>；swoole-src #6409（closed）：<https://github.com/swoole/swoole-src/issues/6409>
9. RFC 7540（HTTP/2）：<https://httpwg.org/specs/rfc7540.html>（帧长度上限、SETTINGS_MAX_FRAME_SIZE 初始值条款）
10. gRPC over HTTP/2 协议规范：<https://github.com/grpc/grpc/blob/master/doc/PROTOCOL-HTTP2.md>（Length-Prefixed-Message 与 DATA 帧边界无关联条款）

二手线索（未进结论）：grpc.io 博客 "gRPC on HTTP/2"（16KB 帧默认值科普，已由 RFC 7540 与源码一手来源替代）。
