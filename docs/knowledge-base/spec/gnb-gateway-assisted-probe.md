# 基于租户网关与 Agent 协同的 GNB 探测与打洞优化方案

> [Probe V2 待办](gnb-probe-v2-todo.md) · 多出口与静默策略、运营商和省份优先级、历史数据辅助调度。独立规划，未实施。

> 日期：2026-12-26
> 关联规范：[`opengnb-extension-architecture.md`](opengnb-extension-architecture.md)、[`../architecture.md`](../architecture.md)、[`node-dual-status-model.md`](node-dual-status-model.md)
> 现状基线：基于 F1 实测（GNB `1.6.9.2` `f5cbfff` vs `1.7.0 Beta` `d56f220`）与 `gnb_detect_worker.c` 源码审计。

---

## 1. 背景与问题定义

OpenGNB 面向无大带宽中继的自建场景，其 `gnb_detect_worker` 在直连不可达且 `145s` 内收到索引推送地址（`PUSH_ADDR`）时，默认按 `5ms/包`（~200 pps）线性扫探 `1024..65535`（单轮 64,512 端口，约 5.4 分钟）。

- **1.7.0 Beta 已做止血**：将全端口冷却周期 `GNB_FULL_DETECT_INTERVAL_SEC` 从 `367s` 提至 `3600s`，修复了 `65535` 端口回绕死循环、空槽位不休眠空转以及中继节点误标 `IDX` 导致 `SLIENCE` 失效的问题。
- **商业化多节点场景的残留痛点**：
  1. 只要不可达节点在索引上仍活跃，单轮 64,512 端口盲扫依然会触发，多节点叠加仍会冲击家用路由器 NAT 表（conntrack）与运营商风控；
  2. 直连冷启动（实测 `~11s`）与超时恢复（实测 `~36s`）依赖固定轮询周期，首包体验受限；
  3. 双方节点各自按独立定时器发包，缺乏时间同步与 NAT 画像，对称 NAT 下盲撞效率低。

MyNet 的 SaaS 架构使所有注册设备均可通过**租户网关**维持实时心跳，因此可以不破坏 OpenGNB 上游兼容性的前提下，以**独立 GNB 扩展插件** + **四层清晰解耦**的方式，将探测从“全端口盲扫”升级为“网关制导的精准打洞 + 首包中继兜底”。

---

## 2. SaaS 与租户网关边界（前提约束）

1. **平台定位**：`mynet.club` 为 SaaS 控制面/编排平台（账号、租户管理、设备认证、策略下发、审计与计费），不承载租户业务出口流量。
2. **租户自有网关强隔离**：
   - 一旦租户绑定自有网关域名（如 `gwmn.dsplat.com`），需先通过 DNS TXT 归属校验；
   - 激活后，该租户普通用户的**登录、维护、心跳、索引与中继**全部锁定走 `gwmn.dsplat.com`，客户端与 Agent 禁止静默降级回 `gw.mynet.club`；
   - 仅保留租户 Owner 从本地客户端或本地 WebUI 调用控制面修改/解绑网关域名的“逃生口”（不开放业务登录与转发），防止 DNS/证书失误导致自锁；
   - 客户反代持专属回源证书，网关服务使用租户级短期令牌，数据面在租户终端与租户网关间端到端闭环，法律与合规责任归属租户注册人并留痕。
3. **通用网关 `gw.mynet.club` 克制边界**：仅面向未绑定自有网关的体验/基础租户提供受控内部加密中继与索引，不开放公网出口（Exit Node）与匿名反向代理。

### 2.1 注册、客户反代与官方回源（W1 设计，待实施）

**固定链路**：以 MyNet Platform（slug 为 `mynet-platform`）为例。以下约定优先于后文流程简图。GNB 当前仅维护 1.7.0-beta，合入作者正式 Release 并验收后转为 Stable。受管产品须编入 Probe，独立开源 MynetGNB 排除 Probe。产品边界与来源要求见[双线维护规划](mynetgnb-release-plan.md)。

```text
本地客户端 / mynetd
  └─ HTTPS/WSS → gwmn.dsplat.com:443       客户反代，公网服务端证书
                   └─ mTLS → gw-mp.mynet.club:443   官方租户源站
                                └─ 可信入口 → API / WS / 配对协调
GNB → 租户授权的 UDP 索引、映射观测与 UTC/FWD 中继 → 直连成功后走 P2P
```

**注册与启用**

1. 注册创建不可变 tenant_id、Owner 和唯一有效 slug，预留 `gw-<slug>.mynet.club`。复用 `mynet_api/app/Services/GatewayDomainResolver.php` 的官方域名生成逻辑。新自建租户缺少有效 slug 时阻止激活，不能让客户手填任意回源目标。已有数字域名和平台专用域名保留原有兼容规则。
2. 建议注册时区分体验和自建。体验沿用受限入口。选择自建即进入 pending，仅开放本地租户管理的配置、诊断、恢复，未就绪不签发普通业务会话。已有租户迁移时预检期间保留原策略，明确确认切换后才强制执行。
3. Owner 在本地租户后台看到只读官方回源地址，填写客户域名。规范化域名、全局查重、排除平台保留域名，生成绑定 tenant_id、域名和有效期的一次性 DNS TXT 挑战。验证后登记承诺版本、操作者与时间。TXT 只证明域名控制权。
4. 客户反代本地生成密钥及 CSR。Owner 提交 CSR，后台验证持钥证明，平台专用 CA 按登记信息签发 clientAuth 证书，忽略 CSR 自报身份。每个反代实例单独发证。后台提供证书链、有效期、指纹和按租户生成的反代配置，永不接收或分发客户私钥。公网证书仍由客户管理。
5. 预检由本地客户端经客户域名发送一次性挑战，源站仅在正确 mTLS 上下文中签回绑定结果。校验公网 TLS、HTTPS、WSS 升级及心跳，另测 UDP 与中继可用性。未达到所选能力要求时逐项显示失败原因。预检接口不开放业务权限。
6. 激活时原子更新绑定与 policy_version，刷新入口缓存、撤销旧会话并断开不合规长连。邀请与入网配置只下发客户域名及平台签名的租户端点清单。旧版本不支持锁定时提示升级。禁止通过公共入口、官方源站、IP、别名、旧刷新令牌或跨域重定向绕开绑定。

**回源校验**

- 客户反代的 upstream、TLS SNI 和 HTTP Host 均固定为 `gw-mp.mynet.club`，开启上游证书链与主机名验证，配置客户端证书链和本地私钥，支持 WebSocket Upgrade。外部域名从已验证绑定生成，用于跳转、OAuth 回调和 Cookie 范围。禁止透传用户自带的租户或证书身份头。
- 官方 TLS 入口须在握手时请求客户端证书。若与未绑定租户共用通配入口，可统一请求可选证书，再对已绑定租户逐请求强制验证，缺证拒绝。SNI、Host、证书登记的 tenant_id、gateway_id、有效绑定及用户所属租户必须一致。校验链、用途、有效期、序列号和吊销状态。HTTP/2 复用与 WSS 升级同样检查。
- 入口清除外部身份头，仅经受保护的内部通道传递已验证上下文。API 沿用 `MYNET_GATEWAY_HOST` 的可信注入边界，在 `ResolveTenantFromGatewayDomain` 及 WS 鉴权中统一执行策略。现有自定义域匹配仅用于解析。证书证明反代身份，用户与设备仍须独立认证。短期网关令牌限定租户、网关、受众、权限和版本并绑定证书。禁止源站后端直通。
- 客户反代终止外侧 TLS，可见应用明文。设备私钥留端，优先使用设备签名和短期凭证，配对指令由可信协调端签发并由设备验签。日志不得记录凭证、私钥或业务内容。
- HTTP 反代不转发原生 UDP。默认由客户部署独立数据面，域名可相同，端口及协议分列。映射观测须保留真实源地址，禁止把普通 UDP 代理的出口当作节点地址。索引、中继单独校验租户及节点授权，不能继承 HTTP 证书认证。仅配置 HTTPS 时明确显示数据面未就绪，禁止静默借用公共中继。

**生命周期与恢复**

- 建议独立持久化绑定、证书实例和审计事件。绑定按 tenant_id 关联外域、源站、状态、版本及验证时间。证书按实例记录序列号、指纹、到期与吊销时间。建议 90 天有效、提前 30 天续签，双证重叠至新证预检通过后撤旧。泄露立即吊销、关闭相关连接并使令牌失效。测试 TLS 会话恢复及多实例缓存失效。
- 换域名或 slug 采用新绑定预检后切换，旧 slug 隔离防复用。故障、证书过期或域名失控进入 suspended，业务拒绝且保持锁定。Owner 通过本地独立恢复入口二次认证，可换证、修复或明确解绑，全部审计。解绑撤销证书及会话，自建租户回到 pending，转体验另行确认。回滚配置只能恢复仍有效的已验证绑定。

---

## 3. 四层架构与严格职责边界

严格对齐 [`opengnb-extension-architecture.md`](opengnb-extension-architecture.md) 的三条长期原则（**平台独立、扩展独立、承载可替换**）：

```mermaid
flowchart TB
    L4["L4 · MyNet 产品控制面与租户网关<br/>mynet.club / gwmn.dsplat.com / mynetd(纯通信) + mynet(执行器)"]
    L3["L3 · GNB 公共扩展层 (可独立编译/关闭)<br/>mynet/integration (gnb_extensions.h)<br/>mynet/probe (WITH_PROBE) | mynet/proxy (WITH_PROXY) | mynet/utc (WITH_UTC)"]
    L2["L2 · 平台与宿主层<br/>mynet/platform/* · mynet_android · mynet_ios"]
    L1["L1 · OpenGNB 基线核心<br/>src/ (gnb_detect_worker / gnb_index_worker / gnb_node_worker)"]

    L4 -- "本地策略文件 / 受控本地控制口<br/>(在线态、NAT画像、同步打洞指令)" --> L3
    L3 -- "静态扩展钩子 (gnb_extensions.h)<br/>准入判断 / 精准探测触发 / 指标回读" --> L1
    L2 -- "TUN / Socket / 唤醒回调" --> L1
```

| 层次 | 代码归属 | 承担职责 | 禁止越界 |
|---|---|---|---|
| **L1 · OpenGNB 基线** | `mynet_gnb/src/` | 上游协议、加密隧道、原生 `detect/index/node` worker；仅在 `gnb_detect_worker` 与 `gnb_index_worker` 留极薄静态钩子 | 不得引入 MyNet 账号、租户、网关域名、HTTP/WS 或 JSON 依赖；关闭扩展时 100% 保持原生 1.7.0 行为 |
| **L2 · 平台与宿主** | `mynet_gnb/mynet/platform/*`、`mynet_android`、`mynet_ios` | TUN/Socket 生命周期、socket 保护、线程唤醒、移动端防频繁唤醒 | 不得读取探测策略、不感知网关协议与租户状态 |
| **L3 · GNB 可插拔扩展（`mynet/probe` 插件）** | `mynet_gnb/mynet/probe/` + `mynet/integration/` | 作为 MyNet 专属的 GNB 可插拔扩展（编译开关 `WITH_PROBE=0\|1`，与 `WITH_PROXY`、`WITH_UTC` 平级），**不独立运行**，由本地 `mynetd` 驱动：执行探测准入控制、全局发包令牌桶、接收同步打洞任务并上报结果 | 不读取 `proxy`/`utc` 私有状态（跨扩展协作经 `mynet/integration`）；关闭 `WITH_PROBE=0` 时不得在 L1/L2 残留任何链接、启动或配置依赖 |
| **L4 · MyNet 控制面、租户网关与 Agent** | `mynet_api` / 租户网关 / `mynet_agent` | 网关负责心跳在线态、双端口轻量 STUN 观测 NAT 画像、同步打洞协调信令、索引 `PUSH_ADDR` 闸门与首包中继；`mynetd` 纯通信收发指令，经本地契约喂给 `mynet/probe` | `mynetd` 不直接操作 GNB 进程生命周期或 OS 路由；网关不鉴权跨租户凭证；不将 MyNet 私有状态机强塞进 GNB 核心 |

---

## 4. `mynet/probe` 插件设计（L3 核心）

### 4.1 定位与可插拔边界
- **定位**：`mynet/probe` 是 MyNet 专属的 GNB 可插拔扩展（类似 `mynet/utc` 受管适配），**不独立运行**，运行时与本地 `mynetd` 配对协作，由 `mynetd` 转发来自租户网关的策略与同步打洞指令。
- **编译开关**：`WITH_PROBE=0|1`（Makefile 与 Android/iOS CMake 与 `WITH_PROXY`、`WITH_UTC` 对齐，纳入 `check-extension-matrix`）。
- **拔出态语义（`WITH_PROBE=0`）**：`gnb_extensions.h` 提供内联空实现，L1 退回纯净上游 OpenGNB 1.7.0 行为，零额外链接与内存开销。
- **生命周期**：复用 `gnb_extensions_attach` / `gnb_extensions_tick` / `gnb_extensions_detach`，无新增常驻后台线程或动态库加载（`dlopen`）。

### 4.2 最小接入钩子（L1 → L3）

**首版实装范围**见本文末尾。V1 使用 `gnb_ext_probe_init` 读取节点启动标记，`gnb_ext_probe_pair` 同时控制普通和安全索引双向推送及客户端请求。全端口开关、单次发送预算、定时刷新分别使用 `gnb_ext_probe_allow_full_detect(core)`、`gnb_ext_probe_consume_budget(core, peer)`、`gnb_ext_probe_tick(core)`。插件内部读取单调时钟。下面列出后续完整调度方案的三类接口，签名为设计示意。

1. **全端口扫探准入钩子**（接入 `gnb_detect_worker.c:detect_loop`）：
   - `int gnb_ext_probe_allow_full_detect(core, peer_uuid64, now_sec)`
   - 支持模式：`native`（默认原生 1.7.0）、`off`（禁止无条件全端口扫探）、`on-demand`（仅允许被显式激活的 peer 在配额内探测）。
2. **全局发包速率配额钩子**（接入 `gnb_detect_worker.c:detect_node_address`）：
   - `int gnb_ext_probe_consume_budget(core, peer_uuid64, now_usec)`
   - 多不可达节点共享一个全局令牌桶（如默认上限 `20 pps`），防止 $N$ 个不可达节点把外出探测包量放大 $N$ 倍。
3. **精准同步打洞任务队列**（在 `gnb_extensions_tick` 驱动）：
   - 接收由本地配置/控制口注入的短时打洞任务：
     ```text
     peer_uuid64 | dst_ip | port_start | port_end | start_ts_ms | max_pkts | ttl_ms
     ```
   - 到达 `start_ts_ms` 时，复现现有 `DETECT_ADDR` 帧格式与签名逻辑，向 `[port_start..port_end]` 发出受限数量的探测包，超时或直连 `PONG` 建立即自动终止并清零任务。

---

## 5. 网关与 Agent 协同打洞流程（L4 → L3）

### 5.1 网关侧提供的 4 项能力
1. **双端口轻量 STUN（NAT 画像）**：租户网关开放 2 个 UDP 观测端口，Agent 在心跳保活时顺带发送 2 个探测包，仅记录映射样本，结合实际 GNB 套接字的多次观测及连通性验证才可推断 `nat_type`（`PUBLIC` / `CONE` / `SYM_SEQ(Δ)` / `SYM_RAND` / `UDP_BLOCKED`）及最新公网 `IP:Port`。
2. **在线态与索引 `PUSH_ADDR` 闸门**：离线/休眠节点或已标记纯中继节点，网关索引侧停止向对端推送 `PUSH_ADDR`，从源头阻断未开启 `WITH_PROBE` 的旧端触发全端口盲扫。
3. **毫秒级同步打洞信令**：当节点 A 与在线节点 B 需要建链且未直连时，网关按双方 NAT 画像下发同步打洞任务（统一 `start_ts_ms`），解决双端独立定时器错开、撞不上 NAT 映射窗口的问题。
4. **首包中继兜底**：隧道未直连前，业务首包经租户网关（UTC / FWD）立即转发（目标是避免等待直连完成）；打洞成功后由 GNB/集成层平滑切回 P2P，释放网关带宽。

### 5.2 按 NAT 组合的调度矩阵

| A 端 NAT | B 端 NAT | 网关下发策略 | 预期耗时与探测包量 |
|---|---|---|---|
| 任一端 `PUBLIC` / `CONE` | 非 `UDP_BLOCKED` | 下发固定公网/锥形 `IP:Port`，单向精准打洞 | `< 1s`，`2–6` 包 |
| `SYM_SEQ(Δ)` | `SYM_SEQ(Δ)` / `CONE` | 同步 `start_ts_ms` + 在已验证候选集内按双端总预算对发 | `1–3s`，`~32` 包 |
| `SYM_RAND` | `SYM_RAND` | 走租户网关中继，网络变化后重新评估 | `0` 探测包 |
| 任一端 `UDP_BLOCKED` | 任意 | 直接走网关 UTC/TCP 中继，`full-detect off` | `0` 探测包 |

---

## 6. 端到端实例：以租户网关 `gwmn.dsplat.com` 为例

假设租户 `mynet-platform` 拥有 3 台设备：
- **节点 A（`uuid=1002`）**：办公室 PC，位于顺序递增对称 NAT 后（`SYM_SEQ(+2)`）；
- **节点 B（`uuid=1003`）**：家庭 NAS，位于锥形 NAT 后（`CONE`）；
- **节点 C（`uuid=1004`）**：出差笔记本，当前合盖离线（`OFFLINE`）。

### 6.1 租户绑定与入口锁定（一次配置）

1. **绑定域名**：`mynet-platform` 的租户 Owner 打开本地客户端或本地 WebUI 的租户管理，填写自有网关域名 `gwmn.dsplat.com`，按提示在 DNS 添加 TXT 记录完成归属校验并签署合规承诺。
2. **配置反代**：客户反代安装后台签发的客户端证书，以 mTLS 回源至 `gw-mp.mynet.club`。预检通过后，`mynet.club` 为 `gwmn.dsplat.com` 签发**仅限 `mynet-platform` 租户范围**的短期网关令牌（不含其他租户权限）。
3. **入口强锁定**：
   - `mynet-platform` 的所有普通用户和客户端/Agent **只能通过 `gwmn.dsplat.com` 登录、拉配置、维持心跳与中继**；
   - 若 `gwmn.dsplat.com` 临时不可达，客户端直接提示“租户网关异常”，**禁止静默回退**到 `gw.mynet.club`；
   - 仅租户 Owner 仍可从本地租户管理经独立恢复接口修改/解绑 `gwmn.dsplat.com`（逃生口，不提供业务登录与转发）。

### 6.2 运行时全链路时序（四层协作）

```mermaid
sequenceDiagram
    participant A_L1 as 节点A · L1 GNB核心
    participant A_L3 as 节点A · L3 mynet/probe
    participant A_L4 as 节点A · L4 mynetd/mynet
    participant GW as L4 租户网关<br/>gwmn.dsplat.com
    participant B_L4 as 节点B · L4 mynetd/mynet
    participant B_L3 as 节点B · L3 mynet/probe
    participant B_L1 as 节点B · L1 GNB核心

    Note over A_L4,GW: 1. 认证心跳 + 双端口轻量 STUN（NAT画像）
    A_L4->>GW: HTTPS/WSS 登录与心跳（设备签名，私钥不出端）
    A_L4->>GW: UDP 探测 → gwmn.dsplat.com:9101 & :9102
    GW-->>A_L4: 观测结果: A=SYM_SEQ(+2), ext=203.0.113.10:41200
    B_L4->>GW: HTTPS/WS 登录与心跳 + 双端口 UDP 探测
    GW-->>B_L4: 观测结果: B=CONE, ext=198.51.100.20:35000

    Note over A_L4,GW: 2. 离线剪枝（节点C离线，0探测包）
    GW-->>A_L4: 策略下发: full-detect=off, budget=20pps, 在线={B}, 离线={C}
    A_L4->>A_L3: 写入本地策略（屏蔽C的全端口探测，网关不推C的PUSH_ADDR）
    A_L3-->>A_L1: allow_full_detect(C)=0 → 对C外发 0 探测包

    Note over A_L1,B_L1: 3. A访问B：首包经 gwmn.dsplat.com 中继（已预热）+ 同步精准打洞
    A_L1->>GW: 业务首包 → 经 gwmn.dsplat.com UTC/FWD 立即转发
    GW->>B_L1: 首包送达（目标 P95 <100ms，条件见 §7.4）
    A_L4->>GW: 请求建直连 (A→B)
    GW-->>A_L4: PUNCH_START(peer=1003, ip=198.51.100.20, port=35000..35000, ts=T0+200ms, max=6)
    GW-->>B_L4: PUNCH_START(peer=1002, ip=203.0.113.10, port=41202..41218, ts=T0+200ms, max=16)
    A_L4->>A_L3: 注入同步打洞任务
    B_L4->>B_L3: 注入同步打洞任务
    Note over A_L1,B_L1: T0+200ms 双方同时对发小范围 DETECT_ADDR/PING
    A_L1->>B_L1: 精准探测包 (6包内命中 198.51.100.20:35000)
    B_L1->>A_L1: PONG/PONG2 确认直连建立
    A_L3-->>A_L4: 上报直连成功，清零打洞任务
    Note over A_L1,B_L1: 4. 后续业务流自动切回 P2P 直连，释放 gwmn.dsplat.com 带宽
```

### 6.3 关键数据流在四层间的落地形态

1. **L4 网关侧（`gwmn.dsplat.com`）维护的租户内存视图（示例）**：
   - `1002 (A)`：`online=true`, `nat=SYM_SEQ(+2)`, `ext=203.0.113.10:41200`, `last_hb=2s ago`
   - `1003 (B)`：`online=true`, `nat=CONE`, `ext=198.51.100.20:35000`, `last_hb=1s ago`
   - `1004 (C)`：`online=false`, `last_hb=3h ago` → **索引层直接对 C 停推 `PUSH_ADDR`**
2. **L4 Agent（`mynetd`）→ L3 插件（`mynet/probe`）的本地指令（纯本地文件/本地控制口，不含任何租户/域名信息）**：
   ```text
   mode=on-demand
   global_budget_pps=20
   punch 1003 198.51.100.20 35000 35000 1798242000200 6 3000
   ```
3. **L3 插件（`mynet/probe`）→ L1 GNB 核心**：
   - `gnb_ext_probe_allow_full_detect(core, 1004, now)` 返回 `0` → 彻底拦住对离线节点 C 的 64,512 端口扫描；
   - 在 `T0+200ms` 触发向 `198.51.100.20:35000` 的 6 包精准探测，直连 `PONG` 建立后立刻停止；
   - 若未来遇到 `A=SYM_RAND` 且 `B=SYM_RAND`（或任一端 `UDP_BLOCKED`），`gwmn.dsplat.com` 直接下发“不发 `PUNCH_START`、稳态走 `gwmn.dsplat.com` UTC 中继”，端侧外发探测包量从 **64,512 包降为 0 包**。

---

## 7. 跨仓完整实施规划（W1–W4）

### 7.1 跨仓目录落位总表

| 仓库 | 目录 / 文件 | 职责 |
|---|---|---|
| `mynet_api` / `mynet_ctl` | 租户网关配置、DNS 校验、证书和令牌管理 | 租户自定义网关绑定（如 `gwmn.dsplat.com`）、TXT 归属校验、合规签署留痕、租户级短期令牌签发、Owner 逃生口 |
| `mynet_gui` / 本地客户端 | 租户注册与网关设置 | 展示固定回源目标、提交 CSR、下载证书链、联通预检、续签与 Owner 恢复 |
| `mynet_agent`（网关侧） | `gateway/probecoord/`（与 `gateway/relaypolicy/` 平级） | 租户内存在线表、双端口轻量 STUN（NAT 画像）、离线 `PUSH_ADDR` 闸门、同步打洞配对协调器、首包中继决策 |
| `mynet_agent`（常驻通信） | `mynetd/transport/`、`mynetd/commands/` | 租户网关强绑定（禁降级）、复用心跳附带 GNB 状态、按需发双端口 STUN、收发 `PUNCH_START` 并写入本地控制口 |
| `mynet_agent`（执行器/插件） | `mynet/plugin_probe.go` + `mynet/probe/`（对齐 `plugin.go`、`plugin_proxy.go`、`mynet/utc/`） | 挂载 `probe` 插件、生成/同步本地策略与控制口契约、按设备画像下发 `SLIENCE` / 探测参数 |
| `mynet_gnb`（可插拔扩展） | `mynet/probe/` + `mynet/integration/` + `extensions.list` / `extensions.mk` / `CMakeLists.txt` | `WITH_PROBE=0\|1` 编译期可插拔插件（不独立运行）：`full-detect` 门控、全局令牌桶、同步打洞任务队列 |
| `mynet_gnb`（L1 基线） | `src/gnb_detect_worker.c`、`src/gnb_index_worker.c` | 仅留 3 个极薄静态钩子，`WITH_PROBE=0` 时零侵入退回纯净上游 1.7.0 |

### 7.2 冻结契约（三道接口）

1. **网关 ↔ `mynetd`（复用现有心跳通道）**：
   - 上行（附带于心跳）：`{node_uuid, gnb_alive, gnb_listen_port, local_ip_hash, active_peers[]}`；网络变化或每 5–10 分钟向网关 `:9101` / `:9102` 发 2 个轻量 UDP STUN 包。
   - 下行（指令）：
     - `PROBE_POLICY`: `{mode: "on-demand"|"off"|"native", global_budget_pps, offline_peers[]}`
     - `PUNCH_START`: `{peer_uuid, dst_ip, port_start, port_end, start_ts_ms, max_pkts, ttl_ms}`
2. **`mynetd` ↔ 本地 `gnb(mynet/probe)`（Unix Socket / 本地控制口，不含域名与租户信息）**：
   - `mynetd → probe`：`mode=<...>`、`budget=<pps>`、`deny_full=<uuid>`、`punch <uuid> <ip> <p1> <p2> <ts_ms> <max> <ttl_ms>`
   - `probe → mynetd`：`need_direct <uuid>`（触发按需配对）、`punch_result <uuid> <ok|timeout> <rtt_ms>`
3. **L3 `mynet/probe` ↔ L1 `src/`（`gnb_extensions.h` 静态钩子）**：
   - `gnb_ext_probe_allow_full_detect(core, peer_uuid64, now_sec)`
   - `gnb_ext_probe_consume_budget(core, peer_uuid64, now_usec)`
   - `gnb_ext_probe_tick(core, now_usec)`（复用 `gnb_extensions_tick` 驱动精准打洞队列）

### 7.3 四阶段工作包与验收门禁

| 工作包 | 目标与范围 | 依赖 | 验收门禁 |
|---|---|---|---|
| **W1 · 租户网关强边界与合规闭环** | `mynet_api` + `mynet_ctl` + `mynetd`：实现 §2.1 注册与反代回源 mTLS、域名绑定（DNS TXT 校验、合规留痕）、租户级短期令牌、普通用户入口锁定（禁降级回 `gw.mynet.club`）与 Owner 逃生口 | 无 | 合法反代回源通过，缺证、错租户、吊销、直连官方源站均拒绝；绑定后普通用户走 `gw.mynet.club` 被拒；网关故障时不静默降级；Owner 可通过逃生口解绑恢复；跨租户令牌互不越权 |
| **W2 · 零改 GNB 内核的网关止血（Phase 1）** | `mynet_agent/gateway/probecoord/` + `mynetd/` + `mynet/plugin_probe.go`：网关维护租户内存在线表与双端口 STUN 画像；离线节点停推 `PUSH_ADDR`；移动端/纯中继节点下发 `SLIENCE` 与收窄 `port-detect-range` | W1 + GNB 1.7.0 | 隔离 Linux 拓扑实测：离线/不可达节点从 1 增至 10 时，外发 `DETECT_ADDR = 0`，常规控制包不随离线节点增长；`go test ./...` 全过 |
| **W3 · `mynet/probe` 可插拔插件（Phase 2）** | `mynet_gnb/mynet/probe/` + `mynet/integration/` + L1 3 个钩子：实现 `WITH_PROBE=0\|1`、全端口门控、全局令牌桶、本地控制口与定时精准打洞队列 | W2 | `check-extension-matrix` 覆盖 `WITH_PROBE=0/1` 全部组合；`make upstream-verify`、Android（16 KB 对齐）与 iOS 宿主检查全过；拔出态 100% 等价原版 1.7.0 |
| **W4 · 网关同步打洞 + 首包中继闭环** | 联调 `gateway/probecoord` ↔ `mynetd` ↔ `mynet/probe` ↔ UTC/FWD：打通按 NAT 组合分级调度（`CONE`/`SYM_SEQ`/`SYM_RAND`/`UDP_BLOCKED`）、首包走网关中继、后台同步打洞无感切 P2P、失败指数退避 | W2 + W3 | 模拟对称 NAT + 隔离拓扑实测：首包延迟 `< 100ms`（经中继），`SYM_SEQ` 同步打洞 `< 3s` 且发包量 `< 64` 包（较 64,512 降幅 `> 99%`），双端 `SYM_RAND`/`UDP_BLOCKED` 探测包 `0` |

### 7.4 GNB 1.7.0 性能与回归验收

- **先留基线**。同一提交、设备、拓扑及业务负载对比原生、仅 W2、W3 限额和 W4 联调。记录插件能力、RTT、丢包率和中继是否预热。每种组合至少 100 次，分开报告冷启动、恢复、切网、首包及直连成功率。历史单轮 64,512 包仅作理论参照。
- **W2 先验证可控性**。复用 gateway/presence，按租户、网络、节点隔离并设置心跳过期。检查普通和安全 index_service_worker 是否已有停推接口。无接口时记录阻塞，将必要适配列为 W3 前置子项，禁止声称 Go 在线表已停推。分别抓取冷离线、最后推送后 0–145 秒、145 秒后、在线不可达及休眠恢复，统计 1/10 个节点各 30 分钟的探测与其他控制包。已启动的任务单独跟踪至停止。
- **W3/W4 只对授权节点按需建链**。同租户且网络 ACL 允许、双方在线且有业务需求才配对。任务补充 pair_id、网络代次、过期时间和防重放序号，目标仅取已验证对端候选。两次同 IP 不同端口采样不足以确认 NAT 类型，未知时保持中继。估计时钟偏差，用单调时钟调度，过期、切网或已直连则取消。全局 20 pps 为每设备建议上限，每次配对双方各最多 30 包，含重试。失败按 1/4/24 小时退避，重复请求合并。
- **W4 验收口径**。建议隔离环境两端到中继各 RTT 20 ms、无丢包、已建中继会话，首个业务包发送至对端收到 P95 <100 ms；可预测映射场景从业务触发到双向验证直连 P95 <3 s，超时计失败并单列成功率。另测高延迟、丢包和冷中继。直连验证后切换，失效回租户中继。双随机或 UDP 阻断时直连探测为零。
- **总流量单独验收**。记录每设备每小时双向线上字节，拆分心跳、观测、索引、探测、中继业务及直连业务，另列网关出口。对相同有效负载计算实际节省率，避免把探测降幅当成总流量降幅。若直连成功率下降或额外中继开销抵消节省，暂停扩大范围，按租户关闭同步任务并保留入口强制与探测限额。

### W2 开发记录（本地，未发布）

- 核对基线为 mynet_gnb_frame 的 d56f220，已合入 db5c54b。基线的普通和安全索引均直接双向推送。W3 已在两处 handle_request_addr_frame 使用缓存地址记录的双方 UUID 对推送作成对判断。
- Laravel 在成功验签的心跳响应中提供租户、IP 组序号及 GNB 接口状态。网关消费并移除内部头，按租户、IP 组、节点分区。ProbeOnline 要求本实例 WS 已验证、接口 up、心跳未满 90 秒。IP 组只是当前地址池分区，不能替代对端授权。尚未跨实例共享探测状态。
- MYNET_GATEWAY_PROBE_BIND 默认关闭。启用后，客户端在首次、接口地址变化或间隔 5 分钟后的心跳用同一临时 socket 向指定观测主机 UDP 9101/9102 发送 STUN Binding Indication。每端口独立的一次性事务 ID 有效 30 秒，网关不回包。样本仅记录映射，GNB NAT 类型仍未知。客户 HTTPS 反代不承载 UDP，观测端口与心跳须到同一 Gateway 实例。
- 移动端和纯中继下发 limited_probe，关闭邻近端口扩展，顺序范围限制到本机监听端口。仅在有静态数字地址、有效端口和主机路由的 FWD 或明确 relay via 时追加本机 s，避免无转发候选时失联。配置文本测试通过。原生 Linux 受限节点在两种索引下都只向 FWD 发送 PING，普通静态对端未收到 PING。

### Probe v1 本地实施与验收

- GNB 1.7.0 集成树的 `mynet/probe` 通过 `mynet/integration/gnb_probe_hooks.h` 接入。Make 和 CMake 支持 `WITH_PROBE=0|1`，默认编入，运行时按节点启用。未配置时保留原生行为。
- 网关配置 `MYNET_PROBE_GRANTS` 和 `MYNET_PROBE_POLICY`。前者由受信控制器原子写入授权数组，每条为 `{"Tenant":1,"Network":7,"A":2,"B":3,"Until":<Unix 秒>}`，剩余期限不得超过 90 秒。后者由网关每秒更新，索引读取同一路径，最长 5 秒有效。目录仅对服务账号开放。实例之间不共享状态。
- 客户端通过本地 `mynet plugin enable probe`、`status probe`、`apply probe`、`disable probe` 管理。配置开关在 GNB 启动时读取。启用和驱动启动均检查 `probe-v1`。客户端只接收 HTTPS 心跳中与自身相关的授权，节点快照最长 40 秒。断开或撤销时，网关下一轮更新索引，客户端在下一次成功心跳或租约到期时停止。未提供有效授权时受管节点停止新探测，因此在启用前先配置网关策略来源。
- 受管节点拦截未授权地址请求、双向推送、缓存探测与探测回声，关闭全端口和邻近扩展，每个 GNB 实例令牌桶 20 包/秒、突发 2 包。1.7.0 的 STATIC 与 PONG 位相同，保留普通节点探活时额外检查实测往返时延。已连路径探活、基础设施和 UTC 保留。Proxy 优先级与权重不变。候选出口主动择优仅讨论。
- 本地验证覆盖 8 个功能编译组合、节点租约隔离和过期、TLS 心跳下发、普通与安全索引。隔离 Linux 原生联测中，两条路径各有 2 个授权 PUSH、2 个直连 PONG，另一个在线无授权节点仍正常 POST，陈旧地址流量为零。后端验签及 WS 登记使用夹具。冷离线 30 分钟对照通过。普通和安全索引分别配置 1、10 个离线节点，四组发送端均为 0 DETECT、0 地址请求、40 PING、29 POST。使用接入自动队列前的停推版本，此项仅覆盖冷离线。
- 首版使用本地原子快照，手工授权仍可独立使用。自动授权与定时队列见下文。独立 UDP 样本不用于推断 GNB 的 NAT 类型。

**分窗观察**。Linux 隔离环境下，普通和安全索引各有 4 个建链阶段 DETECT。暂停节点进程、让授权过期并唤醒后，在暂停开始至最后推送后 145 秒、以及超过 145 秒的观察段内，2 与 3 之间均未再出现 DETECT，两种索引均没有继续向该对节点推送。普通和安全两组在这两个窗口各记录到 30、1 个节点侧其他 UDP 包。原脚本把重新授权后的正常探测也判成失败，已将恢复授权单独分段，不与过期阶段混算。独立补测恢复授权后，两组各收到 2 个直连 PONG。进程暂停仅模拟休眠，不代表移动端真机验收。

### W3 自动授权和精准队列（本地开发，未发布）

- 保留两个索引的 v1 停推。自动任务限定在两端和索引均有 `probe-v2` 能力且开启安全索引的组网。普通索引没有同等的签名证明，不能创建精准任务。网关需显式设置 `MYNET_PROBE_AUTO=1` 和 `MYNET_PROBE_POLICY`，可不配置手工授权文件。只在本地客户端显式启用 Probe 的节点上生效。
- GNB 从本地 TUN 出站业务记录尚未直连的目标。插件合并请求，经 `probe.need` 上报节点号及成功状态。客户端把需求和本机接口地址集合摘要放进签名心跳顶层，避开不参与签名的 node_monitor。Laravel 复用 NetworkSemanticsProjector 的有效授权，排除显式中继关系。授权确认由后端返回，网关移除内部头。双方需处于同租户与 IP 组、已验签、在线且运行支持自动任务的插件。
- 网关按无向节点对合并，随机任务号绑定双方网络代次，最长 80 秒。已直连、心跳过期、需求撤回或检测到切网时作废，持续失败按 1/4/24 小时退避。状态保存在单实例内存。策略经 HTTPS 心跳与索引本地快照分发，生效延迟受心跳周期影响。客户端切网在下次心跳检测，尚无实时网络事件推送。
- 安全索引在已签名的两份 PUSH 中写入同一任务号与计划时刻，使用原有保留字段，不扩大帧。双方验签、匹配节点密钥和本地任务号后，只使用索引观测到的确切地址与端口。优先取最新 IPv4，无 IPv4 时用 IPv6。以索引时刻加 500 毫秒为目标，换算到单调时钟，超过偏差窗口直接放弃。队列由持有签名缓冲区的安全索引线程消费。每端最多 32 个任务槽，每次最多 6 轮、2.5 秒、30 包，受每实例 20 包/秒总预算约束。有效回声触发一次即时 PING 确认。没有扩大端口范围，没有改变出口选路。
- 增量验收包含 PHP 对现有授权的过滤、Go 双向任务合并与切网撤销、功能开关八组合，以及隔离 Linux 真实安全索引和两个节点联调。后者使用模拟业务需求和后端验签响应，实测 2 个 PUSH、4 个 DETECT、2 个直连 PONG，首个 DETECT 距首个 PUSH 约 605 毫秒。此值不含等待心跳、业务负载或真实 NAT 路径。公网 NAT、跨实例、移动真机和 W4 首包中继均未据此验收。


### W4 第一轮本地开发（未发布）

- 在 W3 自动授权配置上增加 Gateway 开关 `MYNET_PROBE_NAT=1`，默认关闭。只约束自动授权，测试时不要叠加手工授权。开关关闭时保留 W3 双向任务。启用时双方都要有新版本的有效画像，旧节点、样本不足或过期均不派自动任务。
- 安全索引复用 IPv4 套接字 0 的 POST 和已验签 ECHO。插件按发送顺序记录前四个索引，两轮间隔 10–80 秒，各轮只取 8 秒内的回包。原始映射留在本机，签名心跳只带类型与有效期（第二轮起 75 秒）。多索引模式要求至少两个不同索引 IP 且两轮映射完全相同。匹配本机公网地址与端口时记 PUBLIC，否则记 CONE。四个不同索引 IP、两轮端口各不重复且步长相同、绝对值 1–32 时记 SYM_SEQ，两轮均不等差时记 SYM_RAND。这里是映射行为推断，不能证明入站过滤类型。无回声本身按未知处理。
- 未知、UDP_BLOCKED、双随机及随机与顺序组合不发任务。PUBLIC 优先被动接收。顺序与顺序、顺序与 CONE 同步发，其余含 CONE 组合由对端发。沿用 v2 任务号，奇数同步，偶数低两位 00 由较小节点号发、10 由较大节点号发。两端都有任务，接收端只按预算应答。仍仅使用已验证候选，不预测新端口。分发租约不超过双方画像有效期。
- 启用插件的安全索引节点在原生转发路径优先用已有实测往返的热 FWD，目标实测直连后恢复直发，超过原生 75 秒有效窗可回到热 FWD。保留 UTC 策略与强制中继处理。此选路由本地插件生效，独立于 Gateway 调度开关。未新增中继或更改出口权重。
- 增量测试通过 Go 分类、授权调度、过期撤销、PHP 类型过滤和 Linux 插件乱序 ECHO、热 FWD 选路断言。模拟 CONE 画像和后端响应，经真实 Go Gateway 与 Linux 安全索引、两节点抓到 2 PUSH、2 DETECT、2 PONG，首个 PUSH 至首个 DETECT 约 613 ms。未覆盖真实 NAT、业务首包、冷中继、UDP 阻断自动识别或 P95。当前调度仍需等待心跳。


### W4 单安全索引与 UDP 明确拒绝（本地开发，未发布）

- Gateway 同时开启 `MYNET_PROBE_AUTO=1`、`MYNET_PROBE_NAT=1`、`MYNET_PROBE_POLICY` 和 `MYNET_GATEWAY_PROBE_BIND`。客户端需启用新版 Probe 和安全索引。持证反代入口额外配置 MYNET_GATEWAY_PROBE_HOST 指向独立观测域名，UDP 9101、9102 须直达处理心跳的同一 Gateway 实例。HTTP 反代不会自动转发 UDP。没有观测条件时保留未知。
- 客户端从同源 HTTPS 心跳收到一次性票据，经本地临时文件原子交给插件。GNB 使用 IPv4 套接字 0 发两份 20 字节 Binding Indication。Gateway 不回 UDP 包，在下一次已验证心跳中仅对两个观测端点一致的上一轮返回回执。客户端核对主机、上轮票据和时间。独立 Agent 套接字的旧观测不参与分类。
- 同一安全索引两轮签名 ECHO 的映射相同且与 Gateway 双端口观测相符，才接受固定映射候选。有效期取第二轮 ECHO 起点及观测票据发放时间中较早者加 75 秒。单索引无法可靠区分顺序与随机映射。固定映射也不保证可从任意来源入站。
- GNB 的本轮全部 IPv4 索引 POST（最多四个）及两个观测端口发送都收到系统权限拒绝，且没有本轮 ECHO 或匹配的成功回执时，客户端可短期上报 UDP_BLOCKED。该结果仅针对当前 IPv4 探测路径。静默丢包、DNS 失败、端口不通、样本矛盾均不能单独证明阻断。未知和阻断均不下发自动打洞任务，仍保留低频重新观测。
- 隔离 Linux 增量验收通过。真实 GNB 安全索引、单节点、Go Gateway、HTTPS 客户端配合模拟后端，两个 UDP 端口均观测到节点原端口 32002。私网固定映射按正常 POST 周期两轮后心跳得到 CONE，测试耗时 61.16 秒。静默丢弃观测包保持未知。仅在测试节点进程注入 sendto 返回 EPERM 时得到 UDP_BLOCKED。这里没有模拟公网 NAT 改写，也未计量业务首包。

### W4 业务路径增量验收（隔离 Linux，未发布）

- 用例入口为 mynet_agent 的 `gateway/probe_path_test.go` 和 1.7.0 工作树的 `tests/probe_path.py`。在无外网、具备 NET_ADMIN 和 /dev/net/tun 的独立 Linux 容器中运行，工作目录包含 gnb、gnb_crypto、probe_linux.py 和 probe_path.py。分别设置 MYNET_TEST_PATH 为 mixed、strict、random，运行编译后的 Gateway 测试程序并限定 TestProbePath。该用例独占测试端口与 TUN 名称。
- 两个 GNB 端点、一个安全索引、一个启用 TUN 和 standard-forwarding 的 GNB FWD。向源 TUN 注入带唯一标记的 IPv4 UDP 帧，在目标 TUN 检查载荷并核对外层路径。转发器每个方向注入 10 ms 延迟，每端到 FWD 的 RTT 约 20 ms。Go Gateway 读取首次真实业务需求后，在调度入口注入已授权的双方画像，直接写本地租约。没有等待真实签名心跳或跨实例同步。NAT 由隔离 UDP 转发器模拟，严格端只接受发往对端专用映射的流量。
- 双端严格顺序映射时，首包 23.45 ms，6 秒内 12 个 DETECT，业务持续经 FWD。双方的索引映射都无法接收对端来包，已验证候选不足，未达到双向直连目标。没有扩大端口范围。双随机画像首包 25.32 ms，6 秒内 0 个 DETECT，双向 FWD 正常。
- 首轮切断直连后等了 76.07 秒才恢复中继。新版仅在受管安全索引、原生直连、有本地业务且存在热 FWD 时，由节点线程复用签名 PING 进行检查。最多跟踪 32 个活跃目标，每轮工作线程至多发一个检查。确认后 3 秒内不追加检查，连续两次各等待 1.2 秒未获确认则优先转到 FWD。仅当前挑战匹配的签名 PONG 能解除回退。原生保活负责恢复，不发起额外端口搜索。流量停止 1.5 秒后不再调度额外检查。未覆盖的节点仍按原生有效期处理。
- 最终 mixed 用例一端顺序对称、一端锥形。首包经热 FWD 用时 22.93 ms，业务触发至双向直连 1.696 秒，4 个 DETECT。维持双向业务 6 秒无误切。模拟双向黑洞后首个业务包丢失，从该包等待结束到确认双向回退为 5.43 秒（首个丢包另等待约 150 ms），反向 FWD 24.13 ms。解除黑洞后 39.23 秒恢复双向直连，期间业务采样均送达。Probe 关闭构建与启用插件的原生断言通过。
- 以上为单轮增量功能测试，不代表 P95。严格双对称直连、真实心跳等待、冷中继、UTC/TCP 承载、持续活跃检查的额外字节及公网 NAT 性能没有据此通过。


### HTTP 来源与 UDP 观测分离

- 以 MyNet Platform 为例，HTTPS/WSS 仍访问 gwmn.dsplat.com，客户反代持证回源 gw-mp.mynet.club。Gateway 配置 `MYNET_GATEWAY_PROBE_HOST=probe-dsplat.mynet.club`。此值按进程配置，共用观测服务可配置 probe.mynet.club。该域名需另配 A 记录和 UDP 9101、9102 入站，仅作观测，不改变 GNB 安全索引或 UTC 地址。普通 HTTP 代理、CDN 与会重写源地址的 UDP 中转不适合做观测入口。
- 仅处理成功验签心跳的票据。Gateway 清除上游提供的同名头，随票据下发 X-MyNet-Probe-Host。受信反代缺少独立目标时不签发观测票据，直接入口保留原行为。新版客户端仅从同源 HTTPS 响应选取目标，只接受 probe.mynet.club 或 probe-单标签.mynet.club，限制为 IPv4 公网解析结果，端口固定。既有客户端需要升级才能识别独立目标。已部署的旧版本不会自动获得修改。
- HTTP 来源仅供 HTTP 层使用，不能替代 UDP 映射。调度按租户、网络、节点和有效授权配对，不要求 HTTP 与 UDP 出口相同。普通 utcd TCP 连接未发现依赖此 HTTP 地址的校验。另有个人中转端点自动更新会在未配置 IPv4HostOverride 时使用 HTTP 观测缓存，经过代理时应显式指定可达的对外地址。本轮保留其原有行为。
