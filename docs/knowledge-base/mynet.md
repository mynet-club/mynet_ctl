# MyNet 客户端与 GNB 驱动 — 技术参考文档

> 本文档服务于 mynet 所有项目，描述 GNB 驱动的目录结构/文件格式，以及 mynet 客户端（tui）的完整安装流程和运行机制。

---

## 1. GNB 驱动目录结构与文件格式

GNB 是 mynet 依赖的 P2P VPN 底层驱动。一个 GNB 节点的标准目录结构如下：

### 1.1 目录树

```
gnb_root/
├── bin/
│   ├── gnb               # GNB P2P VPN 主进程
│   ├── gnb_ctl            # GNB 控制工具
│   ├── gnb_crypto         # GNB 密钥生成工具
│   └── gnb_es             # GNB ES（Extra Service）进程
└── conf/
    └── {nodeId}/              # 每个节点一个目录，nodeId 为 16 位数字
        ├── node.conf          # 节点运行配置
        ├── address.conf       # 索引节点地址列表
        ├── route.conf         # 路由配置表
        ├── ed25519/           # Ed25519 公钥目录
        │   ├── {nodeId}.public      # 自身公钥
        │   ├── {peerNodeId}.public  # 对等节点公钥（多个）
        │   └── ...
        ├── security/          # 密钥目录
        │   ├── {nodeId}.private     # 自身私钥（128 个 hex 字符 = 64 字节，clamp(SHA512(seed))）
        │   └── {nodeId}.public      # 自身公钥（64 个 hex 字符 = 32 字节）
        ├── gnb.map            # 运行时生成的节点映射表
        └── gnb.pid            # 运行时 PID 文件
```

**启动命令**：`gnb -c gnb_root/conf/{nodeId}` （加 `-d` 可后台运行）

### 1.2 文件格式详解

#### node.conf — 节点运行配置（空格分隔 key value）

```ini
nodeid 3722810996882027
ifname gnb_tun_178
listen 9016
mtu 1450
multi-socket on
direct-forwarding on
unified-forwarding auto
standard-forwarding on
address-secure on
ipv4-only off
ipv6-only off
keepalive 25
forward on
daemon on
zip auto
zip-level -1
memory tiny
es-argv --upnp
```

注意：字段名用 kebab-case（如 `multi-socket`、`direct-forwarding`）。

#### address.conf — 索引节点地址列表（管道分隔）

```
# Format: i|0|ip|port
i|0|52.221.22.241|9016
i|0|idx.mynet.club|9016
i|0|2406:da18:9df:900:1855:beb3:ea22:4e81|9016
i|0|112.124.22.220|9016
i|0|2408:4005:36d:7e00:dbeb:cd16:ed95:3179|9016
```

- `i` = index service type
- `0` = reserved（总为 0）
- 支持 IPv4、IPv6、域名

#### route.conf — 路由配置表（管道分隔）

```
# Format: {nodeId}|{ipAddress}|{netmask}

# Node Self Routes
3722810996882027|10.182.236.178|255.255.255.0
3722810996882027|192.168.8.1|255.255.255.0

# User Node Routes
8283289760467957|10.182.236.182|255.255.255.0
8283289760467957|192.168.0.2|255.255.255.0
6802325343720556|10.182.236.179|255.255.255.0
```

一个节点可以有多条路由条目（VPN IP + 局域网 IP）。

#### ed25519/*.public — 公钥文件

每个文件包含一个 Ed25519 公钥的 hex 字符串（64 个 hex 字符 = 32 字节）：

```
e9ca457c243383bc68a6ab2635867986ec386e2f0faff5bc3394c78fc7f64bc3
```

#### security/{nodeId}.private — 私钥文件

GNB 非标准 Ed25519 私钥的 hex 字符串：`clamp(SHA512(seed))`，128 个 hex 字符 = 64 字节
（**不是** `seed‖pub` 布局，拿 stdlib 的 `seed‖pub` 去算会签错，见 AGENTS §4 坑表第 2 条）：

```
48973280e7ae2c6bfbb6103387f0566361f91a3528c57a3ad240334a3a6c9e60a49e4acf3d8dceaa0cb8fc49b494f9e1f3b6d39caf3c920a5194a819d83ce793
```

#### security/{nodeId}.public — 公钥文件

与 ed25519/ 下的公钥内容一致，64 个 hex 字符。

---

## 2. MyNet 客户端运行时目录结构

mynet 客户端以 `<prefix>/bin` 放二进制、`<home>/conf/<form>/<nodeId>/` 放节点实体（2026-10-13 D4-E 裁定：`driver/` 安装目录层退役，gnb 四件套与 agent 同居 prefix）。系统级 home 唯一：unix=`/opt/mynet`、OpenWrt=`/etc/mynet`、Windows=`C:\ProgramData\MyNet`（无用户级模式）。完整安装后目录结构如下（详见 [`spec/paths.md`](spec/paths.md)——路径 SSOT）：

```
<prefix>/bin/                            # /opt/mynet/bin（OpenWrt: /usr/sbin）
│   ├── mynet                            # 主程序（Go，纯 CLI，无 TUI）
│   ├── mynetd                           # 守护进程（本机 API/WebUI、心跳、指令分派）
│   ├── mynet_gateway                    # 网关侧组件（服务端部署）
│   ├── mynet_tray                       # 系统托盘（桌面平台可选）
│   └── gnb / gnb_ctl / gnb_crypto / gnb_es   # GNB 驱动四件套（D4-E 与 agent 同居）

<home>/                                  # /opt/mynet（OpenWrt: /etc/mynet）
├── conf/
│   ├── gateways.json                    # 网关地址（install 写入，WebUI 可改）
│   ├── config.json / zone.json / mynet.conf / credential.json
│   ├── local/                           # 本机缓存（tips_kb.json、proxy_domain_baseline 等）
│   ├── online/<tenant>/profile.json     # 租户档案（与节点目录并存）
│   └── <form>/<nodeId>/                 # 节点实体唯一存放位（form=local|online）
│       ├── node.conf / address.conf / route.conf   # GNB 原生配置（布局不变）
│       ├── ed25519/*.public
│       ├── security/{nodeId}.private / {nodeId}.public
│       ├── gnb.map / gnb.pid            # 随 gnb -c 落节点目录（gnb 自产 map，只读不搓）
│       └── wg.conf                      # WireGuard 驱动时的原生配置
└── var/
    ├── run/                             # 运行投影 /var/run/mynet/<nodeId>、local-api.token
    └── logs/                            # mynet-{date}.log、mynetd-{date}.log
```

⚠️ 旧布局 `home/driver/gnb/{bin,conf}` 只作查找回退，旧树由 `mynet config migrate-layout` 收口。

### 关键设计：两层配置

| 层级 | 路径 | 说明 |
|------|------|------|
| mynet 配置层 | `conf/` | 应用层配置：登录凭证、租户档案、网关、运行缓存 |
| 驱动层 | `conf/<form>/<nodeId>/` | GNB/WG 原生配置：node.conf、address.conf、route.conf、密钥（协议内布局不变） |

---

## 3. 安装流程

### 3.1 发布包格式

构建系统（Makefile + pack.sh）产出（文件名契约见 [`conventions.md`](conventions.md) 与 ctl 侧 `ReleaseFilenameTest`）：

| 格式 | 平台 |
|------|------|
| `mynet-cli_{platform}_{arch}_{version}.{tgz\|zip}` | 归档（windows=zip，其余 tgz；`mynet_agent_*` 是退役旧名，仅历史件） |
| `.pkg` | macOS 安装器（`mynet_desktop/macos/build-pkg.sh`） |
| `.exe` | Windows 安装器（NSIS，`mynet_desktop/nsis/`） |
| `.ipk` / `.apk` | OpenWrt（OpenWrt SDK 构建，`mynet_openwrt/`） |

Go 二进制 CGO_ENABLED=0 纯 Go，支持交叉编译。`.deb`/`.rpm` 不再产出。

### 3.2 安装步骤

```bash
# 1. 下载（从 CTL 或 GitHub Release）
wget https://ctl.mynet.club/api/v1/releases/{id}/download/mynet_linux_amd64_v1.4.0.tgz

# 2. 解压
tar xzf mynet_linux_amd64_v1.4.0.tgz && cd mynet/

# 3. 安装
./install.sh                     # 自动检测平台
./install.sh --prefix /opt/mynet # 指定目录
./install.sh --no-service        # 不安装系统服务
```

### 3.3 install.sh 做了什么（`mynet_desktop/cli/install.sh`）

1. **root 门禁**：非 root 直接退出（不支持用户级安装）
2. **安装目录决策**：prefix/home 默认 `/opt/mynet`（`--prefix`/`--home` 可改；home 解析链见 [`spec/lifecycle-contract.md`](spec/lifecycle-contract.md) §2.1）
3. **复制文件**：`bin/` 下 `mynet`、`mynetd`、gnb 四件套（gnb/gnb_ctl/gnb_crypto/gnb_es）+ `SOURCES.txt` → `<prefix>/bin/`（不拷 conf/scripts，无 mynet-updater）
4. **创建符号链接**：`/usr/local/bin/mynet` → 安装目录
5. **安装系统服务（委托 `mynet install`，薄壳原则）**：
   - Linux: systemd `mynetd.service` + `mynet_gnb.service`
   - macOS: launchd `club.mynet.mynetd.plist`（由 `mynet install` 写入，pkg 不自带 plist）
   - OpenWrt: init.d `mynetd` + `mynet`
   - `--no-service` 跳过服务装配

---

## 4. 客户端运行机制

### 4.1 技术栈

- **语言**：Go 1.22，CGO_ENABLED=0 纯 Go
- **形态**：**纯 CLI + WebUI，无 TUI**（旧 tview/tcell/cobra/gopsutil 依赖均已移除，`go.mod` 现仅 edwards25519 / websocket / redis / x-sys / systray / dbus）
- **GUI**：`mynet_gui`（Quasar SPA，由 mynetd `/gui/` 托管）；内嵌 WebUI 在 `mynetd/localapi/webui/`

### 4.2 入口

```
mynet <command>     → 执行 CLI 命令（唯一入口，cmd/mynet/main.go → mynet.Run）
mynet upgrade-apply → 自升级落盘专用入口
```

无参数只打印帮助；**不存在 TUI 双模式**（2026-10 前的旧口径）。

### 4.3 CLI 命令清单（现役，`mynet/` 下 `cmd_*.go` 逐一对位）

| 命令域 | 子命令 |
|------|------|
| 账号/接入 | `auth`（login/logout）、`setup`、`config`（含 `config_face` 密钥面）、`node`、`subject` |
| 配置/路由 | `apply`、`refresh`（refresh-config/refresh-routes/refresh-address）、`route_manage`、`route_exists`、`route_doctor`、`guest_route`、`firewall_doctor`、`firewall_sync`、`dns` |
| 运行/状态 | `status`、`node-status`、`monitor`、`metrics`、`detector`、`deviceinfo`、`check`、`nodes`、`platform` |
| 服务/安装 | `service`、`install`（分平台 `install_{systemd,launchd,win,openwrt,unsupported}`）、`uninstall`、`update`、`migrate_layout` |
| 能力扩展 | `plugin`、`proxy`、`share`、`remote_desktop`、`mcp`、`utc`（utc_authority / utc_coordinate） |
| 其他 | `gate`、`helpers`、`tree`、`driver` |

**通用 flags**：`--home` / `MYNET_HOME`、`--json`、`--debug`（逐命令为准）。

### 4.4 核心流程：登录 → 节点解析 → 配置同步 → 驱动启动

```
┌─────────────────────────────────────────────────────────────────────┐
│ 1. 登录（mynet auth login / 向导 /wizard/login）                     │
│    → POST …/api/v1/auth/login {email,password,device_name,           │
│      device_fingerprint}                                             │
│    ← {auth_token, refresh_token, user{…}, tenant_id}                 │
│    → 落 conf/credential.json (0600)；浏览器零持有 token              │
├─────────────────────────────────────────────────────────────────────┤
│ 2. 节点解析（mynet node / wizard/resolve-machine）                   │
│    → 老用户优先已有节点（180s 在线保护：在线不可重部署）；            │
│      纯新用户 wizard/auto-create 一键创建                            │
├─────────────────────────────────────────────────────────────────────┤
│ 3. 配置同步（mynet setup / refresh-config）                          │
│    → 服务端渲染 node.conf / address.conf / route.conf 纯文本          │
│    → 写入 conf/<form>/<nodeId>/（gnb 协议内布局不变）                 │
│    → 密钥经心跳同步 ed25519/*.public                                 │
├─────────────────────────────────────────────────────────────────────┤
│ 4. 驱动启动（mynet apply / service start；mynetd 只表达意图）        │
│    ① 预检查：配置存在、端口占用、驱动依赖                            │
│    ② 启动：gnb -c conf/<form>/<nodeId>（gnb.map/gnb.pid 落同目录）   │
│    ③ 应用系统路由；上报在线（心跳）                                  │
└─────────────────────────────────────────────────────────────────────┘
```

**关键设计**：node.conf 内容由**服务端渲染**，客户端不在本地拼装 GNB 配置，而是直接写入 API 返回的纯文本。

### 4.5 配置文件详解

#### conf/gateways.json — 网关地址（install 写入，WebUI 可改）

#### conf/config.json / zone.json / mynet.conf — 应用与运行时配置

`mynet.conf` 为 Shell KEY=VALUE 运行时快照（`mynet refresh-config` 从节点配置生成）。现行键包括
`VPN_INTERFACE` / `VPN_IP` / `VPN_TYPE` / `PLATFORM` / `MYNET_HOME` / `VPN_BINARY`（`<prefix>/bin/gnb`）/
`VPN_CONFIG`（`conf/<form>/<nodeId>`）/ `LOG_DIR` / `PID_FILE` 等——路径一律指 D4-E 布局，**不再有 driver/ 层**。

#### conf/credential.json — 守护进程凭证（0600）

```json
{
  "user_id": 3844197700300659,
  "user_email": "user@example.com",
  "token": "703|...",
  "refresh_token": "...",
  "machine_id": "27d90670-2e88-5bbd-9b21-25ddf2fb6106",
  "created_at": "2025-11-19T10:55:03Z",
  "expires_at": "2125-11-19T10:55:03Z"
}
```

`machine_id` 由设备稳定指纹算法生成（主机维度、跨用户稳定；复制到异机不被信任，见 rc6 验收件）。
**token 只落本机，不回浏览器、不进日志**。

#### 远程命令映射

旧 `conf/command.{platform}.json` 映射表**已退役**：服务端命令面收敛为 mynetd 内置 Op 表
（`mynetd/commands/commands.go`，见 [`spec/local-api.md`](spec/local-api.md) §5），
mynetd 只翻译成 `exec mynet <子命令>`，系统能力全在执行器。

---

## 5. 守护进程（mynetd）

mynetd 是独立二进制，常驻运行（launchd/systemd 拉起），负责本机 API/WebUI、心跳上报与指令分派。

### 5.1 运行模式

| 模式 | 命令 | 说明 |
|------|------|------|
| 常驻（默认） | `mynetd`（由 launchd/systemd 拉起） | 持续运行；本机 API 面 + **每 30 秒**心跳 |
| 单次 | `mynetd --once` | 执行一次心跳后退出（调试用；**无 `-d` 参数**） |

（`cmd/mynetd/main.go:39-42,745`）

### 5.2 心跳周期（30s）

```
1. 首拍收集系统指标（执行器 mynet metrics --json 首采；后续拍只发存活心跳，mynetd 不含 gopsutil）
2. 收集 VPN 接口状态（vpn_interfaces）+ 可选扩展监控（node_monitor）
3. 签名：X25519 DH shared + HMAC-SHA256（头 X-Node-Id / X-Timestamp / X-Node-Signature；无 gzip）
4. POST /api/v1/node/heartbeat → 服务端（旧 /monitor/heartbeat 2026-09-28 归档）
5. 命令不随心跳响应下发：GET /api/v1/node/commands 拉取 → 执行
   → PATCH /api/v1/node/commands/{id}/result 回写（结果截断 10KB，截断发生在后端）
```

（`cmd/mynetd/heartbeat.go:64-105`、`backclient.go:257,326,381`、`mynet/keys/node_face.go:17`）

### 5.3 公钥同步

密钥**随 `GET /api/v1/node/bundle`（BundleEnvelope）下发**，由 WriteConfig 落盘
`conf/<form>/<nodeId>/ed25519/{peer}.public`（64 hex）；`mynet refresh-routes` / `refresh-config`
**只渲染本地 bundle、不访问网络**，`mynet refresh-keys` 仅做本地投影与指纹核对。
（`mynet/cmd_refresh.go:27-29,463-472`、`backclient.go:400`）

---

## 6. 自更新机制（`mynet update` → `upgrade.InstallWith`）

**不存在独立的 mynet-updater 二进制**（全仓零引用）。现行流程：

```
1. 下载更新包（tgz/zip，产品前缀 mynet_/mynet-lite_/mynet-cli_）
2. Ed25519 发布验签（内嵌公钥 mynet/upgrade/pubkeys.go）+ sha256 必校验
3. 解包 → 备份旧件 <name>.bak
4. 成对原子替换 mynet + mynetd（两个二进制一起换，防版本错配）
5. 版本自检；失败回滚 .bak
6. mynetd 启动看门狗（upgrade_pending.json）：新版本起不来则自动回滚并拉黑该版本
```

下载/替换动作委托 mynet 执行器（B2：mynetd 不做系统能力）。
（`mynet/upgrade/install.go:22-31,235-268`、`upgrade/agent.go:52-70`、`cmd/mynetd/upgrade_loop.go:27-53`）

---

## 7. 与 CTL 的交互

mynet 客户端通过以下 CTL 端点获取软件和配置（CTL **只有 `/api/v2/` REST 与 `/d/` 分发两类**，无 /api/v1）：

| 请求 | CTL 端点 | 用途 |
|------|----------|------|
| 应用索引 | `GET ctl.mynet.club/d/apps.json` | 获取所有产品列表 |
| 版本清单 | `GET ctl.mynet.club/d/{product}/manifest.json` | 获取产品最新版本信息 |
| 二进制下载 | `GET ctl.mynet.club/d/{product}/{filename}`（或 REST `GET /api/v2/releases/{id}/download/{filename}`） | 下载安装包（tgz/zip/exe/dmg/pkg/ipk/apk） |
| 架构检测脚本 | `GET ctl.mynet.club/d/detect/openwrt.sh` | OpenWrt 硬件检测 |

基址硬编码 `https://ctl.mynet.club`，可用环境变量 `MYNET_APPS_INDEX` 覆盖
（无 `downloads.apps_index_url` 配置键，`mynet/cmd_gate.go:234-237`）。

---

## 8. 与 mynet_api 的交互

客户端通过以下 mynet_api 端点获取配置（Bearer token 认证，**`X-Tenant-ID` 头**，非 X-Zone-ID）：

| 请求 | mynet_api 端点 | 用途 |
|------|-----------------|------|
| 登录 | `POST /api/v1/auth/login` | 获取 auth_token + refresh_token |
| 登出 | `POST /api/v1/auth/logout` | 注销 |
| 刷新 Token | `POST /api/v1/auth/refresh-token` | 自动续期（公开端点） |
| 校验 | `GET /api/v1/auth/me` | 检查有效性（无 /auth/verify） |
| 租户列表 | `GET /api/v1/user/tenants/` | 获取用户的租户（原 /api/v1/zones） |
| 节点列表 | `GET /api/v1/nodes` | 获取租户下的节点 |
| 节点配置 | `GET /api/v1/nodes/{id}/config?render_conf=1` | 获取服务端渲染的 node.conf |
| 节点状态 | `GET /api/v1/nodes/{id}/status` | 查询节点状态（原 status-info） |
| 上报状态 | `PATCH /api/v1/nodes/{id}/status` | 上报 online/offline（原 PUT） |
| 心跳 | `POST /api/v1/node/heartbeat` | 守护进程心跳（HMAC-SHA256-DH 签名） |
| 配置包 | `GET /api/v1/node/bundle` | 密钥 + 配置随 BundleEnvelope 下发（原 monitor/router-keys 不再被 agent 调用） |
| 命令回写 | `PATCH /api/v1/node/commands/{id}/result` | 上报远程命令执行结果 |
