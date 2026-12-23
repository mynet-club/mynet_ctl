<?php

namespace App\Services\Manifest;

use App\Domain\Release\Services\PackageContractV2;
use App\Domain\Release\Services\ReleaseDomainService;
use App\Models\PackageCandidate;
use App\Models\PackageIndex;
use DateTimeImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * PackageIndexService (PU07)
 *
 * 负责 v2.1 小包多版本候选索引（package-index-v2.schema.json）的：
 *   - 原始字节 Ed25519 验签（域隔离 mynet-index-v2）与严格 JSON/Schema 校验
 *   - 单调递增 sequence 持久化、幂等重传与同序号异内容/回退冲突拦截
 *   - 同产品同版本同目标与 build_id 不可变绑定校验（禁止静默换包）
 *   - 严格通道隔离（stable 禁止混入 beta/dev 或预发布版本）
 *   - 多版本历史候选与精确目标过滤（os/arch/libc/sdk_series/abi/platform_independent）
 */
class PackageIndexService
{
    public const ALLOWED_CHANNELS = ['stable', 'beta', 'dev'];

    public const PLATFORM_INDEPENDENT_PACKAGES = ['mynet-gui', 'luci-app-mynet'];

    public const ALLOWED_LIBCS = ['glibc', 'musl', 'msvc', 'darwin', 'bsd', 'none'];

    /**
     * 内置受信任的发布 Ed25519 公钥（与 ReleaseManifestService / mynet_agent 对齐）。
     */
    public const TRUSTED_PUBLIC_KEYS = ReleaseManifestService::TRUSTED_PUBLIC_KEYS;

    /**
     * 注册并持久化一份经过 Ed25519 签名的 package-index-v2 索引。
     *
     * @param  array<string, mixed>  $data
     * @return array{index: PackageIndex, idempotent: bool}
     */
    public function register(array $data, UploadedFile $indexFile, ?UploadedFile $signatureFile = null): array
    {
        $rawBytes = file_get_contents($indexFile->getRealPath());
        if ($rawBytes === false || $rawBytes === '') {
            throw new RuntimeException('package-index 内容为空或不可读');
        }

        $signature = '';
        if ($signatureFile !== null) {
            $sigBytes = file_get_contents($signatureFile->getRealPath());
            $signature = $sigBytes !== false ? trim($sigBytes) : '';
        } elseif (isset($data['signature'])) {
            $signature = trim((string) $data['signature']);
        }
        if ($signature === '') {
            throw new RuntimeException('缺少 package-index 的 Ed25519 签名（signature 或 signature_file）');
        }

        // 1. 先按原始字节验签（禁止重序列化验签）
        PackageContractV2::verifyRawSignature(
            PackageContractV2::DOMAIN_PKG_INDEX,
            $rawBytes,
            $signature,
            $this->trustedPublicKeys()
        );
        $sigParts = explode(':', $signature, 3);
        $sigKeyId = $sigParts[1];

        // 2. 严格 JSON 重复键与 schema 2 结构校验
        $doc = $this->validatePackageIndexRaw($rawBytes, $sigKeyId);

        $package = $doc['package'];
        $channel = $doc['channel'];
        $sequence = $doc['sequence'];

        // 请求元数据（如显式传入）必须与已签索引内容一致
        if (isset($data['package']) && trim((string) $data['package']) !== '' && trim((string) $data['package']) !== $package) {
            throw new RuntimeException("请求 package（{$data['package']}）与签名索引 package（{$package}）不一致");
        }
        if (isset($data['channel']) && trim((string) $data['channel']) !== '' && trim((string) $data['channel']) !== $channel) {
            throw new RuntimeException("请求 channel（{$data['channel']}）与签名索引 channel（{$channel}）不一致");
        }

        $indexSha256 = hash('sha256', $rawBytes);

        return DB::transaction(function () use ($doc, $package, $channel, $sequence, $indexSha256, $signature, $rawBytes, $data) {
            // 同一产品的各通道共享构建绑定。在首次读取历史前取得行写锁，覆盖首次并发上传。
            DB::table('package_index_locks')->upsert([['package' => $package]], ['package'], ['package']);
            // 3. 同序号幂等 / 同序号异内容冲突 / 序号回退拒绝
            $existingSameSeq = PackageIndex::where('package', $package)
                ->where('channel', $channel)
                ->where('sequence', $sequence)
                ->first();

            if ($existingSameSeq !== null) {
                if (hash_equals(strtolower($existingSameSeq->index_sha256), strtolower($indexSha256))
                    && hash_equals(trim($existingSameSeq->signature), $signature)) {
                    return ['index' => $existingSameSeq, 'idempotent' => true];
                }

                throw new ConflictHttpException(
                    "package-index {$package}@{$channel}#{$sequence} 已存在且内容或签名不一致，拒绝覆盖"
                );
            }

            $maxSequence = (int) (PackageIndex::where('package', $package)
                ->where('channel', $channel)
                ->max('sequence') ?? 0);

            if ($sequence < $maxSequence) {
                throw new ConflictHttpException(
                    "package-index {$package}@{$channel} 序号回退（请求 {$sequence} < 已持久化最高序号 {$maxSequence}），拒绝登记"
                );
            }

            // 4. 跨序号不可变绑定校验：同一产品已发布的 build_id 或 (version, target) 禁止静默换包
            $this->assertImmutableBindingsAcrossHistory($package, $doc['candidates']);

            $filePath = "package-indexes/{$package}/{$channel}/seq-{$sequence}/manifest.json";
            $sigPath = "package-indexes/{$package}/{$channel}/seq-{$sequence}/manifest.json.sig";

            $index = PackageIndex::create([
                'package' => $package,
                'channel' => $channel,
                'sequence' => $sequence,
                'key_id' => $doc['key_id'],
                'issued_at' => new DateTimeImmutable($doc['issued_at']),
                'expires_at' => new DateTimeImmutable($doc['expires_at']),
                'index_sha256' => $indexSha256,
                'signature' => $signature,
                'file_path' => $filePath,
                'sig_path' => $sigPath,
                'revocations_json' => json_encode($doc['revocations'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'candidate_count' => count($doc['candidates']),
                'uploaded_by' => $data['uploaded_by'] ?? null,
                'status' => 1,
            ]);

            foreach ($doc['candidates'] as $cand) {
                $target = $cand['target'];
                PackageCandidate::create([
                    'package_index_id' => $index->id,
                    'package' => $package,
                    'index_channel' => $channel,
                    'channel' => $cand['channel'],
                    'sequence' => $sequence,
                    'version' => $cand['version'],
                    'build_id' => $cand['build_id'],
                    'target_os' => $target['os'],
                    'target_arch' => $target['arch'],
                    'target_libc' => $target['libc'] ?? null,
                    'target_sdk_series' => $target['sdk_series'] ?? null,
                    'target_abi' => $target['abi'] ?? null,
                    'platform_independent' => (bool) ($target['platform_independent'] ?? false),
                    'size' => (int) $cand['size'],
                    'unpacked_size' => (int) $cand['unpacked_size'],
                    'url' => $cand['url'],
                    'sha256' => $cand['sha256'],
                    'signature_ref' => $cand['signature_ref'],
                    'manifest_sha256' => $cand['manifest_sha256'],
                    'provides_json' => json_encode($cand['provides'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                    'requires_json' => json_encode($cand['requires'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                    'install_json' => json_encode($cand['install'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                    'paused' => (bool) ($cand['paused'] ?? false),
                    'revoked' => (bool) ($cand['revoked'] ?? false),
                    'published_at' => isset($cand['published_at']) ? new DateTimeImmutable($cand['published_at']) : null,
                ]);
            }

            $disk = Storage::disk('local');
            if (! $disk->put($filePath, $rawBytes) || ! $disk->put($sigPath, $signature."\n")) {
                throw new RuntimeException('索引或签名落盘失败，登记已回滚');
            }

            return ['index' => $index, 'idempotent' => false];
        });
    }

    /**
     * 获取指定 (package, channel) 最高序号且磁盘完整有效的签名索引。
     */
    public function getLatestIndex(string $package, ?string $channel = null): ?PackageIndex
    {
        if (! $this->isLogicalPackage($package)) {
            return null;
        }
        $ch = $this->normalizeChannel($channel);

        // 最高序号损坏时禁止重新发布旧快照，以免重新启用已撤销候选。
        $record = PackageIndex::active()
            ->forPackage($package)
            ->forChannel($ch)
            ->orderByDesc('sequence')
            ->first();

        return $record !== null && $this->indexFileValid($record) ? $record : null;
    }

    /**
     * 按固定 sequence 获取签名索引（用于客户端固定快照重取）。
     */
    public function getIndexBySequence(string $package, int $sequence, ?string $channel = null): ?PackageIndex
    {
        if (! $this->isLogicalPackage($package) || $sequence < 1) {
            return null;
        }
        $ch = $this->normalizeChannel($channel);

        $record = PackageIndex::active()
            ->forPackage($package)
            ->forChannel($ch)
            ->where('sequence', $sequence)
            ->first();

        if ($record === null || ! $this->indexFileValid($record)) {
            return null;
        }

        return $record;
    }

    /**
     * 读取落盘的 package-index 原始字节（与 .sig 严格对应）。
     */
    public function readIndexContent(PackageIndex $record): string
    {
        return (string) Storage::disk('local')->get($record->file_path);
    }

    /**
     * 读取落盘的 package-index .sig 原文。
     */
    public function readSignatureContent(PackageIndex $record): string
    {
        if (Storage::disk('local')->exists($record->sig_path)) {
            return trim((string) Storage::disk('local')->get($record->sig_path))."\n";
        }

        return trim($record->signature)."\n";
    }

    /**
     * 查询多版本历史候选，支持严格通道隔离与精确目标过滤。
     *
     * @param  array{
     *     os?: ?string,
     *     arch?: ?string,
     *     libc?: ?string,
     *     sdk_series?: ?string,
     *     abi?: ?string,
     *     version?: ?string,
     *     include_paused?: bool,
     *     include_revoked?: bool,
     *     limit?: ?int
     * }  $filters
     * @return array<string, mixed>|null
     */
    public function getCandidates(string $package, ?string $channel = null, array $filters = []): ?array
    {
        if (! $this->isLogicalPackage($package)) {
            return null;
        }
        $ch = $this->normalizeChannel($channel);
        $normalizedFilters = $this->validateAndNormalizeTargetFilters($filters);

        $index = $this->getLatestIndex($package, $ch);
        if ($index === null) {
            return null;
        }

        $revocations = $index->revocations();
        $revokedArtifacts = array_flip($revocations['artifacts']);
        $allowedCandidateChannels = $this->allowedCandidateChannels($ch);

        $rows = PackageCandidate::where('package_index_id', $index->id)->get();

        $matched = [];
        foreach ($rows as $row) {
            // 通道隔离纵深防御：stable 绝不混入 beta/dev 或任何预发布版本
            if (! in_array($row->channel, $allowedCandidateChannels, true)) {
                continue;
            }
            if ($ch === 'stable' && $this->isPrereleaseVersion($row->version)) {
                continue;
            }

            $isRevoked = (bool) $row->revoked || isset($revokedArtifacts[strtolower($row->sha256)]);
            if ($isRevoked && ! $normalizedFilters['include_revoked']) {
                continue;
            }
            if ((bool) $row->paused && ! $normalizedFilters['include_paused']) {
                continue;
            }

            if (! $this->candidateMatchesTarget($row, $normalizedFilters)) {
                continue;
            }

            if ($normalizedFilters['version'] !== null) {
                if (PackageContractV2::compareVersions($row->version, $normalizedFilters['version']) !== 0) {
                    continue;
                }
            }

            $matched[] = ['row' => $row, 'revoked' => $isRevoked];
        }

        // 按 SemVer 2.0.0 降序排列（同目标多版本确定性顺序），次序按 build_id 降序决胜
        usort($matched, static function (array $a, array $b): int {
            $cmp = PackageContractV2::compareVersions($b['row']->version, $a['row']->version);
            if ($cmp !== 0) {
                return $cmp;
            }

            return strcmp($b['row']->build_id, $a['row']->build_id);
        });

        $total = count($matched);
        if ($normalizedFilters['limit'] !== null && $normalizedFilters['limit'] > 0) {
            $matched = array_slice($matched, 0, $normalizedFilters['limit']);
        }

        $candidatesOut = array_map(
            static fn (array $item) => $item['row']->toSchemaArray($item['revoked']),
            $matched
        );

        $appliedFilters = array_filter([
            'os' => $normalizedFilters['os'],
            'arch' => $normalizedFilters['arch'],
            'libc' => $normalizedFilters['libc'],
            'sdk_series' => $normalizedFilters['sdk_series'],
            'abi' => $normalizedFilters['abi'],
            'version' => $normalizedFilters['version'],
        ], static fn ($v) => $v !== null);

        return [
            'schema' => PackageContractV2::SCHEMA_VERSION,
            'package' => $index->package,
            'channel' => $index->channel,
            'sequence' => (int) $index->sequence,
            'issued_at' => $index->issued_at->utc()->format('Y-m-d\TH:i:s\Z'),
            'expires_at' => $index->expires_at->utc()->format('Y-m-d\TH:i:s\Z'),
            'key_id' => $index->key_id,
            'index_sha256' => $index->index_sha256,
            'index_signature' => $index->signature,
            'revocations' => $revocations,
            'filters' => $appliedFilters,
            'total' => $total,
            'candidates' => $candidatesOut,
        ];
    }

    /**
     * 导出已注册的 v2.1 逻辑包与各通道最新索引目录。
     *
     * @return array<string, mixed>
     */
    public function getCatalog(): array
    {
        $packages = [];
        foreach (PackageContractV2::LOGICAL_PACKAGES as $pkg) {
            $channels = [];
            foreach (self::ALLOWED_CHANNELS as $ch) {
                $idx = $this->getLatestIndex($pkg, $ch);
                if ($idx === null) {
                    continue;
                }
                $channels[$ch] = [
                    'sequence' => (int) $idx->sequence,
                    'index_sha256' => $idx->index_sha256,
                    'issued_at' => $idx->issued_at->utc()->format('Y-m-d\TH:i:s\Z'),
                    'expires_at' => $idx->expires_at->utc()->format('Y-m-d\TH:i:s\Z'),
                    'key_id' => $idx->key_id,
                    'candidate_count' => (int) $idx->candidate_count,
                    'manifest_url' => "/d/v2/{$pkg}/manifest.json?channel={$ch}",
                    'signature_url' => "/d/v2/{$pkg}/manifest.json.sig?channel={$ch}",
                    'candidates_url' => "/d/v2/{$pkg}/candidates.json?channel={$ch}",
                ];
            }
            $packages[$pkg] = [
                'platform_independent' => in_array($pkg, self::PLATFORM_INDEPENDENT_PACKAGES, true),
                'channels' => $channels,
            ];
        }

        return [
            'schema' => PackageContractV2::SCHEMA_VERSION,
            'generated_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'packages' => $packages,
        ];
    }

    public function isLogicalPackage(string $package): bool
    {
        return in_array($package, PackageContractV2::LOGICAL_PACKAGES, true);
    }

    /**
     * @return array<string, list<string>>
     */
    public static function validTargetCombinations(): array
    {
        return array_merge(ReleaseDomainService::VALID_COMBINATIONS, [
            'any' => ['all'],
        ]);
    }

    /**
     * 严格校验 package-index-v2 原始 JSON 字节（完全对齐 package-index-v2.schema.json）。
     *
     * @return array<string, mixed>
     */
    public function validatePackageIndexRaw(string $rawJson, ?string $expectedSigKeyId = null): array
    {
        PackageContractV2::assertNoDuplicateJsonKeys($rawJson);
        $doc = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($doc) || array_is_list($doc)) {
            throw new RuntimeException('package-index 根必须是 JSON 对象');
        }

        $allowedTop = [
            'schema', 'package', 'channel', 'sequence',
            'issued_at', 'expires_at', 'key_id', 'revocations', 'candidates',
        ];
        foreach (array_keys($doc) as $k) {
            if (! in_array($k, $allowedTop, true)) {
                throw new RuntimeException("package-index 存在未知顶层字段: {$k}");
            }
        }
        foreach ($allowedTop as $req) {
            if (! array_key_exists($req, $doc)) {
                throw new RuntimeException("package-index 缺少必填字段: {$req}");
            }
        }

        if ($doc['schema'] !== PackageContractV2::SCHEMA_VERSION) {
            throw new RuntimeException('package-index 必须为 schema 2');
        }
        if (! is_string($doc['package']) || ! $this->isLogicalPackage($doc['package'])) {
            throw new RuntimeException('package-index 包含未知逻辑产品标识: '.(string) $doc['package']);
        }
        if (! is_string($doc['channel']) || ! in_array($doc['channel'], self::ALLOWED_CHANNELS, true)) {
            throw new RuntimeException('package-index 包含非法通道: '.(string) $doc['channel']);
        }
        if (! is_int($doc['sequence']) || $doc['sequence'] < 1) {
            throw new RuntimeException('package-index sequence 必须是 >= 1 的整数');
        }

        $issuedAt = $this->parseRfc3339($doc['issued_at'], 'issued_at');
        $expiresAt = $this->parseRfc3339($doc['expires_at'], 'expires_at');
        if ($expiresAt <= $issuedAt) {
            throw new RuntimeException('package-index expires_at 必须晚于 issued_at');
        }

        if (! is_string($doc['key_id']) || ! preg_match('/^[0-9a-f]{8}$/D', $doc['key_id'])) {
            throw new RuntimeException('package-index key_id 必须是 8 位小写十六进制');
        }
        if ($expectedSigKeyId !== null && $doc['key_id'] !== $expectedSigKeyId) {
            throw new RuntimeException("package-index key_id（{$doc['key_id']}）与签名 key_id（{$expectedSigKeyId}）不一致");
        }

        $revocations = $this->validateRevocations($doc['revocations']);
        if (in_array($doc['key_id'], $revocations['keys'], true)) {
            throw new RuntimeException("package-index 签名密钥 {$doc['key_id']} 已被列入自身撤销列表");
        }

        if (! is_array($doc['candidates']) || ! array_is_list($doc['candidates'])) {
            throw new RuntimeException('package-index candidates 必须是数组');
        }

        // Associative decoding loses the distinction between [] and {}.
        $wire = json_decode($rawJson, false, 512, JSON_THROW_ON_ERROR);
        if (! is_array($wire->candidates) || ! is_array($wire->revocations->keys ?? null)
            || ! is_array($wire->revocations->artifacts ?? null)) {
            throw new RuntimeException('candidates 和撤销列表必须为数组');
        }
        foreach ($wire->candidates as $item) {
            if (! is_object($item->requires ?? null) || ! is_object($item->provides ?? null)
                || ! is_array($item->install->restart ?? null)) {
                throw new RuntimeException('provides/requires 必须是对象，restart 必须是数组');
            }
            foreach ($item->provides as $definition) {
                $this->validateFeatures($definition);
            }
            foreach ($item->requires as $requirement) {
                if (! is_object($requirement)) {
                    throw new RuntimeException('依赖必须是对象');
                }
                foreach ($requirement as $constraint) {
                    $this->validateFeatures($constraint);
                }
            }
        }
        unset($wire);

        $seenBuildIds = [];
        $seenVersionTargets = [];
        foreach ($doc['candidates'] as $idx => $cand) {
            $validated = $this->validateCandidate($cand, $doc['package'], $doc['channel'], $idx);
            $buildId = $validated['build_id'];
            if (isset($seenBuildIds[$buildId])) {
                throw new RuntimeException("package-index 存在重复 build_id: {$buildId}");
            }
            $seenBuildIds[$buildId] = true;

            $vtKey = $validated['version'].'|'.$this->targetIdentityKey($validated['target']);
            if (isset($seenVersionTargets[$vtKey])) {
                throw new RuntimeException("package-index 同一版本与目标重复声明候选: {$vtKey}");
            }
            $seenVersionTargets[$vtKey] = $buildId;
        }

        return $doc;
    }

    /**
     * @return array{keys: list<string>, artifacts: list<string>}
     */
    private function validateRevocations(mixed $rev): array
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
            if (! is_string($k) || ! preg_match('/^[0-9a-f]{8}$/D', $k)) {
                throw new RuntimeException('revocations.keys 包含非法 key_id');
            }
            if (isset($seenKeys[$k])) {
                throw new RuntimeException("revocations.keys 包含重复项: {$k}");
            }
            $seenKeys[$k] = true;
        }

        $seenArtifacts = [];
        foreach ($rev['artifacts'] as $a) {
            if (! is_string($a) || ! preg_match('/^[0-9a-f]{64}$/D', $a)) {
                throw new RuntimeException('revocations.artifacts 包含非法 sha256');
            }
            if (isset($seenArtifacts[$a])) {
                throw new RuntimeException("revocations.artifacts 包含重复项: {$a}");
            }
            $seenArtifacts[$a] = true;
        }

        return ['keys' => $rev['keys'], 'artifacts' => $rev['artifacts']];
    }

    /**
     * @return array<string, mixed>
     */
    private function validateCandidate(mixed $cand, string $package, string $indexChannel, int $idx): array
    {
        if (! is_array($cand) || array_is_list($cand)) {
            throw new RuntimeException("candidates[{$idx}] 必须是对象");
        }

        $required = [
            'version', 'build_id', 'channel', 'target', 'size', 'unpacked_size',
            'url', 'sha256', 'signature_ref', 'manifest_sha256', 'provides', 'requires', 'install',
        ];
        $allowed = array_merge($required, ['paused', 'revoked', 'published_at']);

        foreach (array_keys($cand) as $k) {
            if (! in_array($k, $allowed, true)) {
                throw new RuntimeException("candidates[{$idx}] 存在未知字段: {$k}");
            }
        }
        foreach ($required as $req) {
            if (! array_key_exists($req, $cand)) {
                throw new RuntimeException("candidates[{$idx}] 缺少必填字段: {$req}");
            }
        }

        $version = $cand['version'];
        if (! is_string($version) || str_starts_with($version, 'v') || str_starts_with($version, 'V')) {
            throw new RuntimeException("candidates[{$idx}].version 必须是不带前导 v 的 SemVer 2.0.0");
        }
        $parsedVer = PackageContractV2::parsePackageVersion($package, $version);

        if (! is_string($cand['build_id']) || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{3,127}$/D', $cand['build_id'])) {
            throw new RuntimeException("candidates[{$idx}].build_id 格式非法");
        }

        $candChannel = $cand['channel'];
        if (! is_string($candChannel) || ! in_array($candChannel, self::ALLOWED_CHANNELS, true)) {
            throw new RuntimeException("candidates[{$idx}].channel 非法");
        }

        // 严格通道隔离：stable 不允许预发布，stable 索引不允许 beta/dev，beta 索引不允许 dev
        $isPrerelease = $parsedVer['prerelease'] !== [];
        if ($candChannel === 'stable' && $isPrerelease) {
            throw new RuntimeException("candidates[{$idx}] 预发布版本 {$version} 禁止标记为 stable 通道");
        }
        if ($indexChannel === 'stable' && ($candChannel !== 'stable' || $isPrerelease)) {
            throw new RuntimeException("candidates[{$idx}] stable 索引禁止混入 {$candChannel} 通道或预发布版本 {$version}");
        }
        if ($indexChannel === 'beta' && $candChannel === 'dev') {
            throw new RuntimeException("candidates[{$idx}] beta 索引禁止混入 dev 通道候选");
        }

        $this->validateTarget($cand['target'], $package, $idx);

        if (! is_int($cand['size']) || $cand['size'] < 1) {
            throw new RuntimeException("candidates[{$idx}].size 必须是 >= 1 的整数");
        }
        if (! is_int($cand['unpacked_size']) || $cand['unpacked_size'] < 1) {
            throw new RuntimeException("candidates[{$idx}].unpacked_size 必须是 >= 1 的整数");
        }
        if (! is_string($cand['url']) || trim($cand['url']) === '') {
            throw new RuntimeException("candidates[{$idx}].url 不能为空");
        }
        if (! is_string($cand['signature_ref']) || trim($cand['signature_ref']) === '') {
            throw new RuntimeException("candidates[{$idx}].signature_ref 不能为空");
        }
        if (! is_string($cand['sha256']) || ! preg_match('/^[0-9a-f]{64}$/D', $cand['sha256'])) {
            throw new RuntimeException("candidates[{$idx}].sha256 必须是 64 位小写十六进制");
        }
        if (! is_string($cand['manifest_sha256']) || ! preg_match('/^[0-9a-f]{64}$/D', $cand['manifest_sha256'])) {
            throw new RuntimeException("candidates[{$idx}].manifest_sha256 必须是 64 位小写十六进制");
        }

        $this->validateProvides($cand['provides'], $idx);
        $this->validateRequires($cand['requires'], $idx);
        $this->validateInstall($cand['install'], $idx);

        if (array_key_exists('paused', $cand) && ! is_bool($cand['paused'])) {
            throw new RuntimeException("candidates[{$idx}].paused 必须是布尔值");
        }
        if (array_key_exists('revoked', $cand) && ! is_bool($cand['revoked'])) {
            throw new RuntimeException("candidates[{$idx}].revoked 必须是布尔值");
        }
        if (array_key_exists('published_at', $cand)) {
            $this->parseRfc3339($cand['published_at'], "candidates[{$idx}].published_at");
        }

        return $cand;
    }

    private function validateTarget(mixed $target, string $package, int $idx): void
    {
        if (! is_array($target) || array_is_list($target)) {
            throw new RuntimeException("candidates[{$idx}].target 必须是对象");
        }
        $allowed = ['os', 'arch', 'libc', 'sdk_series', 'abi', 'platform_independent'];
        foreach (array_keys($target) as $k) {
            if (! in_array($k, $allowed, true)) {
                throw new RuntimeException("candidates[{$idx}].target 包含未知字段: {$k}");
            }
        }
        if (! is_string($target['os'] ?? null) || ! is_string($target['arch'] ?? null)) {
            throw new RuntimeException("candidates[{$idx}].target 缺少 os 或 arch");
        }

        $os = $target['os'];
        $arch = $target['arch'];
        $validMatrix = self::validTargetCombinations();
        if (! isset($validMatrix[$os]) || ! in_array($arch, $validMatrix[$os], true)) {
            throw new RuntimeException("candidates[{$idx}].target 非法平台/架构组合: {$os}/{$arch}");
        }

        $platformIndependent = $target['platform_independent'] ?? false;
        if (array_key_exists('platform_independent', $target) && ! is_bool($target['platform_independent'])) {
            throw new RuntimeException("candidates[{$idx}].target.platform_independent 必须是布尔值");
        }

        if ($os === 'any' || $platformIndependent === true) {
            if ($os !== 'any' || $arch !== 'all' || $platformIndependent !== true) {
                throw new RuntimeException("candidates[{$idx}].target 平台无关声明必须同时为 os=any, arch=all, platform_independent=true");
            }
            if (! in_array($package, self::PLATFORM_INDEPENDENT_PACKAGES, true)) {
                throw new RuntimeException("candidates[{$idx}] 仅允许 mynet-gui 与 luci-app-mynet 声明通用架构，拒绝 {$package}");
            }
        }

        if (isset($target['libc']) && (! is_string($target['libc']) || ! in_array($target['libc'], self::ALLOWED_LIBCS, true))) {
            throw new RuntimeException("candidates[{$idx}].target.libc 非法");
        }
        if (isset($target['sdk_series']) && (! is_string($target['sdk_series']) || ! preg_match('/^[0-9]+\.[0-9]+$/D', $target['sdk_series']))) {
            throw new RuntimeException("candidates[{$idx}].target.sdk_series 格式非法");
        }
        if (isset($target['abi']) && (! is_string($target['abi']) || ! preg_match('/^[a-z0-9][a-z0-9._-]{1,63}$/D', $target['abi']))) {
            throw new RuntimeException("candidates[{$idx}].target.abi 格式非法");
        }
    }

    private function validateFeatures(mixed $spec): void
    {
        if (! is_object($spec) || ! property_exists($spec, 'features')) {
            return;
        }
        if (! is_array($spec->features)) {
            throw new RuntimeException('features 必须是数组');
        }
        $seen = [];
        foreach ($spec->features as $feature) {
            if (! is_string($feature) || ! preg_match('/^[a-z][a-z0-9_.-]{0,63}$/D', $feature) || isset($seen[$feature])) {
                throw new RuntimeException('非法或重复的能力名');
            }
            $seen[$feature] = true;
        }
    }

    private function validateProvides(mixed $provides, int $idx): void
    {
        if (! is_array($provides)) {
            throw new RuntimeException("candidates[{$idx}].provides 必须是对象");
        }
        foreach ($provides as $iface => $spec) {
            if (! is_array($spec) || array_is_list($spec)) {
                throw new RuntimeException("candidates[{$idx}].provides.{$iface} 必须是对象");
            }
            foreach (array_keys($spec) as $k) {
                if (! in_array($k, ['version', 'features'], true)) {
                    throw new RuntimeException("candidates[{$idx}].provides.{$iface} 存在未知字段: {$k}");
                }
            }
            if (! is_string($spec['version'] ?? null)) {
                throw new RuntimeException("candidates[{$idx}].provides.{$iface} 缺少 version");
            }
            PackageContractV2::parseVersion($spec['version'], false);

        }
    }

    private function validateRequires(mixed $requires, int $idx): void
    {
        if (! is_array($requires)) {
            throw new RuntimeException("candidates[{$idx}].requires 必须是对象");
        }
        foreach ($requires as $depPkg => $reqSpec) {
            if (! is_array($reqSpec) || array_is_list($reqSpec)) {
                throw new RuntimeException("candidates[{$idx}].requires.{$depPkg} 必须是对象");
            }
            foreach ($reqSpec as $rk => $rv) {
                if ($rk === 'optional') {
                    if (! is_bool($rv)) {
                        throw new RuntimeException("candidates[{$idx}].requires.{$depPkg}.optional 必须是布尔值");
                    }

                    continue;
                }
                if ($rk === 'condition') {
                    if (! is_string($rv) || ! preg_match('/^[a-z][a-z0-9_.-]{0,63}$/D', $rv)) {
                        throw new RuntimeException("candidates[{$idx}].requires.{$depPkg}.condition 格式非法");
                    }

                    continue;
                }
                if (! is_array($rv) || ! isset($rv['range']) || ! is_string($rv['range'])) {
                    throw new RuntimeException("candidates[{$idx}].requires.{$depPkg}.{$rk} 缺少合法 range");
                }
                foreach (array_keys($rv) as $ck) {
                    if (! in_array($ck, ['range', 'features'], true)) {
                        throw new RuntimeException("candidates[{$idx}].requires.{$depPkg}.{$rk} 存在未知字段: {$ck}");
                    }
                }
                PackageContractV2::matchVersionRange('0.0.0', $rv['range']);
            }
        }
    }

    private function validateInstall(mixed $install, int $idx): void
    {
        if (! is_array($install) || array_is_list($install)) {
            throw new RuntimeException("candidates[{$idx}].install 必须是对象");
        }
        $allowed = ['restart', 'min_updater_version', 'reboot_required'];
        foreach (array_keys($install) as $k) {
            if (! in_array($k, $allowed, true)) {
                throw new RuntimeException("candidates[{$idx}].install 包含未允许字段: {$k}");
            }
        }
        foreach ($allowed as $req) {
            if (! array_key_exists($req, $install)) {
                throw new RuntimeException("candidates[{$idx}].install 缺少必填字段: {$req}");
            }
        }
        if (! is_bool($install['reboot_required']) || ! is_array($install['restart']) || ! array_is_list($install['restart'])) {
            throw new RuntimeException("candidates[{$idx}].install 字段类型错误");
        }
        $seen = [];
        foreach ($install['restart'] as $svc) {
            if (! is_string($svc) || isset($seen[$svc]) || ! in_array($svc, PackageContractV2::ALLOWED_RESTART_SERVICES, true)) {
                throw new RuntimeException("candidates[{$idx}].install.restart 包含未知或重复服务");
            }
            $seen[$svc] = true;
        }
        if (! is_string($install['min_updater_version'])) {
            throw new RuntimeException("candidates[{$idx}].install.min_updater_version 必须是字符串");
        }
        PackageContractV2::parseVersion($install['min_updater_version'], false);
    }

    /**
     * 跨序号校验不可变绑定：
     *   1) 同 (package, build_id) 不得变更 version/sha256/manifest_sha256/target；
     *   2) 同 (package, version, target) 不得静默替换为不同 build_id/sha256/manifest_sha256。
     *
     * @param  list<array<string, mixed>>  $candidates
     */
    private function assertImmutableBindingsAcrossHistory(string $package, array $candidates): void
    {
        if ($candidates === []) {
            return;
        }

        $buildIds = array_values(array_unique(array_column($candidates, 'build_id')));
        $existingByBuild = PackageCandidate::where('package', $package)
            ->whereIn('build_id', $buildIds)
            ->get()
            ->keyBy('build_id');

        $versions = array_values(array_unique(array_column($candidates, 'version')));
        $existingByVersion = PackageCandidate::where('package', $package)
            ->whereIn('version', $versions)
            ->get();

        $existingByVersionTarget = [];
        foreach ($existingByVersion as $row) {
            $vtKey = $row->version.'|'.$this->targetIdentityKeyFromRow($row);
            $existingByVersionTarget[$vtKey] = $row;
        }

        foreach ($candidates as $cand) {
            $buildId = $cand['build_id'];
            $targetKey = $this->targetIdentityKey($cand['target']);

            if ($existingByBuild->has($buildId)) {
                $prev = $existingByBuild->get($buildId);
                if ($prev->version !== $cand['version']
                    || ! hash_equals(strtolower($prev->sha256), strtolower($cand['sha256']))
                    || ! hash_equals(strtolower($prev->manifest_sha256), strtolower($cand['manifest_sha256']))
                    || $this->targetIdentityKeyFromRow($prev) !== $targetKey) {
                    throw new ConflictHttpException(
                        "build_id {$buildId} 绑定冲突：禁止修改已发布构建的 version/target/sha256/manifest_sha256"
                    );
                }
            }

            $vtKey = $cand['version'].'|'.$targetKey;
            if (isset($existingByVersionTarget[$vtKey])) {
                $prev = $existingByVersionTarget[$vtKey];
                if ($prev->build_id !== $buildId
                    || ! hash_equals(strtolower($prev->sha256), strtolower($cand['sha256']))
                    || ! hash_equals(strtolower($prev->manifest_sha256), strtolower($cand['manifest_sha256']))) {
                    throw new ConflictHttpException(
                        "禁止同产品同版本同目标静默换包: {$package}@{$cand['version']} ({$targetKey})"
                    );
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{
     *     os: ?string,
     *     arch: ?string,
     *     libc: ?string,
     *     sdk_series: ?string,
     *     abi: ?string,
     *     version: ?string,
     *     include_paused: bool,
     *     include_revoked: bool,
     *     limit: ?int
     * }
     */
    private function validateAndNormalizeTargetFilters(array $filters): array
    {
        $validMatrix = self::validTargetCombinations();
        $allArches = array_values(array_unique(array_merge(...array_values($validMatrix))));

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
        $version = isset($filters['version']) && trim((string) $filters['version']) !== ''
            ? trim((string) $filters['version'])
            : null;

        if ($os !== null && ! isset($validMatrix[$os])) {
            throw new InvalidArgumentException("非法目标 os: {$os}");
        }
        if ($arch !== null && ! in_array($arch, $allArches, true)) {
            throw new InvalidArgumentException("非法目标 arch: {$arch}");
        }
        if ($os !== null && $arch !== null && ! in_array($arch, $validMatrix[$os], true)) {
            throw new InvalidArgumentException("非法目标组合: {$os}/{$arch}");
        }
        if ($libc !== null && ! in_array($libc, self::ALLOWED_LIBCS, true)) {
            throw new InvalidArgumentException("非法目标 libc: {$libc}");
        }
        if ($sdkSeries !== null && ! preg_match('/^[0-9]+\.[0-9]+$/D', $sdkSeries)) {
            throw new InvalidArgumentException("非法目标 sdk_series: {$sdkSeries}");
        }
        if ($abi !== null && ! preg_match('/^[a-z0-9][a-z0-9._-]{1,63}$/D', $abi)) {
            throw new InvalidArgumentException("非法目标 abi: {$abi}");
        }
        if ($version !== null) {
            PackageContractV2::parseVersion($version, true);
        }

        $limit = null;
        if (isset($filters['limit']) && $filters['limit'] !== '' && $filters['limit'] !== null) {
            $limitInt = filter_var($filters['limit'], FILTER_VALIDATE_INT);
            if ($limitInt === false || $limitInt < 1 || $limitInt > 500) {
                throw new InvalidArgumentException('limit 必须是 1..500 之间的整数');
            }
            $limit = $limitInt;
        }

        return [
            'os' => $os,
            'arch' => $arch,
            'libc' => $libc,
            'sdk_series' => $sdkSeries,
            'abi' => $abi,
            'version' => $version,
            'include_paused' => (bool) ($filters['include_paused'] ?? false),
            'include_revoked' => (bool) ($filters['include_revoked'] ?? false),
            'limit' => $limit,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function candidateMatchesTarget(PackageCandidate $row, array $filters): bool
    {
        if ($row->platform_independent && $row->target_os === 'any' && $row->target_arch === 'all') {
            return true;
        }

        if ($filters['os'] !== null && $row->target_os !== $filters['os']) {
            return false;
        }
        if ($filters['arch'] !== null && $row->target_arch !== $filters['arch']) {
            return false;
        }
        if ($filters['libc'] !== null && $row->target_libc !== $filters['libc']) {
            return false;
        }
        if ($filters['sdk_series'] !== null && $row->target_sdk_series !== $filters['sdk_series']) {
            return false;
        }
        if ($filters['abi'] !== null && $row->target_abi !== $filters['abi']) {
            return false;
        }

        return true;
    }

    private function normalizeChannel(?string $channel): string
    {
        if ($channel === null || trim($channel) === '') {
            return 'stable';
        }
        $ch = strtolower(trim($channel));
        if (! in_array($ch, self::ALLOWED_CHANNELS, true)) {
            throw new InvalidArgumentException("非法通道参数: {$channel}（仅支持 stable/beta/dev）");
        }

        return $ch;
    }

    /**
     * @return list<string>
     */
    private function allowedCandidateChannels(string $channel): array
    {
        return match ($channel) {
            'dev' => ['stable', 'beta', 'dev'],
            'beta' => ['stable', 'beta'],
            default => ['stable'],
        };
    }

    private function isPrereleaseVersion(string $version): bool
    {
        $parsed = PackageContractV2::parseVersion($version, true);

        return $parsed['prerelease'] !== [];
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

    private function targetIdentityKeyFromRow(PackageCandidate $row): string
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

    private function indexFileValid(PackageIndex $record): bool
    {
        $signature = Storage::disk('local')->get($record->sig_path);
        if (! is_string($signature) || ! hash_equals($record->signature, trim($signature))) {
            return false;
        }
        if (empty($record->file_path) || ! Storage::disk('local')->exists($record->file_path)) {
            Log::warning('PackageIndex skipped due to missing storage file', [
                'package' => $record->package,
                'channel' => $record->channel,
                'sequence' => $record->sequence,
                'file_path' => $record->file_path,
            ]);

            return false;
        }
        $raw = (string) Storage::disk('local')->get($record->file_path);
        if (! hash_equals(strtolower($record->index_sha256), hash('sha256', $raw))) {
            Log::warning('PackageIndex skipped due to sha256 mismatch', [
                'package' => $record->package,
                'channel' => $record->channel,
                'sequence' => $record->sequence,
            ]);

            return false;
        }

        return true;
    }

    /**
     * @return array<string, string>
     */
    public function verifyArchive(string $bytes, string $signature): void
    {
        PackageContractV2::verifyRawSignature(PackageContractV2::DOMAIN_LEGACY_FILE_V1, $bytes, $signature, $this->trustedPublicKeys());
    }

    private function trustedPublicKeys(): array
    {
        $extra = config('mynet.release_public_keys', []);
        if (! is_array($extra)) {
            $extra = [];
        }

        return self::TRUSTED_PUBLIC_KEYS + $extra;
    }
}
