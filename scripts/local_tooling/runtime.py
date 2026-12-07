"""Explicit checkout-scoped Compose operations; shared caches are never pruned."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import shlex
import subprocess
import sys

from .preparation import identity, resolve
from .resources import Hold, native_ids, query, registrations, require, run, text, write_private


def configuration(root):
    return json.loads((root / 'etc/local-tooling.json').read_text())


def environment():
    return {key: value for key, value in os.environ.items() if not key.startswith('COMPOSE_')}


def selected(root, selector=None, main=False, removed=False):
    if selector is None and not main:
        selector = str(root)
    safe, checkout, project, entry = resolve(root, selector, removed)
    isolated = checkout != safe
    project = os.environ.get('COMPOSE_PROJECT_NAME') or identity(safe, checkout)
    require(re.fullmatch(r'[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?', project),
            'COMPOSE_PROJECT_NAME must be one lowercase DNS label (letters, digits, hyphens)')
    return safe, checkout, project, entry, isolated


def compose(root, selector=None, main=False, *, require_image_labels=False):
    safe, checkout, project, entry, isolated = selected(root, selector, main)
    require(checkout.is_dir(), 'Selected source is absent')
    containers = guard(safe, checkout, project)
    require_owned_images(root, checkout, project, containers, require_labels=require_image_labels)
    for relative in ('vendor', 'var', 'client/node_modules', 'public/dist'):
        base = checkout / relative
        require(not base.is_symlink() and (not base.exists() or base.is_dir()), 'Mutable tree must belong to this checkout: ' + relative)
        if base.exists():
            for directory, directories, files in os.walk(base, followlinks=False):
                for name in directories + files:
                    path = Path(directory) / name
                    require(not path.is_symlink() or path.resolve().is_relative_to(checkout),
                            'Mutable-tree symlink escapes this checkout')
    env = environment()
    env.update({key: value.format(project=project, checkout=checkout, uid=os.getuid(), gid=os.getgid())
                for key, value in configuration(root).get('environment', {}).items()})
    env['FIGHT_CHECKOUT'] = str(checkout)
    env['FIGHT_PROJECT'] = project
    env['FIGHT_UID'] = str(os.getuid())
    env['FIGHT_GID'] = str(os.getgid())
    env['FIGHT_WRITER_UID'] = str(os.getuid())
    env['FIGHT_WRITER_GID'] = str(os.getgid())
    dotenv = checkout / '.env'
    require(not dotenv.is_symlink(), 'Compose environment must belong to this checkout')
    # Keep explicit configuration independent of ambient file selection.
    args = ['docker', 'compose', '--project-directory', str(checkout), '--project-name', project,
            '--env-file', str(dotenv) if dotenv.is_file() else '/dev/null',
            '--file', str(checkout / 'compose.yaml')]
    # Include optional services in the ownership model without enabling them on startup.
    model = query([*args, '--profile', '*', 'config', '--format=json'], checkout, env)
    require(not any(value.get('external') for group in ('volumes', 'networks')
                    for value in model.get(group, {}).values()), 'Shared external resources require a separate operator')
    services = {}
    common = Path(text(['git', 'rev-parse', '--path-format=absolute', '--git-common-dir'], checkout))
    for name, value in model['services'].items():
        settings = {'labels': {'io.fight.checkout': str(checkout)}}
        if value.get('build'):
            settings['image'] = project + '-' + name
            settings['build'] = {'labels': {'io.fight.checkout': str(checkout)}}
        mounts = []
        for mount in value.get('volumes', []):
            if mount['type'] == 'bind':
                source = Path(mount['source']).resolve()
                require(source == checkout or checkout in source.parents,
                        'Source configuration references storage outside this checkout')
        if configuration(root).get('mount_git', True) and (checkout / '.git').is_file():
            mounts.append({'type': 'bind', 'source': str(common), 'target': str(common), 'read_only': True})
        if mounts:
            settings['volumes'] = mounts
        services[name] = settings
    override = ['services:']
    for name, settings in services.items():
        override.append('  ' + name + ':')
        for key, value in settings.items():
            override.append('    ' + key + ': ' + json.dumps(value))
    for group in ('volumes', 'networks'):
        if model.get(group):
            override.append(group + ':')
            for name in model[group]:
                override += ['  ' + name + ':', '    name: ' + json.dumps(project + '_' + name),
                             '    labels: ' + json.dumps({'io.fight.checkout': str(checkout)})]
    state = safe / 'var/worktrees' / project
    require(state.resolve() == state, 'Runtime configuration alias refused')
    locator = state / 'locator.json'
    state.mkdir(parents=True, exist_ok=True)
    record = json.dumps({**entry, 'project': project}) + '\n'
    try:
        with locator.open('x') as stream:
            stream.write(record)
    except FileExistsError:
        require(not locator.is_symlink() and json.loads(locator.read_text())['path'] == str(checkout),
                'Runtime project locator belongs to another checkout')
        if locator.read_text() != record:
            write_private(locator, record)
    override_path = state / 'override.yaml'
    rendered = '\n'.join(override) + '\n'
    require(not override_path.is_symlink(), 'Runtime override alias refused')
    if not override_path.exists() or override_path.read_text() != rendered:
        write_private(override_path, rendered)
    args += ['--file', str(state / 'override.yaml')]
    return args, env, (safe, checkout, project, entry, isolated), model


def container_inventory(root):
    # Concurrent unrelated --rm jobs may disappear between native list/inspect.
    # Retry only after a fresh list proves that exact race; an unchanged failing
    # inventory remains an error, never evidence of absence.
    for attempt in range(3):
        ids = text(['docker', 'ps', '-aq'], root).splitlines()
        try:
            return query(['docker', 'inspect', *ids], root) if ids else []
        except Hold:
            current = text(['docker', 'ps', '-aq'], root).splitlines()
            require(set(ids) != set(current), 'Docker container inventory unavailable')
    raise Hold('Docker container inventory changed repeatedly; retry after concurrent jobs finish')


def guard(root, checkout, project):
    containers = container_inventory(root)
    owned = set()
    for container in containers:
        labels = container['Config'].get('Labels') or {}
        if labels.get('com.docker.compose.project') != project:
            continue
        require(labels.get('io.fight.checkout') == str(checkout), 'Unknown/foreign project container; retain it')
        source_mounts = {'/app': checkout, '/app/public': checkout / 'public'}
        for mount in container['Mounts']:
            target = mount['Destination']
            if mount['Type'] == 'bind' and target in source_mounts:
                require(Path(mount['Source']).resolve() == source_mounts[target],
                        'Project container mounts another checkout')
        owned.add(container['Id'])
    for kind in ('volumes', 'networks'):
        for resource in native_ids(root, kind, project):
            value = query(['docker', kind[:-1], 'inspect', resource], root)[0]
            require((value.get('Labels') or {}).get('io.fight.checkout') == str(checkout),
                    'Unknown/foreign project ' + kind + '; retain it')
            if kind == 'volumes':
                require(not any(c['Id'] not in owned and any(m.get('Name') == value['Name']
                        for m in c['Mounts']) for c in containers), 'Volume has a foreign/stopped consumer')
            else:
                require(not any(c['Id'] not in owned and any(n.get('NetworkID') == value['Id']
                        for n in c['NetworkSettings']['Networks'].values()) for c in containers),
                        'Network has a foreign/stopped consumer')
    return containers


def project_images(root, project=None):
    roles = configuration(root).get('images', [])
    tags = {}
    for tag in text(['docker', 'image', 'ls', '--format', '{{.Repository}}:{{.Tag}}'], root).splitlines():
        name, _, role = tag.removesuffix(':latest').rpartition('-')
        if role in roles and tag.endswith(':latest') and (project is None or name == project):
            tags[tag] = name
    if not tags:
        return []
    images = query(['docker', 'image', 'inspect', *tags], root)
    require(len(images) == len(tags) and all(tag in (image.get('RepoTags') or []) for tag, image in zip(tags, images)),
            'Docker image tags changed during inspection; retain them')
    return [(tag, name, image) for (tag, name), image in zip(tags.items(), images)]


def image_owners(image, project, containers):
    labels = image['Config'].get('Labels') or {}
    if labels.get('com.docker.compose.project') != project:
        return set()
    if labels.get('io.fight.checkout'):
        return {labels['io.fight.checkout']}
    # Legacy builds can be traced while a same-project container still uses the exact image.
    owners = set()
    for container in containers:
        native = container['Config'].get('Labels') or {}
        if container['Image'] != image['Id'] or native.get('com.docker.compose.project') != project:
            continue
        if native.get('io.fight.checkout'):
            owners.add(native['io.fight.checkout'])
        else:
            for mount in container['Mounts']:
                if mount['Type'] == 'bind' and mount['Destination'] in ('/app', '/app/public'):
                    source = Path(mount['Source']).resolve()
                    owners.add(str(source if mount['Destination'] == '/app' else source.parent))
    return owners


def require_owned_images(root, checkout, project, containers=(), *, require_labels=False):
    images = project_images(root, project)
    for tag, _, image in images:
        require(image_owners(image, project, containers) == {str(checkout)},
                'Unknown/foreign project image; retain it: ' + tag)
    if require_labels:
        for tag, _, image in images:
            if not (image['Config'].get('Labels') or {}).get('io.fight.checkout'):
                upgrade = shlex.join([str(root / 'bin/up'), '--worktree', str(checkout), '--build-only'])
                raise Hold('Legacy project image needs its existing container for ownership: ' + tag +
                           '. Before removing or replacing containers, run: COMPOSE_PROJECT_NAME=' +
                           project + ' ' + upgrade)
    return images


def require_runtime_retired(safe, checkout, project):
    registry = safe / 'var/worktrees'
    require(registry.resolve() == registry, 'Runtime configuration alias refused')
    if registry.exists():
        for state in sorted(registry.iterdir()):
            if state.name == project:
                continue
            locator = state / 'locator.json'
            require(not locator.is_symlink() and (not locator.exists() or state.resolve() == state),
                    'Runtime locator alias refused: ' + state.name)
            if locator.is_file():
                require(json.loads(locator.read_text())['path'] != str(checkout),
                        'Alternate runtime project ' + state.name + ' still belongs to this checkout; '
                        'inspect it and explicitly retire it with that COMPOSE_PROJECT_NAME before finish')
    require(not native_ids(safe, 'volumes', project),
            'Runtime storage remains; inspect and explicitly retire the named worktree before finish')
    containers = container_inventory(safe)
    for tag, name, image in project_images(safe):
        labels = image['Config'].get('Labels') or {}
        require(name != project and labels.get('io.fight.checkout') != str(checkout),
                'Checkout runtime image remains; explicitly retire its project before finish: ' + tag)
        if labels.get('com.docker.compose.project') == name:
            owners = image_owners(image, name, containers)
            require(owners and str(checkout) not in owners,
                    'Alternate runtime image ownership unresolved or still belongs to this checkout; retain source: ' + tag)
    # A missing locator is not proof of absence; Docker retains ownership on stopped storage too.
    label = 'label=io.fight.checkout=' + str(checkout)
    for resource in (('ps', '-a'), ('network', 'ls'), ('volume', 'ls')):
        remaining = text(['docker', *resource, '-q', '--filter', label], safe)
        require(not remaining, 'Checkout-owned Docker ' + ' '.join(resource) +
                ' resources remain; inspect and explicitly retire their project before finish: ' +
                ', '.join(remaining.splitlines()))


def down(root, selector=None, discard=False):
    safe, checkout, project, entry, isolated = selected(root, selector, main=True, removed=True)
    state = safe / 'var/worktrees' / project
    locator = state / 'locator.json'
    require(state.resolve() == state and not locator.is_symlink() and (not locator.exists()
            or json.loads(locator.read_text())['path'] == str(checkout)), 'Runtime project locator belongs to another checkout')
    containers = guard(safe, checkout, project)
    if discard:
        require(isolated, 'Main volumes are not disposable through worktree retirement')
    require_owned_images(root, checkout, project, containers, require_labels=True)
    legacy = configuration(root).get('legacy_down', [])
    if legacy:
        run([*legacy, str(checkout)], root)
    if discard:
        print('Explicit retirement: deleting named volumes for ' + project + ' at ' + str(checkout), flush=True)
    # A source-free model uses native project labels for orphan discovery. No secrets or live source needed.
    if not state.exists() and not any(native_ids(safe, kind, project)
                                      for kind in ('containers', 'networks', 'volumes')) and not project_images(safe, project):
        print('No runtime resources for project ' + project + '; shared images and caches retained', flush=True)
        return
    state.mkdir(parents=True, exist_ok=True)
    require(state.resolve() == state, 'Runtime configuration alias refused')
    cleanup = state / 'down.json'
    write_private(cleanup, json.dumps({'services': {}, 'name': project}) + '\n')
    command = ['docker', 'compose', '--project-directory', str(safe), '--project-name', project,
               '--env-file', '/dev/null', '--file', str(cleanup), 'down', '--remove-orphans']
    run(command, safe, env=environment())
    # Native Compose omits labeled plain `docker run` jobs such as docs previews.
    # Requalify ownership before retiring the exact remaining project containers.
    guard(safe, checkout, project)
    remaining = native_ids(safe, 'containers', project)
    if remaining:
        run(['docker', 'container', 'stop', *remaining], safe)
        guard(safe, checkout, project)
        remaining = native_ids(safe, 'containers', project)
        if remaining:
            run(['docker', 'container', 'rm', *remaining], safe)
    # Empty models cannot enumerate declared volumes/networks: retire remaining exact native objects.
    for kind in ('networks', 'volumes'):
        if kind == 'volumes' and not discard:
            continue
        for resource in native_ids(safe, kind, project):
            guard(safe, checkout, project)
            run(['docker', kind[:-1], 'rm', resource], safe)
    for kind in ('containers', 'networks', 'volumes'):
        if kind != 'volumes' or discard:
            require(not native_ids(safe, kind, project), 'Remaining project resources: ' + kind)
    if discard:
        for tag, _, image in require_owned_images(safe, checkout, project):
            current = query(['docker', 'image', 'inspect', tag], safe)[0]
            require(current['Id'] == image['Id'], 'Docker image tag changed; retain it: ' + tag)
            run(['docker', 'image', 'rm', tag], safe)
        require(not project_images(safe, project), 'Remaining task image tags')
        # The common source guard owns the default locator only. Clear an alternate
        # locator only after explicit, ownership-checked disposal of its runtime.
        if project != identity(safe, checkout) and locator.is_file():
            generated = (cleanup, state / 'override.yaml', locator)
            require(set(state.iterdir()).issubset(generated) and not any(path.is_symlink() for path in generated),
                    'Unexpected alternate runtime configuration; inspect and retain ' + str(state))
            for path in generated:
                path.unlink(missing_ok=True)
            state.rmdir()
    print(('Runtime retired' if discard else 'Runtime stopped; named volumes, keys and local images retained')
          + '; shared images and build caches retained', flush=True)


def main(root):
    os.umask(0o077)
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=('up', 'down', 'docker', 'inspect', 'finish', 'image-name'))
    parser.add_argument('--worktree')
    modes = parser.add_mutually_exclusive_group()
    modes.add_argument('--build-only', action='store_true')
    modes.add_argument('--gate-only', action='store_true', help='Prepare only the PHP service for the canonical gate')
    if sys.argv[1:2] == ['up']:
        modes.add_argument('--logs', action='store_true', help='Follow the selected stack logs after startup is ready')
    if sys.argv[1:2] == ['down']:
        parser.add_argument('--volumes', action='store_true', help='Explicitly discard the selected worktree runtime data')
    parser.add_argument('--task', help='Actual TASK identity for an enrolled new worktree')
    parser.add_argument('--outcome')
    parser.add_argument('--published-oid')
    parser.add_argument('--pr')
    args, argv = parser.parse_known_args()
    if args.action == 'image-name':
        require(len(argv) == 1 and argv[0].replace('-', '').isalnum(), 'Expected one image role')
        print(selected(root, args.worktree)[2] + '-' + argv[0])
        return 0
    if args.action == 'down':
        require(not argv, 'Unexpected down arguments')
        require(not args.volumes or args.worktree, 'Explicit volume retirement requires --worktree')
        down(root, args.worktree, discard=args.volumes)
        return 0
    if args.action == 'finish':
        require(not argv and args.worktree and args.outcome and args.published_oid and args.pr,
                'finish requires --worktree, --outcome, --published-oid and --pr')
        from .worktrunk import remove
        from .publication import published
        require(not os.environ.get('COMPOSE_PROJECT_NAME'), 'Retire an explicit project override separately before finish')
        safe, checkout, project, _, _ = selected(root, args.worktree, removed=True)
        down(root, args.worktree)
        require_runtime_retired(safe, checkout, project)
        def delivery(safe, checkout, ref):
            require_runtime_retired(safe, checkout, project)
            outcome = Path(args.outcome).resolve()
            require(outcome.is_file() and checkout not in outcome.parents,
                    'Record final outcomes outside disposable source first')
            published({'safe': str(safe), 'ref': ref}, args.published_oid, ref, args.pr)
        return remove(root, args.worktree, args.published_oid, delivery)
    if args.action == 'docker' and argv[:1] != ['compose']:
        if argv[:1] == ['ps']:
            safe, checkout, project, entry, isolated = selected(root, args.worktree)
            guard(safe, checkout, project)
            argv = ['ps', '--filter', 'label=com.docker.compose.project=' + project, *argv[1:]]
        if argv[:1] == ['run']:
            safe, checkout, project, entry, isolated = selected(root, args.worktree)
            guard(safe, checkout, project)
            options = ['--label', 'com.docker.compose.project=' + project,
                       '--label', 'io.fight.checkout=' + str(checkout)]
            if configuration(root).get('mount_git', True) and (checkout / '.git').is_file():
                common = text(['git', 'rev-parse', '--path-format=absolute', '--git-common-dir'], checkout)
                options += ['--mount', 'type=bind,source=' + common + ',target=' + common + ',readonly']
            argv = ['run', *options, *argv[1:]]
        return subprocess.run(['docker', *argv], cwd=root).returncode
    require_image_labels = False
    if args.action == 'docker':
        options = argv[1:]
        while options[:1] == ['--profile'] and len(options) > 1:
            options = options[2:]
        require(options and not options[0].startswith('-'),
                'Compose project and files are selected by the wrapper, not native global flags')
        # Native lifecycle commands can drop the only ownership proof without first rebuilding.
        require_image_labels = options[0] not in ('config', 'exec', 'images', 'logs', 'port', 'ps', 'top')
    command, env, selection, model = compose(root, args.worktree, main=args.action == 'up',
                                             require_image_labels=require_image_labels)
    safe, checkout, project, entry, isolated = selection
    guard(safe, checkout, project)
    if args.action == 'up':
        require(not argv, 'Unexpected up arguments')
        from .local_stack import healthy, phase, start
        for directory in configuration(checkout).get('directories', []):
            (checkout / directory).mkdir(parents=True, exist_ok=True)
        if args.gate_only or args.build_only:
            phase(checkout, {**env, 'BUILDX_NO_DEFAULT_ATTESTATIONS': '1'}, command,
                  'pinned image preparation', 'build', '--pull', 'api', *(() if args.gate_only else ('server',)))
            if args.gate_only:
                phase(checkout, env, command, 'gate FPM readiness', 'up', '--detach', '--no-build', '--wait',
                      '--wait-timeout', '120', 'api', logs=('api',))
                healthy(checkout, env, command, 'api')
        else:
            legacy = ('fight-wt-' + hashlib.sha256((str(safe) + '\0' + str(checkout)).encode()).hexdigest()[:12]
                      if isolated else 'project-symfony')
            require(legacy == project or legacy + '_account-database' not in native_ids(safe, 'volumes', legacy),
                    'Existing database uses project ' + legacy + '; reconcile its state before choosing a new project')
            start(checkout, project, env, command, model['services']['server'], container_inventory(safe),
                  project + '_account-database' in native_ids(safe, 'volumes', project))
        if args.task:
            require(not args.gate_only, 'Shared preview selection does not apply to gate-only preparation')
            from .ingress_client import ensure, preview
            provider, registered = ensure(safe, checkout, args.task)
            require(registered is not None, 'An explicit shared preview requires an enrolled supplier')
            if not args.build_only:
                preview(provider, safe, checkout)
        if args.logs:
            os.chdir(checkout)
            os.execvpe(command[0], [*command, 'logs', '--follow'], env)
    elif args.action == 'inspect':
        print(json.dumps({'checkout': str(checkout), 'project': project,
            'resources': {kind: native_ids(safe, kind, project) for kind in ('containers', 'networks', 'volumes')}}))
    else:
        os.chdir(checkout)
        os.execvpe(command[0], [*command, *argv[1:]], env)
    return 0


if __name__ == '__main__':
    try:
        sys.exit(main(Path.cwd().resolve()))
    except (Hold, OSError, ValueError, KeyError, subprocess.SubprocessError) as error:
        print('Runtime incomplete: ' + str(error), file=sys.stderr)
        sys.exit(1)
