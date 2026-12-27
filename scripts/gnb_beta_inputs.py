"""Freeze or verify isolated local inputs for Beta validation. Never deploy."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import subprocess as sp
import tempfile

HERE = Path(__file__).resolve().parent
LOCK = json.loads((HERE / 'gnb-beta-inputs.json').read_text())


def checked(value, expected, name):
    if value != expected:
        raise ValueError(f'{name} differs from the Beta lock')


def validate(workspace):
    for repo, commit in LOCK['repos'].items():
        def git(*args):
            return sp.check_output(['git', '-C', workspace / repo, *args], text=True).strip()
        checked(git('rev-parse', commit + '^{commit}'), commit, repo)
        source = LOCK['gnb_source']
        if repo in ('mynet_android', 'mynet_ios'):
            checked(git('show', commit + ':gnb.revision'), source, repo)
        if repo == 'mynet_desktop':
            pin = json.loads(git('show', commit + ':release-lock.json'))['gnb_channels']['beta']
            checked(pin['source'], source, repo)
            checked(pin['checkout'], LOCK['repos']['mynet_gnb_integration'], repo)
            checked(pin['version'], LOCK['version'], repo)
        if repo == 'mynet_openwrt':
            pins = dict(line.split(':=', 1) for line in git('show', commit + ':versions.mk').splitlines()
                        if line.startswith('MYNET_GNB_'))
            checked(pins['MYNET_GNB_REF'], source, repo)
            checked(pins['MYNET_GNB_VERSION'], LOCK['version'], repo)
        if repo == 'mynet_gnb_integration':
            checked(git('show', source + ':version'), '1.7.0', repo)
            git('merge-base', '--is-ancestor', source, commit)
            checked(git('diff', '--name-only', source, commit, '--', 'src', 'libs', 'mynet', 'version'), '', repo)


def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def inventory(root):
    result = {}
    for repo in LOCK['repos']:
        base = root / repo
        if not base.is_dir() or base.is_symlink():
            raise ValueError('Missing source tree: ' + repo)
        for path in sorted(base.rglob('*')):
            if path.is_symlink():
                h = 'link:' + os.readlink(path)
            elif path.is_file():
                h = ('x:' if path.stat().st_mode & 0o111 else 'f:') + digest(path)
            else:
                continue
            result[path.relative_to(root).as_posix()] = h
    return result


def fingerprint(files):
    return hashlib.sha256(json.dumps(files, sort_keys=True).encode()).hexdigest()


def export(root):
    validate(HERE.parent.parent)
    root.mkdir(mode=0o700)
    for repo, commit in LOCK['repos'].items():
        dest = root / repo
        dest.mkdir()
        if repo == 'mynet_gnb_integration':
            commit = LOCK['gnb_source']
        with tempfile.TemporaryFile() as tmp:
            sp.run(['git', '-C', HERE.parent.parent / repo, 'archive', commit], stdout=tmp, check=True)
            tmp.seek(0)
            sp.run(['tar', '-xf', '-', '-C', dest], stdin=tmp, check=True)
    data = dict(inputs=LOCK, files=inventory(root))
    checked(fingerprint(data['files']), LOCK['inventory_sha256'], 'archive inventory')
    (root / 'inputs.json').write_text(json.dumps(data, sort_keys=True, indent=2) + '\n')


def verify(root):
    data = json.loads((root / 'inputs.json').read_text())
    checked(data['inputs'], LOCK, 'source revisions')
    files = inventory(root)
    checked(files, data['files'], 'source content')
    checked(fingerprint(files), LOCK['inventory_sha256'], 'archive inventory')
    print('Verified', len(files), 'files in', len(LOCK['repos']), 'source archives')


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=['check', 'export', 'verify'])
    parser.add_argument('directory', nargs='?', type=Path)
    args = parser.parse_args()
    if args.action == 'check':
        validate(HERE.parent.parent)
        print(LOCK['version'], 'locks agree')
    elif args.directory is None:
        parser.error('specify an isolated directory')
    elif args.action == 'export':
        export(args.directory)
    else:
        verify(args.directory)
