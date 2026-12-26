# 租户网关 W1 实施与验收计划

**状态：方案已定，W1–W4 待实施、待验收。** 本文细化[开发计划](../dev-plan.md)和[网关规格](gnb-gateway-assisted-probe.md) §2.1、§7。W1 按下述决策执行。规格中的租户一致性检查适用于普通业务，Console 的目标租户继续由框架按 Operator 权限确定。GNB 1.7.0 保留 Beta 和 Stable 两个渠道，哪个渠道能先上就先上，不限定先后，也不要求同步上线。功能按实际能力验收。

## 1. W1 范围与访问规则

复用框架注册、域名管理、Console 登录、租户切换和 RBAC。MyNet 补齐绑定生效后的入口限制、反代持证回源和证书生命周期。复用 UTC 签发流程，Gateway Proxy CA 独立签发、独立信任。首期每租户一个生效外域，预留多个外域和多个反代实例。

以租户 A（dsplat）为例，用户从本地客户端或本地 WebUI 操作。下列地址描述请求路由。客户自行管理外侧公网证书，MyNet 继续管理源站公网证书。

```text
本地客户端 / mynetd
  └─ HTTPS/WSS → gwmn.dsplat.com:443          客户反代
                   └─ mTLS → gw-dsplat.mynet.club:443
                                └─ 可信入口 → API / WS
```

| 入口 | 绑定前 | 自有域名激活后 |
|---|---|---|
| gw-dsplat.mynet.club | 已有租户沿用原策略 | 保留 DNS 与服务，仅接受 A 的有效反代证书，直接请求拒绝，含 /console |
| gwmn.dsplat.com | 候选域仅供验证和预检 | A 的普通用户及 Agent 通过此域登录、维护、心跳和重连 |
| gw.mynet.club、旧别名、其他入口 | 未绑定体验租户沿用受限服务 | 拒绝 A 的普通业务，故障时不自动回退 |
| console.mynet.club/console | 框架管理入口 | 保持可用，支持已授权团队切换及有权限的恢复操作 |
| gwmn.dsplat.com/console | 随候选绑定预检 | 经 A 的持证反代进入同一 Console，同样支持已授权团队切换 |

**两个租户标识分别判断。** 回源租户由源站 SNI、Host 和证书登记共同确定。管理目标由框架为当前请求解析并授权。A 的反代只能连接 A 的源站。兼管 A、B 的 Operator 可以经 A 的 Console 管理 B，仍然回源 A。仅管理 A 的 Operator 选择 B 必须被拒绝。切换不改变反代身份，也不授权 B 的普通业务经过 A。

客户反代终止外侧 TLS，能够接触经它转发的 Console 请求和响应，包括管理员切换后有权查看的其他团队数据。配置时明确提示该信任边界，保留官方 Console 入口。两域分别建立会话，不跨域共享 Cookie。

## 2. 实施顺序、已有能力与缺口

### W1-1 · 复用注册和域名管理，稳定源站标识

- **现状。** mynet_api 的框架 module-domain 已安装。DomainService 提供域名更新、保留名检查、验证文件、审批、停用及规范域名选择。IdentifyTenant 读取 tenants.domain。MyNet 的 `app/Services/GatewayDomainResolver.php` 还兼容 custom_domain，并由 gatewayDomainForTenant 生成官方地址。框架 EnforceCanonicalEntry 的网页跳转无法覆盖 API、POST 和 WS。
- **接入。** 沿用现有注册、Owner、成员邀请和体验流程，区分[个人贡献注册](utc-contributor.md)。新自建选择自有域名后进入 pending，仅开放管理、诊断及预检。存量租户准备候选期间沿用原策略。按不可变 tenant_id 预留只读源站，禁止客户填写任意 upstream。新自建要求唯一有效 slug，保留历史数字标签及 gw-mp。核对 approveDomain 对自动 slug 的退役逻辑，确保审批后仍能解析原回源标签。
- **验证。** 外域统一 IDNA、大小写及尾点，查重覆盖存量字段，排除平台保留名、IP、通配和路径。复用框架审批与状态管理，按规格补一次性 DNS TXT 挑战，绑定租户、候选域和期限，原子消费。记录承诺版本、操作者和时间。文件验证、TXT 或审批单独成功均不触发入口切换。
- **多域名预留。** 首期复用 tenants.domain 表示主域，统一通过绑定服务读取主域及有效域名集合，避免业务代码直接比较单个字段。候选记录独立于生效值。后续可引入 tenant_gateway_domains（id、tenant_id、规范化域名、is_primary、status、verified_at），从已验证主域回填，保证域名全局唯一、每个已激活租户恰有一个主域。新增域逐个验证和预检，切主域不改变源站。撤销单域仅移除该域授权，最后一个域走显式解绑。实例与域名分开登记，可多对多授权，证书不绑定某个外域字符串。首期不交付多域名管理界面。

### W1-2 · 提取 UTC 签发逻辑，隔离 Gateway Proxy CA

依赖 W1-1 的租户和反代实例标识，以及独立测试 CA。先固定 UTC 行为，再提取公共逻辑。

| 现有代码 | 复用与改动边界 |
|---|---|
| mynet_api 的 `app/Modules/Utc/Controllers/Api/V1/ClientEnrollController.php`、`Config/utc.php` | 提取 CSR 解析、签名校验、OpenSSL 签发、证书导出与期限处理。UTC 保留节点归属、SPKI 登记、原证书用途和响应契约 |
| mynet_agent 的 `mynet/utc/enrollment/enroll.go` | 参考本地生成私钥、CSR 和安全存储流程。客户反代主机生成密钥，后台仅收 CSR，支持手工提交 |
| mynet_utc 的 `apps/utcd/main.c` | 现有 TLS 消费端做回归，不引入反代 CA 或新网关权限 |

1. 签发用途由服务端调用入口固定。UTC Node CA 与 Gateway Proxy CA 分开配置密钥、证书链、签发权限和信任库。缺配置拒签，不回退到另一套 CA。沿用 OpenSSL，不新增独立 CA 服务依赖。
2. 管理员按目标租户实际权限申请。校验实例归属、CSR 签名及持钥证明，服务端生成 tenant_id、gateway_id 身份，忽略 CSR 自报身份和扩展。现有 UTC 代码实际签发 serverAuth 与 clientAuth 双用途，反代模板仅签 clientAuth、CA=false。每实例独立证书，可并存轮换。
3. 登记签发者、序列号、指纹、有效期、实例、状态及吊销时间。返回公开证书链和配置，不接收客户私钥。建议有效 90 天，提前 30 天续签，新证预检成功后撤旧。泄露立即吊销，清理关联连接、恢复会话和短期凭证，跨实例同步。日志不含凭证、密钥或业务正文。

### W1-3 · 客户反代和官方入口

依赖 W1-1、W1-2，需确认实际 TLS 终止位置、入口配置维护方及内部可信通道。mynet_gui 的 `src/components/mynet/GatewayProxyGuide.vue` 已覆盖节点连接和 relay 的上游验链、Host、SNI 等配置。

- 扩展生成模板，覆盖 HTTPS API、WSS Upgrade、Console 静态资源、深链接和配套认证请求。upstream、SNI、Host 均固定为 gw-dsplat.mynet.club，开启上游证书链和主机名验证，增加 proxy_ssl_certificate 与 proxy_ssl_certificate_key，引用反代本机文件。外部回调及 Cookie 范围来自已验证外域。
- 源站握手请求客户端证书。共享入口可选请求，已绑定源站逐请求强制验证专用链、用途、期限、序列号、吊销、实例和生效绑定。覆盖 HTTP/2 复用、TLS 恢复、WS 升级及静态资源。缺证直接拒绝，不通过重定向放行。
- 清除外来证书及回源身份头，封闭后端直通，沿用 MYNET_GATEWAY_HOST 的可信注入边界。仅接受与该实例已授权域匹配的外域信息。保留框架的目标租户选择参数并走权限检查。证书只证明反代身份，用户、设备和 Operator 仍须认证。网关短期令牌限定租户、实例、受众、权限、版本及证书指纹。

### W1-4 · 分开处理普通业务和 Console

- **普通业务。** mynet_api 的 ResolveTenantFromGatewayDomain 已对部分认证路径检查官方域与显式选区。补齐公共域、邀请、登录后实际归属、刷新和 WS 校验。绑定后要求业务租户与回源租户一致。检查 UserTenantController、MyNetController 的用户入口字段，邀请和扫码只下发客户域名及签名端点清单。mynet_agent 的 `mynetd/transport/client.go`、`mynetd/localapi/relay.go` 和 `gateway/ws.go` 统一执行，拒绝旧版本清单、跨域跳转和公共回退，旧客户端无法锁定时提示升级。
- **Console。** 保留框架 ConsoleAuthController、IdentifyTenant、CheckPermission 和现有 switchTenant 行为。已登录档案接口按 Query、X-Tenant-ID、自定义域、Cookie/Session 等顺序识别，再校验活跃归属和角色。不得强制覆盖目标为回源租户。按实际路由组识别管理请求，覆盖 Console SPA 调用的框架 tenant 接口，不能仅按路径前缀豁免普通 API。域名、签发和吊销操作对所选目标租户重新校验管理权限。
- **配置验证。** 两个入口分别验证 Sanctum、CSRF、同源 API、Cookie、刷新和退出。只对确有缺口的配置做适配，动态信任限定已验证且启用的域名。保留现有登录、RBAC 和切换机制。
- **数据面边界。** HTTP 反代不承载原生 UDP。W1 检查所选索引、中继端点的独立租户及节点授权，缺能力显示未就绪，禁止借用公共端点。NAT 观测、停推、打洞和切换按 W2–W4 实施。

### W1-5 · 本地预检、切换和恢复

1. 本地通过候选外域发起一次性挑战，源站在正确 mTLS 上下文签回绑定、实例、期限和版本。核验公网 TLS、HTTPS、WSS 心跳、Console 及所选数据面能力。候选证书限预检，不发普通业务权限。
2. Owner 确认后事务复核证书、域名、承诺、挑战和预期版本，原子切换绑定并递增 policy_version。刷新多实例缓存，撤销不合规业务会话和刷新凭证，断开旧长连。无法确定策略时拒绝业务。切换失败不破坏仍有效的旧绑定。
3. 域名失控或无可用证书时保持入口锁定，进入 suspended。Owner 从本地通过现有官方 Console 二次认证后换证、修复或明确解绑。沿用管理权限体系，无需另建登录系统。解绑撤证、撤会话并回 pending，转体验另行确认。回滚只允许以新版本恢复仍有效的已验证绑定。审计分别记录操作者、管理目标、入口租户、实例和版本。

## 3. W1 验收清单

**已有证据。** 先前用 SQLite 内存库和 Sanctum 模拟登录，在 A 域请求 GET /api/v1/console/tenant。仅管理 A 时指定 B 返回 403，兼管 A、B 时指定 B 返回 B，Query B 优先于 Header A，取消显式选择后返回 A。该结果只覆盖应用层档案读取。以下均须在实施后复验。

准备 A、B、自建 pending、体验和历史租户，单租户及双租户管理员、普通成员、停用账号，两台入口与两台反代、两套测试 CA。先扩展 UtcClientEnrollApiTest、GatewayDomainAndServiceSwitchTest、ConsoleTenantProfileTest 和 Agent 测试，再从本地客户端或 WebUI 做真实 TLS、浏览器和多实例联调。

| 编号 | 操作 | 通过条件 |
|---|---|---|
| T1 | 注册、受邀、重复 slug、保留域、同域并发绑定、跨租户或重放 TXT | 复用原归属规则，冲突拒绝，挑战只消费一次，缺承诺不激活，历史数字及平台标签兼容 |
| T2 | 审批自动 slug、候选换域、中断预检、并发确认 | 源站稳定，旧策略保持至确认，新自建 pending 无业务权限，成功仅升版一次 |
| T3 | UTC 原客户端申请、续签、连接，反代申请，交叉提交两类证书和模拟 CA 缺配 | UTC 契约及连接不变，反代仅 clientAuth，双向互拒，缺配不串用 |
| T4 | 两实例申请，错签 CSR、自报其他租户、无权代签、错用途、过期证书 | 拒绝无效申请或连接，身份由服务端确定，证书独立，无客户私钥上传 |
| T5 | 合法 HTTPS/WSS，缺证直连含 /console、A 证连 B 源站、错 Host/SNI、伪造头、后端直通 | 仅正确回源成功，HTTP/2 复用和 WS 升级同样执行 |
| T6 | 两个 Console 分别登录，兼管 A/B 者在同域 A→B→A，刷新、退出，再以仅管 A 者选 B | 双管理员读取及授权变更作用于所选团队，A 反代始终回源 A。无权选择返回 403，普通用户和停用账号无管理权限 |
| T7 | 两域分别测深链接、CSRF、Cookie、Query 与 Header 冲突、撤销 B 角色后重试 | 保持框架优先级和角色校验，跨域不共享会话，失权后拒绝。切到 B 不会放行 B 的普通业务经 A 回源 |
| T8 | 公共域、IP、旧邀请、别名、旧刷新令牌、断 DNS 后重连、篡改端点及未授权中继 | 普通业务无旁路或自动回退，数据面独立鉴权，只有 HTTPS 时明确缺项 |
| T9 | 双证轮换、单实例吊销、TLS 恢复、失效事件延迟、入口重启 | 新证可用，旧证和关联连接失效，其他合法实例正常，未知状态拒绝 |
| T10 | 客户域故障，通过官方 Console 修复、解绑、尝试回滚失效绑定 | 管理面可达，敏感操作按权限及二次认证执行，审计可追溯，解绑不自动转体验 |
| T11 | 用绑定服务契约测试模拟同租户两个已验证域、同域跨租户争用和主域切换 | 主域唯一，域名不跨租户复用，切主域保留源站及实例身份，撤一域不误撤其他域。首期只验接口扩展性 |

每项记录提交、拓扑、脱敏请求 ID、入口租户与目标租户、证书序列号、版本及判定结果。自动化与实机分列通过、失败或阻塞，缺真实入口或测试 CA 时保留阻塞状态。未通过入口隔离、UTC 回归或双 Console 切换不得关闭 W1。

## 4. W2–W4 依赖与验收

- **W2 依赖 W1 和原生 1.7.0 基线。** 先在普通、安全索引两侧追踪请求到双向推送，证明策略可到达且可撤销。无接口则将最小适配列为 W3 前置，W2 保持阻塞，适配后重测。复用 presence，新增 gateway/probecoord，按租户、网络、节点记录心跳 TTL、GNB 存活及休眠。网络变化或每 5–10 分钟向 9101/9102 采样，独立套接字或证据不足记未知。移动及纯中继端验证 SLIENCE 和探测范围。隔离 Linux 下分别用 1/10 节点各测 30 分钟，覆盖冷离线、最后推送后 0–145 秒及之后、在线不可达、休眠恢复。分窗记录 PUSH_ADDR、DETECT_ADDR、其他控制包及在途任务终止时间。离线或不可达探测须为零，其他控制包不随离线数增长，过渡期非零不得掩盖，相关 Go 模块 go test ./... 通过。
- **W3 依赖 W2。** mynetd 经 PROBE_POLICY、PUNCH_START 驱动拟增 mynet/plugin_probe.go 和本地控制口，GNB mynet/probe 只收节点、候选和预算，不收域名或租户信息。按规格 §7.2 接入全探测门控、令牌桶、tick，回传 need_direct 和 punch_result。补 extensions.list、构建矩阵和 CMake，验证 WITH_PROBE=0/1 与其他扩展组合、upstream-verify、Android 16 KB 对齐及 iOS 宿主。关闭时与原生 1.7.0 等价。
- **W4 依赖 W2、W3 和可用租户 UTC/FWD。** 首包中继，仅同租户、ACL 允许、在线且有需求才签发配对。验签、去重并检查 pair_id、网络代次、序号、期限和已验证候选，校正时差后单调调度。PUBLIC/CONE 定点，预测型同步，未知保持中继，双随机或任端 UDP 阻断零探测。建议每设备 20 pps，双方各最多 30 包含重试。切网、过期或双向直连成功即取消，直连失效回租户中继，失败按 1/4/24 小时退避。
- **统一对照。** 同提交、设备、拓扑和负载对比原生、仅 W2、W3 限额、W4，每组合至少 100 次。两端到热中继各 RTT 20 ms、无丢包时业务首包端到端 P95 <100 ms，可预测映射触发至双向直连 P95 <3 s、双端合计 <64 包。超时计失败，另报成功率、冷启动、恢复、切网、高延迟和丢包。分列每设备每小时双向心跳、观测、索引、探测、中继、直连字节和网关出口。64,512 包仅为理论参照。成功率下降或中继抵消节省时暂停扩大范围，按租户关闭同步任务，保留入口强制及限额。


### W1 补充验收 · 反代来源地址

客户 Nginx 用连接来源覆盖 X-Real-IP 与 X-Forwarded-For，移除外部伪造的转发头。源站在绑定和证书验证通过后采用单个合法 IP，未绑定入口采用直接连接地址。Go 只从受信内部通道接收该结果，回环 FastCGI 将其传给 Laravel。普通 HTTP 代理出口可能是客户反代唯一可见的来源，无法由此推回设备公网地址。客户端不再将上一轮 HTTP 观测值当作本机实测 WAN 信息回填。Operator 租户切换规则不变。

本地通过 `python3 ../mynet_api/scripts/verify-w1-3-tls-local.py --source-only` 验证客户入口覆盖伪造来源、持证反代 IPv6 来源通过真实 Nginx 与 Go 回环路径。上线时需同步更新客户反代配置、官方源站、回环模板、API、Gateway 和客户端。UDP 独立目标见 [Probe 规格](gnb-gateway-assisted-probe.md)。
