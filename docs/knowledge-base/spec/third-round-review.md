# 第三轮独立验收 · PU07 和 AS03

2026-12-18。两项修复后通过本地联合验收，尚未推送第三轮。第二轮已核对远端 main，AS02 只合入审计材料，登录态测试仍待补验。

## 提交记录

| 仓库 | 第二轮结束 / 本轮起点 | 第三轮初稿 | 修复后 |
|---|---|---|---|
| mynet_ctl · PU07 | 6aa888157d40ba6f6486d3e92db65eb19ec9b97b | 2ae7de4fe0eb898dbd0acb55d838b1f2b1b273be | e2ee65670a9fd60d33c67e305c748c625589a74a |
| mynet_ctl · AS03 | 6aa888157d40ba6f6486d3e92db65eb19ec9b97b | 2eec84942e8ba4fa493c9f3a9b8955094e7f8d0d | 69db2200f372cf16fbc06eb7361bbe6edd8805d1 |
| mynet_agent · AS03 | b14c21ee8ff7478da9da198bf21f3421a280aeba | e3ec8f7dfed320f63fca94eccd6bd3e18e3f4803 | cbef2ee16382e3ca44206becf0dba8fd4c243564 |
| mynet_gui · AS03 | 3f49894ef12e423cd42632f16df483e0b21a8197 | 660b5cdb3f8e75d940b17ab0c833e4475453cad4 | 4342f3b7f4934d012b0380745fd9fd71151ce58b |

CTL 两支代码集成点为 b1a7f2a1dcafc219f940d6cc47f5c3f3d770c658，验收文档随后提交到 codex/review-pu07-as03。Agent 与 GUI 在各自 codex/r3-as03，三仓配套使用。第二轮原审阅状态见 [第二轮记录](second-round-review.md)。

## PU07

Gemini App 普通模式交付。索引登记使用 release:upload 权限和域隔离签名。新端优先使用 /d/v2/{package}/manifest.json 和同路径 .sig，可按 sequences/{sequence} 固定快照。短路径与旧发布冲突时显式传 schema=2。candidates.json 或带目标过滤的结果仅供查询，签名指向源索引，不能把过滤结果当成签名原文。旧版排序维持原样。

- 修复同一产品并发登记、落盘失败回滚、最新文件损坏回退、签名损坏、全数字 key_id 被重排、空对象变数组、非法筛选与重复能力。数据库迁移包含索引、候选与产品锁表。未部署生产。
- CTL make test 通过。PHPUnit 127 项，2076 个断言，1 项既有跳过。基线 114 项，1939 个断言，同一跳过数。旧 apps.json、manifest.json、latest.json 和签名回归通过。
- 在独立 SQLite、临时签名和本机 PHP HTTP 服务上，以两个进程提交同序号不同内容，一次成功一次冲突。curl 下载摘要与成功记录一致，原文通过 Draft 2020-12 校验。linux/amd64/glibc 返回 1.10.0、1.2.0，未混入 1.5.0 musl。未覆盖生产数据库的并发压力。

## AS03

MiMo Code 仅启用 xiaomi-token-plan-cn/mimo-v2.6-pro。初稿前端测试有失败，调度端停止该轮推理并接手修复。见 [契约与生成说明](as03-action-contracts.md)。

- 90 个动作、48 个 MCP 工具（22 写或混合）、50 个 GUI 静态及动态工具名、35 个提案类型、7 个修复动作。4 个对象及注册表共 5 个 Schema，12 个正例、14 个反例。写降级反例由语义检查拦截。
- 修复远端升级预览透传确认、BYO 越出本入口工具范围、确认卡标识错配、混合工具歧义参数和发现列表错误。GUI 和 Go 从同一源生成投影。独立副本删除写动作或仅把 GUI 写权限改为只读，verify_contracts.py 均退出 1。
- Go 通过 go test -count=1 ./...。隔离目录通过 HUB_V2_FIXTURE 和 HUB_V2_NEGATIVES 指向 mynet_utc/tests/fixtures/hub_v2 的 projection.txt、negatives.txt。GUI 通过 47 个文件 333 项 Vitest、vue-tsc --noEmit 和改动文件 ESLint。模拟测试未触发真实设备升级。
- 完整服务端授权消费、并发幂等与状态变化复核仍属 AS04。AS02 未放行真实云端验收。下一轮 PU08 和 AS04 可并行，分别基于本轮修复版。
