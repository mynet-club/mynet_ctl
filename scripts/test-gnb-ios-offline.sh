#!/bin/bash
# Usage: bash test-gnb-ios-offline.sh INPUT_ROOT IOS_ARM64_LIBGNB_A [DEVICE_UDID]
# Omit DEVICE_UDID to compile only. Reuses the development Roam test runner ID.
# Never include the roaming UI automation, which changes physical connectivity.
set -euo pipefail
root=$(cd "${1:?expected exported input root}" && pwd)
ios="$root/mynet_ios"
g="$root/mynet_gnb_integration"
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
cp "${2:?expected device library}" "$tmp/libgnb_ios.a"
cd "$tmp"
mkdir Tests
cp "$ios/gnb_ios/App/ExitLinkState.swift" "$ios/gnb_ios/Shared/GnbConfigParser.swift" Tests/
for test in startup_exit exit_link_state; do
    sed '/^@main$/d' "$ios/tests/$test.swift" > "Tests/$test.swift"
done
# Run the same native selection fixture inside the runner's writable sandbox.
sed -e 's/int main(void)/int runSelection(void)/' \
    -e 's@char dir\[\] = "/tmp/mynet-exits.XXXXXX";@char dir[8192]; snprintf(dir, sizeof(dir), "%s/mynet-exits.XXXXXX", getenv("TMPDIR"));@' \
    -e 's/char path\[128\]/char path[8300]/' \
    -e '/^}$/i\
    return 0;
' "$ios/tests/exit_selection.c" >Tests/Native.c
grep -q 'getenv("TMPDIR")' Tests/Native.c
cat > Tests/Offline.swift <<'EOF'
import XCTest
@_silgen_name("runSelection") func runSelection() -> Int32
final class Offline: XCTestCase {
    func testExitLink() { ExitLinkTests.main() }
    func testStartupExits() throws { try StartupExitTest.main() }
    func testNativeFailover() { XCTAssertEqual(runSelection(), 0) }
}
EOF
cat >flags <<EOF
        HEADER_SEARCH_PATHS: "$g/src $g/libs $g/mynet/integration $g/mynet/proxy $g/mynet/utc $g/mynet/probe $ios/native"
        OTHER_CFLAGS: "-DGNB_IOS_BUILD=1 -UNDEBUG"
        OTHER_LDFLAGS: "-Wl,-dead_strip $tmp/libgnb_ios.a"
EOF
sed '/GENERATE_INFOPLIST_FILE/r flags
' "$ios/tests/roam-ui/project.yml" >project.yml
xcodegen generate
args=(-scheme Roam -derivedDataPath ./build -disableAutomaticPackageResolution)
if [[ -z "${3:-}" ]]; then
    xcodebuild "${args[@]}" -destination 'generic/platform=iOS' build-for-testing
else
    xcodebuild "${args[@]}" -destination "platform=iOS,id=$3" -destination-timeout 25 \
        -only-testing:RoamUITests/Offline test
fi
