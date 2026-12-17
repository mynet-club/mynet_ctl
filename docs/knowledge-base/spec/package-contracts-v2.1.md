# MyNet 分包与双模升级 v2.1 契约规范（PU01）

2026-12-18 · 依据 [package-upgrade-v2.1.md](package-upgrade-v2.1.md) · 任务 PU01

## 1. 机器可读交付物索引

| 文件 | 用途 |
|---|---|
| `spec/schemas/package-contracts-v2.1.json` | 产品标识、发行版默认集、旧 ID 显式映射、目标矩阵、版本与签名域注册表 |
| `spec/schemas/package-manifest-v2.schema.json` | 包内清单 `MANIFEST.json`（`schema: 2`）JSON Schema |
| `spec/schemas/package-index-v2.schema.json` | 小包索引 `/d/{package}/manifest.json`（`schema: 2`）JSON Schema |
| `spec/schemas/bundle-manifest-v2.schema.json` | 发行基线 `/d/{edition}/bundle-manifest.json`（`schema: 2`）JSON Schema |
| `spec/fixtures/package-upgrade-v2.1/version-vectors.json` | 跨语言版本比较、历史异常映射、协议区间与能力正反向量 |
| `spec/fixtures/package-upgrade-v2.1/signing-vectors.json` | 跨语言 Ed25519 原始字节签名正反向量（仅含测试公钥与签名，无私钥） |
| `spec/fixtures/package-upgrade-v2.1/valid/*.json(.sig)` | 三类清单正例样本与配套签名 |
| `spec/fixtures/package-upgrade-v2.1/invalid/*.json` | 未知 schema、重复 JSON 键、路径穿越、大小写碰撞、非法 install 字段反例 |

## 2. 产品标识与旧 ID 显式映射

- **v2.1 逻辑包（8 个）**：`mynet-updater`、`mynet-desktop`、`mynet-tray`、`luci-app-mynet`、`mynet-agent`、`mynet-gui`、`gnb`、`utc-client`。
- **发行版（3 个）**：`mynet`、`mynet-lite`、`mynet-cli`。
- **可变数据资产（排除出软件对齐判据）**：`tips-kb`、`proxy-lists`。
- **禁止据文件名推断产品**（`infer_product_from_filename: false`）。旧产品 ID 通过显式表过渡：
  - `mynet_agent` / `tui` / `client` → 发行版 `mynet-cli`
  - `mynet_lite` → 发行版 `mynet-lite`
  - `mynet_desktop` → 发行版 `mynet`
  - `utc` → 逻辑包 `utc-client`
  - `luci` / `lua` → 逻辑包 `luci-app-mynet`
  - `proxy` → 可选第三方插件（不进入必装集合）

## 3. 版本比较与协议区间规范

1. **输入归一化**：允许剥离单个前导 `v` 或 `V`；新 v2.1 清单序列化时一律不带前导 `v`。
2. **SemVer 2.0.0 排序**：
   - 主/次/修订及历史第四段按 0 至 9223372036854775807 的整数比较，超界拒绝，预发布数字按十进制长度再按字典序比较（禁止前导零，如 `01.2.3` 非法）。
   - `+` 后构建元数据不决定升级次序（`1.2.3+build.1 == 1.2.3+build.2 == 1.2.3`）。
   - 预发布段恒小于同主版本正式版（`1.0.0-p.1 < 1.0.0`）。
   - 预发布按 `.` 分段逐段比较：纯数字按整数比较（`rc.9 < rc.10`）；纯数字恒小于含字母段（`1 < alpha`）；含字母段按 ASCII 字典序（`alpha < beta < dev < rc`）；前缀相同则段数更少者更小。
3. **历史异常版本显式映射**：
   - GNB 尾部字母：`v1.6.0.a` → `1.6.0-a`（小于 `1.6.0`，`v1.6.0.a < v1.6.0.b < v1.6.0`）。
   - 历史 4 段纯数字（旧 TUI）：`v0.9.8.10` 按四元组数值比较（`0.9.8.9 < 0.9.8.10`，`0.9.8.1 > 0.9.8`），缺第 4 段视为 0；新 v2.1 清单禁止使用。
   - 历史 2 段纯数字：`v1.2` 映射为 `1.2.0`；新 v2.1 清单禁止使用。
4. **未知顺序拒绝**：空串、裸 `v`、含下划线（`v0.5.0_rc1`）、非数字关键字（`latest`）、双点、尾连字符、5 段及以上版本均视为不可比较并报错，禁止自动替换。
5. **协议区间与能力**：
   - 区间为逗号分隔的交集（AND），仅支持明确比较符：`=`、`==`、`!=`、`>`、`>=`、`<`、`<=`；拒绝 `~`、`^` 及裸版本号。
   - 当区间上界（`<` / `<=`）或下界不含预发布标识时，目标版本的预发布若落入未显式允许的同主版本上界（如 `2.0.0-rc.1` 对比 `>=1.6.0,<2.0.0`）默认排除，避免隐式跨入未发布大版本预发布。
   - 能力按协议检查必选子集：`required ⊆ provided`。

## 4. 签名字节与 JSON 严格性约定

- **签名格式**：沿用 `v1:<key_id>:<base64(64B_ed25519_sig)>`，其中 `key_id` 为 32 字节原始 Ed25519 公钥 SHA-256 前 4 字节小写十六进制（8 字符）。
- **域隔离（Domain Separation）与原始字节签名**：
  - 包内清单 `MANIFEST.json.sig`：待签字节 = `"mynet-pkg-manifest-v2\n"` + `<MANIFEST.json 原始字节>`
  - 小包索引 `/d/{package}/manifest.json.sig`：待签字节 = `"mynet-index-v2\n"` + `<manifest.json 原始字节>`
  - 发行基线 `/d/{edition}/bundle-manifest.json.sig`：待签字节 = `"mynet-bundle-manifest-v2\n"` + `<bundle-manifest.json 原始字节>`
  - 旧链路兼容 `mynet-release-file-v1`：待签字节 = `"mynet-release-file-v1\nsize=<len>\nsha256=<64-hex>\n"`
  - 旧链路兼容 `mynet-release-artifact-v1`：保持 `mynet_agent/mynet/upgrade/sign.go` 规范多行元数据不变
- **禁止重序列化验签**：所有 v2.1 清单与索引必须对落盘/传输的原始字节先验签再解析。
- **严格 JSON 校验**：解析器必须拒绝重复键（含嵌套 `files` 键重复）、未知 `schema` 版本、未声明顶层/安装字段、绝对路径、`..` 路径穿越、大小写碰撞路径、以及自包含 `MANIFEST.json` / `MANIFEST.json.sig`。

## 5. 现有三仓真实实现核对与后续任务差距

| 仓库与位置 | 现状事实 | 留待后续任务 |
|---|---|---|
| `mynet_ctl` `ReleaseDomainService::compareVersions` / `ManifestService::compareVersionDesc` / `ReleaseManifestService::compareVersionDesc` | 直接调用 PHP `version_compare(ltrim($v, 'v'), ...)`，存在 3 处与 SemVer 2.0.0 / Go 的行为分歧：① `dev < alpha`（SemVer 为 `beta < dev < rc`）；② `1.0.0-p.1 > 1.0.0`（PHP 把 `p`/`pl` 视为 patchlevel 大于正式版）；③ `1.0.0+build.1 > 1.0.0`（未忽略构建元数据）；且不剥离大写 `V` | PU01 已提供 `PackageContractV2` 规范实现与测试；PU07/PU08 接入多版本候选索引与 bundle 索引时统一采用 `PackageContractV2::compareVersions` |
| `mynet_ctl` `ReleaseManifestService::verifyReferencedReleases` | 强依赖 `components.desktop_shell.platforms` 非空，无法直接承载 `mynet-cli` 的发行基线 | PU08 新增按 edition 的 `bundle-manifest.json` 与签名校验，保留旧 `release-manifest.json` 兼容 |
| `mynet_agent` `shared/releasepolicy/version.go` | `CompareVersions` 不返回 error，对 `"latest"` 等非法字符串经 `strconv.Atoi` 静默按 0 比较，且缺少协议区间与能力求值器 | PU01 已在 `mynet/upgrade/contract_v2.go` 提供严格 `ParseVersionV2` / `CompareVersionsV2` / `MatchVersionRange` / 严格 JSON 与原始字节验签；PU02 接入解包验签执行链，PU12 接入 Planner |
| `mynet_desktop` `scripts/release_contract.py` & `build-release-manifest.py` | 仅校验旧产物矩阵（`mynet`/`mynet-lite`/`mynet-cli`）与旧 `release-manifest.json`（schema 2，8 大组件，`mynet-release-file-v1` 签名），尚未生成 v2.1 分包 `MANIFEST.json` 或 `bundle-manifest.json` | PU03–PU06 分别产出单包 `MANIFEST.json`，PU09 升级发布脚本生成 `bundle-manifest.json` 与离线闭包 |
