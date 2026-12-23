<?php

declare(strict_types=1);

namespace SymfonyStarter\Runtime;

use Fight\Tooling\MountGuard;
use RuntimeException;

final readonly class Docker
{
    private const KINDS = ['containers', 'networks', 'volumes'];
    private const OWNER = 'io.fight.checkout';
    private const PROJECT = 'com.docker.compose.project';

    public function __construct(private Checkout $checkout, private string $root, private array $config)
    {
    }

    public function ids(string $kind, ?string $project = null): array
    {
        $args = match ($kind) {
            'containers' => ['ps', '-aq'],
            'networks' => ['network', 'ls', '-q'],
            'volumes' => ['volume', 'ls', '-q'],
        };

        return Native::lines(Native::run(['docker', ...$args, '--filter', 'label='.self::PROJECT.'='.($project ?? $this->checkout->project)], $this->checkout->main, capture: true));
    }

    public function accountDatabaseExists(string $project): bool
    {
        return $this->existingVolumes([Checkout::resourceName($project, 'account-database')]) !== [];
    }

    private function existingVolumes(array $names): array
    {
        if ($names === []) {
            return [];
        }
        // Project labels alone cannot establish absence of an exact native volume name.
        $present = Native::lines(Native::run(['docker', 'volume', 'ls', '--format', '{{.Name}}'],
            $this->checkout->main, capture: true));

        return array_intersect($names, $present);
    }

    public function requireVolumesAbsent(array $names): void
    {
        $present = $this->existingVolumes($names);
        Native::require($present === [], 'Persistent project storage remains; retain it and ask the runtime owner: '.implode(', ', $present));
    }

    public function inventory(): array
    {
        // Retry only when a fresh list proves an unrelated transient job raced inspection.
        $list = fn (): array => Native::lines(Native::run(['docker', 'ps', '-aq'], $this->checkout->main, capture: true));
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $ids = $list();
            try {
                return $ids === [] ? [] : Native::query(['docker', 'inspect', ...$ids], $this->checkout->main);
            } catch (RuntimeException) {
                Native::require($ids !== $list(), 'Docker container inventory unavailable');
            }
        }
        throw new RuntimeException('Docker container inventory changed repeatedly; retry after concurrent jobs finish');
    }

    public function guard(array $volumeNames = [], array $networkNames = []): array
    {
        $containers = $this->inventory();
        $owned = [];
        foreach ($containers as $container) {
            $labels = $container['Config']['Labels'] ?? [];
            Native::require(($labels['com.docker.compose.project.working_dir'] ?? null) !== $this->checkout->path
                || ($labels[self::OWNER] ?? null) === $this->checkout->path,
                'Checkout has a Compose runtime outside standalone ownership; use its original executor');
            if (($labels[self::PROJECT] ?? null) !== $this->checkout->project) {
                continue;
            }
            Native::require(($labels[self::OWNER] ?? null) === $this->checkout->path, 'Unknown/foreign project container; retain it');
            $sources = ['/app' => $this->checkout->path, '/app/public' => $this->checkout->path.'/public'];
            foreach ($container['Mounts'] as $mount) {
                $expected = $sources[$mount['Destination']] ?? null;
                Native::require($mount['Type'] !== 'bind' || $expected === null || Native::canonical($mount['Source']) === $expected,
                    'Project container mounts another checkout');
            }
            $owned[$container['Id']] = true;
        }
        $qualifiedNetworks = [];
        foreach (['volumes', 'networks'] as $kind) {
            $ids = $this->ids($kind);
            if ($kind === 'volumes') {
                $unqualified = array_diff([...$volumeNames, Checkout::resourceName($this->checkout->project, 'account-database')], $ids);
                $foreign = $this->existingVolumes($unqualified);
                Native::require($foreign === [], 'Unknown/foreign project volume; retain it: '.implode(', ', $foreign));
            }
            foreach ($ids as $id) {
                $value = Native::query(['docker', substr($kind, 0, -1), 'inspect', $id], $this->checkout->main)[0];
                Native::require(($value['Labels'][self::OWNER] ?? null) === $this->checkout->path,
                    'Unknown/foreign project '.$kind.'; retain it');
                if ($kind === 'networks') {
                    $qualifiedNetworks[$value['Id']] = true;
                }
                foreach ($containers as $container) {
                    if (isset($owned[$container['Id']])) {
                        continue;
                    }
                    if ($kind === 'volumes') {
                        Native::require(!in_array($value['Name'], array_column($container['Mounts'], 'Name'), true),
                            'Volume has a foreign/stopped consumer');
                    } else {
                        Native::require(!in_array($value['Id'], array_column($container['NetworkSettings']['Networks'] ?? [], 'NetworkID'), true),
                            'Network has a foreign/stopped consumer');
                    }
                }
            }
        }

        if ($networkNames !== []) {
            $this->guardNetworkNames($networkNames, $qualifiedNetworks);
        }

        return $containers;
    }

    private function guardNetworkNames(array $networkNames, array $qualifiedNetworks): void
    {
        // A label-filtered list misses exact-name networks Compose may attach to.
        $rows = Native::run(['docker', 'network', 'ls', '--no-trunc', '--format', '{{.ID}} {{.Name}}'],
            $this->checkout->main, capture: true);
        $matches = [];
        foreach (Native::lines($rows) as $row) {
            [$id, $name] = explode(' ', $row, 2);
            if (in_array($name, $networkNames, true)) {
                $matches[$name][] = $id;
            }
        }
        foreach ($matches as $name => $ids) {
            Native::require(count($ids) === 1, 'Ambiguous project network name; retain all matches: '.$name);
            Native::require(isset($qualifiedNetworks[$ids[0]]), 'Unknown/foreign project network; retain it: '.$name);
        }
    }

    private function images(?string $project = null): array
    {
        $tags = [];
        $main = $this->checkout->main;
        foreach (Native::lines(Native::run(['docker', 'image', 'ls', '--format', '{{.Repository}}:{{.Tag}}'], $main, capture: true)) as $tag) {
            if (preg_match('/\A(.+)-([^-]+):latest\z/D', $tag, $parts) === 1 && in_array($parts[2], $this->config['images'] ?? [], true)
                && ($project === null || $parts[1] === $project)) {
                $tags[$tag] = $parts[1];
            }
        }
        if ($tags === []) {
            return [];
        }
        $images = Native::query(['docker', 'image', 'inspect', ...array_keys($tags)], $main);
        Native::require(count($images) === count($tags), 'Docker image tags changed during inspection; retain them');
        $result = [];
        foreach (array_keys($tags) as $index => $tag) {
            $image = $images[$index];
            Native::require(in_array($tag, $image['RepoTags'] ?? [], true), 'Docker image tags changed during inspection; retain them');
            $result[$tag] = [$tags[$tag], $image];
        }

        return $result;
    }

    private function imageOwners(array $image, string $project, array $containers): array
    {
        $labels = $image['Config']['Labels'] ?? [];
        if (($labels[self::PROJECT] ?? null) !== $project) {
            return [];
        }
        if (!empty($labels[self::OWNER])) {
            return [$labels[self::OWNER]];
        }
        // Legacy builds can only be traced while an exact same-project consumer remains.
        $owners = [];
        foreach ($containers as $container) {
            $labels = $container['Config']['Labels'] ?? [];
            if ($container['Image'] !== $image['Id'] || ($labels[self::PROJECT] ?? null) !== $project) {
                continue;
            }
            if (!empty($labels[self::OWNER])) {
                $owners[$labels[self::OWNER]] = true;
                continue;
            }
            foreach ($container['Mounts'] as $mount) {
                $destination = $mount['Destination'];
                if ($mount['Type'] === 'bind' && in_array($destination, ['/app', '/app/public'], true)) {
                    $source = Native::canonical($mount['Source']);
                    $owners[$destination === '/app' ? $source : dirname($source)] = true;
                }
            }
        }

        return array_keys($owners);
    }

    public function ownedImages(array $containers, bool $requireLabels = false): array
    {
        $images = $this->images($this->checkout->project);
        foreach ($images as $tag => [$project, $image]) {
            Native::require($this->imageOwners($image, $project, $containers) === [$this->checkout->path],
                'Unknown/foreign project image; retain it: '.$tag);
            if ($requireLabels && empty($image['Config']['Labels'][self::OWNER])) {
                $upgrade = implode(' ', array_map('escapeshellarg', [$this->root.'/bin/up', '--worktree', $this->checkout->path, '--build-only']));
                throw new RuntimeException('Legacy project image needs its existing container for ownership: '.$tag.
                    '. Before removing or replacing containers, run: COMPOSE_PROJECT_NAME='.$project.' '.$upgrade);
            }
        }

        return $images;
    }

    public function requireNewIngressProject(array $volumeKeys): void
    {
        $checkout = $this->checkout;
        $old = Checkout::identity($checkout->path);
        $hint = 'Existing runtime or state for '.$checkout->path.'; the runtime owner must reconcile it before enrolled startup (no migration)';
        Native::require(!Native::exists($checkout->main.'/var/worktrees/'.$old)
            && !Native::exists($checkout->state())
            && !Native::exists($checkout->path.'/var/local-runtime/project'), $hint);
        $this->requireVolumesAbsent([...Checkout::volumeNames($old, $volumeKeys), ...Checkout::volumeNames($checkout->project, $volumeKeys)]);
        $this->requireNoAlternateLocators();
        foreach (self::KINDS as $kind) {
            Native::require($this->ids($kind, $old) === [] && $this->ids($kind) === [], $hint);
        }
        foreach ([['ps', '-a'], ['network', 'ls'], ['volume', 'ls']] as $resource) {
            Native::require(Native::run(['docker', ...$resource, '-q', '--filter', 'label='.self::OWNER.'='.$checkout->path],
                $checkout->main, capture: true) === '', $hint);
        }
        // Build-only preparation can leave tags without a container or checkout-local project marker.
        foreach ($this->images() as [$project, $image]) {
            Native::require(!in_array($project, [$old, $checkout->project], true)
                && ($image['Config']['Labels'][self::OWNER] ?? null) !== $checkout->path, $hint);
        }
    }

    /** Returns the verified HTTP backend address on this checkout's private bridge, never shared DNS. */
    public function ingressBackend(): string
    {
        $network = $this->checkout->project.'_app-network';
        $items = $this->guard();
        $servers = array_values(array_filter($items, fn (array $container): bool =>
            ($container['Config']['Labels'][self::PROJECT] ?? null) === $this->checkout->project
            && ($container['Config']['Labels']['com.docker.compose.service'] ?? null) === 'server'));
        Native::require(count($servers) === 1, 'Expected exactly one checkout-owned HTTP backend');
        [$server] = $servers;
        $networks = $server['NetworkSettings']['Networks'];
        $ip = $networks[$network]['IPAddress'] ?? '';
        [$bridge] = Native::query(['docker', 'network', 'inspect', $network], $this->checkout->main);
        Native::require($server['State']['Running'] && ($server['Config']['Labels']['com.docker.compose.project.working_dir'] ?? null) === $this->checkout->path
            && array_keys($networks) === [$network] && $bridge['Driver'] === 'bridge' && $bridge['Scope'] === 'local'
            && ($bridge['Labels'][self::OWNER] ?? null) === $this->checkout->path
            && ($bridge['Labels'][self::PROJECT] ?? null) === $this->checkout->project
            && ($networks[$network]['NetworkID'] ?? null) === $bridge['Id']
            && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            && !array_filter($server['NetworkSettings']['Ports'] ?? []),
            'Checkout HTTP backend is not running exclusively on the owned private bridge with no published ports');

        return $ip;
    }

    /** The running service is eligible only with its original app bind and matching owned API image. */
    public function portablePhpContainer(): ?string
    {
        $checkout = $this->checkout;
        $containers = $this->guard();
        $matches = array_values(array_filter($containers, static function (array $container) use ($checkout): bool {
            $labels = $container['Config']['Labels'];
            return ($labels[self::PROJECT] ?? null) === $checkout->project
                && ($labels['com.docker.compose.service'] ?? null) === 'api'
                && ($labels['com.docker.compose.oneoff'] ?? null) === 'False'
                && $container['State']['Running'] && !$container['State']['Restarting'];
        }));
        if ($matches === []) {
            return null;
        }
        Native::require(count($matches) === 1, 'Ambiguous running API service; select its exact checkout');
        $api = $matches[0];
        $mount = array_column($api['Mounts'], null, 'Destination')['/app'] ?? [];
        $images = $this->ownedImages($containers, requireLabels: true);
        Native::require(($mount['Type'] ?? null) === 'bind' && Native::canonical($mount['Source']) === $checkout->path
            && ($images[$checkout->project.'-api:latest'][1]['Id'] ?? null) === $api['Image'],
            'Running API service does not have the exact checkout bind and owned image');

        return $api['Id'];
    }

    public function resources(): array
    {
        $resources = [];
        foreach (self::KINDS as $kind) {
            $resources[$kind] = $this->ids($kind);
        }

        return $resources;
    }

    public function retirementIdentity(bool $discard, array $volumeNames): array
    {
        $main = $this->checkout->main;
        $socket = MountGuard::socket($main);
        $daemon = Native::run(['docker', 'info', '--format', '{{.ID}}'], $main, capture: true);
        Native::require($daemon !== '', 'Docker daemon identity unavailable');
        $containers = $this->guard($volumeNames);
        $resources = [];
        foreach ($containers as $container) {
            if (($container['Config']['Labels'][self::PROJECT] ?? null) === $this->checkout->project) {
                $resources['container:'.$container['Id']] = hash('sha256', Native::json([
                    $container['State']['StartedAt'], $container['Image'], $container['Mounts'],
                ]));
            }
        }
        foreach ($this->ownedImages($containers, requireLabels: true) as $tag => [, $image]) {
            $resources['image:'.$tag] = $image['Id'];
        }
        foreach (['network', 'volume'] as $kind) {
            foreach ($this->ids($kind.'s') as $id) {
                $value = Native::query(['docker', $kind, 'inspect', $id], $main)[0];
                if ($discard && $kind === 'volume') {
                    Native::require(in_array($id, $volumeNames, true) && ($value['Driver'] ?? null) === 'local'
                        && ($value['Scope'] ?? null) === 'local' && array_key_exists('Options', $value)
                        && in_array($value['Options'], [null, []], true), 'Unknown or durable QA storage retained: '.$id);
                }
                unset($value['Containers']); // Endpoint membership changes during normal retirement.
                $resources[$kind.':'.$id] = hash('sha256', Native::json($value));
            }
        }
        ksort($resources);

        return ['socket' => $socket, 'daemon' => $daemon, 'resources' => $resources];
    }

    public function requireOriginalRuntime(array $intent, bool $discard, array $volumeNames): void
    {
        $current = $this->retirementIdentity($discard, $volumeNames);
        Native::require($current['socket'] === $intent['socket'] && $current['daemon'] === $intent['daemon']
            && array_diff_assoc($current['resources'], $intent['resources']) === [],
            'Docker endpoint or selected resources changed; original teardown intent cannot authorize them');
    }

    public function down(bool $discard, ?array $intent = null, array $volumeNames = []): void
    {
        $checkout = $this->checkout;
        $main = $checkout->main;
        $state = $checkout->state();
        $locator = $checkout->locator();
        $containers = $this->guard($volumeNames);
        Native::require(!$discard || $checkout->isolated(), 'Main volumes are not disposable through worktree retirement');
        $this->ownedImages($containers, requireLabels: true);
        $recheck = function () use ($intent, $discard, $volumeNames): void {
            if ($intent === null) {
                $this->guard($volumeNames);
            } else {
                $this->requireOriginalRuntime($intent, $discard, $volumeNames);
            }
        };
        $recheck();
        if (!empty($this->config['legacy_down'])) {
            Native::require($intent === null, 'Retirement recovery cannot replay a legacy down hook');
            Native::run([...$this->config['legacy_down'], $checkout->path], $this->root);
        }
        if ($discard) {
            echo 'Explicit retirement: deleting named volumes for '.$checkout->project.' at '.$checkout->path."\n";
        }
        if (!array_filter($this->resources()) && $this->images($checkout->project) === []) {
            echo 'No runtime resources for project '.$checkout->project."; shared images and caches retained\n";
            return;
        }
        if ($intent === null) {
            Native::run(['docker', 'compose', '--project-directory', $main, '--project-name', $checkout->project,
                '--env-file', '/dev/null', '--file', '-', 'down', '--remove-orphans'], $main, Checkout::environment(),
                input: Native::json(['services' => (object) [], 'name' => $checkout->project])."\n");
        }
        // Finish uses exact admitted IDs, including stopped and non-Compose jobs, with no config writes.
        foreach ($this->ids('containers') as $id) {
            $recheck();
            Native::run(['docker', 'container', 'stop', $id], $main);
            $recheck();
            if (in_array($id, $this->ids('containers'), true)) {
                Native::run(['docker', 'container', 'rm', $id], $main);
            }
        }
        foreach ($discard ? ['networks', 'volumes'] : ['networks'] as $kind) {
            foreach ($this->ids($kind) as $resource) {
                $recheck();
                Native::run(['docker', substr($kind, 0, -1), 'rm', $resource], $main);
            }
        }
        foreach ($this->resources() as $kind => $ids) {
            Native::require(($kind === 'volumes' && !$discard) || $ids === [], 'Remaining project resources: '.$kind);
        }
        if ($discard) {
            foreach ($this->ownedImages([]) as $tag => [, $image]) {
                $recheck();
                $current = Native::query(['docker', 'image', 'inspect', $tag], $main)[0];
                Native::require($current['Id'] === $image['Id'], 'Docker image tag changed; retain it: '.$tag);
                Native::run(['docker', 'image', 'rm', $tag], $main);
            }
            Native::require($this->images($checkout->project) === [], 'Remaining task image tags');
            if ($intent === null && !$checkout->enrolled && $checkout->project !== Checkout::identity($checkout->path) && is_file($locator)) {
                $generated = [$state.'/down.json', $state.'/override.yaml', $locator];
                $entries = new \FilesystemIterator($state, \FilesystemIterator::SKIP_DOTS);
                foreach ($entries as $file) {
                    Native::require(in_array($file->getPathname(), $generated, true) && $file->isFile() && !$file->isLink(),
                        'Unexpected alternate runtime configuration; inspect and retain '.$state);
                }
                foreach ($generated as $file) {
                    Native::require(!Native::exists($file) || unlink($file), 'Cannot remove generated runtime configuration');
                }
                Native::require(rmdir($state), 'Cannot remove generated runtime directory');
            }
        }
        echo ($discard ? 'Runtime retired' : 'Runtime stopped; named volumes, keys and local images retained').
            "; shared images and build caches retained\n";
    }

    public function requireProjectAbsent(string $project, array $volumeNames): void
    {
        $this->requireVolumesAbsent($volumeNames);
        foreach (self::KINDS as $kind) {
            Native::require($this->ids($kind, $project) === [], 'Unlocated or alternate project '.$project.' has '.$kind.'; retain them');
        }
        Native::require($this->images($project) === [], 'Unlocated or alternate project '.$project.' has image tags; retain them');
    }

    public function requireNoAlternateLocators(): void
    {
        $checkout = $this->checkout;
        // A misplaced alternate locator can hold retirement, but cannot authorize it.
        foreach ([...Checkout::runtimeRegistries($checkout->main), Checkout::legacyCacheRoot($checkout->main)] as $registry) {
            Checkout::canonicalDirectory($registry);
            if (!is_dir($registry)) {
                continue;
            }
            foreach (new \FilesystemIterator($registry, \FilesystemIterator::SKIP_DOTS) as $entry) {
                if ($entry->getFilename() === $checkout->project) {
                    continue;
                }
                $state = $entry->getPathname();
                $locator = $state.'/locator.json';
                Native::require(!is_link($state) && !is_link($locator), 'Runtime locator alias refused: '.$state);
                if (!Native::exists($locator)) {
                    continue;
                }
                Checkout::canonicalDirectory($state);
                $record = Checkout::readLocator($checkout->main, $state, $entry->getFilename());
                Native::require($record !== null, 'Runtime locator disappeared: '.$locator);
                Native::require($record['path'] !== $checkout->path,
                    'Alternate runtime project '.$entry->getFilename().' still belongs to this checkout; explicitly retire it before finish');
            }
        }
    }

    public function requireRetired(array $volumeNames = []): void
    {
        $checkout = $this->checkout;
        $this->requireNoAlternateLocators();
        $this->requireVolumesAbsent($volumeNames);
        $resources = $this->resources();
        Native::require($resources['containers'] === [] && $resources['networks'] === [],
            'Runtime resources remain; inspect and explicitly retire the named worktree before finish');
        Native::require($resources['volumes'] === [] && !$this->accountDatabaseExists($checkout->project),
            'Runtime storage remains; inspect and explicitly retire the named worktree before finish');
        $projects = [$checkout->project, Checkout::identity($checkout->path), Checkout::fightProject($checkout->main, $checkout->path)];
        $matchesLabels = static function (array $labels) use ($checkout, $projects): bool {
            if (in_array($labels[self::PROJECT] ?? null, $projects, true)) {
                return true;
            }
            foreach ([self::OWNER, 'com.docker.compose.project.working_dir'] as $key) {
                $path = $labels[$key] ?? '';
                if (str_starts_with($path, '/') && ($path === $checkout->path || realpath($path) === $checkout->path)) {
                    return true;
                }
            }

            return false;
        };
        $usedByCheckout = [];
        $sourceBinds = ['/app' => $checkout->path, '/app/public' => $checkout->path.'/public'];
        clearstatcache(true);
        foreach ($this->inventory() as $container) {
            if ($matchesLabels($container['Config']['Labels'] ?? [])) {
                $usedByCheckout[$container['Image']] = true;
            }
            foreach ($container['Mounts'] as $mount) {
                $source = $sourceBinds[$mount['Destination']] ?? null;
                if ($mount['Type'] === 'bind' && $source !== null
                    && ($mount['Source'] === $source || realpath($mount['Source']) === $source)) {
                    $usedByCheckout[$container['Image']] = true;
                }
            }
        }
        // A possible checkout link holds source; none of these signals authorizes deletion.
        foreach ($this->images() as $tag => [$name, $image]) {
            Native::require(!in_array($name, $projects, true) && !$matchesLabels($image['Config']['Labels'] ?? [])
                && !isset($usedByCheckout[$image['Id']]),
                'Checkout or alternate runtime image remains; explicitly retire its project before finish: '.$tag);
        }
        foreach ([['ps', '-a'], ['network', 'ls'], ['volume', 'ls']] as $resource) {
            $remaining = Native::run(['docker', ...$resource, '-q', '--filter', 'label='.self::OWNER.'='.$checkout->path], $checkout->main, capture: true);
            Native::require($remaining === '', 'Checkout-owned Docker '.implode(' ', $resource).' resources remain; inspect and explicitly retire their project before finish');
        }
    }
}
