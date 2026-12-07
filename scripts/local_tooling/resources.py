"""Native subprocess and private evidence helpers for the remaining Python callers."""
import json
import os
import subprocess


class Hold(Exception):
    pass


def require(condition, message):
    if not condition:
        raise Hold(message)


def run(argv, cwd, capture=False, env=None, timeout=1800, input=None):
    result = subprocess.run([str(v) for v in argv], cwd=cwd, env=env, timeout=timeout,
                            capture_output=capture, text=True, input=input)
    if result.returncode:
        # Captured Compose errors can contain resolved private settings. Native
        # streamed operations keep their actual diagnostics; never dump config.
        raise Hold('Command failed (exit ' + str(result.returncode) + '): ' + ' '.join(str(v) for v in argv[:3]))
    return result.stdout.strip() if capture else None


def text(argv, cwd):
    return run(argv, cwd, capture=True)


def query(argv, cwd, env=None):
    return json.loads(run(argv, cwd, capture=True, env=env))


def write_private(path, content):
    require(not path.is_symlink(), 'Refusing aliased runtime configuration: ' + str(path))
    path.parent.mkdir(parents=True, exist_ok=True, mode=0o700)
    temporary = path.with_suffix(path.suffix + '.tmp')
    # Exclusive creation refuses an unexpected concurrent writer/alias.
    with temporary.open('x') as stream:
        os.chmod(temporary, 0o600)
        stream.write(content)
    temporary.replace(path)
