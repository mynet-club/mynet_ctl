# 第四轮联合验收 · PU08 与 AS04

2026-12-18 · 第三轮已快进合并并推送，经远端 main 核验。第四轮仅提交到本地任务分支，未发布、未部署。

## 提交记录

| 仓库 | 第三轮远端 main | 第四轮初稿 | 第四轮修复 |
|---|---|---|---|
| mynet_ctl | 1b63e1acaa3b2e0d5bcc34b3feead150f8116fd5 | 61087d2cf4e3040b8ed70b096a115a4042d306f9 | 33aef552d1d8997e57db7ca1773500d95e670070 |
| mynet_agent | cbef2ee16382e3ca44206becf0dba8fd4c243564 | a8bc90ed6772f46b68e93680549d482aa8bb9244 | 5011342d70a366e2b0c47c0f7a50ffd8ac15282e |
| mynet_gui | 4342f3b7f4934d012b0380745fd9fd71151ce58b | 无 | 无 |

CTL 分支 codex/r4-pu08 在修复提交后另加本文。Agent 分支 codex/r4-as04 必须使用修复版。初稿仅供审阅差异，不可单独合入。

## PU08 · 后端通过

Gemini App Neon 完成三档目标规则、登记、查询与签名验证。POST /api/v2/bundle-manifests 使用 release:upload 权限。GET /d/v2/{edition}/bundle-manifest.json 和 /d/v2/{edition}/sequences/{sequence}/bundle-manifest.json 支持同路径追加 .sig。按通道和目标查询，签名覆盖原始字节。CLI 不要求桌面壳。旧 release-manifest 的 latest 与指定版本保留。

- 修复时按固定顺序获取 PU07 产品锁，阻止并发更新候选。拒绝已撤销的索引签名密钥和损坏的依赖记录。
- 隔离 SQLite 下 make test 通过。PHPUnit 共 134 项、2229 个断言，前端未构建跳过 ExampleTest 一项。变更 PHP 文件 Pint 通过。全仓 make check 卡在原有 ManifestService.php、CreatesCtlTables.php 和 ManifestEndpointTest.php 的格式问题。
- 额外使用临时签名材料、已登记的候选和测试安装器，经回环 HTTP 验证 CLI 最新与指定序列的响应字节、Ed25519 签名及 PU01 Schema。两个进程并发写同序列不同内容，一次成功、一次冲突。未验证生产数据库并发或真实安装器。组合发布由 PU09 接入，客户端信任与撤销由 PU10 接入。

## AS04 · 服务端隔离验收

MiMo Token Plan 初稿未通过回归，停止该进程后由 Codex 接手。普通 WebUI Cookie 与助手授权分离。外部 MCP 写动作只生成预览。可信宿主需通过进程内 RotateAssistantToken 建立独立凭据，保管凭据并在收到独立用户事件后调用确认与执行接口。严禁把凭据、确认随机数或可代签的接口交给模型。未注入时拒绝确认。主体与会话由可信端核对，不得把预览请求头当作身份证明。

- 修复混合工具只读分支、远端目标与重新预检、升级参数、缺少确认的执行请求、并发回包竞态及凭据轮换后的旧授权。按主体、会话、目标、参数摘要、状态和有效期检查，消费后记录结果。无复测依据时保留未知状态。
- 回归使用临时目录和模拟执行器。覆盖伪造、过期、跨设备、撤权、状态改变、16 路并发一次写入，以及同一请求重放。旧网络执行器测试保留底层行为断言，另通过 MCP 和可信接口验证授权链路。升级锁用本机升级 API 验证，MCP 请求另验零写入。
- 当前为进程内操作记录。重启后旧确认无效，须重新预览。跨进程恢复留待 AS09。AS05 尚未接入宿主和确认卡，现有外部 MCP 自动写入将停止，合入前应安排客户端配套。未在真实路由器、生产租户或远端设备执行写入。新升级规划器的 plan_id、generation 与 transaction_id 联动仍依赖后续升级任务。

Go 全量测试 25 个包通过。AS04、MCP、NetworkClientParity 的竞态检测通过。另以 -race -count=20 复测并发消费、撤权、凭据轮换和普通 Cookie 拒绝用例。结论为服务端范围通过，端到端客户端确认待 AS05。

下一轮按[联合顺序](assistant-package-order.md)安排 PU10 和 AS06。AS02 真实租户补验仍未关闭。
