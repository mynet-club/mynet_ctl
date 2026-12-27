"""Run with an exported inventory and one reviewed artifact, without rebuilding."""
import json
import os
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import patch

import gnb_beta_artifacts as checks


class ArtifactTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.manifest = Path(self.tmp.name) / 'record.json'
        self.data = checks.record(ROOT, TARGET, ARTIFACT)
        self.assertFalse(self.data['development_overrides'])

    def verify(self):
        self.manifest.write_text(json.dumps(self.data))
        checks.verify(ROOT, TARGET, ARTIFACT, self.manifest)

    def test_match(self):
        self.verify()

    def test_replaced_binary(self):
        old = self.manifest.with_suffix('.old')
        old.write_bytes(b'previous build')
        with self.assertRaisesRegex(ValueError, 'artifact'):
            checks.record(ROOT, TARGET, old)

    def test_other_agent(self):
        self.data = json.loads(json.dumps(self.data))
        self.data['inputs']['repos']['mynet_agent'] = 'a' * 40
        with self.assertRaisesRegex(ValueError, 'build record'):
            self.verify()

    def test_other_extensions(self):
        self.data['expected_extensions'].remove('probe')
        with self.assertRaisesRegex(ValueError, 'build record'):
            self.verify()

    def test_development(self):
        for key, value in [('MYNET_GNB_ROOT', self.tmp.name), ('WITH_PROBE', 'OFF'),
                           ('MYNET_EMBED_UTCD', '0')]:
            with self.subTest(key=key), patch.dict(os.environ, {key: value}):
                self.data = checks.record(ROOT, TARGET, ARTIFACT)
                self.assertIn(key, self.data['development_overrides'])
                with self.assertRaisesRegex(ValueError, 'development overrides'):
                    self.verify()
            with self.assertRaisesRegex(ValueError, 'build record'):
                self.verify()


if __name__ == '__main__':
    ROOT, TARGET, ARTIFACT = Path(sys.argv[1]), sys.argv[2], Path(sys.argv[3])
    unittest.main(argv=sys.argv[:1])
