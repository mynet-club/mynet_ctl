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
| `unmanaged` | 未托管 | 无托管证据，但明确具备纯组网配置证据（无 `machine_id` + 已有 `node_ip` + `node_status >= 1` + 已生成密钥） | 中性灰 |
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
| `direct` | 直连 | 本机 GNB 和 TUN 可用，对应地址族有直连 PONG 标志，且 `gnb_ctl` 输出的 `addr4_update_ts_sec` / `addr6_update_ts_sec` 在 75 秒新鲜窗口内 | 绿色 |
| `relay` | 中继 | 本机 GNB 运行中，`relay_rx_ts_sec` 在 75 秒窗口内且晚于最后有效直连确认，时间相同时保留直连 | 蓝色 |
| `connecting` | 连接中 | 仅在驱动明确报告建立过程时使用，缺少观测不能推断正在连接 | 黄色 |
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

## 6. 跨端实现与评审要求

### 6.1 身份与证据

- 节点 ID 按字符串传递。连接索引至少包含观察者、目标 ID，跨账号、租户、网络或驱动实例共享缓存时还须包含相应作用域。切换上下文时废弃旧请求，注销时清理作用域内的缓存。
- 快照与当前身份冲突、行内观察者与快照不符时，不能向当前观察者发布该链路。双方均有目标 ID 时必须相同。仅旧数据一侧缺 ID 时允许在同一快照内按唯一虚拟 IP 匹配。重复 IP、地址复用或冲突均不得继承旧连接、延迟和确认时间。
- 云端详情、自有列表、单好友与批量好友查询必须携带一致的托管证据。Laravel 显式选择列时先调用 `select`，再调用 `withExists(['keys', 'device'])`。管理记录或历史心跳优先于纯组网推断。仅缺机器标识且已分配 IP 时，旧客户端无法确认托管类型，应显示未知。
- 自身行 `is_self=true` 的 `local` 是展示标记，不计入对端。旧版 ctl 无接收时间戳时只沿用驱动已有 PONG 兼容判定，不补造确认时间。旧 Agent 仅有 `link` 时允许使用本次成功采集结果，采集失败后不继续显示旧直连。
- 本机 `node-status.peers[]` 由本机链路解析器处理。云端链路快照的 `peer_id / conn_type / seen_at` 只适用于该快照声明的观察者。两类数据禁止互换解析器。重试、切页和刷新不得把采集时间写成收包时间。

### 6.2 展示与操作

分别显示「设备状态」「连接状态」。紧凑布局突出连接方式和有效延迟，辅助提示解释管理服务状态。设备在线、离线、未托管、未知分别计数，已连接仅统计直连与中继。先按对应维度筛选，再分页。禁止用“非在线”统计离线，禁止用两维逻辑或生成新的通用在线值。

网络操作允许主动建链。直连不保证目标端口、路由或授权有效。管理操作仍须校验管理能力、控制通道、账号权限及既有离线队列规则。删除、解绑、备注、授权等云端操作遵守各自业务约束。状态字段不能授予权限。

### 6.3 最小回归矩阵

| 输入或事件 | 设备状态 | 当前观察者的连接状态 |
|---|---|---|
| 有历史心跳但已超时，直连确认有效 | 离线 | 直连，延迟有值才显示 |
| 明确纯组网设备，有效中继 | 未托管 | 中继，不沿用直连延迟 |
| 管理心跳有效，链路过期 | 在线 | 未连接 |
| 本机 API 失败、快照不可用 | 保留独立云端判断 | 未知，清除展示的旧延迟 |
| 本机明确停止 | 保留独立云端判断 | 未连接 |
| 云端不可用且无有效管理证据 | 未知 | 保留本机有效链路 |
| 同一目标在 A 直连、B 中继 | 相同管理证据得出相同结论 | A、B 分别保持各自结果 |
| 地址复用、旧请求晚到 | 只采用当前节点证据 | 丢弃冲突证据，无其他观测时未知 |

评审同时覆盖 75 秒边界、休眠恢复、老版本字段缺失、选中本机时的后台更新及列表实际渲染。现场案例只作回归输入，禁止按具体节点名、IP 或 ID 编写业务分支。
