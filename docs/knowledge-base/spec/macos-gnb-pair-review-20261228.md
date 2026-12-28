# macOS 受管 GNB 与好友设备解除复核

## 版本和证据范围

Desktop 4a4de63 的 v2 Beta 来源仍为 [单包清单](gnb-beta-single-inputs.json)中的 d6bac5c / 0023ba6。商业集成分支已到 98ec5d73b58b91dcd6e3f369773c6385ce193d6f，产品源码 c3a7cc7406c556af451de9b1e70c2cd1d4bf961f。两组都标为 1.7.0-beta。禁止跨构建沿用签名、升级或出口测试结果。宿主、Updater 与 GNB 分别定版。

本轮重新阅读工作区 beta-signed-0023ba6-2FHITe4E 的 lab.py、mac.log 和两架构 stdout。历史受信包摘要与构建 ID 见[受信四包复验](gnb-beta-migration-results.md#受信四包复验2026-12-28)。从 1.6.9.2 起点离线安装时，仅 GNB 切代，篡改包被拒绝，回退恢复配置。另一个已装同版本的 arm64 副本拒绝覆盖，原代保持不变。没有依据将这个起点标成可升级。

工作区 beta-check-syn-J7xPaxM0 的两份 bridge stdout 为历史隔离桥接证据。主出口和备用出口依次失效，arm64 首包分别为 6.280 和 6.282 秒，Rosetta 分别为 7.046 和 6.436 秒。全断阶段每路各发送 66 和 65 包，均无回复。桥接使用 Linux TUN。仍缺独立 Mac 原生 utun、系统服务、Intel 实机和分发签名及公证验收。不得在在用网络注入故障。

## 好友设备解除

本地客户端的本机页面从当前设备和好友设备确定一对，确认时再次核对本机。我的网络从好友设备进入管理连接，逐行显示两端名称和编号。两处共用经过账号认证的 POST /api/v1/route/disconnect-pair。接口只接受 source_node_id 和 target_node_id 作为选择依据。服务端按当前网络区、有效成员、源设备所有权和目标设备好友关系授权。账号本来就能管理本人所有设备，本机选择限制由该页面执行。

事务内撤销该对双向路由，拒绝仍待处理的旧申请。重复解除不处理随后新发的申请。保留好友、设备和其他设备对。提交后为两端重新生成配置，bundles_ready 指生成结果，不能证明离线设备已应用。Agent 沿用 bundle_changed 拉取与刷新，未新增命令。验收须把路由撤销、配置生成与真实隧道停止分开记录。

## 本轮本地结果

Desktop 5f13f67 补充原生 Darwin 临时签名入口。锁定 checkout 干净，构建使用 Agent 的 package-v2.sh，宿主版本参数 0.5.0-rc.20.12、Updater 1.1.5，只生成 GNB 组件。关键信息来自 gnb-darwin-verified-g4p1jca6/evidence/index.json 和 matrix_build.stdout。两包外签、包内签名、文件摘要、四工具架构、临时代码签名均通过。两个主程序均运行并报告 Dev 1.7.0、协议 1.7.0、probe-v1、probe-v2、proxy 和 UTC 配置能力。amd64 通过 Rosetta 执行。

| 仅限本地测试的构建 ID | pkg.tgz SHA-256 |
|---|---|
| local-1-darwin-arm64-3999f46bc642aded | 5549faf473be28400cf38be4bc437b6ec81877d90cecf60ceb526f2e605690d5 |
| local-1-darwin-amd64-9067239e66f1a016 | 4ff490596706c275bdc2520438086af2bda49a51f7154f7193787b6574553ba3 |

测试签名公钥标识 227e5df0，临时私钥已删除。另行核验历史 0023ba6 受信包，公钥标识 7785d077，两包摘要与原记录一致，外签、清单签名和八个 Mach-O 的严格验签通过。未变更发行锁、渠道索引或任何在用安装。

另在干净的 98ec5d7 工作树通过 gnb-dist.sh 导出 c3a7cc7。两架构八个程序架构及临时严格验签通过，主程序版本、协议和 Probe v1/v2 一致。该工作树 check-proxy 配置检查 52 项通过，多出口 5 组通过，含主备依次断开、全断和恢复。这是隔离的程序逻辑测试，未在真实网络上切换出口。

gnb-darwin-final-batch-s2nwtbva 中 TestFrozenTCPRetry 分别取上述 0023ba6 新构建包的四个程序，以临时信任重新封装，在模拟运行时从 1.6.9.2 夹具升入，逐个比对程序，再回退核对原代与构建 ID。两个架构均通过。未用原版 Updater 直接安装这些临时签名包。

API d84df3f，GUI 1ac7b1b 和 335eff9。工作区回归覆盖 API 67 项、GUI 27 项，类型检查零错误。隔离库验证解除前双方最新配置互含对方公钥，解除后双方保留公钥字段且去除对方，重复操作成功，旧申请重放被拒，额度释放。Vue 挂载测试使用模拟接口，确认列表只提交所选设备对、移除选择、刷新状态，本机身份切换后旧确认失效。未接触真实好友或生产服务。

最终以独立归档复核为准。API d84df3f 四组共 64 项、420 条断言，GUI 335eff9 七组共 27 项，类型错误 0 条。工作区多出的 3 项为并行改动中的配置包用例，未纳入本次提交。独立归档批次 mynet-clean-commits-retry.Cfrkj7Ez。
