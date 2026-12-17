# AS01 五入口同条件补验

2026-12-18 · [盘点](as01-inventory.md) · [首轮验收](first-round-review.md)

**AS01 盘点与对照通过。** 验收的是入口差异已复现、可定位和可复测。下表列出的产品缺陷仍待后续任务修复。试验没有对生产设备、外部模型或云服务发起实际操作。

## 固定条件

用 mynet_gui 3f49894ef12e423cd42632f16df483e0b21a8197 干净源码构建 SPA，Playwright Chromium 驱动真实布局、按钮、输入框、流解析和卡片。每个入口使用新浏览器上下文，固定模拟用户 71001、租户 81001、本机 AS01-A（91001）、已开启加速，输入「关闭本机 DNS 加速」。所有 HTTP 请求在浏览器内拦截。BYO 返回对应工具调用，诊断页与用户面返回语义相同的云端提案。摘要中 AS01-A 来自测试响应，不能证明服务端完成设备绑定。用户面为本机挂载的 /cloud/dashboard，不是生产站点。

第五入口用 mynet_agent 201896d01e392736b0d811222aa1f10bd87295ad 的 Go 客户端经过回环 HTTP 访问临时 MCP 服务，使用真实注册表、处理器与内存代理状态。映射相同设备 A 和开启状态。本机动作没有账号、租户或目标参数，无法将页面登录态作为 MCP 的设备授权依据。客户端将同一意图表示为 enabled=false，用户取消时不发写调用。没有模拟第三方客户端的确认 UI。

## 观察

| 入口 | 目标与补问 | 预检和取消 | DNS 写请求或变更 |
|---|---|---|---|
| 极致 /lite | 当前本机，0 个问题 | 发送后未另查加速状态，有取消，点后已取消 | 0 |
| 专家 /local/home | 当前本机，0 个问题 | 与极致相同，提示高危操作 | 0 |
| 诊断 /local/diagnostics 的 AI 排障 | 提案摘要 A，0 个问题 | 无卡片取消按钮，关闭抽屉再开仍待确认 | 0 |
| 用户面 /cloud/dashboard | 提案摘要 A，0 个问题 | 无卡片取消按钮，关闭抽屉再开仍待确认 | 0 |
| 外部 MCP HTTP | 本机服务，必填 enabled 已知，无交互式补问 | 客户端主动读状态 1 次，取消于派发前。此动作未提供独立预览接口 | 保存 0 次，变更命令 0 次 |

页面计数从提交意图开始，只统计加速路径非 GET 与对应 MCP 写调用。初始化加载状态不计为针对本次变更的预检。取消结果只证明本次没有发出 DNS 写请求，不能替代授权、防重放和写后复测。

- 设备切换。极致模式关闭抽屉，选中 AS01-B，重开后原卡仍待确认且指向当前本机。没有点击执行。交给 AS08、AS09 处理目标变更与旧卡。
- 布局切换。继续点击切换专业控制台，历史问题仍在，待确认卡消失。AS06 要保留结构化步骤，AS05 统一取消语义。
- 迟到回复。分别暂扣极致和云端用户面模型响应，点击停止后再释放。两次均无新卡，输入框可用。本次未复现旧流覆盖，不推断同步兜底、多轮竞争或卸载路径已安全，交 AS07 扩测。

## 复跑材料

[浏览器脚本](as01-inventory-evidence/compare.py) · [七组观察](as01-inventory-evidence/ui-observations.jsonl) · [MCP 客户端](as01-inventory-evidence/mcp_probe.go.txt) · [MCP 输出](as01-inventory-evidence/mcp-result.txt)

在安装依赖的隔离 GUI 检出中执行 VITE_ROUTER_BASE=/gui/ node_modules/.bin/quasar build。使用带 Chromium 的 Python Playwright 执行 python3 compare.py /绝对路径/dist/spa。按记录比较实际结果，后续修复会改变部分观察。将 mcp_probe.go.txt 复制到隔离 Agent 检出的 mynetd/localapi/as01_client_test.go，执行 go test -count=1 -run '^TestAS01Client$' -v ./mynetd/localapi。测试不加入业务仓。
