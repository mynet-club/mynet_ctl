# mynetd Ops 执行器合同（G3.a 冻结稿）

> 状态：**接口冻结**（2026-10-13）。改字段/语义须双侧同步并 bump `ops_schema`。
> 范围：`mynetd/localapi` / `cmd/mynetd` 经 `Server.Ops` 分派到执行器（`mynet` 子命令）。
> 原则：mynetd 在进程内采集节点状态、对端活动、DNS Hook 状态与心跳指标。其余系统操作仍经执行器分派。

本机 `readOps` 对 `node-status --json`、`node-status --json --activity` 和 `proxy dns-hook status` 使用组合根注入的只读函数。成功快照按参数分别复用 1 秒，变更时失效，采集错误不缓存。未注入的伴随服务保留原有 Ops 传输。响应字段和 CLI 合同不变。

## 1. 调用形态

```go
// mynetd/localapi/server.go
Ops func(argv []string) (any, error)
```

| 实现 | 平台 | 行为 |
|---|---|---|
| `defaultExecMynet` | 桌面/Windows | `exec mynet <argv...>`，超时见下 |
| `execMynet`（注入实现） | OpenWrt 及全平台 | 上述三组只读参数、`metrics --json` 及 `proxy exits --json` 精确匹配时在进程内直接采集，绕过 HTTP 快照缓存。其他参数仍执行 `mynet <argv...>` |
| 测试注入 | 全部 | 假 Ops 验超时/非零退出/坏 JSON/部分状态 |

**超时**：按命令分级（`commands.go:16-27` `ExecTimeoutFor`）——默认 **60s**；`service start|stop|reload|restart` **120s**（等驱动 flock）；`update` **15min**。调用方不得假设无限等待。
**退出语义**：`err != nil` ⇒ 失败；`out` 仍带回 stdout/stderr/argv（见 §3）。
**秘密**：argv 中 `--private` / password / token 必须经 `redactArgvAny` 再回显；stdout/stderr 走 `sanitizeWizardOut`。

## 2. 命令面（当前已用 + 冻结新增）

### 2.1 已在 Ops 上（保持词不变）

| argv | 用途 | 消费者 |
|---|---|---|
| `apply --active` / `apply --auto` | 驱动配置应用 | config_api, connect_api |
| `service start\|stop <driver>` | 隧道生命周期 | config_api, connect_api |
| `plugin apply proxy` / `proxy apply` | proxy 投影 | proxy_api |
| `config keys set/show/...` | 节点密钥（stdin 私钥） | wizard, config_api |
| `auth login ...` | 会话（stdin 口令） | wizard |

### 2.2 G3 冻结新增（执行器必须提供，mynetd 只调用）

| argv | 输入 | 输出 JSON（`data` 或 stdout 对象） | 失败语义 |
|---|---|---|---|
| `node-status --json` | 无 | `{state, one_line, process_up, process_pid, tun_iface, tun_up, routes_ok, peers: [...], uptime_sec, mtu, rx_bytes, tx_bytes, ...}`（含 peers/接口统计的合并输出，`mynet/node_status.go:919-921`） | 超时/非零退出/坏 JSON → 明确 error，**不得**编状态 |
| `route exists --dest CIDR` 或 `--host IP` | 目标 | `{exists: bool}` | 无法判定 → error，**不得**当 exists=false |
| ~~`peer-links --json`~~ | — | **未落地**（全仓无实现无调用）；对端链路信息现由 `node-status --json` 的 `peers` 合并给出 | — |
| ~~`iface-stats --if NAME`~~ | — | **未落地**（全仓无实现无调用）；接口统计现由 `node-status --json` 合并给出 | — |

**字段缺失**：JSON 允许省略可选字段；**禁止**用 0/空串冒充「未知」。
**版本**：输出建议带 `"ops_schema": 1`；v1 允许省略，调用方按缺省 1 解析。

## 3. 返回信封（defaultExecMynet）

成功/失败均返回 `map[string]any`：

```json
{
  "argv": ["status", "--json"],
  "stdout": "...",
  "stderr": "...",
  "bin": "/path/to/mynet",
  "error": "exit status 1"          // 仅失败
}
```

HTTP 层（`/api/v1/command`）包装为 `{success, data|message+stdout+stderr+argv}`，argv 一律脱敏。
⚠️ 信封字段以注入实现 `execMynet` 为准（argv/stdout/stderr/error，**无 `bin`**）；只有 localapi 兜底
`defaultExecMynet`（`handlers.go:169-186`）才带 `bin`。

## 4. mynetd 禁止事项（B2）

`cmd/mynetd/**`、`mynetd/**` 不得 import / 传递依赖：

- `mynet` 根包、`mynet/tools`、`mynet/detector`、`mynet/apply`、`mynet/metrics`、`mynet/service`
- `shared/config`
- `gopsutil` / `shirou/gopsutil`

**允许**（有意白名单，与本仓 B2 分叉一致）：

- `mynet/keys`（密钥原语，无系统副作用）
- `mynet/utc/{hub,hubd,nodedesc}`（UTC hub 通信库，非系统能力；mynetd 承载 hub 面）
- `shared/creds`（会话/凭证原语）
- `mynetd/commands`（纯词表）

**只读采集豁免**：仅 `cmd/mynetd/runtime_status.go` 可通过 B2 行级标注引入 `mynet` 根包，绑定 `NodeStatusJSON`、`DNSHookStatusText`、`MetricsJSON`、`ProxyExitsJSON`、`ConfigIdentityJSON`、`ConfigStatusJSON`、`ConfigRuntimeJSON`、`ConfigFormJSON`、`DomainBaselineJSON` 和 `GatewayDNSStatusJSON`。采集可读取 PID、系统指标、网卡、路由和对端状态，不得调用命令分派入口或修改系统。GNB 对端状态只读解析本机 `gnb.map`，文件缺失、不可读或布局不兼容时保留可独立获取的接口状态，不回退到 `gnb_ctl`。出口快照只读本地配置与驱动状态，不触发迁移或后台探测写入。配置身份、运行形态、网关和域名状态由精确参数匹配的只读快照返回，保留原有字段，禁止调用配置写入、同步、刷新和凭据续期。mynetd 启动时按安装目录缓存机器标识，Windows 使用原生注册表接口，macOS 使用 IOKit，Linux/OpenWrt 读取系统文件或网卡。保留独立身份优先级，云端确认且本地提交成功后同步更新缓存。此例外不适用于 `mynetd/localapi`。

**组合根豁免**：`cmd/mynetd/main.go` 允许 import `shared/config` 仅用于 wiring
（ProxyLoad/Save 等注入源构造），行级标 `GUARD-OK <原因>`；guard B2 全量扫
（含存量），豁免行进审计日志。意图状态（var/tunnel-state.json）唯一读写口 =
`shared/tunnelstate`（写者：执行器 `mynet service start|stop` 与 localapi 命令面；
读者：mynetd 开机恢复）。开机恢复流程仍通过以下方式判活：读取 `mynet service status` 退出码。
- 经 `Ops` 注入的执行器调用

**迁移前已知违例**（G3.b 清单）：

| 位置 | 违例 | 归属 |
|---|---|---|
| `mynetd/localapi/node_status.go` | `mynet/driver`、`exec`（ps/ifconfig） | → `status --json` / `peer-links` / `iface-stats` |
| `mynetd/localapi/route_query_*.go` | `exec`（ip/route/route get） | → `route exists` |
| `cmd/mynetd/main.go` | `mynet`、`shared/config` | 组合根可暂时保留，最终走注入 |
| `cmd/mynetd/nodeface.go` | `mynet/keys`（允许）、`shared/config` | config 读写改注入 |
| `mynetd/localapi/wizard.go` | `mynet` | 核对是否仅注释/类型 |

## 5. 变更纪律

1. 先改本文件与 `mynet` 执行器实现 + fixtures，再改 mynetd 调用端。
2. 任一字段改名/删减 = schema bump + 双侧测试同步。
3. `go list -deps ./cmd/mynetd` 在 G3.c 完成时不得再进入 §4 禁止包（多 `GOOS`/`build tag` 均查）。
