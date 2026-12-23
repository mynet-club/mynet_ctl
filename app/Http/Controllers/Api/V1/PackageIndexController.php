<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\PackageIndex;
use App\Services\Manifest\PackageIndexService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * PackageIndexController (PU07)
 *
 * 提供 v2.1 小包多版本候选索引的注册与 /d/ 分发端点：
 *   POST /api/v2/package-indexes                                     (auth.token:release:upload)
 *   GET  /d/v2/packages.json                                         (已注册逻辑包与通道目录)
 *   GET  /d/v2/{package}/manifest.json[?channel=stable|beta|dev]     (原始已签 package-index-v2 字节)
 *   GET  /d/v2/{package}/manifest.json.sig[?channel=stable|beta|dev] (Ed25519 原始字节签名)
 *   GET  /d/v2/{package}/sequences/{sequence}/manifest.json          (固定序号快照)
 *   GET  /d/v2/{package}/sequences/{sequence}/manifest.json.sig      (固定序号快照签名)
 *   GET  /d/v2/{package}/candidates.json[?channel=&os=&arch=&...]    (同目标多版本历史精确过滤)
 *   GET  /d/{package}/manifest.json.sig[?channel=stable|beta|dev]    (短路径兼容 .sig)
 *   GET  /d/{package}/candidates.json[?channel=&os=&arch=&...]       (短路径兼容候选查询)
 */
class PackageIndexController extends Controller
{
    public function __construct(
        private readonly PackageIndexService $service
    ) {}

    public function storeArtifact(Request $request): JsonResponse
    {
        $data = $request->validate([
            'package' => 'required|string',
            'build_id' => ['required', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]{3,127}$/D'],
            'file' => 'required|file|max:262144',
            'signature' => 'required|string|max:256',
            'sha256' => 'required|string|regex:/^[a-f0-9]{64}$/D',
        ]);
        $package = $data['package'];
        abort_unless($this->service->isLogicalPackage($package), 422);
        $bytes = $data['file']->get();
        abort_unless(is_string($bytes) && hash_equals($data['sha256'], hash('sha256', $bytes)), 422, 'Archive digest mismatch');
        $signature = trim($data['signature']);
        try {
            $this->service->verifyArchive($bytes, $signature);
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }
        $archiveName = str_ends_with(strtolower((string) $data['file']->getClientOriginalName()), '.zip')
            ? 'pkg.zip'
            : 'pkg.tgz';
        $disk = Storage::disk('local');
        $dir = "package-artifacts/{$package}/{$data['build_id']}";
        $tmp = $dir.'.'.bin2hex(random_bytes(8));
        // Publish both files in one same-volume rename. A populated directory cannot be replaced.
        try {
            if (! $disk->put("$tmp/$archiveName", $bytes) || ! $disk->put("$tmp/$archiveName.sig", $signature."\n")) {
                abort(500, 'Artifact storage failed');
            }
            $created = @rename($disk->path($tmp), $disk->path($dir));
            if (! $created) {
                abort_unless($disk->exists("$dir/$archiveName"), 500);
                abort_unless(hash_equals($data['sha256'], hash_file('sha256', $disk->path("$dir/$archiveName"))) && trim((string) $disk->get("$dir/$archiveName.sig")) === $signature, 409, 'Build ID already bound');
            }
        } finally {
            $disk->deleteDirectory($tmp);
        }

        return response()->json(['success' => true, 'sha256' => $data['sha256'], 'idempotent' => ! $created], $created ? 201 : 200);
    }

    public function artifact(string $package, string $build, string $file): BinaryFileResponse
    {
        abort_unless($this->service->isLogicalPackage($package), 404);
        $disk = Storage::disk('local');
        $path = "package-artifacts/$package/$build/$file";
        abort_unless($disk->exists($path), 404);

        return response()->download($disk->path($path), $file, ['Content-Type' => 'application/octet-stream']);
    }

    /**
     * POST /api/v2/package-indexes
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'package' => 'nullable|string|max:64',
            'channel' => 'nullable|string|in:dev,beta,stable',
            'index' => 'required|file|max:4096',
            'signature' => 'nullable|string|max:2048',
            'signature_file' => 'nullable|file|max:64',
        ]);

        try {
            $result = $this->service->register(
                array_merge($request->except(['index', 'signature_file']), [
                    'uploaded_by' => $request->attributes->get('api_token')?->token_id,
                ]),
                $request->file('index'),
                $request->file('signature_file')
            );
        } catch (ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (InvalidArgumentException|RuntimeException|JsonException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'data' => $result['index'],
            'idempotent' => $result['idempotent'],
        ], $result['idempotent'] ? 200 : 201);
    }

    /**
     * GET /d/v2/packages.json
     */
    public function catalog(): JsonResponse
    {
        return response()->json($this->service->getCatalog());
    }

    /**
     * GET /d/v2/{package}/manifest.json?channel=stable|beta|dev
     *
     * 未带目标过滤参数时返回落盘的原始已签字节（与 .sig 一一对应）；
     * 若显式传入目标/版本过滤参数（os/arch/libc/sdk_series/abi/version），返回过滤后的多版本候选视图。
     */
    public function latest(Request $request, string $package): Response|JsonResponse
    {
        if ($this->hasCandidateFilterParams($request)) {
            return $this->candidates($request, $package);
        }

        $channel = $this->extractChannel($request);
        try {
            $record = $this->service->getLatestIndex($package, $channel);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($record === null) {
            return response()->json(['message' => "No v2 package index found for package: {$package}"], 404);
        }

        return $this->rawIndexResponse($record);
    }

    /**
     * GET /d/v2/{package}/manifest.json.sig?channel=stable|beta|dev
     * GET /d/{package}/manifest.json.sig?channel=stable|beta|dev
     */
    public function latestSig(Request $request, string $package): Response|JsonResponse
    {
        $channel = $this->extractChannel($request);
        try {
            $record = $this->service->getLatestIndex($package, $channel);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($record === null) {
            return response()->json(['message' => "No v2 package index signature found for package: {$package}"], 404);
        }

        return $this->rawSignatureResponse($record);
    }

    /**
     * GET /d/v2/{package}/sequences/{sequence}/manifest.json?channel=stable|beta|dev
     */
    public function bySequence(Request $request, string $package, int $sequence): Response|JsonResponse
    {
        $channel = $this->extractChannel($request);
        try {
            $record = $this->service->getIndexBySequence($package, $sequence, $channel);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($record === null) {
            return response()->json(['message' => "Package index sequence not found: {$package}#{$sequence}"], 404);
        }

        return $this->rawIndexResponse($record);
    }

    /**
     * GET /d/v2/{package}/sequences/{sequence}/manifest.json.sig?channel=stable|beta|dev
     */
    public function bySequenceSig(Request $request, string $package, int $sequence): Response|JsonResponse
    {
        $channel = $this->extractChannel($request);
        try {
            $record = $this->service->getIndexBySequence($package, $sequence, $channel);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($record === null) {
            return response()->json(['message' => "Package index signature not found: {$package}#{$sequence}"], 404);
        }

        return $this->rawSignatureResponse($record);
    }

    /**
     * GET /d/v2/{package}/candidates.json
     * GET /d/{package}/candidates.json
     */
    public function candidates(Request $request, string $package): JsonResponse
    {
        $channel = $this->extractChannel($request);
        $filters = [
            'os' => $request->query('os'),
            'arch' => $request->query('arch'),
            'libc' => $request->query('libc'),
            'sdk_series' => $request->query('sdk_series'),
            'abi' => $request->query('abi'),
            'version' => $request->query('version'),
            'include_paused' => $request->boolean('include_paused', false),
            'include_revoked' => $request->boolean('include_revoked', false),
            'limit' => $request->query('limit'),
        ];

        try {
            $payload = $this->service->getCandidates($package, $channel, $filters);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($payload === null) {
            return response()->json(['message' => "No v2 package candidates found for package: {$package}"], 404);
        }

        return response()->json($payload, 200, [
            'Cache-Control' => 'no-cache, max-age=0, must-revalidate',
            'X-Index-Schema' => '2',
            'X-Index-Package' => $payload['package'],
            'X-Index-Channel' => $payload['channel'],
            'X-Index-Sequence' => (string) $payload['sequence'],
            'X-Index-SHA256' => $payload['index_sha256'],
            'X-Index-Signature' => $payload['index_signature'],
        ]);
    }

    private function extractChannel(Request $request): ?string
    {
        foreach ($request->query() as $value) {
            if (is_array($value)) {
                abort(422, '索引查询仅接受标量参数');
            }
        }
        $channel = $request->query('channel');

        return is_string($channel) ? $channel : null;
    }

    private function hasCandidateFilterParams(Request $request): bool
    {
        foreach (['os', 'arch', 'libc', 'sdk_series', 'abi', 'version', 'include_paused', 'include_revoked', 'limit'] as $key) {
            if ($request->query->has($key)) {
                return true;
            }
        }

        return false;
    }

    private function rawIndexResponse(PackageIndex $record): Response
    {
        return response($this->service->readIndexContent($record), 200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-cache, max-age=0, must-revalidate',
            'X-Index-Schema' => '2',
            'X-Index-Package' => $record->package,
            'X-Index-Channel' => $record->channel,
            'X-Index-Sequence' => (string) $record->sequence,
            'X-Index-Key-Id' => $record->key_id,
            'X-Index-SHA256' => $record->index_sha256,
            'X-Index-Signature' => $record->signature,
        ]);
    }

    private function rawSignatureResponse(PackageIndex $record): Response
    {
        return response($this->service->readSignatureContent($record), 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-cache, max-age=0, must-revalidate',
            'X-Index-Schema' => '2',
            'X-Index-Package' => $record->package,
            'X-Index-Channel' => $record->channel,
            'X-Index-Sequence' => (string) $record->sequence,
            'X-Index-Key-Id' => $record->key_id,
            'X-Index-SHA256' => $record->index_sha256,
        ]);
    }
}
