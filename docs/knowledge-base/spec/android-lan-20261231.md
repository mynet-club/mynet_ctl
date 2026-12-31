# Android 局域网发现与三端实测 · 2026-12-31

Mac .181、Android .187、iPhone .194 均为虚拟地址尾号。Android 为小米 15S Pro、Android 17，Wi-Fi 地址尾号 .171。设备的智能分流模式与 Probe 关闭状态保持原样。

## 故障复核

旧版 10773 的 Wi-Fi 地址可达 3/3，首次虚拟地址 0/3，随后双向各 0/5。后续重查发现 VPN 承载由 LTE 变为经校验的 Wi-Fi。未手动重连，旧版在安装前已双向各 5/5。缺少故障瞬间逐包路径和连续切网记录，无法认定唯一根因。手机 8096 接口连接失败不作为业务丢包依据。原始摘要在 /private/tmp/mynet-triage.nlx6hkzk/summary.json。

## 改动和适用条件

- GNB 工作树基于 7986567。Android 通过平台驱动调用原有 VPN 套接字保护回调，接收 LAN2 定向广播，并检查 Wi-Fi 接口、同网段私网地址、TTL=1、声明的来源、节点授权和签名。用受保护的 UDP 套接字核对实际选路源地址。
- 复用 gnb_lan_hint.h 的双广播判据，同一来源地址、端口和 MAC，时间戳递增，间隔 3–14 秒，新鲜度 5 秒。用广播内的业务端口发原生签名 PING。每对端至少间隔 10 秒，已有新鲜同地址 PONG 时跳过。保留原有短期地址候选。
- Android 只接收广播，不合成 MAC、不直接写路由、不授予严格 LAN 标记。两个都不发广播的手机不能仅靠此机制互相发现。受管路径和强制中继不参与。
- 两批同签名测试 APK 均为 10777，采用本机指定 GNB 工作树覆盖 Android 原固定版本 ad853e9。测试没有更新版本钉扎，常规构建仍需纳入这些改动及新增头文件。保留 UTC、传输功能和原应用数据。没有发布。

## 两次装机

1. 首包 8aefee3a，8998 正在监听，但 UI 显示可选 Probe 未启用，代码额外要求存在 Probe 实例，未触发挑战。Mac 与 Android 双向各 5/5，Mac 到 iPhone 5/5，Android 到 iPhone 2/5。Mac 侧捕获手机局域网 UDP 入站 13、出站 0，未证明双向物理直达。见 /private/tmp/mynet-postinstall.zrfgta3_/summary.md。
2. 修正版 bbaf59a0，移除 Android 对可选 Probe 实例的前置依赖，保留 lan_allowed 的策略条件。应用启动后记录一次已验证的 Wi-Fi 广播对、两次签名挑战。此日志本身不证明三端直连。见 /tmp/mynet-android187-probe-build.1SvUfE/INDEX.md。

## 修正版实测

08:07–08:08，Mac 到 Android、Android 到 Mac、Mac 到 iPhone 各 5/5。Android 到 iPhone 预热 3/3，随后 5/5。Android 到 Mac 的一次性 HTTP 请求收到 200 和唯一标记。iPhone 主动访问 Mac 的独立测试也获得 200，确认来源 .194。首轮 iPhone 到 Android 的 Safari 请求没有到达一次性监听器。手机间回显只能说明虚拟网络可达。

- /private/tmp/mynet-postinstall.fwk97456/summary.md 记录 Mac 的 Wi-Fi 接口与 Android 局域网 IP 之间 189 出、184 入 UDP 包，包含后台流量。此表的 GnbLan 正则计数不采用，以直接按 PID 过滤的日志为准。
- /tmp/iosmac-cross.gHQu9cjo/INDEX.md 和 /tmp/iosandroid-cross.Hn0fcybz/INDEX.md 分别为两次 Safari 业务记录。
- /tmp/mynet-android187-monitor.lBBG0E/INDEX.md 记录约 123 秒含流量窗口。挑战数保持 2，8998 收包队列与 socket drops 起止均为 0。应用进程消耗 CPU 6.31 秒，约为单核 5.1%，RSS 增加 7404 KiB。这是应用整体的短时数据，不能据此推断发现机制的能耗、空闲开销或长期内存增长。

### 反向业务与切网边界

复测时用 ss 确认 Android 临时服务只绑定 .187，每次更换随机路径。Mac 到 Android 的请求收到 HTTP 200 和预期正文。iPhone 到 Android 的 Safari 请求匹配独立路径，Android 发出 HTTP 200，设备工具无法读取 iPhone 的响应正文。监听器已退出。见 /tmp/iosandroid-cross-followup.TqFBdH/INDEX.md。

故障前的系统日志已滚动清除，最早可读记录为 08:00:01。全局移动数据开关为关闭状态，没有更改开关或强制断开 Wi-Fi。现有记录只证明承载曾变化，无法还原当时丢包的完整因果链。见 /tmp/mynet-android187-old-timeline.7Ew4M4。

### 构建与回归入口

本次 Android 99258c5 使用受控编译机的独立目录构建，签名沿用现装测试机的证书。最终测试 APK SHA-256 为 `bbaf59a04b8a60fab06c7e4ab318ee7c5e1363315cc4fabbc61f472ac9acb00b`。编译机临时目录已清理。GNB 变更入口为 src/gnb_lan.h、src/gnb_lan_platform.h、src/gnb_lan_hint.h、src/gnb_node_worker.c、mynet/platform/android/gnb_android.h 和 gnb_drv_android.c，驱动回归见 tests/test_android_driver.c。

最终回归见 /tmp/gnb-finalcheck.Mxj0DI/INDEX.md。16 个测试程序通过。macOS 上的 Android 宏夹具直接调用 lan_probe_beacon，未启用 Probe 时仍能挑战过期候选，同 IP 且 IPv4 PONG 新鲜时对端端口不同也不会重复发送。

### 物理路径

08:19 的补测使用 5 种长度和不同填充模式，Mac 到两部手机各 5/5。与 Mac GNB 实际 UDP 套接字组、物理 Wi-Fi 接口和隧道时序对照，Android 第一笔有与回显紧密对应的双向 76 字节 UDP，支持该笔局域网直达。其他 9 笔没有充分外层证据，不判断经网关或直达。前面只筛 9018 或 9016 的记录不足以判定业务路径。两部手机间未取得双端物理抓包。见 /private/tmp/mynet-feature-pattern.20261231T081902/summary.json。
