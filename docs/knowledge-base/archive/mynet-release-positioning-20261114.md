# MyNet Release 定位与取舍（2026-11-14）

> 本文记录一轮讨论的结论：MyNet Release 为什么产生、补上 Runner 之后如何定位、以及它与 `dsplat_devops` / SaaS 侧 CI/CD 跟踪模块的边界。
> 状态：讨论结论，待按“待确认”项落定后转为正式决策。

## 一句话结论

**MyNet Release 不是 Runner，而是“发布编排/证据工具”。补上原生 Runner 后，它不应再承担构建/测试执行；要么降级为只做 release 段，要么退休。**

---

## 1. 背景：它为什么产生

- MyNet Release 最初为 **MyNet Club** 设计。MyNet Club 的构建环境（`192.168.100.20`）没有安装 CI Runner。
- 同时，GitHub Actions / 云效存在执行慢、占用额度的问题，希望把一部分执行本地化。
- 当时对 GitLab Runner 的工作方式不清楚，于是用 MyNet Release 同时承担了“本地执行 + 发布”两件事。
- 结果：它的定位一直偏“CI 替代品”，而不是“发布工具”。这是后续纠结的根源。

## 2. 结论：Runner 补上后，MyNet Release 退位

| 事情 | 应该由谁做 |
|---|---|
| 本地 build / test 执行 | GitLab Runner、GitHub self-hosted runner、云效私有构建集群 |
| 队列、并发、重试、日志、artifact | 对应 CI 系统原生能力 |
| MR 门禁、pipeline 状态 | GitLab / GitHub 原生 |
| 发布证据绑 SHA、不可变制品、tag 三重核对 | MyNet Release（如保留） |
| 从制品部署、版本目录、秒级回滚 | MyNet Release（如保留）或部署脚本 |
| 业务侧发布确认、交付记录 | SaaS 平台（不在 MyNet Release） |

**如果不需要“发布证据/不可变制品/秒级回滚”，MyNet Release 可以退休；CI + protected tags + 部署脚本足够。**

## 3. 原生 Runner 已经能解决“本地化”

| CI 系统 | 本地执行方式 | 说明 |
|---|---|---|
| GitLab | **GitLab Runner** | 装 agent → 注册 → 打 tag；job 指定 tag 即在本地跑 |
| GitHub | **self-hosted runner** | `runs-on: [self-hosted, ...]`，不占 Actions 分钟 |
| 云效 | **私有构建集群 / 自有执行机** | 把 Flow 构建放到本地，按其文档接入 |

补充事实：

- NWU 的 V2（`10.40.16.45`）**已经有 GitLab Runner**（Docker executor，`concurrent=1`），CI 的 `nwu-pm-ci:php8.4` 就是本地跑的。
- MyNet Club 的 `192.168.100.20` 只需要补一个对应 CI 的 Runner；不需要再写调度器，也不需要新造执行引擎。
- “补构建机”不等于必须加硬件：先在这台装 Runner；资源不够或它兼开发环境，再用 Docker executor 隔离或另加一台。

## 4. MyNet Release 的三个定位选项

### A. 退休（最简）

```text
GitLab/GitHub Runner → build / test
CI + protected tags  → 发布
部署脚本              → 部署 / 回滚
```

适用：单仓、发布简单、不需要学校式证据链/审计。

### B. 降级为“发布编排器”（推荐先走这条）

```text
Runner / CI     → build / test / preview
MyNet Release   → evidence 绑 SHA / 打包 / tag / deploy / rollback
```

- 不再负责任务调度；
- 作为 CI 的一个 job，或手动触发；
- 保留六条不变量：一 run 一 commit、阶段只能前进、测试过才打包、证据绑 SHA、同版本不被不同 commit 覆盖、tag 三重核对；
- 保留 dry-run 与审计链。

适用：需要“测过的就是上线的”、版本/哈希可审计、回滚要快。

### C. 保留为独立发布工具

只在没有 CI Runner 的环境（离线、非 GitLab/GitHub、跨多仓）使用。MyNet Club 补了 Runner 后，这个理由会变弱，除非确实存在“不能装 Runner”的机器。

## 5. 推荐路径

1. **MyNet Club**：先确认 CI 是 GitLab 还是 GitHub；在 `192.168.100.20` 安装对应 Runner，把 build/test 迁过去。
2. **MyNet Release 先保留但降级为 B**：只做 release 段；观察 1–2 个月。
3. **如果 release 段没人用**：退休，不为“曾经写过”而保留。
4. **NWU**：V2 已有 GitLab Runner；MyNet Release 只保留发布证据链，或退休。
5. **`dsplat_devops`**：如果保留 MyNet Release，把它作为“发布协议/参考实现”，不是 CI 平台；它独立部署在构建机，不进 `vendor`。

## 6. 与更大架构的边界

- **Runner 是执行面**：build/test 交给原生 Runner。
- **MyNet Release 是发布编排**：证据、制品、tag、部署、回滚。
- **SaaS 的 CI/CD 跟踪模块是业务投影**：租户看板、权限、发布确认、审计；不重做 GitLab 的 CI 页面。
- **GitLab / GitHub / 云效本身就是 CI/CD**：它们是平级的系统，不要“套娃”式地让一个去代理另一个。
- **`dsplat_devops` 是自建执行器/工具仓**：不是 SaaS 模块，不进 `vendor`；V2 可直连 GitHub，也可用 NWU 镜像。
- **版本分开**：PHP 模块用 `composer.lock`；执行器用 git ref / deploy manifest；两者只靠协议兼容。

## 7. 行动清单

- [ ] 确认 MyNet Club 的代码托管/CI 是 GitLab 还是 GitHub。
- [ ] 在 `192.168.100.20` 安装对应 Runner（GitLab Runner 或 GitHub self-hosted runner），注册、打 tag、限制并发。
- [ ] 用现有项目跑一个 build/test job，确认本地执行成功。
- [ ] MyNet Release 只保留 release 段；记录哪些项目仍在用。
- [ ] 1–2 个月后复核：无使用则退休。
- [ ] 更新 README / install / skill，明确“它不是 Runner”。

## 8. 待确认

1. MyNet Club 的 CI 系统是 GitLab 还是 GitHub？
2. `192.168.100.20` 的 CPU/RAM/磁盘，以及到 GitLab/GitHub 的网络是否通？
3. MyNet Release 是否真的需要“证据绑 SHA / 不可变制品 / 秒级回滚”，还是只要构建快？
4. `dsplat_devops` 的最终范围：只放 release，还是 release + protocol + agent？
5. 若保留 MyNet Release，SaaS 侧的适配模块是否命名 `cicd-selfhosted`（按能力，不按仓名）？

---

## 附：判断口诀

- **要“跑得快”** → 补 Runner，不要写工具。
- **要“发布可追溯”** → 保留 MyNet Release 的 release 段。
- **要“业务能确认”** → 放 SaaS 平台，不要塞进执行器。
- **要“多系统统一看”** → 薄投影 + 各系统自己的 API，不要套娃。
