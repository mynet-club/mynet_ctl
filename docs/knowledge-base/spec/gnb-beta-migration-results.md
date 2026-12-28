# 1.7.0-beta 新架构迁移验证记录

2026-12-28 本地验证。唯一活跃 GNB 线为 beta/1.7.0。未推送、打标签、签发正式包、替换在用设备上的 MyNet 应用或变更生产渠道。参见[迁移前审计](gnb-platform-audit-1.7.0-beta.md)及[版本计划](mynetgnb-release-plan.md)。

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

- 移动端使用专用设备和隔离网络，核对首次受管、双向应用流量、承载计数、授权撤销、换网与停止重连。iOS 增测 App Group、后台移交和 Jetsam 峰值。Android 增测 socket 保护和 VpnService 重绑。在用设备只执行获准的离线测试，保持当前网络和 VPN 配置。
- 本轮按要求跳过 Windows。macOS 系统域服务和 OpenWrt 实际隧道路由恢复仍需在独立环境完成。跨平台升级与回滚需核实旧版数据、设备身份、包摘要、隧道恢复和不可自动降级的 1.7.0.1。现有程序和事务测试仅覆盖其中一部分。
- 并行任务提交 Agent proxy_api.go、OpenWrt mynet.uc 等入口后，按提交重新冻结输入，验证本地 WebUI 和 LuCI 的实际出口列表及选中层。当前提交只对服务端具备相应字段的情况提供展示。未将并行任务的改动纳入本次提交。
- 维持 Beta。上游正式源码、授权边界、跨端验收和正式构建仍按版本计划单独核实。

## 追加复验（2026-12-28）

- Agent b36b3b3 仅增加 Darwin 测试文件，产品输入锁仍指向 f09d185。以 MYNET_TEST_USER_LAUNCHD=1 运行 TestLaunchdUserService，临时用户域的 sleep 服务经过两轮启动、确认运行、停止和卸载，退出后服务不存在。TestLaunchdUnloadAndRetry 同时通过。未启动系统域守护程序，原有系统域测试仍缺专用 plist。
- 通过 sh scripts/check-gnb-exit-contract.sh <隔离快照目录> 复核第三批。脚本将模拟的 CLI 输出送入真实 Agent HTTP handler，再把 JSON 响应交给 LuCI 的恢复标签函数，同时核对 RPC 查询参数。没有访问运行中的路由器。覆盖未请求实时数据、恢复中、旧字段缺失、不可达、未知节点及活动层保持。
- 冻结的 8 仓输入复核 3519 个文件一致。上述接口验收在冻结版本返回 HTTP 200 但实时读取次数为 0，因此没有通过。包含并行工作区改动的隔离副本通过，TestExitRuntimeOptInAndExplicitClear 也通过。两类输入严格分开，待相关提交交付后更新锁并复验。该检查不替代设备级测试。

## 设备及虚拟机复验（2026-12-28）

再次导出锁定的 8 仓，测试前后校验 3519 个文件一致。GNB 使用 feb157b。以下测试均未切换手机网络或连接生产节点。

| 环境 | 操作和观测 | 范围 |
|---|---|---|
| Android ARM64，API 37 | 在 adb 临时目录执行独立程序。peer、traffic、endpoint、Smart DNS、两组 Go 桥接的 6 项测试通过。ART 运行 MobilePathTest 通过，覆盖蜂窝地址变化、层级、接收证据、到期和重启。NDK 编译实际 Proxy 选择器，复用 iOS 出口样例，补测缺少 PONG 时的原生中继和两个入口逐个关闭。选择、过期、切换、恢复及全部关闭均符合预期 | 手机原应用 1.7.38-local.13 的进程号保持不变。未启动 VpnService，未进行物理换网 |
| iPhone 13，iOS 27.0.1 | 独立 XCTest 使用真实 ExitLinkState、GnbConfigParser 和设备静态库。测试构建通过。首次启动被系统拒绝，提示开发者证书未受信任。加入原生选择器后重试，设备锁屏超时 | 未取得真机用例结果。复用 Roam 开发测试程序标识，未替换 MyNet Build 25，未执行切网自动化 |
| Orb Linux ARM64 | 在独立网络命名空间里，内核 SNAT 正反各 5/5。三出口分配 2054、652、294，共 3000/3000。逐级故障、全关零送达、恢复和进程重启通过。UTC v3 Relay 帧从 0 到 53，Control 数据帧为 0，撤销阻断 TUN 和代理 TCP，重新授权后恢复 | 独立虚拟链路，未改宿主网络 |
| QEMU OpenWrt 24.10.1 ARM64 | SDK 24.10.8 构建本地 mynet-gnb 1.7.0~beta-r261227172。无网卡、临时磁盘上 opkg 安装，核对四个程序和 GNB 版本，卸载后四个文件均不存在，路由表前后一致。驱动混版、版本排序、旧版识别、所有权、原生安装、套件状态、事务及旧版保护共 8 项通过。原盘 SHA256 不变 | 事务使用模拟服务，覆盖 7 个阶段及手动回滚子用例。安装卸载未启动真实隧道。未做在用路由器升级 |

本轮本地 IPK SHA256 为 `3249428bdce8ddc236f80a5d970d81caca5509dd103021401db14d9ce2cf80cc`。未发布。

复验入口为 ctl 6ded1db。以下命令默认只编译 iPhone 用例。第三个参数传入已授权并解锁的设备 UDID 才尝试执行，使用已有的 Roam 测试程序标识。OpenWrt 制品目录应只含一个对应 IPK，另放同批 Linux ARM64 的 mynet/driver 和 mynet/upgrade 测试程序，分别命名为 driver.test 和 upgrade.test。

```sh
bash scripts/test-gnb-ios-offline.sh "$INPUT_ROOT" "$IOS_ARM64_LIBGNB"
python3 scripts/test-gnb-openwrt-vm.py "$OPENWRT_QCOW2" "$ARTIFACT_DIR"
```

Agent b36b3b3 和 OpenWrt 5038552 的实时出口入口仍有工作区改动，未更新冻结锁。第三批的已提交接口验收仍待交付。

## 本地制品核对

[制品目录](../../../scripts/gnb-beta-artifacts.json)将当轮审核的目标、架构和摘要与完整冻结输入绑定。在 ctl 根目录执行下列命令，第四个位置参数传入本地制品文件，清单保存在源码目录外。设备和模拟器分别传入对应的 PacketTunnel.debug.dylib。Android 使用完整 Debug APK，macOS 和 Linux 使用 gnb，OpenWrt amd64 使用 gnb，OpenWrt arm64 使用本轮 IPK。

```sh
python3 -B scripts/gnb_beta_artifacts.py record "$INPUT_ROOT" ios-device "$DYLIB" "$BATCH/device.json"
python3 -B scripts/gnb_beta_artifacts.py verify "$INPUT_ROOT" ios-device "$DYLIB" "$BATCH/device.json"
python3 -B scripts/check_gnb_beta_artifacts.py "$INPUT_ROOT" ios-device "$DYLIB"
```

清单列出源码锁、工具提交、移动适配文件摘要、预期扩展与目标制品摘要。record 仅接受目录内已审查的摘要，拒绝覆盖已有记录。外部源码路径或禁用扩展的环境会留下开发标记，verify 拒绝该记录。升级输入或重新构建后必须重新审查目标和摘要。此检查只识别本地已知制品，不能从二进制证明编译选项、构建历史或当前运行进程的身份。安装器仍需通过 Desktop 原有四件套检查。

本次从本地留存的 iOS 设备与模拟器动态库、macOS ARM64 gnb、OpenWrt ARM64 IPK 重新生成并核验。Android、Linux amd64、OpenWrt amd64 仅收录前次编译记录，未取回原制品复验。反例覆盖替换制品、错误 Agent 提交、移除 Probe、外部源码目录及禁用受管扩展。

## Android UTC 和 Linux 服务复验（2026-12-28）

### Android ARM64 真机

ctl 34afc0b 在独立编译目录内构建，测试在手机的临时目录执行。从 ctl 仓运行 `bash scripts/test-gnb-android-utc.sh "$INPUT_ROOT"`，可选第二个参数为编译机已有的 openssl-3.5.10.tar.gz 绝对路径，由构建脚本校验摘要。无需安装 APK。原 MyNet 进程在测试前后保持不变。

- 使用 Android 构建宏执行 UTC 策略与运行时测试。IPv4 和 IPv6、续期与状态重置、原生地址保留、发送失败、过期、撤销及延迟到达的桥接路径通过。转发样例使用回环套接字，沿用测试 Makefile 的 GNB_NO_PROBE，不能证明全量 Probe 或 VpnService 的业务路径。
- 服务、代次与断写测试仅调整临时目录。覆盖配置丢失、状态 v1 到 v2、重启后的代次保护、单副本损坏和恢复，初次写入与更新共 288 例通过。
- 真实 ARM64 libutcd.so 连续 100 次启停，检查重复启动被拒、重复停止、线程数、文件描述符和信号处理器。测试回调拒绝建立网络连接。未验证系统 VPN 授权、保护套接字后的实际传输或切换无线网络。

### Orb Linux ARM64

使用 Agent 41fd676 的测试脚本，Agent CLI 仍从 f09d185 构建。1.6.9 来源 9dd71bc，Beta 来源 feb157b。两套四件套各自构建，配置与测试身份在同一临时目录中保留。使用 systemd 255 的独立临时单元，执行真实的 `mynet utc driver-run --binary … -c … --systemd`，启动前校验版本，启动后核对进程文件及网络命名空间。只在独立虚拟机运行。

```sh
unshare -n python3 scripts/test-gnb-nat.py "$LEGACY_BIN" "$BETA_BIN" --agent "$MYNET_CLI"
unshare -n python3 scripts/test-gnb-nat.py "$BETA_BIN" "$BETA_BIN"
```

- 客户端依次运行 1.6.9、切换整套 Beta、强制终止后由 systemd 自动重启 Beta、回滚到原套件。对端始终为 Beta。四阶段经实际内核 SNAT 和 TUN 各正反 5 次，共 40/40。停服后客户端 TUN 消失，临时单元已回收。纯 Beta 对照组 10/10。将 Beta 误作旧版时被拒绝。
- 本次以原子替换测试套件目录链接验证服务和数据面恢复。没有调用正式升级器、安装生产服务或切换发布渠道。完整签名包及存量受管身份的升级验收仍需另测。前次 Orb 残留目录已在虚拟机内核对并删除。

## Linux 签名包与出口接口复验（2026-12-28）

Agent c756862 增加可选的 TestSignedGNBLinuxLab。Orb Ubuntu ARM64 中以独立网络命名空间运行。产品输入仍为 f09d185，另加测试文件，使用 41fd676 中的 NAT 脚本。三个 GNB 源码目录分别从 9dd71bc、feb157b、90ae65c 的本地归档构建。最后一个仅用于验证历史版本保护，未恢复候选定位。

复验目录需包含以下内容。测试进程自行生成一次性测试签名，不能用于发行。

- bin 内为 Linux ARM64 的 mynet、mynetd（本地测试版本 0.5.0-rc.15）和 mynet-updater 1.1.5。使用 CGO_ENABLED=0，未构建发行版文件传输扩展。
- legacy、mynet_gnb_integration、four 各含对应版本的 gnb、gnb_ctl、gnb_es、gnb_crypto。
- scripts/test-gnb-nat.py 和用 go test -c 编译的 mynet/upgrade 测试程序 upgrade.test。

在独立 Linux 虚拟机的复验目录执行，要求具备 unshare、TUN、nft 和 iproute2。未设置测试变量时此用例跳过。

```sh
MYNET_GNB_PACKAGE_LAB="$PWD" unshare -n ./upgrade.test -test.v -test.timeout=6m -test.run '^TestSignedGNBLinuxLab$'
```

1. 真实 V2 事务执行器安装 Agent、Updater 和 1.6.9 四件套。改动 Beta 压缩包一个字节后，验签拒绝，活动代次未变。
2. 测试签名有效但混入旧版 gnb_ctl 的套件触发 R2 检查，事务自动回滚，恢复旧版流量。
3. 正常安装 1.7.0-beta。重复同一请求保持事务 ID，未重复激活。手动回滚恢复初始代次。
4. 单独安装历史 1.7.0.1 后拒绝降级到 Beta，活动代次及四个程序保持不变。
5. 每次检查从 current/bin 比对实际四件套文件。五次激活或恢复各经双向 SNAT 和 TUN 探测 10 次，共 50/50。用隔离探测回调代替系统服务控制，未调用生产签名或在用服务。真实 systemd 的验证见上一节，二者尚未覆盖存量设备身份和线上升级通道。

第三批冻结提交再测仍为 HTTP 200、runtime reads=0。仅叠加 Agent 的 mynetd/localapi/proxy_api.go 和 LuCI 的 root/usr/share/rpcd/ucode/mynet.uc 无法编译，缺少 shared/domain/config_schema.go 的 RuntimeExits 和 mynetd/localapi/acceleration_api.go 的 requireConsumerAcceleration。加入两者后接口检查通过。重复节点的策略测试还依赖 shared/domain/proxy_policy.go。隔离副本加入上述文件、两个相关测试文件及 LuCI 的 proxy.js 后，TestRuntimeExitsPreservesGatewayPlan、TestExitRuntimeOptInAndExplicitClear 和 check-gnb-exit-contract.sh 均通过。该脚本用模拟 CLI 输出验证 HTTP 与 LuCI 的数据约定。工作区变更仍未计入冻结锁，实际 CLI 和本地界面需待交付后复验。

## 解锁后的双机复验（2026-12-28）

此次两台手机均已解锁。iPhone 此前的证书与锁屏阻塞已解除。UI 测试程序在启用系统自动化时超时，改用 SwiftUI 宿主和普通 XCTest，无需打开 UI 自动化。入口仍为 scripts/test-gnb-ios-offline.sh。执行时占用 Roam 测试程序标识，复验后从同批 iOS 归档的 tests/roam-ui 重新 build-for-testing 并安装 RoamUITests-Runner，未启动切网用例。MyNet 仍为 Build 25。

iPhone 13 的八项测试全部通过。覆盖蜂窝租约变化与停滞恢复判断、出口链路状态、原生选择器故障切换、启动默认出口、数据包桥接、UTC 启动门控、UTC 策略及 UDP 回环收发。桥接用真实 PacketFlowBridge 和内存模拟的 NEPacketTunnelFlow，送达 4097 个交替 IPv4、IPv6 包，重绑期间写入未阻塞。UTC 启动门控使用隔离的模拟承载，策略和 UDP 回环使用真实设备静态库。

Android ARM64 在临时目录重跑原生选择器、peer、traffic、endpoint、Smart DNS、两组 Go 桥接共六项用例、Kotlin MobilePath，以及 UTC 策略、运行时和转发，全部通过。临时目录已清理，原应用 1.7.38-local.13 进程号未变。

以上证据只覆盖真机上的隔离测试程序。未启动系统 VPN，未执行 Wi-Fi 与蜂窝网络的物理切换，未替换在用 MyNet。实际扩展与 VpnService 的承载切换仍待隔离网络验收。

## 两台在用手机的 VPN 换网（2026-12-28）

两机起始均为 Wi-Fi 已连接、MyNet 未连接。只操作本机已选设备，未修改 VPN 配置、节点或控制面。iPhone 13 为 MyNet 0.1.0 Build 25，Android 为 1.7.38-local.13（10764），Android 安装包 SHA256 为 `332fff4f1c70f33e361af18748db7bdc0c8e732b0291a38826e07364b74662b0`，与冻结 Debug APK 不同。iPhone 也未证明安装包来自冻结构建。以下为在用版本的现场结果，不能据此签收 feb157b 的移动发布包。

- Android 独立切换时，系统同一 VPN 网络、同一 tun0 从 Wi-Fi 切换到蜂窝再回到 Wi-Fi。蜂窝期间界面为已连接，在线设备 2/15，返回后 6/15。未用其他设备的业务流量作为验收证据。
- iPhone 独立切换时，PacketTunnel 进程保持不变。蜂窝阶段 Wi-Fi 接口无 IPv4，蜂窝接口有 IPv4。界面显示隧道已连接，收发计数归零，Wi-Fi 返回后重新增长。单独看界面不足以判定数据路径。
- 两机互测时只从 Android 的 tun0 向 iPhone 当次显示的组网地址发送 ICMP，先检查 Android 到该地址的专用 /32 路由。基线 3/3。Android 切蜂窝约 10 秒后 0/3，回 Wi-Fi 早期两个窗口均为 0/3，之后恢复 3/3。iPhone 切蜂窝后两次均为 3/3，回 Wi-Fi 早期两次均为 0/3。在线数和总流量不能代替指定对端的回包。
- 延长 Android 换网测试，iPhone 固定在 Wi-Fi。换网前 2/5。Android 切蜂窝约 13 秒后记录持续无回包并自动重连，从开始探测到首个应答约 58.72 秒，65 包只收到序号 58–65。重新开启 Wi-Fi 后首包约 0.36 秒，但 36 包只回了第 1、2、36 包。这个窗口包含重新关联过程，首包时间不能代表稳定恢复。
- 延长 iPhone 换网测试，Android 固定在 Wi-Fi。切换前 0/14，蜂窝阶段 0/36。重新开启 Wi-Fi 后，从开始探测到首个应答约 15.7 秒，共 53/68，序号 16–68 连续收到。此轮蜂窝阶段确认 Wi-Fi 接口无 IPv4、蜂窝接口有 IPv4，结束时 Wi-Fi 接口重新取得 IPv4。
- 结束时两机均已恢复 Wi-Fi，MyNet 已断开。iPhone 无 PacketTunnel 进程，移除临时测试程序并恢复原测试程序。Android 无 VPN 网络和 GnbVpnService，移动数据设置与原值一致，USB 共享上行仍为 WLAN。未更新手机上的 MyNet。

两轮长测均出现换网前基线丢包。这里只能确认隧道状态与指定对端的可达性存在偏差，无法仅凭单向 ICMP 把故障定位到某一端或具体模块。复验时应先确认两端实际安装包与冻结输入一致，在稳定基线下分别记录首包、连续回包、隧道重连和双端路径变更。

### Agent 和 OpenWrt 复核

Agent main 仍为 c756862，OpenWrt main 仍为 5038552。八仓冻结输入校验通过。第三批出口检查在冻结副本仍为 HTTP 200、runtime reads=0。上文所列四个 Agent 源文件、两个测试文件和两个 OpenWrt 文件叠加到隔离副本后，两项 Go 回归和接口脚本均通过。相关变更仍在并行开发工作区，未纳入提交或更新锁。待两仓交付后需用已提交版本复测，并验证实际 CLI 与 LuCI。

## 两端最新宿主的换网复验（2026-12-28）

从八仓冻结输入导出隔离副本，使用 Android 149ba7e、iOS a738daf 加本轮补丁，GNB feb157b，Agent f09d185。两端实际构建均包含 UTC，Android 现场为明确暂停（launch=2）。只在两部手机间从 Android tun0 向 iPhone 的组网 /32 发送 ICMP，每秒一次。时间从每段开始发包估算，含接口切换和关联过程。没有验证反方向主动请求。

| 阶段 | 首次应答 | 回包 | 连续回复的序号 |
| --- | --- | --- | --- |
| 同时 Wi-Fi | 0.38 秒 | 20/20 | 1–20 |
| Android 切蜂窝 | 未收到 | 0/54 | 无 |
| Android 回 Wi-Fi | 7.27 秒 | 43/55 | 8–50 |
| iPhone 切蜂窝 | 15.84 秒 | 38/53 | 16–53 |
| iPhone 回 Wi-Fi | 6.32 秒 | 47/53 | 7–53 |

iPhone 回 Wi-Fi 时，系统日志在开始观测后约 3 秒记录设置应用成功、GNB 启动返回 0。链路在之后才恢复。iPhone 切蜂窝前已有 5 包未回，不能把全部损失归因于切换。Android 切蜂窝后约 4 秒测得默认出口 IPv4 链路，约 6 秒触发一次持续无回包恢复，随后再次测得出口 IPv4，但指定对端全程无回包。出口和目标对端需要分别验证。

第二轮只在 Android 加诊断计数，iPhone 保持 Wi-Fi。基线 14/14。切蜂窝 11.48 秒后有回复，44/55，序号 12–55。期间先见目标地址查询，约第 6 秒已有授权，仍无目标地址推送、直连或中继收包记录。追加一次恢复后，出现中继收包记录，仍没有已测得的直连。不能从此推断全部包都走同一路径。回 Wi-Fi 的 36 包收到 1–4、18–36，前 4 包仍在切换期间。

宿主改动按 IPv4 目标跟踪需要应答的 TCP SYN 和 ICMP Echo。不同源的入站流量不再清除当前目标的等待。只保存一个目标，多个并发目标交替时不能等同于逐流统计。相同源的入站数据也不保证是对应请求的应答。累计三次请求且最近四秒仍有请求时提示目标暂未回包。Wi-Fi 和蜂窝换网均可触发一次额外恢复，iOS 重新应用系统网络设置失败时停止启动内核。没有扩大探测预算、放宽来源校验或更改其他节点。

构建时曾误把旧 Agent 动态库同步进 Android 测试包，启动返回 -6。排除 jniLibs 并重建后，启动成功。新增实际 APK 接口检查并完成 16 KB 对齐验证。C 地址与未定义行为检查、Android MobilePath、共享终端转发与流量分类、iOS 4097 包桥接、出口和 UTC 生命周期测试均通过。

带提示的宿主在同样的 20/20 基线下仍有 Android 蜂窝 0/54、回 Wi-Fi 53/55，iPhone 蜂窝 22/53、回 Wi-Fi 47/53。iPhone 的首个应答分别约 32.16 和 6.52 秒。系统界面文字的自动识别未能可靠覆盖告警时段，未将该项记为真机 UI 通过。

另用隔离诊断构建在两个手机上同步观察这对节点。Android 切蜂窝后，iPhone 该对端的接收计数一度不再增长，随后两端又出现中继收包，未确认直连。基线 14/14，蜂窝约 18.67 秒后收到首包，37/55，回 Wi-Fi 34/36。由此定位到换网重建期间的中继可达性缺口，尚不能据此认定每次丢包都发生在同一跳。未改中继、索引或其他设备。

### 最后一次本地候选验证

Agent 32cdfa6 新增共享的短时中继选择保留逻辑。Android 51fb577 和 iOS 3f3675b 在同一隧道换网时使用。仅接续近期有实际收包的原中继，检查本机、对端和中继的身份、当前转发条件和 UTC 策略，保留原 15 秒有效期。不会复制套接字、物理地址、授权、PONG 或在线状态。身份改变、策略拒绝、过期、时间倒退及一次性消费已做回归。未在手机上直接观测缓存命中次数。

本轮移除了临时诊断代码，Android 测试 APK SHA256 为 `97155943a035262c91f34dc0e5e2effb77dbea5f265a1e20b31eacd43793a0c5`。iOS 设备构建的 PacketTunnel.debug.dylib SHA256 为 `99027b5c9a59f12126d5ee233e40de61002924122076432874786e41fabf01fa`。测试使用隔离源码副本，Agent f09d185 加本次共享头文件，其他宿主改动在提交前编译。提交后的八仓清单见 [候选输入](gnb-beta-handoff-inputs.json)，复验 3525 个文件及共享、Android、iOS 相关用例。该清单供发布评审重新构建，未替换原渠道锁或制品目录。

| 最终测试 | 首次应答 | 回包 | 回复序号 |
| --- | --- | --- | --- |
| 同时 Wi-Fi | 0.14 秒 | 20/20 | 1–20 |
| Android 切蜂窝 | 16.81 秒 | 38/54 | 17–54 |
| Android 回 Wi-Fi | 0.30 秒 | 52/55 | 1–3、7–55 |
| iPhone 切蜂窝 | 未收到 | 0/53 | 无 |
| iPhone 回 Wi-Fi | 3.48 秒 | 50/53 | 4–53 |

切换回 Wi-Fi 的早期回复可能还在使用原承载。iPhone 蜂窝期间 Wi-Fi 接口无 IPv4、蜂窝接口有 IPv4，回切后恢复 Wi-Fi 地址。此次不能证明长时间中断已修复。两端恢复测试前的 Wi-Fi 和 VPN 断开状态，Android 恢复原 APK 并逐字节核对，iPhone 装回本机保留的签名 Build 25，移除临时测试运行器。

不建议把移动端自动更新纳入首批。新快照的出口契约仍为 HTTP 200、runtime reads=0，Agent 和 OpenWrt 相关在途改动没有并入。建议按[发布交接](gnb-beta-release-handoff.md)推进可隔离的平台验收。未发布，未改生产锁。

## 2026-12-28 macOS、Linux 首批 GNB 单包验收

依据 [候选清单](gnb-beta-handoff-inputs.json) 导出并校验 8 仓 3525 个文件。受管 GNB checkout caf52ee，源码 feb157b，包版本 1.7.0-beta，程序报告 Dev 1.7.0、协议 1.7.0。Agent 32cdfa6。所有结果限隔离测试构建，未更改在用网络和生产索引。

| 目标 | 编译与升级 | 数据面 |
|---|---|---|
| macOS arm64 | 原生，5 次激活检查通过 | 未切换系统 VPN |
| macOS amd64 | clang 交叉编译，Rosetta 下 5 次检查通过 | 未在 Intel 实机联网 |
| Linux glibc arm64 | Orb 原生，5 次双向 NAT 检查通过 | 三出口加权 3000/3000，切换与恢复通过 |
| Linux glibc amd64 | 交叉编译，Orb amd64 中 5 次双向 NAT 检查通过 | 三出口加权 3000/3000，切换与恢复通过 |

四组均检查 gnb、gnb_ctl、gnb_es、gnb_crypto 格式和架构。用临时测试签名运行 Agent mynet/upgrade 的 TestSignedGNBLinuxLab，测试元数据通过临时 Go overlay 对齐 Agent 提交。Darwin 临时适配同一测试，改目标和 libc，以 CheckGNBSuite 替换 Linux 网络命名空间检查。覆盖 1.6.9 起点、篡改拒绝、混入旧 gnb_ctl 后回退、Beta 升级及重试、手动回退和历史四段版本拒降。macOS arm64 升级包测试 107 项通过，用户域 launchd 通过，未配置独立系统服务，跳过 TestLaunchdIsolatedService。

两台 Linux VM 均在 unshare -n 中运行 tests/test_proxy_live.py 的 cycle 测试。主、备、第三出口依次接管，全断为预期的 0/100，其余七个定向阶段均 100/100，含进程退出和恢复。此结果不覆盖管理界面的实时状态读取。

Desktop 0501a6a 的 test_gnb_build_record.py 和 test-package-release-v2.py 通过。仅选择 gnb 的矩阵预览列出四个目标。编译机加 /opt/osxcross/bin 到 PATH 后四个编译器的目标均匹配。尚未用正式分发制品验证签名、系统服务重启、保留配置和实网回退。

Agent 32cdfa6 与 OpenWrt 5038552 的已提交快照运行 check-gnb-exit-contract.sh 时，TestBetaExitContract 收到 HTTP 200，runtime reads=0。相关文件仍在并行开发，未纳入。暂停依赖此接口的组合。GNB 来源表仍为 internal，外部分发及正式包验收条件见[发布交接](gnb-beta-release-handoff.md)。

## 现有 Agent 单包复验（2026-12-28）

**四目标均未放行。** 再验冻结清单 8 仓 3525 文件。checkout caf52ee、产品源码 feb157b、完整 Probe。只读验签 7 份 beta 索引，GNB 序号 23，SHA-256 为 `99ea32f56140eb9b2d74b74874204d1e5372647fe0c6844f4ec6f9966fab1e31`，有效至 2027-01-14T10:30:21Z，无 1.7 系列候选。未找到 feb157b 的正式签名包。以下签名升级对照均为另一源码 d86214c 的 1.7.0-beta，不能替代目标验收。

| 平台及起点 | 现有 Agent / Updater | 独立升级与受支持回退 |
|---|---|---|
| macOS arm64 在用代，GNB 1.7.0-beta（6e119c2） | 受管 0.5.0-rc.20.12（d73674a）/ 1.1.5（86e9a42）。在用 mynetd 为本地 Tray 36bbfcc，构建时有未提交修改 | **当前不可直接换包**。受管及 Tray CLI 都无更新，签名同版本异构建实测被拒。previous 仅改变 Agent，不能恢复旧 GNB。另从完整 rc.20 和 rc.20.1 安装包的 1.6.9.2 起步，断网副本均能单换和回退 |
| macOS amd64，Rosetta 解包 rc.20，GNB 1.6.9.2 | 0.5.0-rc.20（5118215）/ 1.1.4（2a1acbd） | 旧签名包单换及回退通过。无在用 Intel 实机证据 |
| Linux glibc arm64，mynet-bindtest-linux，GNB 1.6.9 | 0.5.0-rc.16.18（e5288f1）/ 1.1.2（e18f163） | 实装副本单换及回退通过，三个阶段双向合计 30/30 |
| Linux glibc amd64，mynet-pu26-amd64，GNB 1.6.9-rc.15 | 0.5.0-rc.15 / 1.1.0（均为 0121988） | 实装副本单换及回退通过，三个阶段双向合计 30/30 |

- 原客户端在临时根通过回环读取未改签名快照，指定 gnb。Intel 计划到 1.6.9.3，两套 Linux 仍会选到应排除的历史包。三者执行原计划及回退只改变 GNB。已撤销的 Mac 缓存包不作回退点，副本版本探测被系统代码签名检查终止。
- 独立验证 d86214c 的 Ed25519 外签、清单和逐文件摘要。原 Updater 离线导入，单字节篡改被拒，成功后只有 gnb 变化，按新代 ID 执行 rollback 恢复原代及文件摘要，临时配置未变。macOS arm64 另以实装宿主配未撤销的 1.6.9.3 组装对照根。此组和 Intel 在升级前、升级后、回退后重启自建进程，关闭 TUN，双端回环直连。Linux 用独立网络命名空间、veth 和内核 TUN 验证路径。
- 单独从 feb157b 原样构建四工具，核对架构、Probe 和协议 1.7.0。现有 CLI 经 utc driver-run 启动，与原版对端互通。两套 Linux 各双向 10/10。Mac 受管、Tray 和 Rosetta 仅验证回环直连。
- 临时根事务均未接管系统服务。Mac 在用 GNB 有进程，未加载 Updater 查询的 system/club.mynet.gnb。两台 Orb 的 mynet_gnb.service 自 12 月 25 日起即为 failed，mynetd 在运行。不能从事务成功推断服务会重启、重放路由或恢复业务。

### Darwin 三出口隔离测试与实网缺口

未找到独立 macOS VM 或专用实例。用[测试脚本](../../../scripts/test-gnb-darwin-bridge.py)在临时源码中将 Darwin utun 打开和关闭操作替换为本地套接字适配，保留 Darwin 读写和转发逻辑。四个 Darwin GNB 仅通过回环互联，Orb 隔离命名空间提供四个 Linux TUN 和 UDP 收发端。每约 150 ms 同时发固定流和新流，核对序号、应答出口和 gnb_ctl 状态。仅停启自建出口进程。以下为单次观测，从动作到目标出口首个应答计时，分数为该阶段新流总回包数和发送数。

| 动作 | arm64 | amd64 Rosetta |
|---|---|---|
| 主出口基线 | 12/12 | 12/12 |
| 主断，备接管 | 6.280 秒，12/53 | 6.730 秒，12/56 |
| 备断，第三接管 | 6.272 秒，12/53 | 6.266 秒，12/53 |
| 全断 10 秒 | 0/66 | 0/66 |
| 恢复第三出口 | 0.312 秒，13/15 | 0.313 秒，13/15 |
| 恢复备出口 | 4.133 秒，39/39 | 3.982 秒，38/38 |
| 恢复主出口 | 2.156 秒，26/26 | 2.461 秒，28/28 |

每个可用阶段两路末尾均连续收到 12 包。主备恢复时新流依次回切，固定流保持第三出口。故障期有明显丢包。未覆盖原生 utun、真实上联、系统服务、物理 Intel。须在专用 macOS 实例用目标签名包复测上述过程，保留逐包出口、时延、丢包及回退证据。

### 宿主核对与回归

三处受管文件、代次、事务及原有收据摘要一致，两台 Linux 默认路由、DNS 和 mynetd PID 一致。Mac 有独立变化。当地 09:14:10 系统记录 en13 失去链路、en0 和 DNS 变化，09:14:16 在用 Agent 检测出口 IP 变化，09:14:18–19 自动重载并刷新路由。GNB PID 变化，二进制相同。接口列表、IPv4 默认路由和 DNS 快照不同，VPN 列表、IPv6 默认路由、Agent、UTC 和 Desktop PID 未变。该事件在 09:13:55 隔离对照结束后、09:18:57 首次桥接测试前发生，未作为测试结果。未干预宿主网络，后两次快照一致。

Agent 80fa445 与 CTL 93d8871 清理了旧版本别名及规则。新代码按摘要排除旧归档，两个 Linux 真签名旧包均被拦截，对照包可暂存。未更新实装客户端或渠道。升级包测试通过 107 项，缺独立系统服务跳过 1 项。CTL 受影响用例 17 个断言通过，ReleaseManifestContractTest 全类与 21dd279 基线均为 1 错 4 失败，涉及 OpenWrt 文件名冲突及组合登记 422。未解决这些既有问题。

## 编译机签名候选复验（2026-12-28）

本节更新前述缺少 feb157b 实物的结论。192.168.100.20 独立目录仅同步冻结输入，GNB caf52ee 导出 feb157b，Desktop 0501a6a 的平台矩阵只选 gnb，Agent 32cdfa6 提供打包工具。仅内部 beta。四包均验证 Ed25519 外签及清单签名、文件摘要、来源、四工具架构和 Probe 标记。取回的 21 个文件与编译机 SHA-256 一致。没有新索引或线上更新计划。

| 首批构建 ID | pkg.tgz SHA-256 |
|---|---|
| local-1-darwin-amd64-d474c9008ecd917a | 25586cf50316e594ef82feffc77327267e3a49bdbcdb395ebfc1ecde90292ca0 |
| local-1-darwin-arm64-6248a87b2e180e72 | aaf6c85534cdef8e462406535757a2f8874fb1f0adb09899e5b160bc6d2521b1 |
| local-1-linux-amd64-f9e9e6bc1c4b573f | c269d047e70abc7fa6bebbb2ad529098fd66a9e341653a2e4435b483d3292dd2 |
| local-1-linux-arm64-7be5f84be81c1974 | 93ac837b567803e2e845afd04ffe21110aa00378a044d935000dc683fc43e084 |

使用上节两台 Orb 实装副本和两个架构 rc.20 完整安装包解出的原版 Updater。只在独立根离线导入，均拒绝篡改。Linux 两架构和 Mac amd64 都只替换 GNB，前后六份测试配置及其他组件摘要相同，按新代 ID 回退后原代与文件摘要一致。Linux 升级前、升级后、回退后各双向 5/5，每架构合计 30/30。amd64 在 Rosetta 下三阶段均双端回环直连，未开 TUN，四个 Mach-O 均未签 Apple 代码签名。

Mac arm64 初包禁止采用。四个 Mach-O 的 ad hoc 签名均未通过 codesign 校验，rc.20 起点报 preflight gnb: signal: killed，未完成切换。在用代副本因同版本异构建拒绝导入，上一代仍无法恢复旧 GNB。包的 Ed25519 验签不覆盖 macOS 执行许可。

本批三处宿主前后快照逐字节一致，含代次、受管文件、已记录进程、默认路由和 DNS。未控制在用服务。仍缺原生 macOS 实网、系统服务重启与回退、可信索引计划、Apple 分发签名及外部分发许可。出口 API 故障仍单独阻断依赖该接口的组合。

## TCP 握手重试候选（2026-12-28）

[四目标专用冻结清单](gnb-beta-single-inputs.json)取代本轮构建对旧八仓清单的引用。只从 77d618a 移植同优先级 TCP 首次握手重试，源码 0023ba6，checkout d6bac5c。相比 feb157b，产品差异仅 gnb_proxy.c、gnb_proxy.h 和 gnb_pf_route.c。Probe 和集成目录逐字节一致。Desktop 2100368 仅在显式启用 MYNET_GNB_TEST_ADHOC=1 的 Linux 内部 beta 构建中，在 strip 后、生成摘要和包签名前执行 rcodesign 本地签名。Agent 32cdfa6 仅提供原打包工具，UTC 仅取 VERSION，不换宿主。未改移动端、OpenWrt 或生产指向。

192.168.100.20 独立目录重编，以下四包仅供测试，21 个文件回传摘要一致。Mac 两架构共八个程序 codesign --verify --strict 通过，gnb 可执行，报告 Dev 1.7.0、协议 1.7.0、probe-v1 和 probe-v2。已修复原 arm64 执行签名故障，未做 Apple 分发签名或公证。

| 临时签名构建 ID | pkg.tgz SHA-256 |
|---|---|
| local-1-darwin-arm64-eb81441a14daa3c0 | c25e47c06638d479471a6f0fe474e871c717f9f92be473794946546c69e00e10 |
| local-1-darwin-amd64-7d2df507fea372a9 | a21070276833eb09ee8f30a31bff6ff44e22dddb60577037ac7a5d4a4e9f902b |
| local-1-linux-arm64-19a2f018c5fa4f3c | b59158a263c29c1e0a88c4cdd7e69ed5d31d94cf2e55e3e81fbc7fe1faeb2fd0 |
| local-1-linux-amd64-a8f526059131a4e7 | 142e796c8b779d86a754697bdb1b1fcc6e9822b44e342f14d341d03ef396ca01 |

- check-proxy 通过。两套 Linux 的隔离 TUN 在出口心跳正常、目标不响应时抓取同流同序号的三次纯 SYN。arm64 的出口依次为 2、4、4，时间为 0、1.039、2.061 秒。amd64 为 2、4、4，时间为 0、1.051、2.074 秒。确认只换一次同级出口，未验证目标最终建立连接。三出口加权均 3000/3000，定向七阶段各 100/100，全断为预期 0/100。
- 原 CLI 隔离副本均能启动候选。Linux 双向各 10/10，Mac 仅回环直连。四套原 Updater 均拒绝非受信测试签名，原代未变。另以 32cdfa6 的升级执行器、临时信任和模拟服务从测试基线切换四工具并回退，四目标通过。不能沿用 feb157b 的受信升级结果，也不能用该测试证明实装升级。已装同版本仍有构建冲突。
- 新源码另跑 Darwin 桥接测试，沿用上节隔离适配与判据。arm64 主断和备断首包 6.280、6.282 秒，Rosetta 7.046、6.436 秒。全断均无回复，逆序恢复后新流回到主出口，每个可用阶段末尾两路至少连续 12 包。未覆盖原生 macOS 实网上联。Mac 与两台 Orb 宿主前后快照完全一致。

## 受信四包复验（2026-12-28）

按[单包清单](gnb-beta-single-inputs.json)在 192.168.100.20 独立目录重编 0023ba6，仅签下列四个 1.7.0-beta 内部候选。21 个文件回传摘要一致。验证 Ed25519（7785d077）外签及包内清单签名、源码、逐文件摘要、四工具架构、Probe v1/v2。Darwin 八个程序全部通过 codesign --verify --strict。内部 ad hoc 签名不代表 Apple 分发签名或公证。未发布、未写渠道索引。

| 受信构建 ID | pkg.tgz SHA-256 |
|---|---|
| local-1-darwin-arm64-756f7d74663071a7 | edda168e7f3222973b5716541423350779a54b8adaa3385964d7689e43328fe8 |
| local-1-darwin-amd64-5b8997355ab4e223 | 1c6a764a0fec251ac78e72c57746739ea7c72e031751dbfb6b8aa204f53f8469 |
| local-1-linux-arm64-7183e10e9beddf3d | c8d54fc909dc5018b7c646ec4692e92fa67fab5cbd3468f2e6129c9dd6ef2991 |
| local-1-linux-amd64-d4c1b8f2973c1d52 | f5017be8ff88d5829bcb20d67247abcc8785fa721d4d66eef4be6cdb2638c0ec |

原版 Agent CLI 和 Updater 均取自实装或原安装包的隔离副本。四组旧版起点均拒绝单字节篡改，离线 install --from-file 只切换 gnb。六份测试配置和其他组件文件摘要不变，按新代 ID 执行 rollback 恢复原代与摘要。升级前、升级后、回退后均重新启动自建 GNB 与原版对端。

| 起点 | Agent / Updater | 单换与回退 | 三阶段通信 |
|---|---|---|---|
| Mac arm64 安装包 1.6.9.2 | 0.5.0-rc.20 / 1.1.4 | 通过，已排除上批预检失败 | 每阶段回环双端直连，关闭 TUN |
| Mac amd64 安装包 1.6.9.2 | 0.5.0-rc.20 / 1.1.4 | 通过 | Rosetta 回环双端直连，关闭 TUN |
| Linux arm64 实装 1.6.9 | 0.5.0-rc.16.18 / 1.1.2 | 通过 | 隔离 TUN 双向共 30/30 |
| Linux amd64 实装 1.6.9-rc.15 | 0.5.0-rc.15 / 1.1.0 | 通过 | 隔离 TUN 双向共 30/30 |

另验 Mac arm64 在用代副本（受管 0.5.0-rc.20.12 / 1.1.5），6e119c2 已是同版本，拒绝新包且代次未变。previous 仅改变 Agent，不能回退 GNB。不得强制替换。

受信 Linux 包另在两台 Orb 的独立网络命名空间复测。首次 SYN 重传切到同级出口，arm64 为 1.019 秒，amd64 为 1.053 秒，第三次 SYN 保持备用出口。三出口各架构加权 3000/3000，七个可用阶段均 100/100，全断 0/100。Mac 和两台 Orb 的测试前、事务后和最终快照一致。未动在用服务。副本事务 services 为 null，系统服务重启、渠道计划及原生 Mac 实网仍待验。
