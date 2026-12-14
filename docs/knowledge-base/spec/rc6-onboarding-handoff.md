# MyNet 安装后登录、节点部署与 RC6 收尾执行提示词

你是接手 MyNet 的执行 Agent。请直接调查、实现、测试和复核，不要只给设计方案。以用户从安装到第一次真正连通为主线，同时完成 RC6 遗留验收。先读完本文件，再读同目录的 rc6-cross-repo-repair-playbook.md、rc6-cross-repo-acceptance.md 和 mynet_api/docs/RC6_ROUTE_STATISTICS_MYSQL.md。按本文最新产品决策处理旧文档中的冲突。不要重新实现已交付功能。

## 1. 工作区与执行边界

本机根目录为 /Users/arthur/Devel/WorkSpaceAI/mynet-club。五个独立 Git 仓库分别为 mynet_gui、mynet_agent、mynet_api、mynet_desktop、mynet_ctl。开始时逐仓记录分支、HEAD、上游、git status --short、已暂存与未暂存差异。CTL 默认跟踪 github/main，其他四仓跟踪 origin/main，以实际配置为准。需要对照发布锁时只读检查 mynet_gnb。不要在编译机修改源码。不要覆盖并行 Agent 的工作。

- 本轮授权是本地实现与隔离验证。没有新的明确授权，不推送、不打标签、不触发 workflow、不部署生产、不写生产数据库、不修改正式发布状态或远端变量。
- 使用全新、可丢弃的数据库、测试账号及临时 HOME/MYNET_HOME。严禁用日常工作设备做重装、迁移、断开、改权限、启动系统服务或测试错误更新。测试框架可能清空数据库表，运行前确认连接实际指向隔离库。不要读取或打印真实口令、私钥、凭据文件内容和令牌。
- 真实安装、权限、重启或系统网络变更只能在获准的一次性环境进行。缺环境时完成其余步骤，并记录具体缺项。模拟成功和真实安装验收分开记录。
- 先补能复现问题的回归测试，再改代码。按仓库和职责拆分改动。保留已有工作区改动，避免全仓格式化。任何需要改变产品语义的决定单列说明。

## 2. 已交付的产品规则，作为不可回退的验收条件

1. 老用户优先使用旧节点部署。重装、换机、预创建、机器码变化、同机匹配都需要用户明确确认。只有一个旧节点也不自动接管。首选项展示本机原节点、名称、虚拟 IP、最近活动和设备信息。允许返回重选和创建新节点。
2. 在已通过身份和租户权限校验的候选中，唯一业务禁用条件是节点状态在线且服务端可信心跳距当前 0 至 180 秒，包含两端。181 秒、缺失、无效、未来时间、单独的在线标志均不能证明正在使用。证据不足展示状态未知，允许确认。禁止按设备名、机器码或公钥相同跳过保护，禁止强制接管。保留租户、所有权、输入合法性及服务不可用时的安全检查。
3. 服务器以事务行锁内的最终状态为准。用户打开确认框后节点重新上线，应返回 HTTP 409 和 NODE_ONLINE_DEPLOYMENT_BLOCKED，保留旧身份，刷新列表，不得调用后续激活、连接或提交本机独立身份。旧 force=true、同机恢复和 auto-create 幂等命中都不能绕开。老版本错误码也要能解释。合法新设备选择其他节点时，不得清掉原在线设备的部署记录。
4. 面向用户统一写“部署到本机”“确认部署并接入”“待部署”。保留 bind-machine、machine_bound 等兼容协议名。不要机械改写证书、IP 池、账号等其他领域的绑定术语。
5. 复用节点保留节点 ID、IP、网络区、路由、好友及服务关系。验证迁移后旧设备凭据和密钥的真实生命周期，不把更新 machine_id 等同于旧身份已经失效。不得复制原设备私钥。业务操作失败后保留可恢复状态。
6. 确认云端成功返回空候选集，才进入新用户创建流程。超时、401、接口异常或无效响应均不能伪装成零节点。新用户默认建议设备名，自动分配 IP 和准备配置，保留当前“一键创建并接入”。未经确认不要改成登录即创建云端资源。

## 3. 代码地图和现状

- Desktop 启动在 mynet_desktop/app/ui/app.js、app/src-tauri/src/local_api.rs。默认窗口探测本机服务后进入 /gui/lite，专业版是 /gui/。macOS 安装入口为 macos/scripts/postinstall，Windows 为 nsis/mynet-agent.nsi。区别 Desktop 与 Lite/Agent 产品，避免重复弹浏览器。
- GUI 入口在 src/pages/extreme/ExtremePage.vue、src/layouts/ExtremeLayout.vue、src/pages/local/LocalOnboardingPage.vue、src/pages/local/deploymentStatus.ts。专业版入口在 LocalLayout.vue、LocalHomePage.vue。登录涉及 src/components/auth/LoginForm.vue、src/composables/useAuth.ts、src/stores/auth.ts、src/boot/auth.ts、src/components/mynet/MynetLoginDialog.vue、src/stores/experience.ts。
- Agent 在 mynetd/localapi/wizard.go、wizard_machine.go、config_api.go、connect_api.go。检查本机 CLI 的 mynet/credential.go、shared/creds、mynetd/localapi/mcp_lifecycle.go。区分会话指纹与用于部署的机器码。
- API 在 app/Modules/VPN/Controllers/Api/V1/NodeController.php、Services/NodeService.php 和 tests/Feature/Api/MachineIdAutoProvisioningTest.php。数据库时间及状态以服务端为准。核心接口为 nodes/resolve-machine、nodes/{id}/bind-machine、nodes/auto-create。
- 当前调用顺序为 wizard/state → wizard/login → wizard/resolve-machine → 用户确认 → wizard/bind-machine 或 wizard/auto-create → config/active（setup_only=true）→ config/connect → 查询真实运行状态。实际请求带 /api/v1/ 前缀。不要通过修改本地存储伪造完成。

## 4. 优先执行的修复

### P0 一次登录、会话一致

逐条追踪极致版顶部登录、专业版弹窗、内嵌向导、注册后首次登录、退出和换号。旧路径分别有先云端后本机、先本机后云端、仅本机三种行为。记录一次操作签发会话次数，定位重复登录、401、刷新竞争及顶部仍显示未登录的原因。

本机模式优先让 mynetd 管理本机会话。设计受限的会话同步或身份查询方式，使 GUI 正确显示账号、租户、权限和待完成步骤。检查 GUI 云端接口当前依赖的认证方式，不能仅把 isAuthenticated 改成 true。不得把长期凭据暴露给 WebView，不得通过 URL 或日志传输令牌。保留纯 Web 的独立登录、认证回跳、语言偏好和显式请求头。

交接时原机器可能仍有两份未提交改动，涉及 mynet/credential.go 和 mynetd/localapi/mcp_lifecycle.go。先单独审查，比较 CLI 和守护进程在同机不同系统用户下的指纹稳定性，验证复制旧凭据到新机器不能冒充原设备。不要直接用凭据中的旧指纹无条件覆盖本机身份。用模拟凭据和测试服务复现，明确保留、替代或取消哪些改动，勿覆盖其他人的工作。

验收 A01–A05：一次登录只签发一次有效会话；三个本机入口用户信息一致；过期凭据可恢复或明确要求登录；切换账号清除旧候选与旧租户；纯 Web 登录不依赖本机服务。

### P0 首次启动与断点恢复

把初始化状态收敛到共享的 store/composable。区分探测中、服务不可用、需要登录、识别设备、待确认部署、正在接入、等待在线、在线、可恢复失败。状态由本机 API 及实际运行证据驱动。wizard/state 的 logged_in 当前主要依据凭据文件存在，不能证明有效会话。核对 node_configured、bundle_downloaded、active profile、节点身份、运行驱动及实际连接状态。

重点修复 ExtremePage 中 localDevice 回退到 sortedDevices[0] 可能把远端节点当成本机，导致老用户新设备看不到初始化入口。另查 localNodeId 残留、已选节点但配置未完成、未授权或服务超时被判为新机的情况。极致版首次使用聚焦一个主操作，避免侧边栏、顶部和向导同时要求登录。专业版仍能使用同一套步骤。

验收 B01–B06：全新安装；老账号只有远端节点；节点创建后进程退出；激活后未下载配置；登录失效或断网；已在线设备重开 App。分别记录重启后的页面、主操作和请求次数，确认不会重复创建、重复部署或自动断开。

### P0 接入一次，真实在线再完成

config/connect 已执行 keys、sync、pull、apply、start、routes。GUI 完成页仍可能再次调用 service start gnb，且硬跳 /gui/local/home。移除重复启动，避免硬编码驱动。正确呈现后端步骤和失败阶段，包括非 2xx 响应体及 cleanup 状态。没有实时进度接口时显示“正在接入”，不要虚构进度。HTTP 200 started 只代表已发起，按实际节点状态有界轮询，页面离开、换号、重试时取消旧轮询。

接入成功由子组件通知父页面重新读取本机状态，极致版留在 /lite，专业版回原入口，保留站点 base。取消“完成后刷新”的人工依赖。遇到超时或 409 operation_in_progress 先查状态，避免并发重复启动。失败时按已完成的步骤恢复，不重复申请节点。

验收 C01–C06：GNB 和 WireGuard 分别只启动一次；启动后尚未在线正确显示等待；失败展示真实阶段；重试保留旧节点；极致版与专业版回到正确位置；刷新、双击、退出和切换账号不产生重复操作。

### P1 部署选择回归与交互

把临时浏览器验证沉淀为可重复测试，参照 mynet_gui/dev-tools/test-rc6-ui.py。浏览器拦截全部外部请求，使用虚构节点与测试身份。覆盖至少以下场景。

- N01 同机原节点离线、仅一个候选，明确确认前没有写请求。N02 老用户新机器多个候选，优先展示已有节点，允许新建。N03 未部署节点也需确认。N04 零节点正常创建，连续点击不重复占用 IP。
- N05 在线心跳 0、179、180、181 秒及状态与心跳矛盾；N06 缺失、非法、未来、客户端时钟偏差及旧版 /config/cloud 回退；N07 force=true、同机同公钥、跨租户与越权；N08 确认时重新上线，必须 409 且不调用 config/active、config/connect。
- N09 选中、取消、返回、重查，等待超过保护窗口后可重新选择；N10 克隆设备选择其他节点或另建身份，仅云端确认目标 ID 和新机器码后提交本地身份；N11 老版响应、超时及半成功恢复；N12 部署后保留原网络关系，旧设备无法与新设备同时占用节点。
- 所有弹窗检查中文、英文、键盘操作、窄窗口滚动、长设备名和可访问性。对用户说明阻止原因与下一步，不出现“强制接管”。

## 5. RC6 未完成的收尾工作

沿用原 32 项 D01–D06、U01–U04、H01–H08、R01–R05、Q01–Q09 逐项复核。不要照抄早期报告的数字。以下是重点。

- U02/U03：在可丢弃 macOS 和 Windows 安装态，使用锁定的 Tauri 插件、本地模拟更新服务和独立测试签名材料，验证检查、下载、验签、安装、重启、版本变化。验证错误签名拒装、文件缺失、暂停、同版本跨渠道、仅普通安装包均符合契约。核对 macOS .app.tar.gz 与 Windows NSIS zip 的实际内部结构、安装器参数，以及更新后桌面壳和服务版本兼容性。记录每个平台的证据，未跑平台不得计通过。
- U04：真实 WebView 验证 main 窗口在 localhost:8096 和 127.0.0.1:8096 三条更新命令可用，其他来源拒绝，自定义端口有明确降级。不要扩大 ACL 授权。
- H02/H03：真实隔离的 macOS 服务账号与控制台用户分离，覆盖默认目录、~/、空格、中文、单双引号、已有目录 UID/GID/mode 不变、符号链接、无会话、权限不足、超时。不得用 root 打开桌面。确认 Windows/Linux 仅提交启动请求不会显示已打开。
- H06–H08：已有模拟契约测试，补真实历史版本组合回放。新 GUI 配旧 Agent 的 404 升级提示和复制路径，以及旧 GUI 配新 Agent 的读取、保存、启停、挂载都要验证。使用固定版本，不能双方同时改 fixture 后自证兼容。
- D01–D06：复核常规发布与手动 beta 两条路径。beta 已改用显式 --pub @embedded，无需 MYNET_SIGN_PUB_B64。常规路径仍要求可信公钥文件。离线模拟 CTL、GitHub，检查异常清单、摘要和签名冲突、响应丢失、已存在资产、重签及断点恢复。加入相同归档重新签名导致签名文本变化的用例。检查历史记录只有普通包时如何安全补交更新材料，不允许覆盖冲突资产。不要调用真实发布接口。
- R05：已在隔离 MySQL 8.4.8 上完成 50,008 行测试与迁移回滚，证据见 API 文档。不要把合成耗时写成生产指标。若目标部署为 PostgreSQL，再补对应计划。测试框架重复使用旧 MySQL 测试库会重复建表，使用全新隔离库。真实部署前核查等价索引与 DDL 窗口。
- Q09：Web 和 embed 的模拟浏览器验证已经通过，修改初始化逻辑后须复跑。若构建打印成功但进程没有退出，记录退出码、环境覆盖文件和残留进程，不能只凭产物判绿。

## 6. 最低验证命令

逐仓执行。PHPUnit 仅限确认过连接的全新隔离库。GUI 两种构建串行运行，每次完成后立刻测对应产物，避免 dist/spa 被下一次覆盖。

```sh
# mynet_gui
node --test dev-tools/check-types.test.mjs dev-tools/check-consistency.test.mjs
npm run check:types && npm run check:consistency && npm run check:i18n
npm run lint && npm run test:unit
CI=true NO_UPDATE_NOTIFIER=1 npm run build
python3 dev-tools/test-rc6-ui.py web
CI=true NO_UPDATE_NOTIFIER=1 npm run build:embed
python3 dev-tools/test-rc6-ui.py embed

# mynet_agent
go build ./...
go test ./mynet/... ./mynetd/localapi/... -run 'Wizard|SeparateMachine|Share|UnwrapShare|Credential|Fingerprint|Connect'
go test ./mynet/upgrade/...

# mynet_api
vendor/bin/phpunit --filter 'MachineIdAutoProvisioning|Route|NodeController'

# mynet_ctl
vendor/bin/phpunit tests/Unit/ReleaseSigningManifestTest.php tests/Unit/ReleaseServiceTest.php tests/Unit/ReleaseDownloadRouteTest.php tests/Feature/TauriUpdaterContractTest.php

# mynet_desktop
make check
cargo test --locked --manifest-path app/src-tauri/Cargo.toml
```

另加本轮新增测试。五仓分别执行 git diff --check。GUI 类型基线保持零，不以宽泛断言、禁用规则或提高 warning 上限过检。每条命令记录实际退出码和通过数量。

## 7. 交付要求

在 mynet_ctl/docs/knowledge-base/spec/ 下交付 rc6-onboarding-execution-report.md。报告包含五仓实际 HEAD 与改动范围、首次安装和重装流程图、状态转换表、逐项证据、错误复现与回归结果、平台和版本、未完成原因、最小后续操作。新增 A/B/C/N 场景与原 32 项分开计数。每条注明 PASS、FAIL、BLOCKED 或未执行；有代码反例即 FAIL，缺失真实环境不可判 PASS。记录真实验证与模拟验证的区别，不包含敏感数据。最后给出能否发布的独立判断，不执行发布。
