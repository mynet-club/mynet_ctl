<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\Manifest\InstallScriptBuilder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use InvalidArgumentException;

/**
 * 终端一键安装脚本入口。
 *
 *   wget -qO- https://ctl.mynet.club/d/install/openwrt.sh | sh
 *   curl -fsSL https://ctl.mynet.club/d/install/linux.sh | sudo sh
 *
 * 脚本按请求时的发行清单生成：安装器 URL / SHA-256 / 版本都来自当前 channel 的
 * bundle-manifest（见 InstallScriptBuilder）。可用 ?channel=stable|beta|dev 覆盖。
 */
class InstallScriptController extends Controller
{
    public function __construct(private readonly InstallScriptBuilder $scripts) {}

    public function openwrt(Request $request): Response
    {
        return $this->serve($request, 'openwrt');
    }

    public function linux(Request $request): Response
    {
        return $this->serve($request, 'linux');
    }

    private function serve(Request $request, string $os): Response
    {
        $channel = $request->query('channel');
        $channel = is_string($channel) ? $channel : null;
        try {
            $script = $os === 'openwrt'
                ? $this->scripts->buildOpenWrt($channel)
                : $this->scripts->buildLinux($channel);
        } catch (InvalidArgumentException $e) {
            return $this->plain($e->getMessage()."\n", 422);
        }
        if ($script === null) {
            return $this->plain("当前没有可用的 MyNet {$os} 安装包（channel: ".($channel ?? 'auto')."）。\n", 404);
        }

        return response($script, 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Content-Disposition' => "inline; filename=\"mynet-install-{$os}.sh\"",
            'Cache-Control' => 'no-cache, max-age=0, must-revalidate',
        ]);
    }

    private function plain(string $message, int $status): Response
    {
        return response($message, $status, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-cache',
        ]);
    }
}
