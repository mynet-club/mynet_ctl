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
# Exercise the production datagram bridge with the host suite's in-memory flow.
# Import only its Swift fixtures, never run the host or roaming scripts.
sed '/^import NetworkExtension/d' "$ios/gnb_ios/PacketTunnel/PacketFlowBridge.swift" >Tests/Flow.swift
python3 - "$ios/tests/packet_flow.sh" <<'PY'
from pathlib import Path
import re, sys
packets, cellular = re.findall(r"<<'SWIFT'\n(.*?)\nSWIFT\n", Path(sys.argv[1]).read_text(), re.S)
stub, body = packets.split("let flow = NEPacketTunnelFlow()", 1)
with Path("Tests/Flow.swift").open("a") as f:
    f.write("\n" + stub + "\nfunc checkPackets() throws {\nlet flow = NEPacketTunnelFlow()" + body + "\n}\n")
    f.write("func checkCellular() {\n" + cellular + "\n}\n")
PY
# Rename fixture symbols so its fake UTC transport cannot replace library functions.
cat >Tests/Gate.c <<EOF
#define MYNET_EMBED_UTCD 1
#define gnb_extensions_utc_startup fixture_startup
#define gnb_extensions_tick fixture_tick
#define mn_utcd_start fixture_transport_start
#define mn_utcd_stop fixture_transport_stop
#define mn_utcd_running fixture_transport_running
#define MynetUTCPrepareV2 fixture_prepare
#define MynetUTCStopV2 fixture_stop
#define MynetUTCTickV2 fixture_poll
EOF
sed -e 's/int main(void)/int runGate(void)/' -e '/^    puts("PASS iOS UTC/a\
    return 0;
' "$ios/tests/utc_gate.c" >>Tests/Gate.c
# Both tests call the actual GNB library. UDP destinations are loopback only.
for part in policy runtime; do
    printf '#define main run_utc_%s\n#include "%s/tests/test_utc_%s.c"\n' "$part" "$g" "$part" >"Tests/$part.c"
done
cat >Tests/Bridge.h <<'EOF'
int runSelection(void);
int runGate(void);
int run_utc_policy(void);
int run_utc_runtime(void);
EOF
cat > Tests/Offline.swift <<'EOF'
import XCTest
final class Offline: XCTestCase {
    func testUTCPolicy() { XCTAssertEqual(run_utc_policy(), 0) }
    func testUTCLoopback() { XCTAssertEqual(run_utc_runtime(), 0) }
    func testPacketFlow() throws { try checkPackets() }
    func testCellularRecovery() { checkCellular() }
    func testUTCStartupGate() { XCTAssertEqual(runGate(), 0) }
    func testExitLink() { ExitLinkTests.main() }
    func testStartupExits() throws { try StartupExitTest.main() }
    func testNativeFailover() { XCTAssertEqual(runSelection(), 0) }
}
EOF
cat >flags <<EOF
        SWIFT_OBJC_BRIDGING_HEADER: Tests/Bridge.h
        HEADER_SEARCH_PATHS: "$g/src $g/libs $g/mynet/integration $g/mynet/proxy $g/mynet/utc $g/mynet/probe $ios/native $root/mynet_utc/include"
        OTHER_CFLAGS: "-DGNB_IOS_BUILD=1 -UNDEBUG"
        OTHER_LDFLAGS: "-Wl,-dead_strip $tmp/libgnb_ios.a"
EOF
mkdir Host
cat >Host/App.swift <<'EOF'
import SwiftUI
@main
struct OfflineHost: App {
    var body: some Scene {
        WindowGroup { Text("MyNet · Offline tests") }
    }
}
EOF
team=$(awk '/DEVELOPMENT_TEAM:/ {print $2; exit}' "$ios/tests/roam-ui/project.yml")
cat >project.yml <<EOF
name: Offline
settings:
  base:
    DEVELOPMENT_TEAM: $team
    CODE_SIGN_STYLE: Automatic
    GENERATE_INFOPLIST_FILE: YES
    IPHONEOS_DEPLOYMENT_TARGET: "16.0"
targets:
  OfflineHost:
    type: application
    platform: iOS
    sources: [Host]
    settings:
      base:
        PRODUCT_BUNDLE_IDENTIFIER: club.mynet.roamdebug.xctrunner
        INFOPLIST_KEY_UIApplicationSceneManifest_Generation: YES
        INFOPLIST_KEY_UILaunchScreen_Generation: YES
  OfflineTests:
    type: bundle.unit-test
    platform: iOS
    sources: [Tests]
    dependencies:
      - target: OfflineHost
    settings:
      base:
        PRODUCT_BUNDLE_IDENTIFIER: club.mynet.roamdebug.tests
        TEST_HOST: "\$(BUILT_PRODUCTS_DIR)/OfflineHost.app/OfflineHost"
        BUNDLE_LOADER: "\$(TEST_HOST)"
EOF
cat flags >>project.yml
cat >>project.yml <<'EOF'
schemes:
  Offline:
    build:
      targets:
        OfflineHost: all
        OfflineTests: [test]
    test:
      targets: [OfflineTests]
EOF
xcodegen generate
args=(-scheme Offline -derivedDataPath ./build -disableAutomaticPackageResolution)
if [[ -z "${3:-}" ]]; then
    xcodebuild "${args[@]}" -destination 'generic/platform=iOS' build-for-testing
else
    xcodebuild "${args[@]}" -destination "platform=iOS,id=$3" -destination-timeout 25 \
        -only-testing:OfflineTests/Offline test
fi
