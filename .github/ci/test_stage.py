import unittest
from stage import JOBS, REPO, verify


class Gate(unittest.TestCase):
    def test_gate(self):
        sha = 'a' * 40
        run = dict(head_sha=sha, head_branch='stage', event='workflow_dispatch',
                   repository={'full_name': REPO}, path='.github/workflows/checks.yml',
                   conclusion='success')
        jobs = [dict(name=n, conclusion='success') for n in JOBS]
        jobs.append(dict(name='Daybreak status', conclusion='skipped'))
        verify(run, jobs, sha)
        for change in [dict(head_sha='b' * 40), dict(head_branch='main'),
                       dict(event='pull_request'), dict(conclusion='failure'),
                       dict(repository={'full_name': 'example/fork'}), dict(path='other')]:
            with self.assertRaises(ValueError):
                verify({**run, **change}, jobs, sha)
        with self.assertRaises(ValueError):
            verify(run, jobs[1:], sha)
        with self.assertRaises(ValueError):
            verify(run, jobs + [dict(name='extra', conclusion='failure')], sha)


if __name__ == '__main__':
    unittest.main()
