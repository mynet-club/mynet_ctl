# MyNet v2.1 开发任务与验收

> [Linux CLI v0.5.0-rc.14 线上 beta 验收与提交记录](linux-cli-beta-rc14.md) · 已放量 Linux amd64 glibc 全新安装。旧端、其他平台与 stable 保持原状。

> [第五轮验收记录](fifth-round-review.md) · PU10 和 AS06 已本地验收。下一阶段由 Codex 直接开发、验收和发布升级链路，助手任务暂停。见[当前顺序](assistant-package-order.md#更新发布优先)。
>
> [第四轮验收记录](fourth-round-review.md) · PU08 和 AS04 已合并推送。

> [第三轮验收记录](third-round-review.md) · PU07 与 AS03 已合并推送。

> [第二轮验收分支记录](second-round-review.md) · PU02 修复后通过，后续使用验收版接口。

> [首轮验收记录](first-round-review.md) · PU01 修复后通过契约层复测，下一项 PU02。

> [两专项联合开发顺序与直接依赖（43 项）](assistant-package-order.md) · 首轮已验收，第二轮并行 PU02 与 AS02。

2026-12-18 · [设计定稿](package-upgrade-v2.1.md) · [总计划](../dev-plan.md) · [验收规则](../AGENTS.md#71-反纸面达成五条2026-09-24-新增硬规矩)

**PU01、PU02、PU07、PU08、PU10 已在前五轮验收。Linux CLI 首发覆盖与待验项见本轮记录。** PU 编号用于本专项，不改原 77 项状态。路径相对各主责仓，现状为静态核对。每项依赖列为交付前置，阶段内可先用固定样本开发。先交付 PU01，再以 Linux CLI 的 Agent + GNB 做第一条完整验证链，平台交付按各自门槛推进。

## 阶段 1　生产可验证的小包

| ID | 主责与现状入口 | 前置 | 交付及通过条件 |
|---|---|---|---|
| PU01 | mynet_ctl 的 docs/knowledge-base/conventions.md、mynet_agent 的 mynet/upgrade/version.go | 无 | 固化逻辑产品与旧 ID、目标、版本、两层索引和包清单的机器可读 schema、签名字节样本及正反例。Go、PHP 和打包脚本对 rc.9/rc.10、历史异常版本、未知字段版本、重复键和范围边界判定一致 |
| PU02 | mynet_agent 的 mynet/upgrade/sign.go、pubkeys.go、install.go | PU01 | 共享生成、验签和解包校验。独立测试密钥验证有效包，篡改、额外文件、路径越界、链接、目标错配、超额解压均在运行载荷前拒绝，安装根无变化 |
| PU03 | mynet_agent 的 Makefile、scripts/prepare-gui.sh、mynet/build_package_test.go | PU02 | 独立产出 Agent，双二进制和模板同源，重试有独立 ID，混入旧 mynetd 在签名前失败。保留旧 embed 出包和 OpenWrt 瘦构建 |
| PU04 | mynet_gnb 的 build.sh、RELEASE-MATRIX.md、Makefile.openwrt，配合 mynet_desktop 的 scripts/fetch-wintun.sh | PU02 | 四件套、目标脚本和外部 DLL 全量入清单，校验来源。混入旧工具或错误 DLL 拒签，实际控制接口和 P2 行为与声明相符 |
| PU05 | mynet_utc 的 Makefile、apps/utcd/main.c、apps/utc-edge/main.c、packaging/openwrt | PU02 | 产出 utc-client，排除云端核心。两入口版本可查，默认不启动 edge，启停共享可验证。登记双入口体积、内存及权限，单二进制优化另评 |
| PU06 | mynet_gui 的 package.json、scripts/release_package.sh，配合 mynet_agent 的 scripts/prepare-gui.sh | PU02 | 从 dist/spa 单独生成 mynet-gui，标明 localapi 要求、哈希资源和入口。改文案可独立出包，未重编 Agent，缺 chunk 或错误资源根无法发布 |

## 阶段 2　分发与发行组合

| ID | 主责与现状入口 | 前置 | 交付及通过条件 |
|---|---|---|---|
| PU07 | mynet_ctl 的 routes/web.php、app/Services/Manifest/ManifestService.php | PU01、PU02 | 注册各产品、通道、历史候选和目标过滤。真实 /d 请求可查同目标多个版本，stable 不混入 beta，旧 apps.json、manifest.json、latest.json 消费者回归通过 |
| PU08 | mynet_ctl 的 app/Services/Manifest/ReleaseManifestService.php、tests/Feature/ReleaseManifestContractTest.php | PU07 | 新增按 edition 的 bundle 索引与签名，避免沿用旧 desktop_shell 必填规则到 CLI。三档按目标验证，缺件、摘要错、依赖无解均拒绝发布，旧 latest 和指定版本 release-manifest 验签通过 |
| PU09 | mynet_desktop 的 scripts/build-release-manifest.py、release_contract.py、publish-ctl-release.sh，配合各包仓 | PU03–08 | 按已签构建 ID 组装推荐集合和离线介质，核对安装器内文件及联调记录。中断发布后旧索引可用，恢复发布后新索引可完整下载，禁止同版本替包 |
| PU10 | mynet_agent 的 mynet/upgrade/index.go、pubkeys.go，配合 mynet_ctl | PU07、PU08 | 固定索引快照及撤销状态。通过真实测试端点验证轮换过渡、旧序号、同序号异内容、过期、错通道、撤销和断网；无可信更新数据不自动激活 |

## 阶段 3　只读规划

| ID | 主责与现状入口 | 前置 | 交付及通过条件 |
|---|---|---|---|
| PU11 | mynet_agent 的 mynet/upgrade/manifest.go、cmd/mynetd/upgrade_loop.go | PU02、PU10 | 分离文件完整性、契约、基线与可用性。旧安装证据不足为 unknown，合法新 GNB 为 healthy/ahead，KB 或工具摘要变化不误报，文件损坏定位到包与路径 |
| PU12 | mynet_agent 的 mynet/upgrade/policy.go、version.go | PU11 | 完成确定性规划。覆盖只升 GNB、反向依赖、Agent + GNB 联升、跳过不兼容最新候选、UTC 缺失与已装冲突、壳层升级、保留较新小包、无解 blocked。同一输入乱序结果一致 |
| PU13 | mynet_agent 的 mynetd/localapi/upgrade_api.go、cmd/mynetd/upgrade_loop.go、mynet/cmd_update.go | PU12 | 新增 plan 和 CLI --plan，记录脱敏的新旧判定差异。实测同一快照输出一致，离线仍有本地健康度，查询不下载载荷、不改配置或重启服务，旧接口照常工作 |

## 阶段 4　执行、恢复和平台适配

| ID | 主责与现状入口 | 前置 | 交付及通过条件 |
|---|---|---|---|
| PU14 | mynet_agent 的 mynet/upgrade/bundle_tx.go、lock_unix.go、lock_windows.go、watchdog.go | PU12 | 固定文件列表演进为按包快照、日志、跨进程锁与 GC。双包切换每个持久边界注入崩溃，重启只出现完整旧代或已提交新代，恢复再次中断仍幂等 |
| PU15 | mynet_agent 的 mynet/upgrade/service.go 及 Unix、Windows 平台实现 | PU14 | 新建独立 updater 和稳定恢复入口。在 mynetd 无法启动时完成超时回滚，坏目标不循环安装。非授权 IPC、任意命令或路径、失信旧代均拒绝 |
| PU16 | mynet_agent 的 mynetd/localapi/upgrade_api.go、mynet/cmd_update.go、mynet/upgrade/install.go | PU13、PU15 | 接通 run/status/rollback 和 --from-file。拒绝过期计划、越权和并发写，重复提交仅执行一次。关闭自动执行后只提示。断 DNS 导入单包及联合包成功，缺依赖、撤销和低空间均在停服前拒绝 |
| PU17 | mynet_agent 的 mynet/units_systemd.go 及 mynet/upgrade 下的 Unix 实现，配合 mynet_desktop 的 scripts/install-linux.sh | PU03、PU04、PU16 | Linux CLI 首装、平铺迁移、单升、联升、开机恢复跑通。实测 TUN、路由与原启停状态恢复，配置和身份未被替换，失败时旧入口可用 |
| PU18 | mynet_agent 的 mynetd/localapi/webui_fs_embed.go、Makefile，配合 mynet_gui | PU06、PU16 | 发布版只加载受保护的已验签 GUI，embed 救援页可脱离磁盘 GUI 使用。旧标签页能取前代 chunk，损坏进入救援，Origin/Host 与授权测试通过，隧道未重启 |
| PU19 | mynet_desktop 的 macos/scripts/preinstall、macos/scripts/postinstall、scripts/release.sh | PU09、PU15、PU16、PU18 | macOS 两档首装、原生升级、静默 Agent 回滚。应用签名有效，服务目录权限正确，旧安装器路径不能绕过防降级，更新壳保留较新 GNB/UTC |
| PU20 | mynet_desktop 的 nsis/mynet-agent.nsi、scripts/check-installer-sources.sh，配合 mynet_agent | PU09、PU15、PU16、PU18 | Windows 两档实测服务入口、EXE/DLL 占用、重启恢复、签名和 ACL。文件占用失败不产生混代，原生修复明确列出降级，普通整包保留兼容新包 |
| PU21 | mynet_openwrt 的 Makefile、scripts/tools/package_sdk.sh、versions.mk，配合 mynet_agent 的 mynet/units_openwrt.go | PU15、PU16 | 分离原生入口和自管载荷。分别实测 opkg、apk、独立 tgz 的首装、旧版迁移、重装、卸载，混装被阻断。核对包管理器记录和运行版本，覆盖目标 ABI、断电及 tmpfs/overlay 不足 |
| PU22 | mynet_agent 与 mynet_gnb、mynet_utc 的运行入口及 mynet/upgrade/watchdog.go | PU04、PU05、PU16 | 真机验证 GNB 本地路由恢复和 UTC 原启用状态；TUN 故障触发整代回退，单纯外网故障不误回滚，更新后不意外启用 edge |

## 阶段 5　界面和发布验收

| ID | 主责与现状入口 | 前置 | 交付及通过条件 |
|---|---|---|---|
| PU23 | mynet_gui 的 src/components/mynet/UpdateEntry.vue、updateEntryLogic.ts 及测试 | PU13、PU16、PU18 | Lite/GUI 展示计划、冲突、空间、中断、降级确认和恢复结果。Linux Lite 实测页面升级无隧道重连，旧服务缺 plan 时安全兼容 |
| PU24 | mynet_desktop 的 app/src-tauri/src/updater.rs、local_api.rs，配合 mynet_agent 的 cmd/mynet_tray | PU19、PU20、PU23 | Desktop/托盘只展示或触发计划，保留原生执行桥。SHA 偏离无误报，实际不兼容仍展示，旧端可用，关闭静默开关生效 |
| PU25 | mynet_openwrt 的 htdocs、root/usr/share/rpcd/ucode/mynet.uc、root/usr/share/rpcd/acl.d/luci-app-mynet.json | PU13、PU21 | 补齐受限 rpcd 和 LuCI 操作。只读角色不可执行，LuCI 自升级确由原生管理器完成，缓存、权限和失败恢复实测，隧道不中断 |
| PU26 | mynet_ctl 统筹，所有上述仓联合验收 | PU09、PU17–25 | 按下表提交真实证据。先测试通道再按平台放量，验证停发、回退及兼容窗口，满足退出条件后才清理旧判定与接口 |

mynet_api 不承担终端分发或二次求解。当前 CTL 提供 /d 资源，LocalAPI 由 Agent 提供。若后续变更云端上报协议，另开兼容任务，不把服务端部署列为本次前置。

## 交付门槛与证据

| 验收组 | 必测内容 | 放行依据 |
|---|---|---|
| A 构建与分发 | 三档安装介质、每个发布目标、旧新客户端访问同一测试 CTL、离线闭包 | 签名链、包清单和安装实际文件一致，旧端解析正常，错误介质零激活 |
| B 决策 | 最新、基线领先、混合、契约破坏、损坏、未知、无解、主动修复 | 对同一快照比较 CLI、LocalAPI 与适用 UI，目标集合、原因、确认和影响一致 |
| C 故障 | 每个持久边界终止进程，切换前后断电，服务启动失败、磁盘满、并发、失信回滚目标 | 无混代和循环重启，旧服务恢复或明确进入救援，用户数据不变；记录恢复耗时 |
| D 平台 | macOS/Windows 两档、Linux Lite/CLI、OpenWrt 支持的 opkg/apk 和 tgz 目标 | 每格分别记录首装、旧版迁移、单升、联升、整包保新、回滚、卸载，记录版本与实际中断时长 |
| E 发布 | 测试通道停发、撤销、重新发布、旧端兼容和执行开关回退 | 停止新事务后在途事务仍能恢复。支持范围内无旧写入依赖且兼容回归通过，才可退出旧链路 |

Windows 包按 [AGENTS §1.10](../AGENTS.md) 从本机同步至指定编译机构建、校验、打包，192.168.0.5 仅作测试。真机、测试端点及故障演练与自动化结果分栏，缺证据记部分完成，禁止用跳过、静态扫描或构建成功替代。一个平台失败不得标全平台通过。

每项回填模板，按平台重复登记。日志脱敏，禁止附凭据、私钥或身份文件内容。

| ID / 平台 / 介质 | 代码提交及文件行号 | 自动化命令与结果 | 真机或真实端点、前后版本及事务 ID | 故障点、耗时、恢复和证据位置 | 状态与遗留 |
|---|---|---|---|---|---|
| 待登记 | — | — | — | — | 未验收 |
