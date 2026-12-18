# Neon 全平台返工二次复验

2026-12-18 · codex/neon-release-platforms · PU26 未通过，维持 Linux CLI rc.14。参见[首轮评审](neon-platforms-review.md)和[开发记录](v2.1-platforms-dev-log.md)。

## 复验基线与本地修复

|仓库|Neon 交付|复验后 HEAD|
|---|---|---|
|mynet_agent|9367218|62879f2576698c1ff56e3da856e0a84d1f791370|
|mynet_desktop|b071342|81a2b059b8a75732bdd25e4351f276d9f57e6912|
|mynet_gui|d5ed739|2eae6d6a7922669504726b873e321a453b9565d6|
|mynet_openwrt|d5e465e|d5e465e59ecada88550685a69e2b7d0d182aa8fb|
|mynet_ctl|a3759ab|本记录所在提交|

编译机 192.168.100.20 隔离构建。修复预检中断提前覆盖稳定 updater、OpenWrt 独立安装所有权、GUI 误认旧事务成功、安装器错误识别签名文件、MinGW 参数、NSIS 忽略安装错误及跨平台服务队列分派。GUI 仅接受计划 ID 和幂等键同时匹配的状态。

- Go race 覆盖 upgrade、updater、localapi，迁移断电与预检失败回归通过。五目标交叉编译通过。最后的队列修改另跑 mynet、cmd/mynetd、upgrade 定向测试并核验 Windows、Darwin amd64 编译。
- Linux rc.14 离线安装用临时测试信任链验证外部引导 1.0.0 → 1.1.0 → 回滚 1.0.0。旧 updater 无法自行完成这一步。
- LuCI 桥与权限三方 41 项，Node 48 项通过。GUI 最终 15 项、类型检查、lint、构建通过。Desktop 打包脚本回归通过。

## Windows 192.168.0.5

Lite v0.5.0-rc.15 隔离 NSIS，SHA256 为 d8251cc4883d9f4fa97860fbac912dc4aec0be7ddf50c4c89e34840102518a0a。agent da658bd，使用 GNB 工作流相同的 SIGALRM 参数、签名小包及回环测试网关。未验证 Authenticode。后续 62879f2 未包含在此包。

备份注册表和程序，停服后同卷移存原目录，在旧程序副本上覆盖安装，使用空数据目录。NSIS 返回 0，SCM 自动运行 C:\ProgramData\MyNet\current\bin\mynetd.exe，junction 指向 generations\tx-e445f3dc2e536da21722f792，CLI 0.5.0-rc.15，状态 HTTP 200。另用占用中的测试文件验证 NTFS 切换并切回。

恢复原目录。sc config 引号失败后导入原服务注册表，核对 sc qc、进程路径、二进制摘要、自动启动、失败重启策略、两处 MyNetTray 和 PATH。旧版 v0.5.0-rc.11-98dc1ca-dev 恢复运行，状态 HTTP 200。清理临时安装文件及测试目录，仅留本机受限备份 C:\ProgramData\MyNetReview-816022215f45454ead60501c2153f876。未覆盖真实配置迁移、真实隧道负载或产品自动回滚。

## 下一步与发布条件

1. 并行补齐发行工作流传入 V2_PACKAGES_DIR 和 REQUIRE_V2、OpenWrt 原生包部署 updater 和初始代际、UTC-edge 启用状态探测及 GUI 按平台给出执行命令。
2. 固定最终源码重新在 100.20 构建。Linux systemd 中断恢复、TUN 路由和 UTC 启停，Windows 实际驱动占用升级与产品回滚、Rust 测试，macOS 签名安装与 launchd、防降级，OpenWrt 23.05/24.10/25.12 包管理、procd、LuCI 权限及隧道连续性分别实测。
3. 汇总 PU26 证据，验收通过再合并推送、记录最终 ID 并发 beta。测试包不可直接晋级。
