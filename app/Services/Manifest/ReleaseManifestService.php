<?php

namespace App\Services\Manifest;

use App\Domain\Release\Services\ReleaseDomainService;
use App\Http\Controllers\Api\V1\KbController;
use App\Models\Release;
use App\Models\ReleaseManifest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * ReleaseManifestService
 *
 * 负责全组件版本映射清单（release-manifest.json + Ed25519 .sig）的上传门禁、
 * 签名校验、产物交叉核对、tips-kb 版本门禁及按渠道/版本分发。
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

    public function __construct(
        private readonly ReleaseDomainService $domain
    ) {}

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
            throw new RuntimeException("manifest product_version（".($doc['product_version'] ?? '')."）与请求 version（{$version}）不一致");
        }
        if (($doc['channel'] ?? '') !== $channel) {
            throw new RuntimeException("manifest channel（".($doc['channel'] ?? '')."）与请求 channel（{$channel}）不一致");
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

    /**
     * @return array<string, string>
     */
    private function trustedPublicKeys(): array
    {
        $extra = config('mynet.release_public_keys', []);
        if (! is_array($extra)) {
            $extra = [];
        }

        return array_merge(self::TRUSTED_PUBLIC_KEYS, $extra);
    }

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
