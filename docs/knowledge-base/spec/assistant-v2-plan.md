# MyNet 助手 v2.0 开发与验收

> **2026-12-20 完工更新**：AS02、AS05–AS17 全部代码开发、自动化与隔离集成验证已在分支 `codex/neon-assistant-completion` 完成，详见 [assistant-completion-report.md](assistant-completion-report.md)（真机弹窗点验 T25 与线上测试租户实网联调 T26 标注为待人工核验）。

> 2026-12-20 · [助手恢复计划与框架 v3.51.0 职责划分](assistant-next.md) · 本地 API 已升至 v3.51.0，串行推进 AS05、AS08、AS02 补验。

> [第五轮验收记录](fifth-round-review.md) · PU10 和 AS06 已本地验收。当时转入更新发布专项，现已恢复助手开发。
>
> [第四轮验收记录](fourth-round-review.md) · PU08 和 AS04 已合并推送。

> [第三轮验收记录](third-round-review.md) · PU07 与 AS03 已合并推送。

> [第二轮验收分支记录](second-round-review.md) · AS02 审计部分通过，真实租户待补验。

> [首轮验收记录](first-round-review.md) · [AS01 五入口补验通过](as01-comparison.md)。

> [两专项联合开发顺序与直接依赖（43 项）](assistant-package-order.md)（历史排期）。

2026-12-18 · [设计定稿](assistant-v2.md) · [动作清单](assistant-v2-actions.md) · [原计划](mcp-byo-roadmap.md) · [开发总表](../dev-plan.md)

AS01、AS03、AS04 已通过，AS06 通过自动化验收，AS02 待补验。路径相对主责仓。先验证「关闭本机 DNS 加速」从无模型快捷入口到用户确认、执行和状态回读，再扩展批量域名、远端和升级。官方云端只读问答可并行核验，不等待远端写入开放。

## 现状与边界

- mynet_gui 的 src/layouts/ExtremeLayout.vue 和 LocalLayout.vue 共挂 LocalByokAiAssistant，前者指定 lite，后者按模式分支。MainLayout 和 LocalDiagnosticsPage 另挂 UserAiAssistant。复用 AS01 盘点与 AS06 共享控制器，补桌面真机切换验证。
- mynet_agent 的 mynetd/localapi/mcp_api.go 已登记写工具，mcp_operations.go 有部分远端预览和恢复保护。需逐路径验证，不能用布尔参数代替可信确认事件。
- mynet_api 的 composer.json 声明 AI、流式和用户助手模块，本地模块 routes/public.php 提供 capabilities、ask 和会话路由。代码存在不足以确认租户已开通或线上服务可用。本地依赖已锁定 v3.51.0。通用缺口在框架源仓修复，随版本引入，禁止直接修改 vendor。
- mynet_ctl 维护动作契约、知识库及验收。mynet_desktop 验证宿主、窗口切换与可信确认。OpenWrt 作为远端目标验证能力降级和断线恢复，不预设 LuCI 已有完整聊天界面。驱动仓无需复制助手逻辑。

## 开发顺序

| ID | 仓库及入口 | 依赖 | 交付和通过标准 |
|---|---|---|---|
| AS01 | mynet_gui 的 src/layouts、src/components/ai，mynet_agent 的 mynetd/localapi | 无 | 同一账号和设备跑极致、专家、诊断页、用户面及外部 MCP。记录入口、工具、权限、卡片及中断差异，覆盖动作清单全部写工具和表外旁路 |
| AS02 | 框架核心及模块仓，mynet_api 的 composer.json、composer.lock、AiProviderConfigServiceProvider，mynet_gui 的 src/services/ai/userAiChat.ts | 无 | 测试环境实测能力查询、租户隔离、流式、同步、会话、额度及未开通态。区分已部署、未启用和缺接口，保留脱敏请求证据 |
| AS03 | mynet_ctl 的 docs/knowledge-base/spec，mynet_agent 的 mcp_api.go，mynet_gui 的 localToolBridge.ts | AS01 | 固化四对象 schema、版本及样本，注册表投影到 GUI/MCP。未知动作拒绝，写入未分类时 CI 失败，旧工具有映射 |
| AS04 | mynet_agent 的 mcp_operations.go、mcp_api.go、mcp_tasks.go | AS03 | 建立预览、可信确认、消费、执行和复测。模型伪造确认、跨设备、过期、状态变化、权限撤销皆零写入，并发双击一次执行 |
| AS05 | mynet_gui 的 actionProposals.ts、localToolBridge.ts、byokChat.ts，mynet_desktop 宿主 | AS04 | 统一确认卡、旧修复和快捷路径。外部 MCP 有可信用户事件才执行，缺通道只展示预览。确认凭据不进入模型、聊天记录和日志 |
| AS06 | mynet_gui 的 LocalByokAiAssistant.vue、UserAiAssistant.vue、src/layouts | AS03 | 共用会话控制器和渲染组件。切换极致/专家保留未完成步骤、消息及任务，只有导航和详情展开不同，无重复请求 |
| AS07 | mynet_gui 的 InteractiveQuestionsCard.vue、ActionProposalCard.vue、dataStreamParser.ts | AS05、AS06 | 一次仅一个必要问题，支持自由输入、返回和修改。条件齐全直接预览。慢流、无正文、停止后迟到回包、同轮多工具均不重复出卡 |
| AS08 | mynet_gui 的 localContext.ts、UserAiAssistant.vue，mynet_agent 的 mcp_remote_ops.go | AS06 | 本机、逐设备、全网诊断与帮助隔离。重名可选、改名不丢会话，IP 复用不误绑。诊断对端不改变管理对象，跨设备写入转新预览 |
| AS09 | mynet_agent 的 mcp_tasks.go、mcp_operations.go，mynet_gui 会话存储 | AS04、AS08 | 后台任务与会话分离。窗口重开可查原任务，切设备旧卡失效，迟到响应不串话，离线不排队自动写，未知结果只查询 |
| AS10 | mynet_gui 的 slashCommands.ts、localToolBridge.ts，mynet_agent 的 acceleration_api.go | AS07、AS08 | 无 Key、断模型服务下完成体检、查询与 DNS 开关。按钮和明确单句生成相同差异，取消零写入，确认后回读，模型调用数为零 |
| AS11 | mynet_agent 的 acceleration_api.go、acceleration_domains_test.go，mynet_gui 动作卡 | AS10 | 支持单个、批量、删除。覆盖重复、非法、子域范围、云端覆盖、禁用状态及并发修改。仅变更确认集合，保留无关配置 |
| AS12 | mynet_agent 的 mcp_api.go、mcp_router_upgrade.go、upgrade_api.go | AS04、AS09、分包 PU13/PU16 | 升级复用目标端计划和事务。只升 GNB、联合升级、整包保新、旧端不支持、远端离线、计划失效均给出真实结果，排队不报完成 |
| AS13 | mynet_ctl 的 tips-kb 合同，mynet_gui 的 publicKbSync.ts、liteNavigation.ts | AS06、AS10 | 上线场景知识、快捷帮助和关闭设置。无模型、离线、低动态效果、主动输入及等待确认时按规则展示，非法动作引用不可执行 |
| AS14 | 框架 UserAi 模块、mynet_api 官方助手适配，mynet_gui 的 userAiChat.ts | AS02、AS06、AS08 | 登录后无需 Key 可用官方问答，首次数据说明、服务选择及隔离生效。BYO 不自动转云，认证失败不降级，流式中断不重复计量 |
| AS15 | mynet_api、mynet_gui、mynet_agent 的官方工具适配 | AS05、AS09、AS14 | 云端只提出动作，可信端授权执行。无设备通道显示仅建议。跨租户读取会话、伪造设备及工具诱导写入全部拒绝，验证上下文脱敏 |
| AS16 | mynet_agent 的 mcp_history.go、mcp_operations.go，mynet_gui 操作记录 | AS09、AS10 | 分离聊天与操作记录，验证撤销、配置冲突、不可恢复、删除聊天和跨账号不可见。撤销需新确认，结果由实际状态核实 |
| AS17 | mynet_ctl 汇总，相关仓联合实测 | AS11–AS16 | 按下表逐项登记，确认云端成本、限额、留存和删除政策，验证按服务及动作停用、恢复和旧版兼容。未通过项不开放 |

## 放行矩阵

| 场景 | 必测行为 |
|---|---|
| 极致 / 专家 / 桌面宿主 / 用户网页 | 同一意图得到相同预览，普通网页缺本机通道明确降级。屏幕阅读器、键盘操作、小屏与减少动态效果可用 |
| 基础 / BYO / 官方 / 外部 MCP | 同一动作遵循同一授权规则。逐项回放写清单的拒绝、取消、确认、重复请求与回执丢失，记录真实副作用次数 |
| 本机 / 两台同名远端 / OpenWrt / 全网 | 切换设备、身份变化、权限撤销、网络中断、换租户及多窗口竞态。误操作、串会话和越权读写均为零 |
| DNS / 升级 / 操作恢复 | 完整句零补问，缺条件每次一问，明确差异一次确认。配置变化使旧预览失效，执行后复测，未验证不显示成功 |
| 官方服务 | 测试租户端到端流式和同步问答、无额度、超时、拒绝授权、切换来源、删除历史及停用。不得泄露凭据、静默换源、重复扣额或重放写入 |

每个 AS 项按[验收规则](../AGENTS.md)记录提交、文件行号、自动化命令与结果、真实端点或设备、前后状态、脱敏操作 ID、证据位置和遗留。静态检查、模拟数据与真机分栏。首批只放行已验收的入口与动作，异常时关闭对应写入口，保留查询、任务核验与基础帮助。
