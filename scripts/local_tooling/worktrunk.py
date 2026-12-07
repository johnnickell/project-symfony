"""Compatibility entry for owning runtime-free fixture qualification callers."""
from pathlib import Path
import subprocess

from .resources import require


def remove(root, selector, expected_oid, delivery=None, *, runtime_free_fixture=False):
    require(runtime_free_fixture and delivery is None,
            'Use bin/runtime finish for guarded application delivery')
    wrapper = Path(__file__).resolve().parents[2] / 'bin/runtime'
    result = subprocess.run([wrapper, 'remove-runtime-free-fixture', '--root', str(root),
                             '--worktree', str(selector), '--published-oid', expected_oid], cwd=root)
    require(result.returncode == 0, 'Runtime-free fixture removal incomplete')
    return 0
