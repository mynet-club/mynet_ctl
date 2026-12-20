# MyNet 发布职责与入口

2026-12-20 核对。GitHub 上的 [mynet_release](https://github.com/mynet-club/mynet_release) 已归档，工作区和编译机均不再需要这个仓库。不要从归档仓安装旧脚本或恢复旧软链。

## 按任务选择入口

| 任务 | 维护位置与操作 |
|---|---|
| 客户端 v2 小包与整包 | 各组件仓库负责构建和测试。发行矩阵、组装、验签和上传由 `mynet_desktop/scripts/package-release-v2.md` 及配套脚本维护。 |
| 发布与回读 | 从本机同步源码到 100.20，在编译机上构建、签名和暂存。于本机 `mynet_desktop` 运行 `scripts/publish-v2-10020.sh publish "$STAGE"`，只读核验使用 `verify`。参数指向编译机上的暂存目录。上传和回读均在 100.20 执行，本机只下载实测需要的产物。 |
| 分发与升级 | `mynet_ctl` 提供通道索引、签名和制品下载。`mynet_agent` 负责设备端规划、切换、健康检查和回滚。 |
| 使用 release.json 的通用流水线 | 各仓维护配置。工具由 `dsplat/dsplat_skills` 的 `skills/mynet-release` 维护。100.20 上的共享入口 `/opt/mynet-club/release/bin/pipeline.py` 指向 `/opt/dsplat_skills/skills/mynet-release/scripts/pipeline.py`。 |

## 保留的发布原则

- 测试和发布证据绑定源码提交、构建记录和产物摘要。需要推 tag 时按 [开发规范 §2.6](../AGENTS.md) 核对批准记录。
- 发布后部署复用已验收产物。传输中断时沿用同一份暂存目录。重新打包必须重新签名，不能沿用旧归档的签名。
- CI 执行构建和测试，业务系统记录审批和审计。客户端升级结果以设备端事务和实际运行版本为准。

## 历史记录

归档仓主分支最后提交为 `71ac37cd52b707e33cd056db7f3940268db54145`。[2026-11-14 定位讨论原文](../archive/mynet-release-positioning-20261114.md) 来自本地提交 `f2092d58a94b1902fabb8eb0bb2b5a5454bdb57b`。原文中的候选方案、待确认项和旧路径仅供追溯，不作为现行操作指令。
