# 第二轮交接 · PU02 与 AS02

2026-12-18 · [联合顺序](assistant-package-order.md) · [首轮验收](first-round-review.md) · [AS01 补验](as01-comparison.md)

## 起始提交

各仓均从 main 已验收版本开始。CTL 表内提交包含全部代码和补验证据。派工时 CTL 取本文件首次加入的提交，只有交接文档和索引差异，父提交须等于表内 SHA。不要用未来移动的 main 代替本轮起点。

| 仓库 | 远端 | 验收提交 |
|---|---|---|
| mynet_ctl | github | 04c52e2f5aeb09045d2542f73fb8ae60ce5d529f |
| mynet_agent | origin | 258ecadae100586d55e58160d67e2902aa720556 |
| mynet_desktop | origin | dfa9471356763fa113c0c710f21fb18dced6ee45 |
| mynet_gui | origin | 3f49894ef12e423cd42632f16df483e0b21a8197 |
| mynet_api | origin | 9e54eb50b8c530c41284a009bddf57ebd4fef8be |
| mynet_openwrt | github | 5075659bbdd02704299e7f1b109c9db34af687b8 |
| mynet_gnb | github | 9dd71bccaceb539b1ea863cdfc3fdc99bdcd8b0c |
| mynet_utc | github | 4e6ce5400afc006230d235193d46b1da65c334f8 |

在 mynet_ctl 内定位交接提交：

```sh
git log -1 --diff-filter=A --format=%H -- docs/knowledge-base/spec/round-02-pu02-as02.md
```

## 两位 Agent 的共同要求

工作区 /Users/arthur/Devel/WorkSpaceAI/mynet-club。读工作区及各目标仓 AGENTS.md、知识库 AGENTS.md、project-memory.md、对应专项设计与验收表。每个可写仓独立检出，核对完整 base，禁止在共享工作目录切分支、重置别人改动或改 bare 配置。只提交本任务，不改总计划、交接单、现有基线和其他任务文件。保留 .mcp.json、.deployment-info.tmp 等未跟踪本地文件，不读取或提交。遵守本机源码与编译机规则。不得改 vendor、部署、打 tag、发布或推 main。

分别在表中对应远端推自己的任务分支。核对远端 SHA，失败保留本地提交并说明阻塞。交付每仓分支、完整 base/head、变更路径、测试命令和输出、未验证项、风险及后续任务输入。真实端点、模拟、静态检查分别标注。禁止输出凭据、私钥、原始会话或未脱敏日志。完成后停止，等待统一验收。

## A · PU02

执行 [PU02](package-upgrade-v2.1-plan.md)，分支 codex/pu02-verification。主写 mynet_agent/mynet/upgrade 及相关测试。只读 CTL 的 [v2.1 设计](package-upgrade-v2.1.md)、[PU01 契约](package-contracts-v2.1.md)、schemas 和 fixtures。若需改契约，先报告具体样本和影响，不改 CTL。复用 contract_v2.go、sign.go、pubkeys.go、install.go，明确旧签名与 v2 域隔离。不得把测试公钥加入正式信任根。

交付可复用的清单生成、签名验证与受限暂存解包。固定受信目标和预期摘要，先验包体再隔离解包，验原始清单字节和文件集合，检查目标平台、安装要求及来源。拒绝缺件、多件、重复或大小写碰撞、路径越界、危险链接、特殊文件、超额解压和签名错域等情况。任何失败都不得运行包内程序、修改活动目录或触碰用户配置和身份。覆盖有效包、边界值、失败清理和现有安装链回归。使用临时目录和隔离测试密钥，显式指定 MYNET_PU01_FIXTURES，确认没有仅运行内置样本。回报测试前后活动目录摘要、未执行载荷的证据和 PU03–PU07 可复用接口。不要实施 Planner、正式发布或真实升级。

## B · AS02

执行 [AS02](assistant-v2-plan.md)，分支 codex/as02-cloud-audit。依据 [助手 v2](assistant-v2.md)、[AS01 清单](as01-inventory.md)和补验结论，在已有授权测试租户核验官方服务。只读 mynet_api、mynet_gui、mynet_agent，限写 mynet_ctl/docs/knowledge-base/spec/as02-cloud-audit.md 与 as02-cloud-audit-evidence/。不调整生产模型、费用、权限或配置，不发送真实用户和设备数据。

从 composer.json、AppServiceProvider、模块公开路由、userAiChat.ts 和本机 relay 核实浏览器、流式服务、同步问答与租户身份链。用无设备信息的合成问句和授权测试身份验证 capabilities、登录态、流式首帧和终帧、同步回答、会话归属、额度与未开通行为。只用自有测试租户与合成会话验证隔离。区分已部署、未启用、未配置、无权限及网络故障。验证认证失败不降级、已有输出后不重复发送、BYO 不自动换源。需要真实外部推理时仅用批准的测试服务和额度。无可信测试环境时继续本地契约与模拟验证，列出确切阻塞及复测步骤，不能以生产试探或模拟结果冒充真实服务通过。记录脱敏矩阵、风险分级、证据、建议归属及 AS14/AS15 前置条件。不要进入 AS03 或 AS14。
