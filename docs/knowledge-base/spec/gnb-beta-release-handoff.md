# 受管 MyNet GNB 1.7.0-beta 发布交接

请接手受管 MyNet 的 1.7.0-beta 整体验收和分批发布。目标是用现有测试确定发布范围，暂停非阻塞优化。先准备和核验。仅在用户明确授权发布目标、范围和窗口后执行对外动作。当前记录没有上线授权。

## 来源与范围

本机工作区 `/Users/arthur/Devel/WorkSpaceAI/mynet-club`，入口 `mynet_agent`。先读工作区和各仓 AGENTS.md、知识库的 spec/release-ownership.md、spec/mynetgnb-release-plan.md、spec/gnb-beta-migration-results.md 及 mynet_desktop/scripts/package-release-v2.md。

使用本文件同目录 gnb-beta-handoff-inputs.json 的完整提交清单。GNB checkout 为 mynet_gnb_integration 的 beta/1.7.0 上 caf52ee，产品源码 feb157b。Agent 32cdfa6、Android 51fb577、iOS 3f3675b 配套使用。Desktop 0501a6a、GUI c024678、OpenWrt 5038552、UTC 3da55cb。与原验证锁相比新增了宿主和共享代码。该清单是候选输入，不能沿用旧制品的验收。先在隔离副本把候选 JSON 作为 mynet_ctl/scripts/gnb-beta-inputs.json，通过 gnb_beta_inputs.py check、export、verify 核对 8 仓 3525 个文件，再对照各端实际构建记录。新增提交须另冻输入、签名及验证，禁止混入未提交文件。仅走受管 beta，完整保留 Probe。不得调整 Stable、生产锁、上游历史或公开源码仓。Windows 按用户本次范围排除。1.7.0-beta 是内核版本，各宿主用新的、允许升级的版本号和构建号。

## 发布判断

1. 核对上游 Dev 再分发授权、GPL 和移动组合边界。未厘清前只做内部验证。核对 beta 现有索引、签名链及上一版可回退制品。不能使用临时真机测试包或旧包改名。
2. 优先验 macOS 和 Linux。核对各架构 GNB 与 Agent 新旧混组、出口切换、签名拒绝、保留配置升级和故障回退。复制上一版索引和可回退记录。仅当渠道能隔离目标平台、不会令其他平台丢失原版本时才可分批放量。
3. OpenWrt 要等出口契约所需的 Agent 和 LuCI 代码交付，复跑 mynet_ctl/scripts/check-gnb-exit-contract.sh、实际 CLI 和本地 LuCI。对依赖该接口的其他组合执行同一限制。不要替其他任务提交。
4. 最后一轮 iPhone 切蜂窝 0/53，Android 此前两轮切蜂窝 0/54，当前不开放移动端自动升级。移动端先限自愿测试组，明确换网可能短时中断。按实际签名包验真机升级、组网、两端分别换网、对端连续回包及断开恢复。若复现长时间全断、配置丢失或无法回退，暂停该组合。追求零丢包不作为扩大其他已验平台的前提。

## 构建、放量和回退

本机独立快照单向同步到 root@192.168.100.20 的 /opt/mynet-club 隔离目录，编译机只构建校验打包。使用 mynet_desktop/scripts 下 build-v2-platform-matrix.sh、build-v2-openwrt-matrix.sh 先核对计划，再按评审通过的 beta 范围构建，按 package-release-v2.md 组装验签。不能用只含 Agent 和 GUI 的小包替代整套升级。Android 先重建 agent-bridge，排除旧 jniLibs，指定 GNB 与 UTC 来源，检查实际 APK 的符号、签名和 16 KB 对齐。iOS 使用本机 Xcode、真机 SDK，依次构建对应 UTC、GNB 和 Agent、App 与 PacketTunnel。移动分发按各宿主授权渠道单独执行，禁止直接覆盖用户手机。

授权后仅对通过的 v2 组合，在本机 mynet_desktop 运行 `scripts/publish-v2-10020.sh publish "$STAGE"`，随后 `scripts/publish-v2-10020.sh verify "$STAGE"`。STAGE 必须对应已审签的编译机绝对目录。只使用已有凭据，不输出密钥或令牌。核验索引、签名、哈希和本地客户端或本地 WebUI 显示的实装版本及业务连通。异常立即停止扩散，按同平台同规格的已签名兼容版本和升级器回退规则恢复，不能回放过期租约或覆盖已发布序号。无安全回退路径则保持暂停。

回执只列渠道、已发与暂缓平台、来源提交、制品哈希、签名及实装结果、阻塞和回退点。未获授权时只交付候选与待确认范围。
