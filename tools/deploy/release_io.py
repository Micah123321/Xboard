#!/usr/bin/env python3
"""Verify an immutable release artifact and reuse evidence while its identity matches."""
import argparse
import gzip
import hashlib
import json
import os
import pathlib
import time
import uuid


def atomic_json(path, value):
    path = pathlib.Path(path)
    path.parent.mkdir(parents=True, exist_ok=True)
    temporary = path.with_name(path.name + '.' + uuid.uuid4().hex + '.tmp')
    try:
        with temporary.open('x', encoding='utf-8') as stream:
            json.dump(value, stream, indent=2)
            stream.write('\n')
            stream.flush()
            os.fsync(stream.fileno())
        temporary.chmod(0o600)
        os.replace(temporary, path)
    finally:
        temporary.unlink(missing_ok=True)


def identity(path):
    stat = path.stat()
    return {'path': str(path.resolve()), 'device': stat.st_dev, 'inode': stat.st_ino,
            'size': stat.st_size, 'mtime_ns': stat.st_mtime_ns, 'ctime_ns': stat.st_ctime_ns}


def verify_artifact(path, expected_sha256, receipt, *, gzip_check=False, expected_size=None, fresh=False):
    path, receipt = pathlib.Path(path), pathlib.Path(receipt)
    if path.is_symlink() or not path.is_file():
        raise ValueError('Artifact must be a regular file, not a symlink')
    if path.resolve() == receipt.resolve():
        raise ValueError('Receipt must be separate from the artifact')
    digest = expected_sha256.lower()
    if len(digest) != 64 or any(c not in '0123456789abcdef' for c in digest):
        raise ValueError('Expected SHA256 must contain 64 hex characters')
    before = identity(path)
    if expected_size is not None and before['size'] != expected_size:
        raise ValueError('Artifact size mismatch')
    requirements = {'version': 1, 'identity': before, 'expected_sha256': digest,
                    'gzip_checked': gzip_check}
    # Windows ctime is creation time on supported Python versions, so do not cache it.
    if not fresh and os.name == 'posix':
        try:
            prior = json.loads(receipt.read_text(encoding='utf-8'))
            if isinstance(prior, dict) and prior.get('verified') is True and all(prior.get(k) == v for k, v in requirements.items()):
                if identity(path) != before:
                    raise ValueError('Artifact changed while checking receipt')
                return {**prior, 'reused': True}
        except (OSError, ValueError, TypeError):
            pass
    started = time.monotonic()
    sha = hashlib.sha256()
    with path.open('rb') as stream:
        for block in iter(lambda: stream.read(1024 * 1024), b''):
            sha.update(block)
    if sha.hexdigest() != digest:
        raise ValueError('Artifact SHA256 mismatch')
    if gzip_check:
        with gzip.open(path, 'rb') as stream:
            while stream.read(1024 * 1024):
                pass
    if identity(path) != before:
        raise ValueError('Artifact changed during verification')
    result = {**requirements, 'verified': True, 'verified_at': time.time(),
              'verification_seconds': time.monotonic() - started}
    atomic_json(receipt, result)
    return {**result, 'reused': False}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('artifact', type=pathlib.Path)
    parser.add_argument('--sha256', required=True)
    parser.add_argument('--receipt', type=pathlib.Path, required=True)
    parser.add_argument('--size', type=int)
    parser.add_argument('--gzip', action='store_true')
    parser.add_argument('--fresh', action='store_true')
    args = parser.parse_args()
    result = verify_artifact(args.artifact, args.sha256, args.receipt,
                             gzip_check=args.gzip, expected_size=args.size, fresh=args.fresh)
    print(json.dumps(result))


if __name__ == '__main__':
    main()
