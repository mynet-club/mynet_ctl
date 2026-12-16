<?php

namespace Tests\Feature;

use App\Models\Release;
use App\Services\Release\ReleaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class TauriUpdaterContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_u01_legacy_v1_signed_release_stays_in_manifest_and_is_excluded_from_tauri_latest_across_migration_drill(): void
    {
        Storage::fake('local');
        $svc = app(ReleaseService::class);
        $v1Sig = 'v1:key001:'.base64_encode(str_repeat('B', 64));

        // 1. Seed a legacy release that only has MyNet v1 signature & ordinary .pkg installer
        $legacyPkg = UploadedFile::fake()->create('mynet_darwin_arm64_v0.5.0.pkg', 128, 'application/octet-stream');
        $legacy = $svc->upload([
            'product' => 'mynet',
            'version' => 'v0.5.0',
            'platform' => 'darwin',
            'arch' => 'arm64',
            'channel' => 'stable',
            'signature' => $v1Sig,
            'is_stable' => true,
        ], $legacyPkg);

        // Ordinary manifest.json remains readable with v1 signature
        $manifest = $this->getJson('/d/mynet/manifest.json')->assertOk()->json();
        $this->assertSame($v1Sig, $manifest['versions']['v0.5.0']['artifacts'][0]['signature'] ?? null);

        // latest.json MUST NOT serve legacy v1-only record (returns defined 404 no-update response)
        $this->getJson('/d/mynet/latest.json?channel=stable')
            ->assertNotFound();

        // 2. Migration rollback + upgrade drill on isolated SQLite DB preserves legacy record
        $migration = require database_path('migrations/2026_12_14_000001_add_tauri_updater_columns_to_releases_table.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('releases', 'tauri_updater_signature'));
        $this->assertDatabaseHas('releases', [
            'release_id' => $legacy->release_id,
            'signature' => $v1Sig,
        ]);

        // Re-apply migration (upgrade)
        $migration->up();
        $this->assertTrue(Schema::hasColumn('releases', 'tauri_updater_signature'));
        $this->assertTrue(Schema::hasColumn('releases', 'tauri_updater_sha256'));
        $this->assertDatabaseHas('releases', [
            'release_id' => $legacy->release_id,
            'signature' => $v1Sig,
            'tauri_updater_signature' => null,
        ]);

        // After upgrade, manifest.json still works and latest.json still refuses to infer from v1 signature
        $this->getJson('/d/mynet/manifest.json')->assertOk();
        $this->getJson('/d/mynet/latest.json?channel=stable')->assertNotFound();
    }

    public function test_mixed_channels_never_add_beta_platform_to_stable(): void
    {
        Storage::fake('local');
        foreach (['stable' => 'arm64', 'beta' => 'amd64'] as $channel => $arch) {
            $release = app(ReleaseService::class)->upload([
                'product' => 'mynet', 'version' => 'v1.0.0', 'arch' => $arch,
                'platform' => 'darwin', 'channel' => $channel, 'is_stable' => $channel === 'stable',
                'tauri_updater_signature' => 'test-'.$channel,
            ], UploadedFile::fake()->create('test.pkg', 1), UploadedFile::fake()->create('test.app.tar.gz', 1));
            if ($channel === 'stable') {
                $release->forceFill(['created_at' => now()->addMinute()])->save();
            }
        }
        $this->getJson('/d/mynet/latest.json?channel=stable')->assertOk()
            ->assertJsonCount(1, 'platforms')->assertJsonPath('platforms.darwin-aarch64.signature', 'test-stable');
    }

    public function test_u03_filters_missing_file_tampered_sha_paused_beta_and_rejects_v1_signature_in_tauri_field(): void
    {
        Storage::fake('local');
        $svc = app(ReleaseService::class);
        $v1Sig = 'v1:key002:'.base64_encode(str_repeat('C', 64));

        // 1. Reject v1 signature string in tauri_updater_signature
        try {
            $svc->upload([
                'product' => 'mynet',
                'version' => 'v0.5.0',
                'platform' => 'darwin',
                'arch' => 'arm64',
                'channel' => 'stable',
                'signature' => $v1Sig,
                'tauri_updater_signature' => $v1Sig,
                'is_stable' => true,
            ], UploadedFile::fake()->create('mynet_darwin_arm64_v0.5.0.pkg', 64), UploadedFile::fake()->create('MyNet.app.tar.gz', 64));
            $this->fail('Expected RuntimeException when submitting v1 signature as tauri_updater_signature');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('v1', $e->getMessage());
        }

        // 2. Reject ordinary .pkg as tauri_updater_file
        try {
            $svc->upload([
                'product' => 'mynet',
                'version' => 'v0.5.0',
                'platform' => 'darwin',
                'arch' => 'arm64',
                'channel' => 'stable',
                'signature' => $v1Sig,
                'tauri_updater_signature' => 'dW50cnVzdGVkIGNvbW1lbnQ6IG1pbmlzaWdu',
                'is_stable' => true,
            ], UploadedFile::fake()->create('mynet_darwin_arm64_v0.5.0.pkg', 64), UploadedFile::fake()->create('MyNet.pkg', 64));
            $this->fail('Expected RuntimeException when submitting .pkg as tauri_updater_file');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('pkg', $e->getMessage());
        }

        // 3. Valid dual-signed beta release (v0.5.0-rc.6)
        $betaRelease = $svc->upload([
            'product' => 'mynet',
            'version' => 'v0.5.0-rc.6',
            'platform' => 'darwin',
            'arch' => 'arm64',
            'channel' => 'beta',
            'signature' => $v1Sig,
            'tauri_updater_signature' => 'tauri-minisig-rc6-arm64',
            'is_stable' => false,
        ], UploadedFile::fake()->create('mynet_darwin_arm64_v0.5.0-rc.6.pkg', 100), UploadedFile::fake()->create('MyNet.app.tar.gz', 80));

        // Stable channel MUST NOT serve beta release
        $this->getJson('/d/mynet/latest.json?channel=stable')->assertNotFound();

        // Beta channel serves dual-signed rc6 with independent updater archive URL & Tauri signature
        $betaResp = $this->getJson('/d/mynet/latest.json?channel=beta')
            ->assertOk()
            ->assertJsonPath('version', '0.5.0-rc.6')
            ->assertJsonPath('platforms.darwin-aarch64.signature', 'tauri-minisig-rc6-arm64');
        $updaterUrl = (string) $betaResp->json('platforms.darwin-aarch64.url');
        $this->assertStringEndsWith($betaRelease->tauri_updater_filename, $updaterUrl);

        // Ordinary manifest.json still carries v1 signature for the .pkg installer
        $manifest = $this->getJson('/d/mynet/manifest.json')->assertOk()->json();
        $this->assertSame($v1Sig, $manifest['versions']['v0.5.0-rc.6']['artifacts'][0]['signature'] ?? null);

        // Dedicated updater archive is downloadable via /d/mynet/{updater_filename}
        $this->get('/d/mynet/'.$betaRelease->tauri_updater_filename)
            ->assertOk();

        // 4. Paused release MUST NOT be served
        Release::where('id', $betaRelease->id)->update(['paused' => true]);
        $this->getJson('/d/mynet/latest.json?channel=beta')->assertNotFound();
        Release::where('id', $betaRelease->id)->update(['paused' => false]);

        // 5. Tampered updater file (SHA256 mismatch on disk) MUST NOT be served
        Storage::disk('local')->put($betaRelease->tauri_updater_file_path, 'tampered-bytes');
        $this->getJson('/d/mynet/latest.json?channel=beta')->assertNotFound();

        // 6. Missing updater file on disk MUST NOT be served
        Storage::disk('local')->delete($betaRelease->tauri_updater_file_path);
        $this->getJson('/d/mynet/latest.json?channel=beta')->assertNotFound();
    }

    public function test_darwin_pkg_main_file_reuses_tauri_updater_signature_and_serves_pkg_in_latest_json(): void
    {
        Storage::fake('local');
        $svc = app(ReleaseService::class);
        $v1Sig = 'v1:7785d077:'.base64_encode(str_repeat('D', 64));

        // Upload macOS .pkg with minisign tauri_updater_signature ONLY (no duplicate tauri_updater_file)
        $pkgRelease = $svc->upload([
            'product' => 'mynet',
            'version' => 'v0.5.0-rc.13',
            'platform' => 'darwin',
            'arch' => 'arm64',
            'channel' => 'beta',
            'signature' => $v1Sig,
            'tauri_updater_signature' => 'dW50cnVzdGVkIGNvbW1lbnQ6IG1pbmlzaWduLXBrZy1yYzEz',
            'is_stable' => false,
        ], UploadedFile::fake()->create('mynet_darwin_arm64_v0.5.0-rc.13.pkg', 256));

        $this->assertSame($pkgRelease->filename, $pkgRelease->tauri_updater_filename);
        $this->assertSame($pkgRelease->file_path, $pkgRelease->tauri_updater_file_path);
        $this->assertSame($pkgRelease->sha256, $pkgRelease->tauri_updater_sha256);

        $resp = $this->getJson('/d/mynet/latest.json?channel=beta')
            ->assertOk()
            ->assertJsonPath('version', '0.5.0-rc.13')
            ->assertJsonPath('platforms.darwin-aarch64.signature', 'dW50cnVzdGVkIGNvbW1lbnQ6IG1pbmlzaWduLXBrZy1yYzEz');

        $url = (string) $resp->json('platforms.darwin-aarch64.url');
        $this->assertStringEndsWith('/d/mynet/mynet_darwin_arm64_v0.5.0-rc.13.pkg', $url);

        // Downloadable via /d/mynet/{filename}
        $this->get('/d/mynet/'.$pkgRelease->filename)->assertOk();

        // Still rejects v1: signature in tauri_updater_signature for .pkg-only upload
        try {
            $svc->upload([
                'product' => 'mynet',
                'version' => 'v0.5.0-rc.14',
                'platform' => 'darwin',
                'arch' => 'arm64',
                'channel' => 'beta',
                'signature' => $v1Sig,
                'tauri_updater_signature' => $v1Sig,
                'is_stable' => false,
            ], UploadedFile::fake()->create('mynet_darwin_arm64_v0.5.0-rc.14.pkg', 128));
            $this->fail('Expected RuntimeException for v1: signature in tauri_updater_signature');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('v1', $e->getMessage());
        }
    }
}
