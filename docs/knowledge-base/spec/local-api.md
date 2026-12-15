# SPEC: 本机能力面（local-api）

> 更新：**2026-12-15**（按 mynetd 路由表与实现逐项复核：节点/中继/命令面口径刷新，补登记 2026-10 后新增端点组）
> 状态：**契约 SSOT**（跨仓引用此处）
> 适用：**mynet_agent**（唯一实现）；`mynet_gui`（浏览器壳）、`mynet_openwrt`（LuCI 壳，只调不改）
> 关联：[`control-plane.md`](control-plane.md)（GUI 接入模型与 `relay` 域）
>
> **实现落点**：`mynet_agent/mynetd/localapi/{server,handlers,config_api,connect_api,proxy_api,wizard,wizard_machine,node_status_handler,logs,relay,gui,share_api,remote_desktop_api,upgrade_api,utc_api,utc_relay_api,acceleration_api,node_names_api,kb_api,mcp_api,ai_proxy,remote_monitor,daemon_quit}.go`，
> 状态计算在执行器 `mynet/node_status.go`，路由全集见 §3。
>
> ⚠️ **旧接口稿 `mynet_agent/docs/API.md` 已不在仓里**（`ls mynet_agent/docs/` 无 `API.md`），
> 实现细节的唯一真相是**代码**；本文只保留「域视角 / 意图登记」的归属结论
> （proxy 标志归后端持有、zone ≡ tenant、config 复用三条 refresh 服务等），
> 路径名与端点行为一律以 §3 为准。
>
> | 域 | 状态 | 说明 |
> |----|------|------|
> | status | ✅ 已实现 | 现实是两个端点：`/api/v1/status` 只报 mynetd 自身（`daemon/listen/role` + `gateway{connected,gateway}`）；节点态在 `/api/v1/node-status`（七态机，见 §3）。旧字段集 `gnb{…hot_restart}` / `proxy{…}` / `agent{…}` 不在任何端点里 |
> | service | ⚠️ 端点就位 | `start/stop/reload` 已按契约接线，但**驱动尚未实现 `VPNDriver.Reload()`/生命周期接口**，故如实返回稳定错误码 `unsupported`。按 [`driver-abstraction.md`](driver-abstraction.md) 这属 S3/S5 的工作；驱动实现后本机 API 一行不用改 |
> | config | ✅ sync/refresh | 复用 `NodeRefreshService` + `RouteRefreshService` + `AddressRefreshService`（即心跳命令链里 `mynet.node.update`/`mynet.route.update` 的落地实现）——**node / route / address 三者都已覆盖**，符合 §3 的「拉 node/route/address + keys」。该路径写的是渲染后的 gnb 配置，按分层终应收敛到 `VPNDriver.WriteConfig(bundle)` |
> | proxy | ✅ 已实现 | 标志**归后端持有**（`node_configs.config` 的 `proxy`），node.conf 只是它的投影——这样配置同步不会把本地改动冲掉。`GET /proxy` 读回后端值 + node.conf 投影；`enable/disable` 经中继写后端再 `config.sync` 让 node.conf 跟上。已在 `config/vpn.php` 的 gnb expert 参数里加 `proxy`（渲染成 `proxy on|off`）。实测：开→后端落库→node.conf 出现 `proxy on`；关→回退 |
> | nodes / zones | ⚠️ 部分落 | **zone ≡ tenant**（用户确认；后端亦把 tenant 切换写作「切换当前区域」）。数据源在后端、合并本机态——当前区域＝本节点所属租户、当前节点＝`mynet.conf` 的 NodeID。**已落**：`GET /nodes`（本机会话表视图）与 `POST /nodes/switch`（UI 焦点切换）。**未落路由表**：`GET /zones`、`POST /zones/switch`——只是 relay 之上的意图登记（§3 顶部说明）。「切换当前**节点**」（改 `mynet.conf` + 重载）未做，与 CPI-11 同块依赖 |
> | peers | ✅ 已实现 | 复用驱动的 `GetAllPeers` / `GetNetworkSummary`（即 `gnb_ctl -s` 的解析结果），不重复解析；对端名字表见 `/api/v1/peers/names` |
> | logs | ✅ 已实现 | 两个来源：内存事件环 + 文件尾部 `/var/log/mynet/{mynetd,gnb}.{log,err}`（`logs.go:12-18`） |
> | relay | ✅ 已实现 | `/api/v1/relay`（`server.go:133`）+ `relay.go` 整套实现。**本机由 mynetd 作为唯一权威会话注入凭据**（§2）。<br>⚠️ 注意区分：**gateway 侧**的 `/v1/relay`（C-7 用户面入口）也已真实现并对真后端实测通过（login 200 / nodes 200 / 未鉴权 401 / admin 403），两跳是同一条链路的两段（§0 图）。<br>⚠️ **验收未完**：`long-range-plan-deep.md` §4 的 **V1-8** 仍 ☐ —— 缺「真浏览器 + 真后端」实测（`admin/*` 被拒那一半的证据）；代码在 ≠ 验收过 |
>
> 传输：HTTP 已实现（`127.0.0.1:<port>`）。鉴权现实：**token 只种不验**（屏障是 Host/Origin，§2），
> **POST 强制只覆盖部分写端点**（`/api/v1/relay` 是 ANY 透传、`/api/v1/plugin/proxy` 允许 GET，§2 表末行）。
> **ubus 传输未实现**——按本文件 §1 的「同一能力面，两种传输，一份实现」，
> 传输无关的接缝在 `Server.Ops`（执行器函数，默认 `defaultExecMynet` 走 exec，
> OpenWrt 装配时同样走 execMynet，全平台统一 `exec mynet <子命令>`，
> 见 [`mynetd-ops-contract.md`](mynetd-ops-contract.md)）；⚠️ 旧稿写的 `localapi.Service`
> **类型不存在**（`grep -rn "type Service struct" mynetd/localapi/*.go` ⇒ 0 命中，只有 `Server`）。
> ubus 只是再加一层薄适配 —— 但适配层也没写，所以 §3 表里的 ubus 列**全部是目标形态**。

---

## 0. GUI 接入模型（控制面视角）

**GUI 只跟本机 mynetd 说话**，浏览器不持有后端凭据、不直连后端/gateway：

```
浏览器 ──> 127.0.0.1:<port>/api/v1/... ──> mynetd
                                            │
                              本机态 ────────┤ mynetd 直接答
                              平台态 ────────┴─> HTTPS /v1/relay → gateway → back
```

> ⚠️ 第二跳是 **HTTPS 反代**，不是 WS：relay 走 gateway 的 `/v1/relay`
> （`mynetd/localapi/relay.go:49` 打到 `scheme://host/v1/relay`），
> 与节点的 WS 拨号通道（`/v1/node/connect`）是两回事，代码注释专门写了「不能把 WS 路径原样拼上去」。
> gateway 侧那一跳自称「**无身份、不鉴权**，鉴权一律归后端」（`gateway/relay.go:16-27`）。

| 查询类型 | 数据来源 | 处理方 |
|---------|---------|--------|
| **本机态** | gnb/wg 进程、tun、本机配置、proxy 开关、日志 | mynetd 直接答（本文档 §3 能力面） |
| **平台态** | 后端上的节点列表、路由、好友、统计 | mynetd 经 gateway 中继（`relay` 域，见 `control-plane.md` §5.3） |

> GUI 的信任边界止于本机。平台态数据只是「本机代理去取回来的东西」。
> `relay` 域只放行后端的**用户层业务接口**，禁止 relay 到 `admin/*` 与身份生命周期接口。

---

## 1. 原则

**同一能力面，两种传输，一份实现。**

| 平台 / 传输 | 鉴权 |
|------|------|
| 桌面 / Linux / Windows：`HTTP 127.0.0.1:<port>/api/v1` | ⚠️ **实际屏障是 Host + Origin 校验，不是 token**（`server.go:293-306`）。旧文本写的「本机 local token（文件仅 root/owner 可读）」在 HTTP 侧**没有校验分支** —— token 只被种成会话 cookie（SameSite=Strict）作为第二道，见 §2 |
| OpenWrt：`ubus mynet.<domain>.<action>` | LuCI 会话 + rpcd ACL（ACL 定义在 `mynet_openwrt`）⚠️ **ubus 传输至今未实现** |

实现只有一处：**`mynetd`**。CLI `mynet` 走同一逻辑或调用同一路径。

> 这条是第一原则：`mynet_gui` 与 LuCI 壳**都不持有业务**，只消费本能力面。
> 壳里出现的任何「业务计算」都是需要迁回 mynetd 的债。

---

## 2. 响应信封（以代码为准）

> ⚠️ **旧接口稿（`mynet_agent/docs/API.md`，文件已失）承诺的 `{ok,data,error{code}}` 信封从未存在**。
> 代码里从第一条响应起就是 `success` 布尔 + 平铺 `message`，**全仓没有任何 `error` 对象、没有任何
> 稳定 `error.code`**（取证见下）。旧文本散布的稳定码（`not_running` / `unsupported` / `not_found` /
> `forbidden` / `unauthorized` / `rate_limited`）在实现里一个都搜不到 ——
> `grep -rn '"not_running"\|"unsupported"\|"not_found"\|"forbidden"\|"unauthorized"\|"rate_limited"' mynetd gateway mynet`
> ⇒ **0 命中**（作为字段值；`mynet/plugin_proxy.go:235` 注释里的「unsupported」是驱动能力词，不是信封码）。

```json
{ "success": true,  "data": { } }
{ "success": false, "message": "…", "data": null }
```

- HTTP 路径前缀：`/api/v1`
- ubus 方法名：`mynet.<domain>.<action>`（例：`mynet.service.reload`）⚠️ **ubus 传输仍未实现**

字段事实源（`writeJSON` 只有一处，`mynetd/localapi/server.go:383-387`；所有处理器手写 map，
没有共享的信封结构体 ⇒ **字段集合是「逐处涌现」的**，下面是全量清点）：

| 字段 | 出现于 | 语义 |
|---|---|---|
| `success` | **每一条**响应（含 `withSecurity` 拒绝时的裸字符串 JSON，`server.go:293-306`） | 唯一的成败标志 |
| `data` | 成功路径；失败路径**也可能有**（见下） | 载荷 |
| `message` | 失败路径；也有「成功但带说明」的变体 | 给人读的话术，直接进 UI |
| `stage` | `config/connect`（`connect_api.go:10-121`）、`config/apply`、向导切节点 | 多步流程**停在哪一步**：`setup`/`switch`/`apply`/`start`/`routes`/`running` |
| `need_login` | `GET /api/v1/config/cloud` 与 `POST /api/v1/config/connect` | 是否该跳登录 |
| `warning` | 成功但部分未达成（节点起来了、系统路由没全应用） | **`success:true` 配 `warning` 是有意形状**，壳别只判 `success` |
| `steps` / `started` / `driver` | `config/apply` 与各步出口 | 过程明细与结果态 |
| `stdout` / `stderr` / `argv` / `error` | `/api/v1/command` 分派失败时（`handlers.go:141-155`） | 子进程细节。注释写明**必须一起回**：`exit status 1` 本身说明不了任何事 |

三条读法上的硬结论：

1. **失败也带 `data`**。500 里回 `{success:false,data:m,…}` —— 前半段
   已经真改写了本机配置，壳需要 `data` 才能告诉用户「切到哪一步坏了、现在生效的是什么」。
   旧文档「失败时 `data: null`」不成立。
2. **部分端点提供顶层 `code`**：配置操作冲突为 `operation_in_progress`，接入会话失效为 `need_login`。旧端点仍需要结合文本与 HTTP 码：
   `config_api.go:42` 用 `strings.Contains(err.Error(), "need_login")` 把 502 改判成 401 +
   `need_login:true`；被嗅的那串字来自 CLI 的 JSON 输出（`mynet/config_cloud.go:35`、
   `mynet/cmd_config_face.go:906,926`、`mynet/config_keys_sync.go:17` 都写
   `"error":"need_login"`）；config_api 侧已把嗅探泛化为 `isAuthExpired` 八模式
   （`config_api.go:56-75`：`need_login`/`http 401`/`unauthenticated`/`refresh_token_invalid`/
   `refresh token`/`自动续期失败`/`登录已失效`/`未登录`）；WebUI 侧另有同样嗅探
   （`mynetd/localapi/webui-context.js:180`）。
   ⇒ 这条是**已知债**：判据是子进程话术的字符串，改文案即静默失效，多处嗅探还会各自漂移。
   裁定 B2 只把它**写明**，不改代码（改法属于「本机面要不要引入结构化错误码」的独立裁决）。
3. **HTTP 码与 `success` 是两套闸门**。`/api/v1/relay` 成功时**根本不用信封** —— 后端的状态码与
   响应体原样回写（`relay.go`），所以同一条 URL 的失败既可能是后端的 4xx/5xx JSON
   （后端自己的 `{success,data,message}`，见 [`v1-error-codes.md`](v1-error-codes.md)），
   也可能是本机的 `{success:false,message}` + 400/403/502。壳必须**先看 `data` 形状再分支**。

**防线是 Host / Origin，不是 token**（这一条旧文档也写反了）：

| 事实 | 取证 |
|---|---|
| 每个请求先过 `checkHost`（Host 必须是回环或 `AllowedHosts` 白名单，防 DNS rebinding），再 `checkOrigin`（**有** `Origin` 时必须同源回环；**没有** `Origin` 头的 curl/本机工具直接放行），任一不过 → **403** `{success:false,message:"invalid host"/"invalid origin"}` | `server.go:293-306` |
| local token 只**种**不**验**：`ensureToken` 在首次请求时下发 `mynet_local` 的 HttpOnly + SameSite=Strict 会话 cookie；全仓除该行外**没有任何地方读取并校验它** | `server.go`（ensureToken）；`grep -rn "AuthCookieName" mynetd/localapi/*.go` ⇒ 只有常量定义、写入与比对 cookie 的三处，**无拦截分支** |
| 所以旧文档 §1 表里「本机 local token（文件仅 root/owner 可读）」描述的**鉴权并未生效**；跨站请求的实际屏障是上面两道头校验 + cookie 的 SameSite=Strict | 同上 |
| 写操作强制 POST：**部分成立** —— `config/keys`、`config/mode` 是 405 `GET\|POST only`；`config/active`（`config_api.go:320`）、`config/apply`（`:436`）、`config/prepare`（`:518`）、`wizard/login`、`wizard/logout`、`command` 与 `command-result` 是 405 `POST only`；但 `/api/v1/plugin/proxy` 允许 GET（`proxy_api.go`），而 `/api/v1/relay` 是 `ANY` 透传（`relay.go:28`）⇒ 本机这一跳**不**按方法设闸 | 逐处 |

**relay 域的真实语义**（落地在 `mynetd/localapi/relay.go`；2026-12 起凭据注入语义如下）：

```json
// 命中 back：back 的状态码 + back 的响应体，原样透传，本机不套信封
HTTP/1.1 401 …   {"success":false,"message":"…","code":"…"}   // ← 这是 back 的信封，不是本机的

// 本机这一跳失败：才用本机信封
{ "success": false, "message": "path 不在中继白名单内；鉴权归 back" }      // 403
{ "success": false, "message": "缺少 path 参数：/api/v1/relay?path=…" }   // 400
{ "success": false, "message": "未配置 MYNET_GATEWAYS —— 平台面需要 gateway 中继" }  // 502
```

- relay **做白名单 + 透传 + 会话注入**：`relaypolicy.IsAllowed(rawPath)` 先 deny 后 allow、含 `%` 一律拒
  （`relay.go:34`），method/body 转发给 gateway 的 `/v1/relay`（基址由 `MYNET_GATEWAYS`
  或 `agent.json` 的 gateway 推导成 `scheme://host`，WS 路径不参与拼接）
- **凭据由 mynetd 统一注入（唯一权威会话）**：本机 `credential.json`(0600) 持有有效会话时，
  mynetd 注入/覆盖 `Authorization: Bearer <token>`、`X-Device-Fingerprint`（主机稳定指纹），
  并在缺省时补 `X-Tenant-ID`（`relay.go:54-62,94-101`）；公开鉴权路径（`isPublicRelayAuthPath`）
  不注入。浏览器残留的旧 JWT 被覆盖，防「刚登录就 401」。**并发 401 走单飞刷新**：
  `refreshLocalCredential` 加锁去重，一次 `refresh-token` 后重试一次（`relay.go:133-142`）
- `/ai-stream/` 前缀走 **SSE 流式透传**（不缓冲 body，`relay.go:155-157`）
- **限流**：滑动窗口限流器已存在（`rate_limit.go`），覆盖 `/mcp` 与 `/api/v1/ai/proxy`
  （后者 30/min）；**relay 本身仍无限流**
- ⚠️ 旧文档的 `error.detail` / `data.body` / `data.status` / `data.content_type` **不存在**：
  这一跳是反向代理形状，不是「把后端响应装进本机信封」
- 路径白名单**默认拒绝**，清单唯一定义在 `relaypolicy`（网关与本机两道闸共用一份，防漂移）。
  ⚠️ 「具体清单」是 [`control-plane.md`](control-plane.md) §10 的待决项，当前是依据
  §5.3 原则与 §5.2 举例给出的**起始清单**（nodes / route / social / user(s) /
  notifications / service(s) / mynet + 节点通道），可随契约演进调整

**鉴权链路**（注意「节点 WS」和「relay 反代」是两条通道，别画成一条）：

```
浏览器 ──(只有 Host/Origin 这一道屏障，§2)──> mynetd
   mynetd ──(HTTPS 反代 /v1/relay，注入本机会话)──> gateway ──(反代)──> back 用户面
   节点身份（Ed25519 / HMAC）在**另一条通道**上：WS 心跳 `/v1/node/connect`，不在 relay 里
```

- GUI 不持有后端凭据（§5.1）；**向导登录拿到的会话写进本机 `credential.json`(0600) 给 CLI 与
  relay 复用，不给浏览器**（token 进浏览器 = XSS 泄漏面）。GUI 平台态调用靠的是
  **mynetd 注入本机会话**（见上），浏览器零持有长效 token
- ⚠️ 旧文本「网关只证明节点身份…用户层的 `Authorization` 由节点带上、网关**按路径**决定是否透传」
  在 relay 这条路上**不成立**：gateway 用的是 `httputil.ReverseProxy`，Director 只改
  `URL`/`Host`、剥 `RequestURI`（`gateway/relay.go:101-115`），**没有任何按路径剥头/加头的分支**，
  而它自己声明「无身份、不鉴权」（`:16-27`）；`relaypolicy` 的口径也是「纯路径，不含鉴权语义」（B3）
- ⚠️ **代码注释自己也说错了一处**（本批只登记、不改码，改它属 mynet_agent 侧）：
  `wizard.go:92-95` 写「口令**只经 stdin** 交给 `mynet auth login --password-stdin`」，
  `handlers.go` 还以同一条理由放行 `auth` 白名单 —— 但 `handleWizardLogin` 实际是把
  `{email,password,…}` POST 给 `relayToBack`（`wizard.go:216-226`）。
  `execWithStdin` 现由 `opsJSONStdin` 调用（`config_api.go:115,246`，
  `config keys set --private-stdin`），不再是零调用方，但**注释与 login 实现不符仍成立**。
  两条都是**代码级取证**：不改变「口令不进 argv、不进日志」的结论（它走 JSON body）
- 该路径白名单由 `relaypolicy` 统一定义，网关侧与节点侧共用，避免两边漂移

---

## 3. 能力面（以代码路由表为准；ubus 一列是目标形态）

> ⚠️ 下表前半是「域视角 / 意图登记」（哪些能力该由谁做），其中
> `/api/v1/service/{start,stop,reload}`、
> `/api/v1/config/{sync,refresh}`、`/api/v1/proxy{,/enable,/disable}`、`/api/v1/zones{,/switch}`、
> `/api/v1/peers` **一条都不在路由表里**（`grep -rn "mux.HandleFunc" mynetd/localapi/*.go` ⇒ 全集就是下表）。
> 启停/重载/同步这些**意图**现在的真实入口有两个：`POST /api/v1/command` 的子命令分派，
> 以及 §5 的后端心跳命令（`service.reload` 是 **Op 不是 HTTP 端点**）。
> 旧文档按「域」画的这张表**作为目标形态保留**，但读者必须知道它未落。

| 路径 | 方法 | 真实行为 / 响应形状 | 源 |
|---|---|---|---|
| `/` | GET | `Accept` 含 `text/html` 且装了 WebUI → **302**，目标**优先 `/gui/`**（内嵌 GUI 时），`/ui/` 仅离线兜底（其 index 也会跳 `/gui/`）；否则 `{success,data:{name,local,time,has_web}}` | `server.go:389-404` |
| `/api/v1/status` | GET | **只报 mynetd 自己**：`{daemon:"mynetd",listen,role:"transport-only",gateway:{connected,gateway}}`（`gateway` 子对象由 `GatewayStatus` 注入，缺省回 `connected:false` + `firstGateway()`）| `server.go:417-434` |
| `/api/v1/node-status` | GET | 节点态**七态机**：`UNINSTALLED/INSTALLED/CONFIGURED/RUNNING/DEGRADED/FAILED/STOPPED`（`mynet/node_status.go:24-33`）＋ `state` / `one_line` / `detail` / `primary_action` / `actions{动作id:可点}` / `labels{动作id:文案}` + 明细（`home,gnb_bin,installed,configured,process_up,process_pid,tun_iface,overlay_ip,tun_up,routes_ok,node_id,active_node_id,config_mismatch,peers_total,peers_routed,missing_routes,uptime_sec,mtu` 及新增 `tunnel_health/rx_bytes/tx_bytes/peers/index_nodes/route_conf_text/system_routes_text`，`mynet/node_status.go:70-87`）。计算在执行器 `mynet/node_status.go`，`node_status_handler.go` 只是薄壳。⚠️ `actions` 的注释原话是「前端按这张表禁用/启用，**不要自己再判一遍状态**」⇒ 按钮权威在这里，不在壳里 | `mynet/node_status.go:24-33,70-87` |
| `/api/v1/system.json` | GET | 直读 detector 快照（不 fork）；缺文件 → **404** `{success:false,message:"system.json 不存在，请先 mynet detector"}` | `handlers.go:19-26` |
| `/api/v1/logs` | GET only（其他 405） | query 是 **`?lines=`**（默认 80，>400 忽略）；**两个来源**：内存事件环（localapi 请求、apply、驱动启停）+ 文件尾部 `/var/log/mynet/{mynetd,gnb}.{log,err}`，逐行过 `redactSecrets` | `logs.go:12-58` |
| `/api/v1/metrics` | — | 分派 `mynet metrics --json` | `handlers.go:29-31` |
| `/api/v1/kb/tips-kb.json` | GET only（其他 405） | tips/小助手知识库**有效集**（manifest+chunks，`application/json`，不套信封；契约 [`tips-kb-contract.md`](tips-kb-contract.md) §3.3）。缓存 `conf/local/tips_kb.json`（与 proxy_domain_baseline 同位、原子写）；缓存缺失按需拉、无缓存回**空 chunks 合法 manifest**；对 ctl `/d/kb/` 全量拉取 + sha256 校验 + id 合并 + 失败保留旧缓存（后台每小时刷新） | `kb_api.go:21-30` + `shared/tipskb/refresh.go:35` |
| `/api/v1/command` | POST only | 通用子命令分派：body `{"argv":["detector","--json"]}`；`argv[0]` 必须在 `allowedSubcommand` 白名单（**25 项**，含向导用的 `auth`/`tenants`/`node`）否则 400 `subcommand not allowed`；**秘密不走 argv**——疑似口令/密钥实参直接 400（`handlers.go:55-61`）；`argv` 是 `service start\|stop` 时顺带记「开机期望隧道」开关。⚠️ 成功时 `data` 是**子进程原始件** `{argv,stdout,stderr,bin}` —— 不是结构化业务对象，壳拿到的是文本（过 `sanitizeWizardOut` 脱敏） | `handlers.go:33-65,95-121,141-155` |
| `/api/v1/command-result` | POST only | E-4：Lua / `mynet` 把执行结果回灌 mynetd，body `{id,ok,message,source}`；缺 `id` → 400。注意这里的 `ok` 是**回灌体的字段名**，与旧信封那个 `ok` 无关 | `handlers.go:67-87` |
| `/api/v1/config/{mode,tenants,active,keys,identity,runtime,cloud,prepare,connect,apply}`、`/api/v1/plugins` | 读走 GET；`mode`/`keys` 写侧 405 `GET\|POST only`；`active`/`apply`/`prepare` 405 `POST only`；`tenants/identity/runtime/cloud/plugins` 明确 GET only | JSON 读取经 `opsJSON` 调执行器，配置生成与启停由 Ops 调度；`config/apply`、`config/connect` 返回阶段；`config/cloud`、`config/connect` 对会话失效返回 401（详见 connect 小节） | `config_api.go`、`connect_api.go` |
| `/api/v1/config/gateway` | GET \| PUT \| POST（写侧走互斥闸） | 网关地址配置读写 | `server.go:136`、`config_api.go:538-549` |
| `/api/v1/nodes` | GET | 本机**会话表**视图：`data:{focus,parallel,nodes}`（焦点 + 并行会话数 + 列表）。⚠️ 旧文档写的「平台态节点列表（经 relay）+ 本机态标记」**不是这个端点** —— 平台态列表在 relay/`config/cloud` 那一侧 | `server.go:132` |
| `/api/v1/nodes/switch` | POST only | D-10/R5-1：只切 UI **焦点**（body `{node_id}`，缺 → 400 `node_id required`）；**并行会话不互踢** | `server.go:131` |
| `/api/v1/plugin/proxy` | GET \| POST（其他 405） | proxy 意图态读写；标志归后端持有的口径不变（本节顶部那张表的 proxy 行仍成立，**只有路径名不同**：`/api/v1/plugin/proxy`，不是 `/api/v1/proxy*`） | `proxy_api.go:38,70-92` |
| `/api/v1/wizard/{login,logout,state}` | login/logout **POST only**（405） | 登录真实链路：浏览器 → mynetd →（`relayToBack`，「本机 WebUI 的唯一出网方式」）gateway `/v1/relay` → 后端 `/api/v1/auth/login`，body 是 `{email,password,device_name,device_fingerprint}`；解后端信封 `{success,data:{user,tenant_id,auth_token,refresh_token,…}}`，**token 落本机 `credential.json`(0600)、不回浏览器**（token 进浏览器 = XSS 泄漏面）。失败出口有两种形状：转发/解析失败 → 502，后端业务失败 → **沿用后端的状态码** | `wizard.go:96-190,216-236` |
| `/api/v1/wizard/{zone-context,resolve-machine,bind-machine,auto-create}` | zone-context GET only；resolve-machine POST；bind/auto-create 写侧走互斥闸 | 装机向导扩展：租户上下文、老用户机器归属解析/绑定、一键创建（180s 在线保护判据在后端 `MachineIdAutoProvisioning`） | `wizard.go:104-110`、`wizard_machine.go` |
| `/api/v1/experience/{state,capabilities}` | GET | 初始化体验状态（NEEDS_LOGIN / NEEDS_INSTALL / READY…）与能力位，GUI 启动探测用 | `wizard.go:114-115` |
| `/api/v1/policy/remote-monitor` | GET \| POST \| PUT | 远程监控与指令执行策略开关 | `server.go:135`、`remote_monitor.go:12-50` |
| `/api/v1/ai/proxy` | POST（限流 30/min） | 本机 BYO AI 接入的防 CORS 流式转发 | `server.go:134`、`ai_proxy.go:64` |
| `/mcp` | GET \| POST（限流） | MCP Streamable HTTP 端点（本机 AI 工具面） | `mcp_api.go:116,325-332` |
| `/api/v1/peers/names` · `/api/v1/peers/names/refresh` | GET · POST（写侧） | 对端名字表读取与刷新 | `node_names_api.go:130-131` |
| `/api/v1/share/{config,serve,mount,open}` | config GET\|PUT；serve 写侧互斥闸；mount/open POST | 共享目录：配置、拉起、挂载、打开（root/用户双身份与 `reason_code` 契约见 rc6 验收件） | `share_api.go:28-31` |
| `/api/v1/remote-desktop/{status,start,stop,open}` | status GET；start/stop 写侧；open POST | 远程桌面状态、启停与拉起 | `remote_desktop_api.go:12-15` |
| `/api/v1/upgrade/{status,check,run,config}` | status GET；check/run 写侧；config POST\|PUT | 自升级状态 / 检查 / 执行 / 渠道配置 | `upgrade_api.go:56-59` |
| `/api/v1/utc/{status,pairs,pairs/<id>,acceleration,sync,enroll/csr,enroll/install}` | status/pairs GET；pairs/<id> PUT；acceleration GET\|PUT；sync/enroll POST | UTC 隧道：状态、配对意图、加速开关、同步、客户端注册（CSR/安装） | `utc_api.go:105-111` |
| `/api/v1/utc/relay/{status,toggle,config}` | status GET；toggle/config 写侧 | UTC 中继开关与配置 | `utc_relay_api.go:42-44` |
| `/api/v1/acceleration{,/status,/domains,/apply,/install,/blocked,/domains/refresh}` | status/domains GET；其余写侧互斥闸 | PC 加速：状态、域名基线、应用/安装/拉黑/刷新 | `acceleration_api.go:19-25` |
| `/api/v1/daemon/quit` | POST | 退出 mynetd 自身 | `server.go:152`、`daemon_quit.go:12` |
| `/api/v1/relay?path=` | ANY | 见 §2 的 relay 语义：后端状态码 + 后端响应体**原样回写、不套本机信封**；凭据由 mynetd 注入 | `relay.go:28-97` |
| `/gui/`（含 `/gui/api/v1/*`、`/gui/ai-stream/*`） | GET | 托管 mynet_gui 产物（找不到 `dist/spa` → 404 提示设 `MYNET_GUI_DIR`）；其中 **`/gui/api/*` 与 `/gui/ai-stream/*` 在 mynetd 内部改写成 relay**（`q.Set("path", p)` 后调 `handleRelay`）⇒ GUI 的「平台态」是这条，会话由 mynetd 注入 | `gui.go:27-34` |
| `/ui/` | GET | 内嵌 WebUI 静态资源；**未 embed 时这条根本不注册** | `server.go:155` |

### `POST /api/v1/config/connect`（2026-10-09）

普通本机接入入口，无需传驱动或密钥。执行器激活态必须是 online、含设备 ID，且驱动为 GNB 或 WireGuard；缺失返回 400，禁止默认猜 GNB。

依序经 Ops 执行：检查/保留本机密钥 → 同步公钥并启用设备 → 下载配置 → 生成运行配置 → 启动指定驱动 → 应用系统路由。具体能力由执行器实现，localapi 不解析驱动配置或操作 OS。

响应包含 `success`、`stage`、`message`、`steps:[{id,name,state}]`、`retryable`。失败停止后续步骤；启动或路由失败会调用执行器停止未完成的隧道，并将清理结果列入 steps。成功仅表示启动序列已完成，实际网络状态以 `/api/v1/node-status` 为准。响应不回显密钥。契约取证见 `connect_api.go:10-121`。

配置身份/模式/密钥/应用/接入及会改变上下文的 command 操作共享本机互斥闸门；忙碌返回 HTTP 409、`code:operation_in_progress`、`Retry-After:2`。状态等只读 command 仍允许并行。`config/{tenants,identity,runtime,cloud}` 与 `plugins` 明确 GET only。

`POST /api/v1/config/prepare` 保留为只准备密钥、同步公钥并下载配置的兼容入口；完整普通接入使用 connect，避免浏览器分段请求期间切换设备。会话失效在 connect 返回 HTTP 401、`code:need_login`、`need_login:true`，并保留实际已完成步骤。

### `GET /api/v1/status` 的真实响应（旧文档的示例是假的）

```json
{ "success": true,
  "data": { "daemon": "mynetd", "listen": "127.0.0.1:8096", "role": "transport-only",
            "gateway": { "connected": true, "gateway": "gw.mynet.club" } } }
```

节点能不能用要看 `/api/v1/node-status`；gnb 进程/隧道/路由/peers 的明细都在那里。

---

## 4. 热重启语义（现状：走命令面，不是 HTTP 端点）

```
1. 同步 node.conf：ctl-block / pid-file / daemon off / proxy on|off
2. gnb_ctl -b <confDir>/gnb.map -w core.flag=2
3. 失败且非 Windows → kill -HUP <pid>
4. 仍失败 → 冷 stop + start
5. 成功后：重放 OS 路由；若 proxy 需要则重放系统策略层
```

⚠️ 旧接口稿在这里写的响应
`{ "ok": true, "data": { "reload": "hot"|"cold"|"cold_start", "method": "gnb_ctl", "pid": 1234 } }`
**从未存在过**（`grep` 无 `cold_start`、无 `reload` 字段）。现状是两条入口，都不返回这个形状：

- 后端心跳命令 `service.reload`（`mynetd/commands/commands.go` 的 `OpServiceReload`）
  ⇒ 走 §5 那条链，结果经 `POST /api/v1/command-result` 回灌
- 本机主动：`POST /api/v1/command {"argv":["service","reload",…]}` ⇒ `data` 是 `{argv,stdout,stderr,bin}` **文本**

> ⚠️ 步骤 1-3 是 **gnb 特有**。按 `driver-abstraction.md`，本逻辑应落在
> `VPNDriver.Reload()` 内，本机 API 只表达「重载」意图，不暴露 gnb 机制。
> 驱动侧的能力位现在叫 `HotReload`（`shared/domain/vpn_lifecycle_driver.go:10`）。

---

## 5. 管理端命令（mynet_api → mynetd）

心跳响应中的 `commands[]`，action 带 **`mynet.` 前缀**下发，`OpFromBackCommand` 严格剥前缀翻译
（裸 op 一律拒——这是系统边界；不识别的命令必须按**错误**上报而不是「无事发生」，
`backmap.go:30-37`）。Op 全集（`mynetd/commands/commands.go:46-70` + `plugin.proxy.*`）：

| Op | mynetd 处理 |
|----|-------------|
| `gnb.refresh.route` / `wg.refresh.route` | `mynet refresh-routes --auto`（wg 带 `--vpn-type wireguard`）；callback |
| `gnb.refresh.address` / `wg.refresh.address` | `mynet refresh-address --auto`；callback |
| `route.refresh` / `route.update` | 重写 route/keys + reload / `mynet apply`（L6 写入）；callback |
| `node.refresh` / `node.update` | 节点配置刷新 / 更新（config sync 落地链）；callback |
| `detector` / `metrics` | 探测 / 指标；callback |
| `service.start` / `service.stop` / `service.reload` | 启停 / §4 reload；callback |
| `utc.coordinate` | UTC 配对协调（受限：只收 action/scope/pair/plan 内容，装机路径与信任根由执行器解析）；callback |
| `plugin.proxy.start/stop/restart/status` | 翻译成 `mynet plugin proxy …`（旧 `plugin.proxy.reload` 属已下架 mynet_proxy 域，仍拒）；callback |

历史别名（`backmap.go:22-27`，兼容后端已入库/已排队的旧命令）：`start`→`service.start`、
`stop`→`service.stop`、`restart`/`service.restart`→`service.reload`。
⚠️ 旧表列的 `config.refresh`、`gnb.reload`、`gnb.start`、`gnb.stop`、`client.update`
**不存在**（全仓 0 命中）——升级交 `upgrade/*` 端点（§3），不要在命令面找。

callback：`PATCH .../commands/{id}/result`（以后端为准）。

---

## 6. 非目标

- 不做 uhttpd / nginx 反代（OpenWrt 走 LuCI 同源 ubus）
- 不在客户端注入 gnb 全量路由；出口=指定下一跳（等同 route.conf）
- 不交付 TUI
- 壳（ui / LuCI）不直接访问 `back` / `ctl`

---

## 7. 待定（实现前确认）

1. ~~HTTP 端口默认值与 local token 落盘路径~~ → **已临时定**：为避免阻塞实现，取了明确
   默认值并全部允许配置覆盖（`mynetd.json` 的 `local_api.listen` = `127.0.0.1:8096`、
   `local_api.token_file` = `<MYNET_HOME>/var/run/local-api.token`）。打包侧有约定后
   **改配置即可，不必改代码**
2. ubus 方法名大小写统一（OpenWrt 惯用 `mynet.service.reload`）——**仍待定**：
   ubus 传输尚未实现，等 OpenWrt 侧接入时一并定
3. WebUI 静态资源由 mynetd embed，还是桌面 embed、OpenWrt 走 LuCI 壳——**仍待定**：
   属壳的交付形态，不影响能力面本身（§6 已明确不做反代）
