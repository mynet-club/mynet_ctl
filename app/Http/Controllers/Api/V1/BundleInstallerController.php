<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\Manifest\BundleInstallerStore;
use App\Services\Manifest\PackageIndexService;
use App\Services\Release\TenantDownload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class BundleInstallerController extends Controller
{
    public function store(Request $request, PackageIndexService $indexes): JsonResponse
    {
        $data = $request->validate([
            'edition' => 'required|in:mynet,mynet-lite,mynet-cli',
            'file' => 'required|file|max:262144',
            'signature' => 'required|string|max:256',
            'sha256' => 'required|string|regex:/^[a-f0-9]{64}$/D',
        ]);
        $file = $data['file']->getClientOriginalName();
        $bytes = $data['file']->get();
        abort_unless(is_string($bytes) && hash_equals($data['sha256'], hash('sha256', $bytes)), 422, 'Installer digest mismatch');
        $signature = trim($data['signature']);
        try {
            $indexes->verifyArchive($bytes, $signature);
            $created = BundleInstallerStore::publish($data['edition'], $file, $bytes, $signature);
        } catch (ConflictHttpException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json(['success' => true, 'idempotent' => ! $created], $created ? 201 : 200);
    }

    public function show(string $edition, string $file): BinaryFileResponse
    {
        $signature = str_ends_with($file, '.sig');
        $name = $signature ? substr($file, 0, -4) : $file;
        try {
            $directory = BundleInstallerStore::directory($edition, $name);
        } catch (RuntimeException $e) {
            abort(404);
        }
        $path = $directory.($signature ? '/signature' : '/artifact');
        $disk = Storage::disk('local');
        abort_unless($disk->exists($path), 404);

        return TenantDownload::send($disk->path($path), $file);
    }
}
