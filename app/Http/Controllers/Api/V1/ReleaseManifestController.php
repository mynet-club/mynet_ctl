<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\BundleManifest;
use App\Services\Manifest\ReleaseManifestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class ReleaseManifestController extends Controller
{
    public function __construct(
        private readonly ReleaseManifestService $service
    ) {}

    // =========================================================================
    // 旧链路 release-manifest.json（保持完全兼容）
    // =========================================================================

    /**
     * POST /api/v2/release-manifests (auth.token:release:upload)
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'product' => 'nullable|string|max:64',
            'version' => 'required|string|max:64',
            'channel' => 'nullable|string|in:dev,beta,stable',
            'is_stable' => 'nullable|boolean',
            'paused' => 'nullable|boolean',
            'manifest' => 'required|file|max:2048',
            'signature' => 'nullable|string|max:2048',
            'signature_file' => 'nullable|file|max:64',
        ]);

        try {
            $result = $this->service->upload(
                array_merge($request->except(['manifest', 'signature_file']), [
                    'uploaded_by' => $request->attributes->get('api_token')?->token_id,
                ]),
                $request->file('manifest'),
                $request->file('signature_file')
            );
        } catch (ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'data' => $result['manifest'],
            'idempotent' => $result['idempotent'],
        ], $result['idempotent'] ? 200 : 201);
    }

    /**
     * GET /d/{product}/release-manifest.json?channel=stable|beta|dev
     */
    public function latest(Request $request, string $product): Response|JsonResponse
    {
        $channel = $request->query('channel');
        $record = $this->service->getLatestByChannel(
            $product,
            is_string($channel) ? strtolower(trim($channel)) : null
        );

        if ($record === null) {
            return response()->json(['message' => "No release manifest found for product: {$product}"], 404);
        }

        return response($this->service->readManifestContent($record), 200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-cache, max-age=0, must-revalidate',
            'X-Manifest-Version' => $record->version,
            'X-Manifest-SHA256' => $record->manifest_sha256,
            'X-Manifest-Signature' => $record->signature,
        ]);
    }

    /**
     * GET /d/{product}/release-manifest.json.sig?channel=stable|beta|dev
     */
    public function latestSig(Request $request, string $product): Response|JsonResponse
    {
        $channel = $request->query('channel');
        $record = $this->service->getLatestByChannel(
            $product,
            is_string($channel) ? strtolower(trim($channel)) : null
        );

        if ($record === null) {
            return response()->json(['message' => "No release manifest signature found for product: {$product}"], 404);
        }

        return response($this->service->readSignatureContent($record), 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-cache, max-age=0, must-revalidate',
            'X-Manifest-Version' => $record->version,
            'X-Manifest-SHA256' => $record->manifest_sha256,
        ]);
    }

    /**
     * GET /d/{product}/releases/{version}/release-manifest.json
     */
    public function byVersion(string $product, string $version): Response|JsonResponse
    {
        $record = $this->service->getByVersion($product, $version);
        if ($record === null) {
            return response()->json(['message' => "Release manifest not found: {$product}@{$version}"], 404);
        }

        return response($this->service->readManifestContent($record), 200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-cache, max-age=0, must-revalidate',
            'X-Manifest-Version' => $record->version,
            'X-Manifest-SHA256' => $record->manifest_sha256,
            'X-Manifest-Signature' => $record->signature,
        ]);
    }

    /**
     * GET /d/{product}/releases/{version}/release-manifest.json.sig
     */
    public function byVersionSig(string $product, string $version): Response|JsonResponse
    {
        $record = $this->service->getByVersion($product, $version);
        if ($record === null) {
            return response()->json(['message' => "Release manifest signature not found: {$product}@{$version}"], 404);
        }

        return response($this->service->readSignatureContent($record), 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-cache, max-age=0, must-revalidate',
            'X-Manifest-Version' => $record->version,
            'X-Manifest-SHA256' => $record->manifest_sha256,
        ]);
    }

    // =========================================================================
    // PU08: v2.1 三档 edition 按目标 bundle-manifest.json
    // =========================================================================

    /**
     * POST /api/v2/bundle-manifests (auth.token:release:upload)
     */
    public function storeBundle(Request $request): JsonResponse
    {
        $request->validate([
            'edition' => 'nullable|string|in:mynet,mynet-lite,mynet-cli',
            'release_version' => 'nullable|string|max:64',
            'channel' => 'nullable|string|in:dev,beta,stable',
            'paused' => 'nullable|boolean',
            'manifest' => 'required|file|max:4096',
            'signature' => 'nullable|string|max:2048',
            'signature_file' => 'nullable|file|max:64',
        ]);

        try {
            $result = $this->service->registerBundle(
                array_merge($request->except(['manifest', 'signature_file']), [
                    'uploaded_by' => $request->attributes->get('api_token')?->token_id,
                ]),
                $request->file('manifest'),
                $request->file('signature_file')
            );
        } catch (ConflictHttpException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (InvalidArgumentException|RuntimeException|JsonException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'data' => $result['manifest'],
            'idempotent' => $result['idempotent'],
        ], $result['idempotent'] ? 200 : 201);
    }

    /**
     * GET /d/v2/bundles.json
     */
    public function bundleCatalog(): JsonResponse
    {
        return response()->json($this->service->getBundleCatalog())
            ->header('Access-Control-Allow-Origin', 'https://www.mynet.club');
    }

    /**
     * GET /d/{edition}/bundle-manifest.json
     * GET /d/v2/{edition}/bundle-manifest.json
     */
    public function bundleLatest(Request $request, string $edition): Response|JsonResponse
    {
        $channel = $this->extractScalarQuery($request, 'channel');
        $filters = $this->extractTargetFilters($request);

        try {
            $record = $this->service->getLatestBundle($edition, $channel, $filters);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($record === null) {
            return response()->json(['message' => "No bundle manifest found for edition: {$edition}"], 404);
        }

        return $this->rawBundleResponse($record)
            ->header('Access-Control-Allow-Origin', 'https://www.mynet.club');
    }

    /**
     * GET /d/{edition}/bundle-manifest.json.sig
     * GET /d/v2/{edition}/bundle-manifest.json.sig
     */
    public function bundleLatestSig(Request $request, string $edition): Response|JsonResponse
    {
        $channel = $this->extractScalarQuery($request, 'channel');
        $filters = $this->extractTargetFilters($request);

        try {
            $record = $this->service->getLatestBundle($edition, $channel, $filters);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($record === null) {
            return response()->json(['message' => "No bundle manifest signature found for edition: {$edition}"], 404);
        }

        return $this->rawBundleSignatureResponse($record);
    }

    /**
     * GET /d/{edition}/sequences/{sequence}/bundle-manifest.json
     * GET /d/v2/{edition}/sequences/{sequence}/bundle-manifest.json
     */
    public function bundleBySequence(Request $request, string $edition, int $sequence): Response|JsonResponse
    {
        $channel = $this->extractScalarQuery($request, 'channel');
        $filters = $this->extractTargetFilters($request);

        try {
            $record = $this->service->getBundleBySequence($edition, $sequence, $channel, $filters);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($record === null) {
            return response()->json(['message' => "Bundle manifest sequence not found: {$edition}#{$sequence}"], 404);
        }

        return $this->rawBundleResponse($record);
    }

    /**
     * GET /d/{edition}/sequences/{sequence}/bundle-manifest.json.sig
     * GET /d/v2/{edition}/sequences/{sequence}/bundle-manifest.json.sig
     */
    public function bundleBySequenceSig(Request $request, string $edition, int $sequence): Response|JsonResponse
    {
        $channel = $this->extractScalarQuery($request, 'channel');
        $filters = $this->extractTargetFilters($request);

        try {
            $record = $this->service->getBundleBySequence($edition, $sequence, $channel, $filters);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($record === null) {
            return response()->json(['message' => "Bundle manifest signature not found: {$edition}#{$sequence}"], 404);
        }

        return $this->rawBundleSignatureResponse($record);
    }

    /**
     * GET /d/{edition}/releases/{version}/bundle-manifest.json
     * GET /d/v2/{edition}/releases/{version}/bundle-manifest.json
     */
    public function bundleByVersion(Request $request, string $edition, string $version): Response|JsonResponse
    {
        $channel = $this->extractScalarQuery($request, 'channel');
        $filters = $this->extractTargetFilters($request);

        try {
            $record = $this->service->getBundleByVersion($edition, $version, $channel, $filters);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($record === null) {
            return response()->json(['message' => "Bundle manifest not found: {$edition}@{$version}"], 404);
        }

        return $this->rawBundleResponse($record);
    }

    /**
     * GET /d/{edition}/releases/{version}/bundle-manifest.json.sig
     * GET /d/v2/{edition}/releases/{version}/bundle-manifest.json.sig
     */
    public function bundleByVersionSig(Request $request, string $edition, string $version): Response|JsonResponse
    {
        $channel = $this->extractScalarQuery($request, 'channel');
        $filters = $this->extractTargetFilters($request);

        try {
            $record = $this->service->getBundleByVersion($edition, $version, $channel, $filters);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($record === null) {
            return response()->json(['message' => "Bundle manifest signature not found: {$edition}@{$version}"], 404);
        }

        return $this->rawBundleSignatureResponse($record);
    }

    private function extractScalarQuery(Request $request, string $key): ?string
    {
        foreach ($request->query() as $value) {
            if (is_array($value)) {
                abort(422, 'bundle 查询仅接受标量参数');
            }
        }
        $val = $request->query($key);

        return is_string($val) ? $val : null;
    }

    /**
     * @return array<string, ?string>
     */
    private function extractTargetFilters(Request $request): array
    {
        return [
            'os' => $this->extractScalarQuery($request, 'os'),
            'arch' => $this->extractScalarQuery($request, 'arch'),
            'libc' => $this->extractScalarQuery($request, 'libc'),
            'sdk_series' => $this->extractScalarQuery($request, 'sdk_series'),
            'abi' => $this->extractScalarQuery($request, 'abi'),
        ];
    }

    private function rawBundleResponse(BundleManifest $record): Response
    {
        return response($this->service->readBundleContent($record), 200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-cache, max-age=0, must-revalidate',
            'X-Bundle-Schema' => '2',
            'X-Bundle-Edition' => $record->edition,
            'X-Bundle-Version' => $record->release_version,
            'X-Bundle-Channel' => $record->channel,
            'X-Bundle-Sequence' => (string) $record->sequence,
            'X-Bundle-Key-Id' => $record->key_id,
            'X-Manifest-SHA256' => $record->manifest_sha256,
            'X-Manifest-Signature' => $record->signature,
        ]);
    }

    private function rawBundleSignatureResponse(BundleManifest $record): Response
    {
        return response($this->service->readBundleSignatureContent($record), 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-cache, max-age=0, must-revalidate',
            'X-Bundle-Schema' => '2',
            'X-Bundle-Edition' => $record->edition,
            'X-Bundle-Version' => $record->release_version,
            'X-Bundle-Channel' => $record->channel,
            'X-Bundle-Sequence' => (string) $record->sequence,
            'X-Bundle-Key-Id' => $record->key_id,
            'X-Manifest-SHA256' => $record->manifest_sha256,
        ]);
    }
}
