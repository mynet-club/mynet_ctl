# MyNet v0.5.0-rc.15 发布操作手册（v2.1 多平台 Beta）

- 状态：已发布至线上 beta，2026-12-18 15:05 北京时间回读通过
- 目标版本：`v0.5.0-rc.15`
- 发布通道：`beta`
- 签名密钥：`key_id=7785d077`（`/opt/secrets/mynet-release-signing/ed25519.{key,pub}`）
- 暂存目录（192.168.100.20）：`/opt/mynet-club/artifacts/v2-beta/0.5.0-rc.15/`
- 阶段清单摘要（`release-stage.json` SHA256）：`7cde335d5f504e841f706b9022aa05547c73f897cc0faa477d94b2e3ba56aab3`

---

## 实际上线与回读

[GitHub Actions 50244738124](https://github.com/mynet-club/mynet_desktop/actions/runs/50244738124) 在 mynet-build-01 成功完成。发布范围为 CTL v2 beta，未打发布标签，未触发旧版整包发行流程。[在线组合目录](https://ctl.mynet.club/d/v2/bundles.json)

| 仓库 | 发布时远端 main 提交 |
|---|---|
| mynet_agent | `509e51f169d085fbe4c36bd4c4d97770408cd13c` |
| mynet_ctl | `e5fd9a046ba5fb1bf69201eb18793e543442682e` |
| mynet_desktop | `1ca2112697059932f2912cdd5ca83ea5a67e3f2c` |
| mynet_gnb | `9dd71bccaceb539b1ea863cdfc3fdc99bdcd8b0c` |
| mynet_gui | `3702ea5223afedae628133484c933057b99f6f5b` |
| mynet_openwrt | `3a4c67713116c2c02edc6d1562eb3bdfd62002d2` |
| mynet_utc | `5bebfaeefbab387476098e9e80b77bd9ea58fe74` |

- 六仓快进合并，GNB 沿用原提交。表内为发布时源码基线。复用已有构建的身份以签名小包记录为准。CTL 先备份再定点更新两个 PHP 类和 web 路由，重建路由缓存。RC.14 清单部署前后摘要一致。
- OpenWrt 三个 SDK 的独立 TGZ 采用 /usr/lib/mynet 根目录。修复脚本按当前安装器字节重签，旧签名残留用例已从失败转为通过。上传重试复用同一份已签名目录。5 个离线包均验签并逐文件对照。隔离 CTL 连续发布回读两次通过。
- 首次线上预检遇到构建网络旧解析 HTTP 410，未上传。工作流仅在遇到该错误时对本次进程使用公开 DNS 结果并保留 TLS 校验。编译机系统 DNS 未改。
- 流水线上传回读 29 个新小包、12 个安装器。另从公开 latest 接口逐字节比对 8 份小包索引、9 份组合清单及 17 份签名。对相同目标发起的 17 个 stable 查询发布前后均为 404。Linux CLI 最新组合另从开发机回读验证。
- 清单于 2026-12-25 14:40 北京时间到期，届时需提前续发更高序号的签名快照。macOS pkg 外层和 Windows exe 原生签名限制见第十二节。

以下为开发交接和操作说明。

## 一、各仓库起始及最终 Commit ID

全部仓库均位于分支 `codex/neon-release-platforms`（本地已提交，未推送、未合并 `main`、未打 tag）。

| 仓库 | 起始 HEAD | 本轮代码最终 HEAD | 状态 |
|---|---|---|---|
| `mynet_agent` | `6377bc7624babeaa8f6362a3f0aeb8d188d82561` | `509e51f169d085fbe4c36bd4c4d97770408cd13c` | clean |
| `mynet_desktop` | `27a2c491b8f1ef76ab424cc863bb3dd65e643f61` | `ba61b7f3e88d38b5a14978f24e2662cad9fee229` | clean |
| `mynet_ctl` | `404b0a3b7618f7b43d8963b5e0479f795719b54a` | `c995b472f0394933a2f4f34a03e87f5fc5281a28`（代码提交；本手册文档提交位于其上） | clean |
| `mynet_openwrt` | `3a4c67713116c2c02edc6d1562eb3bdfd62002d2` | `3a4c67713116c2c02edc6d1562eb3bdfd62002d2`（无修改） | clean |
| `mynet_gui` | `3702ea5223afedae628133484c933057b99f6f5b` | `3702ea5223afedae628133484c933057b99f6f5b`（无修改） | clean |
| `mynet_gnb` | `9dd71bccaceb539b1ea863cdfc3fdc99bdcd8b0c` | `9dd71bccaceb539b1ea863cdfc3fdc99bdcd8b0c`（无修改） | clean |
| `mynet_utc` | `5bebfaeefbab387476098e9e80b77bd9ea58fe74` | `5bebfaeefbab387476098e9e80b77bd9ea58fe74`（无修改，未触碰 `.mcp.json`） | `?? .mcp.json` |

---

## 二、修改内容及原因

1. **`mynet_agent`（`509e51f1`）— P0-1 原生壳身份认证与路由约束**
   - `cmd/mynet-pack/main.go`、`cmd/mynet-pack/main_test.go`：新增 `-shell-source` 参数支持 `mynet-desktop`、`mynet-tray`、`luci-app-mynet`。校验真实构建产物（macOS `.app` Mach-O 与 `Info.plist` 版本、Windows PE 魔数、Go `mynet-tray` `GOOS/GOARCH`、OpenWrt `.ipk`/`.apk`），生成约 1 KB 仅含 `meta/shell-identity.json`（或 `meta/native-identity.json`）且 `upgrade_route="native_installer"` 的签名身份包；不重复打包 42–45 MB 原生安装器，也不携带可执行 `bin/`。
   - `mynet/upgrade/planner_v2.go`、`mynet/upgrade/planner_v2_test.go`：在组件热更排除条件中补齐 `mynet-tray` 与 `luci-app-mynet`，与 `mynet-desktop`、`mynet-updater` 一致强制走 `bundle` 原生升级路由，并补充 `TestPU12NativeShellsRouteToBundleOnly` 单测。

2. **`mynet_desktop`（`ba61b7f3`）— P0-2 多平台 Beta 发布统一**
   - `scripts/package-release-v2.py`：在完全兼容 RC.14 单 `bundle` 结构的基础上，扩展支持 `bundles` 数组、`product_sequences`、`previous_indexes` 历史保留与撤销合并、多安装器与 `generate_tgz`、`offline_bundle: false`（桌面 `.pkg`/`.exe` 不二次打包 `.bundle`）以及 `release-stage.json` 汇总；发布阶段一次性完成全部 8 个产品索引与 9 个目标组合基线的前置冲突检查、去重上传与逐项回读。
   - `scripts/test-package-release-v2.py`、`scripts/test-package-release-ctl.sh`：补充多平台共存、共享 `mynet-gui`、`product_sequences` 递增、幂等重发、旧版接口 404 及 `stable` 通道隔离校验。
   - `.github/workflows/package-beta.yml`、`.github/v2-beta-release.json`：支持多平台 `release-stage.json` 与 9 份组合清单 SHA256 校验，并兼容旧 `.github/linux-cli-beta.json`。

3. **`mynet_ctl`（`c995b472`）— 真实演练暴露的两个多平台缺口修复**
   - `app/Http/Controllers/Api/V1/PackageIndexController.php` & `routes/web.php`：修复 `/api/v2/package-artifacts` 硬编码落盘 `pkg.tgz` 及下载路由仅匹配 `pkg\.tgz(\.sig)?` 的问题，使 Windows `pkg.zip` / `pkg.zip.sig` 可正常上传与回读。
   - `app/Services/Manifest/ReleaseManifestService.php`：允许带 `target.sdk_series` 的 OpenWrt v2 安装器使用 `{edition}_{os}_{arch}_sdk-{sdk_series}_v{version}.{kind}` 命名，避免 23.05 / 24.10 同为 `.ipk`/`.tgz` 时文件名冲突。

---

## 三、实际支持的平台矩阵

| 产品（Edition） | 目标平台与架构 | 目标扩展属性 | 安装介质 | 离线 `.bundle` |
|---|---|---|---|---|
| `mynet` | macOS arm64 | `libc=darwin` | `pkg` | 否（直接分发原生 `.pkg`） |
| `mynet` | Windows amd64 | `libc=msvc` | `exe` | 否（直接分发原生 `.exe`） |
| `mynet-lite` | macOS arm64 | `libc=darwin` | `pkg` | 否（直接分发原生 `.pkg`） |
| `mynet-lite` | Windows amd64 | `libc=msvc` | `exe` | 否（直接分发原生 `.exe`） |
| `mynet-lite` | Linux amd64 | `libc=glibc` | `tgz` | 是 |
| `mynet-cli` | Linux amd64 | `libc=glibc` | `tgz` | 是 |
| `mynet-cli` | OpenWrt amd64 | `libc=musl, sdk_series=23.05` | `ipk` + `tgz`（含可选 `luci-app-mynet` r155） | 是 |
| `mynet-cli` | OpenWrt amd64 | `libc=musl, sdk_series=24.10` | `ipk` + `tgz`（含可选 `luci-app-mynet` r155） | 是 |
| `mynet-cli` | OpenWrt amd64 | `libc=musl, sdk_series=25.12` | `apk` + `tgz`（含可选 `luci-app-mynet` r155） | 是 |

注：OpenWrt 实验性 `r156` 未纳入本轮正式候选。

---

## 四、已复用的历史验收结果

以下项目由 Codex 上轮在 `pu26-rc15-review.md` 验收通过，本轮未改动其升级事务引擎及安装脚本，直接复用：

- Linux systemd 服务升级恢复、旧平铺安装迁移、升级中断与重启恢复、GNB TUN 与路由恢复
- Windows NSIS 安装、SCM、文件占用及回滚
- macOS pkg 安装、launchd、防降级及回滚
- OpenWrt 23.05 / 24.10 / 25.12 三版本原生升级（r155）、LuCI 更新不重启守护进程
- GUI 独立资源加载、UTC Windows/macOS 双二进制验证、UTC Linux 真实双向通信、Linux Lite 五组件安装
- CTL 暂停、撤销、恢复、历史快照等 31 项契约测试（本轮因修改 CTL 代码已对受影响的 24 项 336 断言补跑回归通过）

---

## 五、本轮新增测试及结果（全部在 192.168.100.20 执行）

| 测试项 | 执行命令 | 结果 |
|---|---|---|
| Agent 规划器原生壳路由单测 | `go test -v ./mynet/upgrade -run 'TestPU12\|TestPU11'` | PASS（3/3，含 `TestPU12NativeShellsRouteToBundleOnly`） |
| `mynet-pack` 原生身份包单测 | `go test -v ./cmd/mynet-pack` | PASS（3/3，含 `TestPackNativeDesktopAndLuCIIdentity`） |
| 多平台发布编排单测 | `python3 scripts/test-package-release-v2.py` | PASS（单/多平台共存、断点续传、篡改拒绝、幂等） |
| CTL 契约回归（修改影响面） | `php artisan test tests/Feature/ReleaseManifestContractTest.php tests/Feature/PackageIndexV2ContractTest.php` | PASS（24 passed, 336 assertions） |
| P0-4 隔离真实 Laravel CTL + SQLite 演练 | `PU09_PREVIOUS_STAGE=.../0.5.0-rc.14 sh scripts/test-package-release-ctl.sh .../0.5.0-rc.15 .../ed25519.pub ...` | PASS（Run 1 + Run 2 幂等全通；含 RC.14 基线载入、9 组合基线/8 小包索引/29 小包/12 安装器回读、旧版 404、`stable` 隔离） |

---

## 六、正式候选产物清单与签名状态

目录：`/opt/mynet-club/artifacts/v2-beta/0.5.0-rc.15/`

### 6.1 安装介质（`installers/`，均已附 `.sig` Ed25519 签名 `key_id=7785d077`）

| 文件 | 所属 Edition | 目标 | 大小 (B) | SHA256 | 平台签名状态 | 来源 |
|---|---|---|---|---|---|---|
| `mynet_darwin_arm64_v0.5.0-rc.15.pkg` | `mynet` | darwin/arm64 | 42,556,360 | `3608fdd66281c6e14b7ff06b5cfa82c9f194d70350f3335264f07717145e0202` | Ed25519 已签；外层无 Apple Installer 证书 | 复用 `.pu26-0121988` |
| `mynet_windows_amd64_v0.5.0-rc.15.exe` | `mynet` | windows/amd64 | 44,638,116 | `b712340fda832abfa11b3a82f9b7b89357360d103f536ea88917cb86b73b8240` | Ed25519 已签；无 Authenticode | 复用 `.pu26-0121988` |
| `mynet-lite_darwin_arm64_v0.5.0-rc.15.pkg` | `mynet-lite` | darwin/arm64 | 42,192,035 | `e75a0f12bfe0ad99f74d7d1bba733c9655ea28883f87346faa2c7a01d2b7e096` | Ed25519 已签；外层无 Apple Installer 证书 | 复用 `.pu26-0121988` |
| `mynet-lite_windows_amd64_v0.5.0-rc.15.exe` | `mynet-lite` | windows/amd64 | 45,475,192 | `3d69a64c8d72ecd818bd486f2d7ec6b43394ca9f39a12bca62f63a17c8e5a283` | Ed25519 已签；无 Authenticode | 复用 `.pu26-0121988` |
| `mynet-lite_linux_amd64_v0.5.0-rc.15.tgz` | `mynet-lite` | linux/amd64/glibc | 27,030,030 | `65feb8b169017f65df27fa6c253ea0ab6588a3712b790f616687cb36a36c5b87` | Ed25519 已签 | 本轮合成（含最新 `utc-client` `5bebfae`） |
| `mynet-cli_linux_amd64_v0.5.0-rc.15.tgz` | `mynet-cli` | linux/amd64/glibc | 18,686,278 | `0c49611eeac53d8dd8e8240a32b4c1726326c9cf4917e9aef20698e959629d17` | Ed25519 已签 | 本轮合成 |
| `mynet-cli_openwrt_amd64_sdk-23.05_v0.5.0-rc.15.ipk` | `mynet-cli` | openwrt/amd64/23.05 | 17,313,537 | `4de1e482ece9c65007757276b4e3560232960a4c70736c52b113b80a083f0d39` | Ed25519 已签 | 复用 r155 (`23.05.6/out`) |
| `mynet-cli_openwrt_amd64_sdk-23.05_v0.5.0-rc.15.tgz` | `mynet-cli` | openwrt/amd64/23.05 | 17,289,806 | `892ed9afc628e86629d9428614f6bf6487b0055e189fa03d7d4b63ae1350d7af` | Ed25519 已签 | 本轮合成（r155 小包） |
| `mynet-cli_openwrt_amd64_sdk-24.10_v0.5.0-rc.15.ipk` | `mynet-cli` | openwrt/amd64/24.10 | 17,313,235 | `516d837fe4486bfdd5518eedba657cc5744334026cde0945df0ef7572d76c6ed` | Ed25519 已签 | 复用 r155 (`24.10.8/out`) |
| `mynet-cli_openwrt_amd64_sdk-24.10_v0.5.0-rc.15.tgz` | `mynet-cli` | openwrt/amd64/24.10 | 17,289,393 | `7302207667bb929bca267f58013b2d126d4bba2ee354ad7dc3c30e13da42bdbd` | Ed25519 已签 | 本轮合成（r155 小包） |
| `mynet-cli_openwrt_amd64_sdk-25.12_v0.5.0-rc.15.apk` | `mynet-cli` | openwrt/amd64/25.12 | 17,306,049 | `5cb30fd1047eb15ae650b75133f96ee81a18807e16a5ecb44e9593816a6d5688` | Ed25519 已签 | 复用 r155 (`25.12.6/out`) |
| `mynet-cli_openwrt_amd64_sdk-25.12_v0.5.0-rc.15.tgz` | `mynet-cli` | openwrt/amd64/25.12 | 17,304,970 | `6f87829353fc9dedb69d7510f4aa8b303a52fe4680112aa24bf9637d459e2b53` | Ed25519 已签 | 本轮合成（r155 小包） |

### 6.2 签名小包候选（`packages/`，全部 Ed25519 已签 `key_id=7785d077`）

| 逻辑包 | 版本 | Build ID | 目标 | 源提交 | 大小 (B) | SHA256 |
|---|---|---|---|---|---|---|
| `mynet-agent` | `0.5.0-rc.15` | `local-1-darwin-arm64-c28337fa806fe8ec` | darwin/arm64/darwin | `6377bc7624ba` | 10,043,507 | `73cddd89986dfdef138e01ce9c69df31c7f963467e8709327324b2cdaaac49f4` |
| `mynet-agent` | `0.5.0-rc.15` | `local-1-windows-amd64-297fdf8f56bbeb53` | windows/amd64/msvc | `6377bc7624ba` | 10,947,755 | `c964206f08eb7f10577e78ead0ce4aa506acc898580e15af53bd7dfd1616a647` |
| `mynet-agent` | `0.5.0-rc.15` | `local-1-linux-amd64-f9cc156c4c121ba6` | linux/amd64/glibc | `6377bc7624ba` | 10,863,645 | `b44deeccb56fb9c50015c999e2c8c7eb9fc377c7bbd8ce760762015bfe134b68` |
| `mynet-agent` | `0.5.0-rc.15` | `local-1-openwrt-amd64-8c39e32e0243ed01` | openwrt/amd64/musl/23.05 | `305749591484` | 9,442,044 | `61ad23df25e90e61aa467570b5ec812d45963e57f26b298bb84872ca11c59fa8` |
| `mynet-agent` | `0.5.0-rc.15` | `local-1-openwrt-amd64-3e6d49bf0be1613b` | openwrt/amd64/musl/24.10 | `305749591484` | 9,442,041 | `c02fc1c4e550e37f851a9ec372f171a57b7d2d7139a6a5c8b02c885e348df8f1` |
| `mynet-agent` | `0.5.0-rc.15` | `local-1-openwrt-amd64-3823725ece82b0db` | openwrt/amd64/musl/25.12 | `305749591484` | 9,442,054 | `bae11b26920fc476faadf58413a0d26d07f55f001dd66776012fae3ca9a20e30` |
| `gnb` | `1.6.9` | `local-1-darwin-arm64-0320b48c327b5d61` | darwin/arm64/darwin | `9dd71bccaceb` | 363,063 | `7fed44d98c1970b677122652151d677711075adaa50a9b940b3447df372991c3` |
| `gnb` | `1.6.9` | `local-1-windows-amd64-9c12d464ff0b5073` | windows/amd64/msvc | `9dd71bccaceb` | 725,762 | `1c4687d2f759461f52565083686c3149331b76aa2cb7703b8cbfc9c5cd4a72bc` |
| `gnb` | `1.6.9-rc.15` | `local-1-linux-amd64-e65ca27088c229bf` | linux/amd64/glibc | `cd2e97748273` | 326,298 | `3c8cdfa5d51a357e7c31a7ca77212a1497556ca706b536fd2c06e1a97971ab7e` |
| `gnb` | `1.6.9-rc.15` | `local-1-openwrt-amd64-7a9d804b2706265c` | openwrt/amd64/musl/23.05 | `cd2e97748273` | 353,722 | `925e28c4bbecc1c7b871e4cb0ca3adc177f9f490fe685dfc5822b28dec03e877` |
| `gnb` | `1.6.9-rc.15` | `local-1-openwrt-amd64-546673faf70c0fac` | openwrt/amd64/musl/24.10 | `cd2e97748273` | 352,996 | `881808b685e075c524274f254add95cecd95009e6880d537f94926595acfa645` |
| `gnb` | `1.6.9-rc.15` | `local-1-openwrt-amd64-c066f7b0240cce89` | openwrt/amd64/musl/25.12 | `cd2e97748273` | 366,457 | `54dda0eecc84e75d2b24e7aff93cf1dc43191834dc4c2d18b7728673a8cb2b7f` |
| `mynet-updater` | `1.1.0` | `local-1-darwin-arm64-2045fce30014345a` | darwin/arm64/darwin | `6377bc7624ba` | 3,503,775 | `f128440dbd27aa5a72ae5fd22aa5c4386f3c5ed4dac9845f0d74fd852273d438` |
| `mynet-updater` | `1.1.0` | `local-1-windows-amd64-c2a8a58c62e0683f` | windows/amd64/msvc | `6377bc7624ba` | 3,878,175 | `284c745c2f96f59166185918bf04df22a89a32857a9ab33065b30a44a5ea82c9` |
| `mynet-updater` | `1.1.0` | `local-1-linux-amd64-e2dc5165f4c645cf` | linux/amd64/glibc | `6377bc7624ba` | 3,839,897 | `f5c547ec2334400f86ed45f86398ad15770f0a1a2b9cca0eedee3f25c579606b` |
| `mynet-updater` | `1.1.0` | `local-1-openwrt-amd64-5f3165248248df23` | openwrt/amd64/musl/23.05 | `305749591484` | 3,840,005 | `4aee6954025721a818d2f4c936d3b501c88558a3b09e00a350e5fdec11571891` |
| `mynet-updater` | `1.1.0` | `local-1-openwrt-amd64-c2f5104885bae600` | openwrt/amd64/musl/24.10 | `305749591484` | 3,840,001 | `c6fd4a1fa4caecf6b12e0e8ff9b2e19b3e4ea1c5f40d7fe336b42d3f49a7fbc7` |
| `mynet-updater` | `1.1.0` | `local-1-openwrt-amd64-9a19cd79fbfb2ba3` | openwrt/amd64/musl/25.12 | `305749591484` | 3,839,999 | `26e6d8638c31e367117d77fd23afcf63a193348d4ecbc329e10244ae18126730` |
| `mynet-gui` | `0.5.0-rc.15` | `local-1-linux-amd64-3e931077d95f6cc1` | any/all（跨平台共享） | `3702ea5223af` | 1,252,603 | `3be21b8cab002d5f4fe4adb992c8984cfd8a24136913dcdab4d67cde430b9f29` |
| `utc-client` | `1.3.0-rc.15` | `local-1-darwin-arm64-011ca87b26223684` | darwin/arm64/darwin | `5bebfaeefbab` | 5,102,621 | `8d6eb2a3d7765b73f96202970d6783a53efdd58b8f3b6e89e01cc1ca8a88bc7a` |
| `utc-client` | `1.3.0-rc.15` | `local-1-windows-amd64-96d36af76004a4e8` | windows/amd64/msvc | `5bebfaeefbab` | 5,008,085 | `95c6cc1f1ffcdedacd076ee8e83aeef1acb3720e14d356765ea7c308114f7dda` |
| `utc-client` | `1.3.0-rc.15` | `rc15-linux-amd64-utc-5bebfaee` | linux/amd64/glibc | `5bebfaeefbab` | 7,114,690 | `d3697666ae350efad01bcdc7edcd6d0a17bd112e529024cf5b2bdc5569c2f211` |
| `mynet-desktop` | `0.5.0-rc.15` | `rc15-darwin-arm64-desktop-27a2c491` | darwin/arm64/darwin | `27a2c491b8f1` | 739 | `d38ec73391546c0273dfc2ad52c7a8bc71daf8c11641e77d32b48c4b5d74c830` |
| `mynet-desktop` | `0.5.0-rc.15` | `rc15-windows-amd64-desktop-27a2c491` | windows/amd64/msvc | `27a2c491b8f1` | 1,153 | `d535d0d875cd35a1cd03bff307b60d79e0ecbd85def286643d84060dc7d40ddf` |
| `mynet-tray` | `0.5.0-rc.15` | `rc15-darwin-arm64-tray-27a2c491` | darwin/arm64/darwin | `27a2c491b8f1` | 723 | `47d108f800c3249240d2ce0870def564192defe95441f89041b88e67295ea7b5` |
| `mynet-tray` | `0.5.0-rc.15` | `rc15-windows-amd64-tray-27a2c491` | windows/amd64/msvc | `27a2c491b8f1` | 1,149 | `96f37d19aa8c4e7b37be5044e523d649dab906120ad44f0edfb2cf0269ed4264` |
| `luci-app-mynet` | `2.2.0` | `rc15-openwrt-23.05-luci-r155` | openwrt/amd64/musl/23.05 | `3a4c67713116` | 751 | `c978504cbfe4cf3390f58b5716d148abcdc0e6c3df857c51310d40035c3945db` |
| `luci-app-mynet` | `2.2.0` | `rc15-openwrt-24.10-luci-r155` | openwrt/amd64/musl/24.10 | `3a4c67713116` | 753 | `324b749818fe271f53b96984ac9376f343cc130f63fb83d37a9603fba58cb2ca` |
| `luci-app-mynet` | `2.2.0` | `rc15-openwrt-25.12-luci-r155` | openwrt/amd64/musl/25.12 | `3a4c67713116` | 747 | `fca390165d8168f0acbeeca61e3e2e6a2bbf065d9575c310925f6dc8be695053` |

---

## 七、组合清单及小包索引 Sequence

### 7.1 小包索引（`indexes/*.json`，均保留 RC.14 历史候选与撤销记录）

| 逻辑包 | Sequence | 候选总数 | Index SHA256 |
|---|---|---|---|
| `mynet-agent` | `2` | 7（含 RC.14 1 个 + RC.15 6 平台） | `262e6c68ab24dcfc2f27b2d3e42f08356810a6a32045548d963bc0c3955eaa5f` |
| `gnb` | `2` | 7（含 RC.14 1 个 + RC.15 6 平台） | `c3835e1bd2af59508c84673a5747dc4a8973d54725daf84d65f3cfb208989653` |
| `mynet-updater` | `2` | 7（含 RC.14 1 个 + RC.15 6 平台） | `d27c5fea2608ace4faf7dbd08b92c062be9e4e960796e64a38a563af73b0dcef` |
| `mynet-gui` | `1` | 1（`any/all` 跨平台共享） | `2006312199caad703c0d7ed43cbbf66da51bb1c1f8596810946a00615c161cea` |
| `utc-client` | `1` | 3（darwin/windows/linux） | `e9d5a6d68c01284e311d09dccb2f615831befa39901bbaf51a3f5af0ced5ae96` |
| `mynet-desktop` | `1` | 2（darwin/windows） | `d9772091f8fae664c9e752706d076567db0c1ba191aa006181c18fde9d8deac6` |
| `mynet-tray` | `1` | 2（darwin/windows） | `a6da0466539a26bc0a908602682ad9146e03bc8daf893adb04416d59c5291dc2` |
| `luci-app-mynet` | `1` | 3（OpenWrt 23.05/24.10/25.12） | `97edd01307898b338c9c3c6acf408e1c280f7851b63480cba7ea1d1cfacc1123` |

### 7.2 组合基线（`bundles/*/bundle-manifest.json`）

| Slug | Edition | Sequence | Manifest SHA256 |
|---|---|---|---|
| `mynet_darwin_arm64` | `mynet` | `1` | `82b55fd6048fbe2ab66ee7a2a90b828a83a40e009df4a4a1156d0b1a9e8bdf63` |
| `mynet_windows_amd64` | `mynet` | `1` | `5b004cd6033c1a08f18d3d1b3eded2a5ae9f701416f4c33605ade60a5869e551` |
| `mynet-lite_darwin_arm64` | `mynet-lite` | `1` | `0d7af525252dd9b1a27b67fa3b03b3f7f7ba57392ce5b51039af1304b2838ab8` |
| `mynet-lite_windows_amd64` | `mynet-lite` | `1` | `f0d32cfc8d04da2949d26ce89a812a489b025643720d4faf34bcb59be84eb7b8` |
| `mynet-lite_linux_amd64_glibc` | `mynet-lite` | `1` | `5724054f86b91f614b23846fe17914320a794eb62cbaa897591f06d75ef7dbd1` |
| `mynet-cli_linux_amd64_glibc` | `mynet-cli` | `2` | `69905ef2823cd9e3ab3057352fcce5f58b659132375ea2249ecab234f3314ffa` |
| `mynet-cli_openwrt_amd64_sdk-23.05` | `mynet-cli` | `1` | `83405007a1cd513c1951f99af180fa6ecca78abf9bcf26d67b8a56f500fbfbc8` |
| `mynet-cli_openwrt_amd64_sdk-24.10` | `mynet-cli` | `1` | `6dc974108691233f56978af0f0bae72b49aec55ce024eaf83fdb8e903d1a8586` |
| `mynet-cli_openwrt_amd64_sdk-25.12` | `mynet-cli` | `1` | `eccbfa6a300e0041376df78c6b306c118e3da226fae35e5f25a34625fafb00c5` |

---

## 八、合并、推送与上线顺序（严格按序）

1. **先推送并部署 `mynet_ctl`**（必须先于 RC.15 发布）：
   - 审查并推送 `mynet_ctl` 分支 `codex/neon-release-platforms`（含 `c995b472` 及本手册），合入 `main` 并部署线上 CTL 服务。
   - **原因**：线上 CTL 需包含 `pkg.zip` 下载路由/存储支持与 OpenWrt `sdk-{sdk_series}` 安装器命名支持，否则发布 Windows 小包和 OpenWrt 多 SDK 安装器会返回 404/422。
2. **推送 `mynet_agent` 与 `mynet_desktop`**（及其他无改动的已合入分支）：
   - 审查并推送 `mynet_agent`（`509e51f1`）和 `mynet_desktop`（`ba61b7f3`）。
   - 注意：`mynet_desktop` 推送 `.github/v2-beta-release.json` 到 `codex/neon-release-platforms` 或 `codex/release-v21` 时会自动触发 `package-beta.yml`；务必确认步骤 1（线上 CTL 部署）完成后再推送 `mynet_desktop`。

---

## 九、正式线上发布命令与 GitHub Actions 触发方式

### 方式 A：GitHub Actions（推荐）

在 `mynet_ctl` 部署完成后，于 `mynet_desktop` 仓库手动触发 `Publish validated multi-platform v2 beta`（`workflow_dispatch`），参数：

- `release_config`: `.github/v2-beta-release.json`

工作流将在自托管构建机（192.168.100.20）校验 `/opt/mynet-club/artifacts/v2-beta/0.5.0-rc.15/release-stage.json` 与 9 份组合清单 SHA256，随后调用 `publish-ctl-release.sh --package-v2` 完成发布与回读。

### 方式 B：在 192.168.100.20 手动执行发布

```sh
# 预先在当前 shell 注入 CTL_BASE_URL（线上 CTL 根地址）与 CTL_TOKEN（从安全凭据库读取，切勿写入历史或日志）
sh /opt/mynet-club/mynet_desktop/scripts/publish-ctl-release.sh \
  --package-v2 \
  --stage /opt/mynet-club/artifacts/v2-beta/0.5.0-rc.15 \
  --ctl "$CTL_BASE_URL" \
  --pub /opt/secrets/mynet-release-signing/ed25519.pub
```

---

## 十、发布后回读验证命令

```sh
# 1. 校验三档组合基线总目录
curl -fsS "$CTL_BASE_URL/d/v2/bundles.json" | python3 -m json.tool | head -n 40

# 2. 校验 8 个小包索引（beta 通道）及其签名
for pkg in mynet-agent gnb mynet-updater mynet-gui utc-client mynet-desktop mynet-tray luci-app-mynet; do
  curl -fsS "$CTL_BASE_URL/d/v2/$pkg/manifest.json?channel=beta" | sha256sum
  curl -fsS "$CTL_BASE_URL/d/v2/$pkg/manifest.json.sig?channel=beta" >/dev/null
done

# 3. 校验代表性跨平台组合基线（含 OpenWrt 多 SDK）
curl -fsS "$CTL_BASE_URL/d/v2/mynet/bundle-manifest.json?channel=beta&os=darwin&arch=arm64&libc=darwin" | sha256sum
curl -fsS "$CTL_BASE_URL/d/v2/mynet/bundle-manifest.json?channel=beta&os=windows&arch=amd64&libc=msvc" | sha256sum
curl -fsS "$CTL_BASE_URL/d/v2/mynet-cli/bundle-manifest.json?channel=beta&os=openwrt&arch=amd64&libc=musl&sdk_series=23.05" | sha256sum
curl -fsS "$CTL_BASE_URL/d/v2/mynet-cli/bundle-manifest.json?channel=beta&os=openwrt&arch=amd64&libc=musl&sdk_series=25.12" | sha256sum

# 4. 校验 stable 通道未被 beta 影响
curl -sS -o /dev/null -w '%{http_code}\n' "$CTL_BASE_URL/d/v2/mynet-desktop/manifest.json?channel=stable"
```

---

## 十一、异常停发与回退操作

v2.1 契约禁止序号回退与静默覆写，出现线上问题时按以下顺序处置：

1. **立即停发（熔断）**：
   - 在 CTL 数据库或管理端点将受影响 `bundle_manifests`（按 `edition/channel/target_key/sequence`）或 `package_candidates`（按 `package/build_id`）置为 `paused=1`。
   - 置 `paused=1` 后，客户端查询 `latest` 将停止获取该候选或组合基线，且不破坏既有序号链。
2. **正式撤销并发布新序号（如发现签名或产物缺陷）**：
   - 将有问题的产物 SHA256 加入 `revocations.artifacts`，递增对应产品索引及组合基线的 `sequence`（例如 `mynet-agent` 升至 `3`，`mynet-cli` linux 升至 `3`），使用 `package-release-v2.py build` 重新签名生成新 stage 并发布。
   - **严禁**直接删除磁盘文件或手动篡改已落盘 JSON/sig，否则 CTL 完整性保护会直接拒绝回退并阻断分发。

---

## 十二、仍存在的真实阻塞项与注意事项

1. **线上 `mynet_ctl` 前置部署依赖（强前置）**：必须先部署 `mynet_ctl` 提交 `c995b472` 后再执行 RC.15 正式发布，否则 Windows `pkg.zip` 与 OpenWrt `sdk-*` 安装器会被旧版 CTL 拒收。
2. **macOS `.pkg` 外层签名**：当前 `.pkg` 已附 MyNet Ed25519 签名（`key_id=7785d077`），但 100.20 开发签名环境缺少 Apple Developer ID Installer 证书（`platform_signature.type=none`），首次双击安装需用户通过 Gatekeeper 手动放行；正式 GA 前需补齐 Apple Installer 签名与公证。
3. **Windows Authenticode 签名**：当前 `.exe` 安装器无 Authenticode 代码签名（`platform_signature.type=none`），SmartScreen 可能提示未知发布者。
4. **有效窗口期**：当前 RC.15 暂存索引签名有效期为 `2026-12-18T06:40:00Z` 至 `2026-12-25T06:40:00Z`；若超过 2026-12-25 才正式发布，需更新 `issued_at`/`expires_at` 后重新运行 `package-release-v2.py build` 重签索引（小包二进制无需重编）。
5. **非本轮范围**：OpenWrt 剩余 35 MiB 极限空间场景暂未纳入本轮处理。
