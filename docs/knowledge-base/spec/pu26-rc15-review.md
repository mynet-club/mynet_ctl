# PU26 · v0.5.0-rc.15 独立验收记录（2026-12-18）

结论为部分通过。按 [交付门槛](package-upgrade-v2.1-plan.md) 暂缓合并、推送、打标和线上 beta。以下均为 codex/neon-release-platforms 本地快照，构建、签名和打包在 192.168.100.20 的 /opt/mynet-club/.pu26-0121988 进行。测试跨多个修复版本，不构成最终同批发布证明。

|仓库|Neon 交接|复验后代码|
|---|---|---|
|mynet_agent|01219887dd6194eb5d7a281701bcb58fa8f79537|6377bc7624babeaa8f6362a3f0aeb8d188d82561|
|mynet_desktop|0702b0f470102bb017907bccd119c0ed5da0f2de|a682a8aa1a65d245781704deb0368f6d8632b85f|
|mynet_openwrt|b8dff40b76b53fedeeb687f33deecf3bbe04ed87|3a4c67713116c2c02edc6d1562eb3bdfd62002d2|
|mynet_ctl|f2f349aea5d7a026b6698a09604174ecebc8af73|本文提交仅记验收|
|mynet_gui|3702ea5223afedae628133484c933057b99f6f5b|未改|
|mynet_gnb|9dd71bccaceb539b1ea863cdfc3fdc99bdcd8b0c|未改|
|mynet_utc|4e6ce5400afc006230d235193d46b1da65c334f8|未改，桌面锁文件中 utcd 仍单独固定在 be30a6c|

## 自动化和隔离发布

- Agent 的 upgrade、updater、mynetd、mynet、localapi 分组回归通过。修复 dd982a8 复用 Windows 占用中的相同文件，3057495 同内容重装保留代际且传播收据保存失败，6377bc7 修正 UTC Linux 构建平台和二进制自检参数。
- GUI Vitest 17/17，OpenWrt Node 48/48。opkg/apk 生命周期脚本通过，包括最后补入的低空间停服前拒绝。最后一次容量估算补计稳定 updater 后尚未重打三版介质。Windows 执行交叉编译的 Rust updater 测试 8/8，早于版本号调整。
- 隔离 CTL SQLite 契约测试 31 项、527 断言。预载 RC.14 后两次发布并回读 RC.15。PU09 中断发布和篡改测试通过。Linux amd64 CLI 安装包 SHA256 e1992e12a96579ddf91daa841e92111d4d28571bd5343fd9f2f360552f0e1c9b 在独立根目录安装成功 tx-9c8aaecb82049e3be3f493ec。

## 设备与虚拟机

- Windows 192.168.0.5 实装 Lite、Desktop，SCM 通过 current 启动。首次持有 gnb.exe 和 wintun.dll 读句柄时回滚失败，修复后 Desktop tx-0e89fc36398dc87384e9eb58 → 单升 tx-69814e2806bbc372f5e3fcff → 回滚 tx-93e87ff1006c50a43f39854a，HTTP 200。已恢复原 RC.11、服务启动设置和注册表。句柄占用未覆盖真实 Wintun 流量。
- macOS arm64 实装两档，应用与 Mach-O 用开发环境现有证书签名，应用深度验签通过，缺 Installer 证书，pkg 外层未签。Desktop 使用 Agent 3057495，launchd 启动，tx-fe71e69f847e3e13fd4452ac → 单升 tx-36545fc70d9809dc7bf265f0 → 旧介质拒绝降级 → 回滚 tx-a3de6303d3f31a5e0405304d。已恢复原 RC.13、应用、收据和服务，HTTP 200。
- OrbStack Ubuntu amd64，systemd 单升回滚通过。平铺模拟旧布局迁移 tx-9d4290b2064689e7a80f5df7。在 HEALTH_CHECKING 强杀后重启 tx-cb625d3e9554e3114cdca7aa 自动回滚，配置标记保留。启动失败 tx-ab5a2d87e9ee56526dd6443d 约 2.2 秒回滚。真实 GNB 单升 tx-26f85f75908f9acf07b202aa 和回滚后 pu26tun 及 10.1.0.0/16 路由恢复，未测对端。修复后独立 updater 执行 UTC 单升 tx-4b4670e823a5542fcc9699eb 和回滚 tx-c429f4af3e0fdcba14de8d43，两服务保持停用。
- QEMU OpenWrt x86-64 23.05.6、24.10.8、25.12.6。98 MiB 小盘升级发生空间耗尽或拒装，旧脚本可能先卸载，已增加升级期 prerm 保护与空间检查。扩至 320 MiB 后 r154 原生升级和同版重装通过，保留网关、状态 200，LuCI 更新前后守护进程 PID 不变。匿名写入被拒。开发 APK 外层允许未受信包，内部签名校验开启。

## 放行前剩余工作

1. A/D 统一最终提交重打全矩阵，核对 UTC 锁和 SDK 签名输入。补 Linux Lite、OpenWrt tgz 与其他支持架构，验证目标环境信任链。桌面和路由器分档补齐首装、旧迁移、联升、保新、卸载和中断时间。
2. B 同快照比对 CLI、LocalAPI、桌面和 LuCI 各决策及授权后执行。
3. C 补运行中的 UTC 两服务、真实 Windows 隧道恢复、小盘升级复验、持久化边界和不可信回滚演练。
4. E 同一隔离 CTL 跑新旧端、停发撤销再发布和开关回退。通过后才合并推送并记录主线 SHA，再发布 beta。
