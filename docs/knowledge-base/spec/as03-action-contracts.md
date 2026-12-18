# AS03 统一动作契约与四对象 Schema 规范

> 2026-12-18 · AS03 交付规范 · [设计定稿](assistant-v2.md) · [动作与确认清单](assistant-v2-actions.md) · [开发与验收](assistant-v2-plan.md) · [AS01 盘点](as01-inventory.md)

---

## 1. 四对象版本化 Schema（v1.0.0）

所有助手核心对象均采用 JSON Schema Draft 2020-12 定义，并强制 `schema_version: "1.0.0"` 与 `additionalProperties: false`。**未知 `schema_version` 一律拒绝**。

| 对象 | Schema 文件 | 核心字段与不变量 |
|---|---|---|
| `AssistantSession` | [`schemas/assistant-session-v1.schema.json`](schemas/assistant-session-v1.schema.json) | `actor_id`、`tenant_id`、`network_id`、`scope`（`local`/`device`/`network`/`help`）、`device_id`、`session_id`、`provider`（`basic`/`byo`/`official`/`external_mcp`）、`upstream_conversation_id`、`context_revision`、`draft`、`task_refs` |
| `ActionDefinition` | [`schemas/action-definition-v1.schema.json`](schemas/action-definition-v1.schema.json) | `action_id`（小写点分稳定 ID）、`action_version`、`title_zh`、`description_zh`、`scope`、`access`（`read`/`write`/`hybrid`）、`risk_level`（`L1`/`L2`/`L3`）、`target_binding`、`required_capability`、`required_permission`、`confirmation_policy`、`param_schema`、`condition_order`（有序单问字段）、`adapters`（`preflight`/`execute`/`verify`/`recovery`）、`legacy_mappings`、`sensitive_output_fields`；不变量：`read` 必须 `confirmation_policy="none"` 且 `risk_level="L1"`，`write`/`hybrid` 禁止 `confirmation_policy="none"` |
| `InteractionStep` | [`schemas/interaction-step-v1.schema.json`](schemas/interaction-step-v1.schema.json) | `step_id`、`revision`、`kind`（`question`/`preview`/`progress`/`result`/`recovery`）、`field`（单字段字符串或 `null`，**禁止数组多字段平铺**）、`purpose_zh`、`consequence_zh`、`options`、`constraints`、`selected_summary`、`allowed_next`；不变量：`kind="question"` 时 `field` 必须为非空单字段名 |
| `Operation` | [`schemas/operation-v1.schema.json`](schemas/operation-v1.schema.json) | `operation_id`、`revision`、`actor_id`、`session_id`、`target_identity`、`action_id`、`normalized_params_digest`（64 位小写 SHA-256）、`pre_state_version`、`plan_id`、`confirmation_nonce`、`expires_at`、`idempotency_key`、`state`（13 态状态机）、`task_ref`、`redacted_evidence`、`recovery_spec`；不变量：`running`/`verifying`/`succeeded`/`partial`/`rolled_back` 必须具备非空 `confirmation_nonce`；`rolled_back` 必须关联非空 `parent_operation_id` |

---

## 2. 统一动作注册表 SSOT 与三端投影

- **注册表 Schema**：[`schemas/action-registry-v1.schema.json`](schemas/action-registry-v1.schema.json)
- **注册表 SSOT**：[`schemas/action-registry.json`](schemas/action-registry.json)（`schema_version: "1.0.0"`，共 90 个规范动作）
- **覆盖范围**：
  - `mynet_agent` `/mcp` 全部 48 个工具（26 只读 + 22 写/混合；其中 `mynet_manage_exit_domains` 拆分为 `local.accel.domains.list` 与 `local.accel.domains.manage`，`manage_network_monitor` 拆分为 `network.monitor.get` 与 `network.monitor.configure`，另预留 `local.accel.domains.batch` 承接 AS11 批量域名）
  - `mynet_gui` 全部 45 个 BYO 工具（38 静态 + 12 动态标签去重）、7 个 `REPAIR_ACTIONS` 修复动作、30 个 `ActionProposalKind`（含 25 个云端提案 + 5 个本机/远端提案）
- **三端投影规则**：
  1. **`mynet_agent` `/mcp`**（`mynetd/localapi/mcp_action_registry.go` + `mcp_api.go`）：
     - `tools/list` 保留旧工具名兼容外部 MCP 客户端，同时投影 `action_id`、`action_version`、`access`、`risk_level`、`scope`、`target_binding`、`confirmation_policy` 及混合工具的 `read_action_id`/`write_action_id`；
     - 新增 `actions/list` JSON-RPC 方法返回版本化注册表投影；
     - `tools/call` 统一经 `resolveMCPAction` 解析旧工具名与规范 `action_id`，未知工具/未知动作一律返回 `code: "unknown_action"` 拒绝，非本机 MCP 动作返回 `code: "unsupported_action"` 拒绝；
     - 写操作限流（`mcp:mutate`）与 `_owner` 注入均按解析后的规范动作生效，防止通过 `action_id` 绕过限流或归属校验。
  2. **`mynet_gui`**（`src/services/ai/actionRegistry.ts` → `localToolBridge.ts` / `actionProposals.ts` / `repairActions.ts`）：
     - 前端消费注册表投影生成 `LOCAL_AI_TOOL_LABELS`、`MCP_DELEGATED_LOCAL_TOOLS`、`networkWrites`、`directWrites`、`previewTools`、`VALID_PROPOSAL_KINDS`、`DANGER_PROPOSAL_KINDS` 与 `REPAIR_ACTIONS` 元数据；
     - `discoverByoTools` 经 `projectMcpToolsFromRegistry` 过滤未知工具并拒绝服务端 `access` 与注册表写分类冲突的条目；
     - `dispatchLocalAiTool`、`previewByoTool`、`confirmByoChange`、`extractProposalFromToolResult`、`executeActionProposal`、`runRepairAction` 均拒绝未知动作/未知工具/未知提案类型。
  3. **`mynet_api`（云端动作契约预留）**：
     - 25 种云端提案动作与 12 个云端只读工具已在 `action-registry.json` 中完成 `action_id`、`access`、`risk_level` 与 `legacy_mappings` 登记，供 AS15 接入云端工具适配时直接消费。

---

## 3. 正反样本与 CI 写分类门禁

- **样本目录**：[`fixtures/assistant-v2/`](fixtures/assistant-v2/)
  - `valid/`：覆盖四对象与注册表的 12 份有效样本
  - `invalid/`：覆盖未知 `schema_version`、缺必填字段、写操作无确认策略、只读带确认、非法 `action_id`、多字段数组提问、缺 `nonce` 执行、缺 `parent_operation_id` 回滚、非法摘要、未知状态、以及写工具漏分类降级样本的 15 份反例
- **CI 校验脚本**：[`fixtures/assistant-v2/verify_contracts.py`](fixtures/assistant-v2/verify_contracts.py)（纯 Python 3 标准库，无外部依赖）
  - 校验全部 5 份 Schema、全部正反样本、`action-registry.json` 语义不变量；
  - 跨仓扫描 `mynet_agent`（`mcp_api.go` / `mcp_tasks.go`）与 `mynet_gui`（`localToolBridge.ts` / `actionProposals.ts` / `repairActions.ts` / `actionRegistry.ts`），**任一写工具或写分支未分类、或被降级为只读，CI 必须失败**；
  - 内置负向变异自测，验证移除或降级写工具时门禁必然报错退出；
  - 已接入 `mynet_ctl/Makefile` 的 `test` 目标。

---

## 4. 与 AS04 的边界

AS03 仅固化四对象契约、统一动作注册表、三端投影、未知拒绝、旧工具映射与 CI 写分类门禁，**完整保留现有确认与安全守卫**（`run_upgrade` 的 `confirm=true` 与远端参数拦截、`remote_upgrade`/`rollback_operation` 的 `operation_id`+`_owner`+`confirm=true`、`mynet_write_share_file` 路径与开关守卫、`run_local_repair` 白名单、`withSecurity` Host/Origin 防护、脱敏、`localToolBridge.ts` 的 `api_token` 拦截与 `previewByoTool`/`confirmByoChange`、`actionProposals.ts` 的 `confirmed===true`、`repairActions.ts` 的 `assertActionAllowed`）。服务端一次性可信确认令牌消费与强制拦截归 AS04。
