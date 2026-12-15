---
title: TCP 隧道链路故障经验资料（GRO 校验和 / PMTU / BBR）
version: 1.0.0
updated_at: 2026-12-15
security_class: public   # 可公开分发；蒸馏入 tips-kb 时内网地址与主机名一律脱敏
---

# TCP 隧道链路故障经验资料（GRO 校验和 / PMTU / BBR）

> 整理日期：2026-12-15
> 涉及案例：2026-12-15 VM100 GRO 校验和问题、2026-12-15 VM100 PMTU/MSS 问题、2026-11-23 UTC 四节点 BBR 调优。
> 适用范围：GNB/mynet 隧道、WireGuard、TUN/TAP 虚拟网络、Linux/OpenWrt 转发网关、跨网 TCP 性能。

---

## 0. 排查总纲（先取证，再对症）

TCP 经隧道/转发网关出现“偶发卡、TLS 失败、单向极慢”时，按层排查，避免一上来改应用或显示配置：

1. **分清方向和大小**
   - 必须分别测 `A → B` 与 `B → A` 吞吐，不能只测一个方向。
   - 测小包（ping、小 curl）和大响应（TLS 证书、tarball 下载）两种场景。
2. **抓包看真实报文**
   - 在**接收侧或被怀疑的中间设备**看：`tcpdump -i <if> -n -vv -s0`。
   - 注意：发送侧本机抓包看到 TCP checksum incorrect 可能只是网卡 checksum offload（硬件发出去前才补全），**不能据此下结论**；接收侧/中间 TUN 上仍 incorrect 才是真丢包点。
   - tcpdump 重定向到文件时用 `-c N` 等自然退出，避免进程被杀导致缓冲未 flush。
3. **对照实验定位边界**
   - 同路径换源主机（容器 vs 物理机）。
   - 换出口网关（如 `.2` vs `.1`）。
   - 开/关单项 offload 或临时移除单条 nft 规则，做完立即恢复。
4. **常见命令**
   ```bash
   # MTU / 路由 / PMTU 缓存
   ip link show <if>
   ip route get <dst>                # 留意 "cache expires ... mtu 1400"

   # 网卡 offload
   ethtool -k <if> | grep -E 'generic-receive-offload|generic-segmentation-offload|tcp-segmentation-offload|large-receive-offload|rx-gro|rx-checksumming'

   # 吞吐拆分（curl 指标）
   curl -sS -o /dev/null --connect-timeout 3 --max-time 8 \
     -w 'http=%{http_code} ip=%{remote_ip} dns=%{time_namelookup} conn=%{time_connect} tls=%{time_appconnect} total=%{time_total}\n' \
     https://example.com/

   # 校验和 / 丢包
   tcpdump -i utun4 -n -vv -s0 -c 20 'tcp port 443'

   # 拥塞控制状态
   sysctl net.ipv4.tcp_congestion_control
   ss -ti dst <dst>
   ```

---

## 1. 案例一：GRO → GSO 大包进 TUN，TCP 校验和损坏（2026-12-15）

### 现象
- 家侧 Mac 经 mynet/gnb 隧道 `utun4`（10.182.236.181，MTU 1400）访问公司物理机 `192.168.100.240`（Mac mini）屏幕共享：**很慢且发虚**。
- 本机 → `.240` 20MB ≈ 6.8MB/s；`.240` → 本机 20MB ≈ **74KB/s**（1MB 要 13~32 秒）。
- ping 14ms、0 丢包；UDP 1372 字节连发 2000 个 0 丢包；与 BetterDisplay/MTU 无关（Mac mini 实际按本机通告 MSS 1360 发包，总长 1400）。

### 取证过程
1. 在本机 `utun4` 入向抓包，看到来自 `10.182.236.184` 的 `.240` TCP 大数据包：
   - `cksum 0xf444 (incorrect -> ...)`
   - IP id 递增 0,1,2…，TTL 63/64 交替。
   - 本机内核丢弃这些坏包，ACK 显示 SACK 大段空洞，TCP 疯狂重传。
2. 同尺寸来自容器 `.20` 的包 `cksum ... (correct)`，走同一隧道正常。
3. 在公司网关 VM100 `.2`（ImmortalWrt + mynet/gnb）抓 `br-lan` / `gnb_tun`：
   - `br-lan` 收到 `.240` 的包被合并成 `length 2748` 的 GSO 超包（partial checksum `0x226f incorrect`）。
   - 经 NAT 送进 `gnb_tun` 后变成 `cksum 0xf444 (incorrect)`。
4. 对照：
   - `.240 → 公网` 9MB/s（走默认网关 `.1`，不进 `gnb_tun`）。
   - `.240 → .3` 同网段二层 111MB/s（不经 VM100）。
   - `.20/.3` 是 PVE 上的容器，软件计算校验和，经 `gnb_tun` 无此问题。

### 根因
- VM100 的 virtio 网卡 `eth0` 开启了 **GRO**（`generic-receive-offload`）。
- `.240` 是物理机，包经 PVE 物理网桥进入 VM100；GRO 把多个 TCP 段合并成 GSO 超包（skb 带 CHECKSUM_PARTIAL 标志）。
- 路由器角色把包 NAT 后转发进 `gnb_tun`（TUN 设备，MTU 1400，交给用户态 mynet/gnb 再封装）时，分段/转交前**没有把每个小段的 TCP 校验和正确补全**，导致接收端本机校验失败丢包。

### 修复
在 VM100 上关闭 `eth0` 的 GRO 类 offload，并持久化到 `/etc/rc.local`（原文件备份 `/etc/rc.local.bak_20261215`）：

```bash
/usr/sbin/ethtool -K eth0 gro off rx-gro-hw off rx-gro-list off 2>/dev/null
```

### 验证
- 本机 `utun4` 抓包：`.240` 数据包 `cksum ... (correct)`。
- `.240 → 本机` 20MB：**2.08s**（约 10MB/s，修复前 282s / 74KB/s）。
- `本机 → .240` 20MB：**2.93s**（约 7MB/s）；双向 SSH 20MB 均约 2.9s。
- `LRO` 本身 `off [fixed]`；`GSO/TSO` 属发包方向，保持开启即可（关闭会拖慢 VM100 自身出向流量）。
- 临时诊断装的 tcpdump 已 `apk del tcpdump libpcap1` 清理。

### 从本案带走的经验
- “ping 正常、小包正常、大流量单向极慢 / 画面发虚”要优先怀疑 **路径 MTU、TCP 校验和、GRO/GSO 跨 TUN 转发**，而不是显示软件。
- OpenWrt/ImmortalWrt 做**路由器转发进 TUN** 时，`virtio eth0` 的 GRO 是高风险组合；必要时关闭 GRO 类 offload。
- 区分四个概念：
  - TSO/GSO：发送方向，把大块交给内核/网卡拆段。
  - GRO：接收方向，把同流多段合并成大包。
  - LRO：硬件层接收聚合（virtio 上通常 fixed off）。
  - checksum offload：校验和延迟到网卡/内核出向口补全，跨用户态 TUN 时容易在边界遗漏。

---

## 2. 案例二：PMTU 黑洞 + 网关缺 MSS clamp（2026-12-15）

### 现象
- `192.168.100.20`（build 机，GitHub Actions runner）访问 GitHub **阵发性卡顿**：
  - `git`：`unable to access 'https://github.com/...': Recv failure: Connection reset by peer`
  - Actions runner：`Failed to download action 'https://codeload.github.com/...' ... HttpClient.Timeout of 100 seconds elapsing`
  - curl 访问 GitHub 偶发首次连接超时，重试/新连接又能通。
  - 一天 18 个 worker 日志中 6 个出现 action 下载 100s 超时，5 个出现 git connection reset。

### 取证过程
1. `.20` 默认网关是 VM100 `.2`；VM100 上 `mynet_proxy` 集合命中 GitHub 等境外 IP → mark `0xc8` → `ip rule` 查 table 200 → `default via 10.182.236.180 dev gnb_tun`（MTU 1400）。
2. 对**新目标 IP**重复测试：
   - 首次连接失败（3s/8s 超时，conn=0），第二次立刻成功。
   - 修复前 `.20` 上 `ip route get 20.205.243.168` 出现 `cache expires 478sec mtu 1400`（约 10 分钟后过期 → 再次复现）。
3. 抓包：
   - `.20` SYN 通告 `mss 1460`；包出 VM100 `gnb_tun` 前是 1500 字节大包。
   - GitHub 返回的 TLS 证书等 1500 字节包在 `gnb_tun`（MTU 1400）处超限被丢 → TLS/HTTP 卡住。
4. 对照：
   - 临时把 `.20` 默认网关改到 `.1` 直连：120/120 成功。
   - 走 `.2`：约 1~3% 新连接失败（`curl` 60 次 1 失败、120 次 3 失败等）。
   - 用容器 `.3`/VM100 自身直连（`.1`）也正常。
5. 检查 VM100 `/etc/config/firewall`：
   - `wan` zone 有 `option mtu_fix '1'`；
   - `mynet` zone 只有 `masq '1'`，**缺少 `mtu_fix`**。
6. 临时关闭 VM100 flowtable offload（`flow add @ft`）后失败率不变 → 排除 flowtable。

### 根因
- 客户端 `.20` MTU 1500，SYN 通告 MSS 1460。
- 转发路径 VM100 → `gnb_tun` MTU 1400，**没有对 SYN 做 MSS clamp**；服务端回的大包（TLS 证书等）进入 `gnb_tun` 被丢弃。
- 客户端依赖 PMTU 学习缓存（`mtu 1400`）临时规避；缓存过期后遇到新 GitHub CDN IP 再次触发黑洞 → 阵发性故障，影响 CI runner 下载 action / git clone。

### 修复
在 VM100 给 `mynet` zone 开启原生 `mtu_fix`（先备份）：

```bash
cp -a /etc/config/firewall /etc/config/firewall.bak_20261215_mtu
uci set firewall.@zone[2].mtu_fix='1'
uci commit firewall
/etc/init.d/firewall reload
```

fw4 自动生成 MSS clamp 规则（`gnb_tun` 出口/入口）：

```nft
oifname "gnb_tun" tcp flags & (fin | syn | rst) == syn tcp option maxseg size set rt mtu
iifname "gnb_tun" tcp flags & (fin | syn | rst) == syn tcp option maxseg size set rt mtu
```

### 验证
- `.20` 上 `ip route flush cache` 清空 PMTU 缓存；
- 抓 VM100 `gnb_tun`：`.20` 的 SYN 已被改为 `mss 1360`；
- 连续 40 次 GitHub / codeload 请求 **40/40 成功**，且不再生成 `mtu 1400` 的 PMTU 缓存；
- 临时 tcpdump 已清理；`.20` 默认网关维持 `.2` 不变。

### 从本案带走的经验
- “能 ping、能建连，但大响应/TLS/下载偶发卡死”是 **PMTU 黑洞 / MSS 未 clamp** 的典型特征。
- 排查时看 `ip route get <dst>` 是否出现 `cache ... mtu 1400`（修复前会有，修复后无）。
- 网关做隧道转发（TUN MTU 小于对端网卡）时，要确认防火墙 zone 或 nft 规则对 **双向 SYN** 做 MSS clamp（`mtu_fix '1'` 或 `tcp option maxseg size set rt mtu`）。
- 不要只凭“重试能通”当作偶发网络抖动；重试成功可能只是 PMTU 缓存被短暂学习。

---

## 3. 案例三：BBR + TCP_NODELAY 应对跨网丢包（2026-11-23）

> 原始记录：`mynet_utc/docs/productization/UTC_FOUR_NODE_BBR_TUNING_20261123.md`（tag `utc-4node-bbr-100g-20261123`）。

### 现象
- 晚高峰 `.181` ping `192.168.8.1` 出现 270~944ms 毛刺；跨网播放 `192.168.8.248` 视频卡死。
- `n178`（移动）直连 `.4` Edge（联通）物理裸 ping 丢包 **20%**；`.4` 上 `ss -ti` 重传/乱序率 20%~27%；联通↔联通 `n182 ↔ .4` 0% 重传、RTT 4.9ms。
- 发送端 `n178` 和 `.4` 都跑 `cubic`，跨网丢包后拥塞窗口塌缩、`Send-Q` 长期塞满 59,040 B；且已接受/拨号的 TCP 连接未开 `TCP_NODELAY`。

### 修复
1. 控制/数据通道补齐 `TCP_NODELAY`（`edge_listener.c`、`access_session.c`、`apps/utc-edge/main.c`，commit `a6302e9`）。
2. 全链路启用 **TCP BBR**：
   - 节点：PVE 宿主机、`.4` Edge、`n178`（`kmod-tcp-bbr 6.6.141-r1`）、`n182`（`kmod-tcp-bbr 6.6.73-r1`）、`n184`（6.12.1）。
   - 持久化：`/etc/sysctl.d/99-utc-bbr.conf`（`net.core.default_qdisc=fq` + `net.ipv4.tcp_congestion_control=bbr`）与 `/etc/modules-load.d/utc-bbr.conf`（`tcp_bbr`）。
   - 安装/升级脚本内置 BBR 启用（`scripts/packaging/{common,install,upgrade}.sh`、`packaging/openwrt/install.sh`，commit `4270ca1`）；容器/内核无 `tcp_bbr` 模块时只告警不阻断。

### 验证
- `sysctl net.ipv4.tcp_congestion_control` 全链路为 `bbr`。
- 高清视频 `192.168.8.248 → n178 → .4 → n182` 流畅播放，3s 采样约 21.5 Mbps；`ss -ti` `delivery_rate` 29.6Mbps / 423Mbps；Edge 累计转发 332,310 帧，`dropped=0`。

### 从本案带走的经验
- 跨运营商链路有物理丢包时，**cubic 会把丢包当拥塞导致窗口塌缩**；BBR 基于带宽/时延估计，能显著改善高丢包长肥管道吞吐。
- 启用 BBR 的持久化两件套：`tcp_bbr` 模块加载 + `fq` qdisc + `tcp_congestion_control=bbr`。
- 大流量 RPC/流式传输还应同时开 `TCP_NODELAY`，避免 Nagle 与小包延迟叠加。
- 容器内看不到 BBR 时，先在宿主机 `modprobe tcp_bbr` 并持久化。

---

## 4. 速查清单

| 症状 | 优先怀疑 | 关键证据 / 命令 |
| --- | --- | --- |
| 单向大流量极慢、画面发虚、ping/小包正常 | GRO/GSO 跨 TUN 校验和、MTU | 接收侧 `tcpdump -vv` 看 `cksum incorrect`；`ethtool -k` 看 GRO |
| 能 ping、TLS 偶发超时、重试能通、git reset | PMTU 黑洞 / 网关无 MSS clamp | `ip route get <dst>` 看 `mtu 1400` 缓存；`gnb_tun` MTU；防火墙 zone `mtu_fix` |
| 跨网高丢包链路吞吐塌缩、Send-Q 塞满 | cubic 拥塞控制 / Nagle | `ss -ti` 看重传率、cwnd、delivery_rate；`sysctl tcp_congestion_control` |
| 只影响物理机、不影响同网段容器 | 物理网卡/GRO/转发边界 | 同路径换主机对照；抓 PVE bridge/网关 `br-lan` 与 TUN |

## 5. 相关文档

- 公司网络与 VM100/GNB 现场记录：运维仓 `inventory/prod/network.md`、`docs/gnb-mtu-observation.md`
- 通用排查命令：运维仓 `docs/troubleshooting.md`
- BBR 原始记录：`mynet_utc/docs/productization/UTC_FOUR_NODE_BBR_TUNING_20261123.md`
