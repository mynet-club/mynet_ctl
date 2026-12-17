# AS02：MyNet 官方云端助手架构、真实可用性与边界审计报告

> [独立验收与断流复测](second-round-review.md) · AS02 部分通过。部署状态和实际费用只按授权环境证据认定。

- **任务编号**：AS02（MyNet 智能助手 v2.0 第二轮）
- **审计日期**：2026-12-17
- **基线 Commit**：
  - `mynet_ctl`（本分支 `codex/as02-cloud-audit` 起点）：`ee32d4785bad96cc6c5c92df5baf588a58f7f8a7`（父提交 `04c52e2f5aeb09045d2542f73fb8ae60ce5d529f`）
  - `mynet_api`（只读）：`9e54eb50b8c530c41284a009bddf57ebd4fef8be`
  - `mynet_gui`（只读）：`3f49894ef12e423cd42632f16df483e0b21a8197`
  - `mynet_agent`（只读）：`258ecadae100586d55e58160d67e2902aa720556`
  - `mynet_desktop`（只读）：`dfa9471356763fa113c0c710f21fb18dced6ee45`
- **证据目录**：`mynet_ctl/docs/knowledge-base/spec/as02-cloud-audit-evidence/`
  - `live-unauth-probe.txt`（未认证只读生产端点可达性探测）
  - `php-contract-probe.json`（PHP 隔离契约模拟，28 条记录，零外部 LLM 调用）
  - `node-sse-probe.json`（Node SSE 引擎隔离模拟，9 场景，零外部 LLM 调用）
  - `gui-contract-probe.json`（GUI 前端契约模拟，8 组断言，零网络调用）
  - `existing-tests-summary.txt`（既有 PHPUnit / Go test 执行摘要）

> **审计口径声明**：本报告严格区分「未认证生产端点可达性探测」「本地隔离契约模拟」与「已登录真实云端端到端验收」。因本次交付未提供已授权的 MyNet 测试租户与额度证据，所有需登录态、真实 LLM 推理、真实流式端到端、真实会话归属与真实额度扣减的验收项均如实归类为「缺少授权、环境或额度，暂时无法验证」，绝不以模拟或未认证探测替代真实业务验收。

---

## 1. 官方云端助手完整架构及请求链路图

### 1.1 总体架构拓扑

MyNet 官方云端助手采用 **「浏览器 SPA / 本机 WebUI → Nginx / 本机两跳中继 → Node SSE 无状态引擎 → PHP Laravel 契约 API + 外部 LLM」** 的四层架构，同时保留 **同步问答兜底链路** 与 **本机 BYO AI 独立通道**：

```mermaid
flowchart LR
    subgraph Client["客户端层"]
        Browser["浏览器 SPA (my.mynet.club)"]
        LocalWebUI["本机 WebUI (127.0.0.1:8096)"]
        Mynetd["mynetd localapi (/api/v1/relay)"]
        Gateway["mynet gateway (/v1/relay)"]
        BYO["本机 BYO AI (/api/v1/ai/proxy)"]
    end

    subgraph Edge["边缘与反代层"]
        CF["Cloudflare (WAF / Error 1010)"]
        NginxMy["my.mynet.club Nginx (/ai-stream/ -> Node)"]
        NginxApi["api.mynet.club Nginx (/api/v1/* -> PHP, /ai-stream/ -> Node)"]
    end

    subgraph StreamEngine["流式引擎层 (Node.js)"]
        NodeSSE["ai-streaming Node SSE Engine (Hono + AI SDK v4)"]
        Spool["本地用量补报 Spool (/tmp/ai-streaming-usage-spool.ndjson)"]
    end

    subgraph Backend["后端业务与框架层 (mynet_api / Laravel 13)"]
        UserAiMW["VerifyStreamingServiceToken + EnsureExternalStreamActor / EnsureExternalActor"]
        UserAiCtrl["UserAi 控制器 (capabilities / ask / conversations / stream/*)"]
        MyNetTools["AiToolServiceProvider + 12 个 mynet_user_* 只读工具"]
        FrameworkAi["框架模块 (ai / knowledge / ai-streaming / user-ai)"]
        DB[("MySQL: user_ai_conversations / ai_usage_quotas / ai_actor_usage_quotas / ai_usage_settlements / nodes ...")]
    end

    subgraph LLM["外部模型服务"]
        DeepSeek["DeepSeek OpenAI 兼容 API (api.deepseek.com/v1)"]
        Bailian["阿里云百炼 / 其他 OpenAI 兼容 Provider"]
    end

    Browser -->|"POST /ai-stream/chat (scope=user)"| CF
    CF --> NginxMy --> NodeSSE
    CF --> NginxApi
    LocalWebUI -->|"POST /api/v1/relay?path=/ai-stream/chat"| Mynetd
    Mynetd -->|"relaypolicy 白名单 + 注入本机凭据"| Gateway --> NginxApi
    LocalWebUI -.->|"BYO 独立通道 (不经云端)"| BYO

    NodeSSE -->|"1. POST /api/v1/user-ai/stream/resolve (X-AI-Streaming-Service-Token + Bearer + X-Tenant-ID)"| NginxApi
    NodeSSE -->|"2. POST /api/v1/user-ai/stream/tools"| NginxApi
    NodeSSE -->|"3. POST /api/v1/user-ai/stream/usage & /messages"| NginxApi
    NodeSSE -.->|"回调失败/崩溃兜底"| Spool
    NodeSSE -->|"直连 LLM SSE (key_delivery=direct)"| DeepSeek
    NodeSSE -.->|"默认配置指向"| Bailian

    NginxApi --> UserAiMW --> UserAiCtrl
    UserAiCtrl --> MyNetTools
    UserAiCtrl --> FrameworkAi
    MyNetTools --> DB
    FrameworkAi --> DB
    UserAiCtrl -->|"同步兜底 POST /api/v1/user-ai/ask"| FrameworkAi
```

### 1.2 四条核心请求链路

#### 链路 A：云端流式主链路（`scope=user`，正常路径）
1. **前端发起**：`mynet_gui/src/services/ai/userAiChat.ts:102-128` 读取 `tokenManager.getAccessToken()` 与 `LocalStorage('user_info').tenant_id`，向 `POST /ai-stream/chat` 发送 `{ scope: 'user', conversation_id, messages }`，携带 `Authorization: Bearer <jwt>` 与 `X-Tenant-ID`。
2. **Node 入口净化与入站守护**：`vendor/dsplat/multi-tenant-saas-module-ai-streaming/node/src/server.ts:1071-1110` 校验 `X-Tenant-ID`（缺失 422）、过滤 `system/tool` 角色并限长限轮次、执行本地入站守护 `guardBlocked()`（命中直接 422，零 PHP/LLM 开销）。
3. **PHP 契约解析（鉴权 + 配额 + 会话 + 工具面 + 预留）**：Node 携带 `X-AI-Streaming-Service-Token` 回调 `POST /api/v1/user-ai/stream/resolve`（`server.ts:1117-1120`）：
   - `VerifyStreamingServiceToken` 常量时间校验服务凭据（未配置 503，缺失/错误 401）；
   - `EnsureExternalStreamActor` + `ExternalTenantAccess` 独立解析 Bearer Token（不经 Sanctum 会话 Cookie，防 Operator Cookie 顶掉用户身份），校验 `TenantUser` 有效成员归属（非成员 403），装载 `ActorContext` 与 `TenantContext`；
   - `UserAiStreamResolveController` 检查租户配额/预算/主体配额（超额 402）、校验 `source`（仅 `h5|miniapp`）、读取 `config('user-ai.model.*')` 与 `config('ai.providers.{provider}')`、续接或新建 `user_ai_conversations`、按白名单 ∩ 租户模块下发工具定义、执行 `AiUsageReservationService::reserveStream()` 预留、落库本轮 user 消息，返回 `conversation_id`、`request_id`、`base_url`、`api_key`（`key_delivery=direct`）、`system_prompt`、`tools`、`history`。
4. **Node 直连 LLM 与流内工具循环**：`server.ts:1145-1224` 使用 `createOpenAI({ baseURL, apiKey })` 直连模型端点，挂载 `createOutboundGuardTransform()`（仅 `scope=user`），通过 `toDataStreamResponse` 下发 Vercel AI SDK data stream 帧（`2:` meta、`9:`/`a:` 工具调用与结果、`2:` sources、`0:` 文本增量、`d:` finish）。
5. **流内工具回调**：模型调用工具时，Node 回调 `POST /api/v1/user-ai/stream/tools`（`server.ts:414-425`），经 `UserAiStreamToolController` 白名单校验 + `ToolRegistry::execute()` 执行，返回结果与 `sources`。
6. **终态结算与消息落库**：流正常结束时 `onFinish`（`server.ts:1242-1299`）先回调 `POST /api/v1/user-ai/stream/usage`（幂等结算租户 + 主体配额），再回调 `POST /api/v1/user-ai/stream/messages` 落库 assistant/tool 消息；客户端中途断连时 `abort` 监听与 `monitoredBody.cancel` 触发 `emitTerminal('aborted', undefined)`（`reconcile: true`），**不落库半截 assistant 消息**。

#### 链路 B：同步问答兜底链路（Node 未部署 / 404 / 502 / 503 / 网络错误）
1. `mynet_gui/src/components/ai/UserAiAssistant.vue:717-736` 捕获流式错误，仅当 `status === 0`（非 AbortError）或 `shouldFallback(status)`（`404/405/501/502/503`）时触发兜底；`401/402/403/422/429/500` 绝不兜底。
2. 前端调用 `resolveTenantSlug()`（`GET /api/v1/user/tenants/`）反查当前 `tenant_id` 对应的 `slug`，再调用 `POST /api/v1/user-ai/ask`（`userAiChat.ts:231-244`）。
3. PHP `UserAiController::ask()`（`UserAiController.php:72-135`）经 `EnsureExternalActor` 鉴权与租户门控 → 前置检查租户配额/预算/主体配额 → `UserAiRuntime::ask()` 执行入站守护 → 调用 `knowledge_search` 检索 → `AiTextService::complete()` 合成回答 → `OutboundContentGuard` 出站守护 → `settleUsage()` 结算用量（无 `request_id`，非幂等）。

#### 链路 C：本机 WebUI 两跳中继链路（`/local` 模式）
1. `mynet_gui/src/services/ai/userAiChat.ts:67-73` 在本机浏览器模式下将流式请求发往 `POST /api/v1/relay?path=%2Fai-stream%2Fchat`。
2. `mynet_agent/mynetd/localapi/relay.go:27-95` 先经 `relaypolicy.IsAllowed()` 校验路径白名单（放行 `/api/v1/user-ai` 与 `/ai-stream/`，拒绝 `/admin` 与含 `%` 路径），再转发至 `gateway /v1/relay?path=...`。
3. `mynet_agent/gateway/relaypolicy/relaypolicy.go:17-86` 二次校验白名单后转发至后端 `api.mynet.club`。

#### 链路 D：本机 BYO AI 独立通道（与官方云端完全隔离）
1. 用户在 `mynet_gui` 配置自有 OpenAI 兼容端点与 API Key（`byokChat.ts`），浏览器直连或经本机 `mynetd` 的 `POST /api/v1/ai/proxy`（`mynet_agent/mynetd/localapi/ai_proxy.go:64-95`）转发。
2. `ai_proxy.go:28-62` 仅放行 `/chat/completions`、`/responses`、`/models` 路径，屏蔽云元数据与链路本地地址，限流 30 次/分钟；用户 API Key 不经过 MyNet 云端，不消耗云端额度。

---

## 2. 实际服务、模块、配置和接口清单

### 2.1 服务与模块清单

| 层级 | 组件 / 模块 | 路径 / 命名空间 | 职责与状态 |
|---|---|---|---|
| 业务后端 | `mynet_api` 业务接线 | `mynet_api/app/Providers/AiProviderConfigServiceProvider.php`<br>`mynet_api/app/Providers/AiToolServiceProvider.php`<br>`mynet_api/app/Services/Ai/MyNetUserAiProfileResolver.php`<br>`mynet_api/app/Services/Ai/Tools/*.php` | 注入 DeepSeek env 配置、注册 `mynet.ai.user_read` 能力与 12 个 `mynet_user_*` 只读工具、绑定 MyNet 统一人设与 19 个合规/私钥关键词、归一化空 `properties: []` Schema |
| 框架模块 | `dsplat/multi-tenant-saas-module-user-ai` (`^3.35`) | `mynet_api/vendor/dsplat/multi-tenant-saas-module-user-ai/` | C 端入口闸（`EnsureExternalActor`/`EnsureExternalStreamActor`/`ExternalTenantAccess`）、同步问答（`UserAiController`/`UserAiRuntime`）、会话管理（`UserAiConversationController`）、流式契约四端点、出站守护（`OutboundContentGuard`）、会话清理命令（`user-ai:prune-conversations`） |
| 框架模块 | `dsplat/multi-tenant-saas-module-ai-streaming` (`^3.35`) | `mynet_api/vendor/dsplat/multi-tenant-saas-module-ai-streaming/` | Node SSE 引擎（`node/src/server.ts`）、服务凭据中间件（`VerifyStreamingServiceToken`）、operator 流式契约端点、`ai-streaming:status` 命令 |
| 框架模块 | `dsplat/multi-tenant-saas-module-ai` (`^3.35`) | `mynet_api/vendor/dsplat/multi-tenant-saas-module-ai/` | 驱动适配（`AiTextService`/`LaravelAiDriverAdapter`）、多源配置（`AiPlatformConfigService`）、配额/预算/预留/结算（`AiUsageService`/`AiUsageReservationService`/`StreamUsageSettlementService`）、定价（`AiPricing`）、入站守护（`ContentGuardService`）、工具注册表（`ToolRegistry`） |
| 框架模块 | `dsplat/multi-tenant-saas-module-knowledge` (`^3.35`) | `mynet_api/vendor/dsplat/multi-tenant-saas-module-knowledge/` | 外部知识库连接（`ExternalKbService`）、文档镜像与打标、公开知识库 API（`/api/v1/public/kb/*`） |
| 前端 | `mynet_gui` 云端助手 | `mynet_gui/src/components/ai/UserAiAssistant.vue`<br>`mynet_gui/src/components/ai/ActionProposalCard.vue`<br>`mynet_gui/src/services/ai/userAiChat.ts`<br>`mynet_gui/src/services/ai/dataStreamParser.ts`<br>`mynet_gui/src/services/ai/actionProposals.ts` | 悬浮抽屉 UI、流式解析器、同步兜底、25 类云端操作提案卡片与前端 REST 执行器 |
| 本机守护 | `mynet_agent` 中继与 BYO 代理 | `mynet_agent/mynetd/localapi/relay.go`<br>`mynet_agent/mynetd/localapi/ai_proxy.go`<br>`mynet_agent/gateway/relaypolicy/relaypolicy.go` | 本机 WebUI 两跳中继（含 `/ai-stream/` 与 `/api/v1/user-ai` 白名单）、本机 BYO AI 代理（SSRF 防护 + 30/min 限流） |

### 2.2 接口清单

| 方法与路径 | 入口 / 中间件 | 控制器 | 用途与认证要求 |
|---|---|---|---|
| `GET /api/v1/user-ai/capabilities` | `throttle:user-ai`, `EnsureExternalActor` | `UserAiCapabilitiesController` | 查询当前用户可用工具与 UI 配置；必填 `tenant_slug` + 用户 Bearer Token |
| `POST /api/v1/user-ai/ask` | `throttle:user-ai`, `EnsureExternalActor` | `UserAiController::ask` | 同步问答兜底；必填 `tenant_slug` + `question` + 用户 Bearer Token |
| `GET /api/v1/user-ai/conversations` | `throttle:user-ai`, `EnsureExternalActor` | `UserAiConversationController::index` | 列出当前用户会话；必填 `tenant_slug` + 用户 Bearer Token（前端尚未接入） |
| `GET /api/v1/user-ai/conversations/{id}` | `throttle:user-ai`, `EnsureExternalActor` | `UserAiConversationController::show` | 读取本人会话及消息；他人/不存在统一 404（前端尚未接入） |
| `DELETE /api/v1/user-ai/conversations/{id}` | `throttle:user-ai`, `EnsureExternalActor` | `UserAiConversationController::destroy` | 删除本人会话；他人/不存在统一 404（前端尚未接入） |
| `POST /api/v1/user-ai/stream/resolve` | `VerifyStreamingServiceToken`, `throttle:user-ai-stream`, `EnsureExternalStreamActor` | `UserAiStreamResolveController` | Node 回调：鉴权、配额/预算/主体配额检查、会话续接/新建、工具下发、用量预留、user 消息落库 |
| `POST /api/v1/user-ai/stream/tools` | `VerifyStreamingServiceToken`, `throttle:user-ai-stream`, `EnsureExternalStreamActor` | `UserAiStreamToolController` | Node 回调：白名单校验 + `ToolRegistry::execute()` 执行只读工具 |
| `POST /api/v1/user-ai/stream/usage` | `VerifyStreamingServiceToken`, `throttle:user-ai-stream`, `EnsureExternalStreamActor` | `UserAiStreamUsageController` | Node 回调：原子幂等结算租户与主体 Token 用量；`reconcile=true` 仅记审计不扣额 |
| `POST /api/v1/user-ai/stream/messages` | `VerifyStreamingServiceToken`, `throttle:user-ai-stream`, `EnsureExternalStreamActor` | `UserAiStreamMessageController` | Node 回调：落库 assistant 消息、tool_calls、tool_results、sources、usage |
| `POST /ai-stream/chat`（`api.mynet.club` 与 `my.mynet.club`） | Nginx → Node SSE 引擎 | `node/src/server.ts` | C 端流式对话入口（`scope=user`）；必填 `X-Tenant-ID` + 用户 Bearer Token |
| `GET /api/v1/public/kb/manifest` | 公开只读 | `PublicKbController` | 公开知识库清单（供本机 BYO 同步；生产已返回 200） |
| `POST /api/v1/relay?path=...` | `mynetd` `relaypolicy.IsAllowed` | `localapi/relay.go` | 本机 WebUI 两跳中继 |
| `POST /api/v1/ai/proxy` | `mynetd` 限流 30/min + SSRF 校验 | `localapi/ai_proxy.go` | 本机 BYO AI 代理（不经云端） |

### 2.3 工具清单（13 个白名单工具）

定义于 `mynet_api/config/user-ai.php:21-49` 与 `mynet_api/app/Providers/AiToolServiceProvider.php:67-355`（全部为 `RISK_L1` / `AUDIENCE_USER` / `SUBJECT_ACTOR_SELF` / `DATA_ACTION_READ` / `TIER_END_USER`）：

1. `knowledge_search`（框架内置外部知识库检索，最低等级 `anonymous`）
2. `mynet_user_nodes_list`（当前用户节点列表）
3. `mynet_user_node_detail`（单节点运行态详情）
4. `mynet_user_connections_list`（节点连接列表）
5. `mynet_user_services_list`（已发布服务列表）
6. `mynet_user_utc_status`（UTC 加密中转状态）
7. `mynet_user_personal_relays_list`（个人 UTC 加密中转列表）
8. `mynet_user_ip_pools_list`（IP 资源池列表）
9. `mynet_user_friends_list`（好友与可发现节点）
10. `mynet_user_tenants_list`（所属网络区列表）
11. `mynet_user_pending_approvals`（待审批路由/好友请求）
12. `mynet_user_propose_action`（25 类云端操作提案构造器，纯只读校验、绝不落库）
13. `mynet_user_kb_search`（MyNet 内置使用手册检索，永不含 `internal` 受众文档）

### 2.4 关键配置项与环境变量

| 配置键 / 环境变量 | 来源文件 | 默认值 | 作用与注意事项 |
|---|---|---|---|
| `user-ai.model.provider` / `USER_AI_STREAM_PROVIDER` | `vendor/.../user-ai/Config/user-ai.php:150` | `bailian` | 流式 resolve 读取的 provider 名；`mynet_api/config/user-ai.php` 未覆盖，生产必须显式设为 `deepseek` |
| `user-ai.model.model` / `USER_AI_STREAM_MODEL` | `vendor/.../user-ai/Config/user-ai.php:151` | `qwen3.7-flash` | 流式 resolve 读取的模型名；生产必须显式设为 `deepseek-chat` |
| `ai.default_provider` / `AI_PROVIDER` | `vendor/.../config/ai.php:165` | `openai` | 同步 `/user-ai/ask` 经 `LaravelAiDriverAdapter` 读取的默认 provider |
| `ai.default_model` / `AI_MODEL` | `vendor/.../config/ai.php:51` | `gpt-4o-mini` | 同步 `/user-ai/ask` 经 `LaravelAiDriverAdapter` 读取的默认模型 |
| `DEEPSEEK_BASE_URL` / `DEEPSEEK_API_KEY` | `mynet_api/app/Providers/AiProviderConfigServiceProvider.php:48-51` | `https://api.deepseek.com/v1` / `''` | 运行期注入 `config('ai.providers.deepseek')` |
| `AI_STREAMING_SERVICE_TOKEN` | `vendor/.../ai-streaming/Http/Middleware/VerifyStreamingServiceToken.php:42` & `server.ts:45` | `''`（fail-closed 503） | Node→PHP 内部服务凭据，两侧必须同值且 ≥32 随机字节 |
| `ai-streaming.key_delivery` / `AI_STREAMING_KEY_DELIVERY` | `UserAiStreamResolveController.php:177` | `direct` | `direct` 由 PHP 下发 `api_key`；`resolve` 由 Node 读本地 `AI_STREAMING_API_KEY` |
| `USER_AI_OUTBOUND_GUARD_ENABLED` / `USER_AI_OUTBOUND_KEYWORDS` | `mynet_api/config/user-ai.php:134-156` | `true` / 19 个内置词 | 仅作用于 PHP 同步链路；Node 流式链路独立读 `AI_STREAMING_OUTBOUND_KEYWORDS` |
| `USER_AI_SUBJECT_TOKEN_LIMIT` | `mynet_api/config/user-ai.php:167` | `0`（关闭） | 单用户月度 Token 硬闸；`0` 表示不限 |
| `USER_AI_THROTTLE_PER_MINUTE` | `mynet_api/config/user-ai.php:162` | `20` | 公开接口每分钟每 IP 限流 |
| `USER_AI_STREAM_MAX_TOOL_CALLS` | `vendor/.../user-ai/Config/user-ai.php:162` | `2` | 单轮流内最大工具调用次数 |
| `USER_AI_CONVERSATION_RETENTION_DAYS` | `vendor/.../user-ai/Config/user-ai.php:116` | `90` | 会话留存天数（供 `user-ai:prune-conversations` 使用） |
| `AI_STREAMING_USAGE_SPOOL` | `server.ts:692` | `os.tmpdir()/ai-streaming-usage-spool.ndjson` | 终态用量补报本地落盘路径（0600，24h TTL） |

---

## 3. 真实可用性验收矩阵（五类结论分栏）

> 严格依据五类结论口径归类，所有「未认证生产探测」与「本地隔离模拟」均明确标注，不冒充已登录真实云端验收。

| 验收项 | 结论分类 | 验证方式与实测证据 |
|---|---|---|
| `GET https://api.mynet.club/up` 健康检查 | **① 已实现且真实端点验证通过** | 未认证只读探测返回 HTTP 200 `{"status":"up"}`（`live-unauth-probe.txt`） |
| `GET https://api.mynet.club/api/v1/public/kb/manifest` 公开知识库清单 | **① 已实现且真实端点验证通过** | 未认证只读探测返回 HTTP 200，`version=v20261030.1`，34 篇文档 / 84 切片（`live-unauth-probe.txt`） |
| `POST /api/v1/user-ai/stream/resolve` 服务凭据边界（未认证拒绝） | **① 已实现且真实端点验证通过** | 未认证探测返回 HTTP 401 `AI_STREAM_SERVICE_AUTH_REQUIRED`（仅证明该请求被拒绝，无法据此核实服务间凭据匹配及实际可用性）（`live-unauth-probe.txt`） |
| `POST /ai-stream/chat`（`api.mynet.club` 与 `my.mynet.club`）Node SSE 反代与 `X-Tenant-ID` 校验 | **① 已实现且真实端点验证通过** | 两域名未认证探测均返回 HTTP 422 `缺少 X-Tenant-ID 头`；`GET https://my.mynet.club/` 返回 200 SPA（`live-unauth-probe.txt`） |
| `GET /api/v1/user-ai/capabilities`、`POST /api/v1/user-ai/ask`、`GET /api/v1/user-ai/conversations` 路由部署与 `tenant_slug` 校验 | **① 已实现且真实端点验证通过** | 未认证探测均返回 HTTP 422 `缺少 tenant_slug 参数`；无效 slug 返回 404（`live-unauth-probe.txt`） |
| `mynet_api` 12 个 `mynet_user_*` 工具注册、DeepSeek env 注入、公开 KB 接口（既有单测） | **① 已实现且本地自动化测试通过** | PHPUnit 26 tests / 501 assertions PASS（`existing-tests-summary.txt`） |
| `mynet_agent` 本机 `/api/v1/relay` 与 `/api/v1/ai/proxy` 白名单与 SSRF 防护（既有单测） | **① 已实现且本地自动化测试通过** | `go test ./mynetd/localapi -run 'TestRelay\|TestAIProxy'` 4/4 PASS（`existing-tests-summary.txt`） |
| PHP 契约边界（鉴权 401、跨租户 403、会话归属 404、工具白名单 403、用量幂等/冲突 409/对账、同步入站/出站守护、主体配额 402、DeepSeek 预算 402） | **① 已实现且本地隔离契约模拟通过** | 原摘要称 26 项断言，实际文件包含 28 条记录，未交付模拟脚本，无法复算断言数（`php-contract-probe.json`，零外部 LLM 调用） |
| Node SSE 引擎契约（缺租户 422、入站守护 422、401/402 非 SSE JSON 拒绝、缺 key 500+failed、正常流/工具流、出站守护拦截、客户端断连中止 `reconcile=true` 且 0 条消息落库） | **① 已实现且本地隔离契约模拟通过** | 9/9 场景执行完成（`node-sse-probe.json`，零外部 LLM 调用；同时实测发现出站守护拦截后未发 `d:` 结束帧） |
| GUI 前端契约（`shouldFallback` 矩阵、`DataStreamParser` 分片/SSE 包装/坏行容错、`streamUserAiChat` 401/402/403/429 不兜底、HTML/空流 503 兜底、AbortSignal、slug 缓存） | **① 已实现且本地隔离契约模拟通过** | 8/8 组断言通过（`gui-contract-probe.json`，零网络调用） |
| `mynet_api` 生产 `.env` 中 `USER_AI_STREAM_PROVIDER` / `USER_AI_STREAM_MODEL` / `DEEPSEEK_API_KEY` / `AI_PROVIDER` / `AI_MODEL` 实际生效值 | **④ 缺少授权、环境或额度，暂时无法验证** | 本机禁止读取生产 `.env` 与 `mynet_api/.deployment-info.tmp`；未认证探测无法触发 resolve 返回模型配置 |
| 已登录真实租户调用 `/api/v1/user-ai/capabilities`、`/ai-stream/chat` 真实 LLM 推理、流内工具调用、`/user-ai/ask` 同步兜底、会话落库与跨用户隔离 | **④ 缺少授权、环境或额度，暂时无法验证** | 本轮缺少已授权测试租户的实测证据，且禁止消耗生产真实额度 |
| 生产 Node 进程环境变量 `AI_STREAMING_OUTBOUND_KEYWORDS` 是否已同步配置 MyNet 19 个合规/私钥关键词 | **④ 缺少授权、环境或额度，暂时无法验证** | 需登录编译机/生产机核查 systemd EnvironmentFile 或通过已登录测试租户实测流式出站拦截 |
| 生产数据库 `ai_tenant_configs` / `ai_usage_quotas` / `ai_actor_usage_quotas` / `external_kb_connections` 实际配置状态 | **④ 缺少授权、环境或额度，暂时无法验证** | 无生产库只读授权与测试租户凭据 |
| 生产定时任务是否已配置 `user-ai:prune-conversations` 每日清理 | **④ 缺少授权、环境或额度，暂时无法验证** | 需核查生产 crontab / Laravel scheduler 配置 |
| 桌面端 / Web 端作为独立 `source` 上报（`UserAiStreamResolveController.php:80` 仅允许 `h5,miniapp`） | **④ 源码行为已核对，部署配置未验证** | 代码已硬限制 `in:h5,miniapp` 且 `server.ts:1120` 未透传 `source`（恒落 `h5`），`desktop`/`web` 会返回 422 |
| 单用户月度 Token 硬闸（`USER_AI_SUBJECT_TOKEN_LIMIT`） | **④ 源码行为已核对，部署配置未验证** | `mynet_api/config/user-ai.php:167` 默认 `0`（关闭），且 `AiUsageService.php:319-322` 以配置值为唯一事实源覆盖库表 |
| 管理后台 `ai_providers` 多源配置与 `system_settings` 覆盖层对 C 端流式生效 | **④ 源码行为已核对，部署配置未验证** | `UserAiStreamResolveController.php:102-103, 178` 只读 `config('ai.providers.*')`，完全忽略 `ai_providers` 表与 `system_settings` |
| 前端历史会话列表、切换、恢复与删除 UI | **⑤ 尚未实现** | 后端已有 `GET/DELETE /api/v1/user-ai/conversations*`，但 `mynet_gui` 未调用任何会话历史接口 |
| 云端助手前端自动化测试（`UserAiAssistant.vue` 单测/组件测）与后端 `/api/v1/user-ai/*` HTTP 集成测试 | **⑤ 尚未实现** | `mynet_api/tests` 无 `/api/v1/user-ai/*` HTTP 测试；`mynet_gui` 无 `UserAiAssistant` 测试 |
| 云端助手 L2 写操作服务端确认门（`UserAiStreamToolController`） | **⑤ 尚未实现** | `UserAiStreamToolController.php:27-28, 59-66` 无 L2 确认门（当前仅靠 12 个工具全为 L1 只读保证安全） |
| 云端助手真实登录态端到端验收（含真实 DeepSeek 推理、流式首帧、断连中止、额度扣减） | **④ 缺少授权、环境或额度，暂时无法验证** | 阻塞于缺少已授权测试租户与测试额度 |

---

## 4. 身份、租户、会话和权限边界

### 4.1 身份与租户边界（后端强约束，设计扎实）
1. **禁止匿名降级与 Cookie 顶号**：`ExternalTenantAccess::authorize()`（`vendor/.../user-ai/Services/ExternalTenantAccess.php:19-74`）刻意绕开 `Auth::guard('sanctum')` 的会话解析，直接从 `$request->bearerToken()` 查 `PersonalAccessToken::findToken()`，校验有效期、`$user->is_active` 与 `TenantUser`（`tenant_id + user_id + is_active=true`），防止同域后台 Cookie 中的 Operator 顶掉合法 C 端用户（BL-115），且绝不接受匿名访问。
2. **Node→PHP 服务信任边界**：`VerifyStreamingServiceToken`（`vendor/.../ai-streaming/Http/Middleware/VerifyStreamingServiceToken.php:40-69`）使用 `hash_equals` 常量时间校验 `X-AI-Streaming-Service-Token`，未配置一律 503 fail-closed，缺失/错误一律 401；且中间件本身不授予任何权限，通过后仍强制执行 `EnsureExternalStreamActor` 的用户身份与租户成员校验。
3. **工具面双层 fail-closed 闸门**：
   - 第一层：`UserAiStreamToolController.php:51-57` 显式校验 `tool` 必须在 `config('user-ai.tool_surface.allowed')` 白名单内（隔离模拟实测 `system_kb_search` 返回 403）。
   - 第二层：`ToolRegistry::execute()` 暴露层闸门校验 `audience=user`、`subjectPolicy=actor_self`、`requiredCapability=mynet.ai.user_read`、`tiers=[end_user]` 与租户模块开通状态。
   - 数据隔离：12 个 `mynet_user_*` 工具全部使用 `tenant_id = 当前租户` 且 `user_id = ActorContext::getId()` 双条件查询，模型参数无法指定查询他人（隔离模拟实测 User A 仅见 `Node-A1`，零 User B 数据）。
4. **会话归属隔离**：`UserAiConversationService::findOwned()` 按 `(tenant_id, user_id, conversation_id)` 三元组校验，不接受请求体 `user_id`；同租户其他用户读取、删除、续接他人会话均返回 404（隔离模拟实测 3/3 返回 404）。

### 4.2 前端身份、租户与会话边界缺口（P0 风险）
1. **跨账号 / 跨租户状态残留**：
   - `mynet_gui/src/layouts/MainLayout.vue:287` 挂载 `<UserAiAssistant v-model="showAi" />` 时**没有 `v-if="user"`**，组件常驻内存。
   - `mynet_gui/src/components/ai/UserAiAssistant.vue:364-376` 的 `messages`、`conversationId`、`toolTraces`、`sources` 在 `authStore.logout()`（`mynet_gui/src/stores/auth.ts:304-350`）与 `authStore.switchTenant()`（`auth.ts:384-421`）时**完全不清理**。
   - `mynet_gui/src/services/ai/userAiChat.ts:246` 的 `tenantSlugCache` 在登出时未调用 `resetTenantSlugCache()`；`localToolBridge.ts:758` 的 `cloudCache`（15s TTL）在登出/切区时未清空。
   - `mynet_gui/src/services/ai/actionProposals.ts:678-683` 执行 `switch_tenant` 提案时直接调用 `api.post('/user/tenants/switch')`，绕过了 `authStore.switchTenant()` 的本地状态同步与校验，导致界面状态与 `X-Tenant-ID` 分裂。
2. **前端操作提案卡片无防重放与防连点锁**：
   - `UserAiAssistant.vue:73-80, 755-766` 与 `ActionProposalCard.vue:97-106` 未传 `:busy` / `:local-only`，`onExecuteProposal` 未检查 `card.status === 'running' || card.status === 'done'`，也未调用 `retireDecisions()`；用户双击可重复提交写请求，历史消息中的旧卡片可无限重放。
3. **流式取消与卸载竞态**：
   - `UserAiAssistant.vue:768-772` 的 `stop()` 未将当前 `reply.pending` 置为 `false`；`onEvent`（659-692）未检查 `controller.signal.aborted`；`finally`（747-752）未校验 `controller === turn`，快速连发时旧轮 `finally` 会把新轮 `streaming` 置为 `false`；同步兜底 `resolveTenantSlug()`/`askUserAi()` 未透传 `AbortSignal`；`onBeforeUnmount`（781-784）未中止进行中的流；`onInputKeydown`（526-546）与 `@keydown.enter.exact.prevent="onInputEnter"`（236）缺少中文输入法 `isComposing` / `keyCode === 229` 保护。

---

## 5. 现有额度、调用成本与限制机制

当前系统存在 **五层限制机制**，但存在两处关键缺口（主体配额默认关闭、DeepSeek 缺失定价导致预算闸不可用）：

1. **租户级月度 Token 配额（`ai_usage_quotas`）**：
   - 前置检查：`AiUsageService::checkQuota('text')`（超额按 `ai_tenant_configs.overage_action` 执行 `block`/`warn`/`allow`）。
   - 原子结算：`StreamUsageSettlementService` 在同一外层事务内提交 `ai_usage_settlements`（幂等键 `tenant_id + request_id + usage_kind`）+ 租户配额 + 主体配额；重复同 `request_id` 不重复扣减（隔离模拟实测 `quota_used` 保持 150），冲突 token 返回 409，`reconcile=true` 仅记审计不扣额。
2. **租户级月度金额预算（`ai_tenant_configs.monthly_budget_limit` + `AiUsageReservationService`）**：
   - 单位为「分」，预留与花费按「微元」比较（`AiUsageService.php:240-257`）。
   - 流式链路在 `UserAiStreamResolveController.php:163-164` 调用 `AiUsageReservationService::reserveStream()` 做并发在途预留（`held`/`expired`/`reconcile` 计入保守在途成本），防止并发流击穿预算。
   - **关键缺口（P1-02）**：`AiPricing::DEFAULT_PRICING`（`vendor/.../ai/Services/Agent/AiPricing.php:20-27`）仅包含 `gpt-4o*`、`gpt-3.5-turbo`、`qwen-plus`、`qwen-turbo`，**缺少 `deepseek-chat`、`deepseek-reasoner`、`qwen3.7-flash`**。一旦租户配置 `monthly_budget_limit > 0` 且 `overage_action=block`，调用 DeepSeek 会直接被 `AiUsageReservationService.php:67-68` 拒绝返回 **HTTP 402**（隔离模拟实测：`AI budget requires explicit model pricing: deepseek-chat`）。
3. **单用户主体级 Token 硬闸（`ai_actor_usage_quotas`）**：
   - 实现完整（`AiUsageService::checkActorQuota()` / `recordActorTextUsage()`，超额无视租户 `overage_action` 一律 402，隔离模拟实测 `limit=100, used=100` 时流式与同步均返回 402）。
   - **关键缺口（默认未启用）**：`mynet_api/config/user-ai.php:167` 默认 `USER_AI_SUBJECT_TOKEN_LIMIT = 0`（不限），且 `AiUsageService.php:319-322` 每次读取都以配置值覆盖库表 `text_token_limit`，因此生产未显式配置正数前，单用户无 Token 上限。
4. **速率限制（Rate Limit）**：
   - 公开接口：`throttle:user-ai` 默认 20 次/分钟/IP（`mynet_api/config/user-ai.php:162`）。
   - 流式回环：`throttle:user-ai-stream` 按 Node 透传的 `X-Client-IP` 分桶计数（`Routes/public.php:79-80`）。
   - 前端防抖：`UserAiAssistant.vue:614` 1.2 秒发送冷却（`SEND_THROTTLE_MS`）。
   - 本机 BYO 代理：`mynet_agent/mynetd/localapi/ai_proxy.go:69` 30 次/分钟。
5. **上下文与工具调用上限**：
   - 输入长度：前端 2000 字、Node `sanitizeMessages` 限轮次与单条长度、PHP `messages.*.content` 最大 20000 字。
   - 工具循环：`USER_AI_STREAM_MAX_TOOL_CALLS` 默认 2 次/轮（`Config/user-ai.php:162`）。
   - 首字节超时与心跳：Node `AI_STREAMING_LLM_TIMEOUT_MS` 默认 90s，心跳保活防反代 504。

---

## 6. 已实现但未启用的能力

| 能力 | 实现位置 | 当前未启用 / 未接线原因 |
|---|---|---|
| 单用户月度 Token 硬闸 | `AiUsageService.php:378-403`、`config/user-ai.php:167` | `USER_AI_SUBJECT_TOKEN_LIMIT` 默认 `0`（关闭） |
| 管理后台 `ai_providers` 多源配置与 `system_settings` 覆盖层 | `AiPlatformConfigService.php:56-65`、`AdminAiController.php` | 流式 `UserAiStreamResolveController.php:102-103, 178` 只读 `config('ai.providers.*')`，不查 DB 表 |
| 租户级前台用户 MCP 工具面开关 | `ai_tenant_configs.mcp_user_enabled`（默认 `0`） | 默认 fail-closed 关闭 |
| 模型别名路由表 | `AiModelAlias` / `ai_model_aliases` | 未配置别名记录 |
| Node 流式出站守护自定义关键词 | `server.ts:533-536`（`AI_STREAMING_OUTBOUND_KEYWORDS`） | 与 PHP `config/user-ai.php` 19 个关键词割裂，未自动同步 |
| C 端历史会话列表 / 详情 / 删除 API | `UserAiConversationController.php`（`GET/DELETE /api/v1/user-ai/conversations*`） | `mynet_gui` 尚未接入历史会话抽屉与恢复 UI |
| C 端会话过期清理命令 | `UserAiPruneConversationsCommand.php`（`user-ai:prune-conversations`） | 需生产 crontab / scheduler 显式配置每日执行 |
| 多端 `source` 区分（`desktop` / `web` / `miniapp`） | `UserAiStreamResolveController.php:80` | 仅允许 `h5,miniapp`，且 `server.ts:1120` 未透传 `source` |
| 同步问答多轮历史参数 | `UserAiRuntime::ask($question, $tenantId, $visitorKey, $history)` | `UserAiController::ask()` 未接收 `history` 参数，同步兜底恒为单轮 |

---

## 7. 按 P0 / P1 / P2 分类的问题和证据

### P0（阻断开箱即用或存在安全/数据一致性风险）

- **P0-01：流式与同步链路的 Provider / 模型 / 密钥配置分裂**
  - **证据**：
    - `vendor/.../user-ai/Http/Controllers/UserAiStreamResolveController.php:97-103, 177-179` 仅读 `config('user-ai.model.*')`（默认 `bailian` / `qwen3.7-flash`）与 `config('ai.providers.{provider}')`（`.env`），完全忽略 `ai_providers` DB 表与 `system_settings`；
    - `vendor/.../ai/Services/Ai/Drivers/LaravelAiDriverAdapter.php:62-63` 在同步 `/user-ai/ask` 路径下忽略 `config('user-ai.model.*')`，回退到 `config('ai.default_provider', 'openai')` 与 `config('ai.default_model', 'gpt-4o-mini')`；
    - `mynet_api/app/Providers/AiProviderConfigServiceProvider.php:32-59` 仅向 `config('ai.providers.deepseek')` 注入 `DEEPSEEK_BASE_URL`/`DEEPSEEK_API_KEY`，未覆盖 `user-ai.model.*` 与 `ai.default_provider`。
  - **实测证据**：`php-contract-probe.json` 中 `stream_resolve_valid.api_key_empty_despite_db_row = true`（即便 `ai_providers` 表存在 active `deepseek` 行，resolve 仍返回空 `api_key`）。
  - **影响**：若生产 `.env` 未同时配齐 `USER_AI_STREAM_PROVIDER=deepseek`、`USER_AI_STREAM_MODEL=deepseek-chat`、`AI_PROVIDER=deepseek`、`AI_MODEL=deepseek-chat` 与 `DEEPSEEK_API_KEY`，流式与同步将分别打向不同厂商/模型，或直接 422/500 不可用。

- **P0-02：流式出站守护与 PHP 合规/私钥关键词割裂**
  - **证据**：
    - `mynet_api/config/user-ai.php:133-158` 定义了 19 个 MyNet 合规与私钥关键词及专属兜底文案，仅由 PHP `OutboundContentGuard` 在同步 `/user-ai/ask` 生效；
    - `vendor/.../ai-streaming/node/src/server.ts:522-536` 仅读取 Node 进程环境变量 `AI_STREAMING_OUTBOUND_MESSAGE` 与 `AI_STREAMING_OUTBOUND_KEYWORDS`，`UserAiStreamResolveController` 未将 PHP 侧 `outbound_guard` 配置随 resolve 下发。
  - **影响**：若生产 Node systemd 环境未单独配置 `AI_STREAMING_OUTBOUND_KEYWORDS`，流式主链路将绕过 MyNet 的 19 个合规/私钥关键词拦截。

- **P0-03：前端 `UserAiAssistant.vue` 操作卡片防重放缺失与流式状态竞态**
  - **证据**：
    - `mynet_gui/src/components/ai/UserAiAssistant.vue:73-80, 755-766` + `ActionProposalCard.vue:97-106`：无 `executingProposal` 互斥锁、未校验 `card.status`、未传 `:busy`/`:local-only`、未调用 `retireDecisions()`；
    - `UserAiAssistant.vue:659-692, 719-752, 768-784`：`stop()` 未清 `reply.pending`、`onEvent` 未判 `signal.aborted`、`finally` 未判 `controller === turn`、同步兜底未传 `AbortSignal`、`onBeforeUnmount` 未中止流、`@keydown.enter.exact.prevent`（236 行）无 IME `isComposing`/229 保护。
  - **影响**：双击重复执行写操作、旧卡片重放、快速连发状态错乱、中文输入法回车误发送。

- **P0-04：前端跨账号 / 跨租户会话与缓存残留**
  - **证据**：
    - `mynet_gui/src/layouts/MainLayout.vue:287` 无 `v-if="user"`；
    - `mynet_gui/src/components/ai/UserAiAssistant.vue:364-376` 状态未随登出/切区清理；
    - `mynet_gui/src/stores/auth.ts:304-350, 384-421` 未清理 AI 状态、`tenantSlugCache`（`userAiChat.ts:246`）与 `cloudCache`（`localToolBridge.ts:758`）；
    - `mynet_gui/src/services/ai/actionProposals.ts:678-683` 的 `switch_tenant` 绕过 `authStore.switchTenant()`。
  - **影响**：同浏览器切换账号或网络区时，上一账号/上一网络区的对话内容、工具轨迹与缓存可能短暂暴露或串区。

- **P0-05：`UserAiStreamToolController` 缺少 L2 写操作确认门**
  - **证据**：`vendor/.../user-ai/Http/Controllers/UserAiStreamToolController.php:27-28, 59-66` 直接调用 `ToolRegistry::execute()`，未接入 operator 侧的 L2 确认门。
  - **影响**：当前仅因 12 个工具全为 L1 只读而未触发风险；AS15 若引入任何写工具，必须强制走「提案卡片 + 用户显式确认 + 正式 REST API」或服务端 L2 确认令牌，绝不可直接放行写工具。

- **P0-06：流式响应中途断开会再次提交原问题**
  - 独立验收以合成问题复现首段文字或工具调用帧后断流，两种情况均出现第二次同步请求。[浏览器复测](as02-cloud-audit-evidence/review_stream.jsonl)。
  - UserAiAssistant.vue 的网络错误分支没有检查此前已收到的事件。AS14 需在请求已受理或结果不明时停止自动重发，保留部分结果并提供查询。若同一意图允许重试，跨通道沿用同一请求标识，服务端核验结算幂等。没有真实扣费证据。

### P1（严重影响可用性、计费准确性或合规口径）

- **P1-01：入站守护硬编码通用 SaaS 文案，且系统提示词残留「转人工」矛盾指令**
  - **证据**：
    - `vendor/.../ai-streaming/node/src/server.ts:473-474` 与 `vendor/.../ai/Services/ContentGuardService.php:102` 硬编码「营销策划、客户管理、消息触达等」（隔离模拟 `php-contract-probe.json` 与 `node-sse-probe.json` 均复现）；
    - `vendor/.../user-ai/Services/UserAiRuntime.php:425, 496, 564` 在同步与流式系统提示词中均拼接「确需人工时可提示回复『转人工』」，与 `mynet_api/app/Services/Ai/Tools/MyNetUtcStatusTool.php:63`（「Web 端助手无人工客服坐席，请勿引导用户回复『转人工』』」）直接矛盾。

- **P1-02：`AiPricing` 缺失 DeepSeek 与 Qwen3.7 定价，开启月度预算即 402 阻断**
  - **证据**：`vendor/.../ai/Services/Agent/AiPricing.php:20-27` 仅含 `gpt-4o*`/`gpt-3.5-turbo`/`qwen-plus`/`qwen-turbo`；隔离模拟 `php-contract-probe.json` 实测 `stream_resolve_deepseek_budget_402` 返回 HTTP 402 `AI budget requires explicit model pricing: deepseek-chat`。

- **P1-03：Node 流式出站守护命中后未发 `d:` 结束帧，连接挂起**
  - **证据**：`vendor/.../ai-streaming/node/src/server.ts:634-642` 在 `createOutboundGuardTransform` 中调用 `stopStream()` 后未发送 `finish-step`/`finish` 帧；隔离模拟 `node-sse-probe.json` 实测 `outbound_guard_interception` 中 `intercepted=true`、`leaked_src_modules=false`，但 `has_finish_frame=false` 且流持续挂起直至超时（1503ms 被测试超时截断）。

- **P1-04：同步 `/user-ai/ask` 能力受限且结算非幂等**
  - **证据**：`vendor/.../user-ai/Http/Controllers/UserAiController.php:72-135, 178-188` 仅接受 `tenant_slug`/`question`/`visitor_key`（无 `history`、无 `conversation_id`、不调用 `mynet_user_*` 工具），且 `settleStreamUsage()` 传入 `requestId: null`（非幂等）。

- **P1-05：流式 `resolve` 先落库 user 消息，失败/中止后残留孤儿会话**
  - **证据**：`UserAiStreamResolveController.php:113-118, 171-174` 在 Node 检查 `api_key` 或调用 LLM 之前即创建 `user_ai_conversations` 并写入 user 消息；若后续缺 key（500）或用户立即中止，数据库残留只有 user 消息、无 assistant 回复的孤儿会话。

- **P1-06：`source` 枚举过窄（`h5|miniapp`）且 Node 未透传 `source`**
  - **证据**：`UserAiStreamResolveController.php:80` 仅允许 `h5,miniapp`（隔离模拟实测 `source=desktop` 返回 422）；`server.ts:1120` 未向 PHP 传递 `source`，导致所有 Web/Desktop 会话均被记为 `h5`。

- **P1-07：Node 用量补报 Spool 默认落 `/tmp` 且含明文 Bearer Token**
  - **证据**：`server.ts:692-695` 默认 `USAGE_SPOOL_PATH = join(tmpdir(), 'ai-streaming-usage-spool.ndjson')`，24h TTL 内持久化 `auth.authorization` Bearer Token；多实例或重启清理 `/tmp` 时存在凭据残留与补报丢失风险。

- **P1-08：Cloudflare Error 1010 拦截默认 Python User-Agent**
  - **证据**：`live-unauth-probe.txt` 实测 `api.mynet.club` 与 `my.mynet.club` 对默认 `Python-urllib` UA 返回 HTTP 403 Cloudflare Error 1010，自动化监控/验收脚本需配置正常 `User-Agent`。

### P2（工程治理与体验完善项）

- **P2-01：自动化测试覆盖缺口**：`mynet_api` 缺少 `/api/v1/user-ai/*` 与 `/api/v1/user-ai/stream/*` HTTP 集成测试；`mynet_gui` 缺少 `UserAiAssistant.vue` 组件测试。
- **P2-02：历史会话与清理闭环未接线**：后端已实现 `GET/DELETE /api/v1/user-ai/conversations*` 与 `user-ai:prune-conversations`，前端未接入历史会话 UI，生产定时任务状态待核查。
- **P2-03：主体级配额默认关闭**：`USER_AI_SUBJECT_TOKEN_LIMIT=0`，上线放量前建议按运营成本策略评估是否开启合理上限。
- **P2-04：本机 BYO 代理与云端助手入口边界**：`mynet_agent/mynetd/localapi/ai_proxy.go:28-62` 已具备 SSRF 防护与 30/min 限流，但 `mynet_gui` 中 BYO 与官方云端助手的切换提示与额度归属说明可进一步清晰化。

---

## 8. 业务仓与框架模块各自需要承担的改造

> 严格遵守架构红线：**禁止直接修改 `mynet_api/vendor/` 下任何框架代码**；框架能力缺口必须在框架仓（`dsplat/multi-tenant-saas` / `dsplat/multi-tenant-saas-module-*`）修复发版后，由 `mynet_api` 通过 Composer 升级消费。

### 8.0 框架复用边界（第二轮补审，优先于下列改造建议）

本次静态核对本地源码、Composer 锁文件及安装清单。以下区分 MyNet 已安装能力与上游可选能力，未验证生产部署或真实扣费。

| 来源 | 核对入口 | 复用范围 |
|---|---|---|
| multi_tenant_saas @ 0485c03e | src/Modules/Billing/Services/CreditAccountService.php、src/Modules/Ai/Services/AiUsageReservationService.php | 账户与用量预留基础能力 |
| multi-tenant-saas-modules @ 84a8721 | src/Modules/AiCredit/{composer.json,Routes/public.php,Services/ManagedInference.php,Services/PersonalBilling.php} | 个人额度、预留、结算、退款、兑换和订单。同步 ask 按租户、用户和客户端请求标识防重，派发后结果不明进入待核对 |
| multi-tenant-saas-front @ 512064c | packages/web-views/src/components/AiCreditPanel.vue、packages/user-ai-core/src/session.ts | 额度面板、购买流程和会话状态。MyNet GUI 接入前核对组件依赖与身份切换 |
| mynet_api | composer.lock 与 vendor/composer/installed.json | 主框架 dev-main @ e5e87439，ai、ai-streaming、user-ai 均为 v3.35.0，未安装 ai-credit。已有流式租户及主体用量结算见全文 StreamUsageSettlementService 记录 |

**任务顺序**

1. AS14 先做会话隔离、停止与断流防重发、历史恢复。AS15 聚焦设备授权、写操作确认和执行去重。BYO 不自动转入官方服务。两项均不依赖个人额度商城。
2. 先用现有 UserAi 验证租户预算、主体限额、断流、重复回调与同步兜底。一次请求的重复回调与用户端发起两次不同请求分别验收。P1-02 属于启用预算时的成本配置核查，不能据此推导需要个人收费。
3. 如需个人额度，先核对可用发行版本与依赖。AiCredit 声明主框架、base、commerce、order、pay、coupon、user-ai 均需 ^3.50。隔离验证迁移、授权与回滚后再决定启用。同步 /ai-credit/ask 与 /user-ai/stream 是独立入口，须验证多轮、工具、取消和结算归属，禁止同一轮同时调用两条问答链路。
4. MyNet 不自建账户、价表、预扣、结算、退款或支付模块。下列框架事项先在目标版本复核，仅将仍可复现的差距反馈上游，不改 vendor。

### 8.1 业务仓改造清单

| 仓库 | 改造项 | 对应问题 |
|---|---|---|
| `mynet_api` | 1. 在 `config/user-ai.php` 或 `AiProviderConfigServiceProvider` 中统一声明默认 `model.provider=deepseek`、`model.model=deepseek-chat`（或明确生产 `.env` 四项对齐清单），消除流式/同步分裂 | P0-01 |
| `mynet_api` | 2. 按实际启用模型核对框架成本配置，启用月度预算时验证正常放行与超限拒绝 | P1-02 |
| `mynet_api` | 3. 在 `config/ai.php` 覆盖 `content_guard.message` 为 MyNet 合规文案，消除「营销策划、客户管理、消息触达等」通用 SaaS 残留 | P1-01 |
| `mynet_api` | 4. 为 `/api/v1/user-ai/*` 与 `/api/v1/user-ai/stream/*` 补齐 HTTP 集成测试（含跨租户、跨用户、幂等结算、出站守护、402 额度） | P2-01 |
| `mynet_api` | 5. 生产部署清单固化：Node systemd 同步注入 `AI_STREAMING_OUTBOUND_KEYWORDS`（与 `MyNetUserAiProfileResolver::complianceKeywords()` 一致）、`AI_STREAMING_USAGE_SPOOL` 指向持久化私有目录、配置 `user-ai:prune-conversations` 定时任务 | P0-02, P1-07, P2-02 |
| `mynet_gui` | 1. `UserAiAssistant.vue` 增加 `executingProposal` 互斥锁、`card.status` 校验、`:busy`/`:local-only` 绑定与 `retireDecisions()` | P0-03 |
| `mynet_gui` | 2. 修复流式竞态：`stop()` 清 `reply.pending`、`onEvent` 判 `signal.aborted`、`finally` 判 `controller === turn`、同步兜底透传 `AbortSignal`、`onBeforeUnmount` 中止流、回车增加 IME `isComposing`/229 保护 | P0-03 |
| `mynet_gui` | 3. 登出与切区（`stores/auth.ts`）统一清理 `UserAiAssistant` 状态、`resetTenantSlugCache()`、`cloudCache`；`MainLayout.vue` 增加 `v-if="user"`；`actionProposals.ts` 的 `switch_tenant` 改走 `authStore.switchTenant()` | P0-04 |
| `mynet_gui` | 4. 补齐 `UserAiAssistant.vue` 与 `userAiChat.ts` 单元测试，并接入历史会话列表/恢复/删除 UI（按需） | P2-01, P2-02 |
| `mynet_agent` | 1. 保持 `relaypolicy` 白名单最小化（仅放行 `/api/v1/user-ai` 与 `/ai-stream/`，严禁放行 `/admin` 与含 `%` 路径）；若 AS15 新增本机工具桥接，仅通过 `localapi` 独立受控端点暴露，不扩大云端中继面 | P0-05 |

### 8.2 框架模块改造清单（需在框架仓发版后升级）

| 框架模块 | 改造项 | 对应问题 |
|---|---|---|
| `dsplat/multi-tenant-saas-module-user-ai` | 1. `UserAiStreamResolveController` 支持读取 `AiPlatformConfigService`（`ai_providers` 表 / `system_settings`）作为 `config('ai.providers.*')` 的上层覆盖，并支持将 `outbound_guard` 关键词与兜底文案随 resolve 下发给 Node | P0-01, P0-02 |
| `dsplat/multi-tenant-saas-module-user-ai` | 2. `UserAiRuntime.php:425, 496, 564` 移除硬编码「确需人工时可提示回复『转人工』」，改为可配置项或交由业务 persona 控制 | P1-01 |
| `dsplat/multi-tenant-saas-module-user-ai` | 3. `UserAiStreamResolveController.php:80` 扩展 `source` 枚举支持 `web`/`desktop`；优化会话创建时机（首包成功或延迟落库，避免失败/中止留孤儿会话） | P1-05, P1-06 |
| `dsplat/multi-tenant-saas-module-user-ai` | 4. `UserAiStreamToolController` 预留 L2 确认门接口（拒绝未经确认的 L2 写工具直接执行） | P0-05 |
| `dsplat/multi-tenant-saas-module-ai-streaming` | 1. `node/src/server.ts` 消费 resolve 下发的 `outbound_guard` 配置（与 PHP 单一事实源对齐）；修复 `createOutboundGuardTransform` 命中 `stopStream()` 后未发 `d:` 结束帧导致连接挂起的问题 | P0-02, P1-03 |
| `dsplat/multi-tenant-saas-module-ai-streaming` | 2. `server.ts:1120` 透传 `source`；`USAGE_SPOOL_PATH` 默认路径改为可配置持久化目录并支持加密/脱敏存储凭据 | P1-06, P1-07 |
| `dsplat/multi-tenant-saas-module-ai` | 1. `LaravelAiDriverAdapter` 与 `UserAiRuntime` 统一模型/provider 解析口径，避免同步/流式分裂；`AiPricing` 补齐主流国产模型定价或支持业务配置自动合并 | P0-01, P1-02 |

---

## 9. 官方助手达到开箱即用还缺少哪些条件

1. **生产配置与运维核查（上线前必做）**：
   - [ ] 核对生产 `mynet_api/.env` 中 `USER_AI_STREAM_PROVIDER=deepseek`、`USER_AI_STREAM_MODEL=deepseek-chat`、`AI_PROVIDER=deepseek`、`AI_MODEL=deepseek-chat`、`DEEPSEEK_API_KEY` 全部就位且一致；
   - [ ] 核对生产 Node SSE 进程环境变量 `AI_STREAMING_OUTBOUND_KEYWORDS` 已同步 MyNet 19 个合规/私钥关键词与兜底文案；
   - [ ] 核对生产 `AI_STREAMING_USAGE_SPOOL` 指向非 `/tmp` 的持久化私有目录（0600）；
   - [ ] 核对生产 `external_kb_connections`（或 `system_settings` 平台知识库）与 `ai_tenant_configs` 已按预期配置；
   - [ ] 配置每日定时任务执行 `php artisan user-ai:prune-conversations`。
2. **代码缺陷修复（开箱即用前必做）**：
   - [ ] 修复 P0-03（`UserAiAssistant.vue` 防重放、流式竞态、IME 回车）与 P0-04（登出/切区状态与缓存清理、`switch_tenant` 走 `authStore`）；
   - [ ] 修复 P1-01 文案。启用月度预算时按 §8.0 验证 P1-02；
   - [ ] 推动框架侧修复 P0-01、P0-02、P1-03（出站守护流未收尾）。
3. **授权真实云端端到端验收（独立验收必做）**：
   - [ ] 提供已授权的 MyNet 测试租户账号（至少 2 个同租户用户 + 1 个跨租户用户）与受控测试额度；
   - [ ] 在授权隔离测试租户和批准的测试额度内完成：登录态 `capabilities` 13 工具校验、真实 DeepSeek 流式首帧与工具调用、客户端点击 Stop 后 `aborted` 结算与 0 条半截消息落库、跨用户会话 404 隔离、同步兜底 `/user-ai/ask`、出站合规拦截、额度扣减与 402 拦截全链路实测。

---

## 10. 对 AS14、AS15 的具体开发输入

### 10.1 对 AS14（云端助手前端体验、状态安全与会话闭环）的直接输入

1. **必须先修的 P0 状态机与并发契约**：
   - **提案卡片状态机**：`pending → running → done | error | cancelled | retired`。同一时刻全局仅允许 1 个 `executingProposalId`；`done`/`cancelled`/`retired` 卡片禁止再次触发 `executeActionProposal`；新轮对话开始或切换会话时调用 `retireDecisions()` 将旧卡片置为 `retired`；模板必须传入 `:busy="executingProposalId !== null"` 与 `:local-only="false"`。
   - **流式轮次令牌（Turn Token）**：每次 `send()` 生成局部 `const turn = new AbortController()`，所有 `onEvent`、`catch`、`finally` 必须先校验 `if (controller !== turn) return`；`stop()` 立即置 `reply.pending = false` 并 `turn.abort()`；`onBeforeUnmount` 必须调用 `stop()`；同步兜底 `resolveTenantSlug()` 与 `askUserAi()` 必须透传 `signal: turn.signal`。
   - **输入法保护**：`UserAiAssistant.vue:236` 的 `@keydown.enter.exact.prevent` 必须在 `onInputEnter(event)` 开头拦截 `event.isComposing || event.keyCode === 229`。
2. **跨账号 / 跨租户隔离契约**：
   - `MainLayout.vue:287` 改为 `v-if="authStore.isAuthenticated"`（或监听 `authStore.user?.user_id` 与 `authStore.currentTenant?.tenant_id` 变化立即重置 `messages`、`conversationId`、`toolTraces`、`sources`、`error`、`fallbackNotice` 并中止进行中的流）。
   - `stores/auth.ts` 的 `logout()` 与 `switchTenant()` 必须调用 `resetTenantSlugCache()` 与 `resetCloudToolCache()`；`actionProposals.ts:678-683` 的 `switch_tenant` 必须改调 `authStore.switchTenant(tenantId)`。
3. **历史会话接入契约（后端已就绪，可直接消费）**：
   - `GET /api/v1/user-ai/conversations?tenant_slug=<slug>&page=1&per_page=20`（列表）
   - `GET /api/v1/user-ai/conversations/{id}?tenant_slug=<slug>`（恢复历史消息，注意他人/不存在返回 404）
   - `DELETE /api/v1/user-ai/conversations/{id}?tenant_slug=<slug>`（删除会话）
   - 注意：同步兜底 `/api/v1/user-ai/ask` 当前不支持 `conversation_id` 与 `history`，切回流式时以 `conversationId` 续接。
4. **前端测试基线**：直接复用 `as02-cloud-audit-evidence/gui-contract-probe.json` 中的 8 组契约断言，沉淀为 `mynet_gui` 正式单元测试。

### 10.2 对 AS15（云端助手能力扩展、工具面与写操作安全边界）的直接输入

1. **工具注册与暴露红线**：
   - 所有新增云端工具必须在 `mynet_api/app/Providers/AiToolServiceProvider.php` 注册，并**同步**登记到三处：
     1. `config/user-ai.php` 的 `tool_surface.allowed`（fail-closed 白名单）；
     2. `config/user-ai.php` 的 `tool_surface.labels`（前端工具胶囊中文文案）；
     3. `AiToolServiceProvider::registerPlatformBypass()` 的 `ai.tool_platform_bypass`（否则 `ToolRegistry` 按模块解析失败直接拒绝）。
   - 所有无参数工具必须省略空 `properties: []`（`normalizeEmptyParameterSchemas` 已兜底，新增工具 schema 仍应直接写合法 JSON Schema）。
2. **写操作安全铁律（严禁绕过确认门）**：
   - `UserAiStreamToolController.php:59-66` 当前**没有 L2 确认门**，因此**严禁**将任何直接写库/改配置/删资源的工具注册进 `tool_surface.allowed`。
   - 所有云端写操作必须延续 `mynet_user_propose_action` 模式：工具仅做只读属主校验与参数归一化，返回结构化提案卡片（`proposed: true`，零 DB 写入），由前端展示确认卡片（高危操作需显式勾选），用户确认后由前端携带用户 JWT 调用正式 REST API 执行。
   - 严禁暴露节点私钥生成/替换/吊销（`keys`）、平台/租户后台管理（`admin`/`console`）或任意本机系统命令。
3. **数据隔离与合规红线**：
   - 每个新工具必须使用 `tenant_id = $tenantId` 且 `user_id = $this->actorId()` 双条件过滤，禁止从模型入参接收 `user_id` 或 `tenant_id`。
   - 严禁在工具返回中输出私钥、`back_priv`、内部路径、未脱敏密钥或 `internal` 受众知识库文档。
   - 新增模型（如 DeepSeek / Qwen3.7）若启用 `monthly_budget_limit`，先验证目标框架版本能解析模型成本，缺失时反馈上游。
4. **验收门禁**：
   - 每个新增工具必须配套 `MyNetAiToolsTest` 级别的跨用户/跨租户隔离单测 + `/api/v1/user-ai/stream/tools` 白名单 403 回归测试，并在获得授权测试租户后完成真实云端端到端验收。
