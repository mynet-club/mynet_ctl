# 首轮独立验收 · PU01 与 AS01

2026-12-18 · [起点](assistant-package-baseline-20261218.md) · [联合顺序](assistant-package-order.md)

**收口结论**　PU01 契约层与 AS01 盘点通过。[五入口补验](as01-comparison.md)覆盖了原先缺失的交互证据。CTL 与 Agent 快进合并，Desktop 仅选取目标测试修订。以下保留独立验收和补验两个阶段的记录。

| 仓库 | 原交付 | 复核修订 |
|---|---|---|
| mynet_ctl | PU01 c19b0d09a63ff956b9ef526c5413266419e0537c，AS01 180d47f9466dcf5aecea9761e66b0906fbdf373e | AS01 fb96981，PU01 1fcd2b4 |
| mynet_agent | 388c6050d9a21b2783067b09237d18d56655fec1 | 258ecadae100586d55e58160d67e2902aa720556 |
| mynet_desktop | 01c6d48769a19bf7c102f40f9ee001ea165848c3 | 原复核 ffa5938，实际合入 dfa9471356763fa113c0c710f21fb18dced6ee45 |

## PU01 · 修复后通过契约层验收

- 原交付使用 URN 标识和相对文件名跨 Schema 引用，标准校验器无法解析 target。改为注册表内绝对 URN，新增离线检查。三类 Schema、5 份正例及未知版本拒绝通过。
- 补齐三端对目标或重启字段缺失、异常 build_id、盘符路径、大小写字段别名的拒绝测试。版本核心段按有符号 64 位非负整数校验，超界拒绝；纯数字预发布段按长度和字典序比较，避免截断。新增打包函数归档前后签名字节一致性测试。
- 以实际注册表为准，8 个逻辑包、3 个发行版。区间拒绝 ^ 和 ~。签名使用带域前缀的原始字节，分离签名含格式版本及密钥 ID。原交付摘要中的产品、区间、签名描述不能作为实现依据。
- 这是契约和样本验收。Python 版本比较仍由测试脚本实现，实际打包函数只验证矩阵与归档字节。现有生产发布入口未接入新版判定，后续 PU02、PU07–09 仍须做执行链、签名分发和真实目标验证。索引内示例摘要不作为完整发行闭包。

| 复测 | 结果 |
|---|---|
| CTL 的 fixtures/package-upgrade-v2.1/check_schemas.py，使用 uv run --with jsonschema python | 5 份通过 |
| PHP PackageContractV2Test、Pint | 7 个测试、197 个断言通过，格式通过 |
| CTL PHPUnit 全套 | 初验 1 个 ExampleTest 缺前端产物。隔离构建 CTL 前端后重跑，114 项、1940 个断言全部通过 |
| Go 显式指定 MYNET_PU01_FIXTURES 运行 TestPU01，另跑 go test -count=1 ./mynet/upgrade | 4 个专项测试及升级包通过 |
| python3 scripts/test-pu01-contracts.py | 21 组比较、11 个非法版本、13 组区间、5 个签名字节向量通过 |

## AS01 · 初验情况与补验依据

- [盘点报告](as01-inventory.md)及三份证据齐全。隔离测试直接遍历 mcpToolDefinitions 和 mcpMutatingTools 与 JSON 逐名比对，48 项及其中 22 项写分类一致。修正 P0-10，静态表缺少的 9 个写工具中 4 个能动态发现。注册表分类不能代替对所有分支副作用的审计。
- GUI 的 AI 与 repairActions 测试 13 文件 105 项通过；Agent localapi 的 MCP、Network、Acceleration、Upgrade 短测通过；API 的 MyNetAiToolsTest、AiProviderConfigTest、SystemKbContentTest、PublicKbApiTest 合计 26 项、501 个断言通过。本轮未独立复跑原报告的 Rust 套件或真实设备写入。
- 核对 InteractiveQuestionsCard.vue:9 的多字段渲染和 localToolBridge.ts:1699–1706 的动态发现，确认 Node.php:32 与 mcp_network_audit.go:516 的在线状态取值不一致。用户确认、会话隔离和实际设备状态等问题属于后续业务修复，本次没有更改线上行为。
- 补验要求：固定同一测试账号、租户和设备，分别从极致、专家、诊断页、用户面、外部 MCP 进入，记录同一 DNS 意图的目标、补问、预检、取消与副作用计数。再录布局切换、换设备和迟到回复。缺功能时提供不可达证据和原因。生产设备止于只读，写入使用授权的隔离实例。静态分析与单测无法替代此项。该补验现已完成，详见本文开头链接。

## 交接注意

Desktop 的任务分支在原交接后出现 0f50b5a，README 大幅缩减，与 PU01 无关，未纳入本轮。复查发现原验收提交仍继承该提交，因此以 01c6d48 为起点只摘取 ffa5938 的测试改动。相对 2497802 仅新增 scripts/test-pu01-contracts.py，README 未变。无生产部署或发布。
