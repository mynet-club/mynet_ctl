<?php

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use RuntimeException;

/**
 * GET /d/kb/tips-kb.json                          — tips/小助手知识库载荷（支持 ?version=<ver>）
 * GET /d/kb/tips-kb.json.sha256                   — 同文校验和
 * GET /d/kb/releases/{version}/tips-kb.json       — 按版本查询归档/现役快照
 * GET /d/kb/releases/{version}/tips-kb.json.sha256
 *
 * 与 /d/ 其它端点一致：无认证、可 CDN、脚本/清单类 no-cache。
 * 内容读蒸馏产物 scripts/tips-kb/tips-kb.json（build_tips_kb.py 生成；
 * 知识库 md 是源，手改产物不算源变更）。
 * 契约：docs/knowledge-base/spec/tips-kb-contract.md §3.2。
 */
class KbController extends Controller
{
    private const ARTIFACT = 'scripts/tips-kb/tips-kb.json';

    private const ARCHIVE_REL_DIR = 'scripts/tips-kb/releases';

    public function show(Request $request, string $name): Response
    {
        $requestedVersion = $request->query('version');
        $versionFilter = is_string($requestedVersion) && trim($requestedVersion) !== ''
            ? trim($requestedVersion)
            : null;

        return $this->serveArtifact($request, $name, $versionFilter);
    }

    public function showVersioned(Request $request, string $version, string $name): Response
    {
        return $this->serveArtifact($request, $name, trim($version));
    }

    /**
     * 解析当前现役或指定版本的 tips-kb.json 产物。
     *
     * @return array{path: string, content: string, sha256: string, version: string}|null
     */
    public static function resolveArtifact(?string $requestedVersion = null): ?array
    {
        if ($requestedVersion !== null && ! preg_match('/^v[0-9A-Za-z._-]+$/', $requestedVersion)) {
            return null;
        }

        $activePath = base_path(self::ARTIFACT);
        if (is_file($activePath)) {
            $activeContent = file_get_contents($activePath);
            if ($activeContent === false) {
                throw new RuntimeException('unreadable kb artifact');
            }
            $activeVersion = self::extractVersion($activeContent);
            if ($requestedVersion === null || $activeVersion === $requestedVersion) {
                return [
                    'path' => $activePath,
                    'content' => $activeContent,
                    'sha256' => hash('sha256', $activeContent),
                    'version' => $activeVersion,
                ];
            }
        } elseif ($requestedVersion === null) {
            return null;
        }

        // 按版本回退查询归档快照（优先仓库内归档，其次 storage 归档）
        $candidates = [
            base_path(self::ARCHIVE_REL_DIR."/{$requestedVersion}/tips-kb.json"),
            storage_path("app/kb/releases/{$requestedVersion}/tips-kb.json"),
        ];

        foreach ($candidates as $path) {
            if (! is_file($path)) {
                continue;
            }
            $content = file_get_contents($path);
            if ($content === false) {
                throw new RuntimeException('unreadable archived kb artifact');
            }
            $version = self::extractVersion($content);
            if ($version !== '' && $version !== $requestedVersion) {
                continue;
            }

            return [
                'path' => $path,
                'content' => $content,
                'sha256' => hash('sha256', $content),
                'version' => $version !== '' ? $version : $requestedVersion,
            ];
        }

        return null;
    }

    private function serveArtifact(Request $request, string $name, ?string $requestedVersion): Response
    {
        $wantChecksum = str_ends_with($name, '.sha256');
        $base = $wantChecksum ? substr($name, 0, -strlen('.sha256')) : $name;

        if ($base !== 'tips-kb.json') {
            abort(404, "unknown kb artifact: {$base}");
        }

        $artifact = self::resolveArtifact($requestedVersion);
        if ($artifact === null) {
            abort(404, $requestedVersion !== null
                ? "kb artifact not found for version: {$requestedVersion}"
                : 'kb artifact missing on server');
        }

        $content = $artifact['content'];
        $sha = $artifact['sha256'];
        $version = $artifact['version'];

        if ($wantChecksum) {
            return response($sha.'  '.$base."\n", 200, [
                'Content-Type' => 'text/plain; charset=utf-8',
                'Cache-Control' => 'no-cache, max-age=0, must-revalidate',
                'X-KB-Version' => $version,
            ]);
        }

        // 条件拉取（spec §3.2）：ETag = 全文 sha256；If-None-Match 命中 → 304
        if ($this->ifNoneMatchHits($request, $sha)) {
            return response('', 304, [
                'ETag' => '"'.$sha.'"',
                'X-KB-Checksum' => $sha,
                'X-KB-Version' => $version,
            ]);
        }

        return response($content, 200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-cache, max-age=0, must-revalidate',
            'X-KB-Checksum' => $sha,
            'X-KB-Version' => $version,
            'ETag' => '"'.$sha.'"',
        ]);
    }

    private static function extractVersion(string $content): string
    {
        $doc = json_decode($content, true);

        return is_array($doc) && isset($doc['version']) && is_string($doc['version'])
            ? $doc['version']
            : '';
    }

    private function ifNoneMatchHits(Request $request, string $sha): bool
    {
        $header = (string) $request->header('If-None-Match', '');
        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);
            if (str_starts_with($candidate, 'W/')) {
                $candidate = substr($candidate, 2);
            }
            $candidate = trim($candidate, '"');
            if ($candidate === $sha || $candidate === '*') {
                return true;
            }
        }

        return false;
    }
}
