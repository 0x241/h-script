"""Retrieve the tested image for the current protected stage tip without runner credentials."""
import hashlib
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import zipfile
from pathlib import Path

REPO = '0x241/h-script'
JOBS = {'validate', 'composer', 'npm', 'source', 'boundary', 'archive',
        'Image amd64', 'Image arm64', 'components', 'mysql84', 'mariadb1011',
        'mariadb114', 'browser-a', 'browser-b', 'H-Script acceptance'}


def api(route):
    return json.loads(subprocess.check_output(['gh', 'api', f'repos/{REPO}/{route}']))


def require(ok, message):
    if not ok:
        raise ValueError(message)


def verify(run, jobs, sha):
    require(run['head_sha'] == sha and run['head_branch'] == 'stage' and
            run['event'] == 'workflow_dispatch' and run['repository']['full_name'] == REPO and
            run['path'] == '.github/workflows/checks.yml' and run['conclusion'] == 'success',
            'Expected successful checks dispatched on this stage revision')
    require(JOBS <= {j['name'] for j in jobs if j['conclusion'] == 'success'} and
            all(j['conclusion'] == 'success' or (j['name'] == 'Daybreak status' and
                j['conclusion'] == 'skipped') for j in jobs), 'Incomplete job matrix')


def fetch(number, dest):
    require(re.fullmatch('[1-9][0-9]*', number), 'Invalid run number')
    base = 'actions/runs/' + number
    sha = api('branches/stage')['commit']['sha']
    require(re.fullmatch('[a-f0-9]{40}', sha), 'Invalid SHA')
    run = api(base)
    verify(run, api(base + '/jobs?per_page=100')['jobs'], sha)
    candidates = api(base + '/artifacts?per_page=100')['artifacts']
    image, = [a for a in candidates if a['name'] == 'image-amd64' and not a['expired']]
    require(image['workflow_run']['head_sha'] == sha, 'Wrong artifact revision')
    with tempfile.TemporaryDirectory(dir=dest.parent) as tmp:
        archive = Path(tmp) / 'image.zip'
        with archive.open('xb') as out:
            subprocess.run(['gh', 'api', f"repos/{REPO}/actions/artifacts/{image['id']}/zip"],
                           stdout=out, check=True)
        require('sha256:' + hashlib.sha256(archive.read_bytes()).hexdigest() == image['digest'],
                'Artifact digest mismatch')
        with zipfile.ZipFile(archive) as z:
            member, = [m for m in z.infolist() if m.filename == 'app.tar']
            require(0 < member.file_size < 2**31, 'Unexpected image size')
            with z.open(member) as src, (Path(tmp) / 'app.tar').open('xb') as dst:
                shutil.copyfileobj(src, dst)
        require(api('branches/stage')['commit']['sha'] == sha, 'Stage moved')
        require(api(base)['run_attempt'] == run['run_attempt'], 'Run changed')
        os.link(Path(tmp) / 'app.tar', dest)
    print(sha, image['digest'])


if __name__ == '__main__':
    fetch(sys.argv[1], Path(sys.argv[2]))
