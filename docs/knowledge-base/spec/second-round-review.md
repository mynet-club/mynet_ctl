# 第二轮独立验收 · PU02 与 AS02

2026-12-18 · [交接基线](round-02-pu02-as02.md) · 验收分支 codex/review-pu02-as02，未合入 main。两个原始提交均已在对应远端任务分支核实。

| 任务 | 起点 | 原始交付 | 结论 |
|---|---|---|---|
| PU02 | 258ecadae100586d55e58160d67e2902aa720556 | e236c24f256549bb909d5c0a57c86c640530d254 | 修复后通过，取 b14c21ee8ff7478da9da198bf21f3421a280aeba |
| AS02 | ee32d4785bad96cc6c5c92df5baf588a58f7f8a7 | 4ed669313b447e5cdb5628e3531faa982cfbb773 | 审计材料部分通过，登录态与额度待补验 |

## PU02

原交付仅新增两份 Go 文件，升级包原有测试通过。新增反例后 6 个子用例在原实现失败，覆盖未传 updater 版本、显式空重启列表、二进制声明通用平台、损坏 gzip 校验尾、TGZ 和 ZIP 目录数量。修复后全部通过。另补包名、版本、构建 ID 独立绑定及依赖字段类型、来源内容变化测试。

- mynet/upgrade/package_v2.go 的 ValidateInstallRequirementsV2 要求提供 CurrentUpdaterVersion。AllowedRestartServices 为 nil 使用全局白名单，非 nil 空列表禁止重启。只允许 GUI 与 LuCI 使用通用架构。
- copyBuildPayloadV2 比对实际写入归档的文件摘要。VerifyAndStagePackageV2 对私有事务内的包体副本限长、核对摘要，只从该副本解包，避免校验和读取对应不同内容。暂存根由调用方控制，禁止指向活动目录。PU14、PU16、PU21 计算空间时须额外计入一份压缩包副本。MaxFiles 分别约束目录与载荷文件数。
- PU07 与 PU10 仍需验证签名索引提供的预期摘要及产品、版本、build_id 绑定。包内声明无法代替 CI 的真实同源构建证明。未在本轮执行实际安装或发布。

复测采用隔离检出，显式指定 MYNET_PU01_FIXTURES 指向交接版 CTL 样本。go vet ./mynet/upgrade 通过，go test -count=1 -v ./mynet/upgrade 通过 73 个顶层测试，含 10 个 PU02 测试，零跳过。go test -race -count=1 -run '^TestPU0[12]' ./mynet/upgrade 通过。失败演练中 13 个活动目录项的前后 SHA256 均为 5dc7fd6c03f76aa089c322d3b98ebf805b201e1f8016464a0dc029c414e0955c，canary_executed=false，staging_leftover=0。

## AS02

[原报告及审阅修订](as02-cloud-audit.md) · [浏览器脚本](as02-cloud-audit-evidence/review_stream.py) · [结果](as02-cloud-audit-evidence/review_stream.jsonl)

原交付六个文件，未改业务仓。原始未认证记录包含生产 GET 和 POST 请求，超出交接要求的隔离测试租户范围。未认证响应只能说明部分入口可达及请求被拒，不能证明任何租户已开通、能推理或计费正确。本轮未重放这些请求。原交付仅含 PHP、Node、GUI 三组模拟输出，无对应执行脚本。PHP 检查对象实际有 28 条记录，不将摘要中的 26 条断言当作独立复测结果。源码默认值无法证明生产配置。

独立复跑 API 4 个测试文件共 26 项、501 个断言，GUI 的 userAiChat 与 dataStreamParser 共 19 项，Agent 的 TestRelay 与 TestAIProxy 通过。另以基线 GUI 构建和 Playwright Chromium 运行 review_stream.py，传入隔离 dist/spa 目录。全部模型、登录及后端响应均为本地模拟，未向外部模型发送请求。

| 场景 | 流式请求数 | 同步请求数 | 结论 |
|---|---:|---:|---|
| HTTP 401、402、403、429 | 各 1 | 各 0 | 被拒后未转同步问答 |
| HTTP 503 | 1 | 1 | 触发同步兜底，仍需服务端确认原请求未被受理 |
| 收到首段文字后断流 | 1 | 1 | 再次提交原问题 |
| 收到工具调用帧后断流 | 1 | 1 | 再次提交原问题 |

定位 mynet_gui/src/components/ai/UserAiAssistant.vue:714–724 及 src/services/ai/userAiChat.ts:210–225。组件对网络异常直接转同步，未区分流已开始和未受理。观察到重复请求，未证明重复扣费或重复工具执行。AS14 应对已输出和结果不明禁止自动重发；AS15 验证工具幂等。按 AS02 只读边界，本轮未改 GUI 行为。

补验需要隔离测试地址、获准测试租户、可验证跨用户归属的测试身份和允许的模型测试额度。核对 capabilities、首帧与终帧、同步回答、会话隔离、未开通与超限、停止后的结算、断流同一请求标识的扣量记录。凭据通过受控授权入口使用，不在文档或对话粘贴。AS02 未完成前不放行 AS14 的真实云端验收。PU07 可基于修复版 PU02 开发，AS03 前置 AS01 已满足。
