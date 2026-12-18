# Linux CLI 分包发布首轮验收

2026-12-18，北京时间。按[联合顺序](assistant-package-order.md#更新发布优先)首发 Linux amd64 glibc 的 mynet-cli v2 beta。适用全新安装和隔离评估。旧平铺目录迁移、自动替换稳定 updater 和跨平台接管未开放。

## 发布凭据

[发布流水线](https://github.com/mynet-club/mynet_desktop/actions/runs/50202725097)已成功。构建、签名、打包、二次回读安装均在 192.168.100.20。源码从本地干净提交同步，正式签名使用编译机原有 Ed25519 密钥，key_id 为 `7785d077`。本次未使用开发机试编件或临时签名包。正式阶段目录为 `/opt/mynet-club/artifacts/v2-beta/0.5.0-rc.14`。

| 对象 | 版本或提交 | 构建 ID 或作用 |
|---|---|---|
| mynet-agent | 0.5.0-rc.14 | local-1-linux-amd64-684a6a4ea8f148a6 |
| gnb | 1.6.9-rc.14 | local-1-linux-amd64-9ea8e45a60f9a839 |
| mynet-updater | 1.0.0 | local-1-linux-amd64-1d38bc50730161c7 |
| mynet_agent | 6a52d87eb5aee46767fb43642a59f5f0bd143045 | Agent、updater、打包工具 |
| mynet_gnb | 9dd71bccaceb539b1ea863cdfc3fdc99bdcd8b0c | 发行工具，固定源 cd2e97748273ca2d2eaf96cac3e3f09557a5be2e |
| mynet_ctl | f282e42c8aa49b97210b8f1abedf8e8b0f2b5cf0 | 生产增量部署代码 |
| mynet_desktop | 71f2ff80f105315ab6344ce4701c44f11f63d352 | 发布工作流，打包脚本来自 93d8c52f46e27b60fae4f269246dc41797c2b351 |
| mynet_gui | 436c8d6fa8fce6e26f12bb674a90db199cfd0ec5 | PU23 界面验收分支，未随 CLI 发布 |

- [组合清单](https://ctl.mynet.club/d/v2/mynet-cli/bundle-manifest.json?channel=beta&os=linux&arch=amd64&libc=glibc)与三个小包的 beta sequence 均为 1。清单 SHA256 为 `c4e13d643e68df18d2d055ca0833ae3bf53f8df8056965991f79e0072af2cff5`。
- [安装器](https://ctl.mynet.club/d/v2/mynet-cli/installers/mynet-cli_linux_amd64_v0.5.0-rc.14.tgz)及[签名](https://ctl.mynet.club/d/v2/mynet-cli/installers/mynet-cli_linux_amd64_v0.5.0-rc.14.tgz.sig)。安装器 SHA256 为 `371868bcc2469de8032b7d09911a9377f728589c7e22c795ef3c0725247a60ae`。先验证签名与摘要再解包。解包目录中运行 `sh install.sh /opt/mynet` 安装文件。组网和服务配置另走原有安装流程。
- 清单于 **2027-01-01 09:35:23 北京时间**到期。到期前发布更高 sequence 的已签快照，保留已有候选、撤销记录和不可变构建身份。原 beta 不覆盖重签。旧 CLI 的 beta 仍为 v0.5.0-rc.13.1，stable 未变。

## 实测与限制

| 任务 | 证据与范围 |
|---|---|
| PU03、PU04、PU07–10 | 三包、独立安装器存储、候选与组合签名经临时 SQLite CTL 两次 HTTP 发布回读。旧发现接口没有列出新安装器。线上回读 .tgz、签名和清单与已测字节逐一相同。 |
| PU11–13 | 线上下载全新安装事务 tx-bb5acec03a137c94024c50e7 为 COMMITTED。运行 mynet update --plan --channel beta 得到 healthy、current、matched、none，四份索引摘要齐全。 |
| PU14–16 | 双包测试覆盖 STAGING、PREPARED、ACTIVATED、HEALTH_CHECKING、COMMITTED 和恢复再次中断。隔离 HTTP 使用测试信任根，rc.16 规划到 rc.17，只下载变更 Agent 并完成 tx-32dd947f93bb3ed8c63527f4，显式回滚 tx-15003eafde94c50d50c0ca76，原代指针复原。测试版本未上线。 |
| PU17、PU22 | 独立命名空间中运行正式 daemon，状态 200。真实双 GNB TUN 经路由互通，各 2/2。篡改签名被拒。模拟 ACTIVATED 中断后 recover --boot 返回 ROLLED_BACK，配置标记未变，重启后双向各 2/2。systemd 单元经 systemd-analyze verify，未实际接管宿主服务。 |
| PU05、PU06、PU18、PU23 | 已有 UTC 和 GUI 分包入口。独立 Linux GUI 测试从救援 503 到验签页 200 再到篡改后救援 503，daemon PID 不变。GUI 11 项测试和 embed 构建通过。浏览器不持有运维 bearer，用户确认后展示绑定计划的 CLI 操作，页面端到端升级仍待验证。 |

生产 CTL 仅更新 15 个文件，已有 5 个文件逐一核对原始 SHA，保留生产独立修改。新增两次建表迁移及路由缓存。源站本地证书不被系统信任，首次探测后恢复旧入口，改用正式域名验证通过。生产补丁与原入口备份位于 admin@xiawo 的 `/data/app/mynet.club/.pu-beta14-zbRIH7`。出现停发需求时使用高序列的签名策略，不删除客户端已引用的历史包。

## 后续验收

先补 PU17 平铺迁移、真实 systemd 状态恢复和 PU22 TUN 故障回滚、UTC 按需启停。PU19 的预构建 Darwin 壳当前为 rc.13，须在 100.20 解决同版本构建。PU20 需 Windows 服务与文件占用适配，在 192.168.0.5 实测。PU21 需在可恢复的 OpenWrt 环境验证 procd、opkg/apk 与自管载荷边界。PU24、PU25 随对应原生平台接入。PU26 仅通过 Linux CLI 新装 beta 的发布与回读，未达到全平台退出条件。保留旧接口，助手专项继续暂停。
