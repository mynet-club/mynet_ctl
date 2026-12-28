# Mynet macOS 0.5.0-rc.22 发布记录

2026-12-28，beta 渠道，仅 darwin/arm64 和 darwin/amd64。用户确认此次 macOS 对外分发已获完整集成代码授权。构建机 192.168.100.20，发行目录 /opt/mynet-club/artifacts/v2-beta/mac-rc22-dBNSDYnl/finalstage。通过 mynet_desktop/scripts/publish-v2-10020.sh 发布及复核。

## 来源与签名

- mynet_desktop 5f13f676a76d077d8933bde63d5bca729d03e78f，mynet_agent 485c32d73ad37f638cdcf952bc9fbe4145fd0a64，mynet_xfer 3fbae003cfcd6cdb9bd63d5e7b3f44c754f786d7。
- GNB 1.7.0-beta 完整 Probe，mynet_gnb_integration 本地 release/darwin-rc22 提交 3d0ca2f9981b22af956cc299396610b53c8df445，锁定 0023ba69437e70196d595dbf510e39ffdfa2a117，仅 darwin-beta。
- GUI 沿用 rc.20.6（d2ffa215fe7a0dec80bfeb667428c320faa6ea00）。UTC 沿用 1.3.0-rc.17（a9d1be42385159b4ca3988a07576b555e690a81b）二进制，复核后重签，包修订为 1.3.0-rc.17.1。
- 应用和可执行文件使用 Developer ID Application。pkg 有独立 Ed25519 签名，缺 Developer ID Installer 签名和 Apple 公证，首次安装可能被系统拦截。

| 安装文件 | SHA-256 |
| --- | --- |
| mynet_darwin_arm64_v0.5.0-rc.22.pkg | 247f0d6b89b90f62cbfbd3b11fedeb2512eaddeba0648e9f2bcf8a202fd6e96d |
| mynet_darwin_amd64_v0.5.0-rc.22.pkg | 374119d35a0700da3202749788e19b8d84aad9a2fe406e8a2aafb02a63b22bd5 |

## 验收范围

两个架构均展开安装文件，核对架构、代码签名、组件摘要和清单。隔离目录验证六组件安装。以 rc.20 三组件为基线验证升级计划和执行，先将 updater 从 1.1.4 升至 1.1.5，再将 Agent 升至 rc.22、GNB 从 1.6.9.2 升至 1.7.0-beta，第三轮无待更新。服务运行时模拟，Intel 可执行文件通过 Rosetta 检查。未覆盖原生 Intel 硬件、系统服务实机重启及真实网络出口切换。宿主更新使用完整安装包。

## 后续 GUI 和 API 协作

专业模式连线设备、极简模式好友设备行尾提供本机解除入口。我的网络支持选择本人设备和好友设备，仅解除指定设备对。好友设备建联默认不授予网络访问，网络需单独明确授权。此次未发布 GUI 或 API 改动。

## 线上复核

发布脚本在写入索引前对两个完整安装包执行下载摘要比对。发布期间本机 SSH 断开，未取得远端退出码。随后从本机独立回读并逐字节核对六个索引（gnb 24、mynet-agent 31、mynet-desktop 5、mynet-updater 23、utc-client 23、mynet-gui 32）、两个最新及指定序号清单（arm64 4、amd64 2）、11 个去重组件包及对应签名、两份安装包签名。两个 Agent 包使用分段回读。完整安装包公网 HEAD 均为 200，本机第二次整包回读受网络中断影响未完成。

14:24 编译机恢复连接后，使用同一 finalstage 执行只读 verify，退出码 0。确认线上 6 个索引、11 个组件包、2 个清单和 2 个完整安装包全部通过。

## 后续独立 GUI 更新

同日按用户要求单独发布通用 beta GUI 0.5.0-rc.22，提交 335eff936537ce0f024b4aeda98fc6a6bb003493，索引 33，包 SHA-256 d5b9211ae123ed4165957548a375dcb912c1d4f779bfea440ff5e7565f6c3777。575 项测试通过，4 项跳过。线上独立 verify 成功。原安装包未重打，API 未部署，解除操作需服务端支持。
