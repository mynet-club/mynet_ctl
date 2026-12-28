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

## 2. 统一动作注册表 SSOT 与GUI 与 MCP 投影

- **注册表 Schema**：[`schemas/action-registry-v1.schema.json`](schemas/action-registry-v1.schema.json)
- **注册表 SSOT**：[`schemas/action-registry.json`](schemas/action-registry.json)（`schema_version: "1.0.0"`，registry_version 1.1.0，共 95 个规范动作）
- **覆盖范围**：
  - `mynet_agent` `/mcp` 全部 51 个工具（29 只读 + 22 写/混合；其中 `mynet_manage_exit_domains` 拆分为 `local.accel.domains.list` 与 `local.accel.domains.manage`，`manage_network_monitor` 拆分为 `network.monitor.get` 与 `network.monitor.configure`，另预留 `local.accel.domains.batch` 承接 AS11 批量域名）
  - `mynet_gui` 静态工具名与动态网络标签合计 53 个，修复动作 7 个，提案类型 37 个。实际可见集合取决于设备能力和入口权限。
- **GUI 与 MCP 投影规则**：
  1. **`mynet_agent` `/mcp`**（`mynetd/localapi/mcp_action_registry.go` + `mcp_api.go`）：
     - `tools/list` 保留旧工具名兼容外部 MCP 客户端，同时投影 `action_id`、`action_version`、`access`、`risk_level`、`scope`、`target_binding`、`confirmation_policy` 及混合工具的 `read_action_id`/`write_action_id`；
     - 新增 `actions/list` JSON-RPC 方法返回版本化注册表投影；
     - `tools/call` 统一经 `resolveMCPAction` 解析旧工具名与规范 `action_id`，未知工具/未知动作一律返回 `code: "unknown_action"` 拒绝，非本机 MCP 动作返回 `code: "unsupported_action"` 拒绝；
     - 写操作限流（`mcp:mutate`）与 `_owner` 注入均按解析后的规范动作生效，防止通过 `action_id` 绕过限流或归属校验。
  2. **`mynet_gui`**（`src/services/ai/actionRegistry.ts` → `localToolBridge.ts` / `actionProposals.ts` / `repairActions.ts`）：
     - 前端从注册表投影解析工具、修复动作和提案。BYO 保留独立的执行范围及预览适配器，MCP 注册工具不会自动扩大 BYO 权限。
     - `discoverByoTools` 经 `projectMcpToolsFromRegistry` 过滤未知工具并拒绝服务端 `access` 与注册表写分类冲突的条目；
     - `dispatchLocalAiTool`、`previewByoTool`、`confirmByoChange`、`extractProposalFromToolResult`、`executeActionProposal`、`runRepairAction` 均拒绝未知动作/未知工具/未知提案类型。
  3. **`mynet_api` 用户工具与正式业务接口**
     - 13 个工具中，12 个查询和 1 个提案构造器都按登录用户执行。27 类云端提案由 GUI 明确确认后调用正式 REST 接口。云端工具不得直接写入业务状态。
     - `create_pairing_code` 和 `disconnect_pair` 属于高风险提案。客户端用实际参数展示设备 ID，确认目标变化时拒绝提交。配对码仅在本机弹窗显示。解除设备对保留好友，配置已生成与两端已应用分别表述。
     - `mynet_user_acceleration_devices` 与本机 `get_acceleration_devices` 复用设备授权发现。出口恢复和 DNS 健康分别通过本机 `get_exit_health` 与 `get_smart_gateway_state` 核实。旧版缺少工具时不推断结果。
     - 交付前同时核对服务注册、已登录白名单、进度与 GUI 标签、提案类型、执行分支和风险分类。见 [AI 能力维护规范](../AGENTS.md#113-新增变更或下线业务时同步核对-ai-能力)。

---

## 3. 正反样本与 CI 写分类门禁

三个仓库按原名放在同一父目录。修改 CTL 注册表后，在 mynet_ctl 下运行以下命令。第一条更新两个相邻仓库的生成文件，第二条仅检查，缺仓或投影内容不一致时失败。

```sh
python3 docs/knowledge-base/spec/fixtures/assistant-v2/project_actions.py --write
python3 -B docs/knowledge-base/spec/fixtures/assistant-v2/verify_contracts.py
```

Go 通过 embed 加载静态投影，GUI 从本仓导入 JSON。三仓提交应成组验收。写分类降级反例满足结构 Schema，在跨仓语义检查中拒绝。

- **样本目录**：[`fixtures/assistant-v2/`](fixtures/assistant-v2/)
  - `valid/`：覆盖四对象与注册表的 12 份有效样本
  - `invalid/`：覆盖未知 `schema_version`、缺必填字段、写操作无确认策略、只读带确认、非法 `action_id`、多字段数组提问、缺 `nonce` 执行、缺 `parent_operation_id` 回滚、非法摘要、未知状态、以及写工具漏分类降级样本的 14 份反例
- **CI 校验脚本**：[`fixtures/assistant-v2/verify_contracts.py`](fixtures/assistant-v2/verify_contracts.py)（纯 Python 3 标准库，无外部依赖）
  - 校验全部 5 份 Schema、全部正反样本、`action-registry.json` 语义不变量；
  - 跨仓扫描 `mynet_agent`（`mcp_api.go` / `mcp_tasks.go`）与 `mynet_gui`（`localToolBridge.ts` / `actionProposals.ts` / `repairActions.ts` / `actionRegistry.ts`），**任一写工具或写分支未分类、或被降级为只读，CI 必须失败**；
  - 内置负向变异自测，验证移除或降级写工具时门禁必然报错退出；
  - 已接入 `mynet_ctl/Makefile` 的 `test` 目标。

---

## 4. 与 AS04 的边界

AS03 仅固化四对象契约、统一动作注册表、GUI 与 MCP 投影、未知拒绝、旧工具映射与 CI 写分类门禁，**完整保留现有确认与安全守卫**（`run_upgrade` 的 `confirm=true` 与远端参数拦截、`remote_upgrade`/`rollback_operation` 的 `operation_id`+`_owner`+`confirm=true`、`mynet_write_share_file` 路径与开关守卫、`run_local_repair` 白名单、`withSecurity` Host/Origin 防护、脱敏、`localToolBridge.ts` 的 `api_token` 拦截与 `previewByoTool`/`confirmByoChange`、`actionProposals.ts` 的 `confirmed===true`、`repairActions.ts` 的 `assertActionAllowed`）。服务端一次性可信确认令牌消费与强制拦截归 AS04。
