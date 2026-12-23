<?php

namespace App\Domain\Release\Services;

use InvalidArgumentException;
use RuntimeException;

/**
 * MyNet v2.1 分包与双模升级契约领域服务（PU01）。
 *
 * 与旧 ReleaseDomainService::compareVersions (PHP version_compare) 隔离，
 * 确保旧发布链路零回归，同时为 PU07/PU08 及跨语言一致性测试提供权威实现：
 *   - 严格 SemVer 2.0.0 + 历史异常版本显式映射（v1.6.0.a / v0.9.8.10 / v1.2）
 *   - 未知版本格式明确报错，禁止静默返回 0 或自动替换
 *   - 协议版本区间（逗号交集，明确比较符）与能力子集匹配
 *   - JSON 重复键检测、schema 2 校验、路径安全与大小写碰撞检测
 *   - Ed25519 原始字节域隔离验签（v2.1 三类清单 + 旧 mynet-release-file-v1）
 */
class PackageContractV2
{
    public const SCHEMA_VERSION = 2;

    public const DOMAIN_PKG_MANIFEST = 'mynet-pkg-manifest-v2';

    public const DOMAIN_PKG_INDEX = 'mynet-index-v2';

    public const DOMAIN_BUNDLE_MANIFEST = 'mynet-bundle-manifest-v2';

    public const DOMAIN_LEGACY_FILE_V1 = 'mynet-release-file-v1';

    public const LOGICAL_PACKAGES = [
        'mynet-updater',
        'mynet-desktop',
        'mynet-tray',
        'luci-app-mynet',
        'mynet-agent',
        'mynet-gui',
        'gnb',
        'utc-client',
    ];

    public const EDITIONS = ['mynet', 'mynet-lite', 'mynet-cli'];

    public const ALLOWED_RESTART_SERVICES = [
        'mynetd',
        'gnb',
        'utcd',
        'utc-edge',
        'mynet-tray',
        'mynet-desktop',
        'rpcd',
    ];

    /**
     * 按产品解析版本号：gnb 允许 4 段纯数字（如 1.6.9.1），其余产品维持严格 3 段 SemVer 2.0.0。
     *
     * @return array{major:int, minor:int, patch:int, fourth:int, has_fourth:bool, prerelease:list<string>, build:string, legacy:bool, normalized:string}
     */
    public static function parsePackageVersion(string $package, string $raw): array
    {
        if ($package === 'gnb' && preg_match('/^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$/', trim($raw), $m)) {
            return [
                'major' => (int) $m[1],
                'minor' => (int) $m[2],
                'patch' => (int) $m[3],
                'fourth' => (int) $m[4],
                'has_fourth' => true,
                'prerelease' => [],
                'build' => '',
                'legacy' => false,
                'normalized' => "{$m[1]}.{$m[2]}.{$m[3]}.{$m[4]}",
            ];
        }

        return self::parseVersion($raw, false);
    }

    /**
     * 解析并归一化版本号（支持 SemVer 2.0.0 与三种显式历史异常格式）。
     *
     * @return array{major:int, minor:int, patch:int, fourth:int, has_fourth:bool, prerelease:list<string>, build:string, legacy:bool, normalized:string}
     */
    public static function parseVersion(string $raw, bool $allowLegacy = true): array
    {
        $s = trim($raw);
        if ($s === '') {
            throw new InvalidArgumentException('版本号为空');
        }
        if (str_contains($s, '_')) {
            throw new InvalidArgumentException("版本号禁止包含下划线: {$raw}");
        }

        // 仅剥离单个前导 v 或 V
        if ($s[0] === 'v' || $s[0] === 'V') {
            $s = substr($s, 1);
            if ($s === '' || $s[0] === 'v' || $s[0] === 'V') {
                throw new InvalidArgumentException("非法前导 v 版本号: {$raw}");
            }
        }

        // 拆分构建元数据（+ 之后忽略排序，但非空校验必须通过）
        $build = '';
        $plusPos = strpos($s, '+');
        if ($plusPos !== false) {
            $build = substr($s, $plusPos + 1);
            $s = substr($s, 0, $plusPos);
            if ($build === '' || ! preg_match('/^[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*$/', $build)) {
                throw new InvalidArgumentException("非法构建元数据: {$raw}");
            }
        }

        foreach (explode('.', explode('-', $s, 2)[0]) as $field) {
            if (ctype_digit($field) && (strlen($field) > 19 || (strlen($field) === 19 && strcmp($field, '9223372036854775807') > 0))) {
                throw new InvalidArgumentException('版本核心数字超出范围');
            }
        }

        // 1. 标准 SemVer 2.0.0
        if (preg_match('/^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(?:-([0-9A-Za-z.-]+))?$/', $s, $m)) {
            $pre = self::parsePrerelease($m[4] ?? '', $raw);
            $norm = "{$m[1]}.{$m[2]}.{$m[3]}".($pre !== [] ? '-'.implode('.', $pre) : '');

            return [
                'major' => (int) $m[1],
                'minor' => (int) $m[2],
                'patch' => (int) $m[3],
                'fourth' => 0,
                'has_fourth' => false,
                'prerelease' => $pre,
                'build' => $build,
                'legacy' => false,
                'normalized' => $norm,
            ];
        }

        if (! $allowLegacy) {
            throw new InvalidArgumentException("非严格 SemVer 2.0.0 版本号: {$raw}");
        }

        // 2. 历史异常映射 A：GNB 尾部字母后缀 v1.6.0.a -> 1.6.0-a
        if (preg_match('/^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.([A-Za-z][A-Za-z0-9]*)$/', $s, $m)) {
            $pre = [$m[4]];

            return [
                'major' => (int) $m[1],
                'minor' => (int) $m[2],
                'patch' => (int) $m[3],
                'fourth' => 0,
                'has_fourth' => false,
                'prerelease' => $pre,
                'build' => $build,
                'legacy' => true,
                'normalized' => "{$m[1]}.{$m[2]}.{$m[3]}-{$m[4]}",
            ];
        }

        // 3. 历史异常映射 B：旧 TUI 4 段纯数字 v0.9.8.10
        if (preg_match('/^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$/', $s, $m)) {
            return [
                'major' => (int) $m[1],
                'minor' => (int) $m[2],
                'patch' => (int) $m[3],
                'fourth' => (int) $m[4],
                'has_fourth' => true,
                'prerelease' => [],
                'build' => $build,
                'legacy' => true,
                'normalized' => "{$m[1]}.{$m[2]}.{$m[3]}.{$m[4]}",
            ];
        }

        // 4. 历史异常映射 C：2 段纯数字 v1.2 -> 1.2.0
        if (preg_match('/^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$/', $s, $m)) {
            return [
                'major' => (int) $m[1],
                'minor' => (int) $m[2],
                'patch' => 0,
                'fourth' => 0,
                'has_fourth' => false,
                'prerelease' => [],
                'build' => $build,
                'legacy' => true,
                'normalized' => "{$m[1]}.{$m[2]}.0",
            ];
        }

        throw new InvalidArgumentException("无法解析版本顺序（禁止自动替换）: {$raw}");
    }

    /**
     * @return list<string>
     */
    private static function parsePrerelease(string $preRaw, string $orig): array
    {
        if ($preRaw === '') {
            return [];
        }
        $parts = explode('.', $preRaw);
        foreach ($parts as $p) {
            if ($p === '' || ! preg_match('/^[0-9A-Za-z-]+$/', $p)) {
                throw new InvalidArgumentException("非法预发布标识: {$orig}");
            }
            if (ctype_digit($p) && strlen($p) > 1 && $p[0] === '0') {
                throw new InvalidArgumentException("预发布纯数字段禁止前导零: {$orig}");
            }
        }

        return $parts;
    }

    /**
     * 按 v2.1 规范比较两个版本，返回 -1 / 0 / 1；不可解析则抛 InvalidArgumentException。
     */
    public static function compareVersions(string $a, string $b): int
    {
        $va = self::parseVersion($a, true);
        $vb = self::parseVersion($b, true);

        foreach (['major', 'minor', 'patch', 'fourth'] as $field) {
            if ($va[$field] !== $vb[$field]) {
                return $va[$field] < $vb[$field] ? -1 : 1;
            }
        }

        $pa = $va['prerelease'];
        $pb = $vb['prerelease'];
        if ($pa === [] && $pb === []) {
            return 0;
        }
        if ($pa === []) {
            return 1;
        }
        if ($pb === []) {
            return -1;
        }

        $n = max(count($pa), count($pb));
        for ($i = 0; $i < $n; $i++) {
            if (! isset($pa[$i])) {
                return -1;
            }
            if (! isset($pb[$i])) {
                return 1;
            }
            $x = $pa[$i];
            $y = $pb[$i];
            $xNum = ctype_digit($x);
            $yNum = ctype_digit($y);
            if ($xNum && $yNum) {
                $cmp = (strlen($x) <=> strlen($y)) ?: strcmp($x, $y);
                if ($cmp !== 0) {
                    return $cmp < 0 ? -1 : 1;
                }
            } elseif ($xNum && ! $yNum) {
                return -1;
            } elseif (! $xNum && $yNum) {
                return 1;
            } else {
                $cmp = strcmp($x, $y);
                if ($cmp !== 0) {
                    return $cmp < 0 ? -1 : 1;
                }
            }
        }

        return 0;
    }

    /**
     * 校验版本是否满足逗号分隔的协议区间表达式（如 ">=1.6.0,<2.0.0"）。
     */
    public static function matchVersionRange(string $version, string $rangeExpr): bool
    {
        $ver = self::parseVersion($version, true);
        $expr = trim($rangeExpr);
        if ($expr === '') {
            throw new InvalidArgumentException('协议版本区间为空');
        }

        $clauses = explode(',', $expr);
        $parsedClauses = [];
        $hasPrereleaseOptIn = false;

        foreach ($clauses as $clause) {
            $c = trim($clause);
            if ($c === '' || ! preg_match('/^(>=|<=|==|!=|>|<|=)(.+)$/', $c, $m)) {
                throw new InvalidArgumentException("非法协议版本区间约束: {$rangeExpr}");
            }
            $op = $m[1];
            $bound = self::parseVersion($m[2], false);
            if ($bound['prerelease'] !== []) {
                $hasPrereleaseOptIn = true;
            }
            $parsedClauses[] = [$op, $bound, $m[2]];
        }

        // 若版本本身带预发布，且区间所有边界均未声明预发布，则同主版本上界不隐式放行预发布
        if ($ver['prerelease'] !== [] && ! $hasPrereleaseOptIn) {
            return false;
        }

        foreach ($parsedClauses as [$op, $bound, $boundRaw]) {
            $cmp = self::compareVersions($version, $boundRaw);
            $ok = match ($op) {
                '=', '==' => $cmp === 0,
                '!=' => $cmp !== 0,
                '>' => $cmp > 0,
                '>=' => $cmp >= 0,
                '<' => $cmp < 0,
                '<=' => $cmp <= 0,
                default => false,
            };
            if (! $ok) {
                return false;
            }
        }

        return true;
    }

    /**
     * 能力必选子集判定：required ⊆ provided。
     *
     * @param  list<string>  $provided
     * @param  list<string>  $required
     */
    public static function matchCapabilities(array $provided, array $required): bool
    {
        $set = array_flip($provided);
        foreach ($required as $feat) {
            if (! isset($set[$feat])) {
                return false;
            }
        }

        return true;
    }

    /**
     * 严格扫描原始 JSON 字节中的重复对象键（含任意嵌套层）。
     *
     * @throws RuntimeException 发现重复键或非法 JSON 语法时抛出
     */
    public static function assertNoDuplicateJsonKeys(string $rawJson): void
    {
        $len = strlen($rawJson);
        $i = 0;

        $skipWs = static function () use ($rawJson, $len, &$i): void {
            while ($i < $len && ($rawJson[$i] === ' ' || $rawJson[$i] === "\t" || $rawJson[$i] === "\n" || $rawJson[$i] === "\r")) {
                $i++;
            }
        };

        $readString = static function () use ($rawJson, $len, &$i): string {
            if ($i >= $len || $rawJson[$i] !== '"') {
                throw new RuntimeException('JSON 期望字符串起点');
            }
            $start = $i;
            $i++;
            while ($i < $len) {
                $ch = $rawJson[$i];
                if ($ch === '\\') {
                    $i += 2;

                    continue;
                }
                if ($ch === '"') {
                    $i++;
                    $decoded = json_decode(substr($rawJson, $start, $i - $start), true, 512, JSON_THROW_ON_ERROR);

                    return (string) $decoded;
                }
                $i++;
            }
            throw new RuntimeException('JSON 字符串未闭合');
        };

        $parseValue = null;
        $parseValue = static function () use ($rawJson, $len, &$i, $skipWs, $readString, &$parseValue): void {
            $skipWs();
            if ($i >= $len) {
                throw new RuntimeException('JSON 意外结束');
            }
            $ch = $rawJson[$i];
            if ($ch === '{') {
                $i++;
                $skipWs();
                $seen = [];
                if ($i < $len && $rawJson[$i] === '}') {
                    $i++;

                    return;
                }
                while ($i < $len) {
                    $skipWs();
                    $key = $readString();
                    if (isset($seen[$key])) {
                        throw new RuntimeException("JSON 存在重复键: {$key}");
                    }
                    $seen[$key] = true;
                    $skipWs();
                    if ($i >= $len || $rawJson[$i] !== ':') {
                        throw new RuntimeException('JSON 期望冒号');
                    }
                    $i++;
                    $parseValue();
                    $skipWs();
                    if ($i < $len && $rawJson[$i] === ',') {
                        $i++;

                        continue;
                    }
                    if ($i < $len && $rawJson[$i] === '}') {
                        $i++;

                        return;
                    }
                    throw new RuntimeException('JSON 对象缺少逗号或闭合括号');
                }
            } elseif ($ch === '[') {
                $i++;
                $skipWs();
                if ($i < $len && $rawJson[$i] === ']') {
                    $i++;

                    return;
                }
                while ($i < $len) {
                    $parseValue();
                    $skipWs();
                    if ($i < $len && $rawJson[$i] === ',') {
                        $i++;

                        continue;
                    }
                    if ($i < $len && $rawJson[$i] === ']') {
                        $i++;

                        return;
                    }
                    throw new RuntimeException('JSON 数组缺少逗号或闭合方括号');
                }
            } elseif ($ch === '"') {
                $readString();
            } else {
                // literal / number
                $start = $i;
                while ($i < $len && ! str_contains(" \t\n\r,}]", $rawJson[$i])) {
                    $i++;
                }
                if ($i === $start) {
                    throw new RuntimeException('JSON 期望值');
                }
            }
        };

        $parseValue();
        $skipWs();
        if ($i !== $len) {
            throw new RuntimeException('JSON 尾部存在多余字节');
        }
    }

    /**
     * 校验包内清单 MANIFEST.json 原始字节（拒绝重复键、未知 schema、非法路径、大小写碰撞、未知 install 字段）。
     *
     * @return array<string, mixed>
     */
    public static function validatePackageManifestRaw(string $rawJson): array
    {
        self::assertNoDuplicateJsonKeys($rawJson);
        $doc = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($doc)) {
            throw new RuntimeException('包清单根必须是 JSON 对象');
        }
        if (($doc['schema'] ?? null) !== self::SCHEMA_VERSION) {
            throw new RuntimeException('未知或不支持的 schema 版本');
        }

        $allowedTop = [
            'schema', 'package', 'version', 'build_id', 'git_commit',
            'target', 'provides', 'requires', 'install', 'files',
            'external_assets', 'sources',
        ];
        foreach (array_keys($doc) as $k) {
            if (! in_array($k, $allowedTop, true)) {
                throw new RuntimeException("包清单存在未知顶层字段: {$k}");
            }
        }
        foreach (['package', 'version', 'build_id', 'git_commit', 'target', 'provides', 'requires', 'install', 'files'] as $req) {
            if (! array_key_exists($req, $doc)) {
                throw new RuntimeException("包清单缺少必填字段: {$req}");
            }
        }

        if (! in_array($doc['package'], self::LOGICAL_PACKAGES, true)) {
            throw new RuntimeException("未知逻辑产品标识: {$doc['package']}");
        }
        self::parsePackageVersion((string) $doc['package'], (string) $doc['version']);
        if (! preg_match('/^[0-9a-f]{40}$/', (string) $doc['git_commit'])) {
            throw new RuntimeException('git_commit 必须是 40 位小写十六进制');
        }

        if (! is_string($doc['build_id']) || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{3,127}$/D', $doc['build_id'])) {
            throw new RuntimeException('build_id 格式错误');
        }
        $target = $doc['target'];
        if (empty($target['os']) || empty($target['arch']) || ($target['os'] === 'any' && ($target['arch'] !== 'all' || ($target['platform_independent'] ?? null) !== true))) {
            throw new RuntimeException('目标字段缺失或不一致');
        }

        // install 白名单校验（禁止命令与任意路径）
        $install = $doc['install'];
        if (! is_array($install)) {
            throw new RuntimeException('install 必须是对象');
        }
        $allowedInstall = ['restart', 'min_updater_version', 'reboot_required'];
        foreach (array_keys($install) as $ik) {
            if (! in_array($ik, $allowedInstall, true)) {
                throw new RuntimeException("install 包含未允许字段: {$ik}");
            }
        }
        foreach ($allowedInstall as $reqI) {
            if (! array_key_exists($reqI, $install)) {
                throw new RuntimeException("install 缺少必填字段: {$reqI}");
            }
        }
        if (! is_bool($install['reboot_required']) || ! is_array($install['restart']) || ! array_is_list($install['restart'])) {
            throw new RuntimeException('install 字段类型错误');
        }
        foreach ($install['restart'] as $svc) {
            if (! in_array($svc, self::ALLOWED_RESTART_SERVICES, true)) {
                throw new RuntimeException("install.restart 包含未知服务: {$svc}");
            }
        }
        self::parseVersion((string) $install['min_updater_version'], false);

        // files 路径安全与大小写碰撞校验
        $files = $doc['files'];
        if (! is_array($files) || $files === []) {
            throw new RuntimeException('files 不得为空');
        }
        $lowerSeen = [];
        foreach ($files as $relPath => $sha) {
            $p = (string) $relPath;
            if (! preg_match('~^[A-Za-z0-9._/-]+$~D', $p) || str_starts_with($p, '/') || str_contains($p, '\\') || in_array(strtolower($p), ['manifest.json', 'manifest.json.sig'], true)) {
                throw new RuntimeException("files 路径非法: {$p}");
            }
            $segs = explode('/', $p);
            foreach ($segs as $seg) {
                if ($seg === '' || $seg === '.' || $seg === '..') {
                    throw new RuntimeException("files 路径含穿越或空段: {$p}");
                }
            }
            $lower = strtolower($p);
            if (isset($lowerSeen[$lower])) {
                throw new RuntimeException("files 存在大小写碰撞: {$p} vs {$lowerSeen[$lower]}");
            }
            $lowerSeen[$lower] = $p;
            if (! is_string($sha) || ! preg_match('/^[0-9a-f]{64}$/', $sha)) {
                throw new RuntimeException("files SHA256 格式非法: {$p}");
            }
        }

        // requires 协议区间语法校验
        foreach ($doc['requires'] as $depPkg => $reqSpec) {
            if (! is_array($reqSpec)) {
                throw new RuntimeException("requires.{$depPkg} 必须是对象");
            }
            foreach ($reqSpec as $rk => $rv) {
                if ($rk === 'optional' || $rk === 'condition') {
                    continue;
                }
                if (! is_array($rv) || ! isset($rv['range']) || ! is_string($rv['range'])) {
                    throw new RuntimeException("requires.{$depPkg}.{$rk} 缺少合法 range");
                }
                // 语法校验（用 0.0.0 试跑，捕获非法操作符或非法边界版本）
                self::matchVersionRange('0.0.0', $rv['range']);
            }
        }

        return $doc;
    }

    /**
     * 构造 v2.1 域隔离待签原始字节。
     */
    public static function buildSigningPayload(string $domain, string $rawBytes): string
    {
        if ($domain === self::DOMAIN_LEGACY_FILE_V1) {
            return self::DOMAIN_LEGACY_FILE_V1."\nsize=".strlen($rawBytes)."\nsha256=".hash('sha256', $rawBytes)."\n";
        }
        if (! in_array($domain, [self::DOMAIN_PKG_MANIFEST, self::DOMAIN_PKG_INDEX, self::DOMAIN_BUNDLE_MANIFEST], true)) {
            throw new InvalidArgumentException("未知签名域: {$domain}");
        }

        return $domain."\n".$rawBytes;
    }

    /**
     * 使用受信任公钥表验证 Ed25519 原始字节签名。
     *
     * @param  array<string, string>  $trustedPubKeysById  key_id => base64(32B raw Ed25519 pubkey)
     */
    public static function verifyRawSignature(string $domain, string $rawBytes, string $signature, array $trustedPubKeysById): void
    {
        $parts = explode(':', trim($signature), 3);
        if (count($parts) !== 3 || $parts[0] !== 'v1' || $parts[1] === '' || $parts[2] === '') {
            throw new RuntimeException('签名格式无效，期望 v1:<key_id>:<base64>');
        }
        [$_, $keyId, $sigB64] = $parts;
        if (! isset($trustedPubKeysById[$keyId])) {
            throw new RuntimeException("不受信任的 key_id: {$keyId}");
        }
        $pub = base64_decode($trustedPubKeysById[$keyId], true);
        $sig = base64_decode($sigB64, true);
        if ($pub === false || strlen($pub) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new RuntimeException("公钥长度无效: {$keyId}");
        }
        if ($sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new RuntimeException('Ed25519 签名长度无效');
        }
        if (substr(hash('sha256', $pub), 0, 8) !== $keyId) {
            throw new RuntimeException("key_id 与公钥指纹不匹配: {$keyId}");
        }
        $payload = self::buildSigningPayload($domain, $rawBytes);
        if (! sodium_crypto_sign_verify_detached($sig, $payload, $pub)) {
            throw new RuntimeException('Ed25519 签名校验失败');
        }
    }
}
