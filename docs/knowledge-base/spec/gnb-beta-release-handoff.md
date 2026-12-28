# 受管 MyNet GNB 1.7.0-beta 发布交接

> 当前 OpenWrt 商业单包 2.2.3-beta r261228038 仅内部验收。见[设备与单包回归记录](openwrt-gray-192-168-0-2-2026-12-28.md)。OpenWrt ea0a05a、矩阵 4a4de63、Agent 549cd03、GNB 98ec5d7 / c3a7cc7。192.168.0.2 已从 r261228035 迁至 r261228038，OpenWrt 开发暂时收尾。用户已要求仅发布 OpenWrt beta，每目标只提供一个 luci-app-mynet IPK 或 APK。线上未发布。排除 r261228037。首次迁入失败恢复、旧 APK 只上传一个文件的迁入、完整集成版闭源再分发依据仍待闭合。此前版本及非 OpenWrt 平台记录仅供追溯。

下文 macOS 和 Linux glibc 的 arm64、amd64 计划留待 OpenWrt 验收后复核。目标是用现有测试确定发布范围，暂停非阻塞优化。先准备和核验。仅在用户明确授权发布目标、范围和窗口后执行对外动作。OpenWrt 的发布请求不扩展到其他平台。

## 最新单包输入（优先于下方历史记录）

只使用[单包冻结清单](gnb-beta-single-inputs.json)和[最新验收](gnb-beta-migration-results.md#受信四包复验2026-12-28)。产品 0023ba6、checkout d6bac5c、Desktop 2100368。下方八仓清单和 feb157b 构建为历史对照，禁止拿来构建本轮候选。独立目录逐仓检出清单 SHA，UTC 仅需 VERSION，运行 gnb_channels.py 核对 beta 来源。四目标专用清单不适用旧八仓导出脚本。内部交叉测试须显式启用 MYNET_GNB_TEST_ADHOC=1。Mac 代码签名验证通过，仅限测试。

暂缓发布。临时测试包不得进入索引。0023ba6 四包已用受信入口签名，原 Updater 从四个旧版起点离线单换及回退通过。Mac 在用同版本异构建仍被拒，上一代只改变 Agent。不得覆盖。仍需可信渠道计划、原生 Mac 实网和系统服务验证。未发布、未写索引。保留同版本排除、来源授权、出口 API 和 Apple 分发限制。

## 历史来源与范围

本机工作区 `/Users/arthur/Devel/WorkSpaceAI/mynet-club`，入口 `mynet_agent`。先读工作区和各仓 AGENTS.md、知识库的 spec/release-ownership.md、spec/mynetgnb-release-plan.md、spec/gnb-beta-migration-results.md 及 mynet_desktop/scripts/package-release-v2.md。

使用本文件同目录 gnb-beta-handoff-inputs.json 的完整提交清单。GNB checkout 为 mynet_gnb_integration 的 beta/1.7.0 上 caf52ee，产品源码 feb157b。Agent 32cdfa6、Android 51fb577、iOS 3f3675b 配套使用。Desktop 0501a6a、GUI c024678、OpenWrt 5038552、UTC 3da55cb。与原验证锁相比新增了宿主和共享代码。该清单是候选输入，不能沿用旧制品的验收。先在隔离副本把候选 JSON 作为 mynet_ctl/scripts/gnb-beta-inputs.json，通过 gnb_beta_inputs.py check、export、verify 核对 8 仓 3525 个文件，再对照各端实际构建记录。新增提交须另冻输入、签名及验证，禁止混入未提交文件。仅走受管 beta，完整保留 Probe。不得调整 Stable、生产锁、上游历史或公开源码仓。仅 GNB 使用 1.7.0-beta。Agent、Updater、GUI、UTC、各客户端和组合基线均沿用各自获批版本，本次不发这些包。排除 Windows、OpenWrt、Android、iOS。移动换网仍有长时间中断，继续暂停自动升级。

## 当前判定（2026-12-28）

**四目标暂缓，已获准在编译机签内部候选，未发布。** 见[现有宿主复验和逐阶段数据](gnb-beta-migration-results.md#现有-agent-单包复验2026-12-28)。冻结清单仍用 Agent 32cdfa6。本地 80fa445 清理版本别名，未纳入冻结输入或实装。不要为此次单包升级附带更换宿主。

| 目标 | 独立升级与回退判定 |
|---|---|
| Mac arm64 在用代 | 已装同号 6e119c2，拒绝不同构建，上一代只有 Agent 差异。排除此类设备，不得强制覆盖或直接回退上一代。旧安装包起点可单换、可回退 |
| Mac amd64 | rc.20 安装包副本可单换、可回退，仅 Rosetta |
| Linux arm64 | rc.16.18 实装副本可单换、可回退，隔离 TUN 通过 |
| Linux amd64 | rc.15 实装副本可单换、可回退，隔离 TUN 通过 |

上述旧对照使用 d86214c。已验签 GNB beta 索引序号 23 无目标，旧 Linux 客户端还可能选到已排除的归档。先确认隔离范围、真实计划和可用回退代，不能让旧客户端选错包。仍缺对应可信计划。两台 Linux 的 GNB 单元原已失败，Mac 缺对应 launchd 单元，副本事务未验证系统服务重启。须在获准独立实例从健康在用服务起步，核对只换 GNB、配置与其他组件摘要、服务重启、路由和回退后业务。

Darwin 桥接实验使用 Linux TUN，主备断开约 6.3–6.7 秒后才接管。缺独立 macOS 环境下原生 utun、实际业务和 Intel 实机验证。宿主自行换网重载不计入测试。禁止在共享出口或在用 VPN 注入故障。

### 编译机候选更新

以[本轮 feb157b 签名实物复验](gnb-beta-migration-results.md#编译机签名候选复验2026-12-28)为准。Linux 双架构、Mac amd64 均通过原 Updater 离线单换与回退。amd64 仅 Rosetta，缺 Apple 代码签名。arm64 初包 6248a87b2e180e72 的四工具代码签名无效，旧版升级预检失败，禁止使用。当前在用同版本仍不可替换。后续先核对 Mach-O 和 Apple 分发要求再进行包签名，禁止复用旧构建 ID。未授权写索引、上传渠道或发布。

## 先核对放行条件

- 当前 packages/RELEASE-SOURCES 的 beta 行为 publish=internal，上游 Dev db5c54b。只允许内部验收。对外分发前须有上游再分发授权、GPL 合规结论、经评审允许目标范围的来源表和渠道锁，以及用户明确批准的环境、范围和窗口。不得自行改标、公开私有历史、推送或打标签。
- Agent 32cdfa6 与 OpenWrt 5038552 的出口 API 返回 200 却未读取实时状态。需要此能力的组合暂缓，等待责任仓各自提交，再用隔离快照执行 sh mynet_ctl/scripts/check-gnb-exit-contract.sh "$SNAPSHOT"，复验 CLI、本地 WebUI 和 LuCI。不得代签或夹带在途修改。
- 核对目标环境当前已签名 beta 索引、签名链、序号、各平台记录和可用回退包。先验证已安装的 Agent 和 Updater 能独立接收 GNB、兼容新旧状态字段和回退。若必须换宿主、切组合基线、依赖上述接口或不能隔离用户及平台，暂停对应目标。禁止改用 release-small-beta.sh，该入口只发 Agent 和 GUI。

## 构建和验收

从本机冻结副本单向同步到 root@192.168.100.20 的 /opt/mynet-club 下独立目录。GNB 工作树须包含 checkout、source 和校验历史，不能直接用无 Git 历史的导出目录替代。编译机只在隔离目录操作。按现有授权使用凭据，不读取或展示密钥内容、令牌。以下在编译机冻结的 mynet_desktop 目录运行。预设 MYNET_GNB_ROOT 指向冻结的 mynet_gnb_integration，BUNDLE_VERSION、UPDATER_VERSION、UTC_VERSION 取各自已有获批版本，OUT 为全新输出目录。

```sh
set -eu
export PATH="/opt/osxcross/bin:$PATH"
export MYNET_GNB_ROOT="${MYNET_GNB_ROOT:?}"
python3 -B scripts/gnb_channels.py beta 1.7.0-beta
set -- --channel beta --packages gnb --os "darwin linux" --arch "amd64 arm64" \
  --gnb-version 1.7.0-beta --version "${BUNDLE_VERSION:?}" \
  --updater-version "${UPDATER_VERSION:?}" --utc-version "${UTC_VERSION:?}"
sh scripts/build-v2-platform-matrix.sh --plan "$@"
```

核准计划只有四个 GNB 目标、来源匹配且工具齐备。获准构建签名后在同一 shell 执行下列第一行。按 package-release-v2.md 准备 SPEC，仅含已验目标的 gnb packages 和索引头，沿用当前已验签 previous_indexes 及配套 .sig，递增 sequence。不得覆盖任何 build ID，不添加 bundle 或安装器。STAGE 为 /opt/mynet-club/artifacts/ 下全新绝对路径。再执行第二行。

```sh
sh scripts/build-v2-platform-matrix.sh "$@" --out "${OUT:?}" --key "${RELEASE_KEY_FILE:?}"
python3 scripts/package-release-v2.py build --spec "${SPEC:?}" --out "${STAGE:?}" --key "$RELEASE_KEY_FILE"
```

复核暂存索引差异、四工具架构、Probe、版本、来源、签名、SHA-256 和 macOS 分发签名要求。确认其他平台原记录完整。用实际待发包在获准的独立测试机从当前在用版升级，核对配置保留、系统服务重启、双向业务流量、三出口故障切换与恢复、混包拒绝及回退。macOS 已测用户域 launchd、隔离升级及桥接转发，amd64 使用 Rosetta。Linux 两架构已测隔离 TUN。上述测试均不能替代正式制品验收。不操作其他设备。

## 放量和回退

仅在上述条件全部满足且确认 CTL 指向获批隔离 beta 环境后，在本机冻结的 mynet_desktop 目录执行。STAGE 仍指编译机已审签目录。

```sh
scripts/publish-v2-10020.sh publish "$STAGE" &&
scripts/publish-v2-10020.sh verify "$STAGE"
```

先在授权小组通过本地客户端或本地 WebUI 核实更新计划只改变 GNB，回读索引、签名、哈希、实装版本和实际连通性。通过后仅按授权窗口扩大。异常立即暂停，核对远端已写入范围。传输中断只重试同一暂存目录。已切换后按升级器规则恢复同平台已签名兼容包和配置，若需索引纠正，须经授权使用更高序号，禁止回放旧索引、过期租约或绕过防降级。无可验证回退路径则不得放量。

简短回执列环境、渠道、已验和暂缓平台、提交、版本、build ID、哈希、签名、实装连通结果、阻塞和回退点。未获授权时明确写未发布。
