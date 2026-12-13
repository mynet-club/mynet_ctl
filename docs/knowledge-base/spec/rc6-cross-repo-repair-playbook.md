# MyNet 0.5.0-rc.6 跨仓修复执行手册

配套文件为 [验收标准与自查表](rc6-cross-repo-acceptance.md)。执行人按工作包修复，按验收用例交付。每个工作包先写能复现问题的测试，记录修复前结果，再做最小修改并复测。

## 范围与开工

目标是让桌面用户获得可验证的更新、准确的共享目录反馈和仅与本人相关的路由统计。首个验收场景为 macOS 桌面应用加载本机嵌入式 GUI，用户打开共享目录、查看路由并检查更新。Web SPA 和旧版 mynetd 也须保持兼容。

| 仓库 | 审阅基准 | 修改边界 |
|---|---|---|
| mynet_desktop | becf3d6、1b0f36b、c639e16 | 发布决策、产物校验、更新入口与测试 |
| mynet_agent | 156d39b | 共享 CLI、localapi、签名兼容测试 |
| mynet_api | 280c714 | VPN 路由领域、接口、测试和有证据支持的索引迁移 |
| mynet_gui | 7c3cebb、a14e107、6c13d70、65852b5、dd749fe | 工程检查、共享、路由、表单、语言与反馈 |
| mynet_ctl | 记录执行时 HEAD | 发布记录与清单的依赖仓。若只授权四仓，提交契约差异报告，标记 U01–U04 阻塞，继续其余工作 |

1. 在工作区根读取 AGENTS.md、mynet_ctl/docs/knowledge-base/AGENTS.md 及其开工指引。记录各仓 HEAD、分支、已有改动与本次差异。基准之后若已有修复，先用对应验收用例验证，避免覆盖他人工作。
2. 只在本机源码目录工作。使用隔离测试数据库、临时目录、模拟执行器和本地发布服务。不得操作生产数据库、真实发布渠道、用户共享配置或真实签名材料。不要修改 SaaS 框架、编译机源码或已有用户改动。
3. 本任务交付本地补丁、测试和验收证据。提交、推送、正式发布和在用户机器安装更新另行授权。真实更新验证使用一次性测试环境。
4. 工作包 P1、P2、P4、P6 互不依赖，可独立推进。P3 依赖 P2 的身份契约，P5 依赖 P4 的样例，P7 依赖 P1 与 P6。最后执行 P8。多人执行时 GUI 公共工具由 P7 维护，P5 只消费约定接口。

## P1 · GUI 工程检查（S6）

修改 mynet_gui/dev-tools/check-types.js 和 src/components/route/ConnectionHistoryCard.vue。允许 total 为 0 且 files 为空对象，校验逐文件计数、总数、退出码和诊断解析结果。零基线下任何编译失败都必须拦截。移除无用途的时间差表达式。保留 TypeScript 和 ESLint 强度，禁止抬高基线或排除源文件。交付独立脚本测试，验收 Q01–Q02。

## P2 · 发布一致性（S1、G8、G9、A2）

入口为 mynet_desktop/.github/workflows/release.yml、scripts/release.sh、scripts/publish-macos-beta.sh 和 scripts/check.sh。

1. 将查询、判定、上传后核对抽为可离线测试的步骤。固定源提交、版本、产品、平台、架构、变体、文件名、所属渠道和 SHA256。渠道是需核对的属性，不能靠换渠道覆盖同名文件。保留 HTTP/1.1、有界重试和 verify-artifact 的 --pub。
2. 复用首次构建的不可变产物及清单。按目标平台枚举预期文件，缺件即停。核对标签去掉 v 后与 Cargo.toml、Cargo.lock 对应包、tauri.conf.json、实际预构建 App 的版本一致。去掉 rc.5 固定默认值。
3. 先核对全部目标再上传。仅明确无记录允许首次上传。已有同身份、同渠道、同摘要且签名有效时可跳过。任何不同摘要都失败，skip_existing 不能覆盖此规则。manifest.json 当前不按查询参数过滤，需读取实际记录核对渠道。
4. 上传响应丢失或冲突时先回读远端。已一致即成功，明确不存在才重试，状态不明就停止。避免对非幂等 POST 盲目重试。每个任务使用独立临时目录。
5. 全部 CTL 文件复核通过才进入 GitHub 阶段。禁止用 --clobber 覆盖不同内容。部分完成时保存已确认清单，重跑只补缺件。交付离线 workflow 测试并接入 make check，验收 D01–D06。

## P3 · 桌面更新契约（S2、A3）

涉及 mynet_desktop/scripts/sign-release.sh、app/src-tauri、mynet_ctl/app/Services/{Release,Manifest} 和发布控制器。保留 mynet_agent/mynet/upgrade/sign.go 的 v1 元数据协议。

- 普通发行文件继续使用原 signature 和 manifest.json。Tauri 使用独立更新文件、摘要与 Tauri signer 生成的签名，按产品、版本、平台、架构及渠道关联。禁止把 v1 字符串填入 Tauri 的 signature。
- CTL 以可空新增字段或独立关联记录保存更新信息。老记录保留普通下载能力，缺失更新材料时不推断、不转换旧签名。先部署兼容读取，再写入新记录，最后允许 latest.json 返回合格条目。暂停、缺件或渠道不符的条目不得投放。
- 使用锁定版本的 Tauri 插件实际验证下载和安装格式。macOS 更新归档与普通 pkg 分开核验。保留 main 窗口、指定回环来源和三个更新命令的范围。自定义端口未获明确许可时显示功能不可用。
- 回退时停用新更新条目，保留原发行记录和可读字段。迁移先在隔离库演练备份、升级和恢复。交付协议样例、双签名测试和恢复记录，验收 U01–U04。

## P4 · 共享目录执行与 API（S3、S4、G1、G3、A1）

入口为 mynet_agent/mynet/cmd_share.go、mynetd/localapi/share_api.go。共享 API 在自身边界转换 defaultExecMynet 的结果，避免改变其他命令消费者。

- 先确定目标桌面用户与会话，再解析默认目录和 ~/。确保首次创建后目标用户可访问。路径作为独立参数传递，避免拼入命令文本。无桌面会话不回退至 root 桌面。注入用户解析器和执行器供测试。
- 启动器使用有界等待并回收子进程。仅确认打开成功时允许 opened=true。只能确认请求已提交时返回 opened=false、launch_requested=true。超时、无会话、不可访问分别返回 SHARE_OPEN_TIMEOUT、SHARE_NO_DESKTOP_SESSION、SHARE_PERMISSION_DENIED，其他失败返回 SHARE_OPEN_FAILED。
- POST /api/v1/share/open 保留 405、503、422 的既有分支。成功返回 success 和 data，data 仅含 opened、可选 launch_requested、path。错误返回 success=false、reason_code、message、retryable，以及可选的已筛选业务状态。保留 serve 的 error_code、guidance 和有效配置。
- 对 config、serve、mount、open 分别校验必需字段。拒绝空输出、标量及非预期对象。执行器 argv、bin、原始 stderr、认证参数不得进入对外响应、日志或测试报告。用虚构占位值做断言。
- 交付 Go 测试及新旧 JSON 样例，验收 H01–H05。若新能力需回退，关闭打开入口，保留既有配置与启停能力。

## P5 · GUI 共享兼容（G2、G3、A1）

在 mynet_gui/src/services/peer/peerSessionService.ts 统一解析新 DTO 和旧 data.stdout JSON，包括失败分支。复用 P4 样例。ExtremePage.vue 只消费校验后的业务对象。启动请求已提交、打开成功、失败分别反馈。404 提示升级并允许复制路径。无效数据不能写入 shareConfig 或显示保存、挂载成功。保留极简模式出口卡片及共享目录更改动作。交付兼容矩阵测试，验收 H06–H08。

## P6 · 用户路由统计（G4、G5、G6、G7）

修改 mynet_api/app/Modules/VPN/Domain/Services/RouteDomainService.php、Controllers/Api/V1/RouteController.php 与对应 Feature 测试。

1. 当前用户来自服务端认证上下文，当前租户遵循 ResolveTenantFromUser 与 TenantContext。有效指针优先，否则回退有效成员区。无有效成员资格时拒绝。领域层保留归属校验，不能简单删除校验或信任请求头。
2. 统计范围固定为当前租户内未软删除且满足下列任一条件的路由：本人归属、源节点属于本人、目标节点属于本人。按 route_id 只计一次。无节点仍保留本人归属记录。
3. GET /route/data 继续返回 statistics、requests、tenant_id、timestamp。total_routes 为记录数，active_routes 为已启用条数。保持原请求列表语义。避免重复读取用户，使用一次条件聚合，空结果返回数值 0。
4. 在隔离数据集比较改前改后的查询条数、结果、执行计划及耗时。评估租户与 user_id、node_id、target_node_id 的组合索引。仅在计划证明有必要时增加可逆迁移，记录数据库版本和恢复步骤。回退性能优化时保留用户范围限定。
5. 交付接口样例、隔离测试与查询对照，验收 R01–R05。

## P7 · GUI 业务语义（S5、G4、G5、G10、A4）

- NodeTopologyView.vue 中节点外观使用 node_status，连线、链路提示、延迟及流量使用 link_status。保留 computed。ActiveRoutesPage.vue 无监控证据时标注未知或推断，不把双方在线当作链路已建立。
- 按 P6 修改 types/index.ts、useRoutes、useDashboard、DashboardPage 和 ExtremePage。展示“共 N 条路由”“已启用路由”。不得从统计接口读取并不存在的列表。需要明细时使用经确认的明细数据源。删除以 route_id 为准，缺失或冲突时不猜测，失败不关弹窗。
- ServiceEditDialog 用独立表单类型保留未选择状态，通过 q-form 校验后构造请求。选择 netbridge 时复用 TCP/22 默认配置。去掉后端不支持的 password 选项。不得以 String 转换绕过联合类型。
- useNodeConfig 对未实现能力停止自动调用，明确返回不支持，禁止成功假象。NodeListPage 和 useDashboard 用只读展示模型替代强制断言，保留 0 与缺失字段的区别。
- feedback 同时识别本机 status 与 Axios response.status。统一 locale 读写及存储不可用时的内存回退。保留登录前显式选择与待同步标记。useNotify 作为普通错误出口，同一次失败仅通知一次。
- 为 check-consistency.js 增加漏检和误报样例，语法相关规则优先使用 AST。同步 docs/gui-consistency.md 与实际覆盖边界。交付组件和工具测试，验收 Q03–Q09。

## P8 · 集成与交接（A5）

执行 [验收标准](rc6-cross-repo-acceptance.md) 全部用例。按工作包列出修改文件、接口变化、迁移与回退、隐私影响、测试命令及结果。未运行的环境明确标为 BLOCKED。交付前逐仓核对 diff 与新增文件，确认无无关修改。只报告候选版本是否可发布，不触发发布。
