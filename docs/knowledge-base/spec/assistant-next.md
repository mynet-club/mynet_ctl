# MCP、BYO 与官方助手下一阶段计划

> **2026-12-20 完工更新**：AS02 及 AS05–AS17 剩余开发、自动化回归、隔离构建及本地提交已在分支 `codex/neon-assistant-completion` 收口，完整提交表、测试证据、产物哈希与 T01–T26 诚实标注见 [assistant-completion-report.md](assistant-completion-report.md)。

2026-12-20 · [完工验收报告](assistant-completion-report.md) · [原任务及验收表](assistant-v2-plan.md) · [动作清单](assistant-v2-actions.md) · [第五轮记录](fifth-round-review.md)

**先跑通本机 DNS 开关。** 用户输入“关闭 DNS 加速”或点开关，看到同一张确认卡，明确设备、变更和影响。取消不写，确认一次后回读实际状态。无需模型、Key 或云端额度。按 AS05 → AS08 → AS02 串行推进，复用已通过的测试。

AS01、AS03、AS04 已通过，AS06 代码和自动化测试通过，需补真实桌面切换。AS02 部分通过，缺真实登录态和额度证据。其余 12 项沿用原编号，以下顺序替代旧轮次。升级专项复用已有成果，不重跑全平台验收。

## 谁负责什么

| 归属 | 本期职责 | 发现缺口时改哪里 |
|---|---|---|
| net-tools/llmproxy | 上游模型路由、协议转换、模型映射和原始用量、成本数据 | 网关返回缺字段或协议转换错误，在 llmproxy 修并加兼容用例 |
| 框架核心 multi_tenant_saas | 身份、租户上下文、权限及公共契约 | 跨模块问题在核心修，按框架版本交付 |
| multi-tenant-saas-modules | UserAi 会话、流式交互、知识、MCP 客户端、通用人工确认；AI 用量预占与流式结算、Billing 账户、ApiToken 网关接入；可选 AiCredit 个人积分经营 | 通用功能在对应模块补齐并测试。共享前端归 multi-tenant-saas-front |
| mynet_api | 选用模块、配置官方助手、映射 MyNet 账号与设备权限、注册产品工具及知识 | 只写产品适配。不另建网关、对话库、钱包、计量表或充值页 |
| mynet_gui、mynet_desktop、mynet_agent | 设备选择、会话展示、BYO 直连、可信用户确认、执行和回读 | 复用 AS03/04 契约。云端确认可表达意图，设备写入仍由目标端验证。外部 MCP 缺少可信用户事件时仅返回预览 |
| mynet_ctl | 动作契约、tips-kb、发行和验收记录 | 复用已有清单及更新计划 |

## 本地开发基线与 AS02 补验

1. **本地已升至 v3.51.0。** 核心 f7daf3ac、模块仓 c88cd4b0。mynet_api 已移除 dev-main 版本别名和 base 替代声明，安装真实 base，21 个 dsplat 包锁定 v3.51.0。公开接口已在本地路由表核对，登录态与真实用量仍待 AS02 验证。通用缺口在框架源仓修复，随补丁版引入。
2. **先验证现成能力。** 在隔离 MySQL 库核对存量迁移，覆盖 Billing 的 ai_stock、ai_user 账户类型及 AI 的 cached_input_rate、cached_input_tokens。后两列已在 SQLite 内存库验证增删。用模拟用量核验 AiUsageReservationService 和 StreamUsageSettlementService，覆盖普通输入、缓存命中和输出。MiMo V2.6 Pro 框架默认价分别为每百万 token 3、0.025、6 元，产品侧不复制价格表。
3. **只接一条官方文本问答路径。** 先核对 AiProviderConfigServiceProvider、AiToolServiceProvider、MyNetUserAiProfileResolver 和 GUI 的 userAiChat.ts。复用 UserAi 的登录态、会话和流式入口，验证同步与流式使用同一模型配置。BYO 不经过官方计费链路，不自动切换服务。
4. **复用框架网关与计量。** 按 ApiToken 的 LlmProxyDriver 核对管理接口 /v1/_admin/users、/v1/_admin/providers 和模型映射。用 /v1/chat/completions 的模拟结果核对缓存用量与流式结算。按框架接入说明，官方问答和 BYO 无须个人积分商城。仅在需要个人购点、兑换、退款时引入 AiCredit 及其交易依赖，届时再做 ai-credit:check-gateway 验证。
5. **验收证据。** llmproxy 已拉取至 0ac7940f3edb886f70c4ee2d786a58bf10795ba0，以已提交代码为准。验证 /v1/models、文本问答、工具调用及用量字段。先用模拟响应测正常、取消和断流，再以测试租户验证登录、跨租户不可见、同请求重试不重复计量、额度不足有提示。记录脱敏请求 ID 和结果。不使用按量付费 API，缺可用测试通道时保留待验状态。

## 开发与验收顺序

| 顺序 | 原任务 | 本轮交付和验收 |
|---|---|---|
| 1 串行 | AS05、AS08，补 AS06 | 共用确认卡。以租户、账号和稳定设备 ID 隔离本机与远端。极致与专家切换保留草稿，换设备旧卡失效，迟到响应不串话。用本机和一台远端实测。随后补 AS02 |
| 2 | AS07 → AS10 | 缺什么问什么，每次一个条件。先交付本机 DNS 开关，按钮和单句共用动作。重复确认只执行一次，回读不一致不报成功 |
| 3 分项 | AS09 → AS12；AS09 + AS10 → AS16；AS10 → AS11、AS13 | 任务可重开查询。先用 GNB 单升验证计划、确认、执行、回读，复用现有更新器。域名增删先单条后批量。撤销重新确认。知识提示复用本地缓存，可关闭 |
| 4 | AS14 → AS15 | AS02、AS06、AS08 通过后即可并行做官方免 Key 文本问答。AS05、AS09、AS14 通过后再接设备动作，未连接设备只展示建议 |
| 5 | AS17 | 按原验收表复用已有证据，补入口切换、权限、额度与失败恢复。记录实际组件版本及未开放能力 |

第一轮不扩展多模态、模型市场、通用工作流或新的审批系统。每轮只补本次场景所需的接口和回归用例。


## 2026-12-20 本地增量验收

已推送基线为 mynet_api 40711b99b5295c739b9796f304a01eed82025b66 和 mynet_ctl 7f4e274896da8f0e62cf8b8e51c2fa1a67674ce2。下列增量均在本地，未部署。

- AS05 已统一 BYO、云端、旧修复和诊断页的确认卡。拒绝模型声明免确认，校验当前会话、取消和重复提交。外部 MCP 返回 preview_only 时明确未执行。Desktop 原生可信确认与 Agent 执行仍待联调，不把浏览器点击当作 AS04 服务端授权。
- AS08 已按租户、用户、本机节点和目标分开 BYO 历史、草稿与任务索引。远端健康检查使用节点 ID，远端升级预览缺少匹配的节点 ID 时停止。全网诊断和帮助限制工具范围。待补极致与专家模式切换、同名设备、IP 复用和实际远端回读。GUI 的 src/services/ai 下 120 项测试通过，vue-tsc 和改动文件 ESLint 通过。
- AS02 的 tests/Feature/Ai/AssistantAccessTest.php 在隔离 SQLite 中使用 Sanctum 临时登录态验证匿名、成员、非成员及未开通租户。公开能力接口使用 tenant_slug。MyNet AI 20 项、框架核心 AiUsageReservationTest 33 项、模块 tests/UserAi 241 项通过。框架测试包含模拟服务，未访问收费模型。实际租户的同步、流式、断流结算和用量回读仍待验证。
