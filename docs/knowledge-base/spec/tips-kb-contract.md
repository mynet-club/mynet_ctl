# SPEC: tips/小助手知识库蒸馏清单与 JSON 契约（tips-kb）

> **SSOT 位置**：`mynet_ctl/docs/knowledge-base/spec/`
> **机器可读形态**：[schemas/tips-kb.schema.json](schemas/tips-kb.schema.json)
> **适用**：`mynet_ctl`（分发）· `mynet_agent`（本机缓存透出）· `mynet_gui`（基线与消费）· `mynet_api`（云端透出）；小助手与 tips 两条消费线
> **状态** 统一知识库 v20261231.1，客户端使用本机入口。

## 0. 范围

**定义**：知识库 md 源 → chunk 的**蒸馏清单**（§4）、`tips-kb.json` 的**载荷契约**（§2）、
**分发/缓存/合并语义**（§3）、**tips 联动字段**（§5）。

**不定义**（属小助手接入线，另行落 spec）：小助手 BFF/LLM 接入架构、工具调用与权限、
对话协议；tips 文案的 AI 生成；英文版蒸馏；chunk 向量化与语义检索；delta 增量协议。

**为什么是这份合同**：tips 体系是前端静态注册表（`mynet_gui/src/services/tips/TipsRegistry.ts`
约 18 条 i18n 文案 + `TipsEngine` 调度；后端智能建议端点已下架，见 `mynet_api/app/Modules/VPN/Routes/api.php:245`），
小助手需要的是**深知识**——排障手册、检查清单、帮助文档。二者分工：tips 主动引导、
小助手被动答疑；本合同的知识库是小助手的上下文来源，tips 经 `kbChunkIds` 深链到它。

---

## 1. 角色与数据流

唯一公开编辑源为 [help.md](../public/help.md)。CTL 构建一份全量快照。Agent 启动及每小时刷新本机缓存，API 调度器每小时同步到独立版本目录。API 的公共检索、文档、JSONL 和系统 AI 检索共用同一个注册表。私人排障案例、工具定义、模型指令及权限策略不进入公开知识库。

## 2. JSON 契约（规范性）

载荷 = **manifest + chunk 记录**两层，单文件全量分发（v1 无 delta 协议）。完整 JSON Schema
见 [schemas/tips-kb.schema.json](schemas/tips-kb.schema.json)，该文件是字段合法性的唯一机器判据。

### 2.1 顶层（manifest）

| 字段 | 类型 | 必填 | 语义 |
|---|---|---|---|
| `version` | string | ✅ | 内容版本标识（建议 `v<YYYYMMDD>.<n>` 或全文 sha256 前 12 位）。**不参与合并判定**，仅用于新鲜度展示、日志与条件拉取 |
| `generated_at` | string | ✅ | ISO 8601（UTC），蒸馏产物生成时刻 |
| `lang` | string | ✅ | BCP-47；v1 固定 `zh-CN` |
| `chunks` | array | ✅ | chunk 全量列表（可为空数组；空数组也有权威性 = 撤回全部，同 `mynet_agent/shared/config/proxy_domain_baseline.go:10` 口径） |

### 2.2 chunk

| 字段 | 类型 | 必填 | 语义 |
|---|---|---|---|
| `id` | string | ✅ | 全库唯一；`^[a-z0-9]+(-[a-z0-9]+)*$`；**发布后不改语义、不复用**（改名 = 删旧增新） |
| `title` | string | ✅ | 单行标题（用户可读，中文） |
| `tags` | string[] | ✅ | 1–8 个，kebab-case，用于检索过滤（如 `connectivity` `troubleshoot` `zip`） |
| `body` | string | ✅ | Markdown 正文。**单一主题**，≤ 1500 汉字为初值（超限必须拆 chunk）；可含命令，不得含凭据/私钥/内网地址/个人数据 |
| `source` | object | ✅ | 蒸馏出处（证据可查）：`{"file": "mynet_ctl/docs/knowledge-base/troubleshoot-connectivity.md", "section": "2. 步骤 B —— 密钥正确交换"}`；`file` 为 workspace 相对路径 |
| `sha256` | string | ❌ | `body` 的 sha256 十六进制；建议给，供客户端跳过未变更 chunk |

### 2.3 删除 / 改名 / 回滚语义

- **manifest 的 `chunks` id 集是权威全量**。客户端合并后，本地缓存中不在此 id 集的 chunk 一律删除。
  删除与改名因此天然生效：源文档删节 → 蒸馏产物少 id → 客户端收敛，无需 tombstone。
- 回滚时从归档恢复对应正文并升一个新内容版本。API 拒绝低于随包版本或已同步版本的快照，同版不同内容也会拒绝覆盖已有缓存。Agent 按权威全量合并。

### 2.4 内容安全

- 蒸馏源文件必须带 YAML frontmatter `security_class: public`（约定出处：`docs/knowledge-base/skill-kit.md:19`；
  `/d/docs/` 的准入注释同口径，见 `mynet_ctl/app/Http/Controllers/Api/V1/DocsController.php:20`）。
  **没有该前置的文件不得进入蒸馏清单**。
- chunk 生成后按 `make guard` A1/A2 同口径复审：无硬编码凭据、无私钥材料；内网 IP、生产主机名
  一律改写为占位符。复审记录跟蒸馏产物入库。

---

## 3. 分发与缓存合同

### 3.1 离线基线

Desktop 安装包通过 release-lock.json 核对随包 share/tips-kb.json。API 随包基线由同一份 CTL 快照生成到 docs/kb，目录仅存生成件。GUI 使用上次验证成功的公共 JSONL 缓存。

### 3.2 在线（ctl `/d/kb/`）

- **端点**：
  - `GET /d/kb/tips-kb.json` —— 全量载荷，`Content-Type: application/json; charset=utf-8`
  - `GET /d/kb/tips-kb.json.sha256` —— 同文校验和，`text/plain`，格式 `<sha256>  tips-kb.json\n`
- **语义照抄 `/d/docs/` 先例**（`mynet_ctl/routes/web.php:37` + `DocsController`）：无认证、可 CDN、
  `Cache-Control: no-cache`、响应头带校验和与版本（`X-KB-Checksum` / `X-KB-Version`）、
  allowlist 准入、读分发产物不做二次拷贝。
- **为什么并列 `/d/kb/` 而不并入 `/d/docs/`**：`DocsController::show()` 对非校验分支硬编码
  `text/markdown`（`mynet_ctl/app/Http/Controllers/Api/V1/DocsController.php:57`），JSON 件需要 `application/json`；
  并列新组不动 `/d/docs/` 既有合同。
- **条件拉取**：客户端带 `If-None-Match: "<全文sha256>"`（ETag = 全文 sha256，与 sidecar 同值），
  未变更回 304，跳过合并。
- **产物入库**：蒸馏产物提交入 ctl 仓（`scripts/tips-kb/tips-kb.json`，同 `scripts/proxy-lists/proxy-domains.txt`
  先例——发布后公开下载逐字节一致、内容 SHA 可比对），发布脚本同步到 `/d/kb/` 下载位。
  **md 源是 SSOT，JSON 是构建产物**：手改 JSON 不作为源，随源重建后整体替换。

### 3.3 客户端读取路径

本机 Agent 提供 GET /api/v1/kb/tips-kb.json。小助手沿用业务 API 的 /api/v1/public/kb/manifest、chunks.jsonl、docs、search。JSONL 另有独立 SHA-256，跨请求内容变化时保留旧缓存。两种视图的摘要不能直接比较，核对版本、条目与正文。

API 仅通过固定 HTTPS 端点同步，校验响应摘要与正文摘要后写入 storage/app/ctl-kb，最后原子切换 active。请求处理不依赖 CTL 在线。调度器需要与 Web 服务共享对应存储。

### 3.4 合并算法（规范性，按 chunk id 增量合并）

1. 完整拉取 `tips-kb.json`（或 304 跳过）；
2. 校验全文 sha256（sidecar 或 `X-KB-Checksum`），不匹配**丢弃本次载荷**；
3. **id-keyed reconcile**：对 `manifest.chunks` 逐 id upsert（同 id 以载荷为准）；
   本地缓存中 id 不在 `manifest.chunks` 的条目**删除**；
4. 基线与在线的关系：在线 manifest 成功合入后即权威（其 id 集为有效集，基线独有 id 随之删除）；
   拉取失败/无网时有效集 = 最后一次成功缓存，再退基线；
5. 幂等：同一 manifest 重复合并不改变有效集。

### 3.5 失败与回退

- 拉取失败、超时、校验不过：**保留此前成功缓存**（先例：域名清单「失败不替换基线」，见
  `mynet_agent/shared/config/proxy_domain_baseline.go` 一族与 `mynet/proxy_domain_baseline.go`），**永不清空等重拉**。
- Desktop 离线基线随安装包携带，首次启动时由 Agent 导入。

---

## 4. 内容维护和验收

1. 在公开 help.md 中按二级标题维护条目，格式为 id | 空格分隔的标签 | 标题。保留 30 个历史 ID 和局域网判断条目 nc-lan-direct，另有 9 个兼容 mynet-* 文档与 14 个平台及操作条目。完整顺序见 tests/Unit/TipsKbArtifactTest.php。新增或撤回时同步更新断言。
2. 升级 scripts/tips-kb/build_tips_kb.py 的 VERSION，运行 python3 scripts/tips-kb/build_tips_kb.py。生成器归档上一份原始文件。不要用格式化工具改写快照，否则 Agent 再编码后的摘要可能不同。
3. 制作新离线基线时，在 API 仓运行 php scripts/gen-system-kb-tips.php，核对 docs/kb/VERSION 与生成件。Desktop 的 release-lock.json 同步更新 tips_kb.version 和 sha256。日常在线内容更新不需要重新打包。
4. 首次切换先提供 CTL 快照，再启用新版 API 与调度器。php artisan mynet:kb-sync 可立即同步。核对 API manifest、旧文档链接和本机 Agent 的有效内容。GUI 在本地客户端检查更新后，分别检索手机换网、好友解除和出口恢复。
5. 本批公开条目已核对本机入口、诊断脱敏、旧链接、平台差异及授权边界。未开放的套餐、贡献收益和网关策略不承诺可用。

## 5. tips / 小助手联动

- **`TipConfig` 增可选字段 `kbChunkIds?: string[]`**，落点 `mynet_gui/src/types/tips.ts:146`
  的 `TipConfig` 接口（现有字段 id/type/stage/trigger/display/actions 等不动）。
- 在 `TipsRegistry.ts` 的各 tip 配置上填 `kbChunkIds`（如邀请码 tip 指向 `help-registration`）；
  tips UI 的「需要帮助？」动作携带该列表进小助手，作为**显式预置上下文**。
- 小助手检索（v1）= 显式 `kbChunkIds` + `title`/`tags` 关键词匹配（客户端过滤）；
  chunk 作为上下文注入，**不实时生成 tips 文案**（tips 文案仍归 i18n 静态注册表）。

---

## 6. 非目标

- 小助手接入架构（BFF/LLM/工具调用/配额审计）——属小助手接入线；
- tips 文案 AI 生成或实时生成；
- 英文版蒸馏（`lang` 字段已留位，v1 只有 `zh-CN`）；
- chunk 向量化 / 语义检索 / RAG 基础设施；
- delta 增量协议（全量与摘要校验）。

---

## 7. 开放问题

| # | 问题 | 倾向 |
|---|---|---|
| O2 | `node-connectivity-checklist.md` §5 进程生命周期铁律、`troubleshoot-connectivity.md` §9 是否入公开库 | 安全审查后定；默认不入 |
| O3 | body 体量上限终值（1500 汉字为初值） | 首批蒸馏后按实际分布校准 |
