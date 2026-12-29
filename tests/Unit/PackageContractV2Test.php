<?php

namespace Tests\Unit;

use App\Domain\Release\Services\PackageContractV2;
use App\Domain\Release\Services\ReleaseDomainService;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class PackageContractV2Test extends TestCase
{
    public function test_beta_rc_legacy_and_v2_order(): void
    {
        $release = new ReleaseDomainService;
        $versions = ['1.6.9.2', '1.7.0-beta', '1.7.0-beta-rc.1', '1.7.0-beta-rc.2', '1.7.0-beta-rc.10', '1.7.0', '1.7.1-beta'];
        foreach ($versions as $i => $a) {
            $this->assertTrue($release->validateVersion('v'.$a));
            foreach ($versions as $j => $b) {
                $this->assertSame($i <=> $j, $release->compareVersions('v'.$a, $b));
                $this->assertSame($i <=> $j, PackageContractV2::compareVersions($a, $b));
            }
        }
    }

    private function specDir(): string
    {
        return dirname(__DIR__, 2).'/docs/knowledge-base/spec';
    }

    private function fixtureDir(): string
    {
        return $this->specDir().'/fixtures/package-upgrade-v2.1';
    }

    public function test_schemas_and_registry_are_valid_json_without_duplicate_keys(): void
    {
        $schemaFiles = [
            $this->specDir().'/schemas/package-manifest-v2.schema.json',
            $this->specDir().'/schemas/package-index-v2.schema.json',
            $this->specDir().'/schemas/bundle-manifest-v2.schema.json',
            $this->specDir().'/schemas/package-contracts-v2.1.json',
        ];

        foreach ($schemaFiles as $file) {
            $this->assertFileExists($file);
            $raw = file_get_contents($file);
            $this->assertIsString($raw);
            PackageContractV2::assertNoDuplicateJsonKeys($raw);
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            $this->assertIsArray($decoded);
        }
    }

    public function test_legacy_product_mapping_covers_all_release_domain_products(): void
    {
        $registry = json_decode(
            (string) file_get_contents($this->specDir().'/schemas/package-contracts-v2.1.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $this->assertFalse($registry['infer_product_from_filename']);
        $mapping = $registry['legacy_product_mapping'];

        foreach (array_keys(ReleaseDomainService::ALL_PRODUCTS) as $productId) {
            $this->assertArrayHasKey(
                $productId,
                $mapping,
                "ReleaseDomainService::ALL_PRODUCTS 中的 {$productId} 必须在 package-contracts-v2.1.json 有显式映射"
            );
        }

        // 目标矩阵必须完整覆盖 ReleaseDomainService::VALID_COMBINATIONS
        $matrix = $registry['target_matrix']['valid_combinations'];
        foreach (ReleaseDomainService::VALID_COMBINATIONS as $os => $arches) {
            $this->assertArrayHasKey($os, $matrix);
            foreach ($arches as $arch) {
                $this->assertContains($arch, $matrix[$os], "{$os}/{$arch} 必须在目标矩阵中");
            }
        }
    }

    public function test_version_compare_vectors_match_spec(): void
    {
        $vectors = json_decode(
            (string) file_get_contents($this->fixtureDir().'/version-vectors.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        foreach ($vectors['compare_cases'] as $c) {
            $got = PackageContractV2::compareVersions($c['a'], $c['b']);
            $this->assertSame($c['want'], $got, "case {$c['id']}: {$c['a']} vs {$c['b']}");
            // 反对称性
            $rev = PackageContractV2::compareVersions($c['b'], $c['a']);
            $this->assertSame(-$c['want'], $rev, "case {$c['id']} antisymmetry");
        }
    }

    public function test_invalid_versions_are_rejected(): void
    {
        $vectors = json_decode(
            (string) file_get_contents($this->fixtureDir().'/version-vectors.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        foreach ($vectors['invalid_versions'] as $c) {
            try {
                PackageContractV2::parseVersion($c['input']);
                $this->fail("case {$c['id']} ({$c['input']}) 应当被拒绝");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_protocol_ranges_and_capabilities_vectors(): void
    {
        $vectors = json_decode(
            (string) file_get_contents($this->fixtureDir().'/version-vectors.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        foreach ($vectors['range_cases'] as $c) {
            $got = PackageContractV2::matchVersionRange($c['version'], $c['range']);
            $this->assertSame($c['want'], $got, "range case {$c['id']}: {$c['version']} in {$c['range']}");
        }

        foreach ($vectors['invalid_ranges'] as $c) {
            try {
                PackageContractV2::matchVersionRange('1.6.0', $c['range']);
                $this->fail("invalid range {$c['id']} ({$c['range']}) 应当被拒绝");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach ($vectors['capability_cases'] as $c) {
            $this->assertSame(
                $c['want'],
                PackageContractV2::matchCapabilities($c['provided'], $c['required']),
                "capability case {$c['id']}"
            );
        }
    }

    public function test_valid_and_invalid_manifest_fixtures(): void
    {
        $validFiles = [
            $this->fixtureDir().'/valid/package-manifest-agent.json',
            $this->fixtureDir().'/valid/package-manifest-gui.json',
        ];
        foreach ($validFiles as $f) {
            $doc = PackageContractV2::validatePackageManifestRaw((string) file_get_contents($f));
            $this->assertSame(2, $doc['schema']);
        }

        $invalidFiles = [
            'unknown-schema.json',
            'duplicate-keys.json',
            'path-traversal.json',
            'unknown-install-action.json',
            'case-collision-files.json',
            'missing-target.json', 'missing-reboot.json', 'windows-drive.json', 'invalid-build.json', 'case-alias.json',
        ];
        foreach ($invalidFiles as $name) {
            $raw = (string) file_get_contents($this->fixtureDir().'/invalid/'.$name);
            try {
                PackageContractV2::validatePackageManifestRaw($raw);
                $this->fail("反例 {$name} 应当被拒绝");
            } catch (RuntimeException|InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_ed25519_signing_vectors_positive_and_negative(): void
    {
        $vectors = json_decode(
            (string) file_get_contents($this->fixtureDir().'/signing-vectors.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $keys = [$vectors['test_key_id'] => $vectors['test_public_key_b64']];

        foreach ($vectors['valid_vectors'] as $v) {
            $raw = (string) file_get_contents($this->fixtureDir().'/'.$v['file']);
            $sigFile = trim((string) file_get_contents($this->fixtureDir().'/'.$v['sig_file']));
            $this->assertSame($v['signature'], $sigFile);
            $this->assertSame($v['raw_size'], strlen($raw));
            $this->assertSame($v['raw_sha256'], hash('sha256', $raw));

            $payload = PackageContractV2::buildSigningPayload($v['domain'], $raw);
            $this->assertSame($v['signing_payload_sha256'], hash('sha256', $payload));

            PackageContractV2::verifyRawSignature($v['domain'], $raw, $v['signature'], $keys);

            // 篡改 1 字节必须失败
            try {
                PackageContractV2::verifyRawSignature($v['domain'], $raw.' ', $v['signature'], $keys);
                $this->fail("篡改 1 字节后 {$v['id']} 必须验签失败");
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }

        // 旧 mynet-release-file-v1 兼容向量
        $legacy = $vectors['legacy_file_v1_vector'];
        $legacyPayload = PackageContractV2::buildSigningPayload($legacy['domain'], $legacy['raw_utf8']);
        $this->assertSame($legacy['signing_payload_utf8'], $legacyPayload);
        PackageContractV2::verifyRawSignature($legacy['domain'], $legacy['raw_utf8'], $legacy['signature'], $keys);

        // 反例必须全部拒绝
        foreach ($vectors['invalid_vectors'] as $iv) {
            $raw = (string) file_get_contents($this->fixtureDir().'/'.$iv['file']);
            try {
                PackageContractV2::verifyRawSignature($iv['domain'], $raw, $iv['signature'], $keys);
                $this->fail("签名反例 {$iv['id']} 必须被拒绝");
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
