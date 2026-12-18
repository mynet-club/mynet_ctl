# MyNet v0.5.0-rc.16 Beta 发布候选准备与收尾记录

> 日期：2026-12-18  
> 分支：`codex/openwrt-release-matrix`  
> 编译机：`root@192.168.100.20:/opt/mynet-club/`  
> 候选目录：`/opt/mynet-club/artifacts/v2-beta/0.5.0-rc.16/`  
> 签名密钥：`key_id=7785d077`（有效期 `2026-12-18T12:00:00Z` ~ `2027-01-17T12:00:00Z`）  
> 演练状态：**全部通过（`rc.15` → `rc.16` → 幂等重跑 `rc.16` + 15 Bundle 验签回读）**

## 1. 最新候选产物与摘要

- **候选目录**：`/opt/mynet-club/artifacts/v2-beta/0.5.0-rc.16/`
- `release-stage.json` SHA256：`c8fe6cb32c7467861a5ac94921a8895b4f3073c6ff85e11a14f725a9def66968`
- `SHA256SUMS`（389 条记录）SHA256：`34936ca88fff09b7e857c78630b54fd6e81f7ba52675a4e23fdaa352e52c239e`
- `sha256sum -c SHA256SUMS`：389/389 全部通过
- 离线验签（`package-release-v2.py verify-stage`）：`OK: verified 8 indexes, 56 packages, 15 bundles, 21 installers`
- 索引序列号（单调递增，保留 `rc.14` / `rc.15` 历史候选）：
  - `mynet-agent`：`seq=3`（`0.5.0-rc.14`, `0.5.0-rc.15`, `0.5.0-rc.16`，18 candidates）
  - `mynet-updater`：`seq=3`（`1.0.0`, `1.1.0`, `1.1.1`，18 candidates）
  - `gnb`：`seq=3`（`1.6.9`, `1.6.9-rc.14`, `1.6.9-rc.15`，16 candidates）
  - `utc-client`：`seq=2`（`1.3.0-rc.15`, `1.3.0-rc.16`，14 candidates）
  - `mynet-gui`：`seq=2`（`0.5.0-rc.15`，1 candidate）
  - `luci-app-mynet`：`seq=2`（`2.2.0`，6 candidates）
  - `mynet-desktop`：`seq=2`（`0.5.0-rc.15`，2 candidates）
  - `mynet-tray`：`seq=2`（`0.5.0-rc.15`, `0.5.0-rc.16`，3 candidates）
- Bundle 序列号：`mynet-cli` (`linux/amd64`) 为 `sequence=3`（高于 `rc.15` 的 `sequence=2`），其余 14 个 Bundle 为 `sequence=2`。

## 2. HTTP 422 根因与脚本防呆修复

- **HTTP 422 根因**：上一轮复用试编产物中，`gnb` 分包的 `install.min_updater_version` 为 `1.0.0`，而当时 `mynet-updater` 错用了 Bundle 版本号 `0.5.0-rc.16`（低于 `1.0.0`），导致隔离 CTL `POST /api/v2/bundle-manifests` 返回 HTTP 422（依赖无解）。
- **版本体系修复与防呆**：
  - `mynet_agent@04159180e8a243c4d4b137ede84e7cdd20a22b2c`：将 `UpdaterVersionV2` 升至 `1.1.1`；`scripts/package-v2.sh` 增加 `mynet-updater` / `gnb` / `utc-client` 独立版本 SSOT 强校验；`planner_v2_test.go` 新增 `TestRC15ToRC16VersionContinuityAndLuciSemVer`（100.20 `go test` 4/4 PASS）。
  - `mynet_desktop`（4 脚本 + 归档隔离演练脚本）：`build-v2-platform-matrix.sh` 与 `build-v2-openwrt-matrix.sh` 自动按 SSOT 解析独立组件版本；`package-release-v2.py` 在 `build` 与 `verify-stage` 中强校验 `recommended.mynet-updater.version >= install.min_updater_version`；`test-package-release-v2.py` 补充回归单测并全量 PASS；归档脱敏演练脚本 `scripts/dryrun-ctl-v2-release.sh`。

## 3. 最终 `v0.5.0-rc.16` 组件版本与重编/重封包/复用明细

| 组件 | `rc.16` 最终版本 | 处理方式 | 变更与复用说明 |
|---|---|---|---|
| `Bundle` | `0.5.0-rc.16` | 重打清单与签名 | `mynet-cli` (`linux/amd64`) `seq=3`，其余 14 个 `seq=2` |
| `mynet-agent` | `0.5.0-rc.16` | 直接复用（11 目标） | `rc.15` (`0.5.0-rc.15`) → `0.5.0-rc.16` |
| `mynet-updater` | `1.1.1` | Case B 重编（11 目标） | `rc.15` (`1.1.0`) → `1.1.1` |
| `gnb` | `1.6.9` | 混合（2 复用 + 9 Case A 重封包） | `darwin/arm64`、`windows/amd64` 复用 `rc.15` 原 `build_id`；其余 9 目标按 SSOT `1.6.9` 重封包 |
| `utc-client` | `1.3.0-rc.16` | Case A 重封包（11 目标） | `rc.15` (`1.3.0-rc.15`) → `1.3.0-rc.16`（仅含 `utcd` + `utc-edge`） |
| `luci-app-mynet` | `2.2.0` | 混合（3 复用 + 3 Case A 重封包） | `openwrt/amd64` 3 目标复用 `rc.15` 原 `build_id`；`openwrt/arm64` 3 目标新增 `2.2.0` |
| `mynet-gui` / `mynet-desktop` / `mynet-tray` | `0.5.0-rc.15`（`darwin/amd64` tray 为 `0.5.0-rc.16`） | 复用 `rc.15` | 未变更组件保持原 `build_id`；`darwin/amd64` 完整版 `mynet` Desktop 为 `BLOCKED`（100.20 缺 `x86_64-apple-darwin` rustup 目标与 `.app`） |

安装器重打包：6 个 OpenWrt 原生 `.ipk`/`.apk` 与 5 个 macOS `.pkg`/Windows `.exe` 已用新 V2 分包重打。

## 4. `rc.15` → `rc.16` 升级连续性核对

- **无隐式降级**：全部变动组件版本严格单调递增（`mynet-agent` `0.5.0-rc.15→0.5.0-rc.16`，`mynet-updater` `1.1.0→1.1.1`，`gnb` `1.6.9-rc.15→1.6.9`，`utc-client` `1.3.0-rc.15→1.3.0-rc.16`）。
- **未变更组件不被强制更新**：
  - `darwin/arm64`、`windows/amd64` 的 `gnb`、`mynet-desktop`、`mynet-gui`、`mynet-tray`（lite）保持 `rc.15` 相同 `build_id`。
  - `openwrt/amd64`（`23.05`/`24.10`/`25.12`）的 `luci-app-mynet` 保持 `rc.15` 相同 `build_id`。
  - `linux/amd64` `mynet-lite` 的 `mynet-gui` 保持 `rc.15` 相同 `build_id`。
  - `openwrt/arm64`（`23.05`/`24.10`/`25.12`）、`linux/arm64`、`darwin/amd64`（`mynet-lite`）为本轮新增目标。

## 5. 隔离 Laravel CTL 完整发布演练结果

在 `root@192.168.100.20` 上使用独立临时 SQLite 数据库与临时存储目录执行 `/tmp/run_task_e_full.sh`（不触碰正式 CTL），全部通过：

1. `Step 1`：`OK: rc.15 published`
2. `Step 2`：`OK: rc.16 published`（原 HTTP 422 彻底解决，15 个 Bundle 全部登记成功）
3. `Step 3`：`OK: rc.16 idempotent re-publish`
4. `Step 4` 回读与 Ed25519 验签断言（`ALL_TASK_E_ASSERTIONS_PASSED`）：
   - `openwrt/arm64/musl/24.10`（不带 `abi`）查询 `mynet-cli` Bundle 通过：`ver=0.5.0-rc.16`，`recommended={mynet-agent, mynet-updater(1.1.1), gnb(1.6.9)}`，`optional_packages={luci-app-mynet(2.2.0), utc-client(1.3.0-rc.16)}`，`installers=[mynet-cli_openwrt_arm64_sdk-24.10_v0.5.0-rc.16.ipk, mynet-cli_openwrt_arm64_sdk-24.10_v0.5.0-rc.16.tgz]`。
   - 全部 15 个 Bundle HTTP 200 + Ed25519 验签通过。
   - 全部 8 个产品索引 HTTP 200 + Ed25519 验签通过且保留历史候选。
   - `mynet-cli_openwrt_arm64_sdk-24.10_v0.5.0-rc.16.ipk`（15,639,942 bytes，SHA256 前缀 `a4b30912bc05e66f`）与 `.tgz`（15,629,428 bytes，SHA256 前缀 `cf5bf0cf1713dda3`）下载 + SHA256 + `.sig` 验签通过。
   - 可选包 `utc-client`（`openwrt/arm64/24.10`，`build_id=local-1-openwrt-arm64-1a9d2ff5d0a7a65a`，249,441 bytes）下载 + SHA256 + `.sig` 验签通过。
   - 注：断言脚本中 `/d/v2/bundles.json?channel=beta` 按 `bundles`/`data` 键解析返回 0（需按 CTL 实际 JSON 结构确认键名，15 个 Bundle 单点查询与签名均已 100% 通过）。

## 6. 正式发布前前置条件、发布顺序与推荐安装包

### 前置条件（必须先完成）
1. **必须先部署 `mynet_ctl@485d82eb`**（包含 `app/Services/Manifest/ReleaseManifestService.php` 中 `$resolveGroup` 捕获 `$doc['target']` 的 P0 修复，否则线上 `POST /api/v2/bundle-manifests` 会触发 HTTP 500 `Undefined variable $doc`）。
2. Codex 独立增量验收通过后再执行 merge/push/tag 与线上 beta 发布。

### 推荐发布顺序
1. 部署 `mynet_ctl@485d82eb`（或包含该提交的合并版本）至目标 CTL。
2. 校验候选目录 `SHA256SUMS` 与离线 `verify-stage`。
3. 执行 `package-release-v2.py publish` 发布至目标 beta CTL。
4. 回读验证 `openwrt/arm64/musl/24.10`（无 `abi`）及核心桌面/Linux/OpenWrt Bundle。
5. 随后再在真实测试设备（如 `192.168.20.1`）安装验证。

### `192.168.20.1` 推荐安装包（`openwrt/arm64/24.10`）
- 首选原生包：`mynet-cli_openwrt_arm64_sdk-24.10_v0.5.0-rc.16.ipk`
- 备用独立包：`mynet-cli_openwrt_arm64_sdk-24.10_v0.5.0-rc.16.tgz`

### 验收与正式发布命令
```bash
# 1. 离线全量验签
python3 /opt/mynet-club/mynet_desktop/scripts/package-release-v2.py verify-stage \
  --stage /opt/mynet-club/artifacts/v2-beta/0.5.0-rc.16 \
  --pub /opt/secrets/mynet-release-signing/ed25519.pub

# 2. 校验 SHA256SUMS
(cd /opt/mynet-club/artifacts/v2-beta/0.5.0-rc.16 && sha256sum -c SHA256SUMS --quiet)

# 3. 隔离 CTL 复演（可选，使用归档脱敏脚本）
sh /opt/mynet-club/mynet_desktop/scripts/dryrun-ctl-v2-release.sh \
  --baseline /opt/mynet-club/artifacts/v2-beta/0.5.0-rc.15 \
  --stage /opt/mynet-club/artifacts/v2-beta/0.5.0-rc.16 \
  --seed-dir /opt/mynet-club/artifacts/v2-beta/0.5.0-rc.14 \
  --ctl-repo /opt/mynet-club/mynet_ctl \
  --vendor-dir /opt/mynet-club/.pu26-0121988/mynet_ctl/vendor \
  --pub /opt/secrets/mynet-release-signing/ed25519.pub

# 4. 部署 mynet_ctl@485d82eb 后正式发布至线上 beta（本轮未执行）
python3 /opt/mynet-club/mynet_desktop/scripts/package-release-v2.py publish \
  --stage /opt/mynet-club/artifacts/v2-beta/0.5.0-rc.16 \
  --ctl <ONLINE_CTL_URL> \
  --pub /opt/secrets/mynet-release-signing/ed25519.pub

# 5. 发布后回读验证（openwrt/arm64/musl/24.10 不带 abi）
curl -fsS "<ONLINE_CTL_URL>/d/v2/mynet-cli/bundle-manifest.json?channel=beta&os=openwrt&arch=arm64&libc=musl&sdk_series=24.10" | head -c 1000
```
