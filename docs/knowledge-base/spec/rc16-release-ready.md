# MyNet v0.5.0-rc.16 Beta 发布候选准备记录

> 日期：2026-12-18  
> 分支：`codex/openwrt-release-matrix`  
> 编译机：`root@192.168.100.20:/opt/mynet-club/`  
> 候选目录：`/opt/mynet-club/artifacts/v2-beta/0.5.0-rc.16/`  
> 签名密钥：`key_id=7785d077`（有效期 `2026-12-18T12:00:00Z` ~ `2027-01-17T12:00:00Z`）

## 1. 候选产物与摘要

- `release-stage.json` SHA256：`2aaa1f1b32a8e8c7cbdf7decf783e066a6dc980bd24c6b9ac624d97520d8e698`
- `SHA256SUMS`（389 个文件）SHA256：`5d31f5efd3dcdf793938e193f3ed6f53bb353303700b3adda57f0cab89030646`
- 离线验签结果（`package-release-v2.py verify-stage`）：`OK: verified 8 indexes, 56 packages, 15 bundles, 21 installers`（另含 10 个 `.bundle` 离线归档及 `.bundle.sig`）
- 产品索引序列号（单调递增，保留 `rc.15`/`rc.14` 历史候选）：
  - `mynet-agent`: 3，`mynet-updater`: 3，`gnb`: 3
  - `utc-client`: 2，`mynet-gui`: 2，`luci-app-mynet`: 2，`mynet-desktop`: 2，`mynet-tray`: 2
- Bundle 序列号：`mynet-cli` (`linux/amd64`) 为 `sequence=3`（高于 `rc.15` 的 `sequence=2`），其余 14 个 Bundle 为 `sequence=2`。

## 2. 平台发行矩阵摘要

- **Linux (`amd64`, `arm64`)**：`mynet-cli` / `mynet-lite`（`.tgz` + `.bundle`）与 `utc-client`（仅 `utcd` + `utc-edge`）全部生成并完成签名校验。
- **OpenWrt (`23.05`/`24.10` IPK、`25.12` APK × `amd64`/`arm64`)**：固定 6 组通用指令集（`x86_64` / `aarch64_generic`），每组提供原生包 + 独立 TGZ + 离线 `.bundle`，`optional_packages` 含 `luci-app-mynet` 与 `utc-client`。
- **macOS (`arm64`, `amd64`)**：`arm64` 具备 `mynet` + `mynet-lite` `.pkg`；`amd64` 具备 `mynet-lite` `.pkg` 及全部 V2 核心分包（含 `utc-client`、`mynet-tray`），但完整版 `mynet` Desktop Tauri `.pkg` 仍为 `BLOCKED`（100.20 缺少 `x86_64-apple-darwin` rustup 目标与 `.app` 产物）。
- **Windows (`amd64`, `arm64`)**：`amd64` 具备 `mynet` + `mynet-lite` `.exe` 及 `utc-client`（`utcd.exe` + `utc-edge.exe`）；`arm64` 保持 `DEFERRED`。

## 3. 隔离 CTL 发布演练发现与前置阻塞项

1. **已修复 P0（`mynet_ctl`）**：`app/Services/Manifest/ReleaseManifestService.php` 中 `$resolveGroup` 闭包漏捕获 `$doc['target']`，导致 `POST /api/v2/bundle-manifests` 触发 HTTP 500 `Undefined variable $doc`。已在本地修复并经隔离演练验证 `rc.15` 全量登记通过。**正式发布前必须先部署包含该修复的 `mynet_ctl`。**
2. **已修复 P0（`rc.16` Bundle 序列号）**：`0.5.0-rc.15` 中 `mynet-cli` (`linux/amd64`) 已占用 `sequence=2`，已将 `rc.16` 对应 bundle 调整为 `sequence=3` 并重建 `0.5.0-rc.16` 候选目录。
3. **待解决发布阻塞（`gnb` 的 `min_updater_version` 契约冲突）**：隔离 CTL 演练在 `POST /api/v2/bundle-manifests` 登记 `rc.16` 时返回 HTTP 422：
   `依赖无解：gnb 要求 min_updater_version>=1.0.0，但 recommended.mynet-updater 为 0.5.0-rc.16`。
   原因：复用自上一轮矩阵试编的 `gnb` 分包其 `install.min_updater_version` 为 `1.0.0`，高于 `mynet-updater` 的 `0.5.0-rc.16`。正式发布前需将受影响的 `gnb` 分包以 `min_updater_version=0.5.0-rc.1`（与 `rc.15` 一致）重新封包签名并重跑 `package-release-v2.py build` + 隔离 CTL 演练。

## 4. 验收与发布命令

```bash
# 1. 离线全量验签
python3 /opt/mynet-club/mynet_desktop/scripts/package-release-v2.py verify-stage \
  --stage /opt/mynet-club/artifacts/v2-beta/0.5.0-rc.16 \
  --pub /opt/secrets/mynet-release-signing/ed25519.pub

# 2. 校验 SHA256SUMS
(cd /opt/mynet-club/artifacts/v2-beta/0.5.0-rc.16 && sha256sum -c SHA256SUMS --quiet)

# 3. 解决 gnb min_updater_version 后执行隔离 CTL 演练
bash /tmp/run_task_e_full.sh

# 4. Codex 审核合并并部署 mynet_ctl 后，正式发布到线上 beta（本轮未执行）
python3 /opt/mynet-club/mynet_desktop/scripts/package-release-v2.py publish \
  --stage /opt/mynet-club/artifacts/v2-beta/0.5.0-rc.16 \
  --ctl <ONLINE_CTL_URL> \
  --pub /opt/secrets/mynet-release-signing/ed25519.pub
```
