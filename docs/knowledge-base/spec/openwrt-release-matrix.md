# MyNet OpenWrt 发行矩阵、多架构共存与旧版本升级适配规范

> 关联规范：`package-upgrade-v2.1.md`、`package-upgrade-v2.1-plan.md`、`pu26-rc15-review.md`、`pu26-rc15-release-ready.md`、`mynet_desktop/scripts/package-release-v2.md`
> 矩阵单一事实源：`mynet_desktop/scripts/openwrt-matrix.json`
> 统一构建入口：`mynet_desktop/scripts/build-v2-openwrt-matrix.sh`

---

## 1. 现状问题与真实样本根因总结

以真实兼容性样本（JDCloud RE-SS-01，Kwrt `SNAPSHOT`，软件源 feed 指向 `24.10`，内核 `6.12.16`，`qualcommax/ipq60xx`，`goarch=arm64`，`opkg=aarch64_cortex-a53`，现装 `v0.5.0-rc.13.1` 平铺版 `mynet-agent 0.5.0-r420` + `luci-app-mynet 2.2.0-r420`）为基准，复盘发现 5 类通用平台问题（绝不为单一设备制作特供包）：

1. **发行矩阵仅覆盖 `amd64`**：RC.15 beta 索引中 OpenWrt 仅有 `amd64`（23.05/24.10/25.12），缺少 ARM64（`aarch64_cortex-a53` / `aarch64_generic` 等）与其他常见路由器架构。
2. **`opkg/apk` 原生架构与 Go 架构多对一冲突**：`goarch=arm64` 对应多个 OpenWrt 原生包架构（`aarch64_generic`、`aarch64_cortex-a53`、`aarch64_cortex-a72`、`aarch64_cortex-a76`），`opkg` 严格校验 `Architecture` 字段（`aarch64_generic` 在 `aarch64_cortex-a53` 设备上直接报 `no valid architecture, ignoring`）。原命名与下载页未区分 `target.abi`。
3. **第三方衍生固件 `SNAPSHOT` 系列识别失效**：Kwrt / 部分 ImmortalWrt / 定制固件将 `/etc/openwrt_release` 的 `DISTRIB_RELEASE` 设为 `SNAPSHOT`，原 `HostOpenWrtSeries()` 返回空串，导致 v2 目标匹配失败。
4. **原生包版本号倒退（`r155 < r420`）**：旧链路曾以 `mynet_agent` 提交数产出 `0.5.0-r420`，而 `package_sdk.sh` 回退为 `mynet_openwrt` 提交数（约 `r107`–`r155`），导致 `opkg/apk` 判定新包低于旧包。
5. **ELF `.shstrtab` 被 `sstrip -z` 截断导致 Go `buildinfo` 不可读**：OpenWrt SDK 的 `rstrip.sh` 默认对安装到 `$(1)/...` 的 ELF 执行 `sstrip -z`，截断文件尾约 38 KB 的 section header table / `.shstrtab`，导致 Go `debug/buildinfo.ReadFile` 报 `unrecognized file format`。旧版平铺 IPK 中 `/usr/sbin/mynetd` 直接受害；RC.15 中 `/usr/share/mynet/mynet-updater` 同样被 `rstrip.sh` 命中。

---

## 2. OpenWrt 统一发行矩阵设计

单一事实源位于 `mynet_desktop/scripts/openwrt-matrix.json`，严格区分以下维度：

- `sdk_series`：`23.05`（`23.05.6` / `opkg` / `.ipk`）、`24.10`（`24.10.8` / `opkg` / `.ipk`）、`25.12`（`25.12.6` / `apk` / `.apk`）
- `openwrt_target` / `sdk_target`：真实 OpenWrt SDK 目标目录（严禁通过改写 IPK `Control/Architecture` 伪造架构兼容）
- `goarch`：Go/v2 逻辑架构（`amd64` / `arm64` / `armv7` / `mipsel` / `mips`）
- `native_arch`（即 `target.abi`）：`opkg`/`apk` 实际校验的原生包架构
- `libc`：`musl`

| 优先级 | `native_arch` | `bundle.target.abi` | `goarch` | 真实 SDK (`sdk_target`) | OpenWrt `target/subtarget` | 支持系列 | 覆盖范围 |
|---|---|---|---|---|---|---|---|
| **P0** | `x86_64` | *(空)* | `amd64` | `x86-64` | `x86/64` | 23.05 / 24.10 / 25.12 | 所有 x86_64 软路由、VM |
| **P0** | `aarch64_generic` | *(空)* | `arm64` | `armsr-armv8` | `armsr/armv8` | 23.05 / 24.10 / 25.12 | 所有 ARM64 路由器（Cortex-A53/A55/A72/A76 等通用兼容，不按芯片厂商拆分 SDK） |

> 后续如需支持 32 位 ARM 路由器，按同样原则增加 1 套通用 `armv7` 目标即可，不按 SoC 厂商展开矩阵。

---

## 3. 通用指令集索引及命名方案

复用既有 v2.1 契约字段，默认采用**通用指令集（`target.abi` 留空）**，同时保留显式 `abi` 覆盖能力：

1. **二进制分包复用（无重复上传）**：
   - `mynet-agent`、`mynet-updater`、`gnb`、`utc-client` 的 v2 `.tgz` 分包按 `(sdk_series, goarch)` 编译一次，`target.abi` 置空（ABI 无关）。
   - Agent 侧 `HostTargetV2()` / `MatchPackageTargetV2`、发布脚本 `package-release-v2.py`（`target_matches_bundle`）与 CTL 侧 `ReleaseManifestService::candidateTargetMatchesBundle` 统一语义：**默认按 `(os=openwrt, arch=amd64|arm64, libc=musl, sdk_series=23.05|24.10|25.12)` 匹配，不按设备 `DISTRIB_ARCH` 强绑定；当显式传入 `MYNET_OPENWRT_ABI` 或候选声明 `abi` 时严格等值匹配**。
2. **Bundle 与安装器命名（固定 6 组，兼容 RC.15）**：
   - `openwrt/amd64` 与 `openwrt/arm64` 默认 `target.abi` 均留空，安装器统一命名为：
     - 原生包：`mynet-cli_openwrt_<amd64|arm64>_sdk-<23.05|24.10|25.12>_v<ver>.<ipk|apk>`
     - 独立 TGZ：`mynet-cli_openwrt_<amd64|arm64>_sdk-<23.05|24.10|25.12>_v<ver>.tgz`
   - `luci-app-mynet` 与 `utc-client` 以 `optional_packages` 形式挂入 OpenWrt bundle，不增加默认 IPK/APK 体积。

---

## 4. 第三方 OpenWrt 固件探测策略

`mynet_agent/mynet/upgrade/service.go` 实现确定性优先级探测（禁止将 `SNAPSHOT` 默认成 `24.10`、禁止按内核版本猜测、禁止硬编码 Kwrt/JDCloud/RE-SS-01）：

1. **显式覆盖**：环境变量 `MYNET_OPENWRT_SERIES`（合法 `major.minor` 时直接生效），供纯 `SNAPSHOT` 无版本 feed 的高级用户显式指定；`MYNET_OPENWRT_ABI` 同理。
2. **`/etc/openwrt_release`**：提取 `DISTRIB_RELEASE`（如 `24.10.8` → `24.10`）。
3. **`/etc/os-release`**：若 `DISTRIB_RELEASE` 非数字（如 `SNAPSHOT`），回退读取 `VERSION_ID`。
4. **软件源配置**：若仍无数字系列，扫描 `/etc/opkg/distfeeds.conf` 与 `/etc/apk/repositories`、`/etc/apk/repositories.d/distfeeds.list` 中非注释行的 `/releases/<major>.<minor>(.<patch>)?/`：
   - 全部活动源指向**唯一**系列（例如均为 `24.10`）→ 返回 `24.10`；
   - 多源指向**冲突**系列（如混配 `23.05` 与 `24.10`）→ **失败关闭**，返回空串 `""`；
   - 无任何 `/releases/<major>.<minor>`（纯 snapshots）→ 返回空串 `""`，要求用户通过 `MYNET_OPENWRT_SERIES` 显式指定。

---

## 5. 原生包版本号与单调升级规则

- `mynet_openwrt/versions.mk` 定义 `MYNET_PKG_RELEASE_MIN:=1000`，`Makefile` 将默认 `PKG_RELEASE` 从 `1` 提升至 `$(MYNET_PKG_RELEASE_MIN)`。
- `mynet_openwrt/scripts/tools/package_sdk.sh` 与 `mynet_desktop/scripts/build-v2-openwrt-matrix.sh` 支持显式传入 `--pkg-release` / `MYNET_PKG_RELEASE`（同一轮发行中全部 6 组 SDK 共享同一个值），默认采用 9 位 UTC 时间单调整数 `$(date -u +%y%m%d%H)$(($(date -u +%-M) / 10))`（10 分钟粒度，避免同小时多次正式发行碰撞），并强制校验 `>= 1000` 且 `< 2^31-1`。
- 优势：
  - 严格大于历史旧包 `r420`（如 `r26121811` 与 9 位新号均严格大于 `r420`），`opkg` 与 `apk` 均可直接升级，无需 `--force-downgrade`；
  - 完全独立于 Git 仓库拆分或浅克隆深度；
  - 8–9 位十进制整数在 2099 年前始终 `< 2^31-1`，安全适配 `opkg`/`apk` 32 位有符号整数解析。

---

## 6. ELF / `buildinfo` 损坏根因与构建校验门禁

- **根因**：OpenWrt SDK 打包阶段调用 `rstrip.sh` → `staging_dir/host/bin/sstrip -z`，裁掉 ELF 尾部的 section header table 与 `.shstrtab`（约 38 KB），导致 Go `debug/buildinfo.ReadFile` 报 `unrecognized file format`。
- **根治**：在 `mynet_openwrt/Makefile` 顶部增加 `RSTRIP:=:`，禁用 `sstrip`（Go 二进制已在编译期通过 `-ldflags "-s -w"` 去除符号表，无需 `sstrip`）。
- **构建门禁**：
  - `mynet_agent/scripts/package-v2.sh`：编译后立即对每个 Go 二进制执行 `go version -m` 与 `readelf -S`，并对所有目标二进制执行 `file` 架构校验；
  - `mynet_openwrt/scripts/tools/package_sdk.sh`：打包前校验输入 `mynet`/`mynetd`/`mynet-updater`，打包后从产出的 `.ipk`/`.apk` 中提取 `usr/share/mynet/mynet-updater` 再次执行 `readelf -S` 与 `go version -m`，任何截断立即失败退出；
  - `mynet_desktop/scripts/package-release-v2.py`：`build` 结束前自动执行全量 `stage_entries()` 验签（覆盖所有 `.tgz`/`.zip`/`.ipk`/`.apk`/`.pkg`/`.exe`/`.bundle` 及 `.sig`），并提供独立 `verify-stage` 子命令，彻底拦截旧签名残留。

---

## 7. 构建机 `192.168.100.20` 6 组 SDK 清单与构建/暂存命令

唯一构建机 `root@192.168.100.20`（`/opt/mynet-club/`）已就绪全部 6 组通用 OpenWrt SDK：

- `/opt/openwrt-sdk/23.05.6/{x86-64,armsr-armv8}`
- `/opt/openwrt-sdk/24.10.8/{x86-64,armsr-armv8}`
- `/opt/openwrt-sdk/25.12.6/{x86-64,armsr-armv8}`

统一构建与验签命令：

```sh
# 1. 构建 6 组 OpenWrt 原生包与 18 个共享 V2 分包（统一 PKG_RELEASE）
sh /opt/mynet-club/mynet_desktop/scripts/build-v2-openwrt-matrix.sh \
  --version 0.5.0-rc.16 \
  --channel beta \
  --series "23.05 24.10 25.12" \
  --pkg-release 26121811 \
  --workspace /opt/mynet-club \
  --out /opt/mynet-club/artifacts/v2-beta/matrix-test-owrt \
  --key /opt/secrets/mynet-release-signing/ed25519.key

# 2. 候选暂存与全量验签（含 .sig 残留检查）
python3 /opt/mynet-club/mynet_desktop/scripts/package-release-v2.py build \
  --spec /opt/mynet-club/artifacts/v2-beta/rc16-work/rc16-spec.json \
  --out /opt/mynet-club/artifacts/v2-beta/0.5.0-rc.16 \
  --key /opt/secrets/mynet-release-signing/ed25519.key
python3 /opt/mynet-club/mynet_desktop/scripts/package-release-v2.py verify-stage \
  --stage /opt/mynet-club/artifacts/v2-beta/0.5.0-rc.16 \
  --pub /opt/secrets/mynet-release-signing/ed25519.pub
```

---

## 8. 版本策略：`v0.5.0-rc.16` 候选发布

本轮产物以 **`v0.5.0-rc.16`**（`beta` 通道）发布，严格保留 `0.5.0-rc.15` 线上产物与历史索引候选（`previous_indexes` 单调递增），不覆盖任何历史文件。

---

## 9. 真实设备 `192.168.20.1` 升级、迁移与回滚操作手册（待 Codex 审批后执行）

> 目标设备：JDCloud RE-SS-01（Kwrt SNAPSHOT / 24.10 feed / ARM64 `aarch64_cortex-a53` / 当前 `v0.5.0-rc.13.1` 旧式平铺安装：`mynet-agent 0.5.0-r420` + `luci-app-mynet 2.2.0-r420`）。
> **铁律**：严禁删除 `/etc/mynet/` 下的用户配置与节点密钥；严禁混用 `opkg` 与 `standalone-tgz` 两套所有权机制。

### 9.1 升级前备份（两条路线通用）

```sh
mkdir -p /root/mynet-backup-rc13
cp -a /etc/mynet /root/mynet-backup-rc13/etc-mynet
cp -a /usr/sbin/mynet /usr/sbin/mynetd /root/mynet-backup-rc13/ 2>/dev/null || true
opkg list-installed 2>&1 | grep -E 'mynet|gnb' > /root/mynet-backup-rc13/opkg-before.txt || true
```

### 9.2 路线 A：原生 IPK 升级（适合希望继续由 `opkg` 管理的场景）

**关键机制**：在 `aarch64_cortex-a53` 固件上直接只写单行 `arch aarch64_generic 5` 到 `/etc/opkg/*.conf` 会覆盖 opkg 编译内置的默认架构列表，导致 `libc` 等原生包被忽略；必须先输出当前完整 `opkg print-architecture`，再追加低优先级 `arch aarch64_generic 5`（优先级 `5 < 10`，不影响系统源优先选择原生 `aarch64_cortex-a53` 包，且删除 `/etc/opkg/mynet-arch.conf` 即可完整撤销）。

```sh
# 1. 持久、可撤销地登记通用 ARM64 架构（保留既有全部原生架构）
if ! opkg print-architecture | awk '$2 == "aarch64_generic" { found=1 } END { exit !found }'; then
  { opkg print-architecture; printf 'arch aarch64_generic 5\n'; } > /etc/opkg/mynet-arch.conf
fi
opkg print-architecture

# 2. 直接安装通用 ARM64 rc.16 原生包（无需 --add-arch、无需 --force-removal-of-dependent-packages、无需 --force-downgrade）
opkg install /tmp/mynet-cli_openwrt_arm64_sdk-24.10_v0.5.0-rc.16.ipk
opkg install /tmp/luci-app-mynet_2.2.0-r26121811_all.ipk
```

### 9.3 路线 B：独立 TGZ 安装（第三方/定制固件推荐路线，直接绕过 opkg 架构限制与旧版损坏 buildinfo）

```sh
# 1. 如原设备通过 opkg 装过旧平铺 mynet-agent，先记录并清理旧 opkg 登记（不删除 /etc/mynet）
#    若需保留 luci-app-mynet，先不卸载它；仅由独立 TGZ 接管 /usr/lib/mynet（owner=standalone-tgz）
mkdir -p /tmp/mynet-rc16-tgz
tar xzf /tmp/mynet-cli_openwrt_arm64_sdk-24.10_v0.5.0-rc.16.tgz -C /tmp/mynet-rc16-tgz

# 2. 执行安装脚本：
#    - 校验 bin/mynet-updater SHA256
#    - 以 owner=standalone-tgz 调用 native-apply 落盘 V2 分代目录（/usr/lib/mynet/current）
#    - 自动备份旧平铺 /usr/sbin/{mynet,mynetd} 到 /usr/lib/mynet/legacy-sbin-backup/ 并切换软链
#    - 保留 /etc/mynet/conf/gateways.json 与节点密钥，注册服务
sh /tmp/mynet-rc16-tgz/install.sh /usr/lib/mynet
```

> **通道说明**：不要盲目覆盖 `/etc/mynet/conf/upgrade.json`；若设备需要切到 `beta` 通道，先检查现有内容，或通过 `mynet update --check --channel beta --component all` 验证后再按需更新。

### 9.4 升级后验收

```sh
# 1. 路线 A 确认普通 opkg 命令零告警识别包
opkg list-installed | grep -E 'mynet|luci-app-mynet'

# 2. 确认 V2 分代目录、所有权回执与软链
ls -la /usr/sbin/mynet /usr/sbin/mynetd /usr/lib/mynet/active /usr/lib/mynet/current /usr/lib/mynet/receipt.json
cat /usr/lib/mynet/receipt.json

# 3. 确认服务、版本、配置保留与后续升级查询（不再依赖具体 Cortex 型号）
/etc/init.d/mynetd status
mynet version
mynet update --check --channel beta --component all
```

### 9.5 回滚步骤

```sh
/etc/init.d/mynetd stop 2>/dev/null || true
# 路线 A 回滚：卸载新包并可按需移除持久架构配置
opkg remove mynet-agent luci-app-mynet 2>/dev/null || true
rm -f /etc/opkg/mynet-arch.conf
# 路线 B / 通用恢复旧平铺二进制与配置
rm -rf /usr/lib/mynet /usr/sbin/mynet /usr/sbin/mynetd
cp -a /root/mynet-backup-rc13/mynet /root/mynet-backup-rc13/mynetd /usr/sbin/
cp -a /root/mynet-backup-rc13/etc-mynet/. /etc/mynet/
/etc/init.d/mynetd start
```

---

## 10. 本地与构建机验证清单

- [x] `mynet_agent`: `go test ./mynet/upgrade ./cmd/mynet-pack`（含官方 OpenWrt、ImmortalWrt、第三方 SNAPSHOT + 24.10 feed、25.12 apk repos、多源冲突失败关闭、纯 SNAPSHOT 不默认 24.10、`MYNET_OPENWRT_SERIES` 覆盖）
- [x] `mynet_desktop`: `python3 scripts/test-package-release-v2.py`（含 `verify-stage` 旧签名残留拦截、OpenWrt 独立 TGZ `install.sh` 断言、多平台共存）
- [x] `192.168.100.20` 6 组 OpenWrt SDK 实机编译、24 个原生包与 18 个共享 V2 分包验签、`readelf -S` / `go version -m` 复核
- [x] `192.168.100.20` 隔离 rootfs 验证路线 A（真实 24.10 SDK `opkg` + `/etc/opkg/mynet-arch.conf` + `r420 -> r26121811` 升级 + `/etc/mynet` 保留）
- [x] `192.168.100.20` 隔离 mount namespace 验证路线 B（真实独立 TGZ `install.sh` + 旧 `/usr/sbin` 平铺备份迁入 V2 分代目录 + `owner=standalone-tgz` 与 `opkg` 越权互斥拦截）
- [x] `192.168.100.20` 隔离 CTL 演练（`rc.14 -> rc.15 -> rc.16` 单调发布、幂等重推、`openwrt/arm64/24.10` 无 `abi` 查询、全部 15 组 bundle 与 8 个索引验签读回）
