<?php

namespace App\Services\Release;

use App\Domain\Release\Services\ReleaseDomainService;
use App\Models\DownloadLog;
use App\Models\Release;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ReleaseService
{
    public function __construct(
        private readonly ReleaseDomainService $domain
    ) {}

    /**
     * 上传并发布一个新版本
     */
    public function upload(array $data, UploadedFile $file): Release
    {
        $this->validateUpload($data);

        $product = $data['product'];
        $version = $data['version'];
        $platform = $data['platform'];
        $arch = $data['arch'];
        $variant = $data['variant'] ?? '';

        // ⚠️ variant **不是**文件扩展名：它是并入 arch 的限定符
        // （ManifestService 输出 `{arch}-{variant}`，如 mipsel-softfp）。
        // 把 variant 当 ext 传会让文件名变成 `..._v1.0.0.softfp` —— 既不在
        // parseFilename 白名单里（下载 URL 落到 fallback），也篡改了容器格式语义。
        //
        // ⚠️ 扩展名以**上传件**为准，不是平台默认：OpenWrt 的平台默认 ext=tgz，
        // 但运行包是 **.ipk**（原生安装包）—— 重算会把它写成 tgz（O6「显式 ipk
        // 扩展名」实测踩过）。上传件无扩展名时才回落平台默认。
        $origName = strtolower((string) $file->getClientOriginalName());
        $ext = str_ends_with($origName, '.tar.gz')
            ? 'tar.gz'
            : strtolower((string) $file->getClientOriginalExtension());
        if ($ext === '') {
            throw new RuntimeException('上传件缺少扩展名，无法判定产物类型（kind）');
        }
        // G4-D：未知扩展 / 空 kind 一律拒收 —— 否则会登记出 kind 空、
        // filename 不可反解析的假件，download_url 只能落 fallback 假链。
        $kind = $this->domain->artifactKindForExt($ext);
        if ($kind === '') {
            throw new RuntimeException("未知的产物扩展名 .{$ext}，仅允许 installer（exe/dmg/pkg/ipk）、apk 或 archive（tgz/zip/tar.gz）");
        }

        $filename = $this->domain->generateFilename($product, $platform, $arch, $version, $ext);

        // filename 是下载精确身份：反解析必须成功，且不得与既有件撞名
        if (! $this->domain->parseFilename($filename)) {
            throw new RuntimeException("生成的文件名无法反解析，拒绝登记: {$filename}");
        }
        if (Release::where('filename', $filename)->exists()) {
            throw new ConflictHttpException("filename 已存在（精确身份唯一），拒绝重复登记: {$filename}");
        }
        $path = "releases/{$product}/{$version}/{$filename}";

        $channel = isset($data['channel']) && in_array($data['channel'], ['dev', 'beta', 'stable'], true)
            ? $data['channel']
            : (($data['is_stable'] ?? true) ? 'stable' : 'beta');
        $isStable = array_key_exists('is_stable', $data)
            ? (bool) $data['is_stable']
            : ($channel === 'stable');

        // 预发布版本（含连字符，如 -rc.1 / -beta.1 / -dev）严禁污染 stable 渠道
        if (str_contains($version, '-') && ($channel === 'stable' || $isStable)) {
            throw new RuntimeException("预发布版本 {$version} 禁止发布到 stable 渠道（请指定 channel=beta|dev 且 is_stable=0）");
        }

        $sha256 = hash_file('sha256', $file->getRealPath());
        $size = $file->getSize();

        DB::transaction(function () use ($data, $file, $filename, $path, $sha256, $size, $product, $version, $platform, $arch, $variant, $kind, $channel, $isStable, &$release) {
            Storage::disk('local')->putFileAs(
                "releases/{$product}/{$version}",
                $file,
                $filename
            );

            $releaseId = $this->generateId();
            $rolloutPercent = isset($data['rollout_percent'])
                ? max(0, min(100, (int) $data['rollout_percent']))
                : 100;

            $release = Release::create([
                'release_id' => $releaseId,
                'product' => $product,
                'version' => $version,
                'platform' => $platform,
                'arch' => $arch,
                'variant' => $variant,
                'kind' => $kind,
                'filename' => $filename,
                'file_path' => $path,
                'file_size' => $size,
                'sha256' => $sha256,
                'signature' => isset($data['signature']) && trim((string) $data['signature']) !== ''
                    ? trim((string) $data['signature'])
                    : null,
                'download_url' => $this->buildDownloadUrl('release', $releaseId, $filename),
                'changelog' => $data['changelog'] ?? null,
                'is_stable' => $isStable,
                'channel' => $channel,
                'rollout_percent' => $rolloutPercent,
                'min_version' => isset($data['min_version']) && trim((string) $data['min_version']) !== ''
                    ? trim((string) $data['min_version'])
                    : null,
                'paused' => (bool) ($data['paused'] ?? false),
                'is_latest' => false,
                'uploaded_by' => $data['uploaded_by'] ?? null,
                'status' => 1,
            ]);

            $this->refreshLatestFlag($product, $platform, $arch, $variant, $kind);
        });

        return $release;
    }

    /**
     * 查询最新稳定版（按 product + platform + arch [+ variant + kind]）。
     *
     * D4-B：kind 可选 —— installer 给装机页，archive 给 mynet update；
     * 不传 kind 时取时间最新的一件（兼容旧调用）。
     */
    public function getLatest(string $product, string $platform, string $arch, string $variant = '', string $kind = ''): ?Release
    {
        $q = Release::active()->stable()
            ->where('product', $product)
            ->where('platform', $platform)
            ->where('arch', $arch)
            ->where('variant', $variant);
        if ($kind !== '') {
            $q->where('kind', $kind);
        }

        return $q->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /**
     * 列出某个 product 下所有版本（按平台/架构分组）
     */
    public function listByProduct(string $product): array
    {
        return Release::active()
            ->where('product', $product)
            ->orderByDesc('created_at')
            ->get()
            ->toArray();
    }

    /**
     * 记录下载并返回文件绝对路径
     */
    public function download(int $releaseId, string $ip, string $userAgent): string
    {
        $release = Release::active()->where('release_id', $releaseId)->firstOrFail();

        $absolutePath = $this->resolveExistingFilePath($release);

        Release::where('id', $release->id)->increment('download_cnt');

        $this->logDownload('release', $releaseId, $ip, $userAgent);

        return $absolutePath;
    }

    /**
     * 按文件名精确查找并返回文件绝对路径（用于 /d/ 下载路由）
     *
     * ⚠️ 必须按 filename 精确匹配：早先按 (product,platform,arch,version)
     * 四元组 first() 取件，忽略 filename/ext/variant —— 同版本多容器
     * （windows zip 归档 + exe 安装器、openwrt ipk + tgz）时会把 A 文件
     * 套 B 文件名发给用户，下载计数/日志也记错行。
     */
    public function downloadByFilename(string $filename, string $ip, string $userAgent): string
    {
        $release = Release::active()
            ->where('filename', $filename)
            ->firstOrFail();

        $absolutePath = $this->resolveExistingFilePath($release);

        Release::where('id', $release->id)->increment('download_cnt');
        $this->logDownload('release', $release->release_id, $ip, $userAgent);

        return $absolutePath;
    }

    /**
     * 校验磁盘文件真实存在，防止数据库有记录但文件缺失时抛出未捕获 FileNotFoundException 返回 HTTP 500。
     */
    private function resolveExistingFilePath(Release $release): string
    {
        $absolutePath = Storage::disk('local')->path($release->file_path);
        if (! is_file($absolutePath)) {
            Log::error('Release artifact file missing on storage', [
                'release_id' => $release->release_id,
                'product' => $release->product,
                'version' => $release->version,
                'filename' => $release->filename,
                'file_path' => $release->file_path,
            ]);
            throw new NotFoundHttpException("Release artifact file missing on storage: {$release->filename}");
        }

        return $absolutePath;
    }

    /**
     * 软删除（下架）
     */
    public function disable(int $releaseId): void
    {
        Release::where('release_id', $releaseId)->update(['status' => 0]);
    }

    // -------------------------------------------------------------------------

    private function validateUpload(array $data): void
    {
        if (! $this->domain->validateProduct($data['product'] ?? '')) {
            throw new RuntimeException('无效的产品类型');
        }
        if (! $this->domain->validateVersion($data['version'] ?? '')) {
            throw new RuntimeException('无效的版本号格式');
        }
        if (! $this->domain->validatePlatform($data['platform'] ?? '')) {
            throw new RuntimeException('无效的平台');
        }
        if (! $this->domain->validateArch($data['arch'] ?? '')) {
            throw new RuntimeException('无效的架构');
        }
        if (! $this->domain->validateCombination($data['platform'], $data['arch'])) {
            throw new RuntimeException("平台 {$data['platform']} 不支持架构 {$data['arch']}");
        }
    }

    /**
     * 刷新 is_latest：同 (product, platform, arch, variant, **kind**) 各自最新 = 1。
     *
     * D4-B 双件：installer 与 archive 各有一条 is_latest，互不覆盖。
     */
    private function refreshLatestFlag(string $product, string $platform, string $arch, string $variant, string $kind = ''): void
    {
        $base = Release::active()->stable()
            ->where('product', $product)
            ->where('platform', $platform)
            ->where('arch', $arch)
            ->where('variant', $variant)
            ->when($kind !== '', fn ($q) => $q->where('kind', $kind));

        $latest = (clone $base)->orderByDesc('created_at')->orderByDesc('id')->first();
        if (! $latest) {
            return;
        }

        (clone $base)->update(['is_latest' => 0]);
        Release::where('id', $latest->id)->update(['is_latest' => 1]);
    }

    private function generateId(): int
    {
        // 16位安全整数：时间戳(毫秒) + 随机数，保持在 JS Number.MAX_SAFE_INTEGER 内
        return (int) (substr(microtime(true) * 1000, 0, 10).str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT));
    }

    private function buildDownloadUrl(string $type, int $id, string $filename): string
    {
        // 新上传的 release 存 /d/ URL，旧数据由 ManifestService 动态生成
        $parsed = $this->domain->parseFilename($filename);
        if ($parsed) {
            $name = $this->domain->getProductFilenamePrefix($parsed['product']);

            return rtrim(config('app.url'), '/')."/d/{$name}/{$filename}";
        }

        // G4-D：不得生成无产品前缀的假 /d/ 链 —— 解析失败是登记错误，应拒收而非落假 URL
        throw new RuntimeException("filename 无法反解析，拒绝生成 download_url: {$filename}");
    }

    private function logDownload(string $type, int $resourceId, string $ip, string $userAgent): void
    {
        DownloadLog::create([
            'resource_type' => $type,
            'resource_id' => $resourceId,
            'ip' => $ip,
            'user_agent' => $userAgent,
            'referer' => request()->header('Referer', ''),
            'created_at' => now(),
        ]);
    }
}
