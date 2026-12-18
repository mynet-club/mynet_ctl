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

| 优先级 | `native_arch` | `bundle.target.abi` | `goarch` | 真实 SDK (`sdk_target`) | OpenWrt `target/subtarget` | 支持系列 | 典型设备 |
|---|---|---|---|---|---|---|---|
| **P0** | `x86_64` | *(空，兼容 RC.15)* | `amd64` | `x86-64` | `x86/64` | 23.05 / 24.10 / 25.12 | x86_64 软路由、VM |
| **P0** | `aarch64_generic` | `aarch64_generic` | `arm64` | `armsr-armv8` | `armsr/armv8` | 23.05 / 24.10 / 25.12 | ARM64 通用固件 |
| **P0** | `aarch64_cortex-a53` | `aarch64_cortex-a53` | `arm64` | `qualcommax-ipq60xx` | `qualcommax/ipq60xx` | 23.05 / 24.10 / 25.12 | IPQ60xx / IPQ807x / MT7981 / MT7986 / RK3328 |
| **P1** | `aarch64_cortex-a72` | `aarch64_cortex-a72` | `arm64` | `bcm27xx-bcm2711` | `bcm27xx/bcm2711` | 23.05 / 24.10 / 25.12 | RPi 4 / NanoPi R4S |
| **P1** | `aarch64_cortex-a76` | `aarch64_cortex-a76` | `arm64` | `bcm27xx-bcm2712` | `bcm27xx/bcm2712` | 24.10 / 25.12 | RPi 5 |
| **P1** | `arm_cortex-a7_neon-vfpv4` | `arm_cortex-a7_neon-vfpv4` | `armv7` | `ipq40xx-generic` | `ipq40xx/generic` | 23.05 / 24.10 / 25.12 | IPQ40xx / ARMv7 hardfp |
| **P1** | `mipsel_24kc` | `mipsel_24kc` | `mipsel` | `ramips-mt7621` | `ramips/mt7621` | 23.05 / 24.10 / 25.12 | MT7621 路由器 |
| **P1** | `mips_24kc` | `mips_24kc` | `mips` | `ath79-generic` | `ath79/generic` | 23.05 / 24.10 / 25.12 | ath79 路由器 |

---

## 3. 多架构与多变体索引及命名方案

复用既有 v2.1 契约字段 `target.abi`（正则 `^[a-z0-9][a-z0-9._-]{1,63}$`），不引入新 schema 版本：

1. **二进制分包复用（无重复上传）**：
   - `mynet-agent`、`mynet-updater`、`gnb` 的 v2 `.tgz` 分包按 `(sdk_series, goarch)` 编译一次，`target.abi` 置空（ABI 无关）。
   - Agent 侧 `MatchPackageTargetV2`、发布脚本 `package-release-v2.py`（`target_matches_bundle`）与 CTL 侧 `ReleaseManifestService::candidateTargetMatchesBundle` 统一语义：**当候选 `target.abi` 为空时可匹配同 `(os, arch, libc, sdk_series)` 下任意具体 `abi`；当候选显式声明 `abi` 时必须严格等值匹配**。
2. **Bundle 与安装器命名隔离（零覆盖、兼容 RC.15）**：
   - `openwrt/amd64` 保持 `target.abi` 为空，文件名仍为 `mynet-cli_openwrt_amd64_sdk-<series>_v<ver>.<ipk|apk|tgz>`，100% 兼容 RC.15。
   - 其余多变体架构（如 `arm64`）在 `bundle-manifest.json` 的 `target.abi` 填入 `native_arch`，安装器命名为：
     - 原生包：`mynet-cli_openwrt_arm64_sdk-24.10_aarch64_cortex-a53_v<ver>.ipk`
     - 独立 TGZ：`mynet-cli_openwrt_arm64_sdk-24.10_aarch64_cortex-a53_v<ver>.tgz`
   - CTL `/d/v2/bundles.json` 与首页下载器（`mynet_ctl/resources/views/pages/home.blade.php`）同时展示并校验 `target.abi`，下拉选项清晰区分 `OpenWrt 24.10 · aarch64_cortex-a53`、`OpenWrt 24.10 · aarch64_generic` 与 `OpenWrt 24.10 · x86_64`。

---

## 4. 第三方 OpenWrt 固件探测策略

`mynet_agent/mynet/upgrade/service.go` 实现确定性优先级探测（禁止将 `SNAPSHOT` 默认成 `24.10`、禁止按内核版本猜测、禁止硬编码 Kwrt/JDCloud/RE-SS-01）：

1. **显式覆盖**：环境变量 `MYNET_OPENWRT_SERIES`（合法 `major.minor` 时直接生效），供纯 `SNAPSHOT` 无版本 feed 的高级用户显式指定；`MYNET_OPENWRT_ABI` 同理。
2. **`/etc/openwrt_release`**：提取 `DISTRIB_RELEASE`（如 `24.10.8` → `24.10`），同时由 `HostOpenWrtABI()` 提取 `DISTRIB_ARCH`（如 `aarch64_cortex-a53`）。
3. **`/etc/os-release`**：若 `DISTRIB_RELEASE` 非数字（如 `SNAPSHOT`），回退读取 `VERSION_ID`。
4. **软件源配置**：若仍无数字系列，扫描 `/etc/opkg/distfeeds.conf` 与 `/etc/apk/repositories`、`/etc/apk/repositories.d/distfeeds.list` 中非注释行的 `/releases/<major>.<minor>(.<patch>)?/`：
   - 全部活动源指向**唯一**系列（例如均为 `24.10`）→ 返回 `24.10`；
   - 多源指向**冲突**系列（如混配 `23.05` 与 `24.10`）→ **失败关闭**，返回空串 `""`；
   - 无任何 `/releases/<major>.<minor>`（纯 snapshots）→ 返回空串 `""`，要求用户通过 `MYNET_OPENWRT_SERIES` 显式指定。

---

## 5. 原生包版本号与单调升级规则

- `mynet_openwrt/versions.mk` 定义 `MYNET_PKG_RELEASE_MIN:=1000`，`Makefile` 将默认 `PKG_RELEASE` 从 `1` 提升至 `$(MYNET_PKG_RELEASE_MIN)`。
- `mynet_openwrt/scripts/tools/package_sdk.sh` 与 `mynet_desktop/scripts/build-v2-openwrt-matrix.sh` 默认采用 UTC 时间单调整数 `date -u +%y%m%d%H`（8 位，如 `26121809`），并强制校验 `MYNET_PKG_RELEASE >= 1000`（否则拒绝构建）。
- 优势：
  - 严格大于历史旧包 `r420`（`0.5.0-r26121809 > 0.5.0-r420`、`2.2.0-r26121809 > 2.2.0-r420`），`opkg` 与 `apk` 均可直接升级，无需 `--force-downgrade`；
  - 完全独立于 Git 仓库拆分或浅克隆深度；
  - 8 位十进制整数在 2099 年前始终 `< 2^31-1`，安全适配 `opkg`/`apk` 32 位有符号整数解析。

---

## 6. ELF / `buildinfo` 损坏根因与构建校验门禁

- **根因**：OpenWrt SDK 打包阶段调用 `rstrip.sh` → `staging_dir/host/bin/sstrip -z`，裁掉 ELF 尾部的 section header table 与 `.shstrtab`（约 38 KB），导致 Go `debug/buildinfo.ReadFile` 报 `unrecognized file format`。
- **根治**：在 `mynet_openwrt/Makefile` 顶部增加 `RSTRIP:=:`，禁用 `sstrip`（Go 二进制已在编译期通过 `-ldflags "-s -w"` 去除符号表，无需 `sstrip`）。
- **构建门禁**：
  - `mynet_agent/scripts/package-v2.sh`：编译后立即对每个 Go 二进制执行 `go version -m` 与 `readelf -S`；
  - `mynet_openwrt/scripts/tools/package_sdk.sh`：打包前校验输入 `mynet`/`mynetd`/`mynet-updater`，打包后从产出的 `.ipk`/`.apk` 中提取 `usr/share/mynet/mynet-updater` 再次执行 `readelf -S` 与 `go version -m`，任何截断立即失败退出。

---

## 7. 构建机 `192.168.100.20` SDK 清单与构建/暂存命令

> 说明：由于当前代理环境安全策略禁止从本机直接发起 SSH 执行远程命令，代码/脚本/契约与离线单测已在本机完成并提交至 `codex/openwrt-release-matrix`，以下步骤在 `192.168.100.20` 上可直接顺序执行。

### 7.1 同步源码（单向 rsync，不覆盖远端 RC.15 产物）

```sh
for repo in mynet_agent mynet_openwrt mynet_desktop mynet_ctl; do
  rsync -az --delete \
    --exclude='.git' --exclude='node_modules' --exclude='target' --exclude='dist' --exclude='vendor' \
    "/Users/arthur/Devel/WorkSpaceAI/mynet-club/$repo/" \
    "root@192.168.100.20:/opt/mynet-club/.openwrt-matrix-work/$repo/"
done
```

### 7.2 在 `192.168.100.20` 核对 SDK 并安装缺失的 `qualcommax-ipq60xx` SDK（24.10.8）

```sh
# 1. 预览矩阵计划与本机 SDK 就绪状态
sh /opt/mynet-club/.openwrt-matrix-work/mynet_desktop/scripts/build-v2-openwrt-matrix.sh \
  --plan --version 0.5.0-rc.16 --priority P0

# 2. 若 /opt/openwrt-sdk/24.10.8/qualcommax-ipq60xx 尚未安装，下载官方 24.10.8 qualcommax/ipq60xx SDK 解压到该路径
#    并确认 /opt/openwrt-sdk/{23.05.6,24.10.8,25.12.6}/{x86-64,armsr-armv8,qualcommax-ipq60xx} 就绪
```

### 7.3 执行 P0 OpenWrt 矩阵构建与隔离暂存（推荐版本：`0.5.0-rc.16`）

```sh
sh /opt/mynet-club/.openwrt-matrix-work/mynet_desktop/scripts/build-v2-openwrt-matrix.sh \
  --version 0.5.0-rc.16 \
  --channel beta \
  --series "23.05 24.10 25.12" \
  --priority P0 \
  --skip-missing-sdk \
  --workspace /opt/mynet-club/.openwrt-matrix-work \
  --out /opt/mynet-club/.openwrt-matrix-work/out-rc16 \
  --key /path/to/ed25519-release.key
```

> 产物包含 `openwrt-matrix-fragment.json`、各 `(series, goarch)` 共享签名分包，以及各 `(series, native_arch)` 原生 `.ipk`/`.apk`（均已通过 `readelf -S`、`go version -m` 与单调 `PKG_RELEASE >= 1000` 门禁）。随后将 fragment 合并入 `package-release-v2.py build` 生成隔离 stage，并通过 `package-release-v2.py check-payload` 与本地 CTL 测试实例验证，**严禁覆盖 `/opt/mynet-club/artifacts/v2-beta/0.5.0-rc.15/`**。

---

## 8. 版本策略建议：推荐发布 `v0.5.0-rc.16`

建议将本轮改动作为 **`v0.5.0-rc.16`** 发布（而非向已发布的 `v0.5.0-rc.15` 增量追加），理由：

1. 本轮修改了 Agent 运行时探测逻辑（`HostOpenWrtSeries` / `HostOpenWrtABI` / `HostTargetV2`）、OpenWrt `Makefile`（`RSTRIP:=:` 与 `PKG_RELEASE` 下限）、CTL 校验与下载页，以及打包脚本；
2. 遵循 v2.1 不可变版本绑定原则（同版本同目标禁止静默替包），新 `v0.5.0-rc.16` 可与线上 `v0.5.0-rc.15` 清晰隔离，同时保持 `openwrt/amd64` 既有命名和升级路径完全平滑。

---

## 9. 真实设备 `192.168.20.1` 升级与回滚操作手册（待人工/Codex 审批后执行）

> 适用条件：`v0.5.0-rc.16` 在 `192.168.100.20` 构建并完成独立验签后，针对同类 `aarch64_cortex-a53` + `24.10` feed 的旧式平铺设备（如 `192.168.20.1`）。**操作前严禁删除 `/etc/mynet/conf/` 下的节点身份与配置。**

### 9.1 升级前备份

```sh
mkdir -p /root/mynet-backup-rc13
cp -a /etc/mynet /root/mynet-backup-rc13/etc-mynet
cp -a /usr/sbin/mynet /usr/sbin/mynetd /root/mynet-backup-rc13/ 2>/dev/null || true
opkg list-installed | grep -E 'mynet|gnb' > /root/mynet-backup-rc13/opkg-before.txt || true
```

### 9.2 升级步骤（原生 IPK 路线）

```sh
# 1. 清理旧的错误架构 opkg 记录（原 mynet-agent 为 aarch64_generic，opkg 已报 no valid architecture）
opkg remove --force-removal-of-dependent-packages mynet-agent 2>/dev/null || true

# 2. 离线验证并安装新构建的 aarch64_cortex-a53 原生包（PKG_RELEASE >= 1000，无需 --force-downgrade）
#    先安装 mynet-agent（内置 v2-packages 并将平铺安装迁移到 /usr/lib/mynet 分代目录）
opkg install /tmp/mynet-cli_openwrt_arm64_sdk-24.10_aarch64_cortex-a53_v0.5.0-rc.16.ipk
opkg install /tmp/luci-app-mynet_2.2.0-r<REL>_all.ipk

# 3. 如需继续跟踪 beta 通道，写入通道配置
mkdir -p /etc/mynet/conf
printf '{"channel":"beta"}\n' > /etc/mynet/conf/upgrade.json
```

### 9.3 升级后验收

```sh
# 1. 确认原生包架构与版本正常登记
opkg list-installed | grep -E 'mynet|luci-app-mynet'

# 2. 确认分代目录与软链生效
ls -la /usr/sbin/mynet /usr/sbin/mynetd /usr/lib/mynet/active /usr/lib/mynet/receipt.json

# 3. 确认服务与配置保留
/etc/init.d/mynetd status
mynet version
mynet update --check --channel beta --component all
```

### 9.4 回滚步骤

```sh
/etc/init.d/mynetd stop 2>/dev/null || true
opkg remove mynet-agent luci-app-mynet 2>/dev/null || true
rm -rf /usr/lib/mynet /usr/sbin/mynet /usr/sbin/mynetd
cp -a /root/mynet-backup-rc13/mynet /root/mynet-backup-rc13/mynetd /usr/sbin/
cp -a /root/mynet-backup-rc13/etc-mynet/. /etc/mynet/
/etc/init.d/mynetd start
```

---

## 10. 本地与构建机验证清单

- [x] `mynet_agent`: `go test ./mynet/upgrade ./cmd/mynet-pack`（含官方 OpenWrt、ImmortalWrt、第三方 SNAPSHOT + 24.10 feed、25.12 apk repos、多源冲突失败关闭、纯 SNAPSHOT 不默认 24.10、`MYNET_OPENWRT_SERIES` 覆盖、多 ARM64 ABI 共存与 RC.15 amd64 兼容）
- [x] `mynet_desktop`: `python3 scripts/test-package-release-v2.py`（含 `aarch64_cortex-a53` + `aarch64_generic` + `amd64` 同通道共存、共享 ABI 无关分包、独立安装器不碰撞）
- [x] `mynet_desktop`: `sh -n scripts/build-v2-openwrt-matrix.sh` 与 `sh scripts/build-v2-openwrt-matrix.sh --plan --all`
- [x] `mynet_openwrt`: `sh -n scripts/tools/package_sdk.sh`
- [ ] `192.168.100.20` 实机 SDK 编译、打包、ELF/buildinfo 复核与隔离暂存（受当前环境 SSH 安全限制待构建机执行）
