<?php

declare(strict_types=1);

namespace SymfonyStarter\Runtime;

/** Consumes the supplier's exact selection; never discovers or creates a Compose project. */
final class ManagedStartup
{
    public static function run(string $path, string $phase, array $compose): int
    {
        $project = (string) getenv('PROJECT_SYMFONY_PROJECT');
        $outputRoot = (string) getenv('PROJECT_SYMFONY_OUTPUT');
        Native::require(getenv('PROJECT_SYMFONY_CHECKOUT') === $path
            && preg_match('/\A[a-z0-9][a-z0-9-]*\z/D', $project) === 1
            && $outputRoot !== '' && Native::canonical($outputRoot) === $outputRoot
            && is_dir($outputRoot) && array_slice($compose, 0, 2) === ['docker', 'compose'],
            'Use the Compose selection supplied by fight-project');
        $output = $outputRoot.'/symfony';
        Native::require(!Native::exists($path.'/var/local-runtime/project'),
            'This checkout has standalone runtime state; use its original tools before switching');
        foreach (['/runtime.env', '/dist', '/deps', '/vendor', '/var/cache/account-pack', '/var/cache/npm'] as $suffix) {
            Native::require(Native::canonical($output.$suffix) === $output.$suffix,
                'Symfony output must belong to the selected runtime');
        }
        $model = Native::query([...$compose, 'config', '--format=json'], $path);
        Native::require(($model['name'] ?? null) === $project, 'Mismatched supplier Compose project');
        $app = new ApplicationStartup($path, $project, $model['services']['server'], null, $output);
        if ($phase === 'managed-readiness') {
            // The edge directory is mounted, so Nginx can see an atomically replaced config on repeat up.
            Native::run([...$compose, 'exec', '-T', 'server', 'nginx', '-s', 'reload'], $path);
            $app->verifyEdge();
            $app->recordOrigin();
            echo 'Compose ready: '.$project.' at '.$app->origin." (browser trust is explicit)\n";

            return 0;
        }
        foreach ([['ps', '--all'], ['volume', 'ls']] as $inventory) {
            Native::require(Native::run(['docker', ...$inventory, '--filter', 'label=io.fight.checkout='.$path,
                '--quiet'], $path, capture: true) === '', 'Standalone runtime resources remain; use their original tools');
        }
        $database = $model['volumes']['database']['name'] ?? '';
        Native::require($database === $project.'_database' && empty($model['volumes']['database']['external']),
            'Symfony requires a private Compose database volume');
        $volumes = Native::lines(Native::run(['docker', 'volume', 'ls', '--format', '{{.Name}}'], $path, capture: true));
        Native::require(array_intersect([$project.'_account-database', $project.'_account-postgres'], $volumes) === [],
            'Previous MySQL or PostgreSQL storage remains; use a fresh checkout and retain the original volume');
        $archive = '/var/cache/account-pack/fight-react-0.1.0.tgz';
        $override = getenv('PROJECT_SYMFONY_ACCOUNT_PACK');
        $input = $override === false ? $path.$archive : $override;
        if ($override !== false || Native::exists($input) || !Native::exists($output.$archive)) {
            Native::require(Native::canonical($input) === $input && is_file($input), 'Place the retained UI archive at '.$path.$archive);
            $bytes = Native::read($input);
            Native::require(!is_link($output.$archive), 'Aliased Symfony runtime archive');
            if (!is_file($output.$archive) || Native::read($output.$archive) !== $bytes) {
                Native::writePrivate($output.$archive, $bytes);
            }
        }
        $app->configure(in_array($database, $volumes, true));
        foreach (['vendor', 'deps', 'dist', 'var/cache/npm'] as $directory) {
            Native::mkdir($output.'/'.$directory);
        }
        // Nginx's non-root workers need to traverse the public asset bind, not list or write it.
        Native::require(chmod($output.'/dist', 0711), 'Cannot make the public asset directory traversable');
        // Compose reads .env for interpolation; Symfony uses Dotenv only when the checkout has that file.
        $runtime = is_file($path.'/.env') ? '' : "APP_RUNTIME_OPTIONS='{\"disable_dotenv\":true}'\n";
        if (!is_file($output.'/runtime.env') || Native::read($output.'/runtime.env') !== $runtime) {
            Native::writePrivate($output.'/runtime.env', $runtime);
        }

        return 0;
    }
}
