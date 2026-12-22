<?php

namespace Tests\Feature;

use App\Models\BundleManifest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InstallScriptEndpointTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function seedBundle(string $os, string $arch, array $extraTarget = [], string $channel = 'beta', string $version = '0.5.0-rc.16'): BundleManifest
    {
        $installers = [];
        if ($os === 'linux') {
            $file = "mynet-cli_{$os}_{$arch}_v{$version}.tgz";
            $installers[] = [
                'kind' => 'tgz', 'file' => $file, 'url' => "/d/v2/mynet-cli/installers/{$file}",
                'size' => 1234, 'sha256' => str_repeat('b', 64),
                'signature_ref' => "/d/v2/mynet-cli/installers/{$file}.sig",
            ];
        } else {
            $series = $extraTarget['sdk_series'] ?? '';
            $kind = $series === '25.12' ? 'apk' : 'ipk';
            $agent = "mynet-cli_openwrt_{$arch}_sdk-{$series}_v{$version}.{$kind}";
            $luci = $kind === 'apk'
                ? 'luci-app-mynet-2.2.0-r26121811.apk'
                : 'luci-app-mynet_2.2.0-r26121811_all.ipk';
            foreach ([$agent, $luci] as $i => $f) {
                $installers[] = [
                    'kind' => $kind, 'file' => $f, 'url' => "/d/v2/mynet-cli/installers/{$f}",
                    'size' => 1234, 'sha256' => str_repeat($i === 0 ? 'b' : 'c', 64),
                    'signature_ref' => "/d/v2/mynet-cli/installers/{$f}.sig",
                ];
            }
            // 清单里同时留着独立 TGZ：一键安装脚本必须不选它（它不带 LuCI）。
            $tgz = "mynet-cli_openwrt_{$arch}_sdk-{$series}_v{$version}.tgz";
            $installers[] = [
                'kind' => 'tgz', 'file' => $tgz, 'url' => "/d/v2/mynet-cli/installers/{$tgz}",
                'size' => 1234, 'sha256' => str_repeat('d', 64),
                'signature_ref' => "/d/v2/mynet-cli/installers/{$tgz}.sig",
            ];
        }
        $target = ['os' => $os, 'arch' => $arch] + $extraTarget;
        $targetKey = implode('|', [
            $target['os'], $target['arch'], $target['libc'] ?? '',
            $target['sdk_series'] ?? '', $target['abi'] ?? '', '0',
        ]);
        $raw = json_encode([
            'schema' => 2,
            'edition' => 'mynet-cli',
            'release_version' => $version,
            'channel' => $channel,
            'target' => $target,
            'recommended' => (object) [],
            'installers' => $installers,
            'revocations' => ['keys' => [], 'artifacts' => []],
        ], JSON_UNESCAPED_SLASHES);
        $sig = 'test-signature-'.$channel;
        $filePath = "bundles/test/{$channel}/{$os}_{$arch}.json";
        $sigPath = $filePath.'.sig';
        Storage::disk('local')->put($filePath, $raw);
        Storage::disk('local')->put($sigPath, $sig);

        return BundleManifest::create([
            'edition' => 'mynet-cli',
            'release_version' => $version,
            'channel' => $channel,
            'sequence' => 1,
            'key_id' => '7785d077',
            'issued_at' => now()->subHour(),
            'expires_at' => now()->addDay(),
            'target_key' => $targetKey,
            'target_os' => $os,
            'target_arch' => $arch,
            'target_libc' => $target['libc'] ?? null,
            'target_sdk_series' => $target['sdk_series'] ?? null,
            'target_abi' => $target['abi'] ?? null,
            'manifest_sha256' => hash('sha256', $raw),
            'signature' => $sig,
            'file_path' => $filePath,
            'sig_path' => $sigPath,
            'recommended_json' => '{}',
            'optional_packages_json' => null,
            'installers_json' => json_encode($installers, JSON_UNESCAPED_SLASHES),
            'revocations_json' => '{"keys":[],"artifacts":[]}',
            'paused' => false,
            'status' => 1,
        ]);
    }

    public function test_openwrt_script_installs_native_packages_with_the_luci_app(): void
    {
        $this->seedBundle('openwrt', 'arm64', ['libc' => 'musl', 'sdk_series' => '25.12']);

        $res = $this->get('/d/install/openwrt.sh?channel=beta');
        $res->assertOk();
        $res->assertHeader('Content-Type', 'text/plain; charset=utf-8');
        $body = $res->getContent();

        // 25.12 走 apk；把 mynet-cli 原生包和 luci-app-mynet 原生包一起装。
        $this->assertStringContainsString('mynet-cli_openwrt_arm64_sdk-25.12_v0.5.0-rc.16.apk', $body);
        $this->assertStringContainsString('luci-app-mynet-2.2.0-r26121811.apk', $body);
        $this->assertStringContainsString('apk add --allow-untrusted', $body);
        $this->assertStringContainsString(str_repeat('b', 64), $body);
        $this->assertStringContainsString(str_repeat('c', 64), $body);
        $this->assertStringContainsString('25.12:arm64)', $body);
        $this->assertStringContainsString('wget -qO-', $body);
        $this->assertStringContainsString('sha256sum', $body);
        $this->assertStringContainsString('cgi-bin/luci/admin/services/mynet/wizard', $body);
        $this->assertStringContainsString('channel: beta', $body);
        $this->assertStringNotContainsString('{{', $body);

        // 预检：下载大小 = 两个原生安装包 1234+1234 字节 → 3 KiB；安装需 3× + 2 MiB 余量，且在下载前检查
        $this->assertStringContainsString('DOWNLOAD_KB=3', $body);
        $this->assertStringContainsString('INSTALL_KB=2057', $body);
        $this->assertStringContainsString('空间不足', $body);
        $this->assertLessThan(
            strpos($body, "fetch_verify 'mynet-cli_openwrt_arm64_sdk-25.12_v0.5.0-rc.16.apk'"),
            strpos($body, 'check_space')
        );

        // 下载重试、超时、续传与进度显示（兼容 OpenWrt uclient-fetch）
        $this->assertStringContainsString('wget -T 30 -O', $body);
        $this->assertStringContainsString('wget -c -T 30 -O', $body);
        $this->assertStringContainsString('--progress-bar', $body);
        $this->assertStringContainsString('已重试 ${_max} 次', $body);

        // 不再使用独立 TGZ 安装路径
        $this->assertStringNotContainsString('tar -xzf', $body);
        $this->assertStringNotContainsString('sh "$tmp/install.sh"', $body);
        $this->assertStringNotContainsString(str_repeat('d', 64), $body);
        $this->assertValidPosixShell($body);
    }

    public function test_openwrt_opkg_series_uses_ipk_and_registers_generic_arm64_arch(): void
    {
        $this->seedBundle('openwrt', 'arm64', ['libc' => 'musl', 'sdk_series' => '24.10']);

        $body = $this->get('/d/install/openwrt.sh?channel=beta')->assertOk()->getContent();

        $this->assertStringContainsString('mynet-cli_openwrt_arm64_sdk-24.10_v0.5.0-rc.16.ipk', $body);
        $this->assertStringContainsString('luci-app-mynet_2.2.0-r26121811_all.ipk', $body);
        $this->assertStringContainsString('opkg install', $body);
        $this->assertStringContainsString('/var/opkg-lists', $body);
        $this->assertStringContainsString('opkg update', $body);
        $this->assertStringContainsString('aarch64_generic', $body);
        $this->assertStringContainsString('/etc/opkg/mynet-arch.conf', $body);
        $this->assertValidPosixShell($body);
    }

    public function test_openwrt_script_auto_selects_a_channel_with_a_bundle(): void
    {
        $this->seedBundle('openwrt', 'amd64', ['libc' => 'musl', 'sdk_series' => '23.05'], 'beta', '9.9.9');

        $res = $this->get('/d/install/openwrt.sh');
        $res->assertOk();
        $this->assertStringContainsString('channel: beta', $res->getContent());
        $this->assertStringContainsString('23.05:amd64)', $res->getContent());
    }

    public function test_openwrt_script_rejects_unknown_channel_and_missing_bundles(): void
    {
        $this->get('/d/install/openwrt.sh?channel=nightly')->assertStatus(422);
        $this->get('/d/install/openwrt.sh?channel=beta')->assertNotFound();
    }

    public function test_linux_script_embeds_the_installer_and_starts_the_onboard_wizard(): void
    {
        $this->seedBundle('linux', 'amd64', ['libc' => 'glibc']);

        $res = $this->get('/d/install/linux.sh?channel=beta');
        $res->assertOk();
        $res->assertHeader('Content-Type', 'text/plain; charset=utf-8');
        $body = $res->getContent();

        $this->assertStringContainsString('mynet-cli_linux_amd64_v0.5.0-rc.16.tgz', $body);
        $this->assertStringContainsString('sh "$tmp/install.sh" /opt/mynet', $body);
        $this->assertStringContainsString('onboard </dev/tty', $body);
        $this->assertStringContainsString('( : </dev/tty ) 2>/dev/null', $body);
        $this->assertStringContainsString('--skip-onboard', $body);
        $this->assertStringContainsString('MYNET_SKIP_ONBOARD', $body);
        $this->assertStringContainsString('"$bin" onboard --help >/dev/null 2>&1', $body);
        $this->assertStringContainsString('暂不支持终端向导', $body);
        $this->assertStringContainsString('install --prefix /opt/mynet --home /opt/mynet --gateways', $body);
        $this->assertStringContainsString('amd64)', $body);
        $this->assertValidPosixShell($body);
    }

    private function assertValidPosixShell(string $script): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'mynet-sh-');
        $this->assertNotFalse($tmp);
        file_put_contents($tmp, $script);
        try {
            $output = [];
            $code = 0;
            exec('sh -n '.escapeshellarg($tmp).' 2>&1', $output, $code);
            $this->assertSame(0, $code, "POSIX sh 语法检查失败:\n".implode("\n", $output));
        } finally {
            @unlink($tmp);
        }
    }
}
