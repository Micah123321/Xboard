#!/usr/bin/env python3
"""Start one deployment attempt with independent logs and a durable final result."""
import argparse
import contextlib
import json
import os
import pathlib
import subprocess
import sys
import time
import uuid

from release_io import atomic_json


@contextlib.contextmanager
def exclusive(path, blocking=False):
    path.parent.mkdir(parents=True, exist_ok=True)
    with path.open('a+b') as handle:
        handle.seek(0, os.SEEK_END)
        if handle.tell() == 0:
            handle.write(b'0')
            handle.flush()
        handle.seek(0)
        locked = False
        try:
            if os.name == 'nt':
                import msvcrt
                msvcrt.locking(handle.fileno(), msvcrt.LK_LOCK if blocking else msvcrt.LK_NBLCK, 1)
            else:
                import fcntl
                fcntl.flock(handle, fcntl.LOCK_EX | (0 if blocking else fcntl.LOCK_NB))
            locked = True
            yield
        finally:
            if locked:
                handle.seek(0)
                if os.name == 'nt':
                    msvcrt.locking(handle.fileno(), msvcrt.LK_UNLCK, 1)
                else:
                    fcntl.flock(handle, fcntl.LOCK_UN)


def read_status(job):
    return json.loads((job / 'status.json').read_text(encoding='utf-8'))


def status(job):
    value = read_status(job)
    if value['state'] == 'running':
        try:
            with exclusive(job / 'worker.lock'):
                value = read_status(job)
                if value['state'] == 'running':
                    value = {**value, 'state': 'interrupted', 'success': False}
        except (BlockingIOError, PermissionError):
            pass
    return value


def worker(job, attempt):
    os.umask(0o077)
    with exclusive(job / 'worker.lock'):
        request = json.loads((job / 'request.json').read_text(encoding='utf-8'))
        if request['attempt'] != attempt:
            raise ValueError('Deployment attempt changed')
        started = time.time()
        result = {'attempt': attempt, 'state': 'running', 'success': False,
                  'pid': os.getpid(), 'started_at': started, 'log': str(job / 'command.log')}
        atomic_json(job / 'status.json', result)
        counter = time.monotonic()
        try:
            with (job / 'command.log').open('ab', buffering=0) as log:
                completed = subprocess.run(request['argv'], cwd=request['cwd'],
                                           stdin=subprocess.DEVNULL, stdout=log,
                                           stderr=subprocess.STDOUT, check=False)
            result.update(state='completed' if completed.returncode == 0 else 'failed',
                          success=completed.returncode == 0, exit_code=completed.returncode)
        except Exception as error:
            result.update(state='failed', success=False, exit_code=None, error_type=type(error).__name__)
        result.update(finished_at=time.time(), elapsed_seconds=time.monotonic() - counter)
        atomic_json(job / 'status.json', result)
        return 0 if result['success'] else 1


def launch(job, cwd, argv):
    os.umask(0o077)
    job, cwd = job.resolve(), cwd.resolve()
    if not argv or not cwd.is_dir():
        raise ValueError('A command and an existing cwd are required')
    job.mkdir(parents=True, exist_ok=True)
    job.chmod(0o700)
    with exclusive(job / 'launch.lock', blocking=True):
        if (job / 'status.json').exists():
            # The same job never silently repeats a deployment, even after failure.
            return {**status(job), 'reused': True}
        attempt = uuid.uuid4().hex
        atomic_json(job / 'request.json', {'attempt': attempt, 'cwd': str(cwd), 'argv': argv})
        atomic_json(job / 'status.json', {'attempt': attempt, 'state': 'launching', 'success': False})
        kwargs = {'start_new_session': True} if os.name != 'nt' else {
            'creationflags': subprocess.DETACHED_PROCESS | subprocess.CREATE_NEW_PROCESS_GROUP}
        try:
            with (job / 'runner.log').open('ab', buffering=0) as log:
                child = subprocess.Popen([sys.executable, str(pathlib.Path(__file__).resolve()),
                                          'worker', str(job), attempt], cwd=cwd,
                                         stdin=subprocess.DEVNULL, stdout=log, stderr=log,
                                         close_fds=True, **kwargs)
            deadline = time.monotonic() + 5
            while time.monotonic() < deadline:
                value = read_status(job)
                if value['state'] != 'launching':
                    return {**value, 'reused': False}
                if child.poll() is not None:
                    value.update(state='failed', success=False, exit_code=child.returncode,
                                 error_type='WorkerStartFailed')
                    atomic_json(job / 'status.json', value)
                    return {**value, 'reused': False}
                time.sleep(0.05)
            return {**read_status(job), 'reused': False}
        except Exception as error:
            value = {'attempt': attempt, 'state': 'failed', 'success': False,
                     'error_type': type(error).__name__}
            atomic_json(job / 'status.json', value)
            raise


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest='action', required=True)
    start = commands.add_parser('launch')
    start.add_argument('--job', type=pathlib.Path, required=True)
    start.add_argument('--cwd', type=pathlib.Path, required=True)
    start.add_argument('argv', nargs=argparse.REMAINDER)
    state = commands.add_parser('status')
    state.add_argument('job', type=pathlib.Path)
    child = commands.add_parser('worker')
    child.add_argument('job', type=pathlib.Path)
    child.add_argument('attempt')
    args = parser.parse_args()
    if args.action == 'worker':
        return worker(args.job, args.attempt)
    if args.action == 'launch':
        argv = args.argv[1:] if args.argv[:1] == ['--'] else args.argv
        result = launch(args.job, args.cwd, argv)
    else:
        result = status(args.job)
    try:
        print(json.dumps(result), flush=True)
    except (BrokenPipeError, OSError):
        sys.stdout = open(os.devnull, 'w')
    return 1 if result['state'] in ['failed', 'interrupted'] else 0


if __name__ == '__main__':
    raise SystemExit(main())
