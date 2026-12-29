<?php

use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\PluginAdminController;
use App\Http\Controllers\Admin\ReleaseAdminController;
use App\Http\Controllers\Admin\ScriptAdminController;
use App\Http\Controllers\Admin\TokenAdminController;
use App\Http\Controllers\Api\V1\BundleInstallerController;
use App\Http\Controllers\Api\V1\DetectController;
use App\Http\Controllers\Api\V1\DocsController;
use App\Http\Controllers\Api\V1\InstallScriptController;
use App\Http\Controllers\Api\V1\KbController;
use App\Http\Controllers\Api\V1\ManifestController;
use App\Http\Controllers\Api\V1\PackageIndexController;
use App\Http\Controllers\Api\V1\PluginController;
use App\Http\Controllers\Api\V1\ProxyController;
use App\Http\Controllers\Api\V1\ReleaseManifestController;
use App\Http\Controllers\Api\V1\ScriptController;
use App\Http\Controllers\PageController;
use Illuminate\Support\Facades\Route;

// ── 公开页面 ──────────────────────────────────────────────
Route::get('/', [PageController::class, 'home']);
Route::get('/downloads', [PageController::class, 'downloads']);
Route::get('/openwrt', [PageController::class, 'openwrt']);
Route::get('/tools', [PageController::class, 'tools']);
Route::get('/setup', [PageController::class, 'setup']);
Route::get('/quickconfig', [PageController::class, 'quickconfig']);

// ── 分发文件（.json / .sh，非 REST API） ─────────────────
Route::prefix('d')->group(function () {
    Route::get('/{package}/builds/{build}/{file}', [PackageIndexController::class, 'artifact'])
        ->where(['build' => '[A-Za-z0-9][A-Za-z0-9._-]{3,127}', 'file' => 'pkg\.(tgz|zip)(\.sig)?']);

    Route::get('/apps.json', [ManifestController::class, 'appsIndex']);
    Route::get('/conventions.json', [ManifestController::class, 'conventions']);

    // v2.1 小包多版本候选索引（PU07）与三档 edition bundle 索引（PU08）—— 版本化路径并行提供，旧端不切流
    Route::prefix('v2')->group(function () {
        Route::get('/packages.json', [PackageIndexController::class, 'catalog']);
        Route::get('/bundles.json', [ReleaseManifestController::class, 'bundleCatalog']);
        Route::get('/{package}/manifest.json', [PackageIndexController::class, 'latest'])
            ->where('package', '[a-z0-9_\-]+');
        Route::get('/{package}/manifest.json.sig', [PackageIndexController::class, 'latestSig'])
            ->where('package', '[a-z0-9_\-]+');
        Route::get('/{package}/sequences/{sequence}/manifest.json', [PackageIndexController::class, 'bySequence'])
            ->where(['package' => '[a-z0-9_\-]+', 'sequence' => '[0-9]+']);
        Route::get('/{package}/sequences/{sequence}/manifest.json.sig', [PackageIndexController::class, 'bySequenceSig'])
            ->where(['package' => '[a-z0-9_\-]+', 'sequence' => '[0-9]+']);
        Route::get('/{package}/candidates.json', [PackageIndexController::class, 'candidates'])
            ->where('package', '[a-z0-9_\-]+');

        Route::get('/{edition}/installers/{file}', [BundleInstallerController::class, 'show'])
            ->where('file', '[A-Za-z0-9_.-]+');
        Route::get('/{edition}/bundle-manifest.json', [ReleaseManifestController::class, 'bundleLatest'])
            ->where('edition', '[a-z0-9_\-]+');
        Route::get('/{edition}/bundle-manifest.json.sig', [ReleaseManifestController::class, 'bundleLatestSig'])
            ->where('edition', '[a-z0-9_\-]+');
        Route::get('/{edition}/sequences/{sequence}/bundle-manifest.json', [ReleaseManifestController::class, 'bundleBySequence'])
            ->where(['edition' => '[a-z0-9_\-]+', 'sequence' => '[0-9]+']);
        Route::get('/{edition}/sequences/{sequence}/bundle-manifest.json.sig', [ReleaseManifestController::class, 'bundleBySequenceSig'])
            ->where(['edition' => '[a-z0-9_\-]+', 'sequence' => '[0-9]+']);
        Route::get('/{edition}/releases/{version}/bundle-manifest.json', [ReleaseManifestController::class, 'bundleByVersion'])
            ->where(['edition' => '[a-z0-9_\-]+', 'version' => 'v?[0-9A-Za-z._\-]+']);
        Route::get('/{edition}/releases/{version}/bundle-manifest.json.sig', [ReleaseManifestController::class, 'bundleByVersionSig'])
            ->where(['edition' => '[a-z0-9_\-]+', 'version' => 'v?[0-9A-Za-z._\-]+']);
    });

    Route::get('/{product}/manifest.json', [ManifestController::class, 'manifest'])
        ->where('product', '[a-z0-9_\-]+');
    Route::get('/{package}/manifest.json.sig', [PackageIndexController::class, 'latestSig'])
        ->where('package', '[a-z0-9_\-]+');
    Route::get('/{package}/candidates.json', [PackageIndexController::class, 'candidates'])
        ->where('package', '[a-z0-9_\-]+');
    Route::get('/{product}/latest.json', [ManifestController::class, 'tauriLatest'])
        ->where('product', '[a-z0-9_\-]+');
    Route::get('/{edition}/bundle-manifest.json', [ReleaseManifestController::class, 'bundleLatest'])
        ->where('edition', '[a-z0-9_\-]+');
    Route::get('/{edition}/bundle-manifest.json.sig', [ReleaseManifestController::class, 'bundleLatestSig'])
        ->where('edition', '[a-z0-9_\-]+');
    Route::get('/{edition}/sequences/{sequence}/bundle-manifest.json', [ReleaseManifestController::class, 'bundleBySequence'])
        ->where(['edition' => '[a-z0-9_\-]+', 'sequence' => '[0-9]+']);
    Route::get('/{edition}/sequences/{sequence}/bundle-manifest.json.sig', [ReleaseManifestController::class, 'bundleBySequenceSig'])
        ->where(['edition' => '[a-z0-9_\-]+', 'sequence' => '[0-9]+']);
    Route::get('/{edition}/releases/{version}/bundle-manifest.json', [ReleaseManifestController::class, 'bundleByVersion'])
        ->where(['edition' => '[a-z0-9_\-]+', 'version' => 'v?[0-9A-Za-z._\-]+']);
    Route::get('/{edition}/releases/{version}/bundle-manifest.json.sig', [ReleaseManifestController::class, 'bundleByVersionSig'])
        ->where(['edition' => '[a-z0-9_\-]+', 'version' => 'v?[0-9A-Za-z._\-]+']);
    Route::get('/{product}/release-manifest.json', [ReleaseManifestController::class, 'latest'])
        ->where('product', '[a-z0-9_\-]+');
    Route::get('/{product}/release-manifest.json.sig', [ReleaseManifestController::class, 'latestSig'])
        ->where('product', '[a-z0-9_\-]+');
    Route::get('/{product}/releases/{version}/release-manifest.json', [ReleaseManifestController::class, 'byVersion'])
        ->where(['product' => '[a-z0-9_\-]+', 'version' => 'v[0-9A-Za-z._\-]+']);
    Route::get('/{product}/releases/{version}/release-manifest.json.sig', [ReleaseManifestController::class, 'byVersionSig'])
        ->where(['product' => '[a-z0-9_\-]+', 'version' => 'v[0-9A-Za-z._\-]+']);
    Route::get('/{product}/plugins.json', [ManifestController::class, 'plugins'])
        ->where('product', '[a-z0-9_\-]+');
    Route::get('/detect/openwrt.sh', [DetectController::class, 'openwrtScript']);
    Route::get('/install/openwrt.sh', [InstallScriptController::class, 'openwrt']);
    Route::get('/install/linux.sh', [InstallScriptController::class, 'linux']);
    Route::get('/proxy/install.sh', [ProxyController::class, 'installScript']);

    // 知识库公开文档（skill-kit 等）——必须写在 product 通配之前
    Route::get('/docs/{name}', [DocsController::class, 'show'])
        ->where('name', '[a-z0-9_\-]+\.(md|txt)(\.sha256)?');

    // tips/小助手知识库载荷（spec/tips-kb-contract.md §3.2）
    Route::get('/kb/releases/{version}/{name}', [KbController::class, 'showVersioned'])
        ->where(['version' => 'v[0-9A-Za-z._\-]+', 'name' => 'tips-kb\.json(\.sha256)?']);
    Route::get('/kb/{name}', [KbController::class, 'show'])
        ->where('name', 'tips-kb\.json(\.sha256)?');

    // mynet_proxy 插件清单（mp = mynet_proxy）
    // IP 大表 + DNS 上游 + 域名清单（D2）
    Route::get('/plugins/mp/{name}', [ProxyController::class, 'iplistFile'])
        ->where('name', '(interip|chinaip|dns-domestic|dns-clean|proxy-domains|direct-domains|proxy-ips|ad-domains|malware-domains)\.txt');

    // 插件下载
    Route::get('/plugins/{filename}', [PluginController::class, 'downloadByFilename'])
        ->where('filename', '.+\.(tgz|zip|tar\.gz)');

    // 脚本原文下载
    Route::get('/scripts/{targetVersion}/{name}', [ScriptController::class, 'rawVersioned'])
        ->where(['targetVersion' => 'v[\d][\d.]+[a-z]*', 'name' => '[a-z0-9_\-]+\.(sh|bash|py)']);
    Route::get('/scripts/{name}', [ScriptController::class, 'rawByRoute'])
        ->where('name', '[a-z0-9_\-]+\.(sh|bash|py)');

    // 二进制文件下载（按文件名解析 product/platform/arch/version）
    // ⚠️ filename 约束必须与 parseFilename/artifactKindForExt 的扩展名白名单**同步**：
    // 这里漏掉的原生安装器（exe/dmg/pkg）会被路由层 404 —— 与 H4 给 parseFilename 加的
    // 那三种不一致（2026-10-11 desktop 首次发布实测：件登记成功、下载面 404）。
    Route::get('/{product}/{filename}.sig', [ManifestController::class, 'releaseSignature'])
        ->where(['product' => 'mynet|mynet-cli|mynet-lite', 'filename' => '.+\.(tgz|zip|tar\.gz|ipk|apk|exe|dmg|pkg|ipa)']);
    Route::get('/{product}/{filename}', [ManifestController::class, 'downloadRelease'])
        ->where(['product' => '[a-z0-9_\-]+', 'filename' => '.+\.(tgz|zip|tar\.gz|ipk|apk|exe|dmg|pkg|ipa)']);
});

// ── Admin 登录（无需中间件） ──────────────────────────────
Route::get('/admin/login', [DashboardController::class, 'login'])->name('admin.login');
Route::post('/admin/login', [DashboardController::class, 'doLogin']);
Route::post('/admin/logout', [DashboardController::class, 'logout'])->name('admin.logout');

// ── Admin 后台（需要认证） ────────────────────────────────
Route::prefix('admin')->middleware('auth.admin')->group(function () {

    Route::get('/', [DashboardController::class, 'index'])->name('admin.dashboard');

    // Releases
    Route::get('/releases', [ReleaseAdminController::class, 'index'])->name('admin.releases');
    Route::get('/releases/create', [ReleaseAdminController::class, 'create'])->name('admin.releases.create');
    Route::post('/releases', [ReleaseAdminController::class, 'store']);
    Route::post('/releases/{id}/toggle', [ReleaseAdminController::class, 'toggle'])->where('id', '[0-9]+');
    Route::delete('/releases/{id}', [ReleaseAdminController::class, 'destroy'])->where('id', '[0-9]+');

    // Scripts
    Route::get('/scripts', [ScriptAdminController::class, 'index'])->name('admin.scripts');
    Route::get('/scripts/create', [ScriptAdminController::class, 'create'])->name('admin.scripts.create');
    Route::get('/scripts/{id}/edit', [ScriptAdminController::class, 'edit'])->where('id', '[0-9]+')->name('admin.scripts.edit');
    Route::post('/scripts', [ScriptAdminController::class, 'store']);
    Route::put('/scripts/{id}', [ScriptAdminController::class, 'update'])->where('id', '[0-9]+');
    Route::post('/scripts/{id}/toggle', [ScriptAdminController::class, 'toggle'])->where('id', '[0-9]+');

    // Plugins
    Route::get('/plugins', [PluginAdminController::class, 'index'])->name('admin.plugins');
    Route::get('/plugins/create', [PluginAdminController::class, 'create'])->name('admin.plugins.create');
    Route::post('/plugins', [PluginAdminController::class, 'store']);
    Route::post('/plugins/{id}/toggle', [PluginAdminController::class, 'toggle'])->where('id', '[0-9]+');

    // Tokens
    Route::get('/tokens', [TokenAdminController::class, 'index'])->name('admin.tokens');
    Route::get('/tokens/create', [TokenAdminController::class, 'create'])->name('admin.tokens.create');
    Route::post('/tokens', [TokenAdminController::class, 'store']);
    Route::post('/tokens/{id}/toggle', [TokenAdminController::class, 'toggle'])->where('id', '[0-9]+');
    Route::delete('/tokens/{id}', [TokenAdminController::class, 'destroy'])->where('id', '[0-9]+');
});
