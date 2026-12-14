# MyNet 0.5.0-rc.6 安装后初始化、登录与设备部署体验优化执行与验收报告

- 执行时间：2026-12-14
- 工作目录：`/Users/arthur/Devel/WorkSpaceAI/mynet-club`
- 任务基线文档：[rc6-onboarding-handoff.md](file:///Users/arthur/Devel/WorkSpaceAI/mynet-club/mynet_ctl/docs/knowledge-base/spec/rc6-onboarding-handoff.md)
- 判定口径：`PASS` / `FAIL` / `BLOCKED` / `未执行`（严格区分**真实运行验证**与**模拟/隔离自动化验证**；未执行推仓、打 tag、生产部署或办公机破坏性重装）

---

## 1. 五仓实际代码基线

| 仓库 | 分支 | HEAD | 远端对齐 | 交接前已有未提交改动（已保留/审查） | 本轮状态 |
|---|---|---|---|---|---|
| `mynet_api` | `main` | `d3bea13` | `origin/main` 一致 | 无 | 干净（复用并回归验证 180s 在线保护与路由统计） |
| `mynet_agent` | `main` | `4208271` | `origin/main` 一致 | `mynet/credential.go`、`mynetd/localapi/mcp_lifecycle.go`（已完成安全审查并修正 Token Binding 缺陷） | 本地补丁 + 新增单测，未推送 |
| `mynet_gui` | `main` | `cafa3a0` | `origin/main` 一致 | 无 | 本地补丁 + 新增单测 + Playwright 回归脚本，未推送 |
| `mynet_desktop` | `main` | `04fd782` | `origin/main` 一致 | 无 | 干净（通过 `make check` 与 `cargo test --locked`） |
| `mynet_ctl` | `main` | `1a65564` | `github/main` 一致 | `docs/knowledge-base/AGENTS.md`、`mynet.md`、`spec/pc-proxy-lifecycle.md`（并行 Agent 改动，未覆盖） | 新增本验收报告，未推送 |

---

## 2. 本轮修改文件及职责说明

### 2.1 `mynet_agent`

| 文件 | 变更类型 | 职责说明 |
|---|---|---|
| [mynet/credential.go](file:///Users/arthur/Devel/WorkSpaceAI/mynet-club/mynet_agent/mynet/credential.go) | 修改 | 统一 `DeviceFingerprint()` 委托至 `creds.DeviceFingerprint()`（CLI 与 `mynetd` 同源跨用户稳定指纹）；**撤销不安全的 `c.cred.DeviceFingerprint` 优先逻辑**，`backClient.raw` 始终发送当前主机指纹，保留 Token Binding 防异机复制凭证冒用。 |
| [mynetd/localapi/mcp_lifecycle.go](file:///Users/arthur/Devel/WorkSpaceAI/mynet-club/mynet_agent/mynetd/localapi/mcp_lifecycle.go) | 修改 | 恢复 `mcpCloudCall` 始终发送 `s.fingerprint()`（不信任磁盘旧指纹）；新增 `refreshLocalCredential` 单飞刷新（`credRefreshMu` 互斥锁），并发 401 只执行一次 `/api/v1/auth/refresh-token` 并回写 `credential.json`。 |
| [mynetd/localapi/relay.go](file:///Users/arthur/Devel/WorkSpaceAI/mynet-club/mynet_agent/mynetd/localapi/relay.go) | 修改 | `handleRelay` 在本机 WebUI 未携带 `Authorization` 且非公开鉴权路径时，自动注入本机 `credential.json` 的 Bearer token、`s.fingerprint()` 与 `X-Tenant-ID`，遇 401 时走单飞刷新并重试一次；浏览器零持有长效 token。 |
| [mynetd/localapi/server.go](file:///Users/arthur/Devel/WorkSpaceAI/mynet-club/mynet_agent/mynetd/localapi/server.go) | 修改 | 为 `Server` 增加 `credRefreshMu sync.Mutex` 供 `relay` 与 `mcpCloudCall` 共享单飞刷新锁。 |
| [mynetd/localapi/wizard.go](file:///Users/arthur/Devel/WorkSpaceAI/mynet-club/mynet_agent/mynetd/localapi/wizard.go) | 修改 | `/wizard/login` 与 `/wizard/state` 补齐非敏感用户摘要（`user_name`、`user_id`、`tenant_id`、`auth_token_expires_at`），继续严禁回传任何 `auth_token` / `refresh_token`。 |
| [mynet/credential_fingerprint_test.go](file:///Users/arthur/Devel/WorkSpaceAI/mynet-club/mynet_agent/mynet/credential_fingerprint_test.go) | 新增 | 验证 CLI 与 `creds.DeviceFingerprint()` 一致，以及复制异机 `credential.json` 时 `backClient.raw` 绝不信任异机指纹。 |
| [mynetd/localapi/relay_session_test.go](file:///Users/arthur/Devel/WorkSpaceAI/mynet-club/mynet_agent/mynetd/localapi/relay_session_test.go) | 新增 | 验证 `/api/v1/relay` 注入本机凭证与主机指纹、4 路并发 401 仅触发 1 次 `refresh-token`（单飞）、`/wizard/login` 零 token 泄漏。 |

### 2.2 `mynet_gui`

| 文件 | 变更类型 | 职责说明 |
|---|---|---|
| [src/stores/auth.ts](file:///Users/arthur/Devel/WorkSpaceAI/mynet-club/mynet_gui/src/stores/auth.ts) | 修改 | 本机模式（`isLocalMode()`）下 `login()` 统一只调用一次 `POST /api/v1/wizard/login`，`logout()` 只调用一次 `POST /api/v1/wizard/logout`，浏览器零保存 `auth_token`/`refresh_token`；新增 `syncFromLocalSession()`，切账号自动清理旧租户与用户状态；纯 Web 模式保持完全独立。 |
| [src/boot/auth.ts](file:///Users/arthur/Devel/WorkSpaceAI/mynet-club/mynet_gui/src/boot/auth.ts) | 修改 | 本机模式启动时以 `/wizard/state` 同步登录态并清理残留浏览器 token；会话失效事件同步清空 `localAuthenticated`。 |
| [src/services/api.ts](file:///Users/arthur/Devel/WorkSpaceAI/mynet-club/mynet_gui/src/services/api.ts) | 修改 | 本机模式无浏览器 `refresh_token` 时，401 直接广播 `AUTH_EXPIRED_EVENT`，不再触发浏览器侧并发刷新或报 `No refresh token available`。 |
| [src/components/mynet/MynetLoginDialog.vue](file:///Users/arthur/Devel/WorkSpaceAI/mynet-club/mynet_gui/src/components/mynet/MynetLoginDialog.vue) | 修改 | 移除重复 `/wizard/login` + `authStore.login` 双签发，统一走 `authStore.login()` 单次登录。 |
| [src/utils/onboardingState.ts](file:///Users/arthur/Devel/WorkSpaceAI/mynet-club/mynet_gui/src/utils/onboardingState.ts) | 新增 | 统一本机初始化状态机（`probing` / `service_unavailable` / `needs_login` / `needs_device_setup` / `node_configured_offline` / `needs_install` / `online`）及真实在线证据判定 `isNodeStatusOnline()`。 |
| [src/pages/extreme/ExtremePage.vue](file:///Users/arthur/Devel/WorkSpaceAI/mynet-club/mynet_gui/src/pages/extreme/ExtremePage.vue) | 修改 | 修复 `localDevice` 误把远端设备 `sortedDevices[0]` 当成本机的致命缺陷；接入统一初始化状态机；云端合并改查 `authStore.isAuthenticated`；移除冗余「完成后刷新」与初始化期间的远端设备干扰卡；监听完成事件与状态切换自动刷新并留在 `/lite`。 |
| [src/layouts/ExtremeLayout.vue](file:///Users/arthur/Devel/WorkSpaceAI/mynet-club/mynet_gui/src/layouts/ExtremeLayout.vue) | 修改 | 本机模式未登录时隐藏顶栏重复「登录」按钮，减少与内嵌向导争夺注意力；已登录时保留账号标识与「切换」入口。 |
| [src/pages/local/LocalOnboardingPage.vue](file:///Users/arthur/Devel/WorkSpaceAI/mynet-club/mynet_gui/src/pages/local/LocalOnboardingPage.vue) | 修改 | 支持 `embedded` 模式与 `completed` 事件；统一登录走 `authStore.login()`；彻底删除重复 `service start gnb` 与硬编码 `location.href = '/gui/local/home'`；真实展示 `/config/connect` 返回的步骤/失败阶段/清理状态，处理 `409 operation_in_progress` 先核对状态；增加有界 `/node-status` 在线轮询（卸载/重试/切账号可取消），仅真实在线后进入完成态并自动留在极致版或路由回专业版。 |
| [src/stores/__tests__/authLocalSession.test.ts](file:///Users/arthur/Devel/WorkSpaceAI/mynet-club/mynet_gui/src/stores/__tests__/authLocalSession.test.ts) | 新增 | 覆盖本机单次登录零 token 落盘、切账号/登出清理、纯 Web 独立登录（3 个用例）。 |
| [src/utils/__tests__/onboardingState.test.ts](file:///Users/arthur/Devel/WorkSpaceAI/mynet-club/mynet_gui/src/utils/__tests__/onboardingState.test.ts) | 新增 | 覆盖老用户新机有远端设备仍进向导、服务不可用、未在线不误判完成等状态机用例（5 个用例）。 |
| [dev-tools/test-onboarding-ui.py](file:///Users/arthur/Devel/WorkSpaceAI/mynet-club/mynet_gui/dev-tools/test-onboarding-ui.py) | 新增 | Playwright 浏览器全链路回归（支持 `web` / `embed` 双构建），覆盖单次登录、零 localStorage token、180s/181s 边界、409 竞态阻断、单次 connect + 在线轮询 + 留在 `/lite`、探测失败不伪装 0 节点。 |

---

## 3. 优化前后的用户操作流程图

```mermaid
flowchart LR
  subgraph Before["优化前（存在断层与双会话）"]
    B1["安装启动进入 /lite"] --> B2["顶栏登录 + 向导登录争夺注意力"]
    B2 --> B3["/auth/login + /wizard/login 签发双会话"]
    B3 --> B4["远端节点被误判为 localDevice 或指纹不一致 401"]
    B4 --> B5["connect 已启动网络后完成页仍按钮 service start gnb"]
    B5 --> B6["硬编码 location.href=/gui/local/home 跳离极致版"]
  end

  subgraph After["优化后（单一路径闭环）"]
    A1["安装启动进入 /lite"] --> A2["单一主操作：经 mynetd /wizard/login 登录 1 次"]
    A2 --> A3["mynetd relay 统一注入凭证与主机稳定指纹（浏览器零持 token）"]
    A3 --> A4["resolve-machine：老用户优先展示已有节点（180s 在线保护）/ 纯新用户一键创建"]
    A4 --> A5["二次确认部署 → active → 单次 /config/connect"]
    A5 --> A6["有界轮询 /node-status 确认真实 RUNNING"]
    A6 --> A7["自动刷新并留在极致版 /lite（专业版路由回 /local/home）"]
  end
```

---

## 4. 初始化状态转换表

| 当前状态（`OnboardingPhase`） | 触发条件 / 权威证据 | 界面主操作 | 下一状态 |
|---|---|---|---|
| `probing` | `loading && !experience && !daemonError` | 加载中骨架 | `service_unavailable` / `needs_login` / `needs_device_setup` / `online` |
| `service_unavailable` | `daemonError` 且非 `needLogin` | 提示本机服务未就绪 +「重新检测」 | `probing` → 正常分支 |
| `needs_login` | `experience.state === NEEDS_LOGIN` 或 `!logged_in && !authAuthenticated && !hasRealLocalNode` | 内嵌向导登录（单次 `/wizard/login`） | `needs_device_setup` |
| `needs_device_setup` | 已登录，但 `!hasRealLocalNode` 或 `!node_configured`（不受云端远端设备影响） | 优先选已有节点确认部署（180s 在线保护）；云端明确 0 节点时一键创建 | `connecting` → `verifying` |
| `connecting`（向导步 4） | 已 `active`，调用 `POST /config/connect` | 展示服务端真实步骤与失败阶段/清理态；409/超时先核对状态 | `verifying` / 可恢复失败 |
| `verifying`（向导步 4） | `connect` 返回 200，有界轮询 `GET /node-status` | 诚实提示「正在等待节点实际在线…」，卸载/切账号/重试自动取消 | `online` / 超时可重检 |
| `node_configured_offline` | `READY_OFFLINE` / `DEGRADED` 或已配置但未 `RUNNING` | 展示本机节点离线态与启动/诊断入口 | `online` |
| `needs_install` | `experience.state === NEEDS_INSTALL` 或 `UNINSTALLED` | 提示安装/修复驱动 | `needs_device_setup` |
| `online` | `experience.state === READY` 或 `hasRealLocalNode && RUNNING` | 自动刷新并留在 `/lite`（或专业版 `/local/home`） | 正常使用 |

---

## 5. 登录会话一致性验证

1. **原未提交文件安全审查结论**：
   - `mynet_agent/mynet/credential.go` 与 `mynet_agent/mynetd/localapi/mcp_lifecycle.go` 此前虽将 `mynet.DeviceFingerprint()` 委托给 `creds.DeviceFingerprint()`，但在发请求时加入了 `if cred.DeviceFingerprint != ""` 优先分支。该分支存在**安全退化**：将 `credential.json` 复制到另一台机器时会发送旧机器指纹，绕过服务端 `DeviceFingerprintMiddleware` Token Binding。
   - 本轮已**彻底移除**两处的旧指纹优先逻辑：CLI（`backClient.raw`）与 `mynetd`（`mcpCloudCall`、`handleRelay`、`refreshLocalCredential`）全部强制使用当前主机稳定指纹 `creds.DeviceFingerprint()` / `s.fingerprint()`，既消除 CLI 与 `mynetd` 指纹分裂，又保留异机拒绝能力。
2. **单会话与零 token 落盘**：
   - 本机模式下所有登录入口统一经 `authStore.login()` → `POST /api/v1/wizard/login`（1 次），`mynetd` 落盘 `0600 credential.json`，响应零包含 `auth_token` / `refresh_token`。
   - 所有 `/gui/api/v1/*` 经 `handleRelay` 自动注入本机凭证；并发 401 由 `credRefreshMu` 单飞刷新，测试实证 4 路并发 401 仅发 1 次 `refresh-token`。
   - 浏览器 `localStorage` 中 `auth_token` / `refresh_token` 均为 `null`（Playwright 实测断言通过）。

---

## 6. 新用户、老用户、重装、换机测试矩阵

| 场景 | 覆盖方式 | 核心预期 | 结果 |
|---|---|---|---|
| 纯新用户（云端明确 0 节点） | API Feature Test + GUI 单测 | 进入「一键创建并接入」，自动分配 IP 并初始化 | `PASS`（隔离/模拟验证） |
| 老用户老机重装 / OS 重装 / 换硬件 | API Feature Test + `wizard_machine_test.go` + Playwright | 优先展示已有节点卡片（含本机历史匹配），必须二次确认后部署，保留原 node_id / VIP / 路由 | `PASS`（隔离/模拟验证） |
| 老用户新机（账号已有远端设备） | `onboardingState.test.ts` + Playwright | `ExtremePage` 不把远端设备误判为 `localDevice`，稳定展示初始化向导与已有节点列表 | `PASS`（隔离/模拟验证） |
| 云端预创建节点（待部署） | API Feature Test + Playwright | 标记「待部署」，优先展示，确认后部署到本机 | `PASS`（隔离/模拟验证） |
| 虚拟机克隆 / 机器码冲突（`separate_from`） | `wizard_machine_test.go` + API Feature Test | 仅在云端确认独立节点与新 `machine_id` 后才提交 `.independent`，失败不污染原身份 | `PASS`（隔离/模拟验证） |
| 探测接口失败 / 超时 / 401 | `test-onboarding-ui.py` + `LocalOnboardingPage.vue` | 绝不伪装成 0 节点新用户；401 回登录步，5xx 显示「暂时无法确认已有节点」+「重新检测」 | `PASS`（隔离/模拟验证） |

---

## 7. 180 秒在线保护边界验证

- **服务端权威测试（`mynet_api` SQLite 隔离库 `MachineIdAutoProvisioningTest`，60 tests / 302 assertions 全部通过）**：
  - `age = 0s / 179s / 180s` 且明确在线 → `HTTP 409` + `NODE_ONLINE_DEPLOYMENT_BLOCKED`，`force=true` / 同机自动恢复 / `auto-create` 幂等均不可绕过。
  - `age = 181s`、仅在线标志无心跳、心跳缺失、心跳非法、未来时间戳 → 不误判为确定在线，允许确认后部署。
- **前端展示与竞态测试（`deploymentStatus.test.ts` 6/6 + `test-onboarding-ui.py` web/embed 双通）**：
  - 使用服务端 `checked_at` 避免本机时钟偏移误判；`180_000ms` 含边界判定 `online`（按钮禁用「当前在线 · 不可部署」），`181_000ms` 判定 `offline`（可点「部署到本机」）。
  - 选中时离线、点击「确认部署并接入」瞬间服务端返回 `409 NODE_ONLINE_DEPLOYMENT_BLOCKED` → 关闭确认框、刷新列表、**零调用** `/config/active` 与 `/config/connect`。

---

## 8. 浏览器实际操作及验证结果

- **验证环境**：Playwright Chromium（headless），拦截所有外部网络请求，使用虚构身份与本地模拟响应，分别针对 `npm run build`（`web`）与 `npm run build:embed`（`embed`，`/gui/` 前缀）串行构建并立即测试。
- **结果**：
  - `python3 -u dev-tools/test-rc6-ui.py web` → `PASS web`（exit 0，覆盖原 RC6 Q09 共享/出口/回滚/键盘无障碍）
  - `python3 -u dev-tools/test-onboarding-ui.py web` → `PASS onboarding web`（exit 0）
  - `python3 -u dev-tools/test-rc6-ui.py embed` → `PASS embed`（exit 0）
  - `python3 -u dev-tools/test-onboarding-ui.py embed` → `PASS onboarding embed`（exit 0）
- **实测发现并已当场修复的缺陷**：
  - 首次运行 `test-onboarding-ui.py` 时捕获到一个真实竞态：`LocalOnboardingPage` 在 `pollUntilOnline` 中先 `await store.refreshAll()` 导致 `ExtremePage` 的 `needsOnboarding` 立即变 `false` 并提前卸载向导组件，使 `emit('completed')` 未触发 `ExtremePage.refreshAll()`。已在 `LocalOnboardingPage.vue` 提前 `emit('completed')` 并在 `ExtremePage.vue` 增加 `watch(needsOnboarding)` 自动刷新，复测 `web`/`embed` 全部通过。
- **区分说明**：以上均为**模拟后端/localapi 的真实浏览器渲染与交互验证**；真实宿主机 `mynetd` + 真实云端网关/真实用户凭据的端到端装机验证按任务书安全边界不在日常办公机破坏性执行。

---

## 9. RC6 原有 32 项逐项判定

| 编号 | 类别 | 判定 | 验证性质与证据 |
|---|---|---|---|
| D01 | Desktop 发布 | `PASS`（离线模拟） | `mynet_desktop` `make check` 27/27 离线发布测试通过（首次上传、重跑 0 上传、GitHub 冲突拒绝） |
| D02 | Desktop 发布 | `PASS`（离线模拟） | `test-release-publish.sh` D02a/b：`skip_existing=true/false` 冲突均零上传退出 |
| D03 | Desktop 发布 | `PASS`（离线模拟） | `test-release-publish.sh` D03：超时/500/非法 JSON/缺字段/渠道不符全部零上传退出 |
| D04 | Desktop 发布 | `PASS`（离线模拟） | `test-release-publish.sh` D04a-d：HTTP/1.1 + 丢失响应回读恢复 + 409 冲突停机 + 状态不明不盲重试 |
| D05 | Desktop 发布 | `PASS`（离线模拟） | `test-release-publish.sh` D05a-d：版本一致校验、Cargo.lock 校验、缺件拦截、移除 rc.5 默认值 |
| D06 | Desktop 发布 | `PASS`（离线模拟） | `test-release-publish.sh` D06a-c + `mynet/upgrade` Go 测试通过 |
| U01 | Updater 契约 | `PASS`（单元/契约） | `mynet_ctl` PHPUnit 23/23 通过（含 `TauriUpdaterContractTest` 双签名分离与渠道隔离） |
| U02 | Updater 实装 | `BLOCKED` | 离线上传/回读与契约已过；**真实 Tauri 下载安装与重启**需一次性测试机与测试签发通道，日常办公机禁止破坏性覆盖 |
| U03 | Updater 验签拒绝 | `BLOCKED` | 离线摘要变更拒绝已过；**真实 Tauri 客户端运行时签名不匹配拒绝安装**需一次性测试机实跑 |
| U04 | Updater WebView 权限 | `BLOCKED` | `cargo test` 13/13 通过（含 `navigation::tests::blocks_external_and_wrong_port_urls`）；**真实 WebView 运行时跨源与自定义端口权限验证**需打包 Desktop 应用在隔离环境实测 |
| H01 | 共享目录执行 | `PASS`（单元测试） | `mynet_agent` `go test ./mynet/... ./mynetd/localapi/...` Share/UnwrapShare 全部通过 |
| H02 | macOS root/用户隔离 | `BLOCKED` | 代码层已注入用户解析器并单测覆盖；**真实 macOS `root` LaunchDaemon 与登录控制台用户双身份实机隔离验证**需在一次性 macOS 环境执行（避免改动办公机系统服务） |
| H03 | 无桌面会话/失败/超时 | `PASS`（单元测试） | `share_api_test.go` 覆盖 `SHARE_NO_DESKTOP_SESSION` / `SHARE_OPEN_TIMEOUT` / `SHARE_PERMISSION_DENIED`；真实无头会话实机演练未在办公机执行 |
| H04 | 共享 API 契约 | `PASS`（单元测试） | `share_api_test.go` 验证 405/503/422、结构化 `reason_code` 与零敏感字段泄漏 |
| H05 | 共享输出校验 | `PASS`（单元测试） | `share_api_test.go` 验证拒绝空输出/标量/非法对象与 argv/stderr 不外泄 |
| H06 | GUI 共享新旧兼容 | `PASS`（单测+浏览器模拟） | `peerSessionService.test.ts` 6/6 + `test-rc6-ui.py` web/embed 通过；未连接历史旧版实机 `mynetd` 回放 |
| H07 | GUI 共享 404 降级 | `PASS`（单测+浏览器模拟） | `test-rc6-ui.py` web/embed 实测点击「打开目录」404 展示「复制路径」 |
| H08 | GUI 共享非法回写防护 | `PASS`（单测+浏览器模拟） | `test-rc6-ui.py` web/embed 实测 422 失败不覆盖原路径 `/tmp/example` |
| R01 | 路由统计用户作用域 | `PASS`（隔离 Feature） | `mynet_api` PHPUnit 60/60（302 assertions）通过 |
| R02 | 路由统计租户解析 | `PASS`（隔离 Feature） | `mynet_api` PHPUnit 60/60 通过 |
| R03 | 路由去重与边界 | `PASS`（隔离 Feature） | `mynet_api` PHPUnit 60/60 通过 |
| R04 | 路由聚合响应契约 | `PASS`（隔离 Feature） | `mynet_api` PHPUnit 60/60 通过 |
| R05 | MySQL 索引与执行计划 | `PASS`（沿用已验证证据） | 见 [RC6_ROUTE_STATISTICS_MYSQL.md](file:///Users/arthur/Devel/WorkSpaceAI/mynet-club/mynet_api/docs/RC6_ROUTE_STATISTICS_MYSQL.md)，本轮未修改 `mynet_api` 查询逻辑且 PHPUnit 复测通过 |
| Q01 | `check-types` 零基线 | `PASS`（真实执行） | `node --test dev-tools/check-types.test.mjs` 6/6 + `npm run check:types` 0 错误 / 0 文件 |
| Q02 | `ConnectionHistoryCard` 清理 | `PASS`（真实执行） | `npm run check:types` + `npm run lint`（0 errors，103 warnings ≤ 104 基线） |
| Q03 | 拓扑节点/链路分离 | `PASS`（单元测试） | `nodeTopologyLogic.test.ts` 4/4 通过 |
| Q04 | 路由统计语义与删除 | `PASS`（单元测试） | `RouteDetailsDialog.test.ts` 6/6 + `rc6Contract.test.ts` 3/3 通过 |
| Q05 | `ServiceEditDialog` 校验 | `PASS`（单元测试） | `serviceEditLogic.test.ts` 5/5 通过 |
| Q06 | `useNodeConfig` 未实现拦截 | `PASS`（单元测试） | `rc6Contract.test.ts` 3/3 通过 |
| Q07 | `feedback` / `locale` 统一 | `PASS`（单元测试） | `feedback.test.ts` 8/8 + `npm run check:i18n`（2352 键对称） |
| Q08 | `check-consistency` AST 守卫 | `PASS`（真实执行） | `node --test dev-tools/check-consistency.test.mjs` 7/7 + `npm run check:consistency` 0 违规 |
| Q09 | 浏览器模拟回归（web/embed） | `PASS`（浏览器模拟） | `test-rc6-ui.py web` & `embed` 均 PASS |

---

## 10. 新增初始化场景逐项判定（`A01–A05`、`B01–B06`、`C01–C06`、`N01–N12`）

| 编号 | 场景 | 判定 | 证据 |
|---|---|---|---|
| A01 | 单次登录仅签发 1 个会话 | `PASS`（单测+浏览器模拟） | `authLocalSession.test.ts` + `test-onboarding-ui.py` 断言 `/wizard/login` 仅调用 1 次、`/auth/login` 0 次 |
| A02 | 浏览器零持有长效 token、本机与云端状态一致 | `PASS`（Go+单测+浏览器模拟） | `TestWizardLoginNeverLeaksTokensToBrowser` + `test-onboarding-ui.py` 断言 `localStorage` 无 token 且顶栏同步已登录 |
| A03 | CLI 与 `mynetd` 指纹一致且异机复制凭证被拒 | `PASS`（Go 单测） | `TestDeviceFingerprintMatchesCredsAuthority` + `TestBackClientRawNeverTrustsForeignCredentialFingerprint` |
| A04 | 并发 401 单飞刷新无令牌竞争 | `PASS`（Go 单测） | `TestRelayInjectsLocalCredentialAndSingleFlightRefreshesOn401`（4 并发 401 → 1 次 `refresh-token`） |
| A05 | 切换账号清理旧状态 + 纯 Web 登录独立 | `PASS`（单测） | `authLocalSession.test.ts` 3/3 通过 |
| B01 | 老用户新机有远端设备时仍显示初始化向导 | `PASS`（单测+浏览器模拟） | `onboardingState.test.ts` + `test-onboarding-ui.py`（`localDevice` 不再回退 `sortedDevices[0]`） |
| B02 | 首次启动减少干扰入口、单一主操作 | `PASS`（浏览器模拟） | `ExtremeLayout` 本机未登录隐藏重复登录按钮，`ExtremePage` 初始化时隐藏远端卡片与手动刷新栏 |
| B03 | 本机服务不可用明确提示且可恢复 | `PASS`（单测） | `onboardingState.test.ts` `service_unavailable` 分支 + `ExtremePage` 恢复横幅 |
| B04 | 登录失效清晰回退登录步 | `PASS`（代码+单测） | `LocalOnboardingPage.vue` 401 同步清空 `authStore` 并回退步 2 |
| B05 | 已配置但未在线不误判为已连接 | `PASS`（单测） | `onboardingState.test.ts` `node_configured_offline` vs `online` |
| B06 | 探测异常不误判为 0 节点新用户 | `PASS`（浏览器模拟） | `test-onboarding-ui.py` `run_error_not_zero_nodes_flow` 断言不出现「一键创建并接入」 |
| C01 | 消除重复 `service start gnb` | `PASS`（浏览器模拟） | `LocalOnboardingPage.vue` 移除 `onStart`/`service start gnb`，`test-onboarding-ui.py` 断言 `/command` 调用 0 次 |
| C02 | 兼容 GNB / WireGuard 实际驱动 | `PASS`（Go 单测+代码） | 统一由 `/config/connect` 按 `driverFromConfigResult(m)` 启动实际驱动 |
| C03 | 展示真实步骤、失败阶段与清理状态 | `PASS`（代码+Go 单测） | `connect_api_test.go` + `LocalOnboardingPage.vue` 解析 2xx/非 2xx 真实 `steps`/`stage` |
| C04 | 409 `operation_in_progress` / 超时先核对状态 | `PASS`（代码审查） | `LocalOnboardingPage.vue` 捕获 409 / `ECONNABORTED` 先查 `/node-status`，不盲目重提 |
| C05 | 真实在线轮询后才展示完成（可取消） | `PASS`（浏览器模拟+单测） | `test-onboarding-ui.py` 2 次轮询至 `RUNNING` 才完成；`onUnmounted`/重试/切账号取消轮询 |
| C06 | 完成后留在极致版（专业版回 `/local/home`） | `PASS`（浏览器模拟） | `test-onboarding-ui.py` 断言 URL 保持 `/lite`（`web`）与 `/gui/lite`（`embed`）且自动展示本机卡片 |
| N01–N07 | 已有节点优先、180s 含边界、181s/缺失/非法/未来不误拦 | `PASS`（API+GUI单测+浏览器） | `MachineIdAutoProvisioningTest` + `deploymentStatus.test.ts` + `test-onboarding-ui.py` |
| N08 | 无强制接管按钮、不可用 `force=true`/幂等绕过 | `PASS`（API+Go+GUI） | `NodeController`/`NodeService` + `wizard_machine.go` 强制 `force: false` + GUI 禁用按钮 |
| N09 | 选中离线、确认时上线返回 409 阻断后续激活与连接 | `PASS`（API+浏览器模拟） | `test-onboarding-ui.py` 实测 409 后 `active_calls=0`, `connect_calls=0`, 自动刷新列表 |
| N10 | 纯新用户 0 节点一键创建 | `PASS`（API+代码） | `isPureNewUser` 仅在 `!resolving && !lookupFailed` 且空列表时成立 |
| N11 | 产品术语统一（部署节点/部署到本机/确认部署/待部署） | `PASS`（浏览器模拟） | `test-onboarding-ui.py` 断言按钮与弹窗文案为「部署到本机」「确认部署并接入」「当前在线 · 不可部署」 |
| N12 | 保留旧节点资源与独立机器码提交保护 | `PASS`（API+Go单测） | `MachineIdAutoProvisioningTest` + `wizard_machine_test.go` |

---

## 11. 实际运行命令、测试数量及退出码

| 仓库 | 执行命令 | 测试数量 / 结果 | 退出码 |
|---|---|---|---|
| `mynet_gui` | `node --test dev-tools/check-types.test.mjs dev-tools/check-consistency.test.mjs` | 6 + 7 passed | `0` |
| `mynet_gui` | `npm run check:types && npm run check:consistency && npm run check:i18n` | 0 TS errors / 0 违规 / 2352 键对称 | `0` |
| `mynet_gui` | `npm run lint` | 0 errors, 103 warnings（≤104） | `0` |
| `mynet_gui` | `npm run test:unit` | 39 files, 262 tests passed | `0` |
| `mynet_gui` | `CI=true NO_UPDATE_NOTIFIER=1 npm run build && python3 -u dev-tools/test-rc6-ui.py web && python3 -u dev-tools/test-onboarding-ui.py web` | Build OK + `PASS web` + `PASS onboarding web` | `0` |
| `mynet_gui` | `CI=true NO_UPDATE_NOTIFIER=1 npm run build:embed && python3 -u dev-tools/test-rc6-ui.py embed && python3 -u dev-tools/test-onboarding-ui.py embed` | Build OK + `PASS embed` + `PASS onboarding embed` | `0` |
| `mynet_agent` | `go build ./... && go test ./shared/creds/... ./mynet/... ./mynetd/localapi/... -run 'Wizard\|SeparateMachine\|Share\|UnwrapShare\|Credential\|Fingerprint\|Connect\|Relay\|MachineID' && go test ./mynet/upgrade/...` | 全部子包构建及测试通过（含新增 4 个会话/指纹测试） | `0` |
| `mynet_api` | `DB_CONNECTION=sqlite DB_DATABASE=:memory: vendor/bin/phpunit --filter 'MachineIdAutoProvisioning\|Route\|NodeController'` | 60 tests, 302 assertions passed | `0` |
| `mynet_ctl` | `vendor/bin/phpunit tests/Unit/ReleaseSigningManifestTest.php tests/Unit/ReleaseServiceTest.php tests/Unit/ReleaseDownloadRouteTest.php tests/Feature/TauriUpdaterContractTest.php` | 23 tests, 92 assertions passed | `0` |
| `mynet_desktop` | `make check && cargo test --locked --manifest-path app/src-tauri/Cargo.toml` | 55+26+27 静态/离线测试 + 13 Rust 单测全部通过 | `0` |
| 五仓 | `git diff --check` | 0 空白/冲突标记错误 | `0` |

---

## 12. 剩余问题、阻断原因及最小解决方案

1. **`U02` / `U03` / `U04`（真实 Tauri 更新安装、签名不匹配拒绝、真实 WebView 权限边界）— `BLOCKED`**：
   - **阻断原因**：需在一次性 macOS/Windows 测试机上安装签名后的 Desktop 候选包，并指向测试签发通道执行真实下载、验签拒绝与重启。当前环境为开发者日常办公机，任务书明确禁止破坏性重装与真实发布操作。
   - **最小解决方案**：在独立 macOS/Windows 虚拟机上使用预发布 beta 通道与一次性测试签名私钥执行一次 `U02`/`U03`/`U04` 实机演练并记录日志。
2. **`H02`（macOS `root` LaunchDaemon 与登录控制台用户双身份实机共享目录隔离）— `BLOCKED`**：
   - **阻断原因**：需以 `root` 运行 `mynetd` 并在普通登录用户桌面会话下实测首次创建共享目录的属主/权限与 Finder 拉起，不宜在日常办公机修改系统服务与个人共享目录。
   - **最小解决方案**：在同上一次性 macOS 测试机执行 `mynet install` 后以非 root 控制台用户触发 `/api/v1/share/open` 并核对目录 `stat` 属主。
3. **本机嵌入式 GUI 产物同步提醒**：
   - 本轮修改了 `mynet_gui` 与 `mynet_agent` 源码；后续若授权打 RC6 新候选包，需在构建流程中重新把 `mynet_gui` `build:embed` 产物嵌入 `mynet_agent` 并重编 `mynet_desktop` 安装包。

---

## 13. 最终是否具备发布条件的独立判断

- **结论**：**暂不具备直接正式发布（GA）条件；已具备进入一次性隔离测试机做最终实机验收（RC 候选签核）的条件。**
- **依据**：
  1. 本轮所有 P0/P1 代码缺陷（统一单会话登录、零浏览器长效 token、CLI/`mynetd` 主机稳定指纹与 Token Binding、单飞 401 刷新、`ExtremePage` 远端设备误判修复、消除重复 `service start gnb`、真实在线轮询、完成后留在极致版、180s 在线保护与 409 竞态）已全部完成实现并通过五仓自动化测试及 `web`/`embed` 双构建 Playwright 回归。
  2. 但 RC6 原有验收清单中的 **`U02`、`U03`、`U04`、`H02`** 四项仍为 `BLOCKED`（仅完成了契约/单元/离线模拟，尚未在一次性测试机上完成真实 Tauri 安装重启、运行时签名拒绝、WebView 权限与 macOS root/用户隔离实测）。
  3. 在上述 4 项于一次性测试机补齐实机 `PASS` 证据并完成授权提交/打包前，不应直接正式对外发布。
