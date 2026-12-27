"""Match a local artifact against reviewed Beta outputs and their frozen source inventory."""
import argparse
import json
import os
from pathlib import Path
import sys

import gnb_beta_inputs as inputs

CATALOG = Path(__file__).with_name('gnb-beta-artifacts.json')
SHARED = ('mynet_agent/shared/mobilegnb/', 'mynet_agent/mobilebridge/')
ADAPTERS = {
    'android': SHARED + ('mynet_android/agent_bridge/', 'mynet_android/gnb_android/app/src/main/cpp/',
                         'mynet_gnb_integration/mynet/platform/android/',
                         'mynet_android/gnb_android/app/src/main/java/club/mynet/gnb/GnbVpnService.kt',
                         'mynet_android/gnb_android/app/src/main/java/club/mynet/gnb/MobilePath.kt'),
    'ios': SHARED + ('mynet_ios/agent_bridge/', 'mynet_ios/native/',
                     'mynet_ios/gnb_ios/PacketTunnel/PacketFlowBridge.swift',
                     'mynet_ios/gnb_ios/PacketTunnel/PacketTunnelProvider.swift'),
}


def load_catalog():
    data = json.loads(CATALOG.read_text())
    inputs.checked(data['inputs'], inputs.LOCK, 'reviewed artifact inputs')
    return data['targets']


def overrides(root):
    found = []
    for key, repo in [('MYNET_GNB_ROOT', 'mynet_gnb_integration'), ('MYNET_UTC_ROOT', 'mynet_utc'),
                      ('MYNET_AGENT_ROOT', 'mynet_agent'), ('MYNET_GUI_ROOT', 'mynet_gui')]:
        value = os.getenv(key)
        if value and Path(value).resolve() != (root / repo).resolve():
            found.append(key)
    for key in ('WITH_PROXY', 'WITH_PROBE', 'WITH_UTC', 'MYNET_EMBED_UTCD'):
        if key in os.environ and os.environ[key].upper() not in ('1', 'ON', 'TRUE', 'YES'):
            found.append(key)
    return found


def record(root, target, artifact):
    target_info = load_catalog()[target]
    if artifact.is_symlink() or not artifact.is_file():
        raise ValueError('expected a regular local artifact')
    checksum = inputs.digest(artifact)
    inputs.checked(checksum, target_info['sha256'], 'artifact')
    # Bind the selected adapter files to the reviewed inventory, not to user metadata.
    files = inputs.inventory(root)
    inputs.checked(inputs.fingerprint(files), inputs.LOCK['inventory_sha256'], 'source inventory')
    platform = target_info['platform']
    adapters = {}
    for prefix in ADAPTERS.get(platform, ()):
        selected = {p: h for p, h in files.items() if p.startswith(prefix) and '/tests/' not in p}
        if not selected:
            raise ValueError('missing mobile source: ' + prefix)
        adapters.update(selected)
    changes = overrides(root)
    return dict(schema=1, channel='beta', scope='local-validation', target=target,
                inputs=inputs.LOCK, artifact=target_info, adapters=adapters,
                expected_extensions=['proxy', 'probe', 'utc'],
                expected_embedded_utcd=platform in ADAPTERS, development_overrides=changes)


def verify(root, target, artifact, manifest):
    actual = record(root, target, artifact)
    if actual['development_overrides']:
        raise ValueError('development overrides are not eligible for Beta verification')
    inputs.checked(json.loads(manifest.read_text()), actual, 'build record')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=('record', 'verify'))
    parser.add_argument('root', type=Path, help='exported Beta inputs')
    parser.add_argument('target', choices=sorted(load_catalog()))
    parser.add_argument('artifact', type=Path)
    parser.add_argument('manifest', type=Path)
    args = parser.parse_args()
    inputs.verify(args.root)
    if args.action == 'record':
        data = record(args.root, args.target, args.artifact)
        with args.manifest.open('x') as out:
            json.dump(data, out, indent=2, sort_keys=True)
            out.write('\n')
        if data['development_overrides']:
            print('Development only:', *data['development_overrides'])
    else:
        verify(args.root, args.target, args.artifact, args.manifest)
        print('Verified', args.target, inputs.LOCK['version'], inputs.LOCK['gnb_source'])


if __name__ == '__main__':
    try:
        main()
    except (ValueError, OSError, KeyError) as exc:
        sys.exit(str(exc))
