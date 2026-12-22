<?php

namespace Tests\Feature;

use App\Services\Manifest\BundleInstallerStore;
use App\Services\Manifest\ReleaseManifestService;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class BundleLuciInstallerValidationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function doc(array $installers): array
    {
        return [
            'edition' => 'mynet-cli',
            'release_version' => '0.5.0-rc.16.9',
            'channel' => 'beta',
            'target' => ['os' => 'openwrt', 'arch' => 'amd64', 'libc' => 'musl', 'sdk_series' => '25.12'],
            'revocations' => ['artifacts' => []],
            'installers' => $installers,
        ];
    }

    private function verify(array $doc): void
    {
        $method = new \ReflectionMethod(ReleaseManifestService::class, 'verifyBundleInstallers');
        $method->setAccessible(true);
        $method->invoke(app(ReleaseManifestService::class), $doc);
    }

    private function luciEntry(string $file = 'luci-app-mynet-2.2.0-r261221134.apk', string $kind = 'apk'): array
    {
        $bytes = 'luci-native-payload';
        Storage::disk('local')->put("bundle-installers/mynet-cli/{$file}/artifact", $bytes);
        Storage::disk('local')->put("bundle-installers/mynet-cli/{$file}/signature", 'sig');

        return [
            'kind' => $kind,
            'file' => $file,
            'url' => BundleInstallerStore::url('mynet-cli', $file),
            'size' => strlen($bytes),
            'sha256' => hash('sha256', $bytes),
            'signature_ref' => BundleInstallerStore::url('mynet-cli', $file).'.sig',
        ];
    }

    public function test_openwrt_bundle_accepts_the_luci_native_apk_installer(): void
    {
        $this->verify($this->doc([$this->luciEntry()]));
        $this->assertTrue(true);
    }

    public function test_openwrt_bundle_rejects_a_luci_installer_with_a_wrong_digest(): void
    {
        $entry = $this->luciEntry();
        $entry['sha256'] = str_repeat('0', 64);
        $this->expectException(RuntimeException::class);
        $this->verify($this->doc([$entry]));
    }

    public function test_openwrt_2512_bundle_rejects_an_ipk_luci_installer(): void
    {
        $entry = $this->luciEntry('luci-app-mynet_2.2.0-r261221134_all.ipk', 'ipk');
        $this->expectException(RuntimeException::class);
        $this->verify($this->doc([$entry]));
    }

    public function test_unrelated_extra_installer_name_is_still_rejected(): void
    {
        $entry = $this->luciEntry('evil-extra.apk', 'apk');
        $this->expectException(RuntimeException::class);
        $this->verify($this->doc([$entry]));
    }
}
