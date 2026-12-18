# Neon 全平台分包升级独立复验及返工单

2026-12-18 · 分支 codex/neon-release-platforms · 结论为暂缓合并与发布。沿用线上 Linux CLI rc.14。本文补充 [Neon 开发记录](v2.1-platforms-dev-log.md)，不改变 PU26 验收门槛。

复验快照为 mynet_agent 0e9f3ac、mynet_desktop f3ad857、mynet_openwrt 1fefa14、mynet_gui 814a744、mynet_ctl 6c5991d。GNB 和 UTC 未修改。所有任务从各自快照继续，不回退到 rc.14 源码。

## 复验范围

本地已提交源码通过 rsync 同步到 100.20 独立目录 /opt/mynet-club/.verify-neon.g0fmtN。原有 Go race 测试覆盖 mynet/upgrade、cmd/mynet-updater、mynetd/localapi，另跑 mynet 的 TestPU17，全部通过。三个 Go 入口的 darwin/arm64、windows/amd64、linux/arm64、linux/mipsle 交叉编译通过。Desktop 发布脚本测试、两个 macOS 安装脚本语法、OpenWrt 桥接 ACL 与 47 项 Node 测试、GUI 更新入口 13 项测试通过。未重跑 Rust、原生安装器、系统服务与实机验收。以下迁移故障是追加测试实测，其他问题来自跨仓调用链检查。

## 第一批并行返工

### A · P0 · PU17 和 PU22 · mynet_agent

1. mynet/upgrade/migrate_v2.go 的 207–275 行依靠进程内 moved 列表回滚，旧文件移走后才记录 restore.json。transaction_v2.go 的 281–330 行在 Old 为空时只移除 active。新增用例模拟 ACTIVATED 后进程丢失，实际报告 ROLLED_BACK、active 缺失、三个旧入口均未恢复。必须先持久化迁移意图并按实际移动进度幂等恢复，确保恢复工具本身可用。恢复失败不能标记成功。receipt 写入失败和 COMMITTED 前中断也应保持一致。
2. 把文末测试加入正式回归，增加首次移动后、健康检查和回滚再次中断。核验旧二进制摘要、配置、身份及原启停状态，连续恢复两次结果一致。在隔离 systemd 环境验证。
3. cmd/mynet-updater/main.go 只注入 TunReady 和 PostStartGNB，runtime_v2.go:183 的 CheckUTC 未接线。补实际控制面探活，覆盖 utcd 和 utc-edge 原开关组合、TUN 失败回退及外网不可用。
4. rc.14 已安装 updater 1.0.0。cmd/mynet-updater/main.go:27 和 transaction_v2.go:40 固定版本，runtime_v2.go:229 拒绝替换已激活 updater。确定下一版本及稳定入口接管方式，用真实 rc.14 升级验证新能力确实运行。

### B · P0 · PU21 和 PU25 · mynet_openwrt 与 mynet_agent

1. generation_v2.go 默认 /opt/mynet，runtime_v2_unix.go:25 预期 /usr/lib/mynet。统一目标根。CheckOpenWrtOwnershipV2、CheckOpenWrtSpaceV2 只有定义与测试。接入写入及停服前路径。Makefile:188–208 仍由原生包写 /usr/sbin，postinst 才拒绝冲突，需在覆盖前阻止混装。用 opkg、apk 和独立 tgz 验证双向混装、低空间与卸载。
2. LuCI upgrade.js:145–201 读取 items/packages、conflicts、download_bytes、restart_services。真实 planner_v2.go:37–68 返回 changes、problems、download_size、changes[].restart。修正字段和可执行策略。upgrade.js:221、rpc.js:125、mynet.uc:89 及方法声明需透传 generation。回滚传当前代，不能传上一代。用真实 Go 返回样本贯穿页面、rpcd、LocalAPI、updater，验证只读拒绝、确认执行、旧计划拒绝和回滚。

### C · P0 · PU19 和 PU20 · mynet_desktop

1. macos/scripts/postinstall:35 和 nsis/mynet-agent.nsi:166–181 有条件调用 native-apply，构建脚本和工作流未装配 share/v2-packages 或传 UPDATER_EXE、V2_PACKAGES_DIR。让 v2 构建缺件时明确失败，解包检查两档真实安装器，不能静默走平铺安装。
2. macOS 检查 /opt/mynet 与 /Library/Application Support/MyNet 两处入口。Windows 的 runtime_v2_windows.go 生成 .cmd，但 NSIS:247 仍用安装目录的平铺 mynet.exe 注册服务。验收需证明 launchd、SCM 启动的是 active 对应进程且失败能回到旧代，保留较新兼容组件。只在 100.20 构建，Windows 仅在 192.168.0.5 验证。

## 第二批与放量

A、B、C 各自独立提交。A 负责共用事务文件，B 负责 OpenWrt 平台文件，C 负责原生安装器，跨组修改先明确归属。PU23、PU24 并行做真实计划样本与 UI 测试，在 C 后验证从用户确认到原生执行、关闭自动升级、拒绝过期计划。PU26 按平台分别核对安装、单升、联升、回退、停发、日志与运行版本。未过的平台维持旧分发。不得以编译通过代替实机通过。

## 可复制的失败用例

在本地将下列文件加入 mynet_agent/mynet/upgrade/neon_review_test.go，按仓库约定同步至 100.20 隔离目录后运行 go test ./mynet/upgrade -run TestReviewMigrationCrash -v。只操作测试临时目录。

```go
package upgrade

import (
	"os"
	"path/filepath"
	"testing"
)

func TestReviewMigrationCrash(t *testing.T) {
	pub, priv, _, err := GenerateKeyPair()
	if err != nil {
		t.Fatal(err)
	}
	root := t.TempDir()
	target := PackageTargetV2{OS: "linux", Arch: "amd64", Libc: "glibc"}
	files := buildSignedTestBundlePU17(t, priv, target, "0.5.0-rc.15")
	dir := filepath.Join(root, "bin")
	os.MkdirAll(dir, 0755)
	for _, n := range []string{"mynet", "mynetd", "gnb"} {
		if err := os.WriteFile(filepath.Join(dir, n), []byte("legacy-"+n), 0755); err != nil {
			t.Fatal(err)
		}
	}
	e := ExecutorV2{Root: root, State: t.TempDir(), Keys: []string{pub}, Target: target, Runtime: &preflightDelegatingRuntime{base: NewRuntimeV2(root, nil)}}
	e.checkpoint = func(phase string) {
		if phase == "ACTIVATED" {
			panic(phase)
		}
	}
	func() {
		defer func() {
			if recover() != "ACTIVATED" {
				t.Fatal("did not reach ACTIVATED")
			}
		}()
		_, err := e.MigrateFromLegacy(files, "review")
		t.Fatal(err)
	}()
	e.checkpoint = nil
	tx, err := e.RecoverAtBoot()
	if err != nil {
		t.Fatal(err)
	}
	_, stat := os.Stat(filepath.Join(root, "active"))
	t.Logf("phase=%s activeMissing=%t", tx.Phase, os.IsNotExist(stat))
	for _, n := range []string{"mynet", "mynetd", "gnb"} {
		b, err := os.ReadFile(filepath.Join(dir, n))
		if err != nil || string(b) != "legacy-"+n {
			t.Errorf("%s not restored", n)
		}
	}
}

```
