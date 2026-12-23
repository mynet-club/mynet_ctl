<?php

namespace App\Services\Manifest;

use App\Domain\Release\Services\PackageContractV2;
use App\Domain\Release\Services\ReleaseDomainService;
use App\Http\Controllers\Api\V1\KbController;
use App\Models\BundleManifest;
use App\Models\PackageCandidate;
use App\Models\Release;
use App\Models\ReleaseManifest;
use DateTimeImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * ReleaseManifestService
 *
 * 负责：
 *   1. 旧链路 release-manifest.json（schema 2 + mynet-release-file-v1 Ed25519 签名）的上传与分发兼容；
 *   2. PU08 三档 edition（mynet / mynet-lite / mynet-cli）按目标的 bundle-manifest.json
 *      （schema 2 + mynet-bundle-manifest-v2 域隔离原始字节验签）登记、候选/安装器绑定、
 *      依赖闭包与协议兼容性校验、并发锁及防损坏回退分发。
 */
class ReleaseManifestService
{
    /**
     * 内置受信任的发布 Ed25519 公钥（与 mynet_agent/mynet/upgrade/pubkeys.go 对齐）。
     * key_id => base64(32B raw Ed25519 public key)
     */
    public const TRUSTED_PUBLIC_KEYS = [
        '7785d077' => 'dIvXqA8X8o5i27n5UVAQ9fox5ma0o0T3K4rzVwOnPis=',
    ];

    private const SIGNATURE_DOMAIN = 'mynet-release-file-v1';

    /**
     * 三档 edition 平台、安装器类型与默认/可选包规则（与 package-contracts-v2.1.json 对齐）。
     */
    public const EDITION_RULES = [
        'mynet' => [
            'platforms' => ['darwin', 'windows'],
            'installer_kinds' => [
                'darwin' => ['pkg'],
                'windows' => ['exe'],
            ],
            'default_packages' => ['mynet-updater', 'mynet-desktop', 'mynet-agent', 'mynet-gui', 'gnb', 'utc-client'],
            'platform_extra_packages' => [],
            'optional_packages' => [],
        ],
        'mynet-lite' => [
            'platforms' => ['darwin', 'windows', 'linux'],
            'installer_kinds' => [
                'darwin' => ['pkg'],
                'windows' => ['exe'],
                'linux' => ['tgz'],
            ],
            'default_packages' => ['mynet-updater', 'mynet-agent', 'mynet-gui', 'gnb', 'utc-client'],
            'platform_extra_packages' => [
                'darwin' => ['mynet-tray'],
                'windows' => ['mynet-tray'],
            ],
            'optional_packages' => [],
        ],
        'mynet-cli' => [
            'platforms' => ['linux', 'openwrt'],
            'installer_kinds' => [
                'linux' => ['tgz'],
                'openwrt' => ['ipk', 'apk', 'tgz'],
            ],
            'default_packages' => ['mynet-updater', 'mynet-agent', 'gnb'],
            'platform_extra_packages' => [],
            'optional_packages' => ['utc-client', 'luci-app-mynet'],
        ],
    ];

    private const ALLOWED_INSTALLER_KINDS = ['pkg', 'dmg', 'exe', 'tgz', 'zip', 'ipk', 'apk', 'bundle'];

    private const ALLOWED_PLATFORM_SIG_TYPES = ['apple-notarized', 'authenticode', 'gpg', 'usign', 'none'];

    public function __construct(
        private readonly ReleaseDomainService $domain,
        private readonly PackageIndexService $packageIndexService
    ) {}

    // =========================================================================
    // 旧链路 release-manifest.json（保持完全兼容）
    // =========================================================================

    /**
     * 上传并登记一份经过 Ed25519 签名的 release-manifest.json。
     *
     * @return array{manifest: ReleaseManifest, idempotent: bool}
     */
    public function upload(array $data, UploadedFile $manifestFile, ?UploadedFile $signatureFile = null): array
    {
        $product = trim((string) ($data['product'] ?? 'mynet'));
        $version = trim((string) ($data['version'] ?? ''));

        if (! $this->domain->validateProduct($product)) {
            throw new RuntimeException('无效的产品类型');
        }
        if (! $this->domain->validateVersion($version)) {
            throw new RuntimeException('无效的版本号格式');
        }

        $channel = isset($data['channel']) && in_array($data['channel'], ['dev', 'beta', 'stable'], true)
            ? $data['channel']
            : (($data['is_stable'] ?? true) ? 'stable' : 'beta');
        $isStable = array_key_exists('is_stable', $data)
            ? (bool) $data['is_stable']
            : ($channel === 'stable');

        // 1. 预发布版本严禁发 stable
        if (str_contains($version, '-') && ($channel === 'stable' || $isStable)) {
            throw new RuntimeException("预发布版本 {$version} 禁止发布到 stable 渠道（请指定 channel=beta|dev 且 is_stable=0）");
        }

        // 2. 读取原始字节与签名文本
        $rawBytes = file_get_contents($manifestFile->getRealPath());
        if ($rawBytes === false || $rawBytes === '') {
            throw new RuntimeException('release-manifest.json 内容为空或不可读');
        }

        $signature = '';
        if ($signatureFile !== null) {
            $sigBytes = file_get_contents($signatureFile->getRealPath());
            $signature = $sigBytes !== false ? trim($sigBytes) : '';
        } elseif (isset($data['signature'])) {
            $signature = trim((string) $data['signature']);
        }
        if ($signature === '') {
            throw new RuntimeException('缺少 release-manifest.json 的 Ed25519 签名（signature 或 signature_file）');
        }

        // 3. Ed25519 验签（严格按原始字节）
        $this->verifyEd25519FileSignature($rawBytes, $signature);

        // 4. 解析 JSON 并校验 schema / version / channel
        $doc = json_decode($rawBytes, true);
        if (! is_array($doc)) {
            throw new RuntimeException('release-manifest.json 不是合法的 JSON');
        }
        if (($doc['schema'] ?? null) !== 2) {
            throw new RuntimeException('release-manifest.json 必须为 schema 2');
        }
        if (($doc['product_version'] ?? '') !== $version) {
            throw new RuntimeException('manifest product_version（'.($doc['product_version'] ?? '')."）与请求 version（{$version}）不一致");
        }
        if (($doc['channel'] ?? '') !== $channel) {
            throw new RuntimeException('manifest channel（'.($doc['channel'] ?? '')."）与请求 channel（{$channel}）不一致");
        }

        $components = $doc['components'] ?? null;
        if (! is_array($components)) {
            throw new RuntimeException('manifest 缺少 components 段');
        }

        // 5. 校验桌面安装包产物均已在 releases 表落地且 sha256 一致
        $this->verifyReferencedReleases($product, $version, $components);

        // 6. tips-kb 版本与 sha256 门禁
        [$kbVersion, $kbSha256] = $this->verifyTipsKbGate($components);

        $manifestSha256 = hash('sha256', $rawBytes);

        // 7. 幂等 / 冲突判定
        $existing = ReleaseManifest::where('product', $product)
            ->where('version', $version)
            ->first();

        if ($existing !== null) {
            if (hash_equals(strtolower($existing->manifest_sha256), strtolower($manifestSha256))
                && hash_equals(trim($existing->signature), $signature)
                && $existing->channel === $channel) {
                return ['manifest' => $existing, 'idempotent' => true];
            }

            throw new ConflictHttpException("release-manifest {$product}@{$version} 已存在且内容或签名不一致，拒绝覆盖");
        }

        $filePath = "releases/{$product}/{$version}/release-manifest.json";
        $sigPath = "releases/{$product}/{$version}/release-manifest.json.sig";

        $record = DB::transaction(function () use (
            $product, $version, $channel, $isStable, $manifestSha256, $signature,
            $kbVersion, $kbSha256, $filePath, $sigPath, $rawBytes, $data
        ) {
            Storage::disk('local')->put($filePath, $rawBytes);
            Storage::disk('local')->put($sigPath, $signature."\n");

            return ReleaseManifest::create([
                'product' => $product,
                'version' => $version,
                'channel' => $channel,
                'is_stable' => $isStable,
                'paused' => (bool) ($data['paused'] ?? false),
                'manifest_sha256' => $manifestSha256,
                'signature' => $signature,
                'tips_kb_version' => $kbVersion,
                'tips_kb_sha256' => $kbSha256,
                'file_path' => $filePath,
                'sig_path' => $sigPath,
                'uploaded_by' => $data['uploaded_by'] ?? null,
                'status' => 1,
            ]);
        });

        return ['manifest' => $record, 'idempotent' => false];
    }

    /**
     * 按渠道获取最新未熔断的 release-manifest 记录。
     */
    public function getLatestByChannel(string $product, ?string $channel = null): ?ReleaseManifest
    {
        $subChannel = in_array($channel, ['stable', 'beta', 'dev'], true) ? $channel : 'stable';
        $allowedChannels = match ($subChannel) {
            'dev' => ['stable', 'beta', 'dev'],
            'beta' => ['stable', 'beta'],
            default => ['stable'],
        };

        $candidates = ReleaseManifest::active()
            ->forProduct($product)
            ->where('paused', false)
            ->whereIn('channel', $allowedChannels)
            ->get()
            ->all();

        usort($candidates, fn (ReleaseManifest $a, ReleaseManifest $b) => $this->compareVersionDesc($a->version, $b->version));

        foreach ($candidates as $candidate) {
            if ($this->manifestFilesValid($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * 按固定版本号获取 release-manifest 记录。
     */
    public function getByVersion(string $product, string $version): ?ReleaseManifest
    {
        $record = ReleaseManifest::active()
            ->forProduct($product)
            ->where('version', $version)
            ->first();

        if ($record === null || ! $this->manifestFilesValid($record)) {
            return null;
        }

        return $record;
    }

    /**
     * 读取已校验落盘的 release-manifest.json 原始字节。
     */
    public function readManifestContent(ReleaseManifest $record): string
    {
        return (string) Storage::disk('local')->get($record->file_path);
    }

    /**
     * 读取已校验落盘的 release-manifest.json.sig 原文。
     */
    public function readSignatureContent(ReleaseManifest $record): string
    {
        if (Storage::disk('local')->exists($record->sig_path)) {
            return trim((string) Storage::disk('local')->get($record->sig_path))."\n";
        }

        return trim($record->signature)."\n";
    }

    /**
     * 验证 MyNet v1 Ed25519 文件签名：
     *   payload = "mynet-release-file-v1\nsize=<len>\nsha256=<64-hex>\n"
     *   signature = "v1:<key_id>:<base64(64B_ed25519_sig)>"
     */
    public function verifyEd25519FileSignature(string $rawBytes, string $signature): void
    {
        $parts = explode(':', trim($signature), 3);
        if (count($parts) !== 3 || $parts[0] !== 'v1' || $parts[1] === '' || $parts[2] === '') {
            throw new RuntimeException('签名格式无效，必须为 v1:<key_id>:<base64>');
        }

        [$_, $keyId, $sigB64] = $parts;
        $keys = $this->trustedPublicKeys();
        if (! isset($keys[$keyId])) {
            throw new RuntimeException("不受信任的签名密钥 ID: {$keyId}");
        }

        $pubKey = base64_decode($keys[$keyId], true);
        $sigBytes = base64_decode($sigB64, true);
        if ($pubKey === false || strlen($pubKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new RuntimeException("公钥配置异常: {$keyId}");
        }
        if ($sigBytes === false || strlen($sigBytes) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new RuntimeException('Ed25519 签名长度无效');
        }

        $sha256 = hash('sha256', $rawBytes);
        $message = self::SIGNATURE_DOMAIN."\nsize=".strlen($rawBytes)."\nsha256={$sha256}\n";

        if (! sodium_crypto_sign_verify_detached($sigBytes, $message, $pubKey)) {
            throw new RuntimeException('release-manifest.json Ed25519 验签失败');
        }
    }

    // =========================================================================
    // PU08: v2.1 三档 edition 按目标 bundle-manifest.json 登记与查询
    // =========================================================================

    /**
     * 登记并持久化一份经过 Ed25519 域隔离签名的 bundle-manifest-v2 索引。
     *
     * @param  array<string, mixed>  $data
     * @return array{manifest: BundleManifest, idempotent: bool}
     */
    public function registerBundle(array $data, UploadedFile $manifestFile, ?UploadedFile $signatureFile = null): array
    {
        $rawBytes = file_get_contents($manifestFile->getRealPath());
        if ($rawBytes === false || $rawBytes === '') {
            throw new RuntimeException('bundle-manifest.json 内容为空或不可读');
        }

        $signature = '';
        if ($signatureFile !== null) {
            $sigBytes = file_get_contents($signatureFile->getRealPath());
            $signature = $sigBytes !== false ? trim($sigBytes) : '';
        } elseif (isset($data['signature'])) {
            $signature = trim((string) $data['signature']);
        }
        if ($signature === '') {
            throw new RuntimeException('缺少 bundle-manifest.json 的 Ed25519 签名（signature 或 signature_file）');
        }

        // 1. 域隔离原始字节 Ed25519 验签（mynet-bundle-manifest-v2）
        PackageContractV2::verifyRawSignature(
            PackageContractV2::DOMAIN_BUNDLE_MANIFEST,
            $rawBytes,
            $signature,
            $this->trustedPublicKeys()
        );
        $sigKeyId = explode(':', $signature, 3)[1];

        // 2. 严格 JSON 重复键、对象/数组区分及 schema 2 / edition 规则校验
        $doc = $this->validateBundleManifestRaw($rawBytes, $sigKeyId);

        $edition = $doc['edition'];
        $releaseVersion = $doc['release_version'];
        $channel = $doc['channel'];
        $sequence = $doc['sequence'];
        $target = $doc['target'];
        $targetKey = $this->targetIdentityKey($target);

        // 请求元数据（如显式传入）必须与已签清单一致
        if (isset($data['edition']) && trim((string) $data['edition']) !== '' && trim((string) $data['edition']) !== $edition) {
            throw new RuntimeException("请求 edition（{$data['edition']}）与签名清单 edition（{$edition}）不一致");
        }
        if (isset($data['release_version']) && trim((string) $data['release_version']) !== '' && trim((string) $data['release_version']) !== $releaseVersion) {
            throw new RuntimeException("请求 release_version（{$data['release_version']}）与签名清单 release_version（{$releaseVersion}）不一致");
        }
        if (isset($data['channel']) && trim((string) $data['channel']) !== '' && trim((string) $data['channel']) !== $channel) {
            throw new RuntimeException("请求 channel（{$data['channel']}）与签名清单 channel（{$channel}）不一致");
        }

        $manifestSha256 = hash('sha256', $rawBytes);

        return DB::transaction(function () use (
            $doc, $edition, $releaseVersion, $channel, $sequence, $target, $targetKey,
            $manifestSha256, $signature, $rawBytes, $data
        ) {
            // 复用既有 package_index_locks 锁表，按 edition 串行化并发登记，防并发覆盖
            DB::table('package_index_locks')->upsert([['package' => "bundle:{$edition}"]], ['package'], ['package']);

            // 在首次一致性读之前按固定顺序锁定 PU07 产品，避免校验期间候选被撤销或替换。
            $products = array_keys($doc['recommended'] + ($doc['optional_packages'] ?? []));
            sort($products, SORT_STRING);
            foreach ($products as $product) {
                DB::table('package_index_locks')->upsert([['package' => $product]], ['package'], ['package']);
            }

            // 3. 同序号幂等 / 同序号异内容冲突 / 序号回退拒绝
            $existingSameSeq = BundleManifest::where('edition', $edition)
                ->where('channel', $channel)
                ->where('target_key', $targetKey)
                ->where('sequence', $sequence)
                ->first();

            if ($existingSameSeq !== null) {
                if (hash_equals(strtolower($existingSameSeq->manifest_sha256), strtolower($manifestSha256))
                    && hash_equals(trim($existingSameSeq->signature), $signature)) {
                    return ['manifest' => $existingSameSeq, 'idempotent' => true];
                }

                throw new ConflictHttpException(
                    "bundle-manifest {$edition}@{$channel}({$targetKey})#{$sequence} 已存在且内容或签名不一致，拒绝覆盖"
                );
            }

            $maxSequence = (int) (BundleManifest::where('edition', $edition)
                ->where('channel', $channel)
                ->where('target_key', $targetKey)
                ->max('sequence') ?? 0);

            if ($sequence < $maxSequence) {
                throw new ConflictHttpException(
                    "bundle-manifest {$edition}@{$channel}({$targetKey}) 序号回退（请求 {$sequence} < 已持久化最高序号 {$maxSequence}），拒绝登记"
                );
            }

            // 4. 禁止同版本同目标静默替包（跨通道同样检查）
            $this->assertImmutableBundleVersionBinding($edition, $targetKey, $releaseVersion, $doc);

            // 5. 绑定实际已登记的产品候选（版本、目标、摘要、未撤销未熔断）
            $resolved = $this->resolveAndVerifyRegisteredCandidates($doc, $targetKey);

            // 6. 依赖闭包与协议/能力/min_updater_version 兼容性校验（依赖无解拒绝）
            $this->verifyBundleDependencies($resolved['recommended'], $resolved['optional']);

            // 7. 绑定实际已登记的安装器产物（releases 表与落盘文件）
            $this->verifyBundleInstallers($doc);

            $targetSlug = sprintf('%s_%s_%s', $target['os'], $target['arch'], substr(hash('sha256', $targetKey), 0, 12));
            $filePath = "bundle-manifests/{$edition}/{$channel}/{$targetSlug}/seq-{$sequence}/bundle-manifest.json";
            $sigPath = "bundle-manifests/{$edition}/{$channel}/{$targetSlug}/seq-{$sequence}/bundle-manifest.json.sig";

            $record = BundleManifest::create([
                'edition' => $edition,
                'release_version' => $releaseVersion,
                'channel' => $channel,
                'sequence' => $sequence,
                'key_id' => $doc['key_id'],
                'issued_at' => new DateTimeImmutable($doc['issued_at']),
                'expires_at' => new DateTimeImmutable($doc['expires_at']),
                'target_key' => $targetKey,
                'target_os' => $target['os'],
                'target_arch' => $target['arch'],
                'target_libc' => $target['libc'] ?? null,
                'target_sdk_series' => $target['sdk_series'] ?? null,
                'target_abi' => $target['abi'] ?? null,
                'manifest_sha256' => $manifestSha256,
                'signature' => $signature,
                'file_path' => $filePath,
                'sig_path' => $sigPath,
                'recommended_json' => json_encode($doc['recommended'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'optional_packages_json' => isset($doc['optional_packages'])
                    ? json_encode($doc['optional_packages'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                    : null,
                'installers_json' => json_encode($doc['installers'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'revocations_json' => json_encode($doc['revocations'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'paused' => (bool) ($data['paused'] ?? false),
                'uploaded_by' => $data['uploaded_by'] ?? null,
                'status' => 1,
            ]);

            $disk = Storage::disk('local');
            if (! $disk->put($filePath, $rawBytes) || ! $disk->put($sigPath, $signature."\n")) {
                throw new RuntimeException('bundle-manifest 或签名落盘失败，登记已回滚');
            }

            return ['manifest' => $record, 'idempotent' => false];
        });
    }

    /**
     * 获取指定 (edition, channel, target) 最高序号且未损坏的 bundle-manifest。
     * 最高序号损坏时禁止回退到旧快照，以免重新启用已撤销候选或旧基线。
     *
     * @param  array<string, mixed>  $targetFilters
     */
    public function getLatestBundle(string $edition, ?string $channel = null, array $targetFilters = []): ?BundleManifest
    {
        if (! $this->isEdition($edition)) {
            return null;
        }
        $ch = $this->normalizeBundleChannel($channel);
        $filters = $this->validateBundleTargetQuery($edition, $targetFilters);

        $targetKey = $this->resolveUniqueTargetKey($edition, $ch, $filters, onlyUnpaused: true);
        if ($targetKey === null) {
            return null;
        }

        $record = BundleManifest::active()
            ->forEdition($edition)
            ->forChannel($ch)
            ->where('target_key', $targetKey)
            ->where('paused', false)
            ->orderByDesc('sequence')
            ->first();

        return $record !== null && $this->bundleFilesValid($record) ? $record : null;
    }

    /**
     * 按固定 sequence 获取指定 (edition, channel, target) 的 bundle-manifest 快照。
     *
     * @param  array<string, mixed>  $targetFilters
     */
    public function getBundleBySequence(string $edition, int $sequence, ?string $channel = null, array $targetFilters = []): ?BundleManifest
    {
        if (! $this->isEdition($edition) || $sequence < 1) {
            return null;
        }
        $ch = $this->normalizeBundleChannel($channel);
        $filters = $this->validateBundleTargetQuery($edition, $targetFilters);

        $targetKey = $this->resolveUniqueTargetKey($edition, $ch, $filters, sequence: $sequence);
        if ($targetKey === null) {
            return null;
        }

        $record = BundleManifest::active()
            ->forEdition($edition)
            ->forChannel($ch)
            ->where('target_key', $targetKey)
            ->where('sequence', $sequence)
            ->first();

        return $record !== null && $this->bundleFilesValid($record) ? $record : null;
    }

    /**
     * 按固定 release_version 获取指定 (edition, channel, target) 的最新序号 bundle-manifest。
     *
     * @param  array<string, mixed>  $targetFilters
     */
    public function getBundleByVersion(string $edition, string $version, ?string $channel = null, array $targetFilters = []): ?BundleManifest
    {
        if (! $this->isEdition($edition)) {
            return null;
        }
        $ch = $this->normalizeBundleChannel($channel);
        $normalizedVersion = PackageContractV2::parseVersion($version, false)['normalized'];
        $filters = $this->validateBundleTargetQuery($edition, $targetFilters);

        $targetKey = $this->resolveUniqueTargetKey($edition, $ch, $filters, releaseVersion: $normalizedVersion);
        if ($targetKey === null) {
            return null;
        }

        $record = BundleManifest::active()
            ->forEdition($edition)
            ->forChannel($ch)
            ->where('target_key', $targetKey)
            ->where('release_version', $normalizedVersion)
            ->orderByDesc('sequence')
            ->first();

        return $record !== null && $this->bundleFilesValid($record) ? $record : null;
    }

    /**
     * 导出已登记的三档 edition 各通道与目标的最新 bundle-manifest 目录。
     *
     * @return array<string, mixed>
     */
    public function getBundleCatalog(): array
    {
        $editions = [];
        foreach (PackageContractV2::EDITIONS as $edition) {
            $channels = [];
            foreach (PackageIndexService::ALLOWED_CHANNELS as $ch) {
                $targetKeys = BundleManifest::active()
                    ->forEdition($edition)
                    ->forChannel($ch)
                    ->where('paused', false)
                    ->select('target_key')
                    ->distinct()
                    ->orderBy('target_key')
                    ->pluck('target_key')
                    ->all();

                $targets = [];
                foreach ($targetKeys as $tk) {
                    $latest = BundleManifest::active()
                        ->forEdition($edition)
                        ->forChannel($ch)
                        ->where('target_key', $tk)
                        ->where('paused', false)
                        ->orderByDesc('sequence')
                        ->first();

                    if ($latest === null || ! $this->bundleFilesValid($latest)) {
                        continue;
                    }

                    $targetArr = $latest->targetArray();
                    $query = http_build_query(array_merge(['channel' => $ch], $targetArr));
                    $targets[] = [
                        'release_version' => $latest->release_version,
                        'sequence' => (int) $latest->sequence,
                        'target' => $targetArr,
                        'manifest_sha256' => $latest->manifest_sha256,
                        'issued_at' => $latest->issued_at->utc()->format('Y-m-d\TH:i:s\Z'),
                        'expires_at' => $latest->expires_at->utc()->format('Y-m-d\TH:i:s\Z'),
                        'key_id' => $latest->key_id,
                        'manifest_url' => "/d/{$edition}/bundle-manifest.json?{$query}",
                        'signature_url' => "/d/{$edition}/bundle-manifest.json.sig?{$query}",
                    ];
                }

                if ($targets !== []) {
                    $channels[$ch] = $targets;
                }
            }

            $editions[$edition] = [
                'platforms' => self::EDITION_RULES[$edition]['platforms'],
                'channels' => $channels,
            ];
        }

        return [
            'schema' => PackageContractV2::SCHEMA_VERSION,
            'generated_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'editions' => $editions,
        ];
    }

    public function readBundleContent(BundleManifest $record): string
    {
        return (string) Storage::disk('local')->get($record->file_path);
    }

    public function readBundleSignatureContent(BundleManifest $record): string
    {
        return trim((string) Storage::disk('local')->get($record->sig_path))."\n";
    }

    public function isEdition(string $edition): bool
    {
        return in_array($edition, PackageContractV2::EDITIONS, true);
    }

    /**
     * 严格校验 bundle-manifest-v2 原始 JSON 字节（对齐 bundle-manifest-v2.schema.json 与 package-contracts-v2.1.json）。
     *
     * @return array<string, mixed>
     */
    public function validateBundleManifestRaw(string $rawJson, ?string $expectedSigKeyId = null): array
    {
        PackageContractV2::assertNoDuplicateJsonKeys($rawJson);
        $doc = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);
        $wire = json_decode($rawJson, false, 512, JSON_THROW_ON_ERROR);

        if (! is_array($doc) || ! is_object($wire)) {
            throw new RuntimeException('bundle-manifest 根必须是 JSON 对象');
        }

        $requiredTop = [
            'schema', 'edition', 'release_version', 'channel', 'sequence',
            'issued_at', 'expires_at', 'key_id', 'target', 'recommended',
            'installers', 'revocations',
        ];
        $allowedTop = array_merge($requiredTop, ['optional_packages', 'interop_record', 'migration']);

        foreach (array_keys($doc) as $k) {
            if (! in_array($k, $allowedTop, true)) {
                throw new RuntimeException("bundle-manifest 存在未知顶层字段: {$k}");
            }
        }
        foreach ($requiredTop as $req) {
            if (! array_key_exists($req, $doc)) {
                throw new RuntimeException("bundle-manifest 缺少必填字段: {$req}");
            }
        }

        if (! is_object($wire->target ?? null)
            || ! is_object($wire->recommended ?? null)
            || ! is_object($wire->revocations ?? null)
            || ! is_array($wire->installers ?? null)
            || ! is_array($wire->revocations->keys ?? null)
            || ! is_array($wire->revocations->artifacts ?? null)) {
            throw new RuntimeException('bundle-manifest 对象/数组字段类型不合法');
        }
        if (property_exists($wire, 'optional_packages') && ! is_object($wire->optional_packages)) {
            throw new RuntimeException('bundle-manifest optional_packages 必须是对象');
        }
        if (property_exists($wire, 'interop_record') && ! is_object($wire->interop_record)) {
            throw new RuntimeException('bundle-manifest interop_record 必须是对象');
        }
        if (property_exists($wire, 'migration') && ! is_object($wire->migration)) {
            throw new RuntimeException('bundle-manifest migration 必须是对象');
        }

        if ($doc['schema'] !== PackageContractV2::SCHEMA_VERSION) {
            throw new RuntimeException('bundle-manifest 必须为 schema 2');
        }
        if (! is_string($doc['edition']) || ! $this->isEdition($doc['edition'])) {
            throw new RuntimeException('bundle-manifest 包含未知 edition: '.(string) $doc['edition']);
        }
        $edition = $doc['edition'];
        $rules = self::EDITION_RULES[$edition];

        $releaseVersion = $doc['release_version'];
        if (! is_string($releaseVersion) || str_starts_with($releaseVersion, 'v') || str_starts_with($releaseVersion, 'V')) {
            throw new RuntimeException('bundle-manifest release_version 必须是不带前导 v 的 SemVer 2.0.0');
        }
        $parsedReleaseVer = PackageContractV2::parseVersion($releaseVersion, false);

        $channel = $doc['channel'];
        if (! is_string($channel) || ! in_array($channel, PackageIndexService::ALLOWED_CHANNELS, true)) {
            throw new RuntimeException('bundle-manifest 包含非法通道: '.(string) $channel);
        }
        if ($channel === 'stable' && $parsedReleaseVer['prerelease'] !== []) {
            throw new RuntimeException("bundle-manifest 预发布版本 {$releaseVersion} 禁止发布到 stable 通道");
        }

        if (! is_int($doc['sequence']) || $doc['sequence'] < 1) {
            throw new RuntimeException('bundle-manifest sequence 必须是 >= 1 的整数');
        }

        $issuedAt = $this->parseRfc3339($doc['issued_at'], 'issued_at');
        $expiresAt = $this->parseRfc3339($doc['expires_at'], 'expires_at');
        if ($expiresAt <= $issuedAt) {
            throw new RuntimeException('bundle-manifest expires_at 必须晚于 issued_at');
        }

        if (! is_string($doc['key_id']) || ! preg_match('/^[0-9a-f]{8}$/D', $doc['key_id'])) {
            throw new RuntimeException('bundle-manifest key_id 必须是 8 位小写十六进制');
        }
        if ($expectedSigKeyId !== null && $doc['key_id'] !== $expectedSigKeyId) {
            throw new RuntimeException("bundle-manifest key_id（{$doc['key_id']}）与签名 key_id（{$expectedSigKeyId}）不一致");
        }

        $revocations = $this->validateBundleRevocations($doc['revocations']);
        if (in_array($doc['key_id'], $revocations['keys'], true)) {
            throw new RuntimeException("bundle-manifest 签名密钥 {$doc['key_id']} 已被列入自身撤销列表");
        }

        // target 校验（具体平台目标，禁止 any/all/platform_independent，且必须在 edition 支持的平台内）
        $target = $this->validateBundleTarget($doc['target'], $edition, $rules);

        // recommended 校验（按 edition + os 校验必备集合，CLI 绝不要求 desktop_shell）
        $this->validateRecommendedPackages($doc['recommended'], $edition, $target['os'], $channel, $rules);

        // optional_packages 校验
        if (array_key_exists('optional_packages', $doc)) {
            $this->validateOptionalPackages($doc['optional_packages'], $doc['recommended'], $edition, $target['os'], $channel, $rules);
        }

        // installers 校验
        $this->validateBundleInstallerEntries($doc['installers'], $edition, $target['os'], $rules);

        // interop_record / migration 可选段校验
        if (array_key_exists('interop_record', $doc)) {
            $this->validateInteropRecord($doc['interop_record']);
        }
        if (array_key_exists('migration', $doc)) {
            $this->validateMigration($doc['migration']);
        }

        return $doc;
    }

    /**
     * @return array<string, string>
     */
    private function trustedPublicKeys(): array
    {
        $extra = config('mynet.release_public_keys', []);
        if (! is_array($extra)) {
            $extra = [];
        }

        // 使用 + 运算符保留全数字 key_id 字符串映射（array_merge 会重排数字键）
        return self::TRUSTED_PUBLIC_KEYS + $extra;
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function validateBundleTarget(mixed $target, string $edition, array $rules): array
    {
        if (! is_array($target) || array_is_list($target)) {
            throw new RuntimeException('bundle-manifest target 必须是对象');
        }
        $allowed = ['os', 'arch', 'libc', 'sdk_series', 'abi', 'platform_independent'];
        foreach (array_keys($target) as $k) {
            if (! in_array($k, $allowed, true)) {
                throw new RuntimeException("bundle-manifest target 包含未知字段: {$k}");
            }
        }
        if (! is_string($target['os'] ?? null) || ! is_string($target['arch'] ?? null)) {
            throw new RuntimeException('bundle-manifest target 缺少 os 或 arch');
        }
        if (! empty($target['platform_independent']) || $target['os'] === 'any' || $target['arch'] === 'all') {
            throw new RuntimeException('bundle-manifest target 必须指向具体平台与架构，禁止 platform_independent/any/all');
        }
        if (array_key_exists('platform_independent', $target) && ! is_bool($target['platform_independent'])) {
            throw new RuntimeException('bundle-manifest target.platform_independent 必须是布尔值');
        }

        $os = $target['os'];
        $arch = $target['arch'];
        if (! in_array($os, $rules['platforms'], true)) {
            throw new RuntimeException("edition {$edition} 不支持目标平台 os={$os}");
        }

        $validMatrix = PackageIndexService::validTargetCombinations();
        if (! isset($validMatrix[$os]) || ! in_array($arch, $validMatrix[$os], true)) {
            throw new RuntimeException("bundle-manifest target 非法平台/架构组合: {$os}/{$arch}");
        }

        if (isset($target['libc']) && (! is_string($target['libc']) || ! in_array($target['libc'], PackageIndexService::ALLOWED_LIBCS, true))) {
            throw new RuntimeException('bundle-manifest target.libc 非法');
        }
        if (isset($target['sdk_series']) && (! is_string($target['sdk_series']) || ! preg_match('/^[0-9]+\.[0-9]+$/D', $target['sdk_series']))) {
            throw new RuntimeException('bundle-manifest target.sdk_series 格式非法');
        }
        if (isset($target['abi']) && (! is_string($target['abi']) || ! preg_match('/^[a-z0-9][a-z0-9._-]{1,63}$/D', $target['abi']))) {
            throw new RuntimeException('bundle-manifest target.abi 格式非法');
        }

        return $target;
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    private function validateRecommendedPackages(mixed $recommended, string $edition, string $os, string $channel, array $rules): void
    {
        if (! is_array($recommended) || $recommended === [] || array_is_list($recommended)) {
            throw new RuntimeException('bundle-manifest recommended 必须是非空对象');
        }

        $requiredPackages = array_values(array_unique(array_merge(
            $rules['default_packages'],
            $rules['platform_extra_packages'][$os] ?? []
        )));

        foreach (array_keys($recommended) as $pkgName) {
            if (! is_string($pkgName) || ! in_array($pkgName, PackageContractV2::LOGICAL_PACKAGES, true)) {
                throw new RuntimeException("bundle-manifest recommended 包含未知逻辑包: {$pkgName}");
            }
            if (! in_array($pkgName, $requiredPackages, true)) {
                throw new RuntimeException("edition {$edition} ({$os}) 的 recommended 不允许包含 {$pkgName}");
            }
            $this->validatePackageRefSpec($recommended[$pkgName], "recommended.{$pkgName}", $channel, $pkgName);
        }

        foreach ($requiredPackages as $reqPkg) {
            if (! array_key_exists($reqPkg, $recommended)) {
                throw new RuntimeException("edition {$edition} ({$os}) 缺少必需组件: {$reqPkg}");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $recommended
     * @param  array<string, mixed>  $rules
     */
    private function validateOptionalPackages(mixed $optional, array $recommended, string $edition, string $os, string $channel, array $rules): void
    {
        if (! is_array($optional) || ($optional !== [] && array_is_list($optional))) {
            throw new RuntimeException('bundle-manifest optional_packages 必须是对象');
        }

        foreach ($optional as $pkgName => $spec) {
            if (! is_string($pkgName) || ! in_array($pkgName, PackageContractV2::LOGICAL_PACKAGES, true)) {
                throw new RuntimeException("bundle-manifest optional_packages 包含未知逻辑包: {$pkgName}");
            }
            if (! in_array($pkgName, $rules['optional_packages'], true)) {
                throw new RuntimeException("edition {$edition} 不允许在 optional_packages 中声明 {$pkgName}");
            }
            if ($pkgName === 'luci-app-mynet' && $os !== 'openwrt') {
                throw new RuntimeException("luci-app-mynet 仅允许在 openwrt 目标中声明，拒绝 os={$os}");
            }
            if (array_key_exists($pkgName, $recommended)) {
                throw new RuntimeException("optional_packages 与 recommended 重复声明 {$pkgName}");
            }
            $this->validatePackageRefSpec($spec, "optional_packages.{$pkgName}", $channel, $pkgName);
        }
    }

    private function validatePackageRefSpec(mixed $spec, string $path, string $channel, string $packageName = ''): void
    {
        if (! is_array($spec) || array_is_list($spec)) {
            throw new RuntimeException("{$path} 必须是对象");
        }
        $required = ['version', 'build_id', 'sha256', 'manifest_sha256'];
        foreach (array_keys($spec) as $k) {
            if (! in_array($k, $required, true)) {
                throw new RuntimeException("{$path} 存在未知字段: {$k}");
            }
        }
        foreach ($required as $req) {
            if (! array_key_exists($req, $spec)) {
                throw new RuntimeException("{$path} 缺少必填字段: {$req}");
            }
        }

        if (! is_string($spec['version']) || str_starts_with($spec['version'], 'v') || str_starts_with($spec['version'], 'V')) {
            throw new RuntimeException("{$path}.version 必须是不带前导 v 的 SemVer 2.0.0");
        }
        $parsedVer = PackageContractV2::parsePackageVersion($packageName, $spec['version']);
        if ($channel === 'stable' && $parsedVer['prerelease'] !== []) {
            throw new RuntimeException("{$path} stable bundle 禁止引用预发布版本 {$spec['version']}");
        }

        if (! is_string($spec['build_id']) || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{3,127}$/D', $spec['build_id'])) {
            throw new RuntimeException("{$path}.build_id 格式非法");
        }
        if (! is_string($spec['sha256']) || ! preg_match('/^[0-9a-f]{64}$/D', $spec['sha256'])) {
            throw new RuntimeException("{$path}.sha256 必须是 64 位小写十六进制");
        }
        if (! is_string($spec['manifest_sha256']) || ! preg_match('/^[0-9a-f]{64}$/D', $spec['manifest_sha256'])) {
            throw new RuntimeException("{$path}.manifest_sha256 必须是 64 位小写十六进制");
        }
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    private function validateBundleInstallerEntries(mixed $installers, string $edition, string $os, array $rules): void
    {
        if (! is_array($installers) || $installers === [] || ! array_is_list($installers)) {
            throw new RuntimeException('bundle-manifest installers 必须是非空数组');
        }

        $allowedKinds = array_merge($rules['installer_kinds'][$os] ?? [], ['bundle']);
        $seenFiles = [];

        foreach ($installers as $idx => $entry) {
            if (! is_array($entry) || array_is_list($entry)) {
                throw new RuntimeException("installers[{$idx}] 必须是对象");
            }
            $required = ['kind', 'file', 'url', 'size', 'sha256', 'signature_ref'];
            $allowed = array_merge($required, ['platform_signature']);
            foreach (array_keys($entry) as $k) {
                if (! in_array($k, $allowed, true)) {
                    throw new RuntimeException("installers[{$idx}] 存在未知字段: {$k}");
                }
            }
            foreach ($required as $req) {
                if (! array_key_exists($req, $entry)) {
                    throw new RuntimeException("installers[{$idx}] 缺少必填字段: {$req}");
                }
            }

            $kind = $entry['kind'];
            if (! is_string($kind) || ! in_array($kind, self::ALLOWED_INSTALLER_KINDS, true)) {
                throw new RuntimeException("installers[{$idx}].kind 非法");
            }
            if (! in_array($kind, $allowedKinds, true)) {
                throw new RuntimeException("edition {$edition} ({$os}) 不允许安装器类型 kind={$kind}");
            }
            if (! is_string($entry['file']) || trim($entry['file']) === '') {
                throw new RuntimeException("installers[{$idx}].file 不能为空");
            }
            if (isset($seenFiles[$entry['file']])) {
                throw new RuntimeException("installers 重复声明文件: {$entry['file']}");
            }
            $seenFiles[$entry['file']] = true;

            if ($kind !== 'bundle' && ! $this->filenameMatchesInstallerKind($entry['file'], $kind)) {
                throw new RuntimeException("installers[{$idx}].file（{$entry['file']}）与 kind={$kind} 不匹配");
            }
            if (! is_string($entry['url']) || trim($entry['url']) === '') {
                throw new RuntimeException("installers[{$idx}].url 不能为空");
            }
            if (! is_int($entry['size']) || $entry['size'] < 1) {
                throw new RuntimeException("installers[{$idx}].size 必须是 >= 1 的整数");
            }
            if (! is_string($entry['sha256']) || ! preg_match('/^[0-9a-f]{64}$/D', $entry['sha256'])) {
                throw new RuntimeException("installers[{$idx}].sha256 必须是 64 位小写十六进制");
            }
            if (! is_string($entry['signature_ref']) || trim($entry['signature_ref']) === '') {
                throw new RuntimeException("installers[{$idx}].signature_ref 不能为空");
            }

            if (array_key_exists('platform_signature', $entry)) {
                $ps = $entry['platform_signature'];
                if (! is_array($ps) || array_is_list($ps)) {
                    throw new RuntimeException("installers[{$idx}].platform_signature 必须是对象");
                }
                foreach (array_keys($ps) as $pk) {
                    if (! in_array($pk, ['type', 'publisher'], true)) {
                        throw new RuntimeException("installers[{$idx}].platform_signature 存在未知字段: {$pk}");
                    }
                }
                if (isset($ps['type']) && (! is_string($ps['type']) || ! in_array($ps['type'], self::ALLOWED_PLATFORM_SIG_TYPES, true))) {
                    throw new RuntimeException("installers[{$idx}].platform_signature.type 非法");
                }
                if (isset($ps['publisher']) && ! is_string($ps['publisher'])) {
                    throw new RuntimeException("installers[{$idx}].platform_signature.publisher 必须是字符串");
                }
            }
        }
    }

    private function filenameMatchesInstallerKind(string $filename, string $kind): bool
    {
        $lower = strtolower($filename);
        if ($kind === 'tgz') {
            return str_ends_with($lower, '.tgz') || str_ends_with($lower, '.tar.gz');
        }

        return str_ends_with($lower, '.'.$kind);
    }

    /**
     * @return array{keys: list<string>, artifacts: list<string>}
     */
    private function validateBundleRevocations(mixed $rev): array
    {
        if (! is_array($rev) || array_is_list($rev)) {
            throw new RuntimeException('revocations 必须是对象');
        }
        $allowed = ['keys', 'artifacts'];
        foreach (array_keys($rev) as $k) {
            if (! in_array($k, $allowed, true)) {
                throw new RuntimeException("revocations 包含未知字段: {$k}");
            }
        }
        foreach ($allowed as $req) {
            if (! array_key_exists($req, $rev) || ! is_array($rev[$req]) || ! array_is_list($rev[$req])) {
                throw new RuntimeException("revocations.{$req} 必须是数组");
            }
        }

        $seenKeys = [];
        foreach ($rev['keys'] as $k) {
            if (! is_string($k) || ! preg_match('/^[0-9a-f]{8}$/D', $k) || isset($seenKeys[$k])) {
                throw new RuntimeException('revocations.keys 包含非法或重复 key_id');
            }
            $seenKeys[$k] = true;
        }

        $seenArtifacts = [];
        foreach ($rev['artifacts'] as $a) {
            if (! is_string($a) || ! preg_match('/^[0-9a-f]{64}$/D', $a) || isset($seenArtifacts[$a])) {
                throw new RuntimeException('revocations.artifacts 包含非法或重复 sha256');
            }
            $seenArtifacts[$a] = true;
        }

        return ['keys' => $rev['keys'], 'artifacts' => $rev['artifacts']];
    }

    private function validateInteropRecord(mixed $interop): void
    {
        if (! is_array($interop) || array_is_list($interop)) {
            throw new RuntimeException('interop_record 必须是对象');
        }
        foreach (array_keys($interop) as $k) {
            if (! in_array($k, ['matrix_id', 'verified_at', 'notes'], true)) {
                throw new RuntimeException("interop_record 存在未知字段: {$k}");
            }
        }
        if (isset($interop['matrix_id']) && (! is_string($interop['matrix_id']) || trim($interop['matrix_id']) === '')) {
            throw new RuntimeException('interop_record.matrix_id 必须是非空字符串');
        }
        if (isset($interop['verified_at'])) {
            $this->parseRfc3339($interop['verified_at'], 'interop_record.verified_at');
        }
        if (isset($interop['notes']) && ! is_string($interop['notes'])) {
            throw new RuntimeException('interop_record.notes 必须是字符串');
        }
    }

    private function validateMigration(mixed $migration): void
    {
        if (! is_array($migration) || array_is_list($migration)) {
            throw new RuntimeException('migration 必须是对象');
        }
        foreach (array_keys($migration) as $k) {
            if (! in_array($k, ['required', 'irreversible', 'min_from_version', 'guide_url'], true)) {
                throw new RuntimeException("migration 存在未知字段: {$k}");
            }
        }
        if (! array_key_exists('required', $migration) || ! is_bool($migration['required'])
            || ! array_key_exists('irreversible', $migration) || ! is_bool($migration['irreversible'])) {
            throw new RuntimeException('migration 必须包含布尔字段 required 与 irreversible');
        }
        if (isset($migration['min_from_version']) && ! is_string($migration['min_from_version'])) {
            throw new RuntimeException('migration.min_from_version 必须是字符串');
        }
        if (isset($migration['guide_url']) && ! is_string($migration['guide_url'])) {
            throw new RuntimeException('migration.guide_url 必须是字符串');
        }
    }

    /**
     * 禁止同一 (edition, target, release_version) 静默替换 recommended / optional_packages / installers。
     *
     * @param  array<string, mixed>  $doc
     */
    private function assertImmutableBundleVersionBinding(string $edition, string $targetKey, string $releaseVersion, array $doc): void
    {
        $prev = BundleManifest::where('edition', $edition)
            ->where('target_key', $targetKey)
            ->where('release_version', $releaseVersion)
            ->orderByDesc('sequence')
            ->first();

        if ($prev === null) {
            return;
        }

        $prevRec = json_decode((string) $prev->recommended_json, true);
        $prevOpt = $prev->optional_packages_json !== null ? json_decode((string) $prev->optional_packages_json, true) : null;
        $prevInst = json_decode((string) $prev->installers_json, true);

        $currOpt = $doc['optional_packages'] ?? null;

        if ($this->canonicalizeForCompare($prevRec) !== $this->canonicalizeForCompare($doc['recommended'])
            || $this->canonicalizeForCompare($prevOpt) !== $this->canonicalizeForCompare($currOpt)
            || $this->canonicalizeForCompare($prevInst) !== $this->canonicalizeForCompare($doc['installers'])) {
            throw new ConflictHttpException(
                "禁止同版本同目标静默替包: {$edition}@{$releaseVersion} ({$targetKey})"
            );
        }
    }

    private function canonicalizeForCompare(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(fn ($item) => $this->canonicalizeForCompare($item), $value);
        }
        ksort($value);
        foreach ($value as $k => $v) {
            $value[$k] = $this->canonicalizeForCompare($v);
        }

        return $value;
    }

    /**
     * 绑定 recommended 与 optional_packages 到实际已登记的 PackageIndex / PackageCandidate 记录。
     *
     * @param  array<string, mixed>  $doc
     * @return array{recommended: array<string, PackageCandidate>, optional: array<string, PackageCandidate>}
     */
    private function resolveAndVerifyRegisteredCandidates(array $doc, string $bundleTargetKey): array
    {
        $channel = $doc['channel'];
        $bundleRevokedArtifacts = array_flip($doc['revocations']['artifacts']);
        $allowedCandChannels = $this->allowedChannelsForBundle($channel);

        $revokedKeys = $doc['revocations']['keys'];
        $bundleTarget = $doc['target'];
        $resolveGroup = function (array $pkgMap, string $groupName) use ($revokedKeys, $channel, $bundleTarget, $bundleTargetKey, $bundleRevokedArtifacts, $allowedCandChannels): array {
            $resolved = [];
            foreach ($pkgMap as $pkgName => $spec) {
                if (isset($bundleRevokedArtifacts[strtolower($spec['sha256'])])) {
                    throw new RuntimeException("{$groupName}.{$pkgName} 引用的产物摘要已被列入 bundle 撤销列表");
                }

                $pkgIndex = $this->packageIndexService->getLatestIndex($pkgName, $channel);
                if ($pkgIndex === null) {
                    throw new RuntimeException("缺少已登记的产品候选索引: {$pkgName}@{$channel}");
                }

                if (in_array($pkgIndex->key_id, $revokedKeys, true)) {
                    throw new RuntimeException("{$pkgName} 索引签名密钥已被当前 bundle 撤销");
                }

                $cand = PackageCandidate::where('package_index_id', $pkgIndex->id)
                    ->where('package', $pkgName)
                    ->where('build_id', $spec['build_id'])
                    ->first();

                if ($cand === null) {
                    throw new RuntimeException("{$groupName}.{$pkgName} 引用的候选未在最新有效索引中登记: {$spec['build_id']}");
                }

                if ($cand->version !== $spec['version']) {
                    throw new RuntimeException(
                        "{$groupName}.{$pkgName} 版本不匹配: 清单 {$spec['version']} != 已登记 {$cand->version}"
                    );
                }

                if (! hash_equals(strtolower($cand->sha256), strtolower($spec['sha256']))) {
                    throw new RuntimeException("{$groupName}.{$pkgName} 产物 sha256 与已登记候选不一致");
                }

                if (! hash_equals(strtolower($cand->manifest_sha256), strtolower($spec['manifest_sha256']))) {
                    throw new RuntimeException("{$groupName}.{$pkgName} 清单 manifest_sha256 与已登记候选不一致");
                }

                $isPlatformIndependent = $cand->platform_independent
                    && $cand->target_os === 'any'
                    && $cand->target_arch === 'all';

                if (! $isPlatformIndependent && ! $this->candidateTargetMatchesBundle($cand, $bundleTarget)) {
                    throw new RuntimeException(
                        "{$groupName}.{$pkgName} 候选目标（{$this->targetIdentityKeyFromCandidate($cand)}）与 bundle 目标（{$bundleTargetKey}）不匹配"
                    );
                }

                if (! in_array($cand->channel, $allowedCandChannels, true)) {
                    throw new RuntimeException("{$groupName}.{$pkgName} 候选通道 {$cand->channel} 不允许进入 {$channel} bundle");
                }

                if ($cand->paused) {
                    throw new RuntimeException("{$groupName}.{$pkgName} 候选已熔断（paused），拒绝发布");
                }

                $pkgRevokedArtifacts = array_flip($pkgIndex->revocations()['artifacts']);
                if ($cand->revoked || isset($pkgRevokedArtifacts[strtolower($cand->sha256)])) {
                    throw new RuntimeException("{$groupName}.{$pkgName} 候选已撤销（revoked），拒绝发布");
                }

                $resolved[$pkgName] = $cand;
            }

            return $resolved;
        };

        $recommended = $resolveGroup($doc['recommended'], 'recommended');
        $optional = isset($doc['optional_packages'])
            ? $resolveGroup($doc['optional_packages'], 'optional_packages')
            : [];

        return ['recommended' => $recommended, 'optional' => $optional];
    }

    /**
     * 校验 bundle 推荐集合及选配项的依赖闭包、协议区间、能力子集与 min_updater_version。
     *
     * @param  array<string, PackageCandidate>  $recommended
     * @param  array<string, PackageCandidate>  $optional
     */
    private function verifyBundleDependencies(array $recommended, array $optional): void
    {
        $updater = $recommended['mynet-updater'] ?? null;
        if ($updater === null) {
            throw new RuntimeException('依赖无解：recommended 缺少 mynet-updater');
        }

        $all = $recommended + $optional;

        // 1. 校验每个包的 install.min_updater_version
        foreach ($all as $pkgName => $cand) {
            $install = json_decode((string) $cand->install_json, true);
            $minUpdater = is_array($install) ? ($install['min_updater_version'] ?? null) : null;
            if (! is_string($minUpdater) || PackageContractV2::compareVersions($updater->version, $minUpdater) < 0) {
                throw new RuntimeException(
                    "依赖无解：{$pkgName} 要求 min_updater_version>={$minUpdater}，但 recommended.mynet-updater 为 {$updater->version}"
                );
            }
        }

        // 2. 校验 recommended 内部依赖（必需依赖必须全部在 recommended 内满足；可选依赖若存在于 recommended/optional 则必须兼容）
        foreach ($recommended as $consumerPkg => $consumerCand) {
            $this->assertCandidateRequiresSatisfied($consumerPkg, $consumerCand, $recommended, $all);
        }

        // 3. 校验 optional_packages 依赖（必需依赖必须在 recommended+optional 内满足；可选依赖若存在则必须兼容）
        foreach ($optional as $optPkg => $optCand) {
            $this->assertCandidateRequiresSatisfied($optPkg, $optCand, $all, $all);
        }
    }

    /**
     * @param  array<string, PackageCandidate>  $requiredPool
     * @param  array<string, PackageCandidate>  $optionalPool
     */
    private function assertCandidateRequiresSatisfied(
        string $consumerPkg,
        PackageCandidate $consumerCand,
        array $requiredPool,
        array $optionalPool
    ): void {
        $requires = json_decode((string) $consumerCand->requires_json, true);
        if (! is_array($requires)) {
            throw new RuntimeException("{$consumerPkg} 候选依赖记录损坏");
        }

        foreach ($requires as $depPkg => $reqSpec) {
            if (! is_array($reqSpec)) {
                throw new RuntimeException("{$consumerPkg} 对 {$depPkg} 的依赖记录损坏");
            }
            $isOptional = (bool) ($reqSpec['optional'] ?? false);

            if (! $isOptional) {
                if (! isset($requiredPool[$depPkg])) {
                    throw new RuntimeException("依赖无解：{$consumerPkg} 必需依赖 {$depPkg} 缺失");
                }
                $providerCand = $requiredPool[$depPkg];
            } else {
                if (! isset($optionalPool[$depPkg])) {
                    continue;
                }
                $providerCand = $optionalPool[$depPkg];
            }

            $provides = json_decode((string) $providerCand->provides_json, true);
            if (! is_array($provides)) {
                $provides = [];
            }

            foreach ($reqSpec as $iface => $constraint) {
                if ($iface === 'optional' || $iface === 'condition') {
                    continue;
                }
                if (! isset($provides[$iface]) || ! is_array($provides[$iface])) {
                    throw new RuntimeException("依赖无解：{$consumerPkg} 需要 {$depPkg} 提供接口 {$iface}");
                }
                $provVer = (string) ($provides[$iface]['version'] ?? '');
                $range = (string) ($constraint['range'] ?? '');
                if (! PackageContractV2::matchVersionRange($provVer, $range)) {
                    throw new RuntimeException(
                        "依赖无解：{$consumerPkg} 要求 {$depPkg}.{$iface} 满足 {$range}，实际为 {$provVer}"
                    );
                }

                $reqFeatures = $constraint['features'] ?? [];
                if (is_array($reqFeatures) && $reqFeatures !== []) {
                    $provFeatures = is_array($provides[$iface]['features'] ?? null) ? $provides[$iface]['features'] : [];
                    if (! PackageContractV2::matchCapabilities($provFeatures, $reqFeatures)) {
                        throw new RuntimeException(
                            "依赖无解：{$consumerPkg} 要求 {$depPkg}.{$iface} 具备能力 [".implode(',', $reqFeatures).']'
                        );
                    }
                }
            }
        }
    }

    /**
     * 校验 bundle installers 均已在 releases 表登记且版本、目标、大小、摘要与磁盘文件一致。
     *
     * @param  array<string, mixed>  $doc
     */
    private function verifyBundleInstallers(array $doc): void
    {
        $edition = $doc['edition'];
        $releaseVersion = $doc['release_version'];
        $channel = $doc['channel'];
        $target = $doc['target'];
        $allowedChannels = $this->allowedChannelsForBundle($channel);
        $revokedArtifacts = array_flip($doc['revocations']['artifacts']);

        foreach ($doc['installers'] as $idx => $installer) {
            $file = $installer['file'];
            $sha = strtolower($installer['sha256']);

            if (isset($revokedArtifacts[$sha])) {
                throw new RuntimeException("installers[{$idx}] 产物摘要已被列入 bundle 撤销列表: {$file}");
            }

            if (str_starts_with($installer['url'], '/d/v2/')) {
                $url = BundleInstallerStore::url($edition, $file);
                // OpenWrt 一键安装走原生包，需要额外带上 luci-app-mynet 原生包（它不是
                // mynet-cli_* 命名，但同属 /d/v2/{edition}/installers/{file} 存储）。
                if ($this->isOpenWrtLuciNativeInstaller($doc, $file, (string) $installer['kind'])) {
                    if ($installer['url'] !== $url || $installer['signature_ref'] !== $url.'.sig'
                        || ! BundleInstallerStore::matches($edition, $file, (int) $installer['size'], $sha)) {
                        throw new RuntimeException("bundle 安装器目标或已登记摘要不一致: {$file}");
                    }

                    continue;
                }
                $domain = new ReleaseDomainService;
                $expected = $domain->generateFilename(
                    $edition, $target['os'], $target['arch'], 'v'.$releaseVersion, $installer['kind']
                );
                $allowedFiles = [$expected];
                if (! empty($target['sdk_series'])) {
                    $allowedFiles[] = sprintf(
                        '%s_%s_%s_sdk-%s_v%s.%s',
                        $edition, $target['os'], $target['arch'], $target['sdk_series'], $releaseVersion, $installer['kind']
                    );
                    if (! empty($target['abi'])) {
                        $allowedFiles[] = sprintf(
                            '%s_%s_%s_sdk-%s_%s_v%s.%s',
                            $edition, $target['os'], $target['arch'], $target['sdk_series'], $target['abi'], $releaseVersion, $installer['kind']
                        );
                    }
                } elseif (! empty($target['abi'])) {
                    $allowedFiles[] = sprintf(
                        '%s_%s_%s_%s_v%s.%s',
                        $edition, $target['os'], $target['arch'], $target['abi'], $releaseVersion, $installer['kind']
                    );
                }
                if (! in_array($file, $allowedFiles, true) || $installer['url'] !== $url || $installer['signature_ref'] !== $url.'.sig'
                    || ! BundleInstallerStore::matches($edition, $file, (int) $installer['size'], $sha)) {
                    throw new RuntimeException("bundle 安装器目标或已登记摘要不一致: {$file}");
                }

                continue;
            }

            $release = Release::active()
                ->where('product', $edition)
                ->where('filename', $file)
                ->first();

            if ($release === null) {
                throw new RuntimeException("bundle 引用的安装器未在 releases 表登记: {$file}");
            }

            if (PackageContractV2::compareVersions((string) $release->version, $releaseVersion) !== 0) {
                throw new RuntimeException(
                    "bundle 安装器 {$file} 版本（{$release->version}）与 release_version（{$releaseVersion}）不一致"
                );
            }

            if ($release->platform !== $target['os'] || $release->arch !== $target['arch']) {
                throw new RuntimeException(
                    "bundle 安装器 {$file} 目标（{$release->platform}/{$release->arch}）与 bundle 目标（{$target['os']}/{$target['arch']}）不一致"
                );
            }

            if (! in_array((string) $release->channel, $allowedChannels, true)) {
                throw new RuntimeException(
                    "bundle 安装器 {$file} 通道（{$release->channel}）不允许进入 {$channel} bundle"
                );
            }

            if ($release->paused) {
                throw new RuntimeException("bundle 安装器 {$file} 已熔断（paused），拒绝发布");
            }

            if (! hash_equals(strtolower((string) $release->sha256), $sha)) {
                throw new RuntimeException("bundle 安装器 sha256 与 releases 记录不一致: {$file}");
            }

            if ((int) $release->file_size !== (int) $installer['size']) {
                throw new RuntimeException("bundle 安装器 size 与 releases 记录不一致: {$file}");
            }

            if (empty($release->file_path) || ! Storage::disk('local')->exists($release->file_path)) {
                throw new RuntimeException("bundle 引用的安装器在存储盘缺失: {$file}");
            }
        }
    }

    /**
     * OpenWrt 原生包一键安装的额外 installer：luci-app-mynet 的 ipk/apk。
     *
     * 它不属于 mynet-cli 的命名规则（mynet-cli_...），但必须能随 bundle 清单一起
     * 被解析/校验/下载，否则一键安装装完没有 LuCI 界面可打开。
     */
    private function isOpenWrtLuciNativeInstaller(array $doc, string $file, string $kind): bool
    {
        if (($doc['edition'] ?? '') !== 'mynet-cli' || ($doc['target']['os'] ?? '') !== 'openwrt') {
            return false;
        }
        $series = (string) ($doc['target']['sdk_series'] ?? '');
        if ($series === '') {
            return false;
        }
        $expectedKind = $series === '25.12' ? 'apk' : 'ipk';
        if ($kind !== $expectedKind) {
            return false;
        }

        return preg_match('/^luci-app-mynet[-_][A-Za-z0-9._-]+\.'.preg_quote($expectedKind, '/').'$/', $file) === 1;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{os: string, arch: string, libc: ?string, sdk_series: ?string, abi: ?string}
     */
    private function validateBundleTargetQuery(string $edition, array $filters): array
    {
        $os = isset($filters['os']) && trim((string) $filters['os']) !== ''
            ? strtolower(trim((string) $filters['os']))
            : null;
        $arch = isset($filters['arch']) && trim((string) $filters['arch']) !== ''
            ? strtolower(trim((string) $filters['arch']))
            : null;
        $libc = isset($filters['libc']) && trim((string) $filters['libc']) !== ''
            ? strtolower(trim((string) $filters['libc']))
            : null;
        $sdkSeries = isset($filters['sdk_series']) && trim((string) $filters['sdk_series']) !== ''
            ? trim((string) $filters['sdk_series'])
            : null;
        $abi = isset($filters['abi']) && trim((string) $filters['abi']) !== ''
            ? strtolower(trim((string) $filters['abi']))
            : null;

        if ($os === null || $arch === null) {
            throw new InvalidArgumentException('查询 bundle-manifest 必须指定 os 与 arch 参数');
        }

        $rules = self::EDITION_RULES[$edition];
        if (! in_array($os, $rules['platforms'], true)) {
            throw new InvalidArgumentException("edition {$edition} 不支持目标平台 os={$os}");
        }

        $validMatrix = PackageIndexService::validTargetCombinations();
        if (! isset($validMatrix[$os]) || ! in_array($arch, $validMatrix[$os], true)) {
            throw new InvalidArgumentException("非法目标组合: {$os}/{$arch}");
        }

        if ($libc !== null && ! in_array($libc, PackageIndexService::ALLOWED_LIBCS, true)) {
            throw new InvalidArgumentException("非法目标 libc: {$libc}");
        }
        if ($sdkSeries !== null && ! preg_match('/^[0-9]+\.[0-9]+$/D', $sdkSeries)) {
            throw new InvalidArgumentException("非法目标 sdk_series: {$sdkSeries}");
        }
        if ($abi !== null && ! preg_match('/^[a-z0-9][a-z0-9._-]{1,63}$/D', $abi)) {
            throw new InvalidArgumentException("非法目标 abi: {$abi}");
        }

        return [
            'os' => $os,
            'arch' => $arch,
            'libc' => $libc,
            'sdk_series' => $sdkSeries,
            'abi' => $abi,
        ];
    }

    /**
     * @param  array{os: string, arch: string, libc: ?string, sdk_series: ?string, abi: ?string}  $filters
     */
    private function resolveUniqueTargetKey(
        string $edition,
        string $channel,
        array $filters,
        bool $onlyUnpaused = false,
        ?int $sequence = null,
        ?string $releaseVersion = null
    ): ?string {
        $q = BundleManifest::active()
            ->forEdition($edition)
            ->forChannel($channel)
            ->where('target_os', $filters['os'])
            ->where('target_arch', $filters['arch']);

        if ($filters['libc'] !== null) {
            $q->where('target_libc', $filters['libc']);
        }
        if ($filters['sdk_series'] !== null) {
            $q->where('target_sdk_series', $filters['sdk_series']);
        }
        if ($filters['abi'] !== null) {
            $q->where('target_abi', $filters['abi']);
        }
        if ($onlyUnpaused) {
            $q->where('paused', false);
        }
        if ($sequence !== null) {
            $q->where('sequence', $sequence);
        }
        if ($releaseVersion !== null) {
            $q->where('release_version', $releaseVersion);
        }

        $targetKeys = $q->select('target_key')->distinct()->pluck('target_key')->all();
        if ($targetKeys === []) {
            return null;
        }
        if (count($targetKeys) > 1) {
            throw new InvalidArgumentException(
                '目标筛选命中多个不同目标，请补充 libc、sdk_series 或 abi 参数精确指定'
            );
        }

        return (string) $targetKeys[0];
    }

    private function normalizeBundleChannel(?string $channel): string
    {
        if ($channel === null || trim($channel) === '') {
            return 'stable';
        }
        $ch = strtolower(trim($channel));
        if (! in_array($ch, PackageIndexService::ALLOWED_CHANNELS, true)) {
            throw new InvalidArgumentException("非法通道参数: {$channel}（仅支持 stable/beta/dev）");
        }

        return $ch;
    }

    /**
     * @return list<string>
     */
    private function allowedChannelsForBundle(string $channel): array
    {
        return match ($channel) {
            'dev' => ['stable', 'beta', 'dev'],
            'beta' => ['stable', 'beta'],
            default => ['stable'],
        };
    }

    /**
     * @param  array<string, mixed>  $target
     */
    private function targetIdentityKey(array $target): string
    {
        return implode('|', [
            (string) ($target['os'] ?? ''),
            (string) ($target['arch'] ?? ''),
            (string) ($target['libc'] ?? ''),
            (string) ($target['sdk_series'] ?? ''),
            (string) ($target['abi'] ?? ''),
            ! empty($target['platform_independent']) ? '1' : '0',
        ]);
    }

    private function targetIdentityKeyFromCandidate(PackageCandidate $row): string
    {
        return implode('|', [
            (string) $row->target_os,
            (string) $row->target_arch,
            (string) ($row->target_libc ?? ''),
            (string) ($row->target_sdk_series ?? ''),
            (string) ($row->target_abi ?? ''),
            $row->platform_independent ? '1' : '0',
        ]);
    }

    /**
     * 判断候选目标是否兼容 bundle 目标：
     * os/arch/libc/sdk_series 必须精确一致；
     * 候选若未限定 abi（ABI 无关的 Go/musl 二进制包）可兼容同平台任意具体 abi，
     * 若候选显式声明了 abi 则必须与 bundle 目标 abi 完全一致。
     *
     * @param  array<string, mixed>  $bundleTarget
     */
    private function candidateTargetMatchesBundle(PackageCandidate $cand, array $bundleTarget): bool
    {
        if ((string) $cand->target_os !== (string) ($bundleTarget['os'] ?? '')) {
            return false;
        }
        if ((string) $cand->target_arch !== (string) ($bundleTarget['arch'] ?? '')) {
            return false;
        }
        if ((string) ($cand->target_libc ?? '') !== (string) ($bundleTarget['libc'] ?? '')) {
            return false;
        }
        if ((string) ($cand->target_sdk_series ?? '') !== (string) ($bundleTarget['sdk_series'] ?? '')) {
            return false;
        }
        $candAbi = (string) ($cand->target_abi ?? '');
        $bundleAbi = (string) ($bundleTarget['abi'] ?? '');

        return $candAbi === '' || $candAbi === $bundleAbi;
    }

    private function parseRfc3339(mixed $value, string $field): DateTimeImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            throw new RuntimeException("{$field} 必须是 RFC3339 时间字符串");
        }
        $dt = DateTimeImmutable::createFromFormat(DateTimeImmutable::ATOM, $value)
            ?: DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.uP', $value);
        if ($dt === false || DateTimeImmutable::getLastErrors() !== false) {
            throw new RuntimeException("{$field} 不是合法的 RFC3339 时间: {$value}");
        }

        return $dt;
    }

    private function bundleFilesValid(BundleManifest $record): bool
    {
        $disk = Storage::disk('local');
        if (empty($record->sig_path) || ! $disk->exists($record->sig_path)) {
            Log::warning('BundleManifest skipped due to missing signature file', [
                'edition' => $record->edition,
                'channel' => $record->channel,
                'sequence' => $record->sequence,
            ]);

            return false;
        }
        $sig = $disk->get($record->sig_path);
        if (! is_string($sig) || ! hash_equals(trim($record->signature), trim($sig))) {
            Log::warning('BundleManifest skipped due to signature mismatch on disk', [
                'edition' => $record->edition,
                'channel' => $record->channel,
                'sequence' => $record->sequence,
            ]);

            return false;
        }
        if (empty($record->file_path) || ! $disk->exists($record->file_path)) {
            Log::warning('BundleManifest skipped due to missing storage file', [
                'edition' => $record->edition,
                'channel' => $record->channel,
                'sequence' => $record->sequence,
                'file_path' => $record->file_path,
            ]);

            return false;
        }
        $raw = (string) $disk->get($record->file_path);
        if (! hash_equals(strtolower($record->manifest_sha256), hash('sha256', $raw))) {
            Log::warning('BundleManifest skipped due to sha256 mismatch', [
                'edition' => $record->edition,
                'channel' => $record->channel,
                'sequence' => $record->sequence,
            ]);

            return false;
        }

        return true;
    }

    // =========================================================================
    // 旧链路内部辅助方法
    // =========================================================================

    private function verifyReferencedReleases(string $product, string $version, array $components): void
    {
        $desktopPlatforms = $components['desktop_shell']['platforms'] ?? null;
        if (! is_array($desktopPlatforms) || $desktopPlatforms === []) {
            throw new RuntimeException('manifest 缺少 components.desktop_shell.platforms');
        }

        foreach ($desktopPlatforms as $platformKey => $meta) {
            if (! is_array($meta)) {
                throw new RuntimeException("manifest desktop_shell.platforms.{$platformKey} 格式无效");
            }
            $installerFile = trim((string) ($meta['installer_file'] ?? ''));
            $installerSha = strtolower(trim((string) ($meta['installer_sha256'] ?? '')));
            if ($installerFile === '' || ! preg_match('/^[0-9a-f]{64}$/', $installerSha)) {
                throw new RuntimeException("manifest desktop_shell.platforms.{$platformKey} 缺少合法的 installer_file 或 installer_sha256");
            }

            $release = Release::active()
                ->where('product', $product)
                ->where('version', $version)
                ->where('filename', $installerFile)
                ->first();

            if ($release === null) {
                throw new RuntimeException("manifest 引用的产物未在 releases 表登记: {$installerFile}");
            }
            if (! hash_equals(strtolower((string) $release->sha256), $installerSha)) {
                throw new RuntimeException("manifest 产物 sha256 与 releases 记录不一致: {$installerFile}");
            }
            if (empty($release->file_path) || ! Storage::disk('local')->exists($release->file_path)) {
                throw new RuntimeException("manifest 引用的产物在存储盘缺失: {$installerFile}");
            }
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function verifyTipsKbGate(array $components): array
    {
        $kb = $components['tips_kb'] ?? null;
        if (! is_array($kb)) {
            throw new RuntimeException('manifest 缺少 components.tips_kb 段');
        }
        $kbVersion = trim((string) ($kb['version'] ?? ''));
        $kbSha = strtolower(trim((string) ($kb['sha256'] ?? '')));
        if ($kbVersion === '' || ! preg_match('/^[0-9a-f]{64}$/', $kbSha)) {
            throw new RuntimeException('manifest components.tips_kb 缺少合法的 version 或 sha256');
        }

        $artifact = KbController::resolveArtifact($kbVersion);
        if ($artifact === null) {
            throw new RuntimeException("tips-kb 门禁失败：CTL 未找到版本 {$kbVersion} 对应的 tips-kb.json");
        }
        if (! hash_equals(strtolower($artifact['sha256']), $kbSha)) {
            throw new RuntimeException("tips-kb 门禁失败：版本 {$kbVersion} 的 sha256 与 CTL 实际产物不一致");
        }

        return [$kbVersion, $kbSha];
    }

    private function manifestFilesValid(ReleaseManifest $record): bool
    {
        if (empty($record->file_path) || ! Storage::disk('local')->exists($record->file_path)) {
            Log::warning('ReleaseManifest skipped due to missing storage file', [
                'product' => $record->product,
                'version' => $record->version,
                'file_path' => $record->file_path,
            ]);

            return false;
        }
        $raw = (string) Storage::disk('local')->get($record->file_path);
        if (! hash_equals(strtolower($record->manifest_sha256), hash('sha256', $raw))) {
            Log::warning('ReleaseManifest skipped due to sha256 mismatch', [
                'product' => $record->product,
                'version' => $record->version,
            ]);

            return false;
        }

        return true;
    }

    private function compareVersionDesc(string $a, string $b): int
    {
        $clean = fn (string $v) => ltrim($v, 'v');
        $cmp = version_compare($clean($b), $clean($a));
        if ($cmp !== 0) {
            return $cmp;
        }

        return strcmp($b, $a);
    }
}
