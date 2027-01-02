<?php

namespace Tests\Feature;

use App\Services\Release\ReleaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\CreatesCtlTables;
use Tests\TestCase;

class ManifestEndpointTest extends TestCase
{
    use CreatesCtlTables;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createCtlTables();
        $this->seedTestReleases();
    }

    // =========================================================================
    // apps.json
    // =========================================================================

    public function test_apps_json_returns_200(): void
    {
        $this->getJson('/d/apps.json')->assertOk();
    }

    public function test_apps_json_has_schema_v21(): void
    {
        $this->getJson('/d/apps.json')
            ->assertOk()
            ->assertJsonPath('schema_version', '2.1');
    }

    public function test_apps_json_has_products_section(): void
    {
        $response = $this->getJson('/d/apps.json');
        $response->assertOk();

        $data = $response->json();
        $this->assertArrayHasKey('products', $data);
        $this->assertArrayHasKey('gnb', $data['products']);
        $this->assertArrayHasKey('utc', $data['products']);
    }

    public function test_apps_json_tui_is_deprecated(): void
    {
        $this->getJson('/d/apps.json')
            ->assertOk()
            ->assertJsonPath('products.tui.deprecated', true)
            ->assertJsonPath('products.tui.successor', 'mynet-cli');
    }

    public function test_apps_json_client_plugins_retired(): void
    {
        $response = $this->getJson('/d/apps.json');
        $data = $response->json();

        $this->assertArrayNotHasKey('client', $data['products']);
        foreach ($data['products'] as $key => $entry) {
            $this->assertArrayNotHasKey('plugins', $entry, "product {$key} 不得再带 plugins");
        }
    }

    public function test_apps_json_has_aliases(): void
    {
        $this->getJson('/d/apps.json')
            ->assertOk()
            ->assertJsonPath('aliases', []);
    }

    public function test_apps_json_has_backward_compatible_apps(): void
    {
        $response = $this->getJson('/d/apps.json');
        $data = $response->json();

        $this->assertArrayHasKey('apps', $data);
        // apps section has manifest URLs for products with releases
        $this->assertNotEmpty($data['apps']);
    }

    // =========================================================================
    // manifest.json
    // =========================================================================

    public function test_gnb_manifest_returns_200(): void
    {
        $this->getJson('/d/gnb/manifest.json')->assertOk();
    }

    public function test_gnb_manifest_schema_v11(): void
    {
        $this->getJson('/d/gnb/manifest.json')
            ->assertOk()
            ->assertJsonPath('schema_version', '1.1')
            ->assertJsonPath('project', 'gnb');
    }

    public function test_gnb_manifest_has_latest(): void
    {
        $response = $this->getJson('/d/gnb/manifest.json');
        $data = $response->json();

        $this->assertArrayHasKey('latest', $data);
        $this->assertArrayHasKey('stable', $data['latest']);
        $this->assertEquals('v1.6.0', $data['latest_stable']);
    }

    public function test_gnb_manifest_has_versions_with_artifacts(): void
    {
        $response = $this->getJson('/d/gnb/manifest.json');
        $data = $response->json();

        $this->assertArrayHasKey('versions', $data);
        $this->assertArrayHasKey('v1.6.0', $data['versions']);

        $version = $data['versions']['v1.6.0'];
        $this->assertArrayHasKey('artifacts', $version);
        $this->assertCount(2, $version['artifacts']); // linux/amd64 + linux/arm64

        $artifact = $version['artifacts'][0];
        $this->assertArrayHasKey('os', $artifact);
        $this->assertArrayHasKey('arch', $artifact);
        $this->assertArrayHasKey('file', $artifact);
        $this->assertArrayHasKey('url', $artifact);
        $this->assertArrayHasKey('sha256', $artifact);
    }

    public function test_tui_manifest_direct_lookup_works(): void
    {
        // "mynet" 现为现役桌面完整版，历史 tui 直接通过 /d/tui/manifest.json 查询
        $response = $this->getJson('/d/tui/manifest.json');
        $response->assertOk();

        $data = $response->json();
        $this->assertArrayHasKey('versions', $data);
        $this->assertArrayHasKey('v1.4.0', $data['versions']);
    }

    public function test_manifest_unknown_product_returns_404(): void
    {
        $this->getJson('/d/nonexistent/manifest.json')
            ->assertStatus(404);
    }

    // =========================================================================
    // plugins.json
    // =========================================================================

    public function test_client_plugins_returns_200(): void
    {
        $this->getJson('/d/client/plugins.json')->assertOk();
    }

    public function test_client_plugins_has_three_plugins(): void
    {
        $response = $this->getJson('/d/client/plugins.json');
        $data = $response->json();

        $this->assertEquals('1.0', $data['schema_version']);
        $this->assertEquals('client', $data['product']);
        $this->assertCount(3, $data['plugins']);
    }

    public function test_client_plugins_have_correct_structure(): void
    {
        $response = $this->getJson('/d/client/plugins.json');
        $plugins = $response->json('plugins');

        foreach ($plugins as $plugin) {
            $this->assertArrayHasKey('name', $plugin);
            $this->assertArrayHasKey('full_name', $plugin);
            $this->assertArrayHasKey('description', $plugin);
            $this->assertArrayHasKey('type', $plugin);
            $this->assertArrayHasKey('required', $plugin);
        }
    }

    public function test_plugins_for_non_client_product_returns_404(): void
    {
        $this->getJson('/d/gnb/plugins.json')
            ->assertStatus(404);
    }

    // =========================================================================
    // /d/{product}/{filename} 下载：按 filename 精确取件
    // =========================================================================

    public function test_download_serves_exact_filename(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('releases/gnb_linux_amd64_v1.6.0.tgz', 'TARBALL-BYTES');

        $this->get('/d/gnb/gnb_linux_amd64_v1.6.0.tgz?tenant=mynet.xiawo.ai')
            ->assertDownload('gnb_linux_amd64_v1.6.0@mynet.xiawo.ai.tgz');

        $response = $this->get('/d/gnb/gnb_linux_amd64_v1.6.0.tgz');

        $response->assertOk();
        $this->assertStringContainsString(
            'gnb_linux_amd64_v1.6.0.tgz',
            (string) $response->headers->get('content-disposition')
        );
    }

    public function test_download_rejects_same_tuple_wrong_filename(): void
    {
        // 同四元组但扩展名/文件名不同：不得把 tgz 的行套 .zip 文件名发出去
        $this->get('/d/gnb/gnb_linux_amd64_v1.6.0.zip')->assertNotFound();
    }

    public function test_download_missing_storage_file_returns_404_not_500_and_does_not_increment_counter(): void
    {
        // 模拟数据库有记录但磁盘文件缺失（GNB HTTP 500 根因）
        Storage::disk('local')->delete('releases/gnb_linux_amd64_v1.6.0.tgz');

        $this->get('/d/gnb/gnb_linux_amd64_v1.6.0.tgz')->assertNotFound();

        $cnt = DB::table('releases')
            ->where('filename', 'gnb_linux_amd64_v1.6.0.tgz')
            ->value('download_cnt');
        $this->assertSame(0, (int) $cnt, '缺失文件返回 404 时不得污染下载计数');
    }

    public function test_manifest_excludes_release_whose_storage_file_is_missing(): void
    {
        Storage::disk('local')->delete('releases/gnb_linux_amd64_v1.6.0.tgz');

        $response = $this->getJson('/d/gnb/manifest.json')->assertOk();
        $artifacts = $response->json()['versions']['v1.6.0']['artifacts'];
        $this->assertCount(1, $artifacts, '缺文件的脏记录应从 manifest 中过滤');
        $this->assertSame('gnb_linux_arm64_v1.6.0.tgz', $artifacts[0]['file']);
    }

    public function test_upload_rejects_prerelease_version_on_stable_channel(): void
    {
        $service = app(ReleaseService::class);
        $file = UploadedFile::fake()->createWithContent('mynet-lite_darwin_arm64_v0.5.0-rc.5.tgz', 'FAKE-TAR');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('禁止发布到 stable 渠道');

        $service->upload([
            'product' => 'mynet-lite',
            'version' => 'v0.5.0-rc.5',
            'platform' => 'darwin',
            'arch' => 'arm64',
            'channel' => 'stable',
            'is_stable' => true,
        ], $file);
    }

    public function test_upload_rejects_duplicate_filename_with_409_conflict(): void
    {
        $service = app(ReleaseService::class);
        $file = UploadedFile::fake()->createWithContent('gnb_linux_amd64_v1.6.0.tgz', 'FAKE-TAR');

        $this->expectException(ConflictHttpException::class);

        $service->upload([
            'product' => 'gnb',
            'version' => 'v1.6.0',
            'platform' => 'linux',
            'arch' => 'amd64',
            'channel' => 'stable',
            'is_stable' => true,
        ], $file);
    }

    // =========================================================================
    // conventions.json
    // =========================================================================

    public function test_conventions_returns_200(): void
    {
        $this->getJson('/d/conventions.json')->assertOk();
    }

    public function test_conventions_has_products_platforms_architectures(): void
    {
        $response = $this->getJson('/d/conventions.json');
        $data = $response->json();

        $this->assertArrayHasKey('products', $data);
        $this->assertArrayHasKey('platforms', $data);
        $this->assertArrayHasKey('architectures', $data);
    }
}
