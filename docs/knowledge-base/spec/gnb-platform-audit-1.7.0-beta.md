# MynetGNB 1.7.0-beta 全平台架构审计与迁移计划

本次审计以本地源码、构建入口和既有验证记录为依据。工作区包含并行修改。下文列出的提交标识基线，不能单独证明某台设备安装了该版本。本文不改变[版本计划](mynetgnb-release-plan.md)及[扩展边界](opengnb-extension-architecture.md)。

## 2026-12-28 迁移进度

当前以[迁移验证记录](gnb-beta-migration-results.md)和 [8 仓输入锁](../../../scripts/gnb-beta-inputs.json)为准。下文保留迁移前审计及当时的证据边界，便于对比。移动端已共享网关解析、DNS、Local API 装配和 UTC 代次管理。iOS 已接入受管 UTC 并完成无签名编译，尚未实机验收。

## 迁移前结论

各端已共用受管 GNB 的源码基线。移动端把核心放进应用的 VPN 运行环境，桌面和路由器由 Agent 协调独立程序。保留两种宿主。优先解决构建来源可追溯性、控制面行为一致性及受管路径验证。现阶段可以继续 Beta 开发，尚缺整组设备的运行验收。

### 证据分层

- 主线为 mynet_gnb_integration 的 beta/1.7.0，工具 caf52ee，源码 feb157b。旧 main 和旧候选工作树含并行改动，不能拿来推断 Beta 行为。
- GNB 的 src/gnb_core.c:146、158、355 依次接入扩展、日志就绪和节点就绪。mynet/integration/gnb_extensions.c:33–109 负责中继候选、UTC 生命周期及统计。未编入 UTC 时，128–162 行对受管状态拒绝启动或阻断。移植时必须保留这一行为。
- mynet/extensions.list 仍把 Probe、Proxy、UTC service 和 hub 相关文件列在同一组。编译开关与实际运行能力需要分别验证。独立开源版必须排除 MyNet Probe，受管 Beta 必须包含完整 Probe。作者原生探测另计。
- Android 和 iOS 的 gnb.revision 都锁 feb157b。Android 的 gnb_android/app/src/main/cpp/CMakeLists.txt:14 与 iOS 的 scripts/build_gnb_ios.sh:191 还直接编入相邻 Agent 仓的 shared/mobilegnb/endpoint.c。该文件参与中继回程封装，不能只用 gnb.revision 判断两包等价。
- Desktop 的 release-lock.json 中历史 gnb 1.6.9 与 gnb_channels.beta 分开。scripts/prepare-v2-installer-packages.sh:76–85、99–104、133–144、179–188 从锁取 GNB 提交，从工作树构建 Agent，读取 GUI 版本，复制外部传入的 GNB 二进制并计算摘要。单独调用此入口时，摘要能标识输入文件，尚不能证明来自所声明的提交。未发现据此断定已发生错包的证据。
- OpenWrt 的 versions.mk 固定 Beta 版本与提交，scripts/tools/check_gnb_pin.py 比对包内清单。清单比对、签名验证、设备实装是三项不同证据。

## 各端实际接入程度

下列路径以各仓根目录为起点。上轮测试结果仅作为历史覆盖范围，本轮没有重新编译、连接设备或执行测试。

| 端与基线 | 调用路径和平台职责 | 证据止于何处 |
|---|---|---|
| Android d9f807e | VpnService 和 JNI 持有 VPN。agent_bridge/daemon.go:26–135 使用 embedded.Runtime、proxysync 和 Local API。agent_bridge/utc.go:50–95 接入 PrepareAndroid、Tick、按代次 Stop。GNB 的 pause 仅在 Android 且编入 UTC 时提供 | 有 Debug 和 16KB 对齐记录。还需同一构建验证首次租约、换网、暂停、恢复、身份切换与双向业务 |
| iOS 11647dd | PacketTunnel 嵌入核心。agent_bridge/daemon.go:80–138、276 起使用共享运行时并处理跨进程任务和监听器移交。README.md:34、87 明确区分编入 UTC 与启用数据面 | 有设备架构和模拟器静态库及宿主用例记录。**iOS UTC 数据面未启用**。不能据静态库判为功能齐全 |
| macOS，Desktop 0491628，Agent 82fab81 | 本机此前观察到 Desktop、mynetd、gnb、utcd 独立进程。mynet/driver/gnb.go:395 起按配置目录管理生命周期 | 运行文件显示 Dev 1.7.0，未匹配产物摘要。进程共存不能证明业务经过 UTC |
| Windows | Desktop 构建分支和 Agent 外部程序模型，系统服务、网络接口和进程退出要在 Windows 验证 | 有历史编译记录，本轮 Beta 未核实 Windows 服务拉起、故障恢复及升级 |
| Linux | Agent 驱动外部 GNB。可独立运行核心的隔离网络测试 | 上轮 TUN 3000/3000、三出口切换与恢复覆盖核心。未覆盖实际守护服务、真实 NAT 或全链路升级 |
| OpenWrt 735b712 | Makefile:208、307 起分开安装 Agent、GNB 等包。LuCI、RPC 和网络脚本属于平台层 | 有 x64 交叉编译记录。需独立验证包安装、重启、路由恢复及 LuCI 状态一致性 |

## 具体重复和应保留的边界

1. **已发现行为分歧的网关校验。** 两端 agent_bridge/node_client.go 的 canonicalGatewayURL 在调用共享 NormalizeGatewayURL 之前各自解析。iOS:11–38 拒绝用户信息、查询串、片段并检查主机。Android:9 起按 Host 和 Path 重组，部分输入会被静默裁剪。先收集合法旧配置作为样例，统一明确接受和拒绝规则，避免无提示改写地址。
2. **可直接提取的 DNS 逻辑。** 两端 agent_bridge/smart_dns.go 分别 282 和 283 行，文件间差异为 8 行增加、7 行删除。基线加载、刷新循环、用户规则匹配和查询逻辑高度重合。将匹配、缓存、刷新与取消放到 Agent 共享包，注入资源来源、网络查询和时钟。保留系统 DNS 设置和 VPN 回调。桌面 DNS 先做行为对照，不预设实现等价。
3. **控制面已复用，仍有重复装配。** 两端 daemon.go 都接入 mynetd/embedded/runtime.go、网关初始化和代理同步。共用注册及命令处理可下沉。Android 关闭 API 和 iOS 交回监听器语义不同，保留 iOS 的 projection.lock、identity.epoch 和跨进程移交。禁止直接复制 Android Stop 到 iOS。
4. **移动转发与平台宏仍耦合。** shared/mobilegnb/endpoint.c 已由两端共用，仍依赖 GNB 内部帧结构。Android CMake 和 iOS scripts/build_gnb_ios.sh:222 分别重绑定 worker 钩子。gnb_extensions_allow_relay 及 pause 有 Android 条件。先测两端路径选择，再以显式宿主能力表达差异，避免直接移除条件导致受管流量意外回退。
5. **探测和状态不能按名称去重。** src/gnb_index_worker.c:136–215、src/gnb_node.c:493–554 接入产品 Probe。原生发现、受管探测、Agent 出口健康检查各有职责。保持独立计数。src/ctl/gnb_ctl_dump.c:93–97 输出状态，Agent mynet/driver/gnb.go:961–967 解析。旧版缺字段要保留未知语义，尤其不能把缺失的 ingress 当作关闭。Desktop app/src-tauri/src/local_api.rs、托盘、GUI、LuCI 应重放同一状态样例。多处视图已存在，尚未证明每处都重复计算健康结论。
6. **UTC 的公开接口仍未冻结。** mynet/utc 下含受管服务和授权约束。公共客户端只抽出配置、对端、承载和收发接口，保留受管适配器的租约与路径限制。不能将整个目录直接作为独立开源交付物。

## 迁移顺序与完成条件

| 顺序 | 最小可交付改动 | 验收与回退 |
|---|---|---|
| 1 来源核验 | 给各端生成同格式构建清单，覆盖 GNB、Agent、移动适配文件、GUI、目标架构、扩展组合、产物摘要。Desktop 校验外部输入与构建清单，开发覆盖路径显式标记 | 故意混入旧二进制、错误 Agent 或开发覆盖必须被候选检查拒绝。可从本地客户端或本地 WebUI 对应到清单。并行开发保留原位，用隔离提交验证 |
| 2 移动共享代码 | 分两次提取网关规则和 Smart DNS，先加入相同输入输出用例。随后合并公共 API 注册 | 比对 IPv6、端口、历史地址、非法输入、DNS 缓存失效、并发刷新和停止后回调。先迁一端再迁另一端，每次保留可单独回退的提交 |
| 3 控制面和宿主 | 补齐 P6/P8 运行时契约，明确启动、重绑、停止、任务代次、FD 和回调所有权。统一状态消费，保留外部进程宿主 | 验证 A→B→A、并发启动、停止后无写入、iOS 应用与扩展移交、服务重启、旧字段缺失。Agent 作为兼容入口，保留旧读取路径至混组通过 |
| 4 受管数据路径 | 补 P5/P9。先用 Android 固定业务样例，再按 iOS 能力接入，明确未支持时的阻断与提示。独立推进公开客户端边界 | 两端计数和路径证据确认双向业务。覆盖首次启动、过期、承载断开、换网、热重启、普通未受管节点。失败时关闭新增入口并保留受管阻断 |
| 5 跨端验收 | macOS、Windows、Linux、OpenWrt 分别验证服务与升级。移动端使用真机。测试新旧混组、三出口全关和恢复、真实 NAT、升级回滚 | 记录设备、来源摘要、前后状态、业务路径和恢复结果。1.7.0.1 已装设备单列迁移。作者正式源码合入后重新构建并复验，再冻结 Stable |

各项独立推进。P7 已有移动 DNS 实现，仍欠共享提取及生命周期验证。P6/P8 已接入部分公共能力，P5/P9 缺完整实机闭环。旧工作树中的未提交内容应按交付提交逐项对照，不能因文件同名认定需要再次移植。API、GUI 与 OpenWrt 在途变更不计入本次交付。
