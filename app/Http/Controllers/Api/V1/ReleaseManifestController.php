<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\Manifest\ReleaseManifestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class ReleaseManifestController extends Controller
{
    public function __construct(
        private readonly ReleaseManifestService $service
    ) {}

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
}
