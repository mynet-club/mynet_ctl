<?php

namespace App\Services\Manifest;

use App\Models\BundleManifest;
use InvalidArgumentException;

/**
 * 生成终端一键安装脚本（Linux / OpenWrt）。
 *
 * 解析放在 CTL 端：脚本里直接嵌入已按发行清单解析好的安装器 URL / SHA-256 / 版本，
 * 设备端只需要 POSIX sh + wget/curl + tar，不依赖 jq、不从 JSON 里抠字段。
 * 脚本正文会实时读取当前 channel 的最新 bundle，不在代码里硬编码版本。
 */
class InstallScriptBuilder
{
    public const CHANNELS = ['stable', 'beta', 'dev'];

    public const OPENWRT_SERIES = ['23.05', '24.10', '25.12'];

    public const OPENWRT_ARCHES = ['amd64', 'arm64'];

    public const LINUX_ARCHES = ['amd64', 'arm64'];

    public function __construct(private readonly ReleaseManifestService $manifests) {}

    /**
     * 生成 OpenWrt 一键安装脚本；没有可用的 mynet-cli bundle 时返回 null。
     */
    public function buildOpenWrt(?string $channel = null): ?string
    {
        $chosen = $this->resolveChannel($channel, fn (string $c): bool => $this->openWrtTargets($c) !== []);
        if ($chosen === null) {
            return null;
        }

        return $this->renderOpenWrt($chosen, $this->openWrtTargets($chosen));
    }

    /**
     * 生成 Linux 一键安装脚本；没有可用的 mynet-cli bundle 时返回 null。
     */
    public function buildLinux(?string $channel = null): ?string
    {
        $chosen = $this->resolveChannel($channel, fn (string $c): bool => $this->linuxTargets($c) !== []);
        if ($chosen === null) {
            return null;
        }

        return $this->renderLinux($chosen, $this->linuxTargets($chosen));
    }

    /**
     * 显式 channel 非法时抛 InvalidArgumentException；没指定时按 stable→beta→dev 找第一个有包的。
     */
    private function resolveChannel(?string $requested, callable $probe): ?string
    {
        if ($requested !== null && trim($requested) !== '') {
            $channel = strtolower(trim($requested));
            if (! in_array($channel, self::CHANNELS, true)) {
                throw new InvalidArgumentException("非法 channel: {$requested}（仅支持 stable/beta/dev）");
            }

            return $probe($channel) ? $channel : null;
        }
        foreach (self::CHANNELS as $channel) {
            if ($probe($channel)) {
                return $channel;
            }
        }

        return null;
    }

    /**
     * @return array<string, array{version: string, manager: string, installers: list<array{url: string, sha256: string, file: string, size: int}>}>
     */
    private function openWrtTargets(string $channel): array
    {
        $out = [];
        foreach (self::OPENWRT_SERIES as $series) {
            $kind = $series === '25.12' ? 'apk' : 'ipk';
            foreach (self::OPENWRT_ARCHES as $arch) {
                $record = $this->manifests->getLatestBundle('mynet-cli', $channel, [
                    'os' => 'openwrt',
                    'arch' => $arch,
                    'libc' => 'musl',
                    'sdk_series' => $series,
                ]);
                $installers = $record !== null ? $this->nativeInstallers($record, $kind) : [];
                if ($installers === []) {
                    continue;
                }
                $out[$series.':'.$arch] = [
                    'version' => (string) $record->release_version,
                    'manager' => $kind === 'apk' ? 'apk' : 'opkg',
                    'installers' => $installers,
                ];
            }
        }

        return $out;
    }

    /**
     * OpenWrt 一键安装走原生包（opkg / apk），不走独立 TGZ：只有原生包才带
     * luci-app-mynet 的页面文件，并能让包管理器接管安装归属。
     *
     * @return list<array{url: string, sha256: string, file: string, size: int}>
     */
    private function nativeInstallers(BundleManifest $record, string $kind): array
    {
        $installers = json_decode((string) $record->installers_json, true);
        if (! is_array($installers)) {
            return [];
        }
        $out = [];
        foreach ($installers as $installer) {
            if (! is_array($installer) || ($installer['kind'] ?? '') !== $kind) {
                continue;
            }
            $url = (string) ($installer['url'] ?? '');
            $sha = (string) ($installer['sha256'] ?? '');
            $file = (string) ($installer['file'] ?? '');
            if ($url === '' || $sha === '' || $file === '') {
                continue;
            }
            $out[] = ['url' => $this->absolute($url), 'sha256' => $sha, 'file' => $file, 'size' => (int) ($installer['size'] ?? 0)];
        }

        return $out;
    }

    /**
     * @return array<string, array{url: string, sha256: string, file: string, version: string}>
     */
    private function linuxTargets(string $channel): array
    {
        $out = [];
        foreach (self::LINUX_ARCHES as $arch) {
            $record = $this->manifests->getLatestBundle('mynet-cli', $channel, [
                'os' => 'linux',
                'arch' => $arch,
                'libc' => 'glibc',
            ]);
            $item = $record !== null ? $this->standaloneTgz($record) : null;
            if ($item === null) {
                continue;
            }
            $out[$arch] = $item + ['version' => (string) $record->release_version];
        }

        return $out;
    }

    /**
     * 一键安装使用独立 TGZ（不依赖 opkg/apk 的包管理器状态与 ABI 限制）。
     *
     * @return array{url: string, sha256: string, file: string}|null
     */
    private function standaloneTgz(BundleManifest $record): ?array
    {
        $installers = json_decode((string) $record->installers_json, true);
        if (! is_array($installers)) {
            return null;
        }
        foreach ($installers as $installer) {
            if (! is_array($installer) || ($installer['kind'] ?? '') !== 'tgz') {
                continue;
            }
            $url = (string) ($installer['url'] ?? '');
            $sha = (string) ($installer['sha256'] ?? '');
            $file = (string) ($installer['file'] ?? '');
            if ($url === '' || $sha === '' || $file === '') {
                continue;
            }

            return ['url' => $this->absolute($url), 'sha256' => $sha, 'file' => $file];
        }

        return null;
    }

    private function absolute(string $url): string
    {
        if (preg_match('#^https?://#i', $url) === 1) {
            return $url;
        }

        return rtrim((string) config('app.url'), '/').'/'.ltrim($url, '/');
    }

    private function shq(string $value): string
    {
        return "'".str_replace("'", "'\\''", $value)."'";
    }

    /**
     * @param  array<string, array{version: string, manager: string, installers: list<array{url: string, sha256: string, file: string, size: int}>}>  $targets
     */
    public function renderOpenWrt(string $channel, array $targets): string
    {
        $cases = '';
        foreach ($targets as $key => $t) {
            [$series, $arch] = explode(':', $key, 2);
            $bytes = 0;
            foreach ($t['installers'] as $installer) {
                $bytes += (int) ($installer['size'] ?? 0);
            }
            $downloadKb = (int) ceil($bytes / 1024);
            $cases .= "  {$series}:{$arch})\n";
            $cases .= '    NATIVE_MANAGER='.$this->shq($t['manager'])."\n";
            $cases .= '    BUNDLE_VERSION='.$this->shq($t['version'])."\n";
            // 下载需 1×，解包 + native-apply 代际 + 回滚余地放 3×。
            $cases .= '    DOWNLOAD_KB='.$downloadKb."\n";
            $cases .= '    INSTALL_KB='.($downloadKb * 3 + 2048)."\n";
            $cases .= "    check_space\n";
            foreach ($t['installers'] as $installer) {
                $cases .= '    fetch_verify '.$this->shq($installer['file']).' '
                    .$this->shq($installer['url']).' '.$this->shq($installer['sha256'])."\n";
            }
            $cases .= "    ;;\n";
        }

        $script = <<<'SH'
#!/bin/sh
# MyNet OpenWrt 一键安装脚本（CTL 生成；channel: {{CHANNEL}}）
# 用法（路由器 SSH，root）：
#   wget -qO- {{CTL_BASE}}/d/install/openwrt.sh | sh
#   curl -fsSL {{CTL_BASE}}/d/install/openwrt.sh | sh
#
# 用 OpenWrt 原生包管理器（opkg / apk）安装 mynet-cli 原生包与 luci-app-mynet，
# 然后打印 LuCI 的 MyNet 设置向导地址，在浏览器里登录、创建或绑定节点。
set -eu

CTL_BASE={{CTL_BASE_SH}}
CHANNEL={{CHANNEL_SH}}

say() { printf '\n\033[1;34m▸ %s\033[0m\n' "$*"; }
warn() { printf '\033[1;33m! %s\033[0m\n' "$*" >&2; }
die() { printf '\033[1;31m✗ %s\033[0m\n' "$*" >&2; exit 1; }

[ "$(id -u)" = "0" ] || die "请用 root 运行本脚本"
[ -f /etc/openwrt_release ] || die "未检测到 OpenWrt（/etc/openwrt_release 不存在）"

# ── 1. OpenWrt 系列 ──────────────────────────────────────────────
series=$(sed -n "s/^DISTRIB_RELEASE=[\"']*\([0-9][0-9]*\.[0-9][0-9]*\).*/\1/p" /etc/openwrt_release 2>/dev/null | head -n 1 || true)
if [ -z "$series" ]; then
  for f in /etc/opkg/distfeeds.conf /etc/apk/repositories /etc/apk/repositories.d/*.list; do
    [ -f "$f" ] || continue
    series=$(sed -n "s|.*/releases/\([0-9][0-9]*\.[0-9][0-9]*\).*|\1|p" "$f" 2>/dev/null | head -n 1 || true)
    [ -z "$series" ] || break
  done
fi
case "$series" in
  23.05|24.10|25.12) ;;
  *) die "不支持的 OpenWrt 版本系列: ${series:-未知}（支持 23.05 / 24.10 / 25.12）" ;;
esac

# ── 2. 架构（Go 架构口径）─────────────────────────────────────────
arch=$(uname -m 2>/dev/null || echo unknown)
case "$arch" in
  x86_64|amd64) arch=amd64 ;;
  aarch64|arm64) arch=arm64 ;;
  *) die "暂不支持当前架构: $arch（当前安装包仅覆盖 amd64 / arm64）" ;;
esac

# ── 3. 原生包列表（CTL 生成时按发行清单解析，设备端不解析 JSON）────
tmp="${TMPDIR:-/tmp}/mynet-install.$$"
mkdir -p "$tmp"
trap 'rm -rf "$tmp"' EXIT INT TERM

# ── 磁盘空间预检（下载临时目录 + 根分区解包空间）──────────────────
check_space() {
  avail_tmp=$(df -Pk "${TMPDIR:-/tmp}" 2>/dev/null | awk 'END {print $4}')
  avail_root=$(df -Pk / 2>/dev/null | awk 'END {print $4}')
  case "${avail_tmp:-}" in ''|*[!0-9]*) avail_tmp=0 ;; esac
  case "${avail_root:-}" in ''|*[!0-9]*) avail_root=0 ;; esac
  [ "$avail_tmp" -ge "$DOWNLOAD_KB" ] || die "临时目录 ${TMPDIR:-/tmp} 空间不足：至少需要 ${DOWNLOAD_KB} KiB，当前可用 ${avail_tmp} KiB"
  [ "$avail_root" -ge "$INSTALL_KB" ] || die "根分区 / 空间不足：至少需要 ${INSTALL_KB} KiB，当前可用 ${avail_root} KiB"
}

INSTALL_FILES=''
fetch_verify() {
  _file=$1; _url=$2; _sha=$3
  _dest="$tmp/$_file"
  _max=3
  _try=1
  _ok=0
  say "下载 $_file"
  while [ "$_try" -le "$_max" ]; do
    if [ "$_try" -gt 1 ]; then
      warn "下载中断，2 秒后重试（第 ${_try}/${_max} 次）: $_file"
      sleep 2
    fi
    if command -v curl >/dev/null 2>&1; then
      if [ "$_try" -eq 1 ]; then
        if curl -fL --progress-bar --connect-timeout 15 --speed-time 30 --speed-limit 1024 -o "$_dest" "$_url"; then
          _ok=1
        fi
      else
        if curl -fL --progress-bar --connect-timeout 15 --speed-time 30 --speed-limit 1024 -C - -o "$_dest" "$_url"; then
          _ok=1
        else
          _rc=$?
          if [ "$_rc" -eq 33 ]; then
            rm -f "$_dest"
            if curl -fL --progress-bar --connect-timeout 15 --speed-time 30 --speed-limit 1024 -o "$_dest" "$_url"; then
              _ok=1
            fi
          fi
        fi
      fi
    elif command -v wget >/dev/null 2>&1; then
      if [ "$_try" -eq 1 ]; then
        if wget -T 30 -O "$_dest" "$_url"; then
          _ok=1
        fi
      else
        if wget -c -T 30 -O "$_dest" "$_url"; then
          _ok=1
        fi
      fi
    else
      die "需要 curl 或 wget"
    fi
    if [ "$_ok" -eq 1 ]; then
      break
    fi
    _try=$((_try + 1))
  done
  [ "$_ok" -eq 1 ] || die "下载失败（已重试 ${_max} 次）: $_url"
  if command -v sha256sum >/dev/null 2>&1; then
    _got=$(sha256sum "$_dest" | awk '{print $1}')
  elif command -v shasum >/dev/null 2>&1; then
    _got=$(shasum -a 256 "$_dest" | awk '{print $1}')
  elif command -v openssl >/dev/null 2>&1; then
    _got=$(openssl dgst -sha256 "$_dest" | sed 's/^.*= //')
  else
    die "没有可用的 SHA-256 工具（sha256sum / shasum / openssl）"
  fi
  [ "$_got" = "$_sha" ] || die "SHA-256 校验失败: $_file"
  INSTALL_FILES="$INSTALL_FILES $_dest"
}

NATIVE_MANAGER=''
BUNDLE_VERSION=''
DOWNLOAD_KB=0
INSTALL_KB=0
case "$series:$arch" in
{{CASES}}
  *) die "当前 OpenWrt 没有可用安装包: series=$series arch=$arch channel=$CHANNEL" ;;
esac
[ -n "$INSTALL_FILES" ] || die "安装包列表为空"

# ── 4. 用 OpenWrt 原生包管理器安装（含 luci-app-mynet）───────────────
if [ "$NATIVE_MANAGER" = "apk" ]; then
  say "用 apk 安装 MyNet 原生包（mynet-cli + luci-app-mynet）"
  apk add --allow-untrusted $INSTALL_FILES || die "apk 安装失败"
else
  if [ "$arch" = "arm64" ]; then
    # aarch64_generic 原生包在 aarch64_cortex-* 固件上需要登记低优先级 arch（保留原列表，可撤销）
    if ! opkg print-architecture 2>/dev/null | awk '$2 == "aarch64_generic" { found=1 } END { exit !found }'; then
      { opkg print-architecture; printf 'arch aarch64_generic 5\n'; } > /etc/opkg/mynet-arch.conf || die "无法写 /etc/opkg/mynet-arch.conf"
      warn "已追加 aarch64_generic 架构（低优先级，/etc/opkg/mynet-arch.conf）"
    fi
  fi
  if [ -z "$(ls -A /var/opkg-lists 2>/dev/null || true)" ]; then
    say "刷新 opkg 软件源索引"
    opkg update || warn "opkg update 失败，继续尝试本地安装"
  fi
  say "用 opkg 安装 MyNet 原生包（mynet-cli + luci-app-mynet）"
  opkg install $INSTALL_FILES || die "opkg 安装失败"
fi

# ── 5. 安装信息 + 浏览器配置指引 ─────────────────────────────────
[ -x /usr/sbin/mynet ] || die "安装后未找到 /usr/sbin/mynet"
lan_ip=''
if command -v uci >/dev/null 2>&1; then
  lan_ip=$(uci -q get network.lan.ipaddr 2>/dev/null | head -n 1 || true)
fi
if [ -z "$lan_ip" ] && command -v ip >/dev/null 2>&1; then
  lan_ip=$(ip -4 route get 1.1.1.1 2>/dev/null | sed -n 's/.* src \([0-9][0-9.]*\).*/\1/p' | head -n 1 || true)
fi
[ -n "$lan_ip" ] || lan_ip='<路由器IP>'
wizard="http://${lan_ip}/cgi-bin/luci/admin/services/mynet/wizard"

# ── 4.5. 写入默认升级通道（不覆盖既有策略）──────────────────────────
if [ ! -f /etc/mynet/conf/upgrade.json ]; then
  mkdir -p /etc/mynet/conf
  printf '{"enabled":true,"channel":"%s","mode":"silent","check_interval_hours":6,"require_signature":true}\n' "$CHANNEL" > /etc/mynet/conf/upgrade.json
fi

printf '\n\033[1;32m✓ MyNet OpenWrt 安装完成\033[0m\n'
printf '  版本     : %s\n' "$BUNDLE_VERSION"
printf '  平台     : openwrt/%s · sdk-%s\n' "$arch" "$series"
printf '  安装方式 : %s 原生包（含 luci-app-mynet）\n' "$NATIVE_MANAGER"
printf '  安装目录 : /usr/lib/mynet\n'
printf '  配置目录 : /etc/mynet\n'
printf '  LuCI     : http://%s/cgi-bin/luci/admin/services/mynet\n' "$lan_ip"
if [ -f /www/luci-static/resources/view/mynet/wizard.js ]; then
  printf '\n后续配置请在浏览器中完成：\n'
  printf '  1) 打开 MyNet 设置向导: %s\n' "$wizard"
  printf '  2) 先用路由器管理员密码登录 LuCI，再用 MyNet 账号（email + 密码）登录\n'
  printf '  3) 选择已有节点绑定，或创建新节点，然后点击「一键连接」\n'
else
  printf '\n未检测到 MyNet 的 LuCI 界面（/www/luci-static/resources/view/mynet/wizard.js）。\n' >&2
  printf '  当前发行清单缺少 luci-app-mynet 原生包；请检查 CTL 发行，或手动安装该 .ipk/.apk。\n' >&2
  printf '  装好后用浏览器打开：%s\n' "$wizard" >&2
fi
SH;

        return strtr($script, [
            '{{CHANNEL}}' => $channel,
            '{{CTL_BASE}}' => rtrim((string) config('app.url'), '/'),
            '{{CTL_BASE_SH}}' => $this->shq(rtrim((string) config('app.url'), '/')),
            '{{CHANNEL_SH}}' => $this->shq($channel),
            '{{CASES}}' => $cases,
        ]);
    }

    /**
     * @param  array<string, array{url: string, sha256: string, file: string, version: string}>  $targets
     */
    public function renderLinux(string $channel, array $targets): string
    {
        $cases = '';
        foreach ($targets as $arch => $t) {
            $cases .= "  {$arch})\n";
            $cases .= '    INSTALLER_URL='.$this->shq($t['url'])."\n";
            $cases .= '    INSTALLER_SHA='.$this->shq($t['sha256'])."\n";
            $cases .= '    INSTALLER_FILE='.$this->shq($t['file'])."\n";
            $cases .= '    BUNDLE_VERSION='.$this->shq($t['version'])."\n";
            $cases .= "    ;;\n";
        }

        $script = <<<'SH'
#!/bin/sh
# MyNet Linux 一键安装脚本（CTL 生成；channel: {{CHANNEL}}）
# 用法（需要 root）：
#   curl -fsSL {{CTL_BASE}}/d/install/linux.sh | sudo sh
#   curl -fsSL {{CTL_BASE}}/d/install/linux.sh | sudo sh -s -- --skip-onboard
#   wget -qO- {{CTL_BASE}}/d/install/linux.sh | sudo sh
#
# 流程：识别架构 → 下载匹配的独立安装包 → SHA-256 校验 → 安装到 /opt/mynet
#       → 装配 systemd 服务 → 启动终端向导（输入 email / password 登录，
#       选择已有节点或创建新节点；加 --skip-onboard 可跳过交互向导）。
set -eu

CTL_BASE={{CTL_BASE_SH}}
CHANNEL={{CHANNEL_SH}}

say() { printf '\n\033[1;34m▸ %s\033[0m\n' "$*"; }
warn() { printf '\033[1;33m! %s\033[0m\n' "$*" >&2; }
die() { printf '\033[1;31m✗ %s\033[0m\n' "$*" >&2; exit 1; }

SKIP_ONBOARD="${MYNET_SKIP_ONBOARD:-0}"
for _arg in "$@"; do
  case "$_arg" in
    --skip-onboard) SKIP_ONBOARD=1 ;;
    *) die "未知参数: $_arg（支持 --skip-onboard）" ;;
  esac
done

[ "$(id -u)" = "0" ] || die "请用 root 运行本脚本（curl ... | sudo sh）"
[ ! -f /etc/openwrt_release ] || die "这是 OpenWrt：请改用 {{CTL_BASE}}/d/install/openwrt.sh"

arch=$(uname -m 2>/dev/null || echo unknown)
case "$arch" in
  x86_64|amd64) arch=amd64 ;;
  aarch64|arm64) arch=arm64 ;;
  *) die "暂不支持当前架构: $arch（当前安装包仅覆盖 amd64 / arm64）" ;;
esac

if command -v ldd >/dev/null 2>&1; then
  ldd --version 2>&1 | grep -qi glibc || die "当前 Linux 不是 glibc 环境（如 Alpine/musl），暂无对应安装包"
fi

INSTALLER_URL=''
INSTALLER_SHA=''
INSTALLER_FILE=''
BUNDLE_VERSION=''
case "$arch" in
{{CASES}}
  *) die "当前 Linux 没有可用安装包: arch=$arch channel=$CHANNEL" ;;
esac

tmp="${TMPDIR:-/tmp}/mynet-install.$$"
mkdir -p "$tmp"
trap 'rm -rf "$tmp"' EXIT INT TERM

say "下载 MyNet ${BUNDLE_VERSION}（linux/${arch}，channel ${CHANNEL}）"
_dest="$tmp/$INSTALLER_FILE"
_max=3
_try=1
_ok=0
while [ "$_try" -le "$_max" ]; do
  if [ "$_try" -gt 1 ]; then
    warn "下载中断，2 秒后重试（第 ${_try}/${_max} 次）: $INSTALLER_FILE"
    sleep 2
  fi
  if command -v curl >/dev/null 2>&1; then
    if [ "$_try" -eq 1 ]; then
      if curl -fL --progress-bar --connect-timeout 15 --speed-time 30 --speed-limit 1024 -o "$_dest" "$INSTALLER_URL"; then
        _ok=1
      fi
    else
      if curl -fL --progress-bar --connect-timeout 15 --speed-time 30 --speed-limit 1024 -C - -o "$_dest" "$INSTALLER_URL"; then
        _ok=1
      fi
    fi
  elif command -v wget >/dev/null 2>&1; then
    if [ "$_try" -eq 1 ]; then
      if wget -T 30 -O "$_dest" "$INSTALLER_URL"; then
        _ok=1
      fi
    else
      if wget -c -T 30 -O "$_dest" "$INSTALLER_URL"; then
        _ok=1
      fi
    fi
  else
    die "需要 curl 或 wget"
  fi
  if [ "$_ok" -eq 1 ]; then
    break
  fi
  _try=$((_try + 1))
done
[ "$_ok" -eq 1 ] || die "下载失败（已重试 ${_max} 次）: $INSTALLER_URL"

if command -v sha256sum >/dev/null 2>&1; then
  got=$(sha256sum "$_dest" | awk '{print $1}')
elif command -v shasum >/dev/null 2>&1; then
  got=$(shasum -a 256 "$_dest" | awk '{print $1}')
elif command -v openssl >/dev/null 2>&1; then
  got=$(openssl dgst -sha256 "$_dest" | sed 's/^.*= //')
else
  die "没有可用的 SHA-256 工具（sha256sum / shasum / openssl）"
fi
[ "$got" = "$INSTALLER_SHA" ] || die "SHA-256 校验失败：下载被改写或不完整"
say "SHA-256 校验通过"

( cd "$tmp" && tar -xzf "$INSTALLER_FILE" ) || die "解压失败"
[ -f "$tmp/install.sh" ] || die "安装包缺少 install.sh"
sh "$tmp/install.sh" /opt/mynet || die "安装失败（install.sh 返回非 0）"

bin=/opt/mynet/bin/mynet
[ -x "$bin" ] || die "安装后未找到 $bin"
MYNET_GATEWAYS="${MYNET_GATEWAYS:-wss://gw.mynet.club/v1/node/connect}"
"$bin" install --prefix /opt/mynet --home /opt/mynet --gateways "$MYNET_GATEWAYS" || die "服务装配失败"
if [ ! -f /opt/mynet/conf/upgrade.json ]; then
  mkdir -p /opt/mynet/conf
  printf '{"enabled":true,"channel":"%s","mode":"silent","check_interval_hours":6,"require_signature":true}\n' "$CHANNEL" > /opt/mynet/conf/upgrade.json
fi

if [ "$SKIP_ONBOARD" = "1" ]; then
  say "已跳过终端向导（--skip-onboard）"
  printf '  后续绑定：sudo %s node claim --token <token> --node <id>\n' "$bin"
  printf '  或运行向导：sudo %s onboard\n' "$bin"
elif "$bin" onboard --help >/dev/null 2>&1; then
  say "启动终端向导：登录 MyNet 账号，然后选择已有节点或创建新节点"
  if ( : </dev/tty ) 2>/dev/null; then
    "$bin" onboard </dev/tty || die "终端向导未完成；可稍后重跑： sudo $bin onboard"
  else
    printf '\n下一步：sudo %s onboard\n' "$bin"
  fi
else
  warn "当前安装的 mynet 版本暂不支持终端向导（mynet onboard）"
  printf '  后续绑定：sudo %s node claim --token <token> --node <id>\n' "$bin"
fi
SH;

        return strtr($script, [
            '{{CHANNEL}}' => $channel,
            '{{CTL_BASE}}' => rtrim((string) config('app.url'), '/'),
            '{{CTL_BASE_SH}}' => $this->shq(rtrim((string) config('app.url'), '/')),
            '{{CHANNEL_SH}}' => $this->shq($channel),
            '{{CASES}}' => $cases,
        ]);
    }
}
