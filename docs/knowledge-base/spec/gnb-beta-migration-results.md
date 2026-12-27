# 1.7.0-beta 新架构迁移验证记录

2026-12-28 本地验证。唯一活跃 GNB 线为 beta/1.7.0。未推送、打标签、签发正式包、安装到在用设备或变更生产渠道。参见[迁移前审计](gnb-platform-audit-1.7.0-beta.md)及[版本计划](mynetgnb-release-plan.md)。

## 过去 24 小时的移动改动

审计窗口为北京时间 2026-12-27 00:45 至 12-28 00:45。检查本地所有引用和 HEAD 祖先。两仓窗口内无未进入主线的本地提交，初始工作树差异仅为上一轮中断的 Bridge 提取。未检查未推送到本机的外部仓库。

| 端 | 已吸收的提交 | 产品路径和复验 |
|---|---|---|
| iOS | afbb035、7149b9f、6e5b42b、e770aa7、5a34947、1bed73c、4ee771d、a573c98、11647dd | App 与 PacketTunnel 的监听器移交、链路状态、默认出口、蜂窝切换、首次 RTT 和共享移动辅助代码。两种 SDK 完整编译，宿主测试覆盖移交和重绑 |
| Android | 9f30c86、6908155、d9f807e | VpnService、JNI、MobilePath、出口实测路径及同一 GNB 锁。Kotlin 换网测试、原生链路用例和 ARM64 Debug 构建 |
| Agent | 333b830、534f403、249b31c | shared/mobilegnb 的端点限制、漫游回程、重绑后的 Probe 需求刷新、无 Probe 时的原生节奏。两端直接编入 endpoint.c。地址消毒器和未定义行为消毒器用例、回环测试通过 |

结论限于已提交产品源码及本轮构建。不能由此认定在用手机已运行这些版本。

## 五批结果

1. **构建来源**。工具 caf52ee，实际 GNB 源码 feb157b。Desktop 83969a9 在 Beta 构建后记录四个程序摘要、平台、架构、Agent 与 GUI 提交，在原生安装器准备阶段校验。macOS 在签名步骤后记录。只作为本地构建一致性检查。Android 149ba7e 修正旧 Debug 名称，并直接检查 APK 内的 ELF。OpenWrt 沿用包内清单及版本锁。
2. **移动共用代码**。Agent 50b7251、Android 4834729、iOS 45258e2。统一网关输入校验、DNS 缓存与刷新取消、Local API 的公共装配。平台 DNS 查询时限、VPN 所有权及 iOS 应用和扩展之间的监听器交接继续独立。Android 旧配置如含用户信息、查询串、非法端口或不合规则的单标签主机，校验会拒绝，验收时应覆盖已有配置。
3. **运行状态**。Agent 255b76d、Desktop 0501a6a、GUI c024678、OpenWrt 5038552。将 recovering 从驱动事实传到本地界面。只有可达且处于恢复期的出口显示恢复确认，未知和旧字段保持旧行为。没有改变链路判定、设备心跳或活动层选择。OpenWrt 当前提交可消费 exit_runtime.summary，获取该数据的 RPC 查询参数和 Agent 的对应输出仍有并行开发，未将其计入端到端验收。
4. **受管 UTC**。Agent 1ac8c8d、Android 78d662d、UTC 3da55cb、iOS a738daf。公共运行时按代次启动、轮询、停止。Android 保留显式暂停。iOS 使用独立设备和模拟器静态库，只有 PacketTunnel 允许启动承载。首次策略确认前不启动 GNB 工作线程。异常时停止承载并拒绝无授权回退。此次未修改任何在用设备的配置或租约。
5. **跨端验证**。Agent f09d185 新增 Linux 内核 SNAT 测试。结果见下。仍需独立实机完成剩余网络和升级验收。

## 重建输入

在 mynet_ctl 根目录运行。目标目录必须不存在。导出仅使用锁内提交，不复制并行工作区。先验证再复制到构建临时目录，构建产生的新增文件会使原始输入验证失败。

```sh
python3 scripts/gnb_beta_inputs.py check
batch=$(mktemp -d)
python3 scripts/gnb_beta_inputs.py export "$batch/source"
python3 scripts/gnb_beta_inputs.py verify "$batch/source"
```

[锁文件](../../../scripts/gnb-beta-inputs.json)记录 8 仓提交和文件清单摘要。导出的 mynet_gnb_integration 是产品源码，不含工具树的 Git 历史。仅将此导出用于隔离编译，Desktop 的渠道核对仍需本地 Git 工作树。变更输入后应重新审查和冻结，不能复用旧制品摘要。本轮验证 3519 个文件，同时篡改源码与导出清单的反例被拒绝。

## 验证边界

- Agent 公共模块、Android/iOS Bridge 的 Go 竞态测试通过。控制面、生命周期、UTC session、driver、mynet、localapi、Go 托盘、mobilebridge 和打包工具包测试通过。首次以纯归档运行时，来源测试缺少 Git 元数据且统一设置的 MYNET_HOME 与卸载 dry-run 的临时路径冲突，改用相同提交的独立 Git 克隆和临时 HOME 后复验通过。
- 升级包 106 项顶层测试通过，含版本比较、迁移、事务和回滚。TestLaunchdIsolatedService 因缺少隔离测试 plist 跳过。没有使用系统生产服务代替。Desktop Local API 15 项、WebUI 恢复状态测试、OpenWrt RPC 和界面 66 项通过。
- Android ARM64 Debug APK 确认版本名 1.7.0-beta、包含 libgnb、libmynet_agent、libutcd。三库 ELF LOAD 与 APK 16 KB 对齐通过。iOS ARM64 设备和模拟器 SDK 均完成 App 与 PacketTunnel 无签名 Debug 构建。最终扩展含 mn_utcd_start、MynetUTCPrepareV2 和 gnb_ios_utc_healthy。iOS 宿主模拟覆盖能力缺失、旧受管历史、策略未确认、重复启动、失效与停止。4097 包写入和换网回归通过。
- macOS ARM64、Windows x64、Linux x64、OpenWrt x64 musl 均编译 GNB 四个程序并核对架构。Windows 仅在指定编译机构建。Linux 独立网络命名空间内的 3000 包全部送达，分布为 2053、653、294。三出口逐级关闭、全关零送达、逐级恢复、主进程退出和重启符合预期。
- UTC v3 隔离 TUN 测试观测到两端 GNB 收发计数，Relay 帧从 0 增至 56，Control 数据帧为 0。撤销投影后 TUN 和代理 TCP 均阻断，重新授权后恢复。嵌入式 utcd 100 次启停，线程、描述符及信号处理器稳定。Linux 测试不代替 iOS Network Extension 与 Android VpnService 的真实业务证据。
- 旧 Beta 工作树的 mynet、src 和 Makefile.inc 与 e21bb0c 一致，移动重试测试文件内容也一致。feb157b 在此基础上集成 Proxy 等增量。Linux 的 iOS 特性构建在独立命名空间中阻断直连包再解除，捕获到两端重试和应答。
- 使用 scripts/test-gnb-nat.py（Agent 仓）分别验证 Beta 对 Beta，以及 Beta 与 9dd71bc、f5cbfff 互换两端角色的四组混用。每组有独立路由器和两个端点，Linux nftables 对客户端 UDP 端口进行 39101 → 49101 转换，核对规则计数及正反方向 TUN。五组共 50 次计数探测，50 次收到回复。两种旧版本分别作为出口时，三个出口各收到 100/100，旧客户端固定出口各收到 100/100。未将旧版本缺少入口标志解释为入口关闭。

## 本轮制品摘要

摘要只用于追溯本次隔离构建。未分发二进制。设备及模拟器条目指 App 内 PacketTunnel.debug.dylib。

| 目标 | SHA256 |
|---|---|
| Android Debug APK | 2cbb8a4fb8c35de1a42bb753650b25312ebb94c90446c3c6821fcac594b13497 |
| iOS 设备 | 8dd54fad38eda7fb4c70d4b347c160d6f6564e36ce43fa831e19d5e32e89d6c5 |
| iOS 模拟器 | b9e254c0179e96444bae85ad4e2373e070df4a91584b381cbc6de2d0b797cb4a |
| macOS GNB | 85c0ccac7f05a95dac502fed286c1374dedb95dfc29c7e5aed8b478a5136d87b |
| Windows GNB | 0dac30307555b8c89c64f70370b27ad13ca43237734bb68efa3ed597c38df22b |
| Linux GNB | 9148c618a74a6da583464e55f2a8ca38067d8e7d1f32ed54c4d027d499b61bc5 |
| OpenWrt GNB | 2117f4e4fb55ca00cae7d4e2976a6d673a59ab35668d043a6429bf9d67e7e651 |

## 剩余准入条件

- 移动端使用专用设备和隔离网络，核对首次受管、双向应用流量、承载计数、授权撤销、换网与停止重连。iOS 增测 App Group、后台移交和 Jetsam 峰值。Android 增测 socket 保护和 VpnService 重绑。禁止以在用设备替代。
- Windows 服务、macOS 测试 launchd、OpenWrt 原生包安装及路由恢复需在独立环境完成。跨平台升级与回滚需核实旧版数据、设备身份、包摘要、隧道恢复和不可自动降级的 1.7.0.1。现有程序和事务测试仅覆盖其中一部分。
- 并行任务提交 Agent proxy_api.go、OpenWrt mynet.uc 等入口后，按提交重新冻结输入，验证本地 WebUI 和 LuCI 的实际出口列表及选中层。当前提交只对服务端具备相应字段的情况提供展示。未将并行任务的改动纳入本次提交。
- 维持 Beta。上游正式源码、授权边界、跨端验收和正式构建仍按版本计划单独核实。

## 追加复验（2026-12-28）

- Agent b36b3b3 仅增加 Darwin 测试文件，产品输入锁仍指向 f09d185。以 MYNET_TEST_USER_LAUNCHD=1 运行 TestLaunchdUserService，临时用户域的 sleep 服务经过两轮启动、确认运行、停止和卸载，退出后服务不存在。TestLaunchdUnloadAndRetry 同时通过。未启动系统域守护程序，原有系统域测试仍缺专用 plist。
- 通过 sh scripts/check-gnb-exit-contract.sh <隔离快照目录> 复核第三批。脚本将模拟的 CLI 输出送入真实 Agent HTTP handler，再把 JSON 响应交给 LuCI 的恢复标签函数，同时核对 RPC 查询参数。没有访问运行中的路由器。覆盖未请求实时数据、恢复中、旧字段缺失、不可达、未知节点及活动层保持。
- 冻结的 8 仓输入复核 3519 个文件一致。上述接口验收在冻结版本返回 HTTP 200 但实时读取次数为 0，因此没有通过。包含并行工作区改动的隔离副本通过，TestExitRuntimeOptInAndExplicitClear 也通过。两类输入严格分开，待相关提交交付后更新锁并复验。该检查不替代设备级测试。
