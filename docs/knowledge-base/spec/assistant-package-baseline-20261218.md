# PU01 与 AS01 首轮交接 · 2026-12-18

[43 项联合顺序](assistant-package-order.md) · [PU 验收表](package-upgrade-v2.1-plan.md) · [AS 验收表](assistant-v2-plan.md)

## 八仓起点

以下是交接单加入前的 main 提交。API 起点已经包含单独提交的通知模块迁移。CTL 下一次提交只添加本交接单，实际派工时以该文件首次加入的提交为 CTL 起点，可用下方命令唯一定位。基线不随未来 main 移动。

| 仓库 | 跟踪远端 | 完整提交 |
|---|---|---|
| mynet_ctl | github | 02b0e5292e49350a2d9e27dd175b231c40108522 |
| mynet_agent | origin | 201896d01e392736b0d811222aa1f10bd87295ad |
| mynet_gui | origin | 3f49894ef12e423cd42632f16df483e0b21a8197 |
| mynet_api | origin | 9e54eb50b8c530c41284a009bddf57ebd4fef8be |
| mynet_desktop | origin | 249780257a61b48cab7115d273629b45e0d18ee1 |
| mynet_openwrt | github | 5075659bbdd02704299e7f1b109c9db34af687b8 |
| mynet_gnb | github | 9dd71bccaceb539b1ea863cdfc3fdc99bdcd8b0c |
| mynet_utc | github | 4e6ce5400afc006230d235193d46b1da65c334f8 |

在 mynet_ctl 根目录执行，取交接单的首次提交。其父提交应与表中 CTL 值一致。

```sh
git log -1 --diff-filter=A --format=%H -- docs/knowledge-base/spec/assistant-package-baseline-20261218.md
```

基线刻意排除 mynet_api/.deployment-info.tmp 与 mynet_utc/.mcp.json。本轮不读取、不提交这两个本地文件。

## 通用交接约定

两位 Agent 使用独立检出目录或各自独立的 Git worktree，不在同一工作目录切换分支。按仓核实起点与工作区，保留任何已有改动。仅在需要写入的仓库建任务分支。先读工作区 AGENTS.md、知识库 AGENTS.md、project-memory.md 及对应设计、开发验收表。遵守本机源码、指定编译机和凭据规则。不得修改框架 vendor、执行生产变更、发布、打 tag 或推 main。

各自只提交任务文件，提交前检查暂存差异，执行仓库守护和相关测试。完成后推送自己的任务分支至表中跟踪远端，不合并。总计划、任务勾选、交接单和共享索引由验收方统一维护。每仓交付仓名、分支、完整 base/head、变更路径、测试命令与结果、未验证项、下一步依赖。无法推送时保留本地提交并报告原因。不得把模拟检查当成真机通过。

## 提示词 A · PU01

执行 MyNet 分包 v2.1 的 PU01，遵守本交接单通用约定，分支 codex/pu01-contracts。只做 PU01。以 mynet_ctl/docs/knowledge-base/spec/package-upgrade-v2.1.md 和对应 plan 的 PU01 为准。核对现有 CTL、Agent、Desktop 发布工具的真实字段、版本比较和旧产品名。交付包内清单、小包索引、发行基线三类机器可读 schema，产品与旧 ID 映射、目标矩阵规则、签名字节约定和正反样本。用隔离测试数据验证 Go、PHP、实际打包脚本对预发布排序、历史异常版本、范围边界、未知 schema、重复键与签名原始字节的一致性。列出仍需 PU02 或后续任务实现的差距。

限写 mynet_ctl 的契约文件、conventions.md 和专属测试，mynet_agent 的 mynet/upgrade 版本契约及测试，以及确有需要的 mynet_desktop 契约测试。不要改 MCP、助手 UI、真实升级执行链或发布配置。不得使用真实签名私钥。完成后交付证据并停止，不自动进入 PU02。

## 提示词 B · AS01

执行 MyNet 智能助手 v2.0 的 AS01，遵守本交接单通用约定，分支 codex/as01-inventory。只做 AS01 的可复现实测和盘点。读取 assistant-v2.md、assistant-v2-actions.md、assistant-v2-plan.md。对照 mynet_gui 的极致、专家、用户面、诊断页与 mynet_agent 的外部 MCP 入口，追踪同一意图从输入、补参、预检、确认到执行和回执。重点检查 DNS 开关、批量域名、GNB 升级、设备切换、停止后迟到回包。按实际注册表逐项核对全部写工具及表外路径，记录权限、目标绑定、确认来源、幂等、回滚、现有测试和缺口。区分代码事实、模拟验证与真实端点证据。

只在隔离测试环境运行，真实设备到只读预检为止，无授权不得改设备、安装或发送数据给外部模型。缺少环境就记录阻塞及复测方法，继续其余可验证项目。业务仓只读。唯一写入范围为 mynet_ctl/docs/knowledge-base/spec/as01-inventory.md 及同名证据子目录，使用脱敏材料。交付按风险排序的问题清单、文件行号、复现步骤及 AS03 的输入建议。不要改业务实现或进入 AS02、AS03。

## 验收方复核

逐仓取回两个分支，检查 base 是否为 head 祖先，比较 base..head 的提交、文件和完整差异，核对是否夹带他人改动。CTL 两分支都以交接提交为起点，分别对比后再隔离合并复测。PU01 复跑跨语言样本及反例，AS01 复点注册表并抽查入口证据。对照任务验收表标注通过、部分完成或阻塞。修复另起提交，保留原始交付与复测记录。
