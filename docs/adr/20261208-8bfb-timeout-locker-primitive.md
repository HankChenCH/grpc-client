---
id: 20261208-8bfb
status: accepted
created: 2026-12-08
---
# 20261208-8bfb: 初始化/重建竞争锁采用自建 TimeoutLocker（限时等待原语），不用 vendor Locker

## 背景

`BaseClient` 的 `start()`/`init()` 用 `Hyperf\Coroutine\Locker` 串行化并发初始化。Locker 对已存在的 key 一律 `pop(-1)` 泊车等待，**无超时参数**，且是 vendor 共享组件：持有者协程被强杀（或异常退出未走 finally）时 channel 永不关闭，等待方永久泊车——need 20261206-bedf 残余 5（round 1 票 7d49 留 hazard note 指针）。round 2 工票 20261207-0e49（spec 20261207-e8e3 实现决策 7）要求限时等待、超时明确错误、可重试。

## 决策

1. **自建 `src/TimeoutLocker.php`，不改 vendor Locker**：复制 Locker 的静态 channel 注册表模型（同 key 单 channel、释放即 close），把等待改为带截止时间的 `pop($remaining)`。选复制而非包装/上游改动：Locker 接口无超时位、上游共享面不容组件内改语义。
2. **收编只认"等满者"**：超时收编孤儿锁（registry 置空 + close 唤醒其余泊车者）仅发生在 `isTimeout()` 路径——本协程确实在该 channel 上 pop 等满自身预算；循环顶预算耗尽分支只 `return false`，**绝不触碰从未 pop 过的 channel**（评审 20261208-9e80 阻断项：干净 unlock 的 close 内联唤醒会让后继者的干净活锁被误收编，互斥被打破——探针实证后修复 3c1b7e8 并聚焦复审核销）。
3. **先清 slot 后 close 是正确性关键序**（unlock 与 takeOver 两处同）：Swoole 6 的 `Channel::close()` 在 closer 下一条语句之前内联恢复泊车者，序反则被唤醒者读到未清 slot。
4. **参数只增**：`lock_wait_timeout`（秒，默认 30.0，正常路径不可触发；非数值/非正数响亮抛 InvalidArgumentException）。超时错误为带锁名/主机名/等待时长的 `GrpcClientException(INTERNAL)`（码值经评审双轴裁决：决策 7 未规定码值，决策 5 的 UNAVAILABLE 口径限探活路径，锁竞争属客户端内部失败）。

## 后果

- 死持有者场景从"永久泊车"变为"等待方限时获明确错误，重试经孤儿收编自愈"。
- 与 vendor Locker 并存两套原语：漂移风险由类文档块"唯一差异在等待本身"声明 + 正常竞争行为测试钉（`LockWaitTimeoutTest`）看护；新增代码不得再直接用 Locker 锁 BaseClient 竞争面。
- 已知留尾（工票与评审留痕，建议后续票）：锁键沿用 `spl_object_hash`，实例释放后哈希复用会继承孤儿锁（现实现一次性明确错误后自愈）；换 `instanceSalt` 的基础设施已在 `BaseClient` 就绪。
- 死持有者测试建模口径：本运行时（Swoole 6.3.1-dev）无 `Coroutine::kill`，以"永不被 push 的 channel 泊车"建模（锁面等价：channel 永不关闭、finally 不执行）。
