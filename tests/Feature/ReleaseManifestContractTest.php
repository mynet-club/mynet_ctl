<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\KbController;
use App\Models\ApiToken;
use App\Models\ReleaseManifest;
use App\Services\Release\ReleaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReleaseManifestContractTest extends TestCase
{
    use RefreshDatabase;

    private string $keyId = 'testkey1';

    private string $secretKey = '';

    private string $publicKeyB64 = '';

    private string $apiTokenPlain = 'test-release-manifest-upload-token';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $kp = sodium_crypto_sign_keypair();
        $this->secretKey = sodium_crypto_sign_secretkey($kp);
        $pubKey = sodium_crypto_sign_publickey($kp);
        $this->publicKeyB64 = base64_encode($pubKey);

        config()->set('mynet.release_public_keys', [
            $this->keyId => $this->publicKeyB64,
        ]);

        ApiToken::create([
            'token_id' => 9001,
            'name' => 'ci-release-manifest',
            'token_hash' => hash('sha256', $this->apiTokenPlain),
            'abilities' => ['release:upload'],
            'status' => 1,
        ]);
    }

    private function signManifestBytes(string $rawBytes): string
    {
        $sha = hash('sha256', $rawBytes);
        $msg = "mynet-release-file-v1\nsize=".strlen($rawBytes)."\nsha256={$sha}\n";
        $sig = sodium_crypto_sign_detached($msg, $this->secretKey);

        return "v1:{$this->keyId}:".base64_encode($sig);
    }

    private function buildManifestJson(string $version, string $channel, string $pkgFile, string $pkgSha, string $kbVersion, string $kbSha): string
    {
        return json_encode([
            'schema' => 2,
            'product_version' => $version,
            'semver' => ltrim($version, 'v'),
            'channel' => $channel,
            'released_at' => '2026-12-17T00:00:00Z',
            'sources' => [
                'desktop' => ['commit' => str_repeat('a', 40), 'version' => ltrim($version, 'v')],
                'agent' => ['commit' => str_repeat('b', 40), 'version' => $version],
                'gui' => ['commit' => str_repeat('c', 40), 'gui_tree_sha256' => str_repeat('1', 64)],
                'gnb' => ['commit' => str_repeat('d', 40), 'version' => '1.6.9'],
                'utcd' => ['commit' => str_repeat('e', 40)],
                'tips_kb' => ['version' => $kbVersion, 'sha256' => $kbSha],
            ],
            'components' => [
                'desktop_shell' => [
                    'version_mode' => 'product',
                    'version' => ltrim($version, 'v'),
                    'delivery' => 'installer_bundle',
                    'platforms' => [
                        'darwin_arm64' => [
                            'installer_file' => $pkgFile,
                            'installer_sha256' => $pkgSha,
                            'executable_relpath' => '/Applications/MyNet Desktop.app/Contents/MacOS/mynet-desktop',
                            'executable_sha256' => str_repeat('2', 64),
                        ],
                    ],
                ],
                'tips_kb' => [
                    'version_mode' => 'content_version',
                    'version' => $kbVersion,
                    'sha256' => $kbSha,
                    'delivery' => 'bundled_baseline_plus_ctl_sync',
                    'bundled_relpath' => 'share/tips-kb.json',
                    'runtime_relpath' => 'conf/local/tips_kb.json',
                    'ctl_path' => '/d/kb/tips-kb.json',
                ],
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    private function seedPkgRelease(string $version = 'v0.5.0-rc.13', string $channel = 'beta'): \App\Models\Release
    {
        return app(ReleaseService::class)->upload([
            'product' => 'mynet',
            'version' => $version,
            'platform' => 'darwin',
            'arch' => 'arm64',
            'channel' => $channel,
            'is_stable' => $channel === 'stable',
            'tauri_updater_signature' => 'minisign-pkg-sig',
        ], UploadedFile::fake()->create("mynet_darwin_arm64_{$version}.pkg", 128));
    }

    public function test_upload_verify_serve_and_idempotency_contract(): void
    {
        $pkg = $this->seedPkgRelease('v0.5.0-rc.13', 'beta');
        $kb = KbController::resolveArtifact();
        $this->assertNotNull($kb);

        $raw = $this->buildManifestJson('v0.5.0-rc.13', 'beta', $pkg->filename, $pkg->sha256, $kb['version'], $kb['sha256']);
        $sig = $this->signManifestBytes($raw);

        $manifestFile = UploadedFile::fake()->createWithContent('release-manifest.json', $raw);

        // 1. Upload succeeds (201)
        $this->withHeader('Authorization', 'Bearer '.$this->apiTokenPlain)
            ->post('/api/v2/release-manifests', [
                'product' => 'mynet',
                'version' => 'v0.5.0-rc.13',
                'channel' => 'beta',
                'is_stable' => 0,
                'manifest' => $manifestFile,
                'signature' => $sig,
            ])
            ->assertCreated()
            ->assertJsonPath('idempotent', false)
            ->assertJsonPath('data.version', 'v0.5.0-rc.13');

        // 2. Public channel & versioned endpoints return exact bytes & headers
        $this->get('/d/mynet/release-manifest.json?channel=stable')->assertNotFound();

        $latestResp = $this->get('/d/mynet/release-manifest.json?channel=beta')
            ->assertOk()
            ->assertHeader('X-Manifest-Version', 'v0.5.0-rc.13')
            ->assertHeader('X-Manifest-SHA256', hash('sha256', $raw))
            ->assertHeader('X-Manifest-Signature', $sig);
        $this->assertSame($raw, $latestResp->getContent());

        $sigResp = $this->get('/d/mynet/release-manifest.json.sig?channel=beta')->assertOk();
        $this->assertSame($sig, trim($sigResp->getContent()));

        $verResp = $this->get('/d/mynet/releases/v0.5.0-rc.13/release-manifest.json')->assertOk();
        $this->assertSame($raw, $verResp->getContent());

        $verSigResp = $this->get('/d/mynet/releases/v0.5.0-rc.13/release-manifest.json.sig')->assertOk();
        $this->assertSame($sig, trim($verSigResp->getContent()));

        // 3. Idempotent re-upload returns 200
        $this->withHeader('Authorization', 'Bearer '.$this->apiTokenPlain)
            ->post('/api/v2/release-manifests', [
                'product' => 'mynet',
                'version' => 'v0.5.0-rc.13',
                'channel' => 'beta',
                'is_stable' => 0,
                'manifest' => UploadedFile::fake()->createWithContent('release-manifest.json', $raw),
                'signature' => $sig,
            ])
            ->assertOk()
            ->assertJsonPath('idempotent', true);

        // 4. Conflicting content for same version returns 409
        $modifiedRaw = str_replace('2026-12-17T00:00:00Z', '2026-12-17T01:00:00Z', $raw);
        $modifiedSig = $this->signManifestBytes($modifiedRaw);
        $this->withHeader('Authorization', 'Bearer '.$this->apiTokenPlain)
            ->post('/api/v2/release-manifests', [
                'product' => 'mynet',
                'version' => 'v0.5.0-rc.13',
                'channel' => 'beta',
                'is_stable' => 0,
                'manifest' => UploadedFile::fake()->createWithContent('release-manifest.json', $modifiedRaw),
                'signature' => $modifiedSig,
            ])
            ->assertStatus(409);

        // 5. Paused manifest is hidden from channel latest
        ReleaseManifest::where('version', 'v0.5.0-rc.13')->update(['paused' => true]);
        $this->get('/d/mynet/release-manifest.json?channel=beta')->assertNotFound();
    }

    public function test_rejects_bad_signature_missing_release_kb_mismatch_and_prerelease_on_stable(): void
    {
        $pkg = $this->seedPkgRelease('v0.5.0-rc.13', 'beta');
        $kb = KbController::resolveArtifact();
        $this->assertNotNull($kb);

        $raw = $this->buildManifestJson('v0.5.0-rc.13', 'beta', $pkg->filename, $pkg->sha256, $kb['version'], $kb['sha256']);
        $sig = $this->signManifestBytes($raw);

        // 1. Tampered manifest bytes -> 422
        $this->withHeader('Authorization', 'Bearer '.$this->apiTokenPlain)
            ->post('/api/v2/release-manifests', [
                'product' => 'mynet',
                'version' => 'v0.5.0-rc.13',
                'channel' => 'beta',
                'is_stable' => 0,
                'manifest' => UploadedFile::fake()->createWithContent('release-manifest.json', $raw.' '),
                'signature' => $sig,
            ])
            ->assertStatus(422);

        // 2. Missing release artifact -> 422
        $badPkgRaw = $this->buildManifestJson('v0.5.0-rc.13', 'beta', 'mynet_darwin_arm64_v0.5.0-rc.99.pkg', str_repeat('f', 64), $kb['version'], $kb['sha256']);
        $this->withHeader('Authorization', 'Bearer '.$this->apiTokenPlain)
            ->post('/api/v2/release-manifests', [
                'product' => 'mynet',
                'version' => 'v0.5.0-rc.13',
                'channel' => 'beta',
                'is_stable' => 0,
                'manifest' => UploadedFile::fake()->createWithContent('release-manifest.json', $badPkgRaw),
                'signature' => $this->signManifestBytes($badPkgRaw),
            ])
            ->assertStatus(422);

        // 3. tips-kb sha256 mismatch -> 422
        $badKbRaw = $this->buildManifestJson('v0.5.0-rc.13', 'beta', $pkg->filename, $pkg->sha256, $kb['version'], str_repeat('0', 64));
        $this->withHeader('Authorization', 'Bearer '.$this->apiTokenPlain)
            ->post('/api/v2/release-manifests', [
                'product' => 'mynet',
                'version' => 'v0.5.0-rc.13',
                'channel' => 'beta',
                'is_stable' => 0,
                'manifest' => UploadedFile::fake()->createWithContent('release-manifest.json', $badKbRaw),
                'signature' => $this->signManifestBytes($badKbRaw),
            ])
            ->assertStatus(422);

        // 4. Prerelease on stable channel -> 422
        $stableRaw = $this->buildManifestJson('v0.5.0-rc.13', 'stable', $pkg->filename, $pkg->sha256, $kb['version'], $kb['sha256']);
        $this->withHeader('Authorization', 'Bearer '.$this->apiTokenPlain)
            ->post('/api/v2/release-manifests', [
                'product' => 'mynet',
                'version' => 'v0.5.0-rc.13',
                'channel' => 'stable',
                'is_stable' => 1,
                'manifest' => UploadedFile::fake()->createWithContent('release-manifest.json', $stableRaw),
                'signature' => $this->signManifestBytes($stableRaw),
            ])
            ->assertStatus(422);
    }
}
