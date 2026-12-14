<?php

namespace Tests\Unit;

use App\Services\Manifest\ManifestService;
use App\Services\Release\ReleaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReleaseSigningManifestTest extends TestCase
{
    use RefreshDatabase;

    public function test_upload_persists_signature_channel_rollout_and_exposes_in_manifest(): void
    {
        Storage::fake('local');

        $svc = app(ReleaseService::class);
        $file = UploadedFile::fake()->create('mynet_agent_linux_amd64_v0.5.0-rc.1.tgz', 64, 'application/gzip');

        $sig = 'v1:deadbeef:'.base64_encode(str_repeat('A', 64));
        $release = $svc->upload([
            'product' => 'mynet_agent',
            'version' => 'v0.5.0-rc.1',
            'platform' => 'linux',
            'arch' => 'amd64',
            'channel' => 'beta',
            'rollout_percent' => 25,
            'min_version' => 'v0.4.0',
            'paused' => false,
            'signature' => $sig,
            'is_stable' => false,
        ], $file);

        $this->assertSame($sig, $release->signature);
        $this->assertSame('beta', $release->channel);
        $this->assertSame(25, $release->rollout_percent);
        $this->assertSame('v0.4.0', $release->min_version);
        $this->assertFalse($release->paused);

        $manifest = app(ManifestService::class)->getManifest('mynet_agent');
        $this->assertNotNull($manifest);
        $this->assertSame('v0.5.0-rc.1', $manifest['latest']['beta']);
        $this->assertNull($manifest['latest']['stable']);

        $ver = $manifest['versions']['v0.5.0-rc.1'];
        $this->assertSame('beta', $ver['channel']);
        $this->assertSame(25, $ver['rollout_percent']);
        $this->assertSame('v0.4.0', $ver['min_version']);
        $this->assertFalse($ver['paused']);
        $this->assertSame($sig, $ver['artifacts'][0]['signature']);
    }

    public function test_tauri_latest_json_maps_platforms_and_filters_paused_or_unsigned(): void
    {
        Storage::fake('local');
        $svc = app(ReleaseService::class);

        $darwinPkg = UploadedFile::fake()->create('mynet_desktop_darwin_arm64_v0.5.0.pkg', 64, 'application/octet-stream');
        $darwinUpdater = UploadedFile::fake()->create('MyNet.app.tar.gz', 64, 'application/gzip');
        $winExe = UploadedFile::fake()->create('mynet_desktop_windows_amd64_v0.5.0.exe', 64, 'application/octet-stream');
        $winUpdater = UploadedFile::fake()->create('MyNet_x64-setup.nsis.zip', 64, 'application/zip');
        $pausedPkg = UploadedFile::fake()->create('mynet_desktop_darwin_arm64_v0.5.1.pkg', 64, 'application/octet-stream');
        $pausedUpdater = UploadedFile::fake()->create('MyNet-051.app.tar.gz', 64, 'application/gzip');

        $v1Sig = 'v1:deadbeef:'.base64_encode(str_repeat('A', 64));

        $svc->upload([
            'product' => 'mynet_desktop',
            'version' => 'v0.5.0',
            'platform' => 'darwin',
            'arch' => 'arm64',
            'channel' => 'stable',
            'signature' => $v1Sig,
            'tauri_updater_signature' => 'minisig-darwin-050',
            'is_stable' => true,
        ], $darwinPkg, $darwinUpdater);
        $svc->upload([
            'product' => 'mynet_desktop',
            'version' => 'v0.5.0',
            'platform' => 'windows',
            'arch' => 'amd64',
            'channel' => 'stable',
            'signature' => $v1Sig,
            'tauri_updater_signature' => 'minisig-win-050',
            'is_stable' => true,
        ], $winExe, $winUpdater);
        $svc->upload([
            'product' => 'mynet_desktop',
            'version' => 'v0.5.1',
            'platform' => 'darwin',
            'arch' => 'arm64',
            'channel' => 'stable',
            'paused' => true,
            'signature' => $v1Sig,
            'tauri_updater_signature' => 'minisig-darwin-051',
            'is_stable' => true,
        ], $pausedPkg, $pausedUpdater);

        $latest = app(ManifestService::class)->getTauriUpdaterManifest('mynet_desktop', 'stable');
        $this->assertNotNull($latest);
        $this->assertSame('0.5.0', $latest['version']);
        $this->assertSame('minisig-darwin-050', $latest['platforms']['darwin-aarch64']['signature']);
        $this->assertStringEndsWith('_updater.app.tar.gz', $latest['platforms']['darwin-aarch64']['url']);
        $this->assertSame('minisig-win-050', $latest['platforms']['windows-x86_64']['signature']);
        $this->assertStringEndsWith('_updater.nsis.zip', $latest['platforms']['windows-x86_64']['url']);
    }
}
