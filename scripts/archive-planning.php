<?php

declare(strict_types=1);

use Fight\Runtime\Native;
use Fight\Tooling\PlanningCommand;
use SymfonyStarter\Tooling\PlanningPortfolio;

require_once getenv('FIGHT_PHP_TOOLING').'/bootstrap.php';
require_once __DIR__.'/PlanningPortfolio.php';

function archiveRequire(bool $condition, string $message): void
{
    if (!$condition) {
        throw new InvalidArgumentException($message);
    }
}

function archiveRecords(PlanningPortfolio $portfolio, string $kind, array $ids): array
{
    try {
        $records = $portfolio->records();
    } catch (RuntimeException $error) {
        throw new InvalidArgumentException($error->getMessage(), previous: $error);
    }
    $moves = [];
    $directory = $portfolio->planning.'/'.$kind;
    foreach ($ids as $id) {
        $record = $records[$id] ?? null;
        archiveRequire($record !== null && dirname($record['path']) === $directory, $id.' is not a live '.$kind.' record');
        $pending = [$record];
        while (($selected = array_pop($pending)) !== null) {
            archiveRequire(in_array($selected['status'], PlanningPortfolio::TERMINAL, true), $portfolio->relative($selected['path']).' is not terminal');
            array_push($pending, ...array_values(PlanningPortfolio::children($selected, $records)));
        }
        $moves[$record['path']] = $directory.'/archive/'.basename($record['path']);
    }
    return $moves;
}

function archiveWayfinder(string $directory, array $ids): array
{
    archiveRequire(count($ids) === 1, 'archive wayfinder accepts exactly one map name');
    $name = $ids[0];
    archiveRequire(basename($name) === $name && $name !== '.' && $name !== '..', 'Select a Wayfinder map filename');
    $filename = str_ends_with($name, '.md') ? $name : $name.'.md';
    $path = $directory.'/'.$filename;
    archiveRequire(is_file($path) && realpath($path) === $path, 'Unknown Wayfinder map: '.$name);
    $closed = static fn (string $text): bool => preg_match('/^\*\*Status:\*\*\s*(.+?)\s*$/m', $text, $status) === 1
        && strtolower(trim($status[1])) === 'closed';
    $text = PlanningPortfolio::read($path);
    archiveRequire($closed($text), $filename.' is not Closed');
    archiveRequire(preg_match('/^## Frontier\s*\n+None\./m', $text) === 1, $filename.' still has a Wayfinder frontier');
    preg_match_all('~\]\(tickets/(WF-[0-9]{3}[^)#/]+\.md)\)~', $text, $tickets);
    archiveRequire($tickets[1] !== [], $filename.' has no linked decision tickets');
    archiveRequire(preg_match('~\]\(\.\./(?:epics|specs|tickets|tasks)/~', $text) === 1, $filename.' lacks a linked implementation handoff');
    $moves = [$path => $directory.'/archive/maps/'.$filename];
    foreach ($tickets[1] as $ticket) {
        $source = $directory.'/tickets/'.$ticket;
        archiveRequire(is_file($source) && realpath($source) === $source && $closed(PlanningPortfolio::read($source)),
            $filename.' has unresolved decision tickets');
        $moves[$source] = $directory.'/tickets/archive/'.$ticket;
        $research = substr($ticket, 0, -3).'-research.md';
        $source = $directory.'/research/'.$research;
        if (Native::exists($source)) {
            $moves[$source] = $directory.'/research/archive/'.$research;
        }
    }
    return $moves;
}

/** Compute link repairs before the first move, from the checkout's own Markdown inventory. */
function archiveRepairs(string $root, array $moves): array
{
    [$exit, $owned] = Native::process(['git', 'ls-files', '-z', '--cached', '--others', '--exclude-standard'], $root, capture: true);
    Native::require($exit === 0, 'Cannot read checkout Markdown inventory');
    $documents = array_map(static fn (string $name): string => $root.'/'.$name, explode("\0", $owned));
    $repairs = [];
    foreach (array_unique([...$documents, ...array_keys($moves)]) as $source) {
        if (!str_ends_with($source, '.md') || !is_file($source) || realpath($source) !== $source || !Native::beneath($source, $root)) {
            continue;
        }
        $destination = $moves[$source] ?? $source;
        $text = PlanningPortfolio::read($source);
        $replace = static function (array $match) use ($source, $destination, $moves): string {
            $target = $match[2];
            [$file, $anchor] = array_pad(explode('#', $target, 2), 2, null);
            if ($file === '' || preg_match('~\A(?:/|https?:|mailto:)~', $file)) {
                return $match[0];
            }
            $oldTarget = Native::canonical(dirname($source).'/'.$file);
            $newTarget = $moves[$oldTarget] ?? $oldTarget;
            if ($source === $destination && $oldTarget === $newTarget) {
                return $match[0];
            }
            return $match[1].PlanningPortfolio::relativeLink($destination, $newTarget)
                .($anchor === null ? '' : '#'.$anchor).($match[3] ?? '');
        };
        $updated = preg_replace_callback('/(!?\[[^\]]*\]\()([^\s)]+)(\))/u', $replace, $text);
        $updated = preg_replace_callback('/^((?:review_evidence|verification|cutover_review):[ \t]*)(\S+)[ \t]*$/mu', $replace, $updated);
        if ($updated !== $text) {
            $repairs[$destination] = [$text, $updated];
        }
    }
    return $repairs;
}

function archive(PlanningPortfolio $portfolio, string $kind, array $ids, bool $apply): int
{
    archiveRequire(isset(PlanningPortfolio::LAYOUT[$kind]) || $kind === 'wayfinder', 'Select tasks, tickets, specs, epics or wayfinder');
    $moves = $kind === 'wayfinder' ? archiveWayfinder($portfolio->planning.'/wayfinder', $ids) : archiveRecords($portfolio, $kind, $ids);
    foreach ($moves as $source => $destination) {
        archiveRequire(is_file($source) && realpath($source) === $source && Native::beneath($source, $portfolio->planning)
            && Native::canonical($destination) === $destination && Native::beneath($destination, $portfolio->planning)
            && !is_link(dirname($destination)), 'Archive paths must remain inside owned planning directories');
        for ($parent = dirname($destination); $parent !== $portfolio->root; $parent = dirname($parent)) {
            archiveRequire(!is_link($parent), 'Archive destination has an aliased parent');
        }
        archiveRequire(!Native::exists($destination), 'an archive destination already exists');
    }
    try {
        $portfolio->validate(false);
    } catch (RuntimeException $error) {
        fwrite(STDERR, "Planning validation failed: ".$error->getMessage()."\n");
        throw new InvalidArgumentException('portfolio validation must pass before archiving', previous: $error);
    }
    $repairs = $apply ? archiveRepairs($portfolio->root, $moves) : [];
    return PlanningCommand::moves($portfolio->root, $moves, $apply, static fn (): int => 0,
        static function () use ($repairs, $portfolio): int {
            foreach ($repairs as $path => [$original, $updated]) {
                Native::require(realpath($path) === $path && PlanningPortfolio::read($path) === $original,
                    'Archive link source changed: '.$portfolio->relative($path));
                Native::require(@file_put_contents($path, $updated) === strlen($updated), 'Cannot repair archive link: '.$portfolio->relative($path));
            }
            return $portfolio->validate(true) ?: $portfolio->validate(false);
        });
}

$portfolio = new PlanningPortfolio(dirname(__DIR__));
exit(PlanningCommand::archive(
    array_slice($argv, 1),
    static fn (string $kind, array $ids, bool $apply): int => archive($portfolio, $kind, $ids, $apply),
    'Usage: ./bin/archive-planning {tasks|tickets|specs|epics|wayfinder} IDENTIFIER [...] [--apply]'
));
