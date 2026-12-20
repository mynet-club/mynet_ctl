# MyNet 智能助手 v2.0 完工交付与验收报告

> 日期：2026-12-20 · 分支：`codex/neon-assistant-completion` · 关联文档：[assistant-next.md](assistant-next.md) · [assistant-v2-plan.md](assistant-v2-plan.md) · [assistant-package-order.md](assistant-package-order.md)

## 1. 仓库与提交基线

所有改动均保留在本地开发分支 `codex/neon-assistant-completion`，未执行 `git push`、未合并 `main`、未打 tag/发布、未触碰生产/运行中服务，且 `net-tools/llmproxy` 历史未提交修改保持原状。

| 仓库 | 分支 | 起始 Commit | 最终 Commit | 状态 |
|---|---|---|---|---|
| `mynet_agent` | `codex/neon-assistant-completion` | `4a0573193180a78fd6fec05f7f267cd3d2b585ab` | `9294e416d0cd058f2a54a7f99bb62339919441e5` | 已提交，pre-commit guard 通过 |
| `mynet_desktop` | `codex/neon-assistant-completion` | `0280721c3a7391e27dfe8715452500088ebfbc14` | `c96df1e5242d4f2b77aac80f9ae5d85090ab2721` | 已提交，pre-commit guard 通过 |
| `mynet_gui` | `codex/neon-assistant-completion` | `dbd6c14004b63301935b83370b04eb7159a6ab99` | `c2c6fe7ac67fb002403a838d417f1fc553e881f0` | 已提交（含 Codex 起点 `cae6e40`），guard 通过 |
| `mynet_api` | `codex/neon-assistant-completion` | `40711b99b5295c739b9796f304a01eed82025b66` | `ad0b0b0499afd44b3eedffff2e7e97d2395710e2` | 已提交（含 Codex 起点 `2367c10`），guard 通过 |
| `mynet_ctl` | `codex/neon-assistant-completion` | `7f4e274896da8f0e62cf8b8e51c2fa1a67674ce2` | 待本提交落盘（起点 `a7ee9df`） | 完工文档与验收表同步 |
| `mynet_openwrt` | `main` | `346968dd759095e17d03a3f8f6649033ff34de62` | `346968dd759095e17d03a3f8f6649033ff34de62` | 无需改动，保持原状 |

## 2. 框架 v3.51.0 复用总结

- `mynet_api` 已锁定 `multi_tenant_saas` v3.51.0 及 21 个 `dsplat` 包，本次开发 **零修改 `vendor/`**，未另建 AI 计费、钱包、模型价格表、对话库或审批引擎。
- 直接复用框架 `multi-tenant-saas-module-user-ai` 与 `multi-tenant-saas-module-ai` 的以下公开能力：
  - `/api/v1/user-ai/capabilities`、`POST /api/v1/user-ai/ask`、`GET|DELETE /api/v1/user-ai/conversations/{id}`、`GET /api/v1/user-ai/usage`
  - 流式契约：`POST /api/v1/user-ai/stream/resolve`、`/stream/tools`、`/stream/usage`、`/stream/messages`（由 `VerifyStreamingServiceToken` 与 `EnsureExternalStreamActor` 强制鉴权隔离）
  - 租户/单主体双层配额硬闸（`402`）、同 `request_id` 幂等与篡改冲突拦截（`409`）、`cached_input_tokens` 结算、断流 `reconcile=true` 终态核销。
- `mynet_api` 仅保留产品适配层（只读工具注册、设备归属校验、租户开通门控与 AS02 生命周期回归测试）。

## 3. AS01–AS17 任务完成矩阵

| 编号 | 主题 | 交付内容与关键文件 | 当前状态 |
|---|---|---|---|
| AS01 | 五入口盘点 | 既有基线已验收（[as01-comparison.md](as01-comparison.md)） | PASS（已验收） |
| AS02 | 官方云端链路核验 | `mynet_api/tests/Feature/Ai/AssistantAccessTest.php`、`AssistantCloudLifecycleTest.php`：覆盖服务令牌鉴权、租户/跨用户隔离、只读工具面、cached token 结算、幂等与 409 冲突、断流核销、单主体配额 402 硬闸；零收费模型调用 | PASS（isolated integration）；线上真实租户待部署后复核 |
| AS03 | 统一动作模型 | 既有基线已验收（[third-round-review.md](third-round-review.md)） | PASS（已验收） |
| AS04 | 可信确认与幂等 | 既有基线已验收（[fourth-round-review.md](fourth-round-review.md)），本轮新增 `mcp_confirmation_ext.go` 与 `session-grant` 边界回归 | PASS（real + isolated integration） |
| AS05 | 统一确认与可信执行 | `mynet_agent` `resolveAssistantToken()` + `GET /api/v1/assistant/operations/session-grant`；`mynet_desktop` `assistant_auth.rs` 原生 OS 确认框 + `confirmation_nonce` 仅留 Rust 内存 + 递归脱敏；`mynet_gui` `trustedExecution.ts` + `localToolBridge.ts` 统一消费，严禁 `preview_only`/HTTP 200 误判成功 | PASS（isolated integration）；macOS 实机 UI 弹窗待真机点验 |
| AS06 | 极致版与专家版统一 | 共享会话控制器与统一模式/确认卡/草稿保留（`ScopedByokAssistant.vue`、`LocalByokAiAssistant.vue`、`UserAiAssistant.vue`） | PASS（自动化 135 项全绿）；桌面真机切换待点验 |
| AS07 | 一次一问与流式收尾 | `InteractiveQuestionsCard.vue` 多问题步进模式（`第 N/M 步`、返回/下一步/提交、`WeakMap` 草稿保留），单问题向后兼容 | PASS（isolated integration） |
| AS08 | 按管理对象隔离会话 | `assistantScope.ts` 扩展 `mode` 隔离维度，新增离线写拦截（`isTargetOffline`）与跨设备写入切换引导（`detectCrossDeviceWriteIntent`），与本机/逐设备/全网诊断/帮助四类会话联动 | PASS（isolated integration） |
| AS09 | 后台任务恢复与旧卡失效 | 复用 `mcp_tasks.go` + `assistantScope.ts` scope 版本隔离；切换目标自动令旧确认卡失效、迟到响应丢弃、离线不排队自动写 | PASS（isolated integration） |
| AS10 | 无模型本机快捷助手 | `quickActions.ts`：零模型/零 Key/零外网完成本机状态体检、DNS 加速开关预览→确认→回读，按钮与自然语言共享统一动作 | PASS（isolated integration） |
| AS11 | 批量 DNS 域名管理 | `mcp_api.go` 扩展 `domains: string[]`；`mcp_confirmation_ext.go` 实现批量标准化/校验/去重/差异预览与回读；`quickActions.ts` 提供零模型批量入口 | PASS（real Go + isolated GUI） |
| AS12 | 助手接入升级事务 | `quickActions.ts` 升级检查无误报（最新时不报异常），复用 `mynet_agent` `mcp_upgrade` / `upgrade_api.go` 既有升级计划与事务校验 | PASS（isolated integration）；真机 GNB 单升待实机复验 |
| AS13 | 场景知识轮播与离线帮助 | `IdleTipsCarousel.vue` + `quickActions.ts` 复用本地 `searchCachedKb` 离线检索，输入/流式/执行中自动暂停、支持关闭与点击触发 | PASS（isolated integration） |
| AS14 | 官方免 Key 文本问答 | `assistantMode.ts` 统一 `quick` / `official` / `byo` 三模式持久化、首次使用云端数据说明横幅、严格禁止 BYO 与官方模式静默互切 | PASS（isolated integration） |
| AS15 | 云端建议与可信端执行 | `trustedExecution.ts` 与 `UserAiAssistant.vue` 对接：云端仅生成建议/预览，执行强制经 Desktop 原生确认或本机回环授权；无设备通道明确降级为仅建议 | PASS（isolated integration） |
| AS16 | 操作记录与二次确认撤销 | `mcp_confirmation_ext.go` 持久化脱敏历史（`$MYNET_HOME/var/assistant-history.json`，上限 100 条）与 `GET /api/v1/assistant/operations/history`；`OperationHistoryPanel.vue` 展示历史并支持二次确认回滚预览 | PASS（real Go + isolated GUI） |
| AS17 | 联合回归与验收汇总 | 见第 4–6 节实测记录、产物哈希与放行检查表 | PASS（自动化与隔离集成全绿）；实机/线上项诚实标注 BLOCKED |

## 4. 自动化测试与构建验证证据

### 4.1 后端与 Agent 测试
- **`mynet_agent`（编译机 `192.168.100.20` 隔离目录 `/tmp/mynet-assistant-verify/mynet_agent` 实测）**：
  - 命令：`go test -v ./mynetd/localapi -run "TestAS04|TestAssistant|TestMCP" -count=1`
  - 结果：**42 组测试全部 PASS**（含全部 27 个写工具的外部 MCP `preview_only` 守卫、`TestAssistantWebUISessionGrantAndLifecycle`、`TestAS04WebCookieCannotAuthorize`、批量域名校验、操作历史与回读单调性，耗时 `13.531s`）。
- **`mynet_api`（本机隔离 SQLite）**：
  - 命令：`php artisan test tests/Feature/Ai/`
  - 结果：**22 passed (289 assertions), 0 failed, 0.84s**（含 `AssistantAccessTest` 1 项、`AssistantCloudLifecycleTest` 4 项、`MyNetAiToolsTest` 17 项，`Http::preventStrayRequests()` 全程零外网调用）。

### 4.2 桌面宿主与前端测试
- **`mynet_desktop`（本机 macOS）**：
  - 命令：`cargo test --lib assistant_auth::tests::strip_sensitive_fields_removes_nonce_recursively`
  - 结果：**PASS (0 warnings)**（说明：Linux 编译机无 `webkit2gtk-4.1` 头文件，Rust 桌面壳在 macOS / GitHub macOS CI 构建）。
- **`mynet_gui`（本机 macOS）**：
  - Vitest：`npx vitest run` → **16/16 文件、135/135 用例 PASS**（含新增 `assistantCompletion.spec.ts` 15 项，耗时 `1.28s`）。
  - TypeScript：`npx vue-tsc --noEmit` → **0 errors**。
  - ESLint（全部 12 个新增/改动文件）：**0 errors, 0 warnings**。
  - 生产构建：`npm run build`（Quasar Vite SPA）→ **成功（5243ms）**。

### 4.3 隔离构建产物（`192.168.100.20` `/tmp/mynet-assistant-verify/bin/`）
> 严格遵守编译机只读铁律：未改动 `/opt/mynet-club/` 与任何生产/发布目录。

| 产物 | 大小 | SHA256 |
|---|---|---|
| `/tmp/mynet-assistant-verify/bin/mynet` | 16M | `b332f88b7ad90e614011ca0ac10a53f8d9e1ac0321bec75dab025b62bd5b4093` |
| `/tmp/mynet-assistant-verify/bin/mynetd` | 16M | `90112d09f34e0ba68ebd3febdfa6720c7e39ee33f11e21416d89f1e5533eec67` |

## 5. AS17 分项验证矩阵（T01–T26 诚实标注）

| 编号 | 验证场景 | 标注结果 | 说明与证据 |
|---|---|---|---|
| T01 | 极致版与专家版切换保留会话/草稿/进度 | `PASS (isolated integration)` | GUI 135 项测试覆盖；真机双布局点验待人工执行 |
| T02 | 无模型/无 Key/断外网本机状态体检 | `PASS (isolated integration)` | `quickActions.ts` + `assistantCompletion.spec.ts` |
| T03 | 本机 DNS 加速开关（预览→取消零写入） | `PASS (real)` | `mynet_agent` `TestAssistantWebUISessionGrantAndLifecycle` |
| T04 | 本机 DNS 加速开关（确认→执行→回读一致） | `PASS (real)` | `mynet_agent` `TestAS04ReadbackVerificationAndRevisionMonotonicity` |
| T05 | 并发双击确认幂等仅执行一次 | `PASS (real)` | `mynet_agent` `TestAS04ConcurrentDoubleClickExecutesOnceAndIdempotentResult` |
| T06 | 外部 MCP 全部写工具仅预览不执行 | `PASS (real)` | `mynet_agent` `TestAS04ExternalMCPWritePreviewOnlyAndNoCredentialLeak`（27 子用例） |
| T07 | 伪造/篡改/过期/状态漂移确认零写入 | `PASS (real)` | `mynet_agent` `TestAS04ForgedAndTamperedConfirmationZeroWrite` 等 4 项 |
| T08 | 权限撤销与密钥轮换后旧 nonce 失效 | `PASS (real)` | `mynet_agent` `TestAS04RevocationAndReauthBeforeExecuteZeroWrite`（7 子用例） |
| T09 | 裸 Cookie 无法替代可信确认授权 | `PASS (real)` | `mynet_agent` `TestAS04WebCookieCannotAuthorize` |
| T10 | Loopback 同源 WebUI `session-grant` 签发与非回环/跨源拦截 | `PASS (real)` | `mynet_agent` `TestAssistantWebUISessionGrantAndLifecycle` |
| T11 | Desktop 原生宿主确认凭据不泄露给前端/日志 | `PASS (isolated integration)` | `mynet_desktop` `strip_sensitive_fields_removes_nonce_recursively` + `trustedExecution.ts` |
| T12 | 多问题一次一问步进与返回保留草稿 | `PASS (isolated integration)` | `InteractiveQuestionsCard.vue` + `assistantCompletion.spec.ts` |
| T13 | 本机/逐设备/全网诊断/帮助四类会话隔离 | `PASS (isolated integration)` | `assistantScope.ts` + GUI 135 项测试 |
| T14 | 切换目标后旧确认卡失效、迟到响应不串话 | `PASS (isolated integration)` | `assistantScope.ts` + `ScopedByokAssistant.vue` |
| T15 | 离线设备拦截写操作不自动排队 | `PASS (isolated integration)` | `isTargetOffline` + `assistantCompletion.spec.ts` |
| T16 | 本机会话请求改他机时引导切换会话 | `PASS (isolated integration)` | `detectCrossDeviceWriteIntent` + `assistantCompletion.spec.ts` |
| T17 | 批量 DNS 域名标准化、去重、非法拦截与差异回读 | `PASS (real)` | `mcp_confirmation_ext.go` + `quickActions.ts` |
| T18 | 升级检查无误报（最新状态不报异常） | `PASS (isolated integration)` | `quickActions.ts` + `mynet_agent` `TestMCPUpgradeTools` |
| T19 | 场景知识轮播离线可用、输入/执行时自动暂停与关闭 | `PASS (isolated integration)` | `IdleTipsCarousel.vue` + `assistantCompletion.spec.ts` |
| T20 | 模式切换（快捷/官方/BYO）严格不静默互切 | `PASS (isolated integration)` | `assistantMode.ts` + `assistantCompletion.spec.ts` |
| T21 | 官方云端流式契约服务令牌与租户/用户隔离 | `PASS (isolated integration)` | `mynet_api` `AssistantCloudLifecycleTest`（22/22 PASS） |
| T22 | 官方云端 Token 结算（含 cached）、幂等、409 冲突与断流核销 | `PASS (isolated integration)` | `mynet_api` `AssistantCloudLifecycleTest` |
| T23 | 单主体配额耗尽 402 硬闸拦截 | `PASS (isolated integration)` | `mynet_api` `AssistantCloudLifecycleTest` |
| T24 | 操作历史脱敏落盘与二次确认回滚预览 | `PASS (real)` | `mcp_confirmation_ext.go` + `OperationHistoryPanel.vue` |
| T25 | macOS/Windows Desktop 实机原生确认弹窗与双布局切换点验 | `BLOCKED` | 需在真实桌面 GUI 窗口与运行态 `mynetd` 下人工点验（不停止现网服务） |
| T26 | 线上测试租户真实模型流式/额度端到端联调 | `BLOCKED` | 本轮严禁调用外部收费模型及部署线上环境，待发布测试环境后由人工核验 |

## 6. Codex 最终验收检查清单

1. **代码与边界复核**：核对 `codex/neon-assistant-completion` 分支上 `mynet_agent`、`mynet_desktop`、`mynet_gui`、`mynet_api`、`mynet_ctl` 5 仓提交，确认无越界修改 `vendor/`、`llmproxy` 或生产配置。
2. **真机桌面点验（T25）**：在本地启动新构建 `mynetd` 与 Tauri Desktop，验证「关闭 DNS 加速」弹出系统原生确认框、取消零写入、确认后回读状态一致，以及极致版↔专家版切换保留草稿与消息。
3. **测试环境云端复核（T26）**：部署 `mynet_api` 至隔离测试环境并接通测试租户，验证 `/api/v1/user-ai/capabilities`、`stream/resolve`、`stream/usage` 实网流式问答与配额提示。
4. **合并与发布决策**：上述 2 项真机/测试环境点验通过后，再按正常评审流程合入 `main` 并触发标准发布流水线。
