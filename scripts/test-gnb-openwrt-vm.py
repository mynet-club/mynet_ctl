"""Exercise an ARM64 IPK and Go test binaries in a disposable offline OpenWrt VM.

Requires macOS ARM64, QEMU, and a local test image with a root serial shell.
Pass a directory with one mynet-gnb_*.ipk and Linux ARM64 driver.test and
upgrade.test from go test -c of the Agent driver and mynet/upgrade packages.
"""
import argparse
import hashlib
from pathlib import Path
import re
import socket
import subprocess
import tarfile
import tempfile
import time


CHECK = """set -eu
test "$(uname -m)" = aarch64
grep '^DISTRIB_RELEASE=' /etc/openwrt_release
./driver.test -test.v -test.run '^TestGNBProxyStatusMixedVersions$'
./upgrade.test -test.v -test.timeout=30s -test.run '^Test(OpenWrtOwnershipBoundary|OpenWrtNativeApplyOwnershipAndGenerationV2|GNBFourPartVersionOrdering|TransactionGNBLegacyGuard|GenerationTransaction|GNBLegacyMisnamed1610Migration|GNBSuiteStatus)$'
ip route show >before
if opkg list-installed | grep -q '^mynet-gnb '; then echo FAIL-nonempty; exit 1; fi
opkg install ./suite.ipk
opkg status mynet-gnb | grep '^Version: 1[.]7[.]0~beta-r'
bin=/etc/mynet/driver/gnb/bin
for f in gnb gnb_ctl gnb_es gnb_crypto; do test -x "$bin/$f"; done
"$bin/gnb" --version 2>&1 | grep '1[.]7[.]0'
opkg remove mynet-gnb
for f in gnb gnb_ctl gnb_es gnb_crypto; do test ! -e "$bin/$f"; done
ip route show >after
cmp before after
echo PASS-opkg
"""


def digest(path):
    with path.open("rb") as file:
        return hashlib.file_digest(file, "sha256").digest()


def run_console(vm, directory):
    deadline = time.monotonic() + 150
    address = directory / "serial"
    while not address.exists():
        if vm.poll() is not None or time.monotonic() >= deadline:
            raise RuntimeError("No QEMU serial socket")
        time.sleep(.1)
    data = bytearray()
    sent = False
    with socket.socket(socket.AF_UNIX) as channel:
        channel.connect(str(address))
        channel.settimeout(.5)
        while time.monotonic() < deadline:
            try:
                chunk = channel.recv(8192)
                if not chunk:
                    break
                data.extend(chunk)
            except TimeoutError:
                if not sent and b"Linux version" in data:
                    channel.sendall(b"\r")
            if not sent and b"root@" in data and b"# " in data[-200:]:
                sent = True
                channel.sendall(b"\r")
                time.sleep(.3)
                # Virtio discovery order varies. Only extract from the payload.
                channel.sendall(
                    b"echo GNB_''BEGIN; (set -e; mkdir /tmp/gnbtest; cd /tmp/gnbtest; "
                    b"for b in /dev/vda /dev/vdb; do if tar tf $b 2>/dev/null | grep -qx upgrade.test; "
                    b"then tar xf $b; break; fi; done; sh check.sh; echo GNB_''PASS); echo GNB_''END\r")
            if b"GNB_END\r\n" in data:
                break
    # Never dump console boot logs or unrelated guest configuration.
    output = data.decode(errors="replace").replace("\r", "").partition("GNB_BEGIN\n")[2]
    for line in output.splitlines():
        if re.match(r"^(--- (PASS|FAIL): Test|PASS-opkg|FAIL-|DISTRIB_RELEASE=|Version: |GNB version )", line):
            print(line)
    passed = re.findall(r"^--- PASS: (Test\w+) ", output, re.M)
    if len(passed) != 8 or "PASS-opkg\nGNB_PASS\nGNB_END\n" not in output:
        raise RuntimeError("Incomplete guest tests or package cycle")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("disk", type=Path)
    parser.add_argument("artifacts", type=Path)
    parser.add_argument("--bios", default="/opt/homebrew/share/qemu/edk2-aarch64-code.fd")
    args = parser.parse_args()
    disk = args.disk.resolve(strict=True)
    ipk, = args.artifacts.glob("mynet-gnb_*.ipk")
    original = digest(disk)
    with tempfile.TemporaryDirectory() as temp:
        directory = Path(temp)
        check = directory / "check.sh"
        check.write_text(CHECK)
        with tarfile.open(directory / "payload.tar", "w", format=tarfile.USTAR_FORMAT,
                          dereference=True) as archive:
            archive.add(check, "check.sh")
            archive.add(ipk, "suite.ipk")
            for name in ("driver.test", "upgrade.test"):
                archive.add(args.artifacts / name, name)
        subprocess.run(["qemu-img", "create", "-f", "qcow2", "-F", "qcow2", "-b",
                        str(disk), "overlay.qcow2"], cwd=temp, check=True)
        vm = subprocess.Popen([
            "qemu-system-aarch64", "-M", "virt", "-cpu", "host", "-accel", "hvf",
            "-m", "512", "-smp", "2", "-bios", args.bios, "-nic", "none",
            "-drive", "if=none,file=overlay.qcow2,format=qcow2,id=hd0",
            "-device", "virtio-blk-device,drive=hd0",
            "-drive", "if=none,file=payload.tar,readonly=on,format=raw,id=hd1",
            "-device", "virtio-blk-device,drive=hd1", "-display", "none",
            "-monitor", "none", "-serial", "unix:serial,server=on,wait=on"], cwd=temp)
        try:
            run_console(vm, directory)
        finally:
            vm.terminate()
            try:
                vm.wait(timeout=10)
            except subprocess.TimeoutExpired:
                vm.kill()
                vm.wait()
            if digest(disk) != original:
                raise RuntimeError("Base disk changed")
    print("PASS unchanged base disk")


if __name__ == "__main__":
    main()
