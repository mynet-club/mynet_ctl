# 节点双状态模型架构规范（Device Status vs. Connection Status）

> **永久架构原则**：**设备状态是节点属性，连接状态是节点之间的关系。**
>
> 生效版本：2026-12-22（跨 `mynet_gnb` / `mynet_agent` / `mynet_api` / `mynet_gui` / `mynet_openwrt` 统一口径）

## 1. 核心原则

MyNet 严禁混用“设备管理服务状态”与“本机到对端的数据面连接状态”：

1. **设备状态（Device Status）** 描述目标节点自身 MyNet 管理服务（`mynetd`）的生命周期与心跳状态，属于目标节点的固有属性，不同观察者看到的结果原则上一致。
   - 禁止通过本机 GNB 是否直连、延迟、路由状态反推或覆盖设备状态。
   - 禁止仅凭心跳离线、缺少 `machine_id` 或字段缺失直接判定为 `unmanaged`；信息不足时必须降级为 `unknown`。
2. **连接状态（Connection Status）** 描述**特定本机观察者（`localNodeId`）到目标节点（`remoteNodeId`）之间**的数据面链路状态，属于有向关系。
   - 同一目标节点对观察者 A 可以是 `direct`，对 B 可以是 `relay`，对 C 可以是 `disconnected`。
   - 禁止将单个观察者测得的连接状态写成目标节点的全局状态。
   - 禁止通过云端心跳在线与否直接推断本机数据面是否连通。
   - 禁止仅凭 `routed === true`、`latency_ms > 0`、历史连接记录或存在虚拟 IP 判定已连接。
3. **独立维度正交维护**：绑定状态、授权状态、好友关系、启用/禁用状态、设备类型、管理能力、本机组网运行状态、内核路由安装状态、服务端口可用性均独立维护，按业务场景组合判断。

## 2. 统一数据模型

### 2.1 设备状态（云端 `mynet_api` 为权威数据所有者）

```ts
type DeviceStatus = 'online' | 'offline' | 'unmanaged' | 'unknown'

interface DevicePresence {
  nodeId: string
  deviceStatus: DeviceStatus
  lastHeartbeatAt: number | null     // Unix 秒；无心跳或未托管时为 null
  managementSupported: boolean | null // true=已托管, false=未托管(纯GNB等), null=未知
}
```

| 枚举 | 中文 | 识别依据（`Node::resolveDevicePresence()`） | 颜色 |
|------|------|------|------|
| `online` | 在线 | 存在托管证据（`machine_id` / `last_seen` / `node_app_version` / `device` 关联）且 `node_status == 2` 且心跳在 180 秒窗口内 | 绿色 |
| `offline` | 离线 | 存在托管证据，但心跳超时或未在线 | 灰色 |
| `unmanaged` | 未托管 | 无托管证据，但明确具备纯组网配置证据（无 `machine_id` + 已有 `node_ip` + `node_status >= 1` + 已生成密钥或旧版直配） | 中性灰 |
| `unknown` | 未知 | 缺少可靠依据（如未完成配置 `node_status == -1` 或上游字段缺失） | 中性灰 |

### 2.2 连接状态（本机 `mynet_agent` / GNB 为权威数据所有者）

```ts
type ConnectionStatus = 'direct' | 'relay' | 'disconnected' | 'connecting' | 'unknown'

interface ConnectionPresence {
  localNodeId: string
  remoteNodeId: string
  connectionStatus: ConnectionStatus
  latencyMs: number | null          // 仅 direct 且测得正值时提供（ms）；其余为 null
  lastConfirmedAt: number | null    // 最后一次有效链路收包确认时间（Unix 秒）
  observedAt: number | null         // 本次采集时间（Unix 秒），严禁替代 lastConfirmedAt
  routed: boolean | null            // 内核路由安装状态（独立维度）
}
```

| 枚举 | 中文 | 数据面判定依据（`mynet_agent/mynet/driver/gnb.go`） | 颜色 |
|------|------|------|------|
| `direct` | 直连 | 本机 GNB 运行中，且 `gnb_ctl` 输出的 `addr4_update_ts_sec` / `addr6_update_ts_sec` 在 75 秒新鲜窗口内 | 绿色 |
| `relay` | 中继 | 本机 GNB 运行中，无有效直连但 `relay_rx_ts_sec` 在 75 秒新鲜窗口内 | 蓝色 |
| `connecting` | 连接中 | 本机 GNB 正在建立连接但尚未收到有效收包确认 | 黄色 |
| `disconnected` | 未连接 | 本机 GNB 停止，或历史直连/中继时间戳超出 75 秒窗口（自动清除残留延迟与确认时间） | 灰色 |
| `unknown` | 未知 | 本机 API 失败、无法获取可靠数据面快照或当前观察者尚无该对端记录 | 中性灰 |

## 3. GNB 数据面新鲜度与生命周期协议

- 依据 `mynet_gnb/src/gnb_node_worker.c`：
  - `GNB_NODE_PING_INTERVAL_SEC = 37`
  - `GNB_NODE_UPDATE_INTERVAL_SEC = 37 * 2 + 1 = 75`
- 统一新鲜度窗口为 **75 秒**（允许 **5 秒** 时钟微偏，常量 `GNBLinkFreshnessWindowSec = 75` / `DEFAULT_LINK_FRESHNESS_SEC = 75`）。
- 严格区分四个时间戳：`observed_at`（采集时间）、`last_confirmed_at`（数据面最后有效收包时间）、`last_heartbeat_at`（云端控制面心跳时间）与业务通信时间。
- 前端连接缓存采用 `ConnectionPresenceStore`：
  - 以 `localNodeId` 隔离不同观察者上下文，防止身份切换导致缓存污染；
  - 使用单调递增 `requestSeq` 丢弃晚返回的旧异步响应；
  - 本机 API 失败时置采集状态异常（返回 `unknown`），绝不将远端设备批量标记为离线；
  - 云端 API 失败时绝不清除本机已确认的有效连接状态。

## 4. 功能可用性门禁规范

- **网络访问类**（Ping / SSH / RDP / SMB / 浏览器 / 虚拟 IP / 数据面文件传输）：通过 `canAttemptNetworkAccess()` 判断，仅依赖目标虚拟 IP、访问授权与本机网络能力；**严禁仅因 `deviceStatus` 为 `offline` / `unmanaged` / `unknown` 而禁用**。
- **远程管理类**（远程桌面托管发起 / 远程配置同步 / 远程升级 / 远程重启 / 托管诊断）：通过 `canUseManagementService()` 判断，要求目标节点 `deviceStatus === 'online'` 且支持管理服务。

## 5. 向后兼容策略

- `mynet_api`：所有节点与好友接口以**增量字段**输出 `device_status`、`management_supported`、`last_heartbeat_ts`、`device_presence`，完整保留既有 `node_status`、`recently_online`、`status` 字段。
- `mynet_agent`：`/api/v1/node-status` 增补 `driver`、`observed_at`、`link_freshness_sec` 及每条 peer 的 `local_node_id`、`connection_status`、`last_confirmed_at`、`observed_at`，完整保留既有 `link`、`latency_ms`、`routed` 字段。
- `mynet_gui` & `mynet_openwrt`：优先消费新权威字段，缺省时按统一解析器回退兼容旧版 `mynetd` 与旧版云端 API。
