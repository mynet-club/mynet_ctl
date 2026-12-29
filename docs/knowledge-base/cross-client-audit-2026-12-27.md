# MyNet 全端功能与体验一致性审计 · 2026-12-27

范围为本地客户端和本地 WebUI。优先覆盖普通用户从选设备、建立连接、启用 UTC、选择 AI 加速出口到故障恢复的路径。极致模式指 /lite，下文也称极简。完整桌面和 Lite 安装包是交付形态，和界面模式分开。结论分为本机观察、源码确认、设计差异、待验证风险。未修改设备或生产配置。

## 1. 三个用户案例

### X1　xiawo 在手机可见，极致模式找不到

本机 mynetd 0.5.0-rc.20.12，GNB，config_mismatch=false。通过本机名称表、当前账号节点列表和 node-status 按 ID 交叉比对。xiawo 对应同一非本机节点，账号节点状态为 2，路由存在，链路 direct。GET /api/v1/acceleration/devices 默认查询和显式携带当前 consumer_node_id、include_offline=1 查询均返回两台，均无该 ID，能力开关有效。没有记录身份、地址或凭据。

**能定位到本机加速列表返回前。** 即使去掉极简页面所有过滤，本次响应仍不会出现 xiawo。不能凭直连或账号列表判断具备出口资格。未取得用户当时手机页面、版本、消费节点和服务端淘汰记录，不能判定具体拒绝条件，也不能推断手机已成功转发。

下一步以同一时间、同一租户、账号、目标 ID，对照手机原生代理出口、手机如使用本地 WebUI 的 AI 加速、桌面 AI 加速。分两组测试，同一消费节点用于校验接口一致性，不同消费节点用于校验授权差异。依次核实来源、网关位、入口明确关闭、运行角色、配置、有效授权和绑定。仅对已允许查看的自有节点提供诊断，未授权目标不披露存在性。禁止为对齐数量把普通对端加入授权列表。

### U1　管理 UTC 跳出极致模式

源码确认。mynet_gui/src/pages/extreme/ExtremePage.vue:471–483、3644–3658 的总开关留在本页，“管理连接”跳 acceleration-utc。src/router/routes.ts:30–38 将其置于 LocalLayout。src/pages/local/LocalUtcPage.vue:12、439–526 包含跨页入口及同步、配对、撤销逻辑。另一个同类入口是 ExtremePage.vue:250–254 的“管理网关”，进入 routes.ts:164–168 的网络编辑页。登录有 redirect=/lite，主动选择专家模式应保留。src/services/ai/__tests__/liteNavigation.test.ts:29 起已有助手留在极简的约束，普通按钮未复用。

**整改**　在 /lite 内打开设备连接面板，显示当前配置、设备、实际通道、等待或异常原因、重试。复用本地 UTC 状态和操作服务，支持开关、同步、逐设备连接和撤销，失败后重新读取，保留已有连接和错误信息。返回恢复列表位置和选中项。网关常用管理也在本页完成，高级功能由用户明确选择切换。禁止直接嵌入带跨页链接的整张专家页面。

### U2　mynet_dns 通过 UTC 连接，却显示中继

本机以名称表解析唯一 ID，按 peer_id 关联 /api/v1/utc/pairs 和 /api/v1/node-status。连续三次短间隔读取均为 running=true、intent_state=active、state=tcp、mode=2、bridge_up=true、lease_valid=true，普通链路同时报 direct。当前应展示 **UTC · TCP 已连接**。本次未抓到 relay，无法判定历史标签来自旧快照、另一个观察端或其他视图。桥状态不能证明每个业务流都经过该桥。

源码确认信息丢失。mynet_agent/mynet/node_status.go:111–114、689–694 输出逻辑连接，mynetd/localapi/utc_api.go:33–34、86–91 单独提供桥和租约。极简 ExtremePage.vue:2506–2509、2532–2539、2751、2815–2824 以节点快照提供标签，UTC 只读全局状态。src/utils/nodePresence.ts:17、87、157–161 没有 UTC 维度。专家 LocalUtcPage.vue:168、379–386、445 读取配对状态。src/utils/utcFormat.ts:188–199 区分模式 0 原生、1 中继导出、2 本地 TCP 导出。应按实际传输证据区分 UTC 和普通中继。

建议由 Agent 按本机配置、对端 ID、配对代次和采样时间关联，分别输出设备管理状态、逻辑可达性、传输方式和实际转发证据。沿用 spec/node-dual-status-model.md。列表、详情、卡片、统计、托盘共同消费。

| 证据 | 普通用户提示 | 防误判 |
|---|---|---|
| 新鲜且有效的 mode=2、tcp、桥已连、租约有效 | UTC · TCP 已连接 | 保留底层链路诊断，不计入普通中继 |
| mode=1 且确认中继生效 | UTC · 中继 | 区别于普通 GNB 中继 |
| 仅开启总开关、等待配对、桥未就绪 | UTC 连接中或未就绪 | 不覆盖已确认的当前路径 |
| 已回退、关闭或撤销 | 按新鲜实测显示直连或中继 | 清除旧配对标签 |
| 数据过期、身份变化、观测冲突 | 状态待确认，支持刷新 | 禁止仅按 IP 复用、禁止默认中继 |

## 2. 接口与终端证据矩阵

路径从各仓库根开始，行号对应审计工作区。设计指明确注释、契约或分离的功能目标，未证实产品意图的差异保留待定。

| 层或入口 | 实现与证据 | 判定 |
|---|---|---|
| mynet_api | app/Modules/VPN/Domain/Services/Acceleration/ 下 PersonalAccelerationDeviceProvider.php:23、FriendAccelerationDeviceProvider.php:38–114、TenantAccelerationDeviceProvider.php:26–43 分自有、好友、网络区。后者默认关。AccelerationDeviceDiscoveryService.php:62–115、153–238 校验消费端、排自己、能力、网关位、入口和授权。入口明确关闭直接淘汰，缺运行证据时可由配置或授权入选。Models/Node.php:313 为位判断 | 设计。好友授权可因消费节点而异。缺消费 ID 时好友匹配范围扩大到账号节点集合，切换身份期间需防误选 |
| mynet_agent 本地接口 | mynetd/localapi/acceleration_api.go:552–628、756–849 发现时尝试补本机 ID，专用选择接口复核并提升首选。proxy_api.go:47、93–105、159–168 是通用策略投影入口 | 两种写入职责不同。需验证资格在列表返回后被撤销时，各写入路径均正确拒绝或失效，未证明越权 |
| mynet_gui 极简与专家 | src/services/acceleration/accelerationDeviceService.ts:78–110、126–174 统一发现及门控。ExtremePage.vue:2255–2273、2989–3001 与 liteConfig.ts:74 额外排未绑定。local/LocalAccelerationPage.vue:649、795–800 与 local/proxyExits.ts:48–78 使用 selectable 并保留历史项 | 确认规则不一致。API 用在线决定 selectable，bound 和 linked_to_consumer 独立返回。未绑定却可选时各端结果分叉。与 X1 本次缺项分开处理 |
| 桌面 macOS / Windows、Linux Lite | mynet_desktop/README.md:19–21 区分 Tauri、托盘、本地 WebUI、CLI。mynet_agent/cmd/mynet_tray/tray.go:1435、1493–1501 使用专用发现和选择，极简 ExtremePage.vue:3589–3601 用通用策略保存 | 交付形态属设计。托盘与页面的写入、复核和错误提示需一致。没有实测 Windows 包 |
| Android 原生 | mynet_android/gnb_android/app/src/main/java/club/mynet/gnb/MainActivity.kt:1222–1245、1395–1458、1502、1543 从 peers 或 route.conf 选点，网关作为推荐，直连或中继算可达。LocalApiClient.kt:56–81 写单出口 | 代理出口和按域名 AI 加速用途不同，不能用推荐标识代表授权。需明确用途和未校验状态 |
| iOS 原生 | mynet_ios/gnb_ios/App/AppModel.swift:168、749–764、1085–1116 同类候选，选择保存至偏好。LocalApiClient.swift:47–71 与 Android 均写 local_only、client、whitelist 至 /api/v1/plugin/proxy | 单选是现有实现。iOS 偏好与 Android 策略首项均不能证明流量当前出口。重启、换配置后需重新比对 |
| 移动端和 LuCI 状态 | Android MainActivity.kt:3915、4034、4104，iOS App/NodesTab.swift:132、Dialogs.swift:184–190、511，OpenWrt htdocs/luci-static/resources/view/mynet/node.js:119 以普通链路展示。托盘 tray.go:243 统计直连与中继 | 同类 UTC 漏标风险。需逐平台确认桥信息是否可得，未知应明确显示 |
| Linux 网关 | mynet_agent/mynet/cmd_proxy.go:26–65、135–201 负责应用、状态和重载。shared/proxysync/sync.go:69–79 空意图保留插件出口。mynet/plugin_proxy.go:156–163、232–243 写权重与顺位 | 支持多出口投影。需区分未指定、明确清空和禁用。不得把清空后历史项残留当作已证实故障 |
| OpenWrt LuCI | htdocs/luci-static/resources/view/mynet/proxy.js:74–82、158、242–269 用云节点能力标志、类型 4 或旧 64 及已有配置分组，其他节点也并入列表，361 行按显示全部开关控制可见性。338–344 渲染复选框，345–352、698–728 保存顺位与权重 | 兼容旧配置有依据，候选与 AI 加速不等价。274 行用 order 或 999 排序，把合法 0 放到末尾，与引擎相反 |
| GNB 数据面 | mynet_gnb/mynet/proxy/gnb_proxy.c:495–510、605–646 按 order 升序、同层加权。可用性看 TUN 地址、PONG 和允许中继 | 已有分层容灾。对端可达不保证出口服务可用。需测试入口关闭和外部服务失败。结论仅限本次 GNB 版本 |
| PC 顺位与回显 | ExtremePage.vue:3593–3600 保留其余项并重编号。LocalAccelerationPage.vue:945–955、984 多选写连续顺位和固定权重 10。mynet_agent/mynet/proxy_exit_probe.go:83–104 只探首项，426 起另有多出口计算。proxy_dns_hook.go:427–433 组 DNS 重试链。acceleration_api.go:339–361、575–591 优先将本地首项报为 active | 确认首选与实际混用。DNS 重试不证明业务接管。共享策略被重新保存可能打散同层权重。不能宣称已完成 PC 三顺位 |

## 3. 其他可复现检查点

- **配置规模**。ExtremePage.vue:2936、2977、3022 与 src/services/node/nodeService.ts:69–72 只取每页 100 的一次请求。以 101 台、当前设备在第二页验证配对、列表和选中态。该路径独立于 X1 加速接口。
- **身份变化**。ExtremePage.vue:2715–2731、2989–2999、3036 先用本机 ID 发请求，后续绑定校验又可能清空 ID。测试退出、换配置、解绑、旧响应晚到，旧授权和 UTC 状态均不得串入新配置。
- **状态措辞**。极简使用“UTC 组网加速”，专家路由标题为“TCP 加速”，移动端为“代理出口”。统一同一功能名称，明确区分组网链路与指定流量的出口。好友配对和 SMB 授权不推出出口授权。ExtremePage.vue:1092、2450、3928 分别涉及配对、向本机共享和挂载失败，跨端回归需覆盖好友撤销与凭据失效。
- **错误与空列表**。发现服务已区分未登录、检查中、请求失败、能力阻断。逐入口验收断网、过期、无资格、离线、已选后撤权，不能都引导安装新设备。未知状态允许重试，不允许猜测已生效。

## 4. 优化计划与验收顺序

| 批次 | 主责和交付 | 通过条件 |
|---|---|---|
| P0-A 极致模式 | GUI 抽取 UTC 面板、共享操作和错误处理，排查网关、返回键、助手及托盘入口 | 开关、同步、连接、撤销、失败重试全程 /lite，刷新、返回、切换配置后上下文正确。仅明确切换才进入专家模式 |
| P0-B 链路真值 | Agent 统一合并快照，GUI、移动端、LuCI、托盘消费。保存脱敏回放样本 | mynet_dns 样本显示 UTC TCP。覆盖 direct/relay 与桥状态组合、租约过期、重连、地址复用、本机采集失败、管理离线仍直连。统计与详情一致且不重复计数 |
| P0-C 出口资格 | API 提供仅本人可见的排除原因和消费身份，Agent 统一确认，GUI/托盘移除重复推断。手机保留独立本地代理入口，明确区分用途 | X1 获得具体原因。相同功能和身份的可见集合、可选集合及禁用原因一致。好友定向授权、未绑定、未登录、入口关闭、离线、旧版兼容都有契约测试 |
| P1-A Linux 与 OpenWrt | 修复顺位 0，区分候选、已配置、当前层与实际流量。共享投影和健康检查，保留同层权重及未编辑字段 | 用 0/1/2 三层、同层 70/20/10，打乱数组，验证保存、重载、重启、清空、入口失效、恢复及存量连接，分别记录两端实际选路与页面 |
| P1-B PC 三顺位 | 极简可选 1–3 台，Agent 分开返回首选、当前、备用、失败原因和采样时间。复用底层选路，补服务健康、回切防抖和全部失败提示 | macOS、Windows 分别模拟 1→2→3、全部失效、恢复和抖动。核对真实业务、DNS、托盘与页面，全部失效遵守既有流量策略，不擅自改直连。切换模式不得重写网关权重 |
| P2 回归门槛 | 各端共用脱敏样本和预期结果，补 101 台、身份切换、好友、共享、缓存过期。记录功能差异依据及适用平台 | 契约、组件、跨进程、真机四层分别报结果。新增差异须注明设计理由、兼容期或缺陷负责人 |

P0 三项可并行设计，先固定 X1、U2 样本再变更接口。新增字段保持兼容，旧端缺证据时显示待确认。分开撤回页面、状态投影和选路变更，保留已有策略与授权。此计划未授权发布或改动线上设备。

## 5. 证据边界与已运行测试

工作区基线为 mynet_agent d73674a、mynet_api d66bc3a、mynet_gui cb589e0、mynet_android bc331f0、mynet_ios e6ab793、mynet_desktop e8bb75c、mynet_openwrt e6cccf5、mynet_gnb 2949608。包含当时未提交改动。本机运行包与源码未做逐文件版本等价验证。

- API 内存 SQLite，AccelerationDeviceDiscoveryServiceTest 6 项 30 断言通过。
- Agent 本地接口 TestAcceleration 前缀用例通过。
- GUI 的 liteConfig、accelerationDeviceService、proxyExits、nodePresence、utcFormat、ExtremePage、liteNavigation、localUtcApi 共 8 个文件 65 项通过。
- OpenWrt tests/ui_behavior_test.js 19 项通过。GNB tests/test_proxy_multi_exit.c 对应测试程序报告权重、顺位恢复、流与分片失效、并发热更新四组通过。
- 上述用例未覆盖用户当时手机界面、跨端同一时刻的转发路径、真实路由器故障注入或完整安装包矩阵。未执行远程变更、发布、策略写入或故障注入。以上为审计和计划，并非修复验收。
