<?php

declare(strict_types=1);

namespace SymfonyStarter\Tooling;

use Fight\Runtime\Native;
use Fight\Tooling\Provider;
use Fight\Tooling\VerificationSelection;
use RuntimeException;
use SymfonyStarter\Runtime\Native as HostProcess;

/** Symfony's comparison inputs and path policy; Agent OS owns the diff and selection. */
final class BuildSelection
{
    public static function hostedSubject(string $root): array
    {
        Native::require(getenv('GITHUB_ACTIONS') === 'true', '--ci is reserved for GitHub Build');
        $event = HostProcess::decode(Native::read((string) getenv('GITHUB_EVENT_PATH')));
        $push = getenv('GITHUB_EVENT_NAME') === 'push';
        $pr = $event['pull_request'] ?? [];
        Native::require($push ? ($event['ref'] ?? null) === getenv('GITHUB_REF')
            : getenv('GITHUB_EVENT_NAME') === 'pull_request'
                && getenv('GITHUB_REF') === 'refs/pull/'.($event['number'] ?? '').'/merge'
                && ($pr['base']['ref'] ?? null) === getenv('GITHUB_BASE_REF'), 'Unverified GitHub Build event');
        $head = $push ? ($event['after'] ?? null) : ($pr['head']['sha'] ?? null);
        $base = $push ? ($event['before'] ?? null) : ($pr['base']['sha'] ?? null);
        Native::require(self::oid($head) && (!$push || $head === getenv('GITHUB_SHA'))
            && HostProcess::run(['git', '--no-replace-objects', 'rev-parse', '--verify', 'HEAD'], $root, capture: true) === $head,
            'Checkout does not match the literal GitHub Build subject');

        return ['head' => $head, 'base' => self::oid($base) ? $base : null, 'push' => $push];
    }

    private static function oid(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{40}\z/', $value) === 1;
    }

    public static function report(?array $hosted): array
    {
        try {
            Provider::require(1, ['verification-selection']);
        } catch (RuntimeException $error) {
            return ['planning_only' => false, 'fallback' => $error->getMessage().'. Shared build selection is unavailable for this pair. '
                .'Select a verified Agent OS pair with API 1 verification-selection and retry; see docs/engineering/LOCAL_TOOLING.md.'];
        }
        if ($hosted !== null && $hosted['base'] === null) {
            return ['planning_only' => false, 'fallback' => 'The GitHub event has no verified comparison base.'];
        }
        $report = VerificationSelection::report(
            $hosted['base'] ?? 'refs/remotes/origin/develop',
            $hosted['head'] ?? null,
            ['planning', 'application'],
            static fn (string $path): array => [self::planningPath($path) ? 'planning' : 'application'],
            self::planningPath(...),
            $hosted === null ? self::ignoredInputs(...) : null,
        );
        if (($hosted['push'] ?? false) && $report['comparison_base'] !== $hosted['base']) {
            $report['planning_only'] = false;
            $report['fallback'] ??= 'The previous push tip is not the comparison base.';
        }

        return $report;
    }

    private static function planningPath(string $path): bool
    {
        if (in_array($path, ['planning/ROADMAP.md', 'planning/tickets/BOARD.md'], true)) {
            return true;
        }
        foreach (PlanningPortfolio::LAYOUT as $directory => $suffix) {
            if (preg_match('~\Aplanning/'.$directory.'/(?:archive/)?(?:README|[0-9]{5}-'.$suffix.')\.md\z~', $path) === 1) {
                return true;
            }
        }

        return false;
    }

    private static function ignoredInputs(): array
    {
        // Ignore only known generated state and editor debris, not hidden source or configuration.
        $paths = VerificationSelection::records(VerificationSelection::git([
            'ls-files', '-z', '--others', '--ignored', '--exclude-standard', '--', '.',
            ':(exclude).runs/**', ':(exclude)var/**', ':(exclude)vendor/**', ':(exclude)client/node_modules/**',
            ':(exclude)public/dist/**', ':(exclude)public/bundles/**', ':(exclude)coverage/**',
            ':(exclude)config/reference.php', ':(exclude).phpunit.cache/**', ':(exclude)graphify-out/**',
            ':(exclude).idea/**', ':(exclude).vscode/**', ':(exclude).zed/**', ':(exclude,glob)**/.DS_Store',
        ]));
        if ($paths === null || array_filter($paths, self::planningPath(...)) !== []) {
            // The shared whitespace check cannot cover an ignored planning file.
            throw new RuntimeException('Cannot verify ignored planning inputs.');
        }

        return $paths;
    }
}
