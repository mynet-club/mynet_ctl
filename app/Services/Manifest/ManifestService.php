<?php

namespace App\Services\Manifest;

use App\Domain\Release\Services\ReleaseDomainService;
use App\Models\Plugin;
use App\Models\Release;
use App\Services\Script\ScriptService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * ManifestService
 *
 * 从 releases 表动态生成与 download.mynet.club 兼容的 manifest.json 和 apps.json。
 *
 * 兼容性保证：
 *   - schema_version: "1.1"  与旧 manifest 一致
 *   - artifacts 字段包含 os/arch/file/url/ext/size/sha256
 *   - tui 使用 "mynet" 作为产品名称查询，通过别名映射到 CTL 内部的 "tui"
 *
 * v2.1 新增：
 *   - apps.json 同时返回 products（结构化）和 apps（扁平兼容旧客户端）
 *   - products 含 plugins 子字段（Node.js 插件清单）
 */
class ManifestService
{
    public function __construct(
        private readonly ScriptService $scriptService
    ) {}

    /**
     * 外部名称 → CTL 内部 product 名称
     * 2026-12-15：mynet 现为现役桌面完整版，不再别名映射到已退役的 tui。
     */
    private const ALIASES = [];

    /**
     * client 产品的 Node.js 插件定义（静态，后续可迁移到数据库）
     */
    private const CLIENT_PLUGINS = [
        'heartbeat' => [
            'name' => '@mynet/heartbeat',
            'description' => '心跳守护插件',
            'required' => false,
            'type' => 'nodejs',
        ],
        'updater' => [
            'name' => '@mynet/updater',
            'description' => '自动更新插件',
            'required' => false,
            'type' => 'nodejs',
        ],
        'proxy' => [
            'name' => '@mynet/proxy',
            'description' => '代理路由插件',
            'required' => false,
            'type' => 'nodejs',
        ],
    ];

    /**
     * 生成 apps.json 索引 — v2.1 格式
     *
     * 同时返回：
     *   - products: 结构化产品信息（新客户端用）
     *   - apps: 扁平 manifest URL 映射（旧客户端兼容）
     *   - aliases: 名称别名表
     */
    public function getAppsIndex(): array
    {
        $baseUrl = rtrim(config('app.url'), '/');
        $productDefs = ReleaseDomainService::PRODUCTS;

        // 获取所有有效产品及其最新版本
        // ⚠️ 版本比较必须**版本感知**：SQL MAX(version) 是字符串比较，
        // v10 恒小于 v9、v1.6.0.a 与 v1.6.0 序错，latest 会指错版本。
        $domain = new ReleaseDomainService;
        $latestVersions = [];
        foreach (Release::where('status', 1)->whereNotIn('platform', array_keys(ReleaseDomainService::MOBILE_APPS))->select('product', 'version')->get() as $row) {
            $current = $latestVersions[$row->product] ?? null;
            if ($current === null || $domain->compareVersions($row->version, $current) > 0) {
                $latestVersions[$row->product] = $row->version;
            }
        }

        // === v1 扁平格式（向后兼容） ===
        $apps = [];
        foreach (array_keys($latestVersions) as $product) {
            $externalKey = $this->toExternalName($product);
            $apps[$externalKey] = "{$baseUrl}/d/{$externalKey}/manifest.json";
            if ($externalKey !== $product) {
                $apps[$product] = "{$baseUrl}/d/{$product}/manifest.json";
            }
        }

        // === v2.1 结构化格式 ===
        $products = [];
        foreach ($latestVersions as $product => $latestVersion) {
            $externalKey = $this->toExternalName($product);
            $def = $productDefs[$product] ?? [];

            $entry = [
                'name' => $def['name'] ?? $externalKey,
                'description' => $def['desc'] ?? '',
                'latest' => $latestVersion,
                'manifest_url' => "/d/{$externalKey}/manifest.json",
            ];

            // tui 标记为废弃
            if ($product === 'tui') {
                $entry['deprecated'] = true;
                $entry['successor'] = 'mynet-cli'; // 真实现役产品，不得指向已冻结 client
            }

            // client 产品附带插件清单
            if ($product === 'client') {
                $entry['plugins'] = $this->getClientPlugins($latestVersion);
            }

            $products[$externalKey] = $entry;
        }

        // 补充尚未有 release 的已定义产品（如 client 可能还没有 release）
        foreach ($productDefs as $product => $def) {
            $externalKey = $def['alias'] ?? $product;
            if (! isset($products[$externalKey]) && ! isset($products[$product])) {
                $entry = [
                    'name' => $def['name'],
                    'description' => $def['desc'],
                    'latest' => null,
                    'manifest_url' => "/d/{$product}/manifest.json",
                ];
                $products[$product] = $entry;
            }
        }

        return [
            'schema_version' => '2.1',
            'generated_at' => now()->toIso8601String(),
            'products' => $products,
            'apps' => $apps,        // 旧客户端兼容
            'aliases' => [],
        ];
    }

    /**
     * 获取 client 产品的插件清单
     */
    private function getClientPlugins(?string $clientVersion): array
    {
        $plugins = [];
        foreach (self::CLIENT_PLUGINS as $slug => $def) {
            // 查询该插件是否有对应的 plugin release
            $latestPlugin = Plugin::where('name', $slug)
                ->where('status', 1)
                ->orderBy('created_at', 'desc')
                ->first();

            $plugins[$slug] = array_merge($def, [
                'latest' => $latestPlugin->version ?? null,
            ]);
        }

        return $plugins;
    }

    /**
     * 生成 {product}/plugins.json — 某产品可用的插件清单
     *
     * @param  string  $product  产品名（如 client）
     * @return array|null null 表示该产品无插件
     */
    public function getPlugins(string $product): ?array
    {
        $internalProduct = $this->toInternalName($product);

        // 目前只有 client 有 Node.js 插件
        if ($internalProduct !== 'client') {
            return null;
        }

        $baseUrl = rtrim(config('app.url'), '/');
        $plugins = [];

        foreach (self::CLIENT_PLUGINS as $slug => $def) {
            // 获取该插件最新的 release（支持 tgz 打包的 nodejs 插件）
            $latestPlugin = Plugin::where('name', $slug)
                ->where('status', 1)
                ->orderBy('created_at', 'desc')
                ->first();

            $entry = [
                'name' => $slug,
                'full_name' => $def['name'],
                'description' => $def['description'],
                'version' => $latestPlugin->version ?? null,
                'type' => $def['type'],
                'required' => $def['required'],
            ];

            if ($latestPlugin) {
                $entry['download_url'] = "{$baseUrl}/d/plugins/{$latestPlugin->filename}";
                $entry['sha256'] = $latestPlugin->sha256;
                $entry['size'] = (int) $latestPlugin->file_size;
            }

            $plugins[] = $entry;
        }

        return [
            'schema_version' => '1.0',
            'product' => $product,
            'generated_at' => now()->toIso8601String(),
            'plugins' => $plugins,
        ];
    }

    /**
     * 生成某个产品的 manifest.json（兼容 tui updater 的 schema v1.1 格式）
     *
     * @param  string  $product  外部名称（如 mynet/tui/gnb/utc）
     * @return array|null null 表示没有该产品的 release
     */
    public function getManifest(string $product): ?array
    {
        $internalProduct = $this->toInternalName($product);

        $releases = Release::where('product', $internalProduct)
            // 移动端用平台限定的 releases/latest，独立版本不能改变桌面更新推荐。
            ->whereNotIn('platform', array_keys(ReleaseDomainService::MOBILE_APPS))
            ->where('status', 1)
            ->orderBy('created_at', 'desc')
            ->get()
            ->filter(fn (Release $r) => $this->releaseFileExists($r))
            ->values();

        if ($releases->isEmpty()) {
            return null;
        }

        // 找全局最新稳定版（从已验证文件存在的发布记录中提取，避免指向缺失文件的脏版本）
        $latestStableVersion = $releases
            ->first(fn (Release $r) => (bool) $r->is_stable && (bool) $r->is_latest)
            ?->version;

        // 仍兼容：如无 is_latest 标记，退回按创建时间取最新稳定版的 version
        if (! $latestStableVersion) {
            $latestStableVersion = $releases
                ->first(fn (Release $r) => (bool) $r->is_stable)
                ?->version;
        }

        // 按版本分组
        $versionGroups = $releases->groupBy('version');

        $versions = [];
        foreach ($versionGroups as $version => $versionReleases) {
            $artifacts = [];
            $checksums = [];
            $matrixMap = [];

            foreach ($versionReleases as $release) {
                $archFull = $release->variant
                    ? "{$release->arch}-{$release->variant}"
                    : $release->arch;

                $ext = str_ends_with(strtolower((string) $release->filename), '.tar.gz')
                    ? 'tar.gz'
                    : (pathinfo($release->filename, PATHINFO_EXTENSION) ?: 'tgz');

                // 统一使用 /d/ 分发路径
                // ⚠️ URL 的文件名必须用**落库的 filename**（含真实扩展名）：
                // generateFilename 不传 ext 会落平台默认 tgz/zip，非默认 ext 的产物
                // （ipk/exe/dmg/pkg）url 就指向一个不存在的假文件名，取 url 即恒 404。
                $displayName = (new ReleaseDomainService)->getProductFilenamePrefix($internalProduct);
                $dlFilename = $release->filename
                    ?: (new ReleaseDomainService)->generateFilename($internalProduct, $release->platform, $release->arch, $release->version, $ext);
                $url = rtrim(config('app.url'), '/')."/d/{$displayName}/{$dlFilename}";

                $artifactEntry = [
                    'os' => $release->platform,
                    'arch' => $archFull,
                    'file' => $release->filename,
                    'url' => $url,
                    'ext' => $ext,
                    'kind' => $release->kind ?: (new ReleaseDomainService)->artifactKindForExt($ext),
                    'size' => (int) $release->file_size,
                    'sha256' => $release->sha256,
                ];
                if (! empty($release->signature)) {
                    $artifactEntry['signature'] = $release->signature;
                }
                $artifactEntry['channel'] = $release->channel ?: ($release->is_stable ? 'stable' : 'beta');
                if ($release->tauri_updater_sha256 && $release->tauri_updater_signature) {
                    $artifactEntry['updater_sha256'] = $release->tauri_updater_sha256;
                    $artifactEntry['updater_signature'] = $release->tauri_updater_signature;
                }
                $artifacts[] = $artifactEntry;

                $checksums[$release->filename] = $release->sha256;

                // 构建 matrix（按 os 聚合 arch 列表）
                $os = $release->platform;
                if (! isset($matrixMap[$os])) {
                    $matrixMap[$os] = ['os' => $os, 'arch' => [], 'ext' => $ext];
                }
                if (! in_array($archFull, $matrixMap[$os]['arch'], true)) {
                    $matrixMap[$os]['arch'][] = $archFull;
                }
            }

            $firstRelease = $versionReleases->first();
            $channel = $firstRelease->channel ?: ($firstRelease->is_stable ? 'stable' : 'beta');
            $rolloutPercent = $firstRelease->rollout_percent !== null ? (int) $firstRelease->rollout_percent : 100;
            $paused = (bool) $versionReleases->contains(fn ($r) => (bool) ($r->paused ?? false));
            $minVersion = $firstRelease->min_version ?: null;

            $versions[$version] = [
                'released_at' => $firstRelease->created_at
                    ? $firstRelease->created_at->toIso8601String()
                    : now()->toIso8601String(),
                'channel' => $channel,
                'rollout_percent' => $rolloutPercent,
                'min_version' => $minVersion,
                'paused' => $paused,
                'checksums' => $checksums,
                'matrix' => array_values($matrixMap),
                'artifacts' => $artifacts,
                'scripts' => $this->scriptService->getScriptsForVersion($version),
            ];
        }

        // 版本排序：依赖语义化版本（gnb 的 v1.6.0.a 也能 fallback 到字符串排序）
        uksort($versions, fn ($a, $b) => $this->compareVersionDesc($a, $b));

        // 从已排序版本表中按渠道提取各渠道最新非熔断版本
        $latestByChannel = ['stable' => $latestStableVersion, 'beta' => null, 'dev' => null];
        foreach ($versions as $ver => $meta) {
            if (! empty($meta['paused'])) {
                continue;
            }
            $ch = $meta['channel'] ?? 'stable';
            if (array_key_exists($ch, $latestByChannel) && $latestByChannel[$ch] === null) {
                $latestByChannel[$ch] = $ver;
            }
        }

        return [
            'schema_version' => '1.1',
            'project' => $product,             // 对客户端暴露外部名称
            'generated_at' => now()->toIso8601String(),
            'latest' => [
                'stable' => $latestByChannel['stable'],
                'beta' => $latestByChannel['beta'],
                'dev' => $latestByChannel['dev'],
                'nightly' => $latestByChannel['dev'],
            ],
            'latest_stable' => $latestByChannel['stable'],
            'versions' => $versions,
        ];
    }

    /**
     * 生成 Tauri v2 tauri-plugin-updater 专用的 latest.json 清单。
     *
     * 仅返回未熔断（paused=false）、渠道匹配且携带有效签名的最高版本。
     *
     * @param  string       $product  产品名（默认 mynet）
     * @param  string|null  $channel  订阅渠道（stable|beta|dev，默认 stable）
     */
    public function getTauriUpdaterManifest(string $product = 'mynet', ?string $channel = null): ?array
    {
        $internalProduct = $this->toInternalName($product);
        $subChannel = in_array($channel, ['stable', 'beta', 'dev'], true) ? $channel : 'stable';

        $releases = Release::where('product', $internalProduct)
            // 移动端用平台限定的 releases/latest，独立版本不能改变桌面更新推荐。
            ->whereNotIn('platform', array_keys(ReleaseDomainService::MOBILE_APPS))
            ->where('status', 1)
            ->orderBy('created_at', 'desc')
            ->get()
            ->filter(fn (Release $r) => $this->releaseFileExists($r))
            ->values();

        if ($releases->isEmpty()) {
            return null;
        }

        $allowedChannels = match ($subChannel) {
            'dev' => ['stable', 'beta', 'dev'],
            'beta' => ['stable', 'beta'],
            default => ['stable'],
        };

        $versionGroups = $releases->groupBy('version')->all();
        uksort($versionGroups, fn ($a, $b) => $this->compareVersionDesc($a, $b));

        $domain = new ReleaseDomainService;
        $baseUrl = rtrim(config('app.url'), '/');

        foreach ($versionGroups as $version => $group) {
            $group = $group->filter(fn (Release $r) => in_array(
                $r->channel ?: ($r->is_stable ? 'stable' : 'beta'), $allowedChannels, true
            ));
            $first = $group->first();
            if (! $first || $group->contains(fn ($r) => (bool) ($r->paused ?? false))) {
                continue;
            }

            $platforms = [];
            foreach ($group as $release) {
                $updaterSig = trim((string) ($release->tauri_updater_signature ?? ''));
                $updaterFilename = trim((string) ($release->tauri_updater_filename ?? ''));
                $updaterPath = trim((string) ($release->tauri_updater_file_path ?? ''));
                $updaterSha256 = trim((string) ($release->tauri_updater_sha256 ?? ''));

                // P3/U01/U03：严禁推断或转换 MyNet v1 签名，必须具备独立的 Tauri 更新归档、摘要与 Tauri 签名
                if ($updaterSig === '' || str_starts_with($updaterSig, 'v1:')
                    || $updaterFilename === '' || $updaterPath === '' || $updaterSha256 === '') {
                    continue;
                }
                if (! $this->tauriUpdaterArtifactValid($release, $updaterPath, $updaterSha256)) {
                    continue;
                }
                $target = $this->toTauriTarget($release->platform, $release->arch);
                if ($target === null) {
                    continue;
                }
                if (! $this->isAllowedTauriUpdaterArchive($release->platform, $updaterFilename)) {
                    continue;
                }
                // macOS 同版本同时存在 .pkg 与历史 .app.tar.gz 时，优先输出整包 .pkg
                if (isset($platforms[$target])
                    && str_ends_with(strtolower($platforms[$target]['url']), '.pkg')
                    && ! str_ends_with(strtolower($updaterFilename), '.pkg')) {
                    continue;
                }
                $displayName = $domain->getProductFilenamePrefix($internalProduct);
                $platforms[$target] = [
                    'signature' => $updaterSig,
                    'url' => "{$baseUrl}/d/{$displayName}/{$updaterFilename}",
                ];
            }

            if ($platforms === []) {
                continue;
            }

            return [
                'version' => ltrim((string) $version, 'v'),
                'notes' => trim((string) ($first->changelog ?: "MyNet {$version}")),
                'pub_date' => $first->created_at ? $first->created_at->toIso8601String() : now()->toIso8601String(),
                'platforms' => $platforms,
            ];
        }

        return null;
    }

    private function tauriUpdaterArtifactValid(Release $release, string $updaterPath, string $expectedSha256): bool
    {
        if (! Storage::disk('local')->exists($updaterPath)) {
            Log::warning('Tauri updater skipped release with missing updater artifact', [
                'release_id' => $release->release_id,
                'product' => $release->product,
                'version' => $release->version,
                'tauri_updater_filename' => $release->tauri_updater_filename,
            ]);

            return false;
        }
        $absPath = Storage::disk('local')->path($updaterPath);
        if (! is_file($absPath)) {
            return false;
        }
        $actualSha = hash_file('sha256', $absPath);
        if (! hash_equals(strtolower($expectedSha256), strtolower((string) $actualSha))) {
            Log::warning('Tauri updater skipped release with sha256 mismatch', [
                'release_id' => $release->release_id,
                'product' => $release->product,
                'version' => $release->version,
                'tauri_updater_filename' => $release->tauri_updater_filename,
            ]);

            return false;
        }

        return true;
    }

    private function isAllowedTauriUpdaterArchive(string $platform, string $filename): bool
    {
        $lower = strtolower($filename);
        $p = strtolower(trim($platform));

        return match ($p) {
            'darwin', 'macos' => str_ends_with($lower, '.pkg') || str_ends_with($lower, '.tar.gz') || str_ends_with($lower, '.tgz'),
            'windows', 'win' => str_ends_with($lower, '.zip'),
            'linux' => str_ends_with($lower, '.tar.gz') || str_ends_with($lower, '.tgz'),
            default => false,
        };
    }

    private function toTauriTarget(string $platform, string $arch): ?string
    {
        $p = strtolower(trim($platform));
        $a = strtolower(trim($arch));
        $tauriArch = match ($a) {
            'arm64', 'aarch64' => 'aarch64',
            'amd64', 'x86_64', 'x64' => 'x86_64',
            default => null,
        };
        if ($tauriArch === null) {
            return null;
        }
        return match ($p) {
            'darwin', 'macos' => "darwin-{$tauriArch}",
            'windows', 'win' => "windows-{$tauriArch}",
            'linux' => "linux-{$tauriArch}",
            default => null,
        };
    }

    // -------------------------------------------------------------------------

    /**
     * 检查 release 对应的物理归档文件是否存在于存储盘上。
     * 防止数据库存在脏记录而文件缺失时，清单继续暴露坏链导致客户端下载 500/404。
     */
    private function releaseFileExists(Release $release): bool
    {
        if (empty($release->file_path)) {
            return false;
        }
        if (Storage::disk('local')->exists($release->file_path)) {
            return true;
        }
        Log::warning('Manifest skipped release with missing storage file', [
            'release_id' => $release->release_id,
            'product' => $release->product,
            'version' => $release->version,
            'filename' => $release->filename,
            'file_path' => $release->file_path,
        ]);

        return false;
    }

    /** "mynet" 等外部别名 → 内部产品名 */
    private function toInternalName(string $external): string
    {
        return self::ALIASES[$external] ?? $external;
    }

    /** 内部产品名 → 对外主要别名（tui → mynet） */
    private function toExternalName(string $internal): string
    {
        $flip = array_flip(self::ALIASES);

        return $flip[$internal] ?? $internal;
    }

    /**
     * 降序版本比较（newest first）
     * 支持语义化版本（v1.2.3）和带字母后缀（v1.6.0.a）
     */
    private function compareVersionDesc(string $a, string $b): int
    {
        $clean = fn (string $v) => ltrim($v, 'v');
        $cmp = version_compare($clean($b), $clean($a));
        if ($cmp !== 0) {
            return $cmp;
        }

        // version_compare 认为相等时，按字符串倒序
        return strcmp($b, $a);
    }
}
