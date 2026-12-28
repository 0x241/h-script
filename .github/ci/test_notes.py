from pathlib import Path
import tempfile
import unittest
from notes import render


class ReleaseNotes(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name)
        (self.root / 'VERSION').write_text('2.0.8\n')
        (self.root / 'SCHEMA_VERSION').write_text('2.0.9\n')
        self.path = self.root / '.github/releases/2.0.8.md'
        self.path.parent.mkdir(parents=True)
        self.valid = '## English\nH-Script 2.0.8 fixes the editor.\n## Русский\nH-Script 2.0.8 исправляет редактор.'

    def test_assets(self):
        self.path.write_text(self.valid)
        result = render(self.root)
        self.assertIn(
            '| [Docker Hub](https://hub.docker.com/r/0x241/h-script) | `docker.io/0x241/h-script:2.0.8` |',
            result.splitlines(),
        )
        for item in ['v2.0.8/h-script-2.0.8-shared-hosting.tar.gz', '2.0.9', 'ghcr.io/0x241/h-script:2.0.8', 'SHA256SUMS', 'исправляет']:
            self.assertIn(item, result)

    def test_missing(self):
        with self.assertRaises(ValueError):
            render(self.root)

    def test_invalid(self):
        for body in [self.valid.split('## Русский')[0], self.valid.replace('2.0.8', '2.0.7'),
                     self.valid.replace('исправляет редактор', 'English only'), self.valid + ' TBD',
                     self.valid.replace('fixes the editor', 'исправляет редактор'),
                     self.valid + ' file://example', self.valid + '\n## English\ntext']:
            with self.subTest(body=body), self.assertRaises(ValueError):
                self.path.write_text(body)
                render(self.root)


if __name__ == '__main__':
    unittest.main()
