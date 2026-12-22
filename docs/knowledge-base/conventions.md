# MyNet 统一规范

> 最后更新：2026-10-01（产品标识 / 代码风格对齐 9 仓现状）  
> SSOT: `mynet_ctl/app/Domain/Release/Services/ReleaseDomainService.php`  
> API: `https://ctl.mynet.club/d/conventions.json`

## 文件命名规范

```
{product}_{platform}_{arch}_{version}.{ext}
```

示例: `gnb_openwrt_mipsel-softfp_v1.6.0.a.tgz`

### 命名规则

| 规则 | 说明 |
|------|------|
| 扩展名 | 归档 `tgz`（windows 平台为 `zip`）；原生安装器 `exe`（Windows）/ `dmg`/`pkg`（macOS）/ `ipk`/`apk`（OpenWrt/LuCI）；解析白名单另含 `tar.gz` |
| soft-float 后缀 | 默认 hard-float 不加后缀，soft-float 加 `-softfp` |
| 版本号前缀 | 始终带小写 `v` 前缀（`v[0-9a-z.\-]+`），允许 `.` 和 `-` 分隔预发布标识 |
| 渠道 | `stable` / `beta` / `dev`（manifest 渠道枚举） |

### 版本号格式

```
v{major}.{minor}.{patch}[.{pre}]
```

允许: `v1.0.0`, `v1.6.0.a`, `v0.9.8.10`, `v1.0.0-beta.1`, `v0.5.0-rc.10`, `v0.1.0-dev.3`

## 产品标识

> 2026-12-15 更新：现行产品只认下表**上半**（SSOT：`mynet_ctl` `ReleaseDomainService::PRODUCTS`）；下半为历史 ID，仅在解析旧产物名时用。

### 现行

| ID | 名称 | 文件名前缀 | 形态 | 备注 |
|----|------|-----------|------|------|
| `mynet` | MyNet | **`mynet`** | 桌面完整版 | Tauri 桌面端 + mynetd 含 WebUI + gnb |
| `mynet-lite` | MyNet Lite | **`mynet-lite`** | 轻量 WebUI 版 | mynetd 含 WebUI + gnb；PC 附带 mynet_tray |
| `mynet-cli` | MyNet CLI | **`mynet-cli`** | 纯命令行版 | mynetd + mynet + gnb，无托盘 |
| `gnb` | GNB | `gnb` | P2P 组网核心 | C |
| `utc` | UTC | `utc` | UDP→TCP 隧道转换器 | C |
| `proxy` | MyNet Proxy | `proxy` | Mihomo 代理管理器 | 现役产品（不是已退役的 mynet_proxy CLI） |
| `luci` | MyNet LuCI | `luci` | OpenWrt LuCI 插件 | .ipk / .apk |

### 历史（已退役，解析旧文件名时用）

| ID | 名称 | 文件名前缀 | 承接者 |
|---|---|---|---|
| `mynet_agent` | MyNet Agent (Legacy) | `mynet_agent` | `mynet-cli`（旧 `mynet_agent_*` 件仍按 filename 精确下载） |
| `mynet_lite` | MyNet Lite (Legacy) | `mynet_lite` | `mynet-lite` |
| `mynet_desktop` | MyNet Desktop (Legacy) | `mynet_desktop` | `mynet` |
| `tui` | MyNet TUI | `tui` | `mynet-cli`（**不得指 client**；原 `mynet` 别名已收回给现役桌面完整版） |
| `client` | MyNet Client | `client` | `mynet-cli` |
| `lua` | MyNet Lua | `lua` | `luci`（新版 ucode 插件） |

### v2.1 分包逻辑标识与契约注册表（2026-12-18 PU01）

> 目标架构见 [`spec/package-upgrade-v2.1.md`](spec/package-upgrade-v2.1.md)，完整机器可读 Schema、版本比较规范与签名字节约定见 [`spec/package-contracts-v2.1.md`](spec/package-contracts-v2.1.md) 及 [`spec/schemas/package-contracts-v2.1.json`](spec/schemas/package-contracts-v2.1.json)。旧发布链路保持上述现行/历史表兼容不变。

- **逻辑包（8 个）**：`mynet-updater`、`mynet-desktop`、`mynet-tray`、`luci-app-mynet`、`mynet-agent`、`mynet-gui`、`gnb`、`utc-client`（`utc` → `utc-client`、`luci`/`lua` → `luci-app-mynet` 通过显式映射过渡，禁止据文件名推断产品）。
- **发行版（3 个）**：`mynet`、`mynet-lite`、`mynet-cli`。
- **可变数据资产（排除出软件对齐判据）**：`tips-kb`、`proxy-lists`。
- **版本比较规则**：统一采用 SemVer 2.0.0（去单个前导 `v`/`V`，忽略 `+` 构建元数据，预发布恒小于正式版，数字段数值比较如 `rc.9 < rc.10`）；历史异常版本 `v1.6.0.a` 映射为 `1.6.0-a`、`v0.9.8.10` 按 4 段数值比较；未知格式禁止自动替换。

## 平台与架构

### 平台
| ID | 标签 | 默认扩展名 |
|----|------|-----------|
| `linux` | Linux | `.tgz` |
| `openwrt` | OpenWrt | `.tgz` |
| `openwrt-sdk` | OpenWrt SDK | `.tgz` |
| `darwin` | macOS | `.tgz` |
| `windows` | Windows | `.zip` |
| `freebsd` | FreeBSD | `.tgz` |
| `openbsd` | OpenBSD | `.tgz` |

### 架构

| ID | 家族 | 位数 | GOARCH | GOARM | 说明 |
|----|------|------|--------|-------|------|
| `amd64` | x86 | 64 | amd64 | — | x86 64-bit |
| `i386` | x86 | 32 | 386 | — | x86 32-bit |
| `arm64` | arm | 64 | arm64 | — | ARM 64-bit (hard-float) |
| `arm64-softfp` | arm | 64 | arm64 | — | ARM 64-bit (soft-float) |
| `armv7` | arm | 32 | arm | 7 | ARMv7 (hard-float) |
| `armv7-hardfp` | arm | 32 | arm | 7 | ARMv7 (explicit hard-float, GNB) |
| `armv7-softfp` | arm | 32 | arm | 7 | ARMv7 (soft-float) |
| `armv6-softfp` | arm | 32 | arm | 6 | ARMv6 (soft-float, GNB) |
| `mips64` | mips | 64 | mips64 | — | MIPS 64-bit BE |
| `mips64el` | mips | 64 | mips64le | — | MIPS 64-bit LE |
| `mips` | mips | 32 | mips | — | MIPS 32-bit BE (hard-float) |
| `mips-softfp` | mips | 32 | mips | — | MIPS 32-bit BE (soft-float) |
| `mipsel` | mips | 32 | mipsle | — | MIPS 32-bit LE (hard-float) |
| `mipsel-softfp` | mips | 32 | mipsle | — | MIPS 32-bit LE (soft-float) |
| `mipsel-muslsf` | mips | 32 | mipsle | — | MIPS 32-bit LE (musl soft-float, GNB) |
| `mipsel-sf` | mips | 32 | mipsle | — | MIPS 32-bit LE (soft-float, GNB SDK) |
| `mips-sf` | mips | 32 | mips | — | MIPS 32-bit BE (soft-float, GNB SDK) |
| `riscv64` | riscv | 64 | riscv64 | — | RISC-V 64-bit |
| `all` | any | — | — | — | 架构无关（纯脚本/LuCI 壳包，opkg arch=all） |

> Go 的 `mipsle` 产物名在 ctl 侧叫 **`mipsel`**（agent 侧产物名必须用后者）；解析正则里 `openwrt-sdk` 排在 `openwrt` 之前。

### 平台×架构 有效组合

| 平台 | 支持的架构 |
|------|-----------|
| linux | amd64, arm64, armv7, armv7-hardfp, armv7-softfp, armv6-softfp, i386, mips, mips64, mipsel, mips64el, mips-softfp, mipsel-softfp, arm64-softfp, riscv64 |
| openwrt | 同 linux + mipsel-muslsf |
| darwin | amd64, arm64 |
| windows | amd64, arm64 |
| freebsd | amd64, arm64 |

### uname -m 映射

| uname -m | → arch |
|----------|--------|
| x86_64 | amd64 |
| amd64 | amd64 |
| i386 / i686 | i386 |
| aarch64 / arm64 | arm64 |
| armv7l | armv7 |
| mips / mipsel | mips / mipsel |
| mips64 / mips64el | mips64 / mips64el |
| riscv64 | riscv64 |

> **注意**：soft-float 变体无法通过 uname 区分，需要额外检测 FPU 或读取 OpenWrt 的 `DISTRIB_ARCH`。

### Node.js ↔ 平台映射
```javascript
// platform: process.platform → os
{ linux: 'linux', darwin: 'darwin', win32: 'windows' }
// arch: process.arch → arch  
{ x64: 'amd64', arm64: 'arm64', arm: 'arm', ia32: '386' }
// alias fallback: darwin ↔ macos, amd64 ↔ x86_64, arm64 ↔ aarch64
```

### Go ↔ 平台映射
```go
// GOOS → platform
{ "linux": "linux", "darwin": "darwin", "windows": "windows" }
// GOARCH → arch
{ "amd64": "amd64", "arm64": "arm64", "arm": "armv7", "386": "i386" }
```

## API 规范

### URL 模式
- **mynet_api**: `{host}/api/v2/{resource}`
- **mynet_ctl**: `/d/{path}` (分发) + `/api/v2/{resource}` (业务)
- **mynet_javis**: `{host}/api/v2/{resource}`

### 认证模式
| 场景 | Header | 说明 |
|------|--------|------|
| 用户 API | `Authorization: Bearer {token}` | Sanctum Token |
| 节点心跳 | `X-Node-Id` + `X-Timestamp` + `X-Node-Signature` | HMAC-SHA256 |
| CTL 管理 | `Authorization: Bearer {api_token}` | API Token |
| 文件分发 | 无 | `/d/` 路径无需认证 |

### 标准响应格式
```json
{
  "success": true,
  "data": { ... },
  "message": "optional message"
}
```

## GNB 配置文件格式

### node.conf（空格分隔 key value）
```
nodeid {16位数字}
listen {port}
ifname {tun_interface_name}
mtu 1450
multi-socket on
daemon off
```

### address.conf（| 分隔）
```
i|{nodeId}|{ip}|{port}
```

### route.conf（| 分隔）
```
{targetNodeId}|{subnet}/{mask}|{forwardNodeId}
```

## 客户端安装目录结构（home）

> `$MYNET_HOME` 为系统级唯一（**无用户级模式**）：unix=`/opt/mynet`、OpenWrt=`/etc/mynet`、
> Windows=`C:\ProgramData\MyNet`（`shared/utils/paths.go:527-538`）。路径 SSOT 详见 [`spec/paths.md`](spec/paths.md)。

```
<prefix>/bin/                          # /opt/mynet/bin（OpenWrt: /usr/sbin）
│   ├── mynet                          # 主程序入口（纯 CLI）
│   ├── mynetd                         # 守护进程（本机 API/WebUI、心跳、指令分派）
│   ├── mynet_gateway / mynet_tray     # 网关组件 / 托盘（按产品形态）
│   └── gnb / gnb_ctl / gnb_crypto / gnb_es   # GNB 四件套（D4-E 与 agent 同居 prefix）

<home>/
├── conf/                              # 应用层配置
│   ├── gateways.json                  # 网关地址
│   ├── config.json / zone.json / mynet.conf / credential.json
│   ├── local/                         # 运行缓存（tips_kb.json 等）
│   ├── online/<tenant>/profile.json   # 租户档案（与节点目录并存）
│   └── <form>/<nodeId>/               # 节点实体唯一存放位（form=local|online）
│       ├── node.conf / address.conf / route.conf
│       ├── ed25519/*.public
│       ├── security/{nodeId}.private / {nodeId}.public
│       ├── gnb.map / gnb.pid          # 随 gnb -c 落节点目录
│       └── wg.conf                    # WireGuard 驱动时
└── var/
    ├── run/                           # 运行投影 /var/run/mynet/<nodeId>
    └── logs/                          # mynet-{date}.log、mynetd-{date}.log
```

### 关键设计：两层配置

| 层级 | 路径 | 说明 |
|------|------|------|
| mynet 配置层 | `$MYNET_HOME/conf/` | 应用层配置：凭证、租户档案、网关、缓存 |
| 驱动层 | `$MYNET_HOME/conf/<form>/<nodeId>/` | GNB/WG 原生配置：node.conf、密钥（协议内布局不变） |

⚠️ 旧 `driver/gnb/{bin,conf}` 安装目录层已退役（2026-10-13 D4-E），旧树由 `mynet config migrate-layout` 收口；
旧 Node.js Client / `~/.mynet` 用户级口径已废弃。

## Logo / Favicon

所有站点统一使用 CTL 提供的图标：

| 资源 | URL |
|------|-----|
| favicon.ico | `https://ctl.mynet.club/favicon.ico` |
| icon.svg | `https://ctl.mynet.club/images/icon.svg` |
| icon.png | `https://ctl.mynet.club/images/icon.png` |
| logo.png | `https://ctl.mynet.club/images/logo.png` |

```html
<link rel="icon" href="https://ctl.mynet.club/favicon.ico" sizes="any">
<link rel="icon" href="https://ctl.mynet.club/images/icon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="https://ctl.mynet.club/images/icon.png">
```

## CTL 服务器分发目录结构

```
/data/app/mynet.club/download/
├── apps.json                          # 产品索引
├── arch_list.txt                      # 架构映射表
├── mynet-cli/                         # 纯命令行版（历史目录名 mynet_agent/ 仍可读）
│   ├── manifest.json
│   └── v…/
│       ├── checksums.txt
│       └── mynet-cli_{platform}_{arch}_{version}.tgz
├── gnb/
│   ├── manifest.json
│   └── v1.6.0.a/
│       └── gnb_{platform}_{arch}_{version}.tgz
└── tools/
    └── jq-linux-amd64
```

## 代码风格

### PHP (Laravel) — mynet_api / mynet_ctl
- PSR-12 + Laravel Pint
- DDD: `Domain/` (纯业务) → `Services/` (协调) → `Controllers/` (薄)
- Controller 不含业务逻辑
- 使用 `make:migration` 管理数据库

### JavaScript/TypeScript — mynet_gui / mynet_web
- ES2020+, `'use strict'`
- Vue 3 Composition API
- 状态管理: Pinia
- 构建: Vite / Quasar（gui）

### Go — mynet_agent（mynetd / mynet / gateway / updater）
- **mynetd 是纯通信层**，系统能力全在执行器（`AGENTS.md` §1.2）
- `make guard` 红线：结构约束（mynetd 不依赖系统能力、gateway 不鉴权等）
- Cobra CLI（`mynet` 子命令）

### C — mynet_gnb / mynet_utc
- C99 + POSIX
- GNU Make (平台专属 Makefile)
- 无外部依赖（纯 C stdlib + 内嵌 libs）
- **mynet_gnb/src/ 只读**；改动走 `mynet_gnb/packages/` 补丁包

### Lua — mynet_openwrt
- Lua 5.1 / LuCI v3 MVC
- OpenWrt 包格式 (.ipk)
- 目标态：只留壳（菜单/视图/静态资源/rpcd ACL），业务迁 mynetd


## 产物命名（E-8 SSOT）

产物前缀按产品 **`mynet_*` / `mynet-lite_*` / `mynet-cli_*`**（前缀即产品名；`mynet_agent_*` 是退役旧名，
仅历史件按 filename 精确下载）——不是 `agent_*`：

- `mynet_darwin_*` / `mynet_windows_*`（安装器 exe/pkg）· `mynet-lite_*` · `mynet-cli_{platform}_{arch}_{version}.{tgz|zip}`
- `luci_*.ipk` / `*.apk`（OpenWrt LuCI 壳）

文件名格式 `{product}_{platform}_{arch}_{version}.{ext}`（字段间固定 `_`）；与 `ReleaseDomainService` 一致。
⚠️ 守护红线 C3 的前缀判据需随产品命名同步（模板 `templates/.githooks/guard.sh` 仍锁旧前缀，见 CPI 台账）。

## GNB 版本管理规范（2026-12-23 用户裁定）

- **格式**：`<上游主>.<上游次>.<上游补丁>.<MyNet修订>`，例如作者基线 `1.6.9` 上的 MyNet 修订依次为 `1.6.9.1`、`1.6.9.2`、…、`1.6.9.10`；作者升级 `1.6.10` 后从 `1.6.10.1` 重新计数。
- **严禁占用作者下一版本号**，也**不改动 GNB 协议版本号**（维持 `1.6.0`）。
- **历史误命名 `1.6.10` 迁移**：Beta 渠道已发布的 11 个误命名 `1.6.10` 构建仅通过 `mynet_agent/mynet/upgrade/gnb_version_compat.go` 的精确 `build_id` 白名单等效为 `1.6.9.0` 参与升级比较，确保可平滑升级至 `1.6.9.1`，同时保证未来作者真正的 `1.6.10` 永不被降级。禁止覆盖既有签名产物、禁止复用旧 `build_id`、禁止全局放开降级。
