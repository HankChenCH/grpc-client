---
id: 20261207-c2d4
status: accepted
created: 2026-12-07
---
# 20261207-c2d4: 独立仓库形态下测试套件的 dev 依赖与协程测试器

## 背景

上游 hyperf 拆分组件（含 hyperf/grpc-client）的 composer.json 不携带 require-dev——dev 依赖集（phpunit、mockery、hyperf/di、hyperf/testing）在 hyperf monorepo 根，靠 path 仓库在工作区装配。本仓库以独立组件仓库运行 SDLC 门禁（`check.sh all` = phpunit 全量），拆分形态的套件不可运行：vendor/bin/co-phpunit 不存在、BaseClientTest 依赖的 mockery 与 Hyperf\Di\Container 缺失、裸 phpunit 在非协程环境调 `Coroutine::create` 直接 fatal（实测复现）。

## 决策

1. composer.json 增加 require-dev 四项：`phpunit/phpunit ^11.0`、`mockery/mockery ^1.0`、`hyperf/di ~3.2.0`、`hyperf/testing ~3.2.0`（对齐上游 monorepo 3.2 约束，PHP 8.2 + Swoole 6.x 实测兼容）。**偏离上游拆分组件惯例**——上游若回馈 PR 时需按其门禁形态处理（monorepo 内 require-dev 会被根清单吸收，不冲突；独立分发时本节为依据）。
2. 协程测试器用 hyperf/testing 自带的 `vendor/bin/co-phpunit`（门禁 `CHECK_TEST` 指向它），不用裸 phpunit——套件的 setUpBeforeClass 依赖协程环境。
3. 集成级测试（RouteGuideClientTest/GoUserServiceTest）依赖真实 gRPC 服务端（tests/Mock node、tests/Golang go），在独立仓库的常规环境不可用；本仓库以预演环境供给（docker 网络内容器 + 回环转发）跑绿，生产/CI 环境按 README 与 spec 场景口径自备。
4. vendor/ 与 composer.lock 不入库（构建产物）。

## 后果

- 独立克隆 + `composer install` 后套件即可运行（含协程 mock server 用例）；集成级两文件需自备 gRPC 服务端。
- 上游回馈 PR：require-dev 节随 PR 携带不与 monorepo 冲突；评审者可据本 ADR 理解其来由。
- 新增 dev 依赖时须评估与 monorepo 根约束的版本一致性（本 ADR 的四项约束为基准）。

依据：spec 20261207-44c7 实现决策 6 与票 20261207-55af（评审 20261207-82ae approved）。
