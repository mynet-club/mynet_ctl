"""Darwin GNB forwarding lab. Uses Linux TUNs via a socket pair, never macOS utun."""
import argparse
import collections
import contextlib
import hashlib
import json
import os
from pathlib import Path
import select
import socket
import struct
import subprocess as sp
import sys
import tempfile
import time

NODES = (1, 2, 3, 4)
DEST = '198.18.156.55'
INTERVAL = .15
RUN = 12
HEADER = struct.Struct('!BH')


def frame(fd, node, data):
    buf = HEADER.pack(node, len(data)) + data
    while buf:
        buf = buf[os.write(fd, buf):]


def receive(fd):
    def read(n):
        out = b''
        while len(out) < n:
            block = os.read(fd, n - len(out))
            if not block:
                raise EOFError
            out += block
        return out
    node, size = HEADER.unpack(read(HEADER.size))
    if size > 1600:
        raise ValueError('oversized frame')
    return node, read(size)


def endpoints():
    """Each TUN and its UDP sockets stay in their own disposable Linux netns."""
    import fcntl
    import signal
    signal.alarm(180)
    assert sys.platform == 'linux' and os.geteuid() == 0
    assert not os.path.samefile('/proc/1/ns/net', '/proc/self/ns/net')
    assert socket.if_nameindex() == [(1, 'lo')]
    tun, servers, clients = {}, {}, {}
    for i in NODES:
        os.unshare(os.CLONE_NEWNET)
        assert socket.if_nameindex() == [(1, 'lo')]
        fd = os.open('/dev/net/tun', os.O_RDWR)
        fcntl.ioctl(fd, 0x400454ca, struct.pack('16sH', b'labtun', 0x1001))
        tun[fd] = i
        def ip(*args):
            sp.run(['ip', *args], check=True, stdout=sp.DEVNULL)
        ip('link', 'set', 'lo', 'up')
        ip('addr', 'add', f'10.156.56.{i}/24', 'dev', 'labtun')
        ip('link', 'set', 'labtun', 'mtu', '1280', 'up')
        if i == 1:
            ip('route', 'add', DEST + '/32', 'dev', 'labtun')
            # Create both lanes before moving to the server namespaces.
            for n in range(701):
                s = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
                s.bind(('10.156.56.1', 22000 + n))
                clients[n] = s
        else:
            ip('addr', 'add', DEST + '/32', 'dev', 'lo')
            s = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
            s.bind((DEST, 34102))
            servers[s] = i
    by_node = {v: k for k, v in tun.items()}
    active = {clients[0]: 0}
    frame(1, 0, b'ready')
    while True:
        for fd in select.select([0, *tun, *servers, *active], [], [])[0]:
            if fd == 0:
                try:
                    node, data = receive(fd)
                except EOFError:
                    return
                if node:
                    assert len(data) >= 20 and data[0] >> 4 == 4
                    assert os.write(by_node[node], data) == len(data)
                else:
                    seq = int(data)
                    assert 1 <= seq <= 700
                    active[clients[seq]] = seq
                    if seq > 30:
                        del active[clients[seq - 30]]
                    for lane in (0, seq):
                        clients[lane].sendto(struct.pack('!II', seq, lane), (DEST, 34102))
            elif fd in tun:
                packet = os.read(fd, 1600)
                if packet[0] >> 4 == 6:  # Ignore Linux link-local discovery on IPv4-only test TUNs.
                    continue
                assert packet[0] >> 4 == 4
                frame(1, tun[fd], packet)
            elif fd in servers:
                data, addr = fd.recvfrom(128)
                assert addr[0] == '10.156.56.1' and len(data) == 8
                fd.sendto(data + bytes([servers[fd]]), addr)
            else:
                data, addr = fd.recvfrom(128)
                seq, lane, server = struct.unpack('!IIB', data)
                assert addr == (DEST, 34102) and lane == active[fd]
                frame(1, 0, data)


def build(source, arch):
    # Test-only adapter. Keep Darwin's normal readv/writev and AF header.
    driver = source / 'src/Darwin/gnb_drv_darwin.c'
    text = driver.read_text()
    start = text.index('static int open_tun_darwin(')
    end = text.index('static int read_tun_darwin(', start)
    driver.write_text(text[:start] + """
static int open_tun_darwin(gnb_core_t *core) {
    struct sockaddr_storage addr;
    socklen_t len = sizeof(addr);
    if (getsockname(0, (struct sockaddr *)&addr, &len) || addr.ss_family != AF_UNIX)
        return -1;
    core->tun_fd = dup(0);
    return core->tun_fd < 0 ? -1 : 0;
}
""" + text[end:].replace('    if_down_script(gnb_core);', ''))
    target = 'arm64' if arch == 'arm64' else 'x86_64'
    env = dict(PATH='/usr/bin:/bin:/usr/sbin:/sbin', HOME=str(source))
    sp.run(['make', '-f', 'Makefile.Darwin', '-j4', 'all', 'CC=clang -arch ' + target,
            'WITH_PROBE=1', 'WITH_PROXY=1', 'WITH_UTC=1'], cwd=source, env=env,
           check=True, timeout=150, stdout=sp.DEVNULL)
    assert (source / 'mynet/probe/gnb_probe.o').stat().st_size > 0
    for prog in ['gnb', 'gnb_ctl', 'gnb_es', 'gnb_crypto']:
        binary = source / prog
        assert sp.check_output(['lipo', '-archs', binary], text=True).strip() == target
        print(prog, target, hashlib.sha256(binary.read_bytes()).hexdigest(), flush=True)
    version = sp.check_output([source / 'gnb', '--version'], text=True, stderr=sp.STDOUT)
    assert 'GNB version Dev 1.7.0 ' in version
    print(version.splitlines()[0], flush=True)


def config(root, bins):
    ports = {}
    with contextlib.ExitStack() as stack:
        for i in NODES:
            s = stack.enter_context(socket.socket(socket.AF_INET, socket.SOCK_DGRAM))
            s.bind(('127.0.0.1', 0))
            ports[i] = s.getsockname()[1]
    for i in NODES:
        d = root / str(i)
        (d / 'security').mkdir(parents=True)
        (d / 'ed25519').mkdir()
        sp.run([bins / 'gnb_crypto', '-c', '-p', d / f'security/{i}.private',
                '-k', d / f'security/{i}.public'], check=True, stdout=sp.DEVNULL, timeout=5)
        (d / 'node.conf').write_text(
            f'nodeid {i}\nsafe-index off\nlisten 127.0.0.1:{ports[i]}\nsocket-if-name lo0\n'
            f'ctl-block {d}/gnb.map\npid-file {d}/gnb.pid\nipv4-only on\n'
            'daemon off\nunified-forwarding off\nmulti-socket off\nfile-log-level 0\nmtu 1280\n')
        (d / 'route.conf').write_text(''.join(f'{j}|10.156.56.{j}|255.255.255.0\n' for j in NODES))
        (d / 'address.conf').write_text(''.join(f'n|{j}|127.0.0.1|{ports[j]}\n' for j in NODES if j != i))
        (d / 'proxy.conf').write_text(
            'role client\nproxy on\n[default]\nexit 2 w=70 order=0\nexit 3 w=20 order=1\nexit 4 w=10 order=2\n'
            if i == 1 else 'role server\nproxy on\ningress_open on\n')
    for i in NODES:
        for j in NODES:
            if i != j:
                os.link(root / str(j) / f'security/{j}.public', root / str(i) / f'ed25519/{j}.public')
    return ports


def exercise(root, bins, vm):
    ports = config(root, bins)
    processes, pipes = {}, {}
    bridge = sp.Popen(['orb', '-m', vm, '-u', 'root', 'unshare', '-n', 'python3', '-c',
                       Path(__file__).read_text() + '\nendpoints()'],
                      stdin=sp.PIPE, stdout=sp.PIPE, bufsize=0)
    input_fd, output_fd = bridge.stdin.fileno(), bridge.stdout.fileno()

    def start(i):
        assert i not in processes
        d = root / str(i)
        peer, local = socket.socketpair(socket.AF_UNIX, socket.SOCK_DGRAM)
        with local:
            p = sp.Popen([bins / 'gnb', '-c', d], cwd=d, stdin=local, stdout=sp.DEVNULL,
                         env={'PATH': '/usr/bin:/bin:/usr/sbin:/sbin', 'HOME': str(d)})
        processes[i] = p
        pipes[peer] = i
        print('start', i, p.pid, ports[i], flush=True)

    def stop(i):
        p = processes[i]
        if p.poll() is None:
            p.kill()
        p.wait(timeout=3)
        del processes[i]
        pipe = next(fd for fd, n in pipes.items() if n == i)
        del pipes[pipe]
        pipe.close()
        print('stopped', i, p.pid, flush=True)

    def states():
        out = sp.check_output([bins / 'gnb_ctl', '-b', root / '1/gnb.map', '-c', '-s'],
                              text=True, timeout=3)
        result = {}
        for line in out.splitlines():
            if line.startswith('node '):
                n = int(line.split()[1])
            elif line.startswith('proxy_stale:'):
                result[n] = 'stale'
            elif line.startswith('proxy_recovering:'):
                result.setdefault(n, 'recovering')
            elif line.startswith('proxy_ingress:'):
                result.setdefault(n, line.split(':')[1])
        return result

    seq = 0
    replies = {}
    af = struct.pack('!I', socket.AF_INET)

    def phase(name, expected, action=None):
        nonlocal seq
        t0 = time.monotonic()
        if action:
            action()
        first = seq + 1
        due = t0
        end = t0 + (10 if not expected else 16)
        checked = 0
        while time.monotonic() < end:
            assert all(p.poll() is None for p in processes.values())
            now = time.monotonic()
            if now >= due:
                seq += 1
                frame(input_fd, 0, str(seq).encode())
                due = now + INTERVAL
            for fd in select.select([output_fd, *pipes], [], [], max(0, due - now))[0]:
                if fd == output_fd:
                    i, data = receive(fd)
                    if i:
                        for sock, node in pipes.items():
                            if node == i:
                                sock.send(af + data)
                    else:
                        num, lane, server = struct.unpack('!IIB', data)
                        key = (num, bool(lane))
                        assert num <= seq and key not in replies and server in (2, 3, 4)
                        replies[key] = (server, time.monotonic())
                else:
                    packet = fd.recv(2048)
                    assert packet[:4] == af, (len(packet), packet[:10].hex())
                    frame(input_fd, pipes[fd], packet[4:])
            if expected and seq != checked and seq >= first + RUN - 1 and all(
                    replies.get((k, True), (None,))[0] == expected and (k, False) in replies
                    for k in range(seq - RUN + 1, seq + 1)):
                checked = seq
                if states().get(expected) == 'open':
                    break
        state = states()
        print(name, 'state', state)
        for fresh in (True, False):
            rx = [(k, *replies[k, fresh]) for k in range(first, seq + 1) if (k, fresh) in replies]
            match = [row for row in rx if row[1] == expected]
            print(json.dumps(dict(phase=name, lane='fresh' if fresh else 'fixed',
                    first_seq=first, last_seq=seq, sent=seq-first+1, paths=dict(collections.Counter(r[1] for r in rx)),
                    first_expected=round(match[0][2]-t0, 3) if match else None,
                    elapsed=round(time.monotonic()-t0, 3), received=[[k,i,round(t-t0,3)] for k,i,t in rx])), flush=True)
        if not expected:
            assert not any(k >= first for k, lane in replies)
            assert all(state.get(i) == 'stale' for i in NODES[1:])
        else:
            assert state.get(expected) == 'open'
            assert all(state.get(i) == 'stale' for i in NODES[1:] if i not in processes)
            for k in range(seq - RUN + 1, seq + 1):
                assert replies[k, True][0] == expected and (k, False) in replies

    try:
        assert select.select([output_fd], [], [], 15)[0] and receive(output_fd) == (0, b'ready')
        for i in NODES:
            start(i)
        for _ in range(100):
            time.sleep(.25)
            assert all(p.poll() is None for p in processes.values())
            if (root / '1/gnb.map').exists() and states() == {2:'open', 3:'open', 4:'open'}:
                break
        else:
            raise RuntimeError('no stable ingress')
        for i, proc in processes.items():
            observed = sp.check_output(['lsof', '-nP', '-a', '-p', str(proc.pid), '-iUDP'], text=True)
            assert f'127.0.0.1:{ports[i]}' in observed, observed
        phase('baseline', 2)
        phase('primary-down', 3, lambda: stop(2))
        phase('backup-down', 4, lambda: stop(3))
        phase('all-down', 0, lambda: stop(4))
        phase('third-up', 4, lambda: start(4))
        phase('backup-up', 3, lambda: start(3))
        phase('primary-up', 2, lambda: start(2))
    finally:
        for i in list(processes):
            stop(i)
        bridge.stdin.close()
        try:
            rc = bridge.wait(timeout=5)
        except sp.TimeoutExpired:
            bridge.kill()
            bridge.wait()
            raise
        assert rc == 0
        print('bridge stopped', flush=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('repo', type=Path)
    parser.add_argument('arch', choices=('arm64', 'amd64'))
    parser.add_argument('--vm', choices=('mynet-bindtest-linux',), required=True)
    parser.add_argument('--source', required=True)
    args = parser.parse_args()
    if os.geteuid() == 0 or not __debug__ or sys.platform != 'darwin':
        raise SystemExit('run unprivileged on macOS with assertions enabled')
    import re
    if not re.fullmatch('[0-9a-f]{40}', args.source):
        parser.error('full source SHA required')
    with tempfile.TemporaryDirectory(dir='/private/tmp', prefix='gnb-fd-') as path:
        root = Path(path)
        src = root / 'src'
        src.mkdir()
        raw = sp.check_output(['git', '-C', args.repo, 'archive', args.source])
        sp.run(['tar', '-xf', '-', '-C', src], input=raw, check=True)
        print('source', args.source, root, flush=True)
        build(src, args.arch)
        exercise(root, src, args.vm)
    print('PASS', args.arch, 'temporary tree removed', not root.exists())


if __name__ == '__main__' and sys.platform == 'darwin':
    main()
