# AS01 现状盘点：MyNet 智能助手入口、MCP 写工具、表外路径与云端/BYO 边界

> 2026-12-18 · AS01 交付报告 · 分支 `codex/as01-inventory` · [设计定稿](assistant-v2.md) · [动作与确认清单](assistant-v2-actions.md) · [开发与验收](assistant-v2-plan.md) · [交接基线](assistant-package-baseline-20261218.md)
>
> 脱敏证据目录：[`as01-inventory-evidence/`](as01-inventory-evidence/)（含 [`mcp-registry-diff.json`](as01-inventory-evidence/mcp-registry-diff.json)、[`isolated-probe-output.txt`](as01-inventory-evidence/isolated-probe-output.txt)、[`live-readonly-probe.txt`](as01-inventory-evidence/live-readonly-probe.txt)）。

---

## 0. 八仓起点核对与盘点范围

### 0.1 八仓基线核对

按 [`assistant-package-baseline-20261218.md`](assistant-package-baseline-20261218.md) 核对，八仓 `main` 起点与交接表完全一致：

| 仓库 | 跟踪远端 | 基线 Commit ID | 工作树状态 |
|---|---|---|---|
| `mynet_ctl` | `github` | `b070e7908321bf4a68d92a42754a8bac976c30ef`（父提交 `02b0e5292e49350a2d9e27dd175b231c40108522`） | 独立 worktree `.wt-as01/mynet_ctl`，分支 `codex/as01-inventory` |
| `mynet_agent` | `origin` | `201896d01e392736b0d811222aa1f10bd87295ad` | 只读，干净 |
| `mynet_gui` | `origin` | `3f49894ef12e423cd42632f16df483e0b21a8197` | 只读，干净 |
| `mynet_api` | `origin` | `9e54eb50b8c530c41284a009bddf57ebd4fef8be` | 只读（`.deployment-info.tmp` 未读取） |
| `mynet_desktop` | `origin` | `249780257a61b48cab7115d273629b45e0d18ee1` | 只读，干净 |
| `mynet_openwrt` | `github` | `5075659bbdd02704299e7f1b109c9db34af687b8` | 只读，干净 |
| `mynet_gnb` | `github` | `9dd71bccaceb539b1ea863cdfc3fdc99bdcd8b0c` | 只读，干净 |
| `mynet_utc` | `github` | `4e6ce5400afc006230d235193d46b1da65c334f8` | 只读（`.mcp.json` 未读取） |

### 0.2 盘点方法与红线遵守

- **业务仓只读**：未修改任何业务仓源码、配置或测试。
- **零设备变更、零外部模型调用**：本机 `127.0.0.1:8096` 仅执行 `GET` 与只读 `tools/list` / `tools/call`；写路径与多问载荷验证全部在 `/tmp/as01-probe-*` 临时 `MYNET_HOME` 与 `127.0.0.1:18096` 隔离 `mynetd -console` 实例中完成。
- **证据分级**：本文严格区分「代码静态分析」「自动化单元/集成测试」「隔离模拟探针」「真实只读端点实测」与「未验证项」。

---

## 1. 现有功能、入口与调用链全景清单

### 1.1 全部交互入口与布局挂载

| 入口 | 路由范围 | 挂载组件与位置 | 模型来源 | 工具/动作通道 | 持久化 |
|---|---|---|---|---|---|
| 极致版（`/lite`） | `/lite`（`mynet_gui/src/router/routes.ts:16-27`） | `ExtremeLayout.vue:51-64` → `<LocalByokAiAssistant ui-mode="lite" />` | 仅 BYO（不挂 `UserAiAssistant`） | `localToolBridge.ts`（优先 `/mcp`，部分回退 LocalAPI + 4 个云端只读 + 本地 KB） | `localStorage`（配置/用量/50 条纯文本历史）+ `sessionStorage`（sessionKey/巡检 task_id） |
| 专业版本机（`/local/*`） | `/local/*`（`routes.ts:30-54`） | `LocalLayout.vue:212-225` → `<LocalByokAiAssistant />`（未传 `ui-mode`） | 仅 BYO | 同上 | 同上 |
| 本机诊断页（`/local/diagnostics`） | `/local/diagnostics`（`routes.ts:51`） | `LocalDiagnosticsPage.vue:10-17, 308-316` → `<UserAiAssistant context-snapshot action-markers />`（同时叠加 `LocalLayout` 的 `LocalByokAiAssistant`） | 云端 `user-ai`（流式 `/ai-stream/chat` 或同步 `/api/v1/user-ai/ask`） | 服务端 SSE 工具 + `[[action:<id>]]` 按钮 → `repairActions.ts` → `POST /api/v1/command` | 纯内存（卸载清空） |
| 用户面云端（`/cloud/*`） | `/cloud/*`（`routes.ts:118-333`） | `MainLayout.vue:273-287` → `<UserAiAssistant />`（按钮 `v-if="user"`，组件无 `v-if`） | 云端 `user-ai` | 服务端 SSE 工具（12 个 `mynet_user_*` + `knowledge_search`）+ `mynet_user_propose_action` → `actionProposals.ts` 直调 22 个云端 REST 写接口 | 纯内存（卸载清空） |
| 本机首页配置卡 | `/local/home`（`routes.ts:35`） | `LocalHomePage.vue:193-230` → `<ByokConfigDialog />` | 无对话抽屉 | 仅配置 BYOK 与展示 Token 用量 | 同 BYO |
| 外部 MCP（HTTP / stdio） | `POST /mcp`、`mynet mcp serve --stdio`（`mynet_agent/mynetd/localapi/mcp_api.go:124-126, 319-469`；`mynet/cmd_mcp.go:19-96`） | `mynetd` 内置 Streamable HTTP JSON-RPC 2.0（v1.1.0，48 工具） | 外部 MCP 客户端自带 | 直接调用 `mynetd` 48 个 MCP 工具（22 写 / 26 读） | 内存任务/操作表 + `network-history.json` |
| 桌面宿主与托盘 | Tauri v2 单窗口 `"main"`（`mynet_desktop/app/src-tauri/src/lib.rs:148-161`） | 冷启动页 `tauri://localhost/index.html` 探测 `127.0.0.1:8096` 后 `window.location.replace` 跳转 `http://127.0.0.1:8096/gui/lite`（`app/ui/app.js:93, 145`） | 无内置模型 | 托盘菜单（`tray.rs:339-502`）直调 LocalAPI；远程 GUI 仅获 `desktop-updates` 权限（`capabilities/local-updates.json:1-8`） | 无对话持久化 |

### 1.2 极致模式（`lite`）与专家模式（`pro`）的实际交互差异

`lite` / `pro` 仅作用于 `LocalByokAiAssistant.vue`（`UserAiAssistant.vue` 无 `uiMode` 概念）：

| 维度 | 极致模式（`lite`） | 专家模式（`pro`） | 代码证据 |
|---|---|---|---|
| 挂载与模式判定 | `ExtremeLayout.vue:64` 显式传 `ui-mode="lite"`；`allowProNavigation` 初始 `false` | `LocalLayout.vue:225` 不传 `ui-mode`，按 `isLiteRoutePath(route.path)` 判为 `'pro'`；`allowProNavigation` 初始 `true` | `LocalByokAiAssistant.vue:485-515`；`liteNavigation.ts:3-34` |
| UI 界面与快捷按钮 | **与 `pro` 零差异**（模板无任何 `currentUiMode === 'lite'` 分支；`shortcuts` 与 `quickQuestions` 相同） | 同左 | `LocalByokAiAssistant.vue:1-484, 596-601, 835-839` |
| 工具集合 | **与 `pro` 零差异**（`discoverByoTools` 与 `upgradeIntent`/`remoteIntent` 过滤不区分模式） | 同左 | `LocalByokAiAssistant.vue:1190-1204` |
| System Prompt | 追加静默导航约束（不主动给 `/local/*`、`/cloud/*` 链接），新手引导第 1 条改为留在当前界面完成配对/加设备/共享/出口/更新 | 列出完整控制台路径（`/auth/register`、`/cloud/ip-resources`、`/cloud/nodes`、`/local/node`、`/cloud/social/friends`、`/cloud/routes/friends`、`/cloud/services`、`/local/acceleration/proxy`） | `byokChat.ts:437-471` |
| 导航拦截 | `uiMode === 'lite' && !allowProNavigation` 时拦截所有非 `/lite*` 路由（覆盖斜杠路由命令、推荐按钮、Markdown 内链），弹 `$q.notify` 并强制回 `/lite`；用户说「切到专业模式」后解锁 | 放行全部站内路由 | `liteNavigation.ts:74-91`；`LocalByokAiAssistant.vue:517-533, 658-672, 820, 1038, 1133-1137` |
| 斜杠命令与 `/list` | `matchSlashCommands` 与 `pro` 相同（`/guide` 文案仍写「建 IP 资源池、配置节点与密钥」）；`buildCommonActionGroups('local', 'lite')` 将 6 个控制台路由替换为 prompt 按钮 + `/lite`；`buildFollowUpSuggestions` 过滤非 `/lite` 路由 | 完整控制台直达路由 | `slashCommands.ts:63, 177-363, 465-477` |
| 会话状态 | **双实例割裂**：`ExtremeLayout` 与 `LocalLayout` 各自挂载独立 `LocalByokAiAssistant` 实例，切换 `/lite` ↔ `/local/*` 时旧实例卸载（`onBeforeUnmount` 中止流），新实例仅从 `localStorage` 恢复纯文本历史，全部内存态（`proposals`、`inputForms`、`network`、`toolTraces`、`actionGroups`、`suggestions`、`remaining`、`lastPath`、`localSnapshot`）丢失 | 同左 | `ExtremeLayout.vue:64`；`LocalLayout.vue:225`；`LocalByokAiAssistant.vue:558-576, 1532-1540` |

### 1.3 多条件一次性询问的产生原因

经源码与隔离探针实测，当前一次性抛出 3–6 个问题由 **四层设计叠加** 造成：

1. **后端 MCP 工具一次性返回全部缺失字段数组**：`remote_deploy_node`（`mcp_remote_deploy.go:139-204`）、`remote_set_gateway_dns`（`mcp_remote_extra.go:163-224`）、`remote_deploy_openwrt`（`mcp_remote_extra.go:466-530`）、`remote_check_health`（`mcp_remote_health.go:164-201`）、`diagnose_network_tuning`（`mcp_kb_troubleshoot.go:343-374`）在参数不全时，直接构造包含全部缺失字段的 `questions: [...]` 数组返回 `needs_input: true`。隔离探针实测空参调用分别返回 **5 / 5 / 5 / 4 / 3 个问题**（见 [`isolated-probe-output.txt`](as01-inventory-evidence/isolated-probe-output.txt)）。
2. **前端 Tool Bridge 原样透传数组**：`mynet_gui/src/services/ai/localToolBridge.ts:933-939` 收到 `parsed.needs_input === true` 后，将整个 `parsed.questions` 数组原封不动装入 `inputForm.questions`，无优先级排序、无单题切片。
3. **UI 组件全量平铺 + 自动预选**：`mynet_gui/src/components/ai/InteractiveQuestionsCard.vue:9` 用 `v-for="q in form.questions"` 一次性渲染全部字段；`:102-110` 一次性预填所有默认值并对必填 `select` 自动选中 `options[0]`；`:149-171` 要求全部必填项同时填完才允许点击唯一「提交并继续」按钮，一次性打包 `answers` 提交。组件内无单题步进状态机，且硬编码了 `remote_check_health`/`port`/`api_port`/`target`/`node_name`/`node_id`/`exit_node_id`/`gateway_ip`/`dns_ip` 校验规则（`:118-160`）。
4. **System Prompt 强制空参调表单且缺乏单问约束**：`byokChat.ts:464` 与 `localToolBridge.ts:277, 302, 323` 强制要求模型在用户表达远程安装/设网关意图时「哪怕没给任何参数，第一步也必须立即传 `{}` 调工具以弹出交互式表单卡片」；而对非表单类工具（如 `remote_upgrade`、`diagnose_connection`、一般排障），`byokChat.ts` 无「每轮最多只问 1 个问题」约束（反而 `:458-459` 写「给出 1～2 个明确下一步」）。此外，`UserAiAssistant.vue` 完全未接入 `InteractiveQuestionsCard`。

### 1.4 当前会话管理与设备目标隔离

| 场景 | 当前实现事实 | 代码证据 | 风险 |
|---|---|---|---|
| 存储键作用域 | `mynet_local_byok_ai_v1`（含明文 `apiKey`）、`mynet_local_byok_history_v1`（50 条纯文本）、`mynet_local_byok_usage_v1`、`mynet_public_kb_*`、`mynet.byo.notice.v1` 全部为**同源全局共享**，不按账号/租户/设备/模式分键 | `byokChat.ts:126-129, 251-346`；`publicKbSync.ts:56-58`；`LocalByokAiAssistant.vue:895` | 同浏览器换号/切租户直接暴露上一账号对话历史与 BYOK Key |
| 内存态与缓存 | `UserAiAssistant.vue:364-376`（`messages`/`conversationId`/`toolTraces`）、`LocalByokAiAssistant.vue:558-576, 828-845`（`proposals`/`inputForms`/`lastPath`/`localSnapshot`）、`localToolBridge.ts:758`（`cloudCache` 15s TTL）、`userAiChat.ts:246`（`tenantSlugCache`）均不随租户/账号切换清理 | `UserAiAssistant.vue:364-376`；`LocalByokAiAssistant.vue:558-576`；`localToolBridge.ts:758-799`；`userAiChat.ts:246-268` | 切租户后 15 秒内云端只读工具返回旧租户缓存；`UserAiAssistant` 继续携带旧 `conversationId` 与新 `X-Tenant-ID` 请求 |
| 登出清理 | `stores/auth.ts:304-350`（`logout`）、`boot/auth.ts:166-184`（`onAuthExpired`）均未清理任何 AI 存储键或缓存；`MainLayout.vue:287` 的 `<UserAiAssistant>` 无 `v-if="user"` | `stores/auth.ts:304-350`；`MainLayout.vue:287` | 登出后内存对话与 `conversationId` 仍驻留 |
| 设备切换 | `ExtremePage.vue:55-56, 1145-1147, 1241-1243` 的 `selectedDevice` 仅存于页面内部，**未传给 `ExtremeLayout.vue:64` 的 `LocalByokAiAssistant`**；两个助手均无显式目标设备选择器 | `ExtremePage.vue:55-56`；`ExtremeLayout.vue:64` | 助手对当前选中设备完全无感知 |
| 设备改名与快照刷新 | `LocalByokAiAssistant.vue:1517` 在抽屉打开时调用 `refreshLocalSnapshot()`（拉取 `nodeStatus`/`status`/`utc`/`listCloudNodes`），但 `localContext.ts:68-104` 未纳入 `node_id`/`overlay_ip`/`peers`，且云端节点列表（最多 12 个）拼在 4000 字符截断之后（`:760-765`）；`LocalLayout.vue:418-431` 每 5 分钟 `mergePersistedNames` 只增不删 | `LocalByokAiAssistant.vue:735-774, 1510-1522`；`localContext.ts:68-104`；`LocalLayout.vue:418-431` | 改名/删除节点长期残留旧名；云端节点列表不受长度上限约束 |
| IP 复用与目标绑定 | 仅 `remote_upgrade` 在 `LocalByokAiAssistant.vue:911-918` 用正则提取当前提问 IPv4 覆写 `args.target`；`lastPath`（`:842, 922-925, 935-937, 1165`）跨设备/跨租户残留；其余远端写工具无主机指纹/节点 ID 绑定 | `LocalByokAiAssistant.vue:842, 911-937, 1165` | IP 复用或追问「另一台」时可能误操作错误主机 |
| 多窗口/多标签页 | `localStorage` 历史与用量无 `storage` 事件与并发保护；`sessionOnly=true` 时 Key 存 `sessionStorage` 而 `localStorage` 仍标 `sessionOnly:true`，新标签页丢 Key；`mynet.byo.active-audits.v1` 存 `sessionStorage` 关页即丢 | `byokChat.ts:199-218, 254-295`；`LocalByokAiAssistant.vue:840, 867` | 多标签页互相覆盖历史与 Token 计数 |

### 1.5 三条核心业务链路完整调用链

#### 链路 A：DNS 加速开关（开启 / 关闭）

```text
[入口 1: BYO 助手]
LocalByokAiAssistant.vue:1285 → previewByoTool('set_local_acceleration', raw) (localToolBridge.ts:1725)
  → 拦截 directWrites (localToolBridge.ts:1722, 1733-1748) → 生成 byo_local_change 提案卡（无预检、无当前状态对比）
  → 用户勾选确认 → onExecuteProposal (LocalByokAiAssistant.vue:1430) → confirmByoChange (localToolBridge.ts:1757)
  → dispatchLocalAiTool (localToolBridge.ts:1214) → tryCallLocalMcpTool('set_local_acceleration', {enabled, dns_enabled, confirm:true})
  → POST http://127.0.0.1:8096/mcp (mcp_api.go:527-563)
  → GET /api/v1/acceleration → 合并 enabled/dns_enabled → PUT /api/v1/acceleration (acceleration_api.go:229-284)
      [校验 NormalizeDesktopDomains + ValidateDNSSplit + DNSSources 非空 → 写 proxy_intent.json]
  → POST /api/v1/acceleration/apply (acceleration_api.go:286-305)
      [wanted = Enabled && DNSEnabled → applyDesktopHook(wanted) (acceleration_api.go:456-473)]
  → s.Ops(["proxy", "dns-hook", "start"|"stop"]) (mynet/proxy_dns_hook.go:1232-1545)
  → 返回 {success:true, enabled, dns_enabled, message}（未回读 /api/v1/acceleration/status 运行态）

[入口 2: 云端助手提案]
UserAiAssistant.vue:686 → extractProposalFromToolResult (actionProposals.ts:236)
  → 用户点击确认 → onExecuteProposal (UserAiAssistant.vue:755，无互斥锁/无状态校验)
  → executeActionProposal('local_acceleration_toggle') (actionProposals.ts:457-471)
  → 直调 localApi.getAcceleration() → putAcceleration() → applyAcceleration()（绕过 /mcp）

[入口 3: 页面 / 托盘直连]
LocalAccelerationPage.vue:935-960 / ExtremePage.vue:1634-1656 / mynet_desktop tray.rs:339-502
  → 直调 PUT /api/v1/acceleration + POST /api/v1/acceleration/apply（托盘无二次确认）
```

**关键缺口**：
1. `mcp_api.go:527-563` 不校验 `confirm=true`（隔离探针实测无 `confirm` 直接 200 落盘），且 `PUT /api/v1/acceleration` 落盘先于 `apply`，若 `apply` 失败则配置与运行态分裂。
2. `applyDesktopHook`（`acceleration_api.go:456-473`）仅比对 `current == wanted`（`state=running || active=true`），不校验 `dns_overridden`/`waiting_tunnel`/`failed` 或 `exit_probe`；`set_local_acceleration` 返回前未回读 `/api/v1/acceleration/status`。
3. `previewByoTool` 未做无变化检测（目标态已满足仍弹确认卡）且未说明 `dns_enabled` 联动与保留规则。

#### 链路 B：批量域名（添加 / 删除 / 列表）

```text
[入口 1: MCP 工具 mynet_manage_exit_domains]
mcp_api.go:214-224, 638-691
  → action=="list": GET /api/v1/acceleration/domains (acceleration_api.go:30-96)
      [返回 cloud_domains, custom_domains, cloud_direct, custom_blocked, blocked_enabled, blocked_count, version]
  → action=="add"|"remove":
      仅接受单个字符串 domain（不支持数组；隔离探针实测传 domains:[...] 报 "domain is required"）
      → GET /api/v1/acceleration → 读 custom_domains → 增删单条 → PUT /api/v1/acceleration
      → 不调用 POST /api/v1/acceleration/apply（依赖 dns-hook 10s 轮询热刷新，proxy_dns_hook.go:1042-1064）
      → 不校验 cloud_domains 覆盖、custom_blocked 冲突、无版本乐观锁

[入口 2: LocalAPI PUT /api/v1/acceleration]
acceleration_api.go:238-284 → domain.NormalizeDesktopDomains (shared/domain/desktop_acceleration.go:45-65)
  → 正则 ^(?:\*\.)?(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$
  → 任一项非法即整批 400 INVALID_DOMAIN（隔离探针实测 ["good.com","https://bad..domain"] 整批拒绝，无逐项差异）
  → 整数组覆盖写盘，无 revision/etag 并发检查（隔离探针实测后写静默覆盖前写）

[入口 3: 页面直连]
LocalAccelerationPage.vue:1021-1048 / ExtremePage.vue:1639-1646 → store.applyAcceleration(draft)
  → PUT /api/v1/acceleration + POST /api/v1/acceleration/apply
```

#### 链路 C：GNB 升级（本机升级 & 远端升级）

```text
[本机 GNB 升级]
1) MCP: run_upgrade (mcp_api.go:289-301, 812-840)
   → 校验 confirm==true + upgradeToolArgs（仅允许 component/channel/confirm）
   → POST /api/v1/upgrade/run (upgrade_api.go:184-206) → s.UpgradeRun(channel, component)
   → mynet/cmd_update.go:106-269 → upgrade.FetchProductsPartial → upgrade.InstallWith (mynet/upgrade/install.go:125-304)
      [下载 → 磁盘空间预检 → SHA256 → Ed25519 验签 → 解包 → GNB 四件套齐全校验 → BeginPending → 备份 → 原子替换 → gnbHealthCheck → 失败回滚]
   → 注意：POST /api/v1/upgrade/run 本身无 confirm 校验（隔离探针实测直接进入 UpgradeRun）
   → 注意：localToolBridge.ts:136 仅允许 ['all','agent','mynet','gnb','utc']，漏掉 agent 支持的 align/tray/tips_kb

2) 远端 GNB 升级: remote_upgrade (mcp_operations.go:132-262)
   → component=="gnb"|"utc"|"align" 分支 (mcp_operations.go:148-179, 214-250)
   → SSH 执行 `mynet update --check --component gnb` 预检 → 注册内存 op (kind="subtool_upgrade", 10min TTL)
   → confirm=true + operation_id + owner 匹配 → SSH 执行 `mynet update --component gnb`
   → 返回 state="verified", completed=true（未校验节点身份/公钥指纹/存储连续性，未校验隧道与路由恢复）
   → 对比 component=="agent" 分支 (mcp_operations.go:180-199, 251-299)：走 `mynet update --guarded preview/apply/inspect`（Linux）或 `routerGuard`（OpenWrt x86_64），校验 node_id/public_fingerprint/storage_id 连续性并支持 verify_operation / rollback_operation
```

### 1.6 全部 48 个 MCP 工具与 22 个写工具逐项核对

完整 48 项机器可读清单见 [`mcp-registry-diff.json`](as01-inventory-evidence/mcp-registry-diff.json)。其中 **22 个写工具**（对应 `mynet_agent/mynetd/localapi/mcp_api.go:30-49` 的 `mcpMutatingTools`）逐项核对如下：

| # | 工具 ID | 中文标题 | 服务端确认闸 | 目标绑定 | 幂等/防重放 | 回滚/恢复 | 现有测试 | 主要缺口 |
|---|---|---|---|---|---|---|---|---|
| 1 | `set_local_acceleration` | 开关本机域名加速 | **无** | 本机 | 无（重复写盘+apply） | 无 | `mcp_api_test.go`（未测） | 无服务端确认、无预检/无变化检测、未回读运行态 |
| 2 | `set_local_utc_relay` | 启停个人加密中转 | **无** | 本机 | 无 | 无 | `mcp_api_test.go`（未测） | 无服务端确认、无资源/共享范围预检 |
| 3 | `run_local_repair` | 执行本机网络修复 | **无** | 本机 | 无 | 无 | `mcp_api_test.go:157-181` | 无服务端确认、无操作记录与复测 |
| 4 | `mynet_manage_exit_domains` | 管理自定义分流域名 | **无**（`list` 只读，`add`/`remove` 写） | 本机 | 无（读改写竞态） | 无 | `mcp_api_test.go:183-213` | 仅单域名、不触发 apply、不查云端覆盖/拦截冲突、无版本锁 |
| 5 | `mynet_write_share_file` | 写入共享目录文件 | **无** | 本机共享目录 | 无（直接覆盖） | 无 | `share_api_test.go` | 无服务端确认、无覆盖前备份与恢复 |
| 6 | `set_upgrade_config` | 修改自动更新策略 | **无** | 本机 | 幂等写 | 无 | `mcp_api_test.go:298-307` | 无服务端确认、无生效范围说明 |
| 7 | `run_upgrade` | 执行版本升级 | 仅 `confirm=true` 布尔 | 本机（拒远端参数） | 无 `plan_id`/幂等键 | 看门狗自动回滚 + `get_upgrade_status` | `mcp_api_test.go:309-365` | 无 `plan_id`/`generation`/`transaction_id`、无排队后自动核验闭环 |
| 8 | `node_create` | 新建云端节点 | **无** | 当前登录租户 | 无（重复建节点） | 无 | `mcp_lifecycle_test.go` | 无服务端确认、未接入 GUI BYO |
| 9 | `node_issue_claim_token` | 签发一次性认领凭证 | **无** | 指定 `node_id` | 每次签发新 token | 10min 自动过期 | `mcp_lifecycle_test.go` | 无服务端确认、返回明文 `claim_token` 进模型上下文、未接入 GUI BYO |
| 10 | `node_claim` | 认领并绑定节点 | 仅 `confirm=true` 布尔 | 本机 + `node_id`/`token` | 无 | `config_use` 切回（token 路径重建私钥不可逆） | `mcp_lifecycle_test.go` | 无一次性授权消费、未接入 GUI BYO |
| 11 | `config_use` | 切换节点配置上下文 | **无** | 本机 | 幂等 | 手动切回 | `mcp_lifecycle_test.go` | 无服务端确认、未接入 GUI BYO |
| 12 | `set_gateway_proxy` | 配置旁路网关分流策略 | 仅 `confirm=true` 布尔 | 本机 | 无 | 无 | `mcp_remote_deploy_test.go` | 无一次性授权消费、无失联风险提示与回读 |
| 13 | `remote_deploy_node` | 远程安装 Linux 节点 | 仅 `confirm=true` 布尔 | SSH/Orb 目标 | 无（重复安装/建节点） | 无 | `mcp_remote_deploy_test.go` | 无一次性授权消费、无主机指纹绑定、无幂等键 |
| 14 | `remote_set_gateway_dns` | 远程设置网关与 DNS | 仅 `confirm=true` 布尔 | SSH/Orb 目标 | 备份仅首次写 | 手工读 `/etc/mynet-gw-backup.json` | `mcp_remote_extra_test.go` | 无一次性授权消费、无结构化恢复工具、无管理连接失联保护 |
| 15 | `remote_deploy_openwrt` | 远程安装 OpenWrt 路由器 | 仅 `confirm=true` 布尔 | SSH 目标 | 无 | 无 | `mcp_remote_extra_test.go` | 无一次性授权消费、无主机指纹绑定 |
| 16 | `apply_network_tuning` | 执行网络调优与修复 | 本机 PMTU 需 `operation_id`；其余 7 项仅 `confirm=true` | 本机或 SSH/Orb | 仅本机 PMTU 有 `operation_id` | 仅本机 PMTU 可 `rollback_operation`；其余仅文本 `rollback_hint` | `mcp_kb_troubleshoot_test.go` | 7/8 动作无 `operation_id` 与结构化回滚 |
| 17 | `contribute_kb_case` | 沉淀排障经验到知识库 | 仅 `confirm=true` 布尔 | 本机 `kb_contributions/` | 按日期+slug 覆盖 | 无 | `mcp_kb_troubleshoot_test.go` | 无一次性授权消费、无对外提交隔离 |
| 18 | `cancel_task` | 取消巡检 | **无** | `task_id` + `_owner` | 幂等 | 不可恢复 | `mcp_workflows_test.go` | 仅内存任务、无确认 |
| 19 | `manage_network_monitor` | 定期巡检设置 | 仅 `confirm=true` 布尔（带 `enabled` 时） | 本机 | 幂等 | 无 | `mcp_workflows_test.go` | 无一次性授权消费、未接入 GUI 静态表 |
| 20 | `clear_network_history` | 清理巡检历史 | 仅 `confirm=true` 布尔 | 本机 | 幂等 | **不可恢复** | `mcp_workflows_test.go` | 无一次性授权消费、未接入 GUI 静态表 |
| 21 | `remote_upgrade` | 远端原位升级 | `operation_id` + `_owner` + `confirm=true` | SSH 目标 | 单次消费（`op.state != "preview"` 拒） | Agent/OpenWrt 支持 `rollback_operation`；`gnb`/`utc`/`align` 不支持 | `mcp_workflows_test.go`、`mcp_subtool_upgrade_test.go`、`mcp_router_upgrade_test.go` | `subtool_upgrade` 缺身份连续性核验与回滚；`ops` 仅存内存重启即失 |
| 22 | `rollback_operation` | 恢复变更 | `operation_id` + `_owner` + `confirm=true` | 原操作目标 | 单次消费 | 不可再回滚 | `mcp_workflows_test.go` | 仅覆盖本机 PMTU 与远端 Agent/OpenWrt 升级 |

**26 个只读工具副作用核查**：`check_upgrade` 写升级检查时间戳元数据；`network_health_audit` 追加脱敏记录至 `network-history.json`（`mcp_network_audit.go:168`）；其余 24 项无配置/二进制/网络写副作用。

### 1.7 全部表外写操作路径清单

| 层级 | 路径与入口 | 写操作范围 | 确认机制 | 代码证据 |
|---|---|---|---|---|
| `mynet_agent` LocalAPI | `POST /api/v1/command` | 25 个 `mynet` 子命令（含 `apply`/`service`/`config`/`update`/`proxy`/`install`/`uninstall`/`auth`/`node` 等） | **无**（仅拦秘密 argv） | `mynetd/localapi/handlers.go:34-76, 106-119` |
| `mynet_agent` LocalAPI | `/api/v1/config/{mode,active,keys,prepare,connect,apply,gateway}`、`/api/v1/nodes/switch` | 切换模式/节点、生成/导入密钥、应用配置、改网关 | **无** | `config_api.go:25-35, 183-364, 434-574`；`server.go:135, 183-208` |
| `mynet_agent` LocalAPI | `/api/v1/plugin/proxy`、`/api/v1/acceleration{,/apply,/install,/blocked,/domains/refresh}` | 写代理意图、启停 DNS hook、改自定义/拦截域名、刷新云端清单 | **无** | `proxy_api.go:43, 103-219`；`acceleration_api.go:19-25, 35-305` |
| `mynet_agent` LocalAPI | `/api/v1/upgrade/{check,config,run,client-hello}` | 改升级策略、执行本机升级 | **无** | `upgrade_api.go:88-93, 95-206` |
| `mynet_agent` LocalAPI | `/api/v1/utc/{acceleration,pairs/*,sync,enroll/*}`、`/api/v1/utc/relay/{toggle,config}`、`/api/v1/policy/remote-monitor` | UTC 开关/配对/注册、个人中转启停配置、远程指令策略 | **无** | `utc_api.go:106-113, 178-419`；`utc_relay_api.go:42-44, 62-178`；`remote_monitor.go:12-52` |
| `mynet_agent` LocalAPI | `/api/v1/share/{config,serve,mount,open}`、`/api/v1/remote-desktop/{start,stop,open}`、`/api/v1/wizard/{login,logout,resolve-machine,bind-machine,auto-create}`、`/api/v1/daemon/quit` | 共享目录、远程桌面、登录/绑定/自动建节点、退出守护 | **无** | `share_api.go:28-31`；`remote_desktop_api.go:12-15`；`wizard.go:113-118`；`wizard_machine.go:22-186`；`daemon_quit.go:11-27` |
| `mynet_agent` LocalAPI | `ANY /api/v1/relay?path=...` | 透传任意白名单后端用户面写接口（自动注入 `credential.json` Bearer） | **无** | `mynetd/localapi/relay.go:28-97` |
| `mynet_gui` 助手旁路 | `actionProposals.ts` + `localToolBridge.ts` 回退分支 + `LocalDiagnosticsPage.vue` / `LocalByokAiAssistant.vue` 修复弹窗 | 直调 `runRepairAction`、4 个本机 LocalAPI 写端点、22 个云端 REST 写端点 | 前端复选框（`UserAiAssistant` 无防重入/防重放） | `actionProposals.ts:286-715`；`localToolBridge.ts:1241-1677`；`LocalDiagnosticsPage.vue:249-305`；`LocalByokAiAssistant.vue:356-387` |
| `mynet_gui` 页面直连 | `LocalAccelerationPage.vue`、`ExtremePage.vue`、`LocalSplitPage.vue`、`UpdateEntry.vue`、`LocalHomePage.vue`、`LocalNodePage.vue`、`LocalSettingsPage.vue` | 直调 `PUT /api/v1/acceleration`、`POST /api/v1/plugin/proxy`、`POST /api/v1/upgrade/run`、`POST /api/v1/command` | 页面各自弹窗（无统一授权） | `LocalAccelerationPage.vue:935-1048`；`ExtremePage.vue:1634-1656, 2028-2056`；`LocalSplitPage.vue:246-260`；`UpdateEntry.vue:207-249` |
| `mynet_api` 云端 | `app/Modules/VPN/Routes/api.php`、`app/Modules/Utc/Routes/api.php`、`POST /api/v1/system/node-claim` | 节点/路由/IP 池/服务/代理出口/好友/网络区/UTC 全部写接口 | Sanctum + `X-Device-Fingerprint`（无助手级确认令牌） | `VPN/Routes/api.php:40-331`；`Utc/Routes/api.php:20-65` |
| `mynet_desktop` 宿主 | 托盘菜单 `tray.rs` + Tauri 命令 `lib.rs:132-143` | 隧道启停、刷新路由、加速开关、检查更新、改升级配置、安装桌面更新 | 托盘**无二次确认** | `mynet_desktop/app/src-tauri/src/tray.rs:339-502`；`lib.rs:132-143` |
| `mynet_openwrt` | LuCI / `mynet` CLI | 路由器本地配置、启停、升级 | 系统登录态 | `mynet_openwrt` |

### 1.8 云端助手与 BYO 的现有实现边界

| 维度 | 云端助手（`mynet_api` + `UserAiAssistant`） | 本机 BYO（`LocalByokAiAssistant` + `byokChat` + `localToolBridge`） |
|---|---|---|
| 推理通道 | 浏览器 → `/ai-stream/chat`（本机经 `/api/v1/relay`）→ Node SSE (`127.0.0.1:9200`) → PHP `/user-ai/stream/*`；失败退 `POST /api/v1/user-ai/ask` | 浏览器直连 7 家 OpenAI 兼容供应商（`byokChat.ts:20-89`），CORS/网络失败退本机 `POST /api/v1/ai/proxy`（`ai_proxy.go:64-158`） |
| 凭据边界 | 模型 Key 仅在服务端；用户态走 Sanctum Bearer + `X-Tenant-ID`（本机由 `mynetd` 注入 `credential.json`） | 用户自带 API Key 存浏览器 `localStorage`（明文）或 `sessionStorage`（`sessionOnly`），不经过 MyNet 云端 |
| 工具面 | 12 个 `mynet_user_*`（全为 `RISK_L1` + `READ` + `actor_self` + `mynet.ai.user_read`）+ `knowledge_search`；`mynet_user_propose_action` 仅校验并构造 25 种云端提案，绝不写库 | 38 个静态工具 + 12 个动态 MCP 网络工具标签（与 48 个 `/mcp` 工具取交集，另含 7 个非 MCP 工具）；写操作经 `previewByoTool` 拦截生成提案卡或 `dry_run` 预览 |
| 配额与限流 | 服务端 `throttle:user-ai`（20/min）+ 租户配额/预算 + 主体配额 + 流式预留；前端 1s 冷却 | 前端 15/min 限流（`byokChat.ts:417`）+ 合规/私钥正则拦截（`:369-414`）+ 云端只读 12/min + 15s 缓存（`localToolBridge.ts:754-800`） |
| 会话管理 | 服务端 `user_ai_conversations`（按 `tenant_id + user_id` 隔离，90 天留存，支持列表/详情/删除）；前端仅存内存 `conversationId` | 前端 `localStorage` 存最近 50 条纯文本，无服务端会话、无账号/租户/设备隔离 |
| 写执行路径 | 前端 `actionProposals.ts:286-715` 直调 22 个云端 REST + 4 个本机 LocalAPI + 5 个 `/mcp` 工具 | 前端 `confirmByoChange`（`localToolBridge.ts:1757-1784`）+ `executeActionProposal`（`actionProposals.ts:286-715`） |

### 1.9 可直接复用的已有能力

1. **`mynet_agent` 本机执行与保护原语**：
   - `mynetd/localapi` 的 `configMutation` 互斥闸（`server.go:44`）、`withSecurity` Host/Origin 防护（`server.go:299-351`）、`rate_limit.go` 滑动窗口限流、`redactSecretsValue`/`redactSecretsString`（`mcp_lifecycle.go:111-148`）。
   - `mynet/upgrade` 的 Ed25519 验签、SHA256 校验、磁盘预检、GNB 四件套齐全校验、原子替换与看门狗回滚（`install.go:125-304`、`agent.go:90-249`）。
   - `mcp_operations.go` 的 `operation_id` + `_owner` + 单次消费 + `verify_operation` + `rollback_operation` 模式（可直接推广到全部写工具）。
   - `mcp_tasks.go` 的后台任务分页、取消、调用方隔离与重启中断标记。
   - `shared/domain/desktop_acceleration.go` 的 `NormalizeDesktopDomains` 与 `ValidateDNSSplit` 规则。
2. **`mynet_api` 云端 AI 底座**：
   - `ToolRegistry` 6 站执行咽喉（DB 一致性 → 模块开关 → 白名单 → 能力 `mynet.ai.user_read` → `actor_self` → Schema 校验与保留键剥离，`ToolRegistry.php:450-583`）。
   - `MyNetProposeActionTool` 的 25 种云端操作属主校验与风险分级逻辑（可直接作为 AS03 云端动作适配器）。
   - `UserAiConversationService::findOwned` 的 `tenant_id + user_id` 归属校验与 `PublicKbService` 公开知识库检索。
3. **`mynet_gui` 前端基础件**：
   - `dataStreamParser.ts`（Vercel AI SDK data stream 解析）、`byokChat.ts`（OpenAI SSE 解析与合规/私钥前置拦截）、`localContext.ts`（白名单+黑名单脱敏）、`publicKbSync.ts`（离线 JSONL 增量同步与中文 bigram 检索）、`liteNavigation.ts`（极致版路由裁决）、`repairActions.ts`（固定动作白名单与秘密参数拦截）。
4. **`mynet_desktop` 宿主基础件**：
   - `navigation.rs` 导航白名单、`local_api.rs` 带 `Origin` 头的回环客户端、`updater.rs` 更新源 HTTPS + minisign 校验。

### 1.10 重复实现与架构漂移清单

1. **两套完整对话抽屉**：`LocalByokAiAssistant.vue`（1717 行）与 `UserAiAssistant.vue`（934 行）重复实现节流、滚动、复制、斜杠菜单、工具胶囊、推荐按钮与样式，且已产生严重行为漂移（IME 回车保护、`controller === turn` 守卫、提案防重入、卸载中止流、按消息绑定工具轨迹仅 `LocalByokAiAssistant` 具备）。
2. **两套修复确认弹窗**：`LocalDiagnosticsPage.vue:249-305` 与 `LocalByokAiAssistant.vue:356-387`。
3. **两套提案执行路径**：`localToolBridge.ts:1757-1784`（`confirmByoChange`）与 `actionProposals.ts:286-715`（`executeActionProposal`）。
4. **两套流解析器**：`byokChat.ts:524-577`（OpenAI SSE）与 `dataStreamParser.ts:55-146`（Vercel AI SDK data stream）。
5. **两套脱敏实现**：`localContext.ts:16-49`（逐行正则）与 `localToolBridge.ts:705-752`（JSON 键名正则 + 回退 `redactDiagnosticText`）。
6. **三处 MCP URL 拼接**：`localToolBridge.ts:858-862`、`actionProposals.ts:322-323, 397-398`、`ExtremePage.vue:2135-2136`。
7. **两处云端节点拉取**：`localToolBridge.ts:803-814`（`fetchAuthenticatedCloudNodes`）与 `LocalByokAiAssistant.vue:741`（`listCloudNodes()`）。
8. **三处 `ByokConfigDialog` 挂载**：`LocalByokAiAssistant.vue:390`、`LocalHomePage.vue:230`、`UserAiAssistant.vue:260`（后者不消费 BYOK 配置）。
9. **三套工具注册表分裂**：`mynet_agent` `/mcp`（48 项）、`mynet_gui` `LOCAL_BYO_TOOLS`（38 静态 + 12 动态标签）、`mynet_api` `ToolRegistry`（12 项 + `knowledge_search`），无共享 schema 或写分类 SSOT。

---

## 2. 按 P0 / P1 / P2 分类的问题清单（按风险排序）

### 2.1 P0 问题（安全授权、隔离与核心链路阻断）

| ID | 问题摘要 | 文件行号证据 | 根因与复现依据 | 影响面 | 对应任务 |
|---|---|---|---|---|---|
| **P0-01** | `mynetd` `/mcp` 与 LocalAPI 写端点缺乏服务端可信确认与一次性授权消费 | `mynet_agent/mynetd/localapi/mcp_api.go:30-49, 527-563, 576-585, 618-628, 638-691, 740-763, 796-810`；`handlers.go:34-76, 106-119`；`upgrade_api.go:184-206`；`server.go:299-351` | 22 个 MCP 写工具中仅 `run_upgrade`/`node_claim`/`remote_upgrade`/`rollback_operation`/本机 PMTU 有服务端检查，其余 15+ 个写工具仅凭调用方传 `confirm=true` 或甚至无需 `confirm` 即可直接落盘/执行；`checkOrigin` 对无 `Origin` 头的本机进程/外部 MCP 客户端直接放行；`POST /api/v1/command` 放行 25 个子命令零确认；`POST /api/v1/upgrade/run` 零确认。**复现**：隔离 `mynetd -console` 探针无 `Origin` 头直调 `set_local_acceleration`、`mynet_manage_exit_domains`、`set_upgrade_config`、`PUT /api/v1/policy/remote-monitor`、`POST /api/v1/daemon/quit` 均返回 200 并立即生效（见 [`isolated-probe-output.txt`](as01-inventory-evidence/isolated-probe-output.txt)）。 | 外部 MCP 客户端、提示注入或任意本机进程可绕过用户确认直接修改本机配置、重启服务或触发升级 | AS03、AS04、AS05 |
| **P0-02** | `UserAiAssistant.vue` 存在双击并发执行与旧提案卡无限重放漏洞 | `mynet_gui/src/components/ai/UserAiAssistant.vue:73-80, 755-766`；`ActionProposalCard.vue:97-106` | `UserAiAssistant.vue:74-79` 未传 `:busy` 与 `local-only`；`onExecuteProposal`（`:755-766`）无 `executingProposal` 互斥锁、无 `card.status` 校验；`ActionProposalCard.vue:97` 在 `!localOnly && card.status === 'error'` 时保持按钮可点；`UserAiAssistant` 从不调用 `retireDecisions()`。 | 云端 25 类写操作（含删节点、撤代理出口、释放 IP 池）双击可并发提交两次，历史旧卡可反复重放 | AS04、AS05、AS06 |
| **P0-03** | 会话、BYOK Key 与云端缓存缺乏账号/租户/设备隔离，登出与切租户不清理 | `mynet_gui/src/services/ai/byokChat.ts:126-129, 251-346`；`localToolBridge.ts:758-799`；`userAiChat.ts:246-268`；`stores/auth.ts:304-350, 384-421`；`actionProposals.ts:678-683`；`MainLayout.vue:287` | `mynet_local_byok_history_v1`、`mynet_local_byok_ai_v1`（明文 API Key）、`mynet.byo.active-audits.v1`、`cloudCache`（15s TTL）、`UserAiAssistant` `conversationId` 均不按账号/租户/设备分键；`logout()` 与 `switchTenant()` 未清理任何 AI 状态与缓存；`actionProposals.ts:678-683` 的 `switch_tenant` 直调 `api.post('/user/tenants/switch')` 绕过 `authStore.switchTenant()`。**复现**：代码静态核对 `stores/auth.ts:304-350` 与 `localToolBridge.ts:758-799` 零清理调用。 | 同浏览器换号/切租户泄露上一账号对话历史、BYOK Key 与 15s 内旧租户云端节点/路由数据；切区后前端状态分裂 | AS06、AS08、AS09 |
| **P0-04** | 设备目标隔离缺失，切换设备/改名/IP 复用无稳定身份绑定 | `mynet_gui/src/pages/extreme/ExtremePage.vue:55-56, 1145-1147, 1241-1243`；`ExtremeLayout.vue:64`；`LocalByokAiAssistant.vue:842, 911-937, 1165` | `ExtremePage` 的 `selectedDevice` 未传给 `LocalByokAiAssistant`；两个助手均无显式目标设备上下文；`lastPath` 跨设备/跨租户残留；仅 `remote_upgrade` 有 IPv4 正则覆写，其余远端写工具（`remote_deploy_*`、`remote_set_gateway_dns`、`apply_network_tuning`）无主机指纹/节点 ID 绑定。 | 切换设备或 IP 复用时可能将变更下发到错误设备 | AS08、AS09 |
| **P0-05** | 停止生成与迟到回包在 `UserAiAssistant.vue` 存在多处竞态与状态覆写 | `mynet_gui/src/components/ai/UserAiAssistant.vue:526-546, 659-692, 719-752, 768-784`；`LocalByokAiAssistant.vue:1016, 1285` | `UserAiAssistant.stop()` 未置 `reply.pending=false`；`onEvent` 未检 `signal.aborted`/`!reply.pending`；`finally` 未检 `controller === turn` 会误清下一轮 `streaming`；同步兜底 `askUserAi`/`resolveTenantSlug` 未传 `AbortSignal`；`onBeforeUnmount` 未中止流；`onInputKeydown` 缺 IME 组字保护；`LocalByokAiAssistant` 的 `previewByoTool` 未传 `AbortSignal`。**复现**：代码静态核对 `UserAiAssistant.vue:659-784` 与 `byoInteraction.test.ts`（仅测 `LocalByokAiAssistant`，`UserAiAssistant` 零测试）。 | 停止后迟到文本/提案卡覆写新对话；中文输入法回车误发；离开页面后流继续写入 | AS06、AS07、AS09 |
| **P0-06** | DNS 开关与批量域名链路缺失预检、冲突检测、并发版本锁与执行后复测 | `mynet_agent/mynetd/localapi/mcp_api.go:214-224, 527-563, 638-691`；`acceleration_api.go:229-305, 456-473`；`shared/domain/desktop_acceleration.go:45-65`；`mynet_gui/src/services/ai/localToolBridge.ts:1725-1750` | `mynet_manage_exit_domains` 仅支持单域名、不触发 `apply`、不查 `cloud_domains`/`custom_blocked`、无版本锁；`PUT /api/v1/acceleration` 整批拒绝无逐项差异、无版本锁；`set_local_acceleration` 无预检/无变化检测、不读回 `/api/v1/acceleration/status`；`PUT` 落盘先于 `apply` 失败导致配置与运行态分裂。**复现**：隔离探针实测 `mynet_manage_exit_domains` 传 `domains:[...]` 报错、传单域名无 `confirm` 直接落盘、`PUT` 非法批整批 400、连续两次 `PUT` 静默覆盖（见 [`isolated-probe-output.txt`](as01-inventory-evidence/isolated-probe-output.txt)）。 | 批量域名无法一次完成、并发覆盖丢配置、云端基线与本机自定义混淆、加速开关假成功 | AS10、AS11 |
| **P0-07** | GNB 升级链路存在组件枚举漂移、无统一计划/事务模型、远端子工具升级缺身份核验 | `mynet_gui/src/services/ai/localToolBridge.ts:136, 1216-1233`；`mynet_agent/mynetd/localapi/mcp_api.go:289-301, 812-840`；`mcp_operations.go:148-179, 214-250`；`upgrade_api.go:184-206` | `localToolBridge.ts:136` 仅允许 `['all','agent','mynet','gnb','utc']`，漏掉 `align`/`tray`/`tips_kb`；`run_upgrade` 无 `plan_id`/`generation`/`transaction_id`；`remote_upgrade` 的 `component=gnb|utc|align` 分支仅跑 `mynet update` 不校验节点身份/公钥指纹/存储连续性，且 `POST /api/v1/upgrade/run` 无确认闸。**复现**：代码静态核对 + `mcp_subtool_upgrade_test.go` 仅测命令拼装未测身份连续性。 | 远端升级 GNB 缺少身份连续性保障；本机升级无法与分包 v2.1 计划/事务模型对齐 | AS03、AS12 |
| **P0-08** | 多条件一次性询问（批量表单）由后端多字段数组 + 前端全量平铺 + Prompt 强制空参调表单共同导致 | `mynet_agent/mynetd/localapi/mcp_remote_deploy.go:139-204`；`mcp_remote_extra.go:163-224, 466-530`；`mcp_remote_health.go:164-201`；`mcp_kb_troubleshoot.go:343-374`；`mynet_gui/src/components/ai/InteractiveQuestionsCard.vue:9, 102-110, 149-171`；`byokChat.ts:464` | 后端 5 个工具空参返回 3–5 个问题数组，前端 `InteractiveQuestionsCard` 用 `v-for` 全量平铺并自动预选，Prompt 强制空参调表单；`UserAiAssistant` 未接入补参卡。**复现**：隔离探针实测 5 个工具空参分别返回 5/5/5/4/3 个问题（见 [`isolated-probe-output.txt`](as01-inventory-evidence/isolated-probe-output.txt)）。 | 用户一次面对 4–6 个必填/选填项，无法按依赖顺序先消歧对象再问必要条件 | AS03、AS07 |
| **P0-09** | `mynet_desktop` 宿主层无独立可信确认通道，且 WebView 未启用 CSP | `mynet_desktop/app/src-tauri/tauri.conf.json:10-14`；`lib.rs:132-161`；`capabilities/local-updates.json:1-8`；`tray.rs:339-502` | 无原生确认对话框插件、无签名/一次性确认令牌机制；`csp: null` + `withGlobalTauri: true`；单窗口直接导航至 `http://127.0.0.1:8096/gui/*`；托盘菜单直接执行隧道启停/加速/升级配置无确认。**复现**：代码静态核对 + `cargo test` 18 项通过（仅覆盖 `local_api`/`navigation`/`updater`）。 | 缺少宿主级可信用户授权通道，无法区分真实用户点击与脚本/模型伪造确认 | AS05 |
| **P0-10** | 三套工具注册表与表外写路径严重分裂，云端流式工具无 L2 确认门 | `mynet_agent/mynetd/localapi/mcp_api.go:128-317`；`mynet_gui/src/services/ai/localToolBridge.ts:143-675, 1214-1677`；`actionProposals.ts:286-715`；`mynet_api/app/Services/Ai/Tools/MyNetProposeActionTool.php:42-68`；`vendor/dsplat/multi-tenant-saas-module-user-ai/Http/Controllers/UserAiStreamToolController.php:27-28, 59-66` | 48 MCP 工具 vs 38 静态 BYO 工具 vs 12 云端 AI 工具各自维护；9 个 MCP 写工具未列入 GUI 静态表。按 localToolBridge.ts:1699–1706，其中 remote_upgrade、rollback_operation、manage_network_monitor、clear_network_history 可经在线发现动态加入，cancel_task 明确排除，另外 4 个节点生命周期工具未在该发现路径注册。静态缺席不能推定无 UI 路径；`actionProposals.ts` 绕过 `/mcp` 直调 22 个云端 REST 与 4 个本机 LocalAPI 写端点；`UserAiStreamToolController` 直接执行工具无 L2 确认门（当前仅靠全 L1 只读兜底）。**复现**：脚本比对三套注册表输出（见 [`mcp-registry-diff.json`](as01-inventory-evidence/mcp-registry-diff.json)）。 | 同一动作在不同入口行为/确认/回执不一致，新增写工具易漏分类或绕过确认 | AS03、AS04、AS05、AS15 |

### 2.2 P1 问题（一致性、数据正确性、可靠性与测试盲区）

| ID | 问题摘要 | 文件行号证据 | 根因与复现依据 | 影响面 | 对应任务 |
|---|---|---|---|---|---|
| **P1-01** | 极致版与专业版双实例割裂，切换布局丢失全部富交互状态，且诊断页双助手并存 | `mynet_gui/src/layouts/ExtremeLayout.vue:64, 100-107`；`LocalLayout.vue:225`；`MainLayout.vue:273-287`；`LocalDiagnosticsPage.vue:308-316`；`slashCommands.ts:63, 502-503` | `ExtremeLayout` 与 `LocalLayout` 各自挂载独立 `LocalByokAiAssistant`，切换 `/lite` ↔ `/local/*` 卸载组件丢失 `proposals`/`inputForms`/`network`/`toolTraces`/`lastPath`；`ExtremeLayout` 不挂 `UserAiAssistant`、`MainLayout` 不挂 `LocalByokAiAssistant`、`LocalDiagnosticsPage` 同时挂两套助手；`ExtremeLayout.vue:102` 死写 `mynet_ui_mode`；`slashCommands.ts:63` `/guide` 未按 `lite` 区分；`slashCommands.ts:502-503` 写错工具名 `local_health_check`/`local_peer_consistency` 导致追问建议失效。 | 切换极致/专家视图中断任务与对话；诊断页出现两个不同助手入口 | AS06、AS13 |
| **P1-02** | `get_network_topology` 与 `network_health_audit` 将云端在线态 `status=2` 误判为离线导致 `conflict=true` | `mynet_api/app/Modules/VPN/Models/Node.php:32`；`mynet_agent/mynetd/localapi/mcp_network_audit.go:456-459, 516-523` | `mynet_api` 定义 `Node::STATUS_ONLINE = 2`，但 `mynet_agent` `isOnlineStatusString` 仅识别 `"1"` 不识别 `"2"`，导致所有在线云端节点被误判离线并触发 `conflict=true`。**复现**：本机 `127.0.0.1:8096` 只读实测 `node_list` 返回 `status: 2`，`get_network_topology` 前 3 台在线节点全部返回 `conflict: true`（见 [`live-readonly-probe.txt`](as01-inventory-evidence/live-readonly-probe.txt)）。 | 网络拓扑与整网巡检误报状态冲突，影响设备选择与诊断可信度 | AS08 |
| **P1-03** | 云端流式出站守护配置与 PHP 脱节，且提示词残留「转人工」话术 | `mynet_api/vendor/dsplat/multi-tenant-saas-module-ai-streaming/src/server.ts:522-536, 1120`；`UserAiStreamResolveController.php:80`；`UserAiRuntime.php:559-567`；`MyNetUtcStatusTool.php:63` | Node 侧 `OUTBOUND_GUARD_KEYWORDS`/`MESSAGE` 仅读环境变量，不同步 `config/user-ai.php`；`UserAiRuntime::streamSystemPrompt()` 末尾残留「确需人工时可提示回复『转人工』」；`UserAiStreamResolveController` 仅允许 `h5|miniapp` 且 Node 未透传 `source`。 | 云端流式与同步问答合规拦截口径不一致；误导用户回复「转人工」 | AS02、AS14 |
| **P1-04** | 前端重复实现过多且存在截断越界与工具名漂移 | `mynet_gui/src/components/ai/LocalByokAiAssistant.vue:356-387, 760-765, 1489-1508`；`UserAiAssistant.vue`；`localToolBridge.ts:705-752, 858-862, 1757-1784`；`actionProposals.ts:286-715` | 两套对话抽屉、两套修复弹窗、两套提案执行器、两套脱敏器、三处 MCP URL 拼接、三处 `ByokConfigDialog` 挂载；`LocalByokAiAssistant.vue:760-765` 将最多 12 个云端节点拼在 4000 字符截断之后不受限。 | 维护成本高、行为持续漂移、上下文长度失控 | AS05、AS06 |
| **P1-05** | 写操作回执与恢复能力不统一，操作记录仅存内存 | `mynet_agent/mynetd/localapi/mcp_operations.go:27-36, 83-98`；`mcp_tuning_snapshot.go:16-25`；`mcp_api.go:527-840` | 仅本机 PMTU 与远端 Agent/OpenWrt 升级有 `operation_id` + `verify_operation` + `rollback_operation`；其余 20 个写工具无统一操作记录、幂等键与恢复入口；`networkService.ops` 仅存内存，重启即失。 | 无法统一回答「刚才执行到哪了」「撤销刚才的变更」 | AS04、AS09、AS16 |
| **P1-06** | 多标签页并发写入覆盖历史与用量，且 `sessionOnly` 跨标签页失效 | `mynet_gui/src/services/ai/byokChat.ts:199-218, 254-295`；`LocalByokAiAssistant.vue:840, 867` | `localStorage` 历史与用量无 `storage` 事件与并发保护；`sessionOnly=true` 时 Key 存 `sessionStorage` 而 `localStorage` 标 `sessionOnly:true`，新标签页丢 Key；`mynet.byo.active-audits.v1` 存 `sessionStorage` 关页即丢。 | 多窗口竞态丢历史、丢 Token 计数、丢后台巡检恢复指针 | AS06、AS09 |
| **P1-07** | 关键组件与隔离场景存在大面积测试盲区 | `mynet_api/tests/`；`mynet_gui/src/components/ai/`；`mynet_gui/src/services/ai/__tests__/` | `mynet_api` 无 `user-ai` HTTP 端点集成测试、无流式回调测试、无 MCP 测试；`mynet_gui` 的 `UserAiAssistant.vue`、`InteractiveQuestionsCard.vue`、`ActionProposalCard.vue`、`NetworkReportCard.vue`、`ByokConfigDialog.vue`、`LocalDiagnosticsPage.vue` 零组件测试；跨租户/换号/切设备/多标签页零测试。 | 回归缺陷无法被自动化门禁拦截 | AS02、AS05、AS06、AS08 |

### 2.3 P2 问题（体验细节、文档漂移与后续收口项）

| ID | 问题摘要 | 文件行号证据 | 根因与复现依据 | 影响面 | 对应任务 |
|---|---|---|---|---|---|
| **P2-01** | `ExtremeLayout.vue` 死写 `mynet_ui_mode` | `mynet_gui/src/layouts/ExtremeLayout.vue:100-107` | `goConsole()` 写入 `localStorage.setItem('mynet_ui_mode', 'pro')`，全仓无任何读取点。 | 死代码误导后续开发 | AS06 |
| **P2-02** | `UserAiAssistant` 未登录时展示 `ByokConfigDialog` 入口但不消费 BYOK 配置 | `mynet_gui/src/components/ai/UserAiAssistant.vue:19-33, 260` | 未登录横幅提供「智能助手配置」按钮打开 `ByokConfigDialog`，但 `UserAiAssistant` 仅调云端 `user-ai`，不读取 BYOK 配置。 | 误导未登录用户以为配置 BYOK 即可使用云端助手 | AS06 |
| **P2-03** | `wizard.go` 注释与登录实现漂移 | `mynet_agent/mynetd/localapi/wizard.go:92-95, 205-236` | 注释称口令经 stdin 交给 `mynet auth login --password-stdin`，实际 `handleWizardLogin` 走 `relayToBack` JSON body。 | 文档/注释与实现不符 | AS04 |
| **P2-04** | `local-api.md` 仍记载「local token 只种不验」 | `mynet_ctl/docs/knowledge-base/spec/local-api.md:70, 136`；`mynet_agent/mynetd/localapi/server.go:354-374` | 本机 HTTP 侧确实未校验 `mynet_local` cookie，仅依赖 Host/Origin；需在 AS04 引入可信确认通道后同步修订契约。 | 安全边界文档滞后于 v2.0 目标 | AS04、AS05 |
| **P2-05** | 云端默认配额为 0（不限额）且 `mynet_api` 无 `gateway-dns`/`upgrade` 路由 | `mynet_api/config/user-ai.php:166-168`；`mynet_api/app/Modules/VPN/Routes/api.php` | `USER_AI_SUBJECT_TOKEN_LIMIT` 默认 `0`；`gateway-dns` 与 `upgrade` 仅存在于本机 `mynetd`，云端无对应路由。 | 需在 AS02/AS14 明确云端配额策略，在 AS03 明确动作归属域 | AS02、AS03、AS14 |

---

## 3. 实测结果与未验证项

### 3.1 实测结果汇总（按验证层级严格区分）

| 验证层级 | 目标与命令 | 实测结果 | 证据位置 |
|---|---|---|---|
| **自动化单元/集成测试** | `mynet_agent`：`go test -short -v ./mynetd/localapi -run 'TestMCP\|TestAcceleration\|TestNetworkTaskCancelRestart\|TestNetworkDevicesAndHistory\|TestNetworkUpgradeIdentity\|TestHealthSummaryBudget\|TestShare\|TestAIProxy\|TestServer'` | **48/48 PASS**（7.633s）；另 `go test -short ./mynet/upgrade ./mynet -run 'Test.*Upgrade\|Test.*DNS\|Test.*Domain\|Test.*Guarded'` **PASS**（2.057s） | 本轮终端输出 |
| **自动化单元/集成测试** | `mynet_gui`：`npx vitest run src/services/ai/__tests__ src/services/local/__tests__/repairActions.test.ts` | **13 文件 / 105 用例 PASS**（1.43s） | 本轮终端输出 |
| **自动化单元/集成测试** | `mynet_api`：`vendor/bin/phpunit tests/Feature/Ai/MyNetAiToolsTest.php tests/Unit/AiProviderConfigTest.php tests/Unit/SystemKbContentTest.php tests/Feature/Kb/PublicKbApiTest.php` | **26 用例 / 501 断言 PASS**（1.10s） | 本轮终端输出 |
| **自动化单元/集成测试** | `mynet_desktop`：`cargo test`（`app/src-tauri`） | **18/18 PASS**（0.01s） | 本轮终端输出 |
| **隔离模拟探针** | 编译 `mynet_agent/cmd/mynetd` 至 `/tmp/as01-probe-*`，以 `-console -listen 127.0.0.1:18096` + 临时 `MYNET_HOME` 启动，实测多问载荷、无 `confirm` 写调用、批量域名校验/覆盖、表外写端点 | **全部复现**：5 个工具空参返回 5/5/5/4/3 问；`set_local_acceleration`/`mynet_manage_exit_domains`/`set_upgrade_config`/`PUT /api/v1/policy/remote-monitor`/`POST /api/v1/daemon/quit` 无确认直接生效；批量域名数组被拒、非法批整批 400、连续 `PUT` 静默覆盖 | [`isolated-probe-output.txt`](as01-inventory-evidence/isolated-probe-output.txt) |
| **真实只读端点实测** | 本机运行中的 `http://127.0.0.1:8096`（仅 `GET` 与只读 `tools/list` / `tools/call`） | **全部通过并复现 P1-02**：`GET /api/v1/status` 200、`GET /mcp` 200（`tools_count=48`）、恶意 `Origin` 403、11 个只读 MCP 工具与 2 个只读 LocalAPI GET 均 200；实测 `node_list` 返回 `status=2` 而 `get_network_topology` 返回 `conflict=true` | [`live-readonly-probe.txt`](as01-inventory-evidence/live-readonly-probe.txt) |

### 3.2 未验证项、阻塞原因与复测方法

| 未验证项 | 原因 / 阻塞 | 后续复测方法 |
|---|---|---|
| 真实外部 LLM 推理（BYO 7 家供应商与云端 DeepSeek SSE） | 提示词 B 红线：无授权不得发送数据给外部模型 | AS02 在测试租户环境用脱敏问题实测 `/ai-stream/chat` 与 `/api/v1/user-ai/ask`；AS06/AS14 用受控测试 Key 复测 |
| 真实设备写操作（DNS 开关、批量域名、GNB 升级、远端部署/升级、调优回滚） | 提示词 B 红线：无授权不得修改真实设备或生产配置 | AS10/AS11/AS12 在隔离 Linux VM / OrbStack 容器与测试 OpenWrt 实例执行端到端写与回滚验收 |
| 生产 `my.mynet.club` 云端助手端点（`/ai-stream/chat`、`/api/v1/user-ai/*`、`/api/v1/user-ai/capabilities`） | 属 AS02 职责且需测试租户凭据 | AS02 在测试租户实测能力查询、租户隔离、流式/同步、额度与未开通态 |
| `mynet_desktop` 实机 GUI 交互、屏幕阅读器、键盘操作与小屏适配 | 本轮为只读盘点，未启动桌面 GUI 交互会话 | AS05/AS06/AS17 在桌面宿主与浏览器双端执行交互与无障碍验收 |
| `mynet_agent` 长耗时巡检 `TestNetworkLongAudit`（>30s）与 `router-drill.sh` Docker 演练 | 本轮 `-short` 跳过 30s 长测，未启 Docker 容器 | AS09/AS12 在完整 CI / 隔离 Docker 环境复跑 |

---

## 4. 对 AS03 统一技术模型的具体建议

AS03 的目标是固化 `AssistantSession`、`ActionDefinition`、`InteractionStep`、`Operation` 四对象 schema，并将动作注册表投影到 `mynet_agent` `/mcp`、`mynet_api` `ToolRegistry` 与 `mynet_gui` `localToolBridge.ts`。基于本次盘点，提出以下可直接落地的建议：

### 4.1 四对象 Schema 与版本策略

1. **`ActionDefinition`（动作契约 SSOT）**：
   - 必备字段：`action_id`（稳定点分 ID，如 `local.accel.toggle`、`local.accel.domains.batch`、`local.upgrade.gnb`、`remote.upgrade.gnb`、`cloud.node.create`）、`schema_version`（semver）、`title_zh`、`description_zh`、`scope`（`local` | `remote` | `cloud` | `network` | `help`）、`access`（`read` | `write` | `hybrid`）、`risk_level`（`L1` | `L2` | `L3`）、`target_binding`（`none` | `local_device` | `node_id` | `ssh_host_fingerprint` | `tenant_resource`）、`required_capability`、`param_schema`（JSON Schema Draft 2020-12）、`condition_order`（有序单问字段列表，用于 AS07 一次一问）、`preflight_adapter`、`execute_adapter`、`verify_adapter`、`recovery_adapter`（`none` | `rollback_operation` | `compensating_action` | `manual_guide`）。
   - **写分类硬门禁**：在 `mynet_ctl/docs/knowledge-base/spec/schemas/` 维护机器可读 `action-registry.schema.json` 与 `action-registry.json`；CI 校验 `mynet_agent` `mcpToolDefinitions()`、`mynet_api` `ToolRegistry` 与 `mynet_gui` `actionProposals.ts` 中**每一个写工具/写分支**都必须映射到 `access in {write, hybrid}` 的 `ActionDefinition`，未分类即 CI 失败。
2. **`InteractionStep`（单问与交互状态）**：
   - 必备字段：`step_id`、`revision`、`kind`（`question` | `preview` | `progress` | `result` | `recovery`）、`field`（单字段，禁止多字段数组平铺）、`purpose_zh`、`consequence_zh`、`options`、`constraints`、`selected_summary`、`allowed_next`（`submit` | `back` | `modify` | `cancel`）。
   - 后端工具（如 `remote_deploy_node`、`remote_set_gateway_dns`、`remote_deploy_openwrt`、`remote_check_health`）在 AS03/AS07 应改为按 `condition_order` 返回**下一个最高优先级缺失字段**（先消歧目标对象，再问必要条件），而非一次性返回 5 个字段数组。
3. **`Operation`（统一写操作与幂等/恢复记录）**：
   - 必备字段：`operation_id`、`actor_id`、`session_id`、`target_identity`（本机 `node_id` 或远端 `node_id + host_fingerprint` 或云端 `tenant_id + resource_id`）、`action_id`、`normalized_params_digest`（SHA-256）、`pre_state_version`、`plan_id`、`confirmation_nonce`（一次性随机值）、`expires_at`、`idempotency_key`、`state`（`draft` | `needs_input` | `preflight_ok` | `awaiting_confirm` | `running` | `verifying` | `succeeded` | `partial` | `failed` | `unknown` | `cancelled` | `expired` | `rolled_back`）、`task_ref`、`redacted_evidence`、`recovery_spec`。
   - 将 `mcp_operations.go` 现有的 `operation_id` + `_owner` + 单次消费 + `verify_operation` + `rollback_operation` 模式从「仅远端升级与本机 PMTU」推广到**全部 22 个 MCP 写工具**及云端 25 类提案。
4. **`AssistantSession`（会话与设备隔离）**：
   - 索引键强制五元组：`(actor_id, tenant_id, network_id, scope, device_id, session_id)`；未登录本机使用独立 `local:<machine_id>` 空间；`provider` 与 `upstream_conversation_id` 单独映射，禁止仅凭云端 `conversation_id` 取回上下文。

### 4.2 注册表投影与旧工具映射建议

- **单一事实源投影**：由 `action-registry.json` 生成/校验三端投影：
  1. `mynet_agent` `/mcp` `tools/list`（保留旧工具名兼容外部 MCP 客户端，同时在 `tools/list` 元数据中暴露 `action_id`、`access`、`risk_level`、`title_zh`）；
  2. `mynet_api` `ToolRegistry`（12 个 `mynet_user_*` 工具 + 25 种 `mynet_user_propose_action` 子动作全部登记 `action_id` 与 `access`）；
  3. `mynet_gui` `localToolBridge.ts` 与 `actionProposals.ts`（删除手写重复白名单，改为消费注册表投影，未知 `action_id` 默认拒绝）。
- **优先补齐的旧工具映射缺口**：
  - 将 `mynet_manage_exit_domains` 拆分为 `local.accel.domains.list`（只读）与 `local.accel.domains.batch`（写，支持 `domains: string[]` + `expected_revision` + 云端覆盖/拦截预检 + 执行后 `apply` + 回读验证）；
  - 将 `set_local_acceleration` 升级为 `local.accel.toggle`（预检当前态与 `dns_enabled` 联动、无变化直接返回 `no_change`、执行后强制回读 `/api/v1/acceleration/status`）；
  - 将 `run_upgrade` 与 `remote_upgrade`（`component=gnb|utc|align|agent`）统一映射到分包 v2.1 的 `plan_id` / `generation` / `transaction_id`（与 PU13/PU16 对齐），并补齐 `localToolBridge.ts:136` 缺失的 `align`/`tray`/`tips_kb`；
  - 将 `node_create`、`node_issue_claim_token`、`node_claim`、`config_use` 纳入统一注册表（明确 `node_issue_claim_token` 的 `claim_token` 不得进入模型上下文，仅走受保护展示通道）；
  - 将 `repairActions.ts` 的 7 个动作与 `actionProposals.ts` 的 25 个云端提案全部纳入同一 `ActionDefinition` 注册表，消除表外旁路。

### 4.3 对后续 AS 任务的直接衔接建议

- **AS04（可信确认与幂等）**：在 `mynetd` 引入 `POST /api/v1/operations/preview` 与 `POST /api/v1/operations/{id}/confirm`（绑定 `actor + session + target_identity + params_digest + pre_state_version + nonce + expires_at`），所有写工具与 LocalAPI 写端点统一消费一次性授权；无 `Origin` 的外部 MCP 客户端仅能调用预览，缺可信确认通道时返回 `awaiting_trusted_confirmation` 与跳转链接。
- **AS05（各入口确认收口）**：在 `mynet_desktop` 增加原生确认通道（或受保护 IPC 命令）并启用 WebView CSP；修复 `UserAiAssistant.vue` 双击与旧卡重放漏洞；统一 `LocalDiagnosticsPage` 与 `LocalByokAiAssistant` 的修复确认卡。
- **AS06（统一助手与会话控制器）**：合并 `LocalByokAiAssistant.vue` 与 `UserAiAssistant.vue` 为单一会话控制器 + 渲染组件，在根布局挂载单一助手实例，切换极致/专家仅切换布局与详情展开态，彻底消除双实例割裂与 `UserAiAssistant` 竞态。
- **AS08（设备与租户隔离）**：修复 `mcp_network_audit.go:516-523` `isOnlineStatusString` 兼容 `Node::STATUS_ONLINE = 2`；为 `ExtremePage` 与助手建立共享 `activeDeviceId` 状态；按 `(actor, tenant, device)` 隔离存储与缓存并在登出/切租户时清理。
- **AS10 / AS11（无模型 DNS 开关与批量域名）**：基于 `acceleration_api.go` 新增带 `revision` 乐观锁与逐项差异（`added`/`already_exists`/`cloud_covered`/`blocked_conflict`/`invalid`）的批量域名预检与提交接口，并保证 `PUT` 与 `apply` 失败时回滚或明确报告分裂态。
