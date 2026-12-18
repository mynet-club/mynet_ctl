<?php

namespace Tests\Feature;

use App\Domain\Release\Services\PackageContractV2;
use App\Models\ApiToken;
use App\Models\PackageIndex;
use App\Services\Release\ReleaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PackageIndexV2ContractTest extends TestCase
{
    use RefreshDatabase;

    private string $keyId = '';

    private string $secretKey = '';

    private string $publicKeyB64 = '';

    private string $apiTokenPlain = 'test-pu07-package-index-upload-token';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $kp = sodium_crypto_sign_keypair();
        $this->secretKey = sodium_crypto_sign_secretkey($kp);
        $pubKey = sodium_crypto_sign_publickey($kp);
        $this->publicKeyB64 = base64_encode($pubKey);
        $this->keyId = substr(hash('sha256', $pubKey), 0, 8);

        config()->set('mynet.release_public_keys', [
            $this->keyId => $this->publicKeyB64,
        ]);

        ApiToken::create([
            'token_id' => 9701,
            'name' => 'ci-pu07-package-index',
            'token_hash' => hash('sha256', $this->apiTokenPlain),
            'abilities' => ['release:upload'],
            'status' => 1,
        ]);
    }

    private function signIndexBytes(string $rawBytes, string $domain = PackageContractV2::DOMAIN_PKG_INDEX): string
    {
        $payload = PackageContractV2::buildSigningPayload($domain, $rawBytes);
        $sig = sodium_crypto_sign_detached($payload, $this->secretKey);

        return "v1:{$this->keyId}:".base64_encode($sig);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function makeCandidate(array $overrides = []): array
    {
        $version = $overrides['version'] ?? '0.5.0';
        $buildId = $overrides['build_id'] ?? 'gh-20261218-1-linux-amd64';
        $channel = $overrides['channel'] ?? 'stable';
        $target = $overrides['target'] ?? [
            'os' => 'linux',
            'arch' => 'amd64',
            'libc' => 'glibc',
        ];
        $sha = $overrides['sha256'] ?? hash('sha256', "pkg:{$version}:{$buildId}");
        $manifestSha = $overrides['manifest_sha256'] ?? hash('sha256', "manifest:{$version}:{$buildId}");

        return array_merge([
            'version' => $version,
            'build_id' => $buildId,
            'channel' => $channel,
            'target' => $target,
            'size' => 8388608,
            'unpacked_size' => 25165824,
            'url' => "/d/mynet-agent/builds/{$buildId}/pkg.tgz",
            'sha256' => $sha,
            'signature_ref' => "/d/mynet-agent/builds/{$buildId}/pkg.tgz.sig",
            'manifest_sha256' => $manifestSha,
            'provides' => [
                'localapi' => [
                    'version' => '1.3.0',
                    'features' => ['upgrade_plan', 'upgrade_transaction'],
                ],
            ],
            'requires' => [
                'gnb' => [
                    'gnb_proto' => [
                        'range' => '>=1.6.0,<2.0.0',
                        'features' => ['p2_proxy'],
                    ],
                ],
            ],
            'install' => [
                'restart' => ['mynetd'],
                'min_updater_version' => '1.0.0',
                'reboot_required' => false,
            ],
        ], $overrides);
    }

    /**
     * @param  list<array<string, mixed>>  $candidates
     * @param  array<string, mixed>  $overrides
     */
    private function makeIndexJson(
        string $package,
        string $channel,
        int $sequence,
        array $candidates,
        array $overrides = []
    ): string {
        $doc = array_merge([
            'schema' => 2,
            'package' => $package,
            'channel' => $channel,
            'sequence' => $sequence,
            'issued_at' => '2026-12-18T00:00:00Z',
            'expires_at' => '2026-12-25T00:00:00Z',
            'key_id' => $this->keyId,
            'revocations' => [
                'keys' => [],
                'artifacts' => [],
            ],
            'candidates' => $candidates,
        ], $overrides);

        return json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    }

    private function uploadIndex(string $rawJson, ?string $sig = null, array $extra = [])
    {
        $sig ??= $this->signIndexBytes($rawJson);

        return $this->withHeader('Authorization', 'Bearer '.$this->apiTokenPlain)
            ->post('/api/v2/package-indexes', array_merge([
                'index' => UploadedFile::fake()->createWithContent('manifest.json', $rawJson),
                'signature' => $sig,
            ], $extra));
    }

    // =========================================================================
    // 1. 正例：PU01 规范样本直接注册与原始字节验签
    // =========================================================================

    public function test_pu01_canonical_package_index_fixture_registers_and_serves_exact_bytes(): void
    {
        $fixtureDir = base_path('docs/knowledge-base/spec/fixtures/package-upgrade-v2.1');
        $vectors = json_decode((string) file_get_contents($fixtureDir.'/signing-vectors.json'), true, 512, JSON_THROW_ON_ERROR);
        $raw = (string) file_get_contents($fixtureDir.'/valid/package-index-agent.json');
        $sig = trim((string) file_get_contents($fixtureDir.'/valid/package-index-agent.json.sig'));

        config()->set('mynet.release_public_keys', [
            $vectors['test_key_id'] => $vectors['test_public_key_b64'],
        ]);

        $this->uploadIndex($raw, $sig, ['package' => 'mynet-agent', 'channel' => 'beta'])
            ->assertCreated()
            ->assertJsonPath('idempotent', false)
            ->assertJsonPath('data.sequence', 42);

        $resp = $this->get('/d/v2/mynet-agent/manifest.json?channel=beta')
            ->assertOk()
            ->assertHeader('X-Index-Schema', '2')
            ->assertHeader('X-Index-Sequence', '42')
            ->assertHeader('X-Index-SHA256', hash('sha256', $raw))
            ->assertHeader('X-Index-Signature', $sig);
        $this->assertSame($raw, $resp->getContent());

        $sigResp = $this->get('/d/v2/mynet-agent/manifest.json.sig?channel=beta')->assertOk();
        $this->assertSame($sig, trim($sigResp->getContent()));

        // 短路径 /d/mynet-agent/manifest.json 对纯 v2 逻辑包同样可用
        $shortResp = $this->get('/d/mynet-agent/manifest.json?channel=beta')->assertOk();
        $this->assertSame($raw, $shortResp->getContent());

        // 幂等重传返回 200
        $this->uploadIndex($raw, $sig)
            ->assertOk()
            ->assertJsonPath('idempotent', true);
    }

    // =========================================================================
    // 2. 正例：同目标多版本历史、SemVer 排序、精确目标过滤、stable 不混入 beta
    // =========================================================================

    public function test_multi_version_candidates_exact_target_filtering_and_channel_isolation(): void
    {
        // A. stable 通道：同目标 linux/amd64/glibc 含 3 个历史版本 + musl + openwrt 双 ABI
        $stableCandidates = [
            $this->makeCandidate([
                'version' => '0.4.8',
                'build_id' => 'gh-1001-linux-amd64-glibc',
                'channel' => 'stable',
                'target' => ['os' => 'linux', 'arch' => 'amd64', 'libc' => 'glibc'],
            ]),
            $this->makeCandidate([
                'version' => '0.5.0',
                'build_id' => 'gh-1003-linux-amd64-glibc',
                'channel' => 'stable',
                'target' => ['os' => 'linux', 'arch' => 'amd64', 'libc' => 'glibc'],
            ]),
            $this->makeCandidate([
                'version' => '0.4.9',
                'build_id' => 'gh-1002-linux-amd64-glibc',
                'channel' => 'stable',
                'target' => ['os' => 'linux', 'arch' => 'amd64', 'libc' => 'glibc'],
            ]),
            $this->makeCandidate([
                'version' => '0.5.0',
                'build_id' => 'gh-1003-linux-amd64-musl',
                'channel' => 'stable',
                'target' => ['os' => 'linux', 'arch' => 'amd64', 'libc' => 'musl'],
            ]),
            $this->makeCandidate([
                'version' => '0.5.0',
                'build_id' => 'gh-1003-openwrt-arm64-generic',
                'channel' => 'stable',
                'target' => ['os' => 'openwrt', 'arch' => 'arm64', 'libc' => 'musl', 'sdk_series' => '24.10', 'abi' => 'aarch64_generic'],
            ]),
            $this->makeCandidate([
                'version' => '0.5.0',
                'build_id' => 'gh-1003-openwrt-arm64-a53',
                'channel' => 'stable',
                'target' => ['os' => 'openwrt', 'arch' => 'arm64', 'libc' => 'musl', 'sdk_series' => '24.10', 'abi' => 'aarch64_cortex-a53'],
            ]),
        ];
        $stableRaw = $this->makeIndexJson('mynet-agent', 'stable', 1, $stableCandidates);
        $this->uploadIndex($stableRaw)->assertCreated();

        // B. beta 通道：包含 rc.9 / rc.10 / rc.14 与 0.5.0（验证 rc.10 > rc.9 数值比较）
        $betaCandidates = [
            $this->makeCandidate([
                'version' => '0.5.0-rc.9',
                'build_id' => 'gh-2001-linux-amd64-glibc',
                'channel' => 'beta',
                'target' => ['os' => 'linux', 'arch' => 'amd64', 'libc' => 'glibc'],
            ]),
            $this->makeCandidate([
                'version' => '0.5.0-rc.10',
                'build_id' => 'gh-2002-linux-amd64-glibc',
                'channel' => 'beta',
                'target' => ['os' => 'linux', 'arch' => 'amd64', 'libc' => 'glibc'],
            ]),
            $this->makeCandidate([
                'version' => '0.5.0-rc.14',
                'build_id' => 'gh-2003-linux-amd64-glibc',
                'channel' => 'beta',
                'target' => ['os' => 'linux', 'arch' => 'amd64', 'libc' => 'glibc'],
            ]),
            $this->makeCandidate([
                'version' => '0.5.0',
                'build_id' => 'gh-1003-linux-amd64-glibc',
                'channel' => 'stable',
                'target' => ['os' => 'linux', 'arch' => 'amd64', 'libc' => 'glibc'],
            ]),
        ];
        $betaRaw = $this->makeIndexJson('mynet-agent', 'beta', 1, $betaCandidates);
        $this->uploadIndex($betaRaw)->assertCreated();

        // 1. stable 精确过滤 linux/amd64/glibc：返回 3 个历史版本且严格按 SemVer 降序，绝无 beta/musl/openwrt
        $stableResp = $this->getJson('/d/v2/mynet-agent/candidates.json?channel=stable&os=linux&arch=amd64&libc=glibc')
            ->assertOk()
            ->assertJsonPath('channel', 'stable')
            ->assertJsonPath('total', 3);
        $stableVersions = array_column($stableResp->json('candidates'), 'version');
        $this->assertSame(['0.5.0', '0.4.9', '0.4.8'], $stableVersions);
        foreach ($stableResp->json('candidates') as $cand) {
            $this->assertSame('stable', $cand['channel']);
            $this->assertSame('glibc', $cand['target']['libc']);
        }

        // 2. beta 通道排序验证：0.5.0 > 0.5.0-rc.14 > 0.5.0-rc.10 > 0.5.0-rc.9
        $betaResp = $this->getJson('/d/v2/mynet-agent/candidates.json?channel=beta&os=linux&arch=amd64&libc=glibc')
            ->assertOk()
            ->assertJsonPath('total', 4);
        $this->assertSame(
            ['0.5.0', '0.5.0-rc.14', '0.5.0-rc.10', '0.5.0-rc.9'],
            array_column($betaResp->json('candidates'), 'version')
        );

        // 3. OpenWrt 精确 ABI 与 sdk_series 过滤：aarch64_generic 不混入 aarch64_cortex-a53
        $owrtResp = $this->getJson('/d/v2/mynet-agent/candidates.json?channel=stable&os=openwrt&arch=arm64&libc=musl&sdk_series=24.10&abi=aarch64_generic')
            ->assertOk()
            ->assertJsonPath('total', 1);
        $this->assertSame('gh-1003-openwrt-arm64-generic', $owrtResp->json('candidates.0.build_id'));

        // sdk_series 不匹配返回空集合
        $this->getJson('/d/v2/mynet-agent/candidates.json?channel=stable&os=openwrt&arch=arm64&libc=musl&sdk_series=23.05&abi=aarch64_generic')
            ->assertOk()
            ->assertJsonPath('total', 0)
            ->assertJsonCount(0, 'candidates');

        // 4. version 与 limit 过滤
        $this->getJson('/d/v2/mynet-agent/candidates.json?channel=stable&os=linux&arch=amd64&libc=glibc&version=v0.4.9')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('candidates.0.version', '0.4.9');

        $this->getJson('/d/v2/mynet-agent/candidates.json?channel=stable&os=linux&arch=amd64&libc=glibc&limit=2')
            ->assertOk()
            ->assertJsonPath('total', 3)
            ->assertJsonCount(2, 'candidates');

        // 5. /d/v2/packages.json 目录展示已注册通道与候选数
        $this->getJson('/d/v2/packages.json')
            ->assertOk()
            ->assertJsonPath('schema', 2)
            ->assertJsonPath('packages.mynet-agent.channels.stable.sequence', 1)
            ->assertJsonPath('packages.mynet-agent.channels.stable.candidate_count', 6)
            ->assertJsonPath('packages.mynet-agent.channels.beta.sequence', 1);
    }

    public function test_platform_independent_gui_and_sequence_snapshot_and_revocation_filtering(): void
    {
        // mynet-gui 允许 os=any, arch=all, platform_independent=true
        $revokedSha = hash('sha256', 'gui-revoked-0.4.9');
        $guiSeq1 = $this->makeIndexJson('mynet-gui', 'stable', 1, [
            $this->makeCandidate([
                'version' => '0.4.9',
                'build_id' => 'gh-gui-049',
                'channel' => 'stable',
                'target' => ['os' => 'any', 'arch' => 'all', 'platform_independent' => true],
                'sha256' => $revokedSha,
                'url' => '/d/mynet-gui/builds/gh-gui-049/pkg.tgz',
                'signature_ref' => '/d/mynet-gui/builds/gh-gui-049/pkg.tgz.sig',
                'provides' => ['webui' => ['version' => '1.0.0']],
                'requires' => (object) [],
                'install' => ['restart' => [], 'min_updater_version' => '1.0.0', 'reboot_required' => false],
            ]),
        ]);
        $this->uploadIndex($guiSeq1)->assertCreated();

        // seq 2：新增 0.5.0（正常）和 0.5.1（paused），并通过 revocations.artifacts 撤销 0.4.9
        $guiSeq2 = $this->makeIndexJson('mynet-gui', 'stable', 2, [
            $this->makeCandidate([
                'version' => '0.4.9',
                'build_id' => 'gh-gui-049',
                'channel' => 'stable',
                'target' => ['os' => 'any', 'arch' => 'all', 'platform_independent' => true],
                'sha256' => $revokedSha,
                'url' => '/d/mynet-gui/builds/gh-gui-049/pkg.tgz',
                'signature_ref' => '/d/mynet-gui/builds/gh-gui-049/pkg.tgz.sig',
                'provides' => ['webui' => ['version' => '1.0.0']],
                'requires' => (object) [],
                'install' => ['restart' => [], 'min_updater_version' => '1.0.0', 'reboot_required' => false],
            ]),
            $this->makeCandidate([
                'version' => '0.5.0',
                'build_id' => 'gh-gui-050',
                'channel' => 'stable',
                'target' => ['os' => 'any', 'arch' => 'all', 'platform_independent' => true],
                'url' => '/d/mynet-gui/builds/gh-gui-050/pkg.tgz',
                'signature_ref' => '/d/mynet-gui/builds/gh-gui-050/pkg.tgz.sig',
                'provides' => ['webui' => ['version' => '1.1.0']],
                'requires' => (object) [],
                'install' => ['restart' => [], 'min_updater_version' => '1.0.0', 'reboot_required' => false],
            ]),
            $this->makeCandidate([
                'version' => '0.5.1',
                'build_id' => 'gh-gui-051',
                'channel' => 'stable',
                'target' => ['os' => 'any', 'arch' => 'all', 'platform_independent' => true],
                'url' => '/d/mynet-gui/builds/gh-gui-051/pkg.tgz',
                'signature_ref' => '/d/mynet-gui/builds/gh-gui-051/pkg.tgz.sig',
                'provides' => ['webui' => ['version' => '1.2.0']],
                'requires' => (object) [],
                'install' => ['restart' => [], 'min_updater_version' => '1.0.0', 'reboot_required' => false],
                'paused' => true,
            ]),
        ], [
            'revocations' => [
                'keys' => [],
                'artifacts' => [$revokedSha],
            ],
        ]);
        $this->uploadIndex($guiSeq2)->assertCreated();

        // 默认候选查询：排除已撤销 0.4.9 与熔断 0.5.1，只返回 0.5.0（且匹配具体 os=linux&arch=amd64）
        $this->getJson('/d/v2/mynet-gui/candidates.json?channel=stable&os=linux&arch=amd64')
            ->assertOk()
            ->assertJsonPath('sequence', 2)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('candidates.0.version', '0.5.0');

        // 显式 include_revoked=1&include_paused=1 返回全部 3 个并标记 revoked=true
        $allResp = $this->getJson('/d/v2/mynet-gui/candidates.json?channel=stable&os=any&arch=all&include_revoked=1&include_paused=1')
            ->assertOk()
            ->assertJsonPath('total', 3);
        $this->assertSame(['0.5.1', '0.5.0', '0.4.9'], array_column($allResp->json('candidates'), 'version'));
        $this->assertTrue($allResp->json('candidates.2.revoked'));

        // 新快照恢复已暂停的构建，不得同时复活已撤销的版本。
        $resume = json_decode($guiSeq2, false, 512, JSON_THROW_ON_ERROR);
        $resume->sequence = 3;
        foreach ($resume->candidates as $candidate) {
            if ($candidate->version === '0.5.1') {
                $candidate->paused = false;
            }
        }
        $this->uploadIndex(json_encode($resume, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))->assertCreated();
        $visible = $this->getJson('/d/v2/mynet-gui/candidates.json?channel=stable&os=linux&arch=amd64')
            ->assertOk()->assertJsonPath('sequence', 3);
        $this->assertSame(['0.5.1', '0.5.0'], array_column($visible->json('candidates'), 'version'));
        $this->get('/d/v2/mynet-gui/sequences/2/manifest.json?channel=stable')
            ->assertOk()->assertContent($guiSeq2);

        // 固定序号 seq 1 快照仍可完整获取且字节不变
        $seq1Resp = $this->get('/d/v2/mynet-gui/sequences/1/manifest.json?channel=stable')->assertOk();
        $this->assertSame($guiSeq1, $seq1Resp->getContent());
        $this->get('/d/v2/mynet-gui/sequences/1/manifest.json.sig?channel=stable')->assertOk();
    }

    // =========================================================================
    // 3. 反例：验签、通道污染、非法目标、序号回退、同序号篡改、静默换包
    // =========================================================================

    public function test_negative_rejects_bad_signatures_channel_pollution_and_invalid_targets(): void
    {
        $validStable = $this->makeIndexJson('mynet-agent', 'stable', 1, [
            $this->makeCandidate(['version' => '0.5.0', 'build_id' => 'gh-neg-1', 'channel' => 'stable']),
        ]);

        // 1. 未认证 -> 401
        $this->postJson('/api/v2/package-indexes', [])->assertStatus(401);

        // 2. 签名错域（用 mynet-pkg-manifest-v2 签）-> 422
        $wrongDomainSig = $this->signIndexBytes($validStable, PackageContractV2::DOMAIN_PKG_MANIFEST);
        $this->uploadIndex($validStable, $wrongDomainSig)->assertStatus(422);

        // 3. 篡改 1 字节 -> 422
        $this->uploadIndex($validStable.' ', $this->signIndexBytes($validStable))->assertStatus(422);

        // 4. 重复 JSON 键 -> 422
        $dupJson = '{"schema":2,"schema":2,"package":"mynet-agent","channel":"stable","sequence":1,"issued_at":"2026-12-18T00:00:00Z","expires_at":"2026-12-25T00:00:00Z","key_id":"'.$this->keyId.'","revocations":{"keys":[],"artifacts":[]},"candidates":[]}';
        $this->uploadIndex($dupJson)->assertStatus(422);

        // 5. stable 索引混入 beta 候选 -> 422
        $stableWithBeta = $this->makeIndexJson('mynet-agent', 'stable', 1, [
            $this->makeCandidate(['version' => '0.5.0-rc.1', 'build_id' => 'gh-neg-beta', 'channel' => 'beta']),
        ]);
        $this->uploadIndex($stableWithBeta)->assertStatus(422);

        // 6. stable 索引混入预发布版本号（即使标 channel=stable）-> 422
        $stableWithPrerelease = $this->makeIndexJson('mynet-agent', 'stable', 1, [
            $this->makeCandidate(['version' => '0.5.0-rc.1', 'build_id' => 'gh-neg-pre', 'channel' => 'stable']),
        ]);
        $this->uploadIndex($stableWithPrerelease)->assertStatus(422);

        // 7. beta 索引混入 dev 候选 -> 422
        $betaWithDev = $this->makeIndexJson('mynet-agent', 'beta', 1, [
            $this->makeCandidate(['version' => '0.5.0-dev.1', 'build_id' => 'gh-neg-dev', 'channel' => 'dev']),
        ]);
        $this->uploadIndex($betaWithDev)->assertStatus(422);

        // 8. 二进制包（mynet-agent）禁止声明 os=any/arch=all/platform_independent=true -> 422
        $agentPlatformIndep = $this->makeIndexJson('mynet-agent', 'stable', 1, [
            $this->makeCandidate([
                'version' => '0.5.0',
                'build_id' => 'gh-neg-any',
                'channel' => 'stable',
                'target' => ['os' => 'any', 'arch' => 'all', 'platform_independent' => true],
            ]),
        ]);
        $this->uploadIndex($agentPlatformIndep)->assertStatus(422);

        // 9. 非法目标组合 darwin/mipsel -> 422
        $badCombo = $this->makeIndexJson('mynet-agent', 'stable', 1, [
            $this->makeCandidate([
                'version' => '0.5.0',
                'build_id' => 'gh-neg-combo',
                'channel' => 'stable',
                'target' => ['os' => 'darwin', 'arch' => 'mipsel'],
            ]),
        ]);
        $this->uploadIndex($badCombo)->assertStatus(422);

        // 10. expires_at <= issued_at -> 422
        $expiredRange = $this->makeIndexJson('mynet-agent', 'stable', 1, [], [
            'issued_at' => '2026-12-25T00:00:00Z',
            'expires_at' => '2026-12-18T00:00:00Z',
        ]);
        $this->uploadIndex($expiredRange)->assertStatus(422);

        // 11. 查询端非法通道/非法目标参数 -> 422
        $this->getJson('/d/v2/mynet-agent/candidates.json?channel=nightly')->assertStatus(422);
        $this->getJson('/d/v2/mynet-agent/candidates.json?channel=stable&os=darwin&arch=mipsel')->assertStatus(422);
        $this->getJson('/d/v2/mynet-agent/candidates.json?channel=stable&libc=uclibc')->assertStatus(422);
        $this->getJson('/d/v2/mynet-agent/candidates.json?channel=stable&version=latest')->assertStatus(422);
    }

    public function test_negative_rejects_sequence_rollback_same_seq_conflict_and_silent_artifact_replacement(): void
    {
        $candV1 = $this->makeCandidate([
            'version' => '0.5.0',
            'build_id' => 'gh-seq-050',
            'channel' => 'stable',
            'target' => ['os' => 'linux', 'arch' => 'amd64', 'libc' => 'glibc'],
        ]);

        // 发布 seq 2
        $seq2Raw = $this->makeIndexJson('mynet-agent', 'stable', 2, [$candV1]);
        $this->uploadIndex($seq2Raw)->assertCreated();

        // 1. 同序号不同内容 -> 409
        $seq2Modified = $this->makeIndexJson('mynet-agent', 'stable', 2, [$candV1], [
            'expires_at' => '2026-12-26T00:00:00Z',
        ]);
        $this->uploadIndex($seq2Modified)->assertStatus(409);

        // 2. 序号回退（seq 1 < seq 2）-> 409
        $seq1Raw = $this->makeIndexJson('mynet-agent', 'stable', 1, [$candV1]);
        $this->uploadIndex($seq1Raw)->assertStatus(409);

        // 3. seq 3 企图对同 (version=0.5.0, target=linux/amd64/glibc) 静默换包（新 build_id + 新 sha256）-> 409
        $replacedSameTarget = $this->makeCandidate([
            'version' => '0.5.0',
            'build_id' => 'gh-seq-050-replaced',
            'channel' => 'stable',
            'target' => ['os' => 'linux', 'arch' => 'amd64', 'libc' => 'glibc'],
            'sha256' => hash('sha256', 'evil-replacement'),
        ]);
        $seq3Replace = $this->makeIndexJson('mynet-agent', 'stable', 3, [$replacedSameTarget]);
        $this->uploadIndex($seq3Replace)->assertStatus(409);

        // 4. seq 3 企图篡改已有 build_id 的 sha256 -> 409
        $mutatedBuild = array_merge($candV1, ['sha256' => hash('sha256', 'mutated-sha')]);
        $seq3Mutate = $this->makeIndexJson('mynet-agent', 'stable', 3, [$mutatedBuild]);
        $this->uploadIndex($seq3Mutate)->assertStatus(409);

        // 5. 磁盘篡改后不吐出脏文件 -> 404
        $record = PackageIndex::where('package', 'mynet-agent')->where('sequence', 2)->firstOrFail();
        Storage::disk('local')->put($record->file_path, 'tampered-on-disk');
        $this->get('/d/v2/mynet-agent/manifest.json?channel=stable')->assertNotFound();
    }

    // =========================================================================
    // 4. 兼容回归：旧 apps.json / manifest.json / latest.json 与 v2 并存零破坏
    // =========================================================================

    public function test_legacy_apps_manifest_and_latest_consumers_remain_compatible_alongside_v2_indexes(): void
    {
        $releaseSvc = app(ReleaseService::class);

        // 1. 灌入旧链路 gnb 稳定版与 mynet Tauri 稳定版/测试版
        $releaseSvc->upload([
            'product' => 'gnb',
            'version' => 'v1.6.9',
            'platform' => 'linux',
            'arch' => 'amd64',
            'channel' => 'stable',
            'is_stable' => true,
        ], UploadedFile::fake()->createWithContent('gnb_linux_amd64_v1.6.9.tgz', 'GNB-169'));

        $releaseSvc->upload([
            'product' => 'mynet',
            'version' => 'v0.5.0',
            'platform' => 'darwin',
            'arch' => 'arm64',
            'channel' => 'stable',
            'is_stable' => true,
            'tauri_updater_signature' => 'minisig-stable-050',
        ], UploadedFile::fake()->createWithContent('mynet_darwin_arm64_v0.5.0.pkg', 'PKG-050'));

        $releaseSvc->upload([
            'product' => 'mynet',
            'version' => 'v0.5.1-rc.9',
            'platform' => 'darwin',
            'arch' => 'arm64',
            'channel' => 'beta',
            'is_stable' => false,
            'tauri_updater_signature' => 'minisig-beta-rc9',
        ], UploadedFile::fake()->createWithContent('mynet_darwin_arm64_v0.5.1-rc.9.pkg', 'PKG-RC9'));

        $releaseSvc->upload([
            'product' => 'mynet',
            'version' => 'v0.5.1-rc.10',
            'platform' => 'darwin',
            'arch' => 'arm64',
            'channel' => 'beta',
            'is_stable' => false,
            'tauri_updater_signature' => 'minisig-beta-rc10',
        ], UploadedFile::fake()->createWithContent('mynet_darwin_arm64_v0.5.1-rc.10.pkg', 'PKG-RC10'));

        // 2. 同时为重叠产品名 gnb 注册 v2 多版本索引
        $gnbV2Raw = $this->makeIndexJson('gnb', 'stable', 1, [
            $this->makeCandidate([
                'version' => '1.6.9',
                'build_id' => 'gh-gnb-169-linux-amd64',
                'channel' => 'stable',
                'target' => ['os' => 'linux', 'arch' => 'amd64', 'libc' => 'glibc'],
                'url' => '/d/gnb/builds/gh-gnb-169-linux-amd64/pkg.tgz',
                'signature_ref' => '/d/gnb/builds/gh-gnb-169-linux-amd64/pkg.tgz.sig',
                'provides' => ['gnb_proto' => ['version' => '1.6.9', 'features' => ['p2_proxy']]],
                'requires' => (object) [],
                'install' => ['restart' => ['gnb'], 'min_updater_version' => '1.0.0', 'reboot_required' => false],
            ]),
            $this->makeCandidate([
                'version' => '1.6.8',
                'build_id' => 'gh-gnb-168-linux-amd64',
                'channel' => 'stable',
                'target' => ['os' => 'linux', 'arch' => 'amd64', 'libc' => 'glibc'],
                'url' => '/d/gnb/builds/gh-gnb-168-linux-amd64/pkg.tgz',
                'signature_ref' => '/d/gnb/builds/gh-gnb-168-linux-amd64/pkg.tgz.sig',
                'provides' => ['gnb_proto' => ['version' => '1.6.8', 'features' => ['p2_proxy']]],
                'requires' => (object) [],
                'install' => ['restart' => ['gnb'], 'min_updater_version' => '1.0.0', 'reboot_required' => false],
            ]),
        ]);
        $this->uploadIndex($gnbV2Raw)->assertCreated();

        // 3. 旧 apps.json 保持原契约
        $this->getJson('/d/apps.json')
            ->assertOk()
            ->assertJsonPath('schema_version', '2.1')
            ->assertJsonPath('products.gnb.latest', 'v1.6.9')
            ->assertJsonPath('products.mynet.latest', 'v0.5.1-rc.10');

        // 4. 旧 /d/gnb/manifest.json 默认仍返回 schema 1.1（绝不切流破坏旧客户端）
        $this->getJson('/d/gnb/manifest.json')
            ->assertOk()
            ->assertJsonPath('schema_version', '1.1')
            ->assertJsonPath('project', 'gnb')
            ->assertJsonPath('latest_stable', 'v1.6.9');

        // 5. 新 /d/v2/gnb/manifest.json 与 /d/gnb/manifest.json?schema=2 返回 v2 多版本索引
        $v2GnbResp = $this->get('/d/v2/gnb/manifest.json?channel=stable')->assertOk();
        $this->assertSame($gnbV2Raw, $v2GnbResp->getContent());
        $this->assertSame($gnbV2Raw, $this->get('/d/gnb/manifest.json?schema=2&channel=stable')->assertOk()->getContent());

        $gnbCands = $this->getJson('/d/v2/gnb/candidates.json?channel=stable&os=linux&arch=amd64&libc=glibc')
            ->assertOk()
            ->assertJsonPath('total', 2);
        $this->assertSame(['1.6.9', '1.6.8'], array_column($gnbCands->json('candidates'), 'version'));

        // 6. 旧 /d/mynet/latest.json：stable 只返回 0.5.0（不混入 rc），beta 按 SemVer 选 rc.10 而非 rc.9
        $this->getJson('/d/mynet/latest.json?channel=stable')
            ->assertOk()
            ->assertJsonPath('version', '0.5.0')
            ->assertJsonPath('platforms.darwin-aarch64.signature', 'minisig-stable-050');

        $this->getJson('/d/mynet/latest.json?channel=beta')
            ->assertOk()
            ->assertJsonPath('version', '0.5.1-rc.10')
            ->assertJsonPath('platforms.darwin-aarch64.signature', 'minisig-beta-rc10');
    }

    public function test_manifest_endpoint_target_filter_raw_sig_verification_and_migration_drill(): void
    {
        $raw = $this->makeIndexJson('utc-client', 'stable', 1, [
            $this->makeCandidate([
                'version' => '2.1.0',
                'build_id' => 'gh-utc-210-linux-amd64',
                'channel' => 'stable',
                'target' => ['os' => 'linux', 'arch' => 'amd64', 'libc' => 'glibc'],
                'url' => '/d/utc-client/builds/gh-utc-210-linux-amd64/pkg.tgz',
                'signature_ref' => '/d/utc-client/builds/gh-utc-210-linux-amd64/pkg.tgz.sig',
                'provides' => ['utc_proto' => ['version' => '2.1.0']],
                'requires' => (object) [],
                'install' => ['restart' => ['utcd'], 'min_updater_version' => '1.0.0', 'reboot_required' => false],
            ]),
            $this->makeCandidate([
                'version' => '2.0.0',
                'build_id' => 'gh-utc-200-linux-amd64',
                'channel' => 'stable',
                'target' => ['os' => 'linux', 'arch' => 'amd64', 'libc' => 'glibc'],
                'url' => '/d/utc-client/builds/gh-utc-200-linux-amd64/pkg.tgz',
                'signature_ref' => '/d/utc-client/builds/gh-utc-200-linux-amd64/pkg.tgz.sig',
                'provides' => ['utc_proto' => ['version' => '2.0.0']],
                'requires' => (object) [],
                'install' => ['restart' => ['utcd'], 'min_updater_version' => '1.0.0', 'reboot_required' => false],
            ]),
        ]);
        $this->uploadIndex($raw)->assertCreated();

        // 1. 不带过滤参数的 /d/v2/utc-client/manifest.json 与 .sig 可直接通过 Ed25519 原始字节验签
        $body = $this->get('/d/v2/utc-client/manifest.json?channel=stable')->assertOk()->getContent();
        $sig = trim($this->get('/d/v2/utc-client/manifest.json.sig?channel=stable')->assertOk()->getContent());
        PackageContractV2::verifyRawSignature(
            PackageContractV2::DOMAIN_PKG_INDEX,
            $body,
            $sig,
            [$this->keyId => $this->publicKeyB64]
        );

        // 2. 带目标过滤参数的 /d/v2/utc-client/manifest.json 直接返回同目标多版本列表
        $filtered = $this->getJson('/d/v2/utc-client/manifest.json?channel=stable&os=linux&arch=amd64&libc=glibc')
            ->assertOk()
            ->assertJsonPath('total', 2);
        $this->assertSame(['2.1.0', '2.0.0'], array_column($filtered->json('candidates'), 'version'));

        // 3. 迁移回滚 + 重建演练（隔离 SQLite）
        $migration = require database_path('migrations/2026_12_18_000001_create_package_indexes_and_candidates_tables.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('package_indexes'));
        $this->assertFalse(Schema::hasTable('package_candidates'));
        $migration->up();
        $this->assertTrue(Schema::hasTable('package_indexes'));
        $this->assertTrue(Schema::hasTable('package_candidates'));
    }

    public function test_latest_does_not_resurrect_prior_candidates_on_corrupt_snapshot(): void
    {
        foreach ([1, 2] as $sequence) {
            $this->uploadIndex($this->makeIndexJson('mynet-agent', 'stable', $sequence, [$this->makeCandidate()]))->assertCreated();
        }
        $record = PackageIndex::where('sequence', 2)->firstOrFail();
        Storage::disk('local')->put($record->file_path, 'damaged');
        $this->get('/d/v2/mynet-agent/manifest.json')->assertNotFound();
        $this->get('/d/v2/mynet-agent/candidates.json')->assertNotFound();
        $this->get('/d/v2/mynet-agent/sequences/1/manifest.json')->assertOk();
    }

    public function test_signature_corruption_is_rejected(): void
    {
        $this->uploadIndex($this->makeIndexJson('mynet-agent', 'stable', 1, [$this->makeCandidate()]))->assertCreated();
        Storage::disk('local')->put(PackageIndex::firstOrFail()->sig_path, 'invalid');
        $this->get('/d/v2/mynet-agent/manifest.json.sig')->assertNotFound();
    }

    public function test_failed_storage_does_not_publish_or_consume_the_sequence(): void
    {
        $raw = $this->makeIndexJson('mynet-agent', 'stable', 1, [$this->makeCandidate()]);
        Storage::disk('local')->put('package-indexes', 'blocks creation of a directory');
        $this->uploadIndex($raw)->assertUnprocessable();
        $this->assertDatabaseCount('package_indexes', 0);
        $this->assertDatabaseCount('package_candidates', 0);
        Storage::disk('local')->delete('package-indexes');
        $this->uploadIndex($raw)->assertCreated();
    }

    public function test_numeric_key_id_preserves_trust_mapping(): void
    {
        // Test-only deterministic fixture. PHP converts an all-decimal fingerprint to an integer array key.
        for ($i = 0; $i < 2000; $i++) {
            $kp = sodium_crypto_sign_seed_keypair(hash('sha256', "PU07-test-only-{$i}", true));
            $pub = sodium_crypto_sign_publickey($kp);
            $id = substr(hash('sha256', $pub), 0, 8);
            if (preg_match('/^[1-9][0-9]{7}$/D', $id)) {
                $this->secretKey = sodium_crypto_sign_secretkey($kp);
                $this->keyId = $id;
                config()->set('mynet.release_public_keys', [$id => base64_encode($pub)]);
                $this->uploadIndex($this->makeIndexJson('mynet-agent', 'stable', 1, [$this->makeCandidate()]))->assertCreated();

                return;
            }
        }
        $this->fail('No decimal fixture found');
    }

    public function test_index_schema_preserves_object_and_list_semantics(): void
    {
        $candidate = $this->makeCandidate();
        $duplicate = $candidate;
        $duplicate['requires']['gnb']['gnb_proto']['features'] = ['p2_proxy', 'p2_proxy'];
        foreach ([$duplicate, ['requires' => []] + $candidate, ['provides' => []] + $candidate] as $invalid) {
            $this->uploadIndex($this->makeIndexJson('mynet-agent', 'stable', 1, [$invalid]))->assertUnprocessable();
        }
        $candidate['requires'] = (object) [];
        $this->uploadIndex($this->makeIndexJson('mynet-agent', 'stable', 1, [$candidate]))->assertCreated();
        $view = $this->getJson('/d/v2/mynet-agent/candidates.json')->assertOk()->getContent();
        $this->assertIsObject(json_decode($view)->candidates[0]->requires);
    }

    public function test_malformed_target_or_channel_is_not_a_default_query(): void
    {
        foreach (['channel[]=dev', 'os[]=linux', 'arch[]=amd64'] as $query) {
            $this->getJson('/d/v2/mynet-agent/candidates.json?'.$query)->assertUnprocessable();
        }
    }

    public function test_signed_artifacts_are_immutable_and_downloadable(): void
    {
        $upload = function (string $raw, string $sig) {
            return $this->postJson('/api/v2/package-artifacts', ['package' => 'gnb', 'build_id' => 'test-123', 'sha256' => hash('sha256', $raw), 'signature' => $sig, 'file' => UploadedFile::fake()->createWithContent('pkg.tgz', $raw)]);
        };
        $sig = $this->signIndexBytes('first', PackageContractV2::DOMAIN_LEGACY_FILE_V1);
        $upload('first', $sig)->assertUnauthorized();
        $this->withHeader('Authorization', 'Bearer '.$this->apiTokenPlain);
        $upload('bad', $sig)->assertStatus(422);
        $upload('first', $sig)->assertCreated();
        $upload('first', $sig)->assertOk();
        $upload('second', $this->signIndexBytes('second', PackageContractV2::DOMAIN_LEGACY_FILE_V1))->assertStatus(409);
        $url = '/d/gnb/builds/test-123/pkg.tgz';
        $this->assertSame('first', $this->get($url)->assertOk()->streamedContent());
        $this->assertSame($sig."\n", $this->get($url.'.sig')->assertOk()->streamedContent());
    }
}
