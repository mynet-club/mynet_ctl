# MyNet 生态系统知识库

> [MynetGNB 首版与双线维护规划](spec/mynetgnb-release-plan.md) · 当前仅维护 1.7.0-beta，合入作者正式版并验收后转为 1.7.0，再开 1.7.1-beta。受管版须带 Probe，独立开源 MynetGNB 排除 Probe。

> [MyNet 全球运营纲要](mynet-operations.md) · 董事会讨论稿，涵盖租户运营、带宽市场、结算与首期试点。

> [商业业务架构](spec/mynet-commercial-architecture.md) · [框架与 MyNet 模块归属及开发计划](spec/mynet-commercial-module-plan.md) · [线上签约、调度会员与技术缺口](spec/mynet-commercial-technical-plan.md) · [首期商业试点计划](mynet-pilot-plan.md)。租户可兼任客户、经营者与供应商，商业模块按合同范围开通。

> [发布职责与入口](spec/release-ownership.md) · 客户端 v2 发布、100.20 直传与通用流水线

> [两专项联合开发顺序与直接依赖（43 项）](spec/assistant-package-order.md) · 首轮已验收，[第二轮 PU02 与 AS02 交接](spec/round-02-pu02-as02.md)。

> 2026-12-18 · [助手 v2.0 定稿](spec/assistant-v2.md) · [动作与确认清单](spec/assistant-v2-actions.md) · [开发验收 AS01–AS17](spec/assistant-v2-plan.md)

> 2026-12-18 设计定稿 · [分包与双模升级 v2.1](spec/package-upgrade-v2.1.md) · [跨仓任务与验收 PU01–PU26](spec/package-upgrade-v2.1-plan.md)

> **维护位置**：`mynet_ctl/docs/knowledge-base/`  
> **维护原则**：本知识库是 MyNet 项目群的 **Single Source of Truth（SSOT）**，所有子项目的 agent 说明都应引用本知识库。
> 
> **状态列**：`现行` = 以它为准 ｜ `冻结` = 不再改，仍可查 ｜ `已被取代` = 有后继 ｜ `归档` = 过程记录，不再改
> 
> 目录级完整盘点见 [archive/2026-10/docs-census-20261001.md](archive/2026-10/docs-census-20261001.md)（2026-10-10 归档）。

---

## 2026-10-13 对账治理入口

- [八轨合并台账](audit-consolidated-2026-10-13.md)：完整来源、去重、当前状态与原文合订。
- [治理计划](governance-plan-2026-10-13.md)：全部剩余工作包、依赖、裁决与验收。
- [接续证据](governance-followup-2026-10-13.md)：已完成批的具体测试结果。
- [mynetd Ops 合同](spec/mynetd-ops-contract.md)：执行器命令面/信封/B2（G3.a 冻结）。

## 0. 开工必读（新会话从这里进）

- [P1 多出口与代理兜底交接](p1-handoff-2026-12-27.md) 记录运行规则、本地验证和真机验收范围。

> **产品事实层（AI 产品知识库入口）**：回答「产品是什么、怎么装、怎么用、怎么排错」只看这组——
> 产品形态 [brand-guide.md](brand-guide.md) §5 · [conventions.md](conventions.md) 产品标识 ｜
> 架构 [mynet-overview.md](mynet-overview.md) · [architecture.md](architecture.md) · [ecosystem.md](ecosystem.md) ｜
> 技术参考 [mynet.md](mynet.md) · [network-topology.md](network-topology.md) ｜
> 安装/生命周期 [spec/lifecycle-contract.md](spec/lifecycle-contract.md) · [spec/paths.md](spec/paths.md) ｜
> API [api-specification.md](api-specification.md) · [spec/local-api.md](spec/local-api.md) · [spec/v1-error-codes.md](spec/v1-error-codes.md) · [spec/v1-permission-matrix.md](spec/v1-permission-matrix.md) ｜
> 排错/运维 [troubleshoot-connectivity.md](troubleshoot-connectivity.md) · [tcp-tunnel-experience.md](tcp-tunnel-experience.md) · [gnb-suite-runbook.md](gnb-suite-runbook.md) · [deployment-registry.md](deployment-registry.md)。
> 其余（计划、审计、治理、项目记忆、rc6/o7 执行记录）属**开发过程层**，不进产品问答。

| 文件 | 回答的问题 | 状态 |
|------|-----------|------|
| [project-memory.md](project-memory.md) | **当前状态与持续约定** — UTC 搁置、API 更名、小闭环入口 | 现行 |
| [workspace-review-20261010.md](workspace-review-20261010.md) · [spec/platform-lifecycle-build-playbook.md](spec/platform-lifecycle-build-playbook.md) | **跨平台当前审查与规划** — 安装/接口/运行/更新分层、条件编译、发行合同；含公司 .178 与家庭 .182 身份澄清 | 规划，运行时未实施 |
| [spec/proxy-permission-loop-playbook.md](spec/proxy-permission-loop-playbook.md) | **当前小闭环** — 出口授权到应用与撤销的验收 | 现行 |
| [AGENTS.md](AGENTS.md) | **怎么干活** — 硬约束 · 工作方法 · 安全红线 · 坑 · DoD | 现行 |
| [mynet-overview.md](mynet-overview.md) | **为什么这么设计** — 九条主线、L1–L7、决策记录 | 现行 |
| [repo-migration.md](repo-migration.md) | **仓库怎么建、代码怎么搬** — 9 阶段 + 搬运清单 + 隐性知识 | 现行 |
| [dev-plan.md](dev-plan.md) | **建完做什么** — 77 项计划顺序表（S 段跟踪入口） | 现行 |
| [long-range-plan-deep.md](long-range-plan-deep.md) | **现在真正该做什么** — V0–V5 波次 + 人工闸门 + 反纸面达成五条 | 现行 |
| [cross-project-issues.md](cross-project-issues.md) | **欠了什么债** — CPI 台账（发现即记，修好移入已修复） | 现行 |
| [upstream-dsplat-issues.md](upstream-dsplat-issues.md) | **哪些是框架的锅** — 上游缺陷 + 可粘贴提示词 | 现行 |

任务 ID 唯一标识在 `dev-plan.md` §3（S 段）；R/T 段见 `long-range-plan.md` / `long-range-plan-t.md`；**V 段（当前）见 `long-range-plan-deep.md` §4**。

---

## 1. 规范 SSOT（长期有效，变更时改这里）

### 1.1 架构与约定

| 文件 | 内容 | 状态 |
|------|------|------|
| [spec/unified-platform-architecture.md](spec/unified-platform-architecture.md) | **L1–L7 统一平台架构权威** + 实施计划 | 现行 |
| [spec/node-dual-status-model.md](spec/node-dual-status-model.md) | **节点双状态长期规范** · 设备心跳、观察者链路、功能门禁与回归矩阵 | 现行 |
| [architecture.md](architecture.md) | 系统架构总览：启动三层 / `$MYNET_HOME` / 认证 / 同步 / 分发 / 数据库 | 现行 |
| [conventions.md](conventions.md) | **命名/平台/架构/版本/代码风格 SSOT** | 现行 |
| [brand-guide.md](brand-guide.md) | 品牌视觉与术语：色彩、字体、术语统一、组件约定 | 现行 |
| [ecosystem.md](ecosystem.md) | 项目全景、技术栈、域名、关系图 | 现行 |
| [mynet.md](mynet.md) | GNB 驱动与客户端技术参考：文件格式、安装流程、运行机制 | 现行 |
| [url-architecture.md](url-architecture.md) | URL 架构：分发路径、脚本版本化、Nginx 配置 | 现行 |

### 1.2 操作契约（`spec/`，跨平台）

| 文件 | 内容 | 状态 |
|------|------|------|
| [spec/README.md](spec/README.md) | 规范格式说明 + 维护工作流 + 实现归属映射 | 现行 |
| [spec/control-plane.md](spec/control-plane.md) | 控制面与传输 | 现行 |
| [spec/node-keying.md](spec/node-keying.md) | 节点密钥与鉴权 | 现行 |
| [spec/driver-abstraction.md](spec/driver-abstraction.md) | VPN driver 抽象层：抽象 bundle、驱动接口、gnb↔wg 映射 | 现行 |
| [spec/lifecycle-contract.md](spec/lifecycle-contract.md) | **生命周期合同（H0）** — 安装/卸载/服务/应用/升级的 A–F 分层、默认路径/服务名、原生包与归档矩阵 | 现行 |
| [spec/local-api.md](spec/local-api.md) | 本机能力面（local-api） | 现行 |
| [spec/v1-permission-matrix.md](spec/v1-permission-matrix.md) | v1 权限矩阵（P0 冻结件）—— 现状列 vs 冻结列 | 现行 |
| [spec/v1-error-codes.md](spec/v1-error-codes.md) | v1 稳定错误码清单（P0 冻结件，F-25/F-26 已裁定） | 现行 |
| [spec/gnb-compat-baseline.md](spec/gnb-compat-baseline.md) | GNB 兼容基线决策包（登记实测、待主线裁决） | 现行 |
| [spec/paths.md](spec/paths.md) | **路径 SSOT** — 存储 / 运行 / 投影 / 运行态 | 现行 |
| [spec/data-models.md](spec/data-models.md) | 所有 JSON/conf 数据结构（唯一定义处） | 现行 |
| [spec/proxy-split.md](spec/proxy-split.md) | **代理分流（新线）** | 现行 |
| [OpenWrt 与 Linux 智能网关](spec/smart-gateway.md) | DNS 保护与健康、智能分流、内网设备分组、单机及整组固定出口 · [代码对照](spec/smart-gateway.md#baseline) · [开发与验收](spec/smart-gateway.md#delivery) | 双端隔离 TUN 验证通过，待物理 LAN 验证 |
| [spec/route-apply-unification.md](spec/route-apply-unification.md) | 路由写入归一（L6 单入口） | 现行 |
| [spec/route-firewall-split.md](spec/route-firewall-split.md) | 路由 / 防火墙分工 — L5 驱动 vs L6 系统 | 现行 |
| [spec/proxy-conf-design.md](spec/proxy-conf-design.md) | proxy.conf 设计 — route.conf 延续 + 热读取（v3） | 现行 |
| [spec/proxy-exit-contract-lock.md](spec/proxy-exit-contract-lock.md) | 出口许可合同锁定（授权/撤销边界） | 现行 |
| [spec/pc-proxy-lifecycle.md](spec/pc-proxy-lifecycle.md) | PC 代理生命周期（Windows/Linux/macOS 同步面） | 现行 |
| [spec/auto-mesh-planner.md](spec/auto-mesh-planner.md) | 自动组网规划器设计决策包（未裁决前不写运行时码） | 待裁 |
| [spec/p4-forwarding-proxy-plan.md](spec/p4-forwarding-proxy-plan.md) | P4 转发代理方案 | 待裁 |
| [spec/model-routing.md](spec/model-routing.md) | **模型分工和成本复盘** — AI 调度/并发/缓存默认值 | 现行 |
| [spec/rc6-onboarding-handoff.md](spec/rc6-onboarding-handoff.md) | RC6 初始化/登录/设备部署体验优化任务书 | 归档（执行记录见执行报告） |
| [spec/rc6-cross-repo-acceptance.md](spec/rc6-cross-repo-acceptance.md) | RC6 跨仓验收标准 | 归档 |
| [spec/rc6-cross-repo-repair-playbook.md](spec/rc6-cross-repo-repair-playbook.md) | RC6 跨仓修复手册 | 归档 |
| [spec/rc6-onboarding-execution-report.md](spec/rc6-onboarding-execution-report.md) | RC6 执行与验收报告（2026-12-14 快照） | 归档 |
| [spec/o7-acceptance-record.md](spec/o7-acceptance-record.md) | O7 验收记录 | 归档 |
| [spec/tips-kb-contract.md](spec/tips-kb-contract.md) | **tips/小助手知识库**：蒸馏清单 + 载荷契约 + `/d/kb/` 分发与合并语义 | 现行 |
| [spec/mcp-byo-roadmap.md](spec/mcp-byo-roadmap.md) | MCP 能力与 BYO 交互分批实施及验收 | 开发完成，待实机验收 |
| [spec/assistant-selection.md](spec/assistant-selection.md) | 小助手接入与 provider 选型（BYOK 直连 + 只读工具面 v1） | 现行 |
| [spec/biz-migrate-180-to-xiawo.md](spec/biz-migrate-180-to-xiawo.md) | 业务面迁移 `.180` → xiawo（gw 留 `.180`） | 已执行（2026-11-03） |
| [spec/node-upgrade-plan-180-182.md](spec/node-upgrade-plan-180-182.md) | 现网升级部署计划（H6，`.180`/`.182`） | 计划，未执行 |
| [spec/node-upgrade-runbook-180-182.md](spec/node-upgrade-runbook-180-182.md) | 升级 Runbook（H6 可执行清单） | 未执行 |
| [spec/auth.md](spec/auth.md) | 登录 / 登出 / Token 刷新 | **冻结**（旧线 mynet_lua / mynet_client 对照，不是现行实现依据） |
| [spec/wizard.md](spec/wizard.md) | 安装向导：首次配置、Zone/节点选择、配置同步 | **冻结**（旧线对照，不是现行实现依据） |
| [spec/service.md](spec/service.md) | 服务三层启停（GNB → 路由 → 防火墙） | **冻结**（旧线对照，不是现行实现依据） |
| [spec/plugins.md](spec/plugins.md) | 插件生命周期（heartbeat、updater、proxy） | **冻结**（旧线对照，不是现行实现依据） |
| [spec/debug-env.md](spec/debug-env.md) | macOS 本地调试环境（vm / vml） | **冻结**（旧线 mynet_lua / mynet_client 对照） |
| [spec/node-status-gate.md](spec/node-status-gate.md) | `node_status` 谁说了算 — GET 只读（已执行）/ 心跳无条件写 1（保持） | **已裁决**（2026-10-04） |
| [spec/zone-removal.md](spec/zone-removal.md) | Zone 删除 — 实为「改名 + 两件残留物」；裁定改名保留、假租户兜底改指真实平台租户 | **已裁决**（2026-10-04） |
| [spec/proxy.md](spec/proxy.md) | 代理分流（旧线） | **冻结** → 改用 `proxy-split.md` |
| [spec/back-baggage-cleanup.md](spec/back-baggage-cleanup.md) | mynet_api 历史包袱清理 | 归档 |
| [spec/back-primary-key-migration.md](spec/back-primary-key-migration.md) | 主键改造 — 全局 ID 直接作 PK | 归档 |

### 1.3 运维与治理

| 文件 | 内容 | 状态 |
|------|------|------|
| [deployment-registry.md](deployment-registry.md) | **部署清单 SSOT**：项目 → 服务器 → 路径 → 命令 | 现行 |
| [skill-kit.md](skill-kit.md) | **管理技能生成包**：目标/查配置/调设置 + 安全总则 + skill 生成与自升级（自描述，含升级地址） | 现行 |
| [troubleshoot-connectivity.md](troubleshoot-connectivity.md) | 连通性排错手册 — A–E 五步法 | 现行 |
| [tcp-tunnel-experience.md](tcp-tunnel-experience.md) | TCP 隧道链路故障经验：GRO 校验和 / PMTU MSS / BBR | 现行 |
| [gnb-suite-runbook.md](gnb-suite-runbook.md) | GNB 套件运行手册 | 现行 |
| [network-topology.md](network-topology.md) | 网络拓扑 | 现行 |
| [node-connectivity-checklist.md](node-connectivity-checklist.md) | GNB 密钥实现对照 + 节点连通性检查模型 | 现行 |
| [audit-2026-10-13.md](audit-2026-10-13.md) | 2026-10-13 全仓审计总报告（分册在 audit-2026-10-13/） | 归档 |
| [dba-operations-ticket-2026-10.md](dba-operations-ticket-2026-10.md) | DBA/运维工单（A 栏取证 + B 栏写动作 + §F 执行记录） | 归档 |
| [`../../.credentials/`](../../.credentials/) | 凭证集中目录（模板入仓，真实凭证不入仓） | 现行 |

### 1.4 API

| 文件 | 内容 | 状态 |
|------|------|------|
| [api-specification.md](api-specification.md) | 生态系统 API 完整规范（1800+ 行总目录） | 现行 |
| [../api/references/alignment-backlog.md](../api/references/alignment-backlog.md) | **API 偏差待办清单**（integration-plan-v2 §3 W3 唯一执行清单） | 现行 |
| [../api/README.md](../api/README.md) | API 目录导航（routes / endpoints / diff matrix） | 现行 |

---

## 2. 项目速查卡（`projects/`，一仓一张）

| 仓库 | 速查卡 | 角色 |
|------|--------|------|
| `mynet_agent` | [projects/mynet_agent.md](projects/mynet_agent.md) | 节点侧控制面（mynetd + mynet + gateway） |
| `mynet_api` | [projects/mynet_api.md](projects/mynet_api.md) | 业务权威（Laravel） |
| `mynet_ctl` | [projects/mynet_ctl.md](projects/mynet_ctl.md) | 分发中心 + **知识库中枢** |
| `mynet_desktop` | [projects/mynet_desktop.md](projects/mynet_desktop.md) | 非 OpenWrt 平台适配（安装/服务/打包） |
| `mynet_gnb` | [projects/mynet_gnb.md](projects/mynet_gnb.md) | GNB P2P VPN 核心（上游 fork） |
| `mynet_gui` | [projects/mynet_gui.md](projects/mynet_gui.md) | 用户交互前端（社区域） |
| `mynet_openwrt` | [projects/mynet_openwrt.md](projects/mynet_openwrt.md) | OpenWrt 平台适配（LuCI 壳） |
| `mynet_utc` | [projects/mynet_utc.md](projects/mynet_utc.md) | UDP→TCP 隧道 |
| `mynet_web` | [projects/mynet_web.md](projects/mynet_web.md) | 官网 / 项目主页 |

已退役：`mynet_client` · `mynet_tui` · `mynet_lua` · `mynet_javis` → 见 [projects/_retired/](projects/_retired/)。

---

## 3. 计划与台账（执行时勾选，完成后仍可查）

### 3.0 规划文档导航（2026-10-10 钉死；新会话照这张表读，别问「跟哪份走」）

**读三份就走得动**，其余只管口径：

| 顺序 | 文件 | 回答什么 |
|---|---|---|
| **① 入口** | [project-memory.md](project-memory.md) | **现在什么状态** + 下一步指向。**状态快照（HEAD / 未推送 / 测试计数）的唯一权威** |
| **② 当期** | [spec/proxy-permission-loop-playbook.md](spec/proxy-permission-loop-playbook.md) | **Proxy验收子线** —— §10 保留七项实机验收；整体交付编排见 [v1交付收口](spec/v1-delivery-closure-playbook.md) |
| **③ 勾选台账** | [dev-plan.md](dev-plan.md) | **任务勾选记在哪** —— §3 是 77 项计划顺序表，**任务 ID 唯一标识** |

**只管口径、不跟着勾选**：

- `mynet_agent/docs/MYNET_V1_PLAYBOOK.md`（v1 上位口径）—— P0–P7 工作包 + M0–M6 验证闸门 + §12 DoD，
  回答「v1 算不算完成」。**跨仓文件**，路径写全。
- [long-range-plan-deep.md](long-range-plan-deep.md)（V0–V5 底座线）—— V1 gateway 可执行化 → V2 交付链真跑 →
  V3 生产落地 → V4 规模化 → V5 生态公测。**V1-8 仍 ☐（V1-9/V1-10 已 ✅，2026-09-24），这条线没走完。**

> ⚠️ **一处真实交叠**：v1 Playbook 的 **P6（Gateway 和部署闭环）** 与 deep 的 **V1–V3** 是同一段。
> 交叠处口径：**判据（什么算验过）认 Playbook 的闸门；条目粒度认 deep 的 V1-8/V1-9 这类编号。**

### 3.1 文件清单

| 文件 | 作用 | 层 | 状态 |
|------|------|----|------|
| [project-memory.md](project-memory.md) | 开工入口 + 状态快照唯一权威 | ① | 现行 |
| [spec/proxy-permission-loop-playbook.md](spec/proxy-permission-loop-playbook.md) | 当期小闭环（出口授权） | ② | 现行 |
| **[dev-plan.md](dev-plan.md)** | **S 段 77 项计划顺序表**（任务 ID 唯一标识） | ③ | 现行 |
| [long-range-plan-deep.md](long-range-plan-deep.md) | V 段底座波次 + 人工闸门 + D1–D5 | ④ 口径 | 现行 |
| [long-range-plan.md](long-range-plan.md) | R 段 R0–R5（条目已并入 deep） | ④ 口径 | 现行 |
| [long-range-plan-t.md](long-range-plan-t.md) | T 段 T0–T5（条目已并入 deep） | ④ 口径 | 现行 |
| [integration-plan-v2.md](integration-plan-v2.md) | 全生态整合 v2：五层模型、四条工作流、SSOT 归属表 | ④ 口径 | 现行 |
| [back-upshift-design.md](back-upshift-design.md) | 后端业务上移设计：状态归属矩阵、上移/下沉判据 | ④ 口径 | 现行（设计稿） |
| [cross-project-issues.md](cross-project-issues.md) | CPI 债务台账 | 数据 | 现行 |
| [upstream-dsplat-issues.md](upstream-dsplat-issues.md) | 上游缺陷反馈（框架侧） | 数据 | 现行 |

---

## 4. 过程报告（归档，不再改）

带日期的一次性执行记录，在 [`archive/2026-09/`](archive/2026-09/) 与 [`archive/2026-10/`](archive/2026-10/)。
**结论要看这里的证据；不要再往里追加进度。** 索引见 [archive/2026-09/README.md](archive/2026-09/README.md)。

| 文件 | 记录 |
|------|------|
| [archive/2026-09/core-remediation-plan-20260930.md](archive/2026-09/core-remediation-plan-20260930.md) | 核心问题修复执行计划（四条主线重排） |
| [archive/2026-09/five-node-milestone-20260930.md](archive/2026-09/five-node-milestone-20260930.md) | 五节点全平台联调里程碑 |
| [archive/2026-09/proxy-conf-cutover-20260930.md](archive/2026-09/proxy-conf-cutover-20260930.md) | proxy.conf 新管理方案切换 + 0.2↔188 排障实录 |
| [archive/2026-09/reinstall-181-report-20260930.md](archive/2026-09/reinstall-181-report-20260930.md) | 181 重装实验报告 |
| [archive/2026-09/evidence/20260930-subject/INDEX.md](archive/2026-09/evidence/20260930-subject/INDEX.md) | 主体快照证据索引 |
| [archive/2026-09/prod-cutover-20260926.md](archive/2026-09/prod-cutover-20260926.md) | 正式发布切换计划 |
| [archive/2026-09/production-gates-handoff.md](archive/2026-09/production-gates-handoff.md) | 生产闸门交接包（H5 / H6 / V2-8b） |
| [archive/2026-09/overnight-u1-plan.md](archive/2026-09/overnight-u1-plan.md) | 过夜计划 U1 |
| [archive/2026-09/overnight-u1-report.md](archive/2026-09/overnight-u1-report.md) | 过夜报告 U1 |
| [archive/2026-09/audit-2026-05.md](archive/2026-09/audit-2026-05.md) | 2026-05 全站审计总报告 |
| [archive/2026-10/](archive/2026-10/README.md) | **2026-10-10 文档收编**：3 份已自声明被取代（integration-plan / client-migration-plan / v2-upgrade-plan）+ 4 份一次性快照（census / namespace-drift / upstream-defect-report / api-contracts），索引见其 README |

---

## 5. 协议参考（`refs/`，外部协议资料）

| 文件 | 内容 | 状态 |
|------|------|------|
| [refs/opengnb.md](refs/opengnb.md) | OpenGNB 协议与架构原理 | 现行 |
| [refs/wireguard.md](refs/wireguard.md) | WireGuard 协议与架构原理 | 现行 |
| [refs/opengnb-vs-wireguard.md](refs/opengnb-vs-wireguard.md) | OpenGNB 与 WireGuard 对比 | 现行 |

---

## 6. 知识库之外（本仓其它文档）

| 位置 | 内容 | 说明 |
|------|------|------|
| [../ctl-product-architecture.md](../ctl-product-architecture.md) | CTL 站点产品与页面规划 | 曾名 `architecture.md`，与系统架构撞名，2026-10-01 改名 |
| [../conventions.md](../conventions.md) | 命名规范（**已让位**） | 正本是 [`conventions.md`](conventions.md) |
| [../api/](../api/) | API 对照与偏差清单 | 与 `api-specification.md` 配合 |
| [../marketing/](../marketing/) | 关键词/SEO 手册 | 营销侧 |
| [../todo.md](../todo.md) · [../xuqiu.md](../xuqiu.md) · [../mynet_api-hotfix-tasks.md](../mynet_api-hotfix-tasks.md) | 杂项目录 | 待并入 CPI / dev-plan |

---

## 7. 使用方式

各子项目 agent 说明应包含：

1. **本项目概要**（从 `projects/{name}.md` 提取）
2. **生态关系引用**：指向本知识库
3. **项目自身特有规则**

查规范先来本 README；改规范改 SSOT 原文，不要在下游仓复制。
