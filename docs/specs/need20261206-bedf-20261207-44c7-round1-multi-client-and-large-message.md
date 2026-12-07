---
id: 20261207-44c7
status: done
need: 20261206-bedf
round: 1
created: 2026-12-07
approved: 2026-12-07
---
# round 1：多客户端寻址越界与跨帧大消息修复

## 问题陈述

两个生产阻断，调用方视角：

1. 连接池场景下创建同类多个客户端实例时随机报"寻址越界"异常——不同 `client_count` 配置的实例相互污染选路状态，并发初始化时还会因锁竞争静默失败拿到空客户端。新服务接入与扩容被阻断（need FR-1）。
2. 请求含 >100 条 repeated 字段（>64KB 量级）时响应空白——unary 调用报 "No response"，streaming 调用收到半截消息。数据静默丢失、无明确报错（need FR-4）。

## 方案

1. 客户端实例选路状态改为实例私有：任何 `client_count` 组合、任何并发时序下，每个实例只使用自己的连接组；初始化竞争失败方等待复用结果而非静默空手返回。
2. 大消息双向完整传输：streaming 接收按 gRPC 消息边界（Length-Prefixed-Message）跨帧累积解析；unary 依赖 Swoole ≥5.0.3（首个含 swoole#5005 发布版；原表述 4.8.14 为幻影版本，修正见备注留痕；用户生产版本满足性按新下限重新核对）并做版本要求声明；消息超上限时返回明确 RESOURCE_EXHAUSTED 错误而非空白。
3. 以上全部改动保持公开 API 向后兼容（need FR-5）。

round 2 范围（探活与自动重建，need FR-2/FR-3/FR-6）不在本轮。

## 用户故事

1. 作为调用方开发者，我想要同类多个客户端实例（不同 `client_count`）并发工作，以便服务扩容与新服务接入不被阻断。
2. 作为调用方开发者，我想要 >100 条 repeated 字段的消息双向完整传输，以便大消息业务正常使用。
3. 作为调用方开发者，我想要 streaming 大消息按消息边界完整解析，以便流式数据不半截丢失。
4. 作为调用方开发者，我想要超限消息得到明确错误码，以便快速定位问题而非面对空白响应。
5. 作为上游维护者，我想要修复不改变公开 API，以便平滑评审合入与调用方无感升级。

## 实现决策

1. **FR-1 选路去共享化**：客户端选择状态（当前经类级共享的协程上下文键存放随机下标）改为实例级私有，实例间互不可见；并发初始化采用"竞争加锁、失败方等待后复用已完成初始化"的语义，任何路径不得返回未初始化或空客户端组。（依据：need 背景①代码定位）
2. **FR-4 streaming 接收按消息边界合并**：streaming 调用接收层做跨帧累积，按 5 字节 LPM 前缀（Compressed-Flag 1B + Message-Length 4B big-endian）拆分消息边界，攒满一条完整消息才交付解析；DATA 帧边界与消息边界无关联是规范明文（报告 20261206-5f53 §RQ-2a）；形态对标 grpc-java MessageDeframer / grpc-go parser 的跨帧累积 + 长度前置解析（报告 20261206-5f53 §RQ-2b）。
3. **FR-4 unary 路径不重复造轮子**：Swoole 非 pipeline recv 已在 C 层聚合全部 DATA 帧至 END_STREAM（报告 20261206-00ff §1），库内不改 unary 接收逻辑；以 composer 平台建议与文档声明 Swoole ≥5.0.3（含 #5005 默认窗口 65535；版本下限经 2026-12-07 评审实证修正——v4.8.14 为幻影版本：git ref 与 release 均 404，PECL 4.8.x 止于 4.8.13 且 v4.8.13 经 compare API 验证不含 #5005；#5005 提交 2023-03-10，首个含修复发布版为 v5.0.3。原 need A-1 '生产版本满足 ≥4.8.14' 的确认口径需按 ≥5.0.3 重新核对，残余风险随验收报告提示用户）。
4. **FR-4 超限预检 fail-fast**：接收方向在读满消息体之前校验 LPM 长度字段，超上限即返回 RESOURCE_EXHAUSTED 明确错误（对标 grpc-go/grpc-java/C-core 三家官方行为，报告 20261206-5f53 §RQ-2b）；上限默认对齐生态（收 4MB、发不限）且可配置。
5. **FR-5 横切约束**：改动不改变 `BaseClient` 公开方法签名、构造参数与既有 options 键语义；新增能力只增配置项不改变默认行为（D1 改拍后探活默认关闭属 round 2，本轮不引入任何默认行为变化）。
6. **测试基建运行化（运行预检发现的缺口处置，2026-12-07 无人值守留痕）**：既有套件在独立仓库形态不可运行——composer.json 无 require-dev（上游拆分组件不携带 dev 依赖，dev 集在上游 monorepo 根），mockery、hyperf/di、协程化 phpunit 包装器（hyperf/testing 的 co-phpunit）均缺；裸 phpunit 在非协程环境跑 `Coroutine::create` 即 fatal（实测复现）。FR-5"既有测试全绿"前提先行运行化：require-dev 补 phpunit ^11.0、mockery ^1.0、hyperf/di ~3.2.0、hyperf/testing ~3.2.0（对齐上游 monorepo 3.2 约束，实测 RequestTest 3/3、BaseClientTest 6/6 绿），由首票承载；集成级两文件的外部服务端（node/go）属运行预演环境供给，不进票。

## 测试决策

- **seam**：沿用 `BaseClientTest` 先例——本地 Swoole 协程 mock server 假装 gRPC（端口 handler 注入响应），容器 mock 提供 ChannelPool；测试只写在该 seam，不穿实现内部。红绿循环：每个行为先写失败测试。
- **FR-1 用例**：不同 `client_count`（如 3 与 1）同类实例并发（`Parallel` 先例；现有并发用例双方均为默认 count=1，恰好掩盖缺陷，须补跨 count 组合）；并发首次初始化竞争用例断言双方获得可用客户端。
- **FR-4 用例**：mock server 返回 >64KB（>100 条 repeated 字段）响应、客户端发送 >100 条 repeated 请求，断言双向完整反序列化；streaming 大消息跨帧断言按边界完整解析；超限消息断言 RESOURCE_EXHAUSTED。复现实验（报告 20261206-00ff 残余）：大消息用例先在当前环境复现症状定红，修复后转绿；unary 窗口类症状若当前 Swoole 已含修复则直接绿（对应版本声明验证）。

## 验收场景

- [FR-1 | 工单级] Given 同类两个客户端实例分别配置 `client_count=3` 与 `client_count=1` 且并发初始化，When 各自发起 unary 请求，Then 均成功收发，无越界或 null 异常，选路互不污染。
- [FR-1 | 工单级] Given 多协程同时首次触发同一实例的初始化（锁竞争），When 各自调用获取客户端，Then 全部获得已初始化可用客户端，无空数组或 null。
- [FR-4 | 工单级] Given 服务端响应 >100 条 repeated 字段（>64KB、跨多个 DATA 帧），When unary 调用（Swoole ≥5.0.3），Then 消息完整反序列化且非空白。
- [FR-4 | 工单级] Given streaming 响应单消息跨多个 DATA 帧，When 流式接收，Then 按 LPM 消息边界完整解析交付，无半截消息。
- [FR-4 | 工单级] Given 客户端发送 >100 条 repeated 字段请求，When 服务端处理并回包，Then 请求侧完整送达、响应非空白。
- [FR-4 | 工单级] Given 接收消息长度超上限（默认收 4MB），When 读到长度字段，Then 返回 RESOURCE_EXHAUSTED 明确错误，不空白、不挂起、不读满消息体。
- [FR-5 | 工单级] Given 现有调用方式（构造签名、options 键、公开方法），When 升级到修复版本，Then 行为兼容、既有测试全绿。
- [FR-5 | 工单级] Given 测试套件 dev 依赖补齐（require-dev 四项 + co-phpunit），When 运行既有套件，Then 套件可运行且单元级文件全绿（承载票 20261207-55af）。
- [FR-4 | 集成级 | 人工：真实 gRPC 服务端（tests/Golang、tests/Mock node 先例）大消息双向验证依赖外部运行时，随承载票在具备环境的 CI 执行；本轮以 mock server 工单级场景先行验收] Given 真实 gRPC 服务端，When 大消息双向收发，Then 完整且反序列化正确。
- [FR-2 | 集成级 | 人工：round 2 范围（探活与自动重建），本轮无实现可验收；场景随 round 2 spec 细化] 挂起。
- [FR-3 | 集成级 | 人工：round 2 范围（假死请求限时明确错误），本轮无实现可验收] 挂起。
- [FR-6 | 集成级 | 人工：round 2 范围（重建时旧流报错新流可用），本轮无实现可验收] 挂起。

## 非目标

- 探活与自动重建及其默认行为（FR-2/FR-3/FR-6，round 2）。
- 流式调用的流内恢复（need 非目标）。
- GrpcTransporter 的每请求新建客户端行为（need 范围仅三缺陷，未拍板不动）。

## 备注

- 输入：need 20261206-bedf（confirmed）；调研报告 20261206-00ff（根因）、20261206-5f53（协议与官方实现参照）；实现决策 1–4 均注明报告依据。
- 无同类既有 spec 可校准粒度，本 spec 为该 need 首张。
- 分轮范围经用户确认（2026-12-07「开round1」，靶心 FR-1+FR-4）。
- **版本下限修正留痕（2026-12-07，无人值守 spec 修订，e8fa 评审触发）**：决策 3 与场景 3 原文 'Swoole ≥4.8.14' 为幻影版本（上游无此发布）。候选：①按证据修正为 ≥5.0.3（选用——GitHub tag/ref 404 + PECL 4.8.x 止于 4.8.13 + compare API 定位 #5005 首个发布版，三源一致）；②维持幻影版本号（落选——运行要求指向不可安装版本，正确性错误）；③停机问人（落选——无人值守纪律，证据可机械复核）。用户生产版本满足性按新下限在验收/fulfilled 门重新提示核对。
- **缺口处置留痕（2026-12-07，无人值守 spec 修订）**：运行预检发现测试套件不可运行（require-dev 缺失 + 裸 phpunit 非协程 fatal + 集成两文件依赖外部服务端）。候选：①按 dev-spec 修订纪律补实现决策 6 并新开首票 55af（选用——保持 spec/票追溯链完整）；②编排侧私装依赖不改 composer.json（落选——vendor 与清单不一致、票 worktree 不可复制）；③停机问人（落选——无人值守纪律，缺口证据充分、上游 monorepo 提供权威约束）。集成级外部服务端由运行预演环境供给（docker 网络内 node/go 容器 + socat 转发，非仓库产物）。
done: 2026-12-07
