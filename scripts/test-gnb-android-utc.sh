#!/bin/bash
# Offline ARM64 tests. No APK install, VPN calls, device selection or Wi-Fi changes.
# Usage: bash test-gnb-android-utc.sh EXPORTED_INPUTS [BUILDER_OPENSSL_ARCHIVE]
set -euo pipefail
source_root=$(cd "${1:?exported input directory required}" && pwd)
builder=root@192.168.100.20
cache=${2:-}
if [[ -n "$cache" && ! "$cache" =~ ^/opt/[a-zA-Z0-9_./-]+/openssl-3\.5\.10\.tar\.gz$ ]]; then
    echo 'Expected an absolute SDK cache path on the builder' >&2
    exit 1
fi
python3 -B "$(dirname "$0")/gnb_beta_inputs.py" verify "$source_root"
[[ $(adb get-state) == device ]]
[[ $(adb shell getprop ro.product.cpu.abi | tr -d '\r') == arm64-v8a ]]
serial=$(adb get-serialno)
phone() { adb -s "$serial" "$@"; }
tmp=$(mktemp -d)
remote=
device=
cleanup() {
    if [[ "$device" =~ ^/data/local/tmp/gnb-utc\.[A-Za-z0-9]+$ ]]; then
        phone shell "rm -rf '$device'" || echo "Check temporary directory $device" >&2
    fi
    if [[ "$remote" =~ ^/opt/mynet-club/gnb-utc\.[A-Za-z0-9]+$ ]]; then
        # Validated remote mktemp path, expanded locally.
        # shellcheck disable=SC2029
        ssh "$builder" "rm -rf '$remote'" || echo "Check temporary directory $remote" >&2
    fi
    rm -rf "$tmp"
}
trap cleanup EXIT
remote=$(ssh "$builder" 'mktemp -d /opt/mynet-club/gnb-utc.XXXXXXXX')
[[ "$remote" =~ ^/opt/mynet-club/gnb-utc\.[A-Za-z0-9]+$ ]]
device=$(phone shell 'mktemp -d /data/local/tmp/gnb-utc.XXXXXXXX' | tr -d '\r')
[[ "$device" =~ ^/data/local/tmp/gnb-utc\.[A-Za-z0-9]+$ ]]
mkdir "$tmp/bin"
cp -R "$source_root/mynet_gnb_integration" "$tmp/core"
# Android shell has no writable /tmp. Only adjust the test directory templates.
for test in service epoch crash; do
    f="tests/test_utc_$test.c"
    sed "s@/tmp/gnb-utc-@$device/gnb-utc-@g" "$source_root/mynet_gnb_integration/$f" >"$tmp/core/$f"
done
rsync -a "$tmp/core" "$source_root/mynet_utc" "$builder:$remote/"
# Both paths validated before client-side expansion.
# shellcheck disable=SC2029
ssh "$builder" "cd '$remote' && bash -se -- '$cache'" <<'BUILD'
set -euo pipefail
export NDK_HOME=/opt/android-sdk/ndk/27.2.12479018
tools="$NDK_HOME/toolchains/llvm/prebuilt/linux-x86_64/bin"
cc="$tools/aarch64-linux-android26-clang"
make -C core/tests -j3 CC="$cc" CFLAGS='-O1 -g -std=gnu11 -DGNB_ANDROID_BUILD=1 -I../mynet/platform/android' \
    ../build/tests/test_utc_{forwarding,runtime,policy,service,epoch,crash}
mkdir bin
cp core/build/tests/test_utc_{forwarding,runtime,policy,service,epoch,crash} bin/
cd mynet_utc
if [[ -n "$1" ]]; then
    mkdir -p obj/android
    cp "$1" obj/android/
fi
# The pinned build script verifies the OpenSSL archive before extracting.
sh scripts/dev/build-android-utcd.sh >../build.log 2>&1 || { tail -10 ../build.log >&2; exit 1; }
ssl=obj/android/openssl-3.5.10
"$cc" -std=c11 -D_GNU_SOURCE -Iinclude -I"$ssl/include" tests/test_utcd_device.c \
    -Llib/android -lutcd "$ssl/libcrypto.a" -ldl -lm -Wl,-rpath,'$ORIGIN' -o ../bin/test-utcd
cp lib/android/libutcd.so ../bin/
BUILD
rsync -a "$builder:$remote/bin/" "$tmp/bin/"
phone push "$tmp/bin/." "$device/"
phone shell "cd '$device' && ulimit -c 0 && chmod 700 test* && \
    ./test_utc_policy && ./test_utc_runtime && ./test_utc_forwarding && \
    ./test_utc_service && ./test_utc_epoch && timeout 150 ./test_utc_crash"
phone shell "cd '$device' && ulimit -c 0 && LD_LIBRARY_PATH='$device' timeout 90 ./test-utcd '$device'" \
    >"$tmp/cycles.log" 2>&1 || { echo 'Embedded lifecycle test failed' >&2; exit 1; }
grep -F '100 native cycles passed' "$tmp/cycles.log"
