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

## 续验 2026-12-18 · 增量结果

本节覆盖前文同项旧结论。按用户要求 35 MiB 剩余空间暂不设为发布门槛。未将该情况扩展为新的恢复机制。

| 仓库 | 本地提交 | 实测范围 |
|---|---|---|
| mynet_desktop | cf7507c83eccc49c77c50df270a2eebcd6ae31b0 | Linux Lite 五包离线安装，隔离 CTL 两次 HTTP 发布回读 |
| mynet_desktop | cd8a077a95fef187ec2a76bd5ddc2e9717590d8a | Windows 和 macOS 安装器载入独立 GUI，Desktop 实装访问 /gui/ 返回资源入口 |
| mynet_utc | 5bebfaeefbab387476098e9e80b77bd9ea58fe74 | Windows Winsock 兼容，Linux 和 Windows 真机 demux 测试通过。Linux 真实 Core、Edge 和 utcd 联调通过双向 UDP、限速和撤销 |
| mynet_desktop | 27a2c491b8f1ef76ab424cc863bb3dd65e643f61 | 同一 UTC 源提交、两端四个摘要，双二进制随 utc-client 签名打包，macOS 两个文件均验签 |
| mynet_ctl | 3fff8a4e9fa664b6618e245b418a5d24eceb725e | SQLite 隔离回归 31 项 533 断言，含暂停后恢复、已撤销项不复活及旧快照字节不变 |

### 实机和产物

- Linux Lite 安装 tx-fc6c43f44ccb4bffcb40497c。UTC 启停状态自动化回归通过，实际通信联调与升级期间保持活跃分开记录。
- OpenWrt r155 23.05.6 / 24.10.8 在低空间拦截时 PID 保持 2092 / 2566，释放空间后升级成功，均返回 HTTP 200。25.12.6 的 apk 报 pre-upgrade 空间不足后仍调用 post-upgrade，服务发生重启，原代际保持不变。实验 r156 不进入发布。
- macOS Desktop 最后一批实装、GUI、UTC 双程序签名和帮助、单升、防降级、回滚通过。原服务哈希和 HTTP 200 复核通过。pkg 外层仍未签。
- Windows Desktop 最后一批 NSIS 返回 0，GUI 正常。PowerShell 将 utcd 帮助的 stderr 当作错误，终止了该轮后续测试。恢复时发生目录占用，原目录被嵌入测试目录，已停服并将原目录移回。核对原目录、配置、SCM Auto 路径、原二进制和 HTTP 200，确认无残留 active/current/orig1。直接从测试代际复核 UTC 两个文件 SHA256 与锁文件一致，帮助均退出 0。使用此前 GUI 批次已通过的占用升级和回滚证据，不重复整包安装。
- 100.20 目录 /opt/mynet-club/.pu26-0121988/mynet_desktop/dist。以下四个介质校验值为候选记录，Lite 两档本轮仅重打包。

| 文件 | SHA256 |
|---|---|
| mynet_darwin_arm64_v0.5.0-rc.15.pkg | 3608fdd66281c6e14b7ff06b5cfa82c9f194d70350f3335264f07717145e0202 |
| mynet-lite_darwin_arm64_v0.5.0-rc.15.pkg | e75a0f12bfe0ad99f74d7d1bba733c9655ea28883f87346faa2c7a01d2b7e096 |
| mynet_windows_amd64_v0.5.0-rc.15.exe | b712340fda832abfa11b3a82f9b7b89357360d103f536ea88917cb86b73b8240 |
| mynet-lite_windows_amd64_v0.5.0-rc.15.exe | 3d69a64c8d72ecd818bd486f2d7ec6b43394ca9f39a12bca62f63a17c8e5a283 |

线上 Linux CLI beta 清单仍匹配 RC.14。现有 package-beta.yml 只接受 Linux CLI。桌面原生安装器包含壳，但 package-release-v2.py 的组合基线还要求壳独立构建身份，目前 mynet-pack 无壳产品输出。上述实装结果不等于多端 v2 组合发布验收。
