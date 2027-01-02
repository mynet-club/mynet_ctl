<?php

namespace Tests\Feature;

use App\Domain\Release\Services\PackageContractV2;
use App\Http\Controllers\Api\V1\KbController;
use App\Models\ApiToken;
use App\Models\BundleManifest;
use App\Models\PackageCandidate;
use App\Models\Release;
use App\Models\ReleaseManifest;
use App\Services\Manifest\BundleInstallerStore;
use App\Services\Release\ReleaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReleaseManifestContractTest extends TestCase
{
    use RefreshDatabase;

    private string $keyId = '';

    private string $secretKey = '';

    private string $publicKeyB64 = '';

    private string $apiTokenPlain = 'test-release-manifest-upload-token';

    /** @var array<string, int> */
    private array $pkgSeq = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $kp = sodium_crypto_sign_keypair();
        $this->secretKey = sodium_crypto_sign_secretkey($kp);
        $pubKey = sodium_crypto_sign_publickey($kp);
        $this->publicKeyB64 = base64_encode($pubKey);
        $this->keyId = substr(hash('sha256', $pubKey), 0, 8);
        $this->pkgSeq = [];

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

    private function signV2Bytes(string $rawBytes, string $domain): string
    {
        $payload = PackageContractV2::buildSigningPayload($domain, $rawBytes);
        $sig = sodium_crypto_sign_detached($payload, $this->secretKey);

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

    private function seedPkgRelease(string $version = 'v0.5.0-rc.13', string $channel = 'beta'): Release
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

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function makeCandidate(string $package, string $channel, array $target, array $overrides = []): array
    {
        $version = $overrides['version'] ?? ($channel === 'stable' ? '0.5.0' : '0.5.0-rc.14');
        $suffix = implode('-', array_filter([
            $target['os'] ?? 'linux',
            $target['arch'] ?? 'amd64',
            $target['libc'] ?? null,
            $target['abi'] ?? null,
        ]));
        $buildId = $overrides['build_id'] ?? "gh-pu08-{$package}-{$version}-{$suffix}";
        $sha = $overrides['sha256'] ?? hash('sha256', "pkg:{$package}:{$version}:{$buildId}");
        $manifestSha = $overrides['manifest_sha256'] ?? hash('sha256', "manifest:{$package}:{$version}:{$buildId}");

        $defaults = match ($package) {
            'mynet-updater' => [
                'provides' => ['updater' => ['version' => $version]],
                'requires' => (object) [],
                'install' => ['restart' => [], 'min_updater_version' => '1.0.0', 'reboot_required' => false],
            ],
            'mynet-desktop' => [
                'provides' => ['desktop_shell' => ['version' => $version]],
                'requires' => [
                    'mynet-agent' => ['localapi' => ['range' => '>=1.3.0,<2.0.0', 'features' => ['upgrade_plan']]],
                ],
                'install' => ['restart' => ['mynet-desktop'], 'min_updater_version' => '1.0.0', 'reboot_required' => false],
            ],
            'mynet-tray' => [
                'provides' => ['tray_shell' => ['version' => $version]],
                'requires' => [
                    'mynet-agent' => ['localapi' => ['range' => '>=1.3.0,<2.0.0']],
                ],
                'install' => ['restart' => ['mynet-tray'], 'min_updater_version' => '1.0.0', 'reboot_required' => false],
            ],
            'mynet-agent' => [
                'provides' => [
                    'localapi' => ['version' => '1.3.0', 'features' => ['upgrade_plan', 'upgrade_transaction']],
                    'nodeface' => ['version' => '1.0.0'],
                ],
                'requires' => [
                    'gnb' => ['gnb_proto' => ['range' => '>=1.6.0,<2.0.0', 'features' => ['p2_proxy']]],
                    'utc-client' => ['optional' => true, 'utc_proto' => ['range' => '>=2.0.0,<3.0.0']],
                ],
                'install' => ['restart' => ['mynetd'], 'min_updater_version' => '1.0.0', 'reboot_required' => false],
            ],
            'mynet-gui' => [
                'provides' => ['webui' => ['version' => '1.0.0']],
                'requires' => [
                    'mynet-agent' => ['localapi' => ['range' => '>=1.3.0,<2.0.0']],
                ],
                'install' => ['restart' => [], 'min_updater_version' => '1.0.0', 'reboot_required' => false],
            ],
            'gnb' => [
                'provides' => ['gnb_proto' => ['version' => '1.6.9', 'features' => ['p2_proxy']]],
                'requires' => (object) [],
                'install' => ['restart' => ['gnb'], 'min_updater_version' => '1.0.0', 'reboot_required' => false],
            ],
            'utc-client' => [
                'provides' => ['utc_proto' => ['version' => '2.0.0']],
                'requires' => (object) [],
                'install' => ['restart' => ['utcd'], 'min_updater_version' => '1.0.0', 'reboot_required' => false],
            ],
            'luci-app-mynet' => [
                'provides' => ['luci_ui' => ['version' => '1.0.0']],
                'requires' => [
                    'mynet-agent' => ['localapi' => ['range' => '>=1.3.0,<2.0.0']],
                ],
                'install' => ['restart' => ['rpcd'], 'min_updater_version' => '1.0.0', 'reboot_required' => false],
            ],
            default => [
                'provides' => (object) [],
                'requires' => (object) [],
                'install' => ['restart' => [], 'min_updater_version' => '1.0.0', 'reboot_required' => false],
            ],
        };

        return array_merge([
            'version' => $version,
            'build_id' => $buildId,
            'channel' => $channel,
            'target' => $target,
            'size' => 4194304,
            'unpacked_size' => 12582912,
            'url' => "/d/{$package}/builds/{$buildId}/pkg.tgz",
            'sha256' => $sha,
            'signature_ref' => "/d/{$package}/builds/{$buildId}/pkg.tgz.sig",
            'manifest_sha256' => $manifestSha,
        ], $defaults, $overrides);
    }

    /**
     * 注册一份 PU07 package-index-v2，返回候选列表以便构造 bundle-manifest。
     *
     * @param  list<array<string, mixed>>  $candidates
     * @param  array<string, mixed>  $indexOverrides
     */
    private function registerPackageIndex(string $package, string $channel, array $candidates, array $indexOverrides = []): void
    {
        $seqKey = "{$package}|{$channel}";
        $this->pkgSeq[$seqKey] = ($this->pkgSeq[$seqKey] ?? 0) + 1;
        $seq = $indexOverrides['sequence'] ?? $this->pkgSeq[$seqKey];

        $doc = array_merge([
            'schema' => 2,
            'package' => $package,
            'channel' => $channel,
            'sequence' => $seq,
            'issued_at' => '2026-12-18T00:00:00Z',
            'expires_at' => '2026-12-25T00:00:00Z',
            'key_id' => $this->keyId,
            'revocations' => ['keys' => [], 'artifacts' => []],
            'candidates' => $candidates,
        ], $indexOverrides);

        $raw = json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        $sig = $this->signV2Bytes($raw, PackageContractV2::DOMAIN_PKG_INDEX);

        $this->withHeader('Authorization', 'Bearer '.$this->apiTokenPlain)
            ->post('/api/v2/package-indexes', [
                'index' => UploadedFile::fake()->createWithContent('manifest.json', $raw),
                'signature' => $sig,
            ])
            ->assertSuccessful();
    }

    private function seedInstallerRelease(
        string $edition,
        string $releaseVersion,
        string $channel,
        string $os,
        string $arch,
        string $ext,
        ?string $customFilename = null,
        ?string $customSha = null,
        ?int $customSize = null
    ): Release {
        $vVer = str_starts_with($releaseVersion, 'v') ? $releaseVersion : "v{$releaseVersion}";
        $filename = $customFilename ?? "{$edition}_{$os}_{$arch}_{$vVer}.{$ext}";

        if ($customSha !== null || $customSize !== null) {
            $filePath = "releases/{$edition}/{$vVer}/{$filename}";
            Storage::disk('local')->put($filePath, 'fixture-installer-placeholder');

            return Release::create([
                'release_id' => random_int(100000, 99999999),
                'product' => $edition,
                'version' => $vVer,
                'platform' => $os,
                'arch' => $arch,
                'variant' => '',
                'kind' => in_array($ext, ['pkg', 'dmg', 'exe', 'ipk'], true) ? 'installer' : ($ext === 'apk' ? 'apk' : 'archive'),
                'filename' => $filename,
                'file_path' => $filePath,
                'file_size' => $customSize ?? 1024,
                'sha256' => $customSha ?? hash('sha256', 'fixture-installer-placeholder'),
                'is_stable' => $channel === 'stable',
                'channel' => $channel,
                'paused' => false,
                'is_latest' => true,
                'status' => 1,
            ]);
        }

        return app(ReleaseService::class)->upload([
            'product' => $edition,
            'version' => $vVer,
            'platform' => $os,
            'arch' => $arch,
            'channel' => $channel,
            'is_stable' => $channel === 'stable',
        ], UploadedFile::fake()->createWithContent($filename, "INSTALLER:{$edition}:{$os}:{$arch}:{$vVer}"));
    }

    /**
     * @param  array<string, array<string, mixed>>  $candidateByPkg
     * @param  list<string>  $optionalPkgs
     * @param  array<string, mixed>  $overrides
     */
    private function buildBundleJson(
        string $edition,
        string $releaseVersion,
        string $channel,
        int $sequence,
        array $target,
        array $candidateByPkg,
        Release|array $installer,
        string $installerKind,
        array $optionalPkgs = [],
        array $overrides = []
    ): string {
        $recommended = [];
        $optional = [];
        foreach ($candidateByPkg as $pkg => $cand) {
            $ref = [
                'version' => $cand['version'],
                'build_id' => $cand['build_id'],
                'sha256' => $cand['sha256'],
                'manifest_sha256' => $cand['manifest_sha256'],
            ];
            if (in_array($pkg, $optionalPkgs, true)) {
                $optional[$pkg] = $ref;
            } else {
                $recommended[$pkg] = $ref;
            }
        }

        $doc = [
            'schema' => 2,
            'edition' => $edition,
            'release_version' => $releaseVersion,
            'channel' => $channel,
            'sequence' => $sequence,
            'issued_at' => '2026-12-18T00:00:00Z',
            'expires_at' => '2026-12-25T00:00:00Z',
            'key_id' => $this->keyId,
            'target' => $target,
            'recommended' => $recommended,
            'installers' => [
                is_array($installer) ? $installer : [
                    'kind' => $installerKind,
                    'file' => $installer->filename,
                    'url' => "/d/{$edition}/{$installer->filename}",
                    'size' => (int) $installer->file_size,
                    'sha256' => $installer->sha256,
                    'signature_ref' => "/d/{$edition}/{$installer->filename}.sig",
                ],
            ],
            'revocations' => [
                'keys' => [],
                'artifacts' => [],
            ],
            'migration' => [
                'required' => false,
                'irreversible' => false,
            ],
        ];

        if ($optional !== []) {
            $doc['optional_packages'] = $optional;
        }

        $doc = array_merge($doc, $overrides);

        return json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    }

    private function uploadBundle(string $rawJson, ?string $sig = null, array $extra = [])
    {
        $sig ??= $this->signV2Bytes($rawJson, PackageContractV2::DOMAIN_BUNDLE_MANIFEST);

        return $this->withHeader('Authorization', 'Bearer '.$this->apiTokenPlain)
            ->post('/api/v2/bundle-manifests', array_merge([
                'manifest' => UploadedFile::fake()->createWithContent('bundle-manifest.json', $rawJson),
                'signature' => $sig,
            ], $extra));
    }

    /**
     * 为指定 edition + target 注册全套兼容候选，返回 pkg => candidate。
     *
     * @param  list<string>  $packages
     * @param  array<string, array<string, mixed>>  $perPkgOverrides
     * @return array<string, array<string, mixed>>
     */
    private function seedRegisteredPackageSet(
        string $channel,
        array $target,
        array $packages,
        array $perPkgOverrides = []
    ): array {
        $result = [];
        foreach ($packages as $pkg) {
            $pkgTarget = in_array($pkg, ['mynet-gui', 'luci-app-mynet'], true)
                ? ['os' => 'any', 'arch' => 'all', 'platform_independent' => true]
                : $target;

            $overrides = $perPkgOverrides[$pkg] ?? [];
            if ($pkg === 'mynet-updater' && ! isset($overrides['version'])) {
                $overrides['version'] = '1.0.0';
            }
            if ($pkg === 'gnb' && ! isset($overrides['version'])) {
                $overrides['version'] = '1.6.9';
            }
            if ($pkg === 'utc-client' && ! isset($overrides['version'])) {
                $overrides['version'] = '2.0.0';
            }

            $cand = $this->makeCandidate($pkg, $channel, $pkgTarget, $overrides);
            $this->registerPackageIndex($pkg, $channel, [$cand]);
            $result[$pkg] = $cand;
        }

        return $result;
    }

    // =========================================================================
    // 旧链路兼容回归测试（release-manifest.json + mynet-release-file-v1）
    // =========================================================================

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

        // 验证旧 mynet-release-file-v1 原始字节签名有效
        PackageContractV2::verifyRawSignature(
            PackageContractV2::DOMAIN_LEGACY_FILE_V1,
            $latestResp->getContent(),
            trim($sigResp->getContent()),
            [$this->keyId => $this->publicKeyB64]
        );

        $verResp = $this->get('/d/mynet/releases/v0.5.0-rc.13/release-manifest.json')->assertOk();
        $this->assertSame($raw, $verResp->getContent());

        $verSigResp = $this->get('/d/mynet/releases/v0.5.0-rc.13/release-manifest.json.sig')->assertOk();
        $this->assertSame($sig, trim($verSigResp->getContent()));

        PackageContractV2::verifyRawSignature(
            PackageContractV2::DOMAIN_LEGACY_FILE_V1,
            $verResp->getContent(),
            trim($verSigResp->getContent()),
            [$this->keyId => $this->publicKeyB64]
        );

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

    // =========================================================================
    // PU08 正例：三档 edition（mynet / mynet-lite / mynet-cli）按目标登记与分发
    // =========================================================================

    public function test_pu08_three_editions_register_serve_and_verify_domain_separated_signatures(): void
    {
        // 1. mynet (Desktop) on darwin/arm64 (stable)
        $darwinTarget = ['os' => 'darwin', 'arch' => 'arm64', 'libc' => 'darwin'];
        $desktopCands = $this->seedRegisteredPackageSet('stable', $darwinTarget, [
            'mynet-updater', 'mynet-desktop', 'mynet-agent', 'mynet-gui', 'gnb', 'utc-client',
        ]);
        $desktopInstaller = $this->seedInstallerRelease('mynet', '0.5.0', 'stable', 'darwin', 'arm64', 'pkg');
        $desktopRaw = $this->buildBundleJson('mynet', '0.5.0', 'stable', 1, $darwinTarget, $desktopCands, $desktopInstaller, 'pkg');

        $this->uploadBundle($desktopRaw, null, ['edition' => 'mynet', 'release_version' => '0.5.0', 'channel' => 'stable'])
            ->assertCreated()
            ->assertJsonPath('idempotent', false)
            ->assertJsonPath('data.edition', 'mynet')
            ->assertJsonPath('data.sequence', 1);

        // 2. mynet-lite on darwin/arm64 (需 mynet-tray，无需 mynet-desktop) 与 linux/amd64/glibc (无需 mynet-tray)
        $liteDarwinCands = $this->seedRegisteredPackageSet('stable', $darwinTarget, [
            'mynet-updater', 'mynet-tray', 'mynet-agent', 'mynet-gui', 'gnb', 'utc-client',
        ]);
        $liteDarwinInstaller = $this->seedInstallerRelease('mynet-lite', '0.5.0', 'stable', 'darwin', 'arm64', 'pkg');
        $liteDarwinRaw = $this->buildBundleJson('mynet-lite', '0.5.0', 'stable', 1, $darwinTarget, $liteDarwinCands, $liteDarwinInstaller, 'pkg');
        $this->uploadBundle($liteDarwinRaw)->assertCreated();

        $linuxTarget = ['os' => 'linux', 'arch' => 'amd64', 'libc' => 'glibc'];
        $liteLinuxCands = $this->seedRegisteredPackageSet('stable', $linuxTarget, [
            'mynet-updater', 'mynet-agent', 'mynet-gui', 'gnb', 'utc-client',
        ]);
        $liteLinuxInstaller = $this->seedInstallerRelease('mynet-lite', '0.5.0', 'stable', 'linux', 'amd64', 'tgz');
        $liteLinuxRaw = $this->buildBundleJson('mynet-lite', '0.5.0', 'stable', 1, $linuxTarget, $liteLinuxCands, $liteLinuxInstaller, 'tgz');
        $this->uploadBundle($liteLinuxRaw)->assertCreated();

        // 3. mynet-cli on linux/amd64/glibc (无需 desktop_shell / mynet-gui / mynet-tray，utc-client 必需)
        $cliLinuxCands = $this->seedRegisteredPackageSet('stable', $linuxTarget, [
            'mynet-updater', 'mynet-agent', 'gnb', 'utc-client',
        ]);
        $cliLinuxInstaller = $this->seedInstallerRelease('mynet-cli', '0.5.0', 'stable', 'linux', 'amd64', 'tgz');
        $cliLinuxRaw = $this->buildBundleJson('mynet-cli', '0.5.0', 'stable', 1, $linuxTarget, $cliLinuxCands, $cliLinuxInstaller, 'tgz');
        $this->uploadBundle($cliLinuxRaw)->assertCreated();

        // 4. mynet-cli on openwrt/arm64 (带可选 luci-app-mynet 与 ipk 安装器)
        $openwrtTarget = ['os' => 'openwrt', 'arch' => 'arm64', 'libc' => 'musl', 'sdk_series' => '24.10', 'abi' => 'aarch64_generic'];
        $cliOwrtCands = $this->seedRegisteredPackageSet('stable', $openwrtTarget, [
            'mynet-updater', 'mynet-agent', 'gnb', 'utc-client', 'luci-app-mynet',
        ]);
        $cliOwrtInstaller = $this->seedInstallerRelease('mynet-cli', '0.5.0', 'stable', 'openwrt', 'arm64', 'ipk');
        $cliOwrtRaw = $this->buildBundleJson('mynet-cli', '0.5.0', 'stable', 1, $openwrtTarget, $cliOwrtCands, $cliOwrtInstaller, 'ipk', ['luci-app-mynet']);
        $this->uploadBundle($cliOwrtRaw)->assertCreated();

        // 5. 逐档查询并做原始字节域隔离验签（短路径 + /d/v2 路径 + sequence + release_version）
        $cliResp = $this->get('/d/mynet-cli/bundle-manifest.json?channel=stable&os=linux&arch=amd64&libc=glibc')
            ->assertHeader('Access-Control-Allow-Origin', 'https://www.mynet.club')
            ->assertOk()
            ->assertHeader('X-Bundle-Schema', '2')
            ->assertHeader('X-Bundle-Edition', 'mynet-cli')
            ->assertHeader('X-Bundle-Version', '0.5.0')
            ->assertHeader('X-Bundle-Sequence', '1')
            ->assertHeader('X-Manifest-SHA256', hash('sha256', $cliLinuxRaw));
        $this->assertSame($cliLinuxRaw, $cliResp->getContent());

        $cliSig = trim($this->get('/d/mynet-cli/bundle-manifest.json.sig?channel=stable&os=linux&arch=amd64&libc=glibc')->assertOk()->getContent());
        PackageContractV2::verifyRawSignature(
            PackageContractV2::DOMAIN_BUNDLE_MANIFEST,
            $cliResp->getContent(),
            $cliSig,
            [$this->keyId => $this->publicKeyB64]
        );

        // /d/v2 路径、按序号、按版本号（支持带或不带前导 v）均返回完全一致的原始字节
        $this->assertSame($desktopRaw, $this->get('/d/v2/mynet/bundle-manifest.json?channel=stable&os=darwin&arch=arm64')->assertOk()->getContent());
        $this->assertSame($liteLinuxRaw, $this->get('/d/v2/mynet-lite/sequences/1/bundle-manifest.json?channel=stable&os=linux&arch=amd64&libc=glibc')->assertOk()->getContent());
        $this->assertSame($cliOwrtRaw, $this->get('/d/mynet-cli/releases/v0.5.0/bundle-manifest.json?channel=stable&os=openwrt&arch=arm64&libc=musl&sdk_series=24.10&abi=aarch64_generic')->assertOk()->getContent());
        $this->get('/d/mynet-cli/releases/0.5.0/bundle-manifest.json.sig?channel=stable&os=openwrt&arch=arm64&libc=musl&sdk_series=24.10&abi=aarch64_generic')->assertOk();

        // 目录端点 /d/v2/bundles.json 覆盖三档 edition
        $this->getJson('/d/v2/bundles.json')
            ->assertHeader('Access-Control-Allow-Origin', 'https://www.mynet.club')
            ->assertOk()
            ->assertJsonPath('schema', 2)
            ->assertJsonCount(1, 'editions.mynet.channels.stable')
            ->assertJsonCount(2, 'editions.mynet-lite.channels.stable')
            ->assertJsonCount(2, 'editions.mynet-cli.channels.stable');
    }

    public function test_pu08_legacy_pu01_cli_requires_utc_promotion_and_serves_resigned_bytes(): void
    {
        $fixtureDir = base_path('docs/knowledge-base/spec/fixtures/package-upgrade-v2.1');
        $vectors = json_decode((string) file_get_contents($fixtureDir.'/signing-vectors.json'), true, 512, JSON_THROW_ON_ERROR);
        $cliRaw = (string) file_get_contents($fixtureDir.'/valid/bundle-manifest-cli.json');
        $cliSig = trim((string) file_get_contents($fixtureDir.'/valid/bundle-manifest-cli.json.sig'));
        $cliDoc = json_decode($cliRaw, true, 512, JSON_THROW_ON_ERROR);

        config()->set('mynet.release_public_keys', [
            $this->keyId => $this->publicKeyB64,
            $vectors['test_key_id'] => $vectors['test_public_key_b64'],
        ]);

        // 按 PU01 CLI 样本精确登记产品候选与安装器
        $allPkgs = array_merge($cliDoc['recommended'], $cliDoc['optional_packages']);
        foreach ($allPkgs as $pkg => $spec) {
            $cand = $this->makeCandidate($pkg, 'beta', $cliDoc['target'], [
                'version' => $spec['version'],
                'build_id' => $spec['build_id'],
                'sha256' => $spec['sha256'],
                'manifest_sha256' => $spec['manifest_sha256'],
            ]);
            $this->registerPackageIndex($pkg, 'beta', [$cand]);
        }

        $inst = $cliDoc['installers'][0];
        $this->seedInstallerRelease(
            'mynet-cli',
            $cliDoc['release_version'],
            'beta',
            $cliDoc['target']['os'],
            $cliDoc['target']['arch'],
            'tgz',
            $inst['file'],
            $inst['sha256'],
            $inst['size']
        );

        // 保留 PU01 原始签名向量，验证旧版可选 UTC 清单被拒绝。
        $this->uploadBundle($cliRaw, $cliSig)->assertUnprocessable()
            ->assertJsonPath('message', 'edition mynet-cli (linux) 缺少必需组件: utc-client');

        $cliDoc['recommended']['utc-client'] = $cliDoc['optional_packages']['utc-client'];
        unset($cliDoc['optional_packages']);
        $cliDoc['key_id'] = $this->keyId;
        $cliRaw = json_encode($cliDoc, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)."\n";
        $cliSig = $this->signV2Bytes($cliRaw, PackageContractV2::DOMAIN_BUNDLE_MANIFEST);
        $this->uploadBundle($cliRaw, $cliSig, ['edition' => 'mynet-cli', 'channel' => 'beta'])
            ->assertCreated()
            ->assertJsonPath('data.sequence', 14);

        $served = $this->get('/d/mynet-cli/bundle-manifest.json?channel=beta&os=linux&arch=amd64&libc=glibc')->assertOk()->getContent();
        $servedSig = trim($this->get('/d/mynet-cli/bundle-manifest.json.sig?channel=beta&os=linux&arch=amd64&libc=glibc')->assertOk()->getContent());
        $this->assertSame($cliRaw, $served);
        $this->assertSame($cliSig, $servedSig);

        PackageContractV2::verifyRawSignature(
            PackageContractV2::DOMAIN_BUNDLE_MANIFEST,
            $served,
            $servedSig,
            [$this->keyId => $this->publicKeyB64]
        );
    }

    // =========================================================================
    // PU08 反例：缺件、摘要错、目标错、依赖无解、域隔离、schema 严格性
    // =========================================================================

    public function test_pu08_rejects_revoked_index_signer_and_damaged_dependency_record(): void
    {
        $target = ['os' => 'linux', 'arch' => 'amd64', 'libc' => 'glibc'];
        $candidates = $this->seedRegisteredPackageSet('stable', $target, ['mynet-updater', 'mynet-agent', 'gnb', 'utc-client']);
        $installer = $this->seedInstallerRelease('mynet-cli', '0.5.0', 'stable', 'linux', 'amd64', 'tgz');
        $oldKey = $this->keyId;
        $pair = sodium_crypto_sign_keypair();
        $public = sodium_crypto_sign_publickey($pair);
        $this->secretKey = sodium_crypto_sign_secretkey($pair);
        $this->keyId = substr(hash('sha256', $public), 0, 8);
        config()->set('mynet.release_public_keys', [$oldKey => $this->publicKeyB64, $this->keyId => base64_encode($public)]);
        $raw = $this->buildBundleJson('mynet-cli', '0.5.0', 'stable', 1, $target, $candidates, $installer, 'tgz');
        $doc = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        $doc->revocations->keys = [$oldKey];
        $this->uploadBundle(json_encode($doc, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES))->assertStatus(422);
        $this->assertSame(1, PackageCandidate::where('package', 'mynet-agent')->update(['requires_json' => 'null']));
        $this->uploadBundle($raw)->assertStatus(422);
        $this->assertDatabaseCount('bundle_manifests', 0);
    }

    public function test_pu08_rejects_missing_components_wrong_digests_and_target_mismatches(): void
    {
        $linuxTarget = ['os' => 'linux', 'arch' => 'amd64', 'libc' => 'glibc'];
        $cands = $this->seedRegisteredPackageSet('stable', $linuxTarget, ['mynet-updater', 'mynet-agent', 'gnb', 'utc-client']);
        $installer = $this->seedInstallerRelease('mynet-cli', '0.5.0', 'stable', 'linux', 'amd64', 'tgz');

        // 1. 未认证 -> 401
        $this->withoutHeader('Authorization')->postJson('/api/v2/bundle-manifests', [])->assertStatus(401);

        // 2. 缺件：mynet-cli 缺少必需组件 gnb -> 422
        $missingGnb = $cands;
        unset($missingGnb['gnb']);
        $this->uploadBundle($this->buildBundleJson('mynet-cli', '0.5.0', 'stable', 1, $linuxTarget, $missingGnb, $installer, 'tgz'))
            ->assertStatus(422);

        // 3. 错域签名（使用 mynet-index-v2 或 mynet-release-file-v1 签名）-> 422
        $validRaw = $this->buildBundleJson('mynet-cli', '0.5.0', 'stable', 1, $linuxTarget, $cands, $installer, 'tgz');
        $this->uploadBundle($validRaw, $this->signV2Bytes($validRaw, PackageContractV2::DOMAIN_PKG_INDEX))->assertStatus(422);
        $this->uploadBundle($validRaw, $this->signManifestBytes($validRaw))->assertStatus(422);

        // 4. 摘要错：候选 sha256 与已登记候选不一致 -> 422
        $wrongSha = $cands;
        $wrongSha['gnb']['sha256'] = str_repeat('f', 64);
        $this->uploadBundle($this->buildBundleJson('mynet-cli', '0.5.0', 'stable', 1, $linuxTarget, $wrongSha, $installer, 'tgz'))
            ->assertStatus(422);

        // 5. 摘要错：候选 manifest_sha256 与已登记候选不一致 -> 422
        $wrongManifestSha = $cands;
        $wrongManifestSha['mynet-agent']['manifest_sha256'] = str_repeat('e', 64);
        $this->uploadBundle($this->buildBundleJson('mynet-cli', '0.5.0', 'stable', 1, $linuxTarget, $wrongManifestSha, $installer, 'tgz'))
            ->assertStatus(422);

        // 6. 版本错：候选 version 与已登记候选不一致 -> 422
        $wrongVer = $cands;
        $wrongVer['gnb']['version'] = '1.6.8';
        $this->uploadBundle($this->buildBundleJson('mynet-cli', '0.5.0', 'stable', 1, $linuxTarget, $wrongVer, $installer, 'tgz'))
            ->assertStatus(422);

        // 7. 目标错：引用 musl 候选到 glibc bundle -> 422
        $muslTarget = ['os' => 'linux', 'arch' => 'amd64', 'libc' => 'musl'];
        $muslGnb = $this->makeCandidate('gnb', 'stable', $muslTarget, ['version' => '1.6.9']);
        $this->registerPackageIndex('gnb', 'stable', [$cands['gnb'], $muslGnb]);
        $wrongTarget = $cands;
        $wrongTarget['gnb'] = $muslGnb;
        $this->uploadBundle($this->buildBundleJson('mynet-cli', '0.5.0', 'stable', 1, $linuxTarget, $wrongTarget, $installer, 'tgz'))
            ->assertStatus(422);

        // 8. 安装器摘要错或未登记 -> 422
        $badInstDoc = json_decode($validRaw, true, 512, JSON_THROW_ON_ERROR);
        $badInstDoc['installers'][0]['sha256'] = str_repeat('0', 64);
        $this->uploadBundle(json_encode($badInstDoc, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))->assertStatus(422);

        $missingInstDoc = json_decode($validRaw, true, 512, JSON_THROW_ON_ERROR);
        $missingInstDoc['installers'][0]['file'] = 'mynet-cli_linux_amd64_v0.5.0-missing.tgz';
        $this->uploadBundle(json_encode($missingInstDoc, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))->assertStatus(422);

        // 9. edition 规则违例：mynet-lite darwin 缺少 mynet-tray；mynet-cli linux 带 luci-app-mynet -> 422
        $darwinTarget = ['os' => 'darwin', 'arch' => 'arm64', 'libc' => 'darwin'];
        $liteNoTray = $this->seedRegisteredPackageSet('stable', $darwinTarget, ['mynet-updater', 'mynet-agent', 'mynet-gui', 'gnb', 'utc-client']);
        $litePkg = $this->seedInstallerRelease('mynet-lite', '0.5.0', 'stable', 'darwin', 'arm64', 'pkg');
        $this->uploadBundle($this->buildBundleJson('mynet-lite', '0.5.0', 'stable', 1, $darwinTarget, $liteNoTray, $litePkg, 'pkg'))
            ->assertStatus(422);

        $luciCand = $this->makeCandidate('luci-app-mynet', 'stable', ['os' => 'any', 'arch' => 'all', 'platform_independent' => true]);
        $this->registerPackageIndex('luci-app-mynet', 'stable', [$luciCand]);
        $cliWithLuci = $cands + ['luci-app-mynet' => $luciCand];
        $this->uploadBundle($this->buildBundleJson('mynet-cli', '0.5.0', 'stable', 1, $linuxTarget, $cliWithLuci, $installer, 'tgz', ['luci-app-mynet']))
            ->assertStatus(422);

        // 10. 重复 JSON 键、空数组代替对象、stable 预发布 -> 422
        $dupKeyRaw = '{"schema":2,"schema":2,"edition":"mynet-cli"}';
        $this->uploadBundle($dupKeyRaw)->assertStatus(422);

        $arrayOptDoc = json_decode($validRaw, true, 512, JSON_THROW_ON_ERROR);
        $arrayOptDoc['optional_packages'] = [];
        $this->uploadBundle(json_encode($arrayOptDoc, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))->assertStatus(422);
    }

    public function test_pu08_rejects_unresolvable_dependencies_and_min_updater_mismatch(): void
    {
        $linuxTarget = ['os' => 'linux', 'arch' => 'amd64', 'libc' => 'glibc'];
        $installer = $this->seedInstallerRelease('mynet-cli', '0.5.0', 'stable', 'linux', 'amd64', 'tgz');

        // Case 1: gnb 协议版本 1.5.0 不满足 mynet-agent 要求的 >=1.6.0,<2.0.0 -> 422
        $candsBadProto = $this->seedRegisteredPackageSet('stable', $linuxTarget, ['mynet-updater', 'mynet-agent', 'gnb', 'utc-client'], [
            'gnb' => [
                'version' => '1.5.0',
                'build_id' => 'gh-gnb-150-bad',
                'provides' => ['gnb_proto' => ['version' => '1.5.0', 'features' => ['p2_proxy']]],
            ],
        ]);
        $this->uploadBundle($this->buildBundleJson('mynet-cli', '0.5.0', 'stable', 1, $linuxTarget, $candsBadProto, $installer, 'tgz'))
            ->assertStatus(422);

        // Case 2: gnb 缺少必选能力 p2_proxy -> 422
        $candsNoFeat = $this->seedRegisteredPackageSet('stable', $linuxTarget, ['mynet-updater', 'mynet-agent', 'gnb', 'utc-client'], [
            'gnb' => [
                'version' => '1.7.0',
                'build_id' => 'gh-gnb-170-nofeat',
                'provides' => ['gnb_proto' => ['version' => '1.7.0', 'features' => []]],
            ],
        ]);
        $this->uploadBundle($this->buildBundleJson('mynet-cli', '0.5.0', 'stable', 1, $linuxTarget, $candsNoFeat, $installer, 'tgz'))
            ->assertStatus(422);

        // Case 3: recommended 中的 utc-client 协议不满足 mynet-agent 可选依赖 >=2.0.0,<3.0.0 -> 422
        $candsBadOpt = $this->seedRegisteredPackageSet('stable', $linuxTarget, ['mynet-updater', 'mynet-agent', 'gnb', 'utc-client'], [
            'utc-client' => [
                'version' => '1.9.0',
                'build_id' => 'gh-utc-190-bad',
                'provides' => ['utc_proto' => ['version' => '1.9.0']],
            ],
        ]);
        $this->uploadBundle($this->buildBundleJson('mynet-cli', '0.5.0', 'stable', 1, $linuxTarget, $candsBadOpt, $installer, 'tgz'))
            ->assertStatus(422);

        // Case 4: mynet-agent 要求 min_updater_version=2.0.0 但 mynet-updater 为 1.0.0 -> 422
        $candsOldUpdater = $this->seedRegisteredPackageSet('stable', $linuxTarget, ['mynet-updater', 'mynet-agent', 'gnb', 'utc-client'], [
            'mynet-agent' => [
                'version' => '0.5.1',
                'build_id' => 'gh-agent-051-minupd',
                'install' => ['restart' => ['mynetd'], 'min_updater_version' => '2.0.0', 'reboot_required' => false],
            ],
        ]);
        $this->uploadBundle($this->buildBundleJson('mynet-cli', '0.5.0', 'stable', 1, $linuxTarget, $candsOldUpdater, $installer, 'tgz'))
            ->assertStatus(422);
    }

    // =========================================================================
    // PU08 健壮性：幂等/冲突/回退/替包拦截、落盘回滚、损坏不回退、数字 key_id、目标消歧、迁移演练
    // =========================================================================

    public function test_pu08_idempotency_conflict_rollback_no_silent_replace_and_corrupt_no_fallback(): void
    {
        $linuxTarget = ['os' => 'linux', 'arch' => 'amd64', 'libc' => 'glibc'];
        $cands = $this->seedRegisteredPackageSet('stable', $linuxTarget, ['mynet-updater', 'mynet-agent', 'gnb', 'utc-client']);
        $installer = $this->seedInstallerRelease('mynet-cli', '0.5.0', 'stable', 'linux', 'amd64', 'tgz');

        // 发布 seq 2
        $seq2Raw = $this->buildBundleJson('mynet-cli', '0.5.0', 'stable', 2, $linuxTarget, $cands, $installer, 'tgz');
        $this->uploadBundle($seq2Raw)->assertCreated()->assertJsonPath('idempotent', false);

        // 1. 幂等重传 -> 200
        $this->uploadBundle($seq2Raw)->assertOk()->assertJsonPath('idempotent', true);

        // 2. 同序号不同内容 -> 409
        $seq2Modified = $this->buildBundleJson('mynet-cli', '0.5.0', 'stable', 2, $linuxTarget, $cands, $installer, 'tgz', [], [
            'expires_at' => '2026-12-26T00:00:00Z',
        ]);
        $this->uploadBundle($seq2Modified)->assertStatus(409);

        // 3. 序号回退（seq 1 < seq 2）-> 409
        $seq1Raw = $this->buildBundleJson('mynet-cli', '0.5.0', 'stable', 1, $linuxTarget, $cands, $installer, 'tgz');
        $this->uploadBundle($seq1Raw)->assertStatus(409);

        // 4. seq 3 同 release_version 仅刷新 expires_at（推荐包和安装器不变）-> 201
        $seq3Refresh = $this->buildBundleJson('mynet-cli', '0.5.0', 'stable', 3, $linuxTarget, $cands, $installer, 'tgz', [], [
            'expires_at' => '2026-12-30T00:00:00Z',
        ]);
        $this->uploadBundle($seq3Refresh)->assertCreated();

        // 5. seq 4 同 release_version 企图静默替换 gnb 候选 -> 409
        $gnbNew = $this->makeCandidate('gnb', 'stable', $linuxTarget, ['version' => '1.6.11', 'build_id' => 'gh-gnb-1611']);
        $this->registerPackageIndex('gnb', 'stable', [$cands['gnb'], $gnbNew]);
        $candsReplaced = $cands;
        $candsReplaced['gnb'] = $gnbNew;
        $seq4Replace = $this->buildBundleJson('mynet-cli', '0.5.0', 'stable', 4, $linuxTarget, $candsReplaced, $installer, 'tgz');
        $this->uploadBundle($seq4Replace)->assertStatus(409);

        // 6. 最高序号 seq 3 磁盘损坏后返回 404，绝不回退到 seq 2（而显式 sequences/2 仍可用）
        $latestRecord = BundleManifest::where('edition', 'mynet-cli')->where('sequence', 3)->firstOrFail();
        Storage::disk('local')->put($latestRecord->file_path, 'corrupted-bundle-bytes');
        $this->get('/d/mynet-cli/bundle-manifest.json?channel=stable&os=linux&arch=amd64&libc=glibc')->assertNotFound();
        $this->get('/d/mynet-cli/bundle-manifest.json.sig?channel=stable&os=linux&arch=amd64&libc=glibc')->assertNotFound();
        $this->get('/d/mynet-cli/sequences/2/bundle-manifest.json?channel=stable&os=linux&arch=amd64&libc=glibc')->assertOk();

        // 7. 签名文件损坏同样返回 404
        $seq2Record = BundleManifest::where('edition', 'mynet-cli')->where('sequence', 2)->firstOrFail();
        Storage::disk('local')->put($seq2Record->sig_path, 'corrupted-sig');
        $this->get('/d/mynet-cli/sequences/2/bundle-manifest.json.sig?channel=stable&os=linux&arch=amd64&libc=glibc')->assertNotFound();
    }

    public function test_pu08_storage_failure_rollback_numeric_key_id_target_disambiguation_and_migration(): void
    {
        // 1. 全数字 key_id 保留信任映射（防 PHP array_merge 重排数字键）
        $foundNumeric = false;
        for ($i = 0; $i < 2000; $i++) {
            $kp = sodium_crypto_sign_seed_keypair(hash('sha256', "PU08-numeric-key-{$i}", true));
            $pub = sodium_crypto_sign_publickey($kp);
            $id = substr(hash('sha256', $pub), 0, 8);
            if (preg_match('/^[1-9][0-9]{7}$/D', $id)) {
                $this->secretKey = sodium_crypto_sign_secretkey($kp);
                $this->publicKeyB64 = base64_encode($pub);
                $this->keyId = $id;
                config()->set('mynet.release_public_keys', [$id => $this->publicKeyB64]);
                $foundNumeric = true;
                break;
            }
        }
        $this->assertTrue($foundNumeric, 'Expected deterministic numeric key_id fixture');

        $glibcTarget = ['os' => 'linux', 'arch' => 'amd64', 'libc' => 'glibc'];
        $muslTarget = ['os' => 'linux', 'arch' => 'amd64', 'libc' => 'musl'];
        $glibcCands = $this->seedRegisteredPackageSet('stable', $glibcTarget, ['mynet-updater', 'mynet-agent', 'gnb', 'utc-client']);
        $installer = $this->seedInstallerRelease('mynet-cli', '0.5.0', 'stable', 'linux', 'amd64', 'tgz');
        $glibcRaw = $this->buildBundleJson('mynet-cli', '0.5.0', 'stable', 1, $glibcTarget, $glibcCands, $installer, 'tgz');

        // 2. 落盘失败回滚事务且不消耗序号，恢复后重试成功
        Storage::disk('local')->put('bundle-manifests', 'blocks directory creation');
        $this->uploadBundle($glibcRaw)->assertUnprocessable();
        $this->assertDatabaseCount('bundle_manifests', 0);
        Storage::disk('local')->delete('bundle-manifests');
        $this->uploadBundle($glibcRaw)->assertCreated();

        // 3. 再登记同 os/arch 不同 libc（musl），验证未指定 libc 时报 422 消歧，指定后精确命中
        $muslCands = [];
        foreach (['mynet-updater', 'mynet-agent', 'gnb', 'utc-client'] as $pkg) {
            $ver = match ($pkg) {
                'mynet-updater' => '1.0.0',
                'gnb' => '1.6.9',
                'utc-client' => '2.0.0',
                default => '0.5.0',
            };
            $muslCand = $this->makeCandidate($pkg, 'stable', $muslTarget, ['version' => $ver]);
            $this->registerPackageIndex($pkg, 'stable', [$glibcCands[$pkg], $muslCand]);
            $muslCands[$pkg] = $muslCand;
        }
        $muslRaw = $this->buildBundleJson('mynet-cli', '0.5.0', 'stable', 1, $muslTarget, $muslCands, $installer, 'tgz');
        $this->uploadBundle($muslRaw)->assertCreated();

        $this->getJson('/d/mynet-cli/bundle-manifest.json?channel=stable&os=linux&arch=amd64')->assertStatus(422);
        $this->assertSame($glibcRaw, $this->get('/d/mynet-cli/bundle-manifest.json?channel=stable&os=linux&arch=amd64&libc=glibc')->assertOk()->getContent());
        $this->assertSame($muslRaw, $this->get('/d/mynet-cli/bundle-manifest.json?channel=stable&os=linux&arch=amd64&libc=musl')->assertOk()->getContent());

        // 4. 非法/缺失/非标量查询参数 -> 422
        $this->getJson('/d/mynet-cli/bundle-manifest.json')->assertStatus(422);
        $this->getJson('/d/mynet-cli/bundle-manifest.json?os[]=linux&arch=amd64')->assertStatus(422);
        $this->getJson('/d/mynet-cli/bundle-manifest.json?channel[]=stable&os=linux&arch=amd64')->assertStatus(422);

        // 5. 迁移回滚 + 重建演练（隔离 SQLite）
        $migration = require database_path('migrations/2026_12_18_000002_create_bundle_manifests_table.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('bundle_manifests'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('bundle_manifests'));
    }

    public function test_installer_signature_is_scoped_to_edition(): void
    {
        $release = $this->seedInstallerRelease('mynet-cli', '0.5.0', 'stable', 'linux', 'amd64', 'tgz');
        $release->update(['signature' => 'test-signature']);
        $this->get("/d/mynet-cli/{$release->filename}.sig")->assertOk()->assertContent("test-signature\n");
        $this->get("/d/mynet-lite/{$release->filename}.sig")->assertNotFound();
    }

    public function test_pu08_openwrt_multi_abi_coexistence_and_shared_binary_candidates(): void
    {
        // ABI 无关的 openwrt/arm64/24.10 二进制候选，可同时被 aarch64_cortex-a53 与 aarch64_generic bundle 引用
        $sharedArm64Target = ['os' => 'openwrt', 'arch' => 'arm64', 'libc' => 'musl', 'sdk_series' => '24.10'];
        $sharedCands = $this->seedRegisteredPackageSet('beta', $sharedArm64Target, [
            'mynet-updater', 'mynet-agent', 'gnb', 'utc-client',
        ]);

        $a53Target = ['os' => 'openwrt', 'arch' => 'arm64', 'libc' => 'musl', 'sdk_series' => '24.10', 'abi' => 'aarch64_cortex-a53'];
        $genTarget = ['os' => 'openwrt', 'arch' => 'arm64', 'libc' => 'musl', 'sdk_series' => '24.10', 'abi' => 'aarch64_generic'];

        $a53File = 'mynet-cli_openwrt_arm64_sdk-24.10_aarch64_cortex-a53_v0.5.0-rc.16.ipk';
        $genFile = 'mynet-cli_openwrt_arm64_sdk-24.10_aarch64_generic_v0.5.0-rc.16.ipk';
        // 旧 releases 表无法区分同平台同架构的多个 ABI，使用 V2 按文件名登记。
        $publish = function (string $file): array {
            $bytes = "INSTALLER:{$file}";
            $sig = $this->signV2Bytes($bytes, PackageContractV2::DOMAIN_LEGACY_FILE_V1);
            $this->assertTrue(BundleInstallerStore::publish('mynet-cli', $file, $bytes, $sig));
            $url = BundleInstallerStore::url('mynet-cli', $file);

            return [
                'kind' => 'ipk',
                'file' => $file,
                'url' => $url,
                'size' => strlen($bytes),
                'sha256' => hash('sha256', $bytes),
                'signature_ref' => $url.'.sig',
            ];
        };
        $a53Inst = $publish($a53File);
        $genInst = $publish($genFile);

        $a53Raw = $this->buildBundleJson('mynet-cli', '0.5.0-rc.16', 'beta', 1, $a53Target, $sharedCands, $a53Inst, 'ipk');
        $genRaw = $this->buildBundleJson('mynet-cli', '0.5.0-rc.16', 'beta', 1, $genTarget, $sharedCands, $genInst, 'ipk');

        // 在首次登记前验证，避免先触发同版本禁止替包的 409。
        // 若候选显式限定了 abi=aarch64_generic，则禁止被 aarch64_cortex-a53 bundle 引用
        $strictGenAgent = $this->makeCandidate('mynet-agent', 'beta', $genTarget, ['version' => '0.5.0-rc.16', 'build_id' => 'gh-strict-gen-agent']);
        $this->registerPackageIndex('mynet-agent', 'beta', [$sharedCands['mynet-agent'], $strictGenAgent]);
        $mismatchCands = $sharedCands;
        $mismatchCands['mynet-agent'] = $strictGenAgent;
        $badRaw = $this->buildBundleJson('mynet-cli', '0.5.0-rc.16', 'beta', 1, $a53Target, $mismatchCands, $a53Inst, 'ipk');
        $this->uploadBundle($badRaw)->assertUnprocessable()
            ->assertJsonFragment(['message' => 'recommended.mynet-agent 候选目标（openwrt|arm64|musl|24.10|aarch64_generic|0）与 bundle 目标（openwrt|arm64|musl|24.10|aarch64_cortex-a53|0）不匹配']);

        $this->uploadBundle($a53Raw)->assertCreated();
        $this->uploadBundle($genRaw)->assertCreated();

        // 未指定 abi 时命中多个不同 ARM64 目标，报 422 消歧；指定 abi 后各自精确命中
        $this->getJson('/d/v2/mynet-cli/bundle-manifest.json?channel=beta&os=openwrt&arch=arm64&libc=musl&sdk_series=24.10')
            ->assertStatus(422);
        $this->assertSame($a53Raw, $this->get('/d/v2/mynet-cli/bundle-manifest.json?channel=beta&os=openwrt&arch=arm64&libc=musl&sdk_series=24.10&abi=aarch64_cortex-a53')->assertOk()->getContent());
        $this->assertSame($genRaw, $this->get('/d/v2/mynet-cli/bundle-manifest.json?channel=beta&os=openwrt&arch=arm64&libc=musl&sdk_series=24.10&abi=aarch64_generic')->assertOk()->getContent());
    }
}
