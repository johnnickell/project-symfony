<?php

declare(strict_types=1);

namespace SymfonyStarter\Tooling;

use FilesystemIterator;
use Fight\Runtime\Native;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SymfonyStarter\Runtime\Native as HostProcess;

require_once __DIR__.'/Runtime/Native.php';

/** Symfony's tracked planning schema, lifecycle and generated views. */
final class PlanningPortfolio
{
    public const LAYOUT = ['epics' => 'EPIC', 'specs' => 'PRD', 'tickets' => 'TICKET', 'tasks' => 'TASK'];
    public const TERMINAL = ['done', 'wontfix'];
    private const STATUSES = ['needs-triage', 'needs-info', 'ready-for-agent', 'ready-for-human',
        'in-progress', ...self::TERMINAL];
    public readonly string $planning;

    public function __construct(public readonly string $root)
    {
        $this->planning = $root.'/planning';
    }

    public static function markdown(string $directory): array
    {
        $files = [];
        if (is_dir($directory)) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
                $directory, FilesystemIterator::SKIP_DOTS
            )) as $file) {
                if ($file->getExtension() === 'md') {
                    $files[] = $file->getPathname();
                }
            }
        }
        sort($files, SORT_STRING);
        return $files;
    }

    public static function read(string $path): string
    {
        return str_replace(["\r\n", "\r"], "\n", Native::read($path));
    }

    public function relative(string $path): string
    {
        return substr($path, strlen($this->root) + 1);
    }

    public static function relativeLink(string $source, string $target): string
    {
        $from = explode('/', dirname($source));
        $to = explode('/', $target);
        while ($from !== [] && $to !== [] && $from[0] === $to[0]) {
            array_shift($from);
            array_shift($to);
        }
        return implode('/', [...array_fill(0, count($from), '..'), ...$to]) ?: '.';
    }

    private function fields(string $path): array
    {
        Native::require(preg_match('/\A---\n(.*?)\n---\n/s', self::read($path), $match) === 1,
            $this->relative($path).': missing frontmatter');
        $fields = [];
        foreach (explode("\n", $match[1]) as $line) {
            Native::require(preg_match('/\A([a-z_]+):(.*)\z/', $line, $parts) === 1 && !isset($fields[$parts[1]]),
                $this->relative($path).': invalid or duplicate field: '.$line);
            $fields[$parts[1]] = trim($parts[2]);
        }
        return $fields;
    }

    public function records(): array
    {
        $records = $numbers = [];
        foreach (self::LAYOUT as $directory => $suffix) {
            $base = $this->planning.'/'.$directory;
            foreach (self::markdown($base) as $path) {
                $filename = basename($path);
                if (str_starts_with($filename, '_') || $filename === 'README.md' || $path === $base.'/BOARD.md' && $directory === 'tickets') {
                    continue;
                }
                Native::require(realpath($path) === $path, 'Planning record must remain inside owned planning directories: '.$path);
                Native::require(in_array(dirname($path), [$base, $base.'/archive'], true),
                    'Unsupported record directory: '.$this->relative($path));
                $data = $this->fields($path);
                $id = $data['id'] ?? '';
                $prefix = $directory === 'tickets' ? '(?:T|TICKET)' : $suffix;
                Native::require(preg_match('/\A'.$prefix.'-([0-9]{5})\z/', $id, $match) === 1,
                    $this->relative($path).': invalid id '.$id);
                $number = $match[1];
                Native::require($filename === $number.'-'.$suffix.'.md', $id.': filename does not match identity');
                Native::require(!isset($records[$id]) && !isset($numbers[$directory][$number]), 'Duplicate identity or reused number: '.$id);
                $numbers[$directory][$number] = true;
                Native::require(($data['title'] ?? '') !== '' && in_array($data['status'] ?? '', self::STATUSES, true),
                    $id.': missing title or invalid status');
                $kind = match ($directory) {
                    'epics' => 'epic', 'specs' => 'prd', 'tasks' => 'task', default => 'requirement',
                };
                if ($directory === 'tickets' && str_starts_with($id, 'T-')) {
                    Native::require((int) $number >= 1 && (int) $number <= 12, $id.': new requirements must use TICKET-NNNNN');
                    if ((int) $number <= 7) {
                        $kind = 'legacy';
                    }
                }
                $parent = '';
                foreach (['ticket', 'prd', 'epic'] as $key) {
                    if (($data[$key] ?? '') !== '') {
                        $parent = $data[$key];
                        break;
                    }
                }
                $blockers = array_values(array_filter(array_map('trim', explode(',', $data['blocked_by'] ?? '')),
                    static fn (string $value): bool => $value !== ''));
                $archived = dirname($path) === $base.'/archive';
                $status = $data['status'];
                $records[$id] = compact('id', 'path', 'kind', 'data', 'parent', 'blockers', 'archived', 'status');
            }
        }
        $this->validateRecords($records);
        return $records;
    }

    public static function children(array $record, array $records): array
    {
        return array_filter($records, static fn (array $child): bool => $child['parent'] === $record['id']);
    }

    private function evidence(string $source, string $reference): void
    {
        if ($reference === '' || preg_match('~\Ahttps://\S+\z~u', $reference) === 1) {
            return;
        }
        [$destination, $anchor] = array_pad(explode('#', $reference, 2), 2, '');
        $path = str_starts_with($destination, '/') ? $destination : dirname($source).'/'.$destination;
        $resolved = realpath($path);
        Native::require(str_ends_with($destination, '.md') && $resolved !== false && is_file($resolved)
            && Native::beneath($resolved, $this->root),
            $this->relative($source).': evidence must reference an existing Markdown file or HTTPS URL');
        if ($anchor !== '') {
            preg_match_all('/^#{1,6}\s+(.+)$/mu', self::read($resolved), $headings);
            foreach ($headings[1] as $heading) {
                $label = str_replace(' ', '-', preg_replace('/[^\w -]/u', '', mb_strtolower($heading, 'UTF-8')));
                if ($label === $anchor) {
                    return;
                }
            }
            throw new \RuntimeException($this->relative($source).': unknown evidence anchor '.$reference);
        }
    }

    private function validateRecords(array $records): void
    {
        $parents = ['epic' => null, 'prd' => ['epic', 'epic'], 'legacy' => ['prd', 'prd'],
            'requirement' => ['epic', 'epic'], 'task' => ['ticket', 'requirement']];
        foreach ($records as $id => $record) {
            ['kind' => $kind, 'data' => $data, 'status' => $status, 'blockers' => $blockers] = $record;
            $parentKeys = array_values(array_filter(['epic', 'prd', 'ticket'], static fn (string $key): bool => ($data[$key] ?? '') !== ''));
            $optional = $kind === 'prd' || ($kind === 'task' && in_array($data['kind'] ?? '', ['bug', 'chore'], true));
            if ($parents[$kind] === null) {
                Native::require($parentKeys === [], $id.': epic cannot have a parent');
            } elseif ($parentKeys !== [] || !$optional) {
                [$field, $expected] = $parents[$kind];
                Native::require($parentKeys === [$field] && ($records[$data[$field]]['kind'] ?? null) === $expected,
                    $id.': requires a '.$expected.' parent in '.$field);
            }
            if ($kind === 'epic') {
                Native::require(($data['target'] ?? '') !== '', $id.': missing target');
            }
            if (in_array($kind, ['epic', 'requirement'], true)) {
                Native::require(in_array($data['approved'] ?? 'no', ['yes', 'no'], true), $id.': approved must be yes or no');
            }
            $terminal = in_array($status, self::TERMINAL, true);
            Native::require(!$record['archived'] || $terminal, $id.': archived record is not terminal');
            if ($terminal) {
                foreach (self::children($record, $records) as $child) {
                    Native::require(in_array($child['status'], self::TERMINAL, true), $id.': terminal parent still has unfinished children');
                }
            }
            Native::require(count($blockers) === count(array_unique($blockers)), $id.': duplicate blockers');
            foreach ($blockers as $blocker) {
                Native::require(in_array($kind, ['task', 'requirement', 'legacy'], true) && ($records[$blocker]['kind'] ?? null) === $kind,
                    $id.': invalid '.$kind.' blocker '.$blocker);
            }
            if ($kind !== 'task') {
                continue;
            }
            foreach (['ticket', 'kind', 'order', 'blocked_by', 'pr', 'authorized', 'review', 'review_evidence', 'verification'] as $field) {
                Native::require(isset($data[$field]), $id.': missing '.$field);
            }
            Native::require(in_array($data['kind'], ['feature', 'bug', 'chore'], true), $id.': invalid TASK kind');
            Native::require($data['order'] === '' || preg_match('/\A[1-9][0-9]*\z/', $data['order']) === 1,
                $id.': order must be blank or a positive integer');
            Native::require($data['pr'] === '' || preg_match('~\Ahttps://\S+/pull/[1-9][0-9]*\z~u', $data['pr']) === 1,
                $id.': pr must be blank or a full pull-request URL');
            Native::require(in_array($data['authorized'], ['yes', 'no'], true) && in_array($data['review'], ['pending', 'revise', 'accepted'], true),
                $id.': invalid authorization or review state');
            $this->evidence($record['path'], $data['review_evidence']);
            $this->evidence($record['path'], $data['verification']);
            Native::require($data['review'] !== 'accepted' || $data['review_evidence'] !== '', $id.': accepted review requires evidence');
            Native::require($status !== 'done' || ($data['review'] === 'accepted' && $data['verification'] !== ''),
                $id.': done requires independent acceptance and verification evidence');
            Native::require($status !== 'in-progress' || $data['authorized'] === 'yes', $id.': execution requires recorded authorization');
        }
        $visiting = $visited = [];
        $visit = static function (string $id) use (&$visit, &$visiting, &$visited, $records): void {
            Native::require(!isset($visiting[$id]), 'Dependency cycle at '.$id);
            if (isset($visited[$id])) {
                return;
            }
            $visiting[$id] = true;
            foreach ($records[$id]['blockers'] as $blocker) {
                $visit($blocker);
            }
            unset($visiting[$id]);
            $visited[$id] = true;
        };
        foreach (array_keys($records) as $id) {
            $visit($id);
        }
    }

    private function lifecycle(array $records): string
    {
        $path = $this->planning.'/README.md';
        $data = $this->fields($path);
        $state = $data['lifecycle'] ?? '';
        Native::require(in_array($state, ['bootstrap', 'active'], true), 'planning/README.md: lifecycle must be bootstrap or active');
        $this->evidence($path, $data['cutover_review'] ?? '');
        $bootstrap = $records['TASK-00001'] ?? [];
        Native::require(($bootstrap['parent'] ?? '') === 'T-00008', 'Lifecycle requires the preserved TASK-00001 bootstrap under T-00008');
        Native::require($state !== 'active' || ($bootstrap['status'] === 'done' && $bootstrap['data']['review'] === 'accepted'
            && ($data['cutover_review'] ?? '') !== ''), 'Cutover requires TASK-00001 done, independent acceptance, and cutover_review evidence');
        return $state;
    }

    private static function unavailable(array $record, array $records, string $state): array
    {
        $reasons = [];
        if ($record['kind'] === 'task') {
            if ($state !== 'active' && $record['id'] !== 'TASK-00001') {
                $reasons[] = 'verified lifecycle cutover pending';
            }
            if ($record['data']['authorized'] !== 'yes') {
                $reasons[] = 'execution authorization missing';
            }
        }
        while (true) {
            foreach ($record['blockers'] as $blocker) {
                if (!in_array($records[$blocker]['status'], self::TERMINAL, true)) {
                    $reasons[] = 'unfinished '.$blocker;
                }
            }
            if ($record['parent'] === '') {
                return array_unique($reasons);
            }
            $record = $records[$record['parent']];
            if (in_array($record['kind'], ['epic', 'requirement'], true) && ($record['data']['approved'] ?? '') !== 'yes') {
                $reasons[] = 'unapproved '.$record['id'];
            }
            if (in_array($record['status'], self::TERMINAL, true)) {
                $reasons[] = 'closed '.$record['id'];
            }
        }
    }

    private function validateLinks(array $documents): void
    {
        foreach ($documents as $path => $text) {
            if (str_starts_with(basename($path), '_')) {
                continue;
            }
            preg_match_all('/!?\[[^\]]*\]\(([^\s)]+)/u', $text, $links);
            foreach ($links[1] as $target) {
                $destination = explode('#', $target, 2)[0];
                if (str_ends_with($destination, '.md') && !preg_match('~\A(?:/|https?:|mailto:)~', $destination)) {
                    Native::require(is_file(dirname($path).'/'.$destination), $this->relative($path).': broken local Markdown link '.$target);
                }
            }
        }
    }

    private static function cell(string $value): string
    {
        return str_replace(['|', "\n"], ['\\|', ' '], $value);
    }

    private static function link(array $record, string $source): string
    {
        return '['.$record['id'].' — '.self::cell($record['data']['title']).']('.self::relativeLink($source, $record['path']).')';
    }

    private static function table(array $rows, string $source, array $records, string $state): string
    {
        uasort($rows, static function (array $left, array $right): int {
            $orders = [$left['data']['order'] ?? '', $right['data']['order'] ?? ''];
            return (($orders[0] === '') <=> ($orders[1] === ''))
                ?: (strlen($orders[0]) <=> strlen($orders[1])) ?: strcmp(...$orders) ?: strcmp($left['id'], $right['id']);
        });
        $lines = ['| Order | Record | Parent | Status | Blockers / gates | PR |', '| --- | --- | --- | --- | --- | --- |'];
        foreach ($rows as $row) {
            $parent = $row['parent'] === '' ? '—' : self::link($records[$row['parent']], $source);
            $blockers = implode(', ', array_map(static fn (string $id): string => self::link($records[$id], $source), $row['blockers'])) ?: '—';
            $gates = in_array($row['status'], self::TERMINAL, true) ? [] : self::unavailable($row, $records, $state);
            if ($gates !== []) {
                $blockers .= '; '.self::cell(implode('; ', $gates));
            }
            $lines[] = '| '.implode(' | ', [($row['data']['order'] ?? '') ?: '—', self::link($row, $source), $parent,
                $row['status'], $blockers, ($row['data']['pr'] ?? '') ?: '—']).' |';
        }
        if ($rows === []) {
            $lines[] = '| — | None | — | — | — | — |';
        }
        return implode("\n", $lines);
    }

    private function views(array $records, string $state): array
    {
        $live = array_filter($records, static fn (array $row): bool => !$row['archived']);
        $table = static fn (array $rows, string $path): string => self::table($rows, $path, $records, $state);
        $board = $this->planning.'/tickets/BOARD.md';
        $tasks = array_filter($live, static fn (array $row): bool => $row['kind'] === 'task');
        foreach (['active' => 'in-progress', 'ready' => 'ready-for-agent', 'waiting' => 'ready-for-agent',
            'human' => 'ready-for-human', 'info' => 'needs-info', 'triage' => 'needs-triage', 'closed' => null] as $name => $status) {
            $views[$board][$name] = $table(array_filter($tasks, static function (array $row) use ($name, $status, $records, $state): bool {
                if ($status === null) {
                    return in_array($row['status'], self::TERMINAL, true);
                }
                return $row['status'] === $status && ($status !== 'ready-for-agent'
                    || (self::unavailable($row, $records, $state) === []) === ($name === 'ready'));
            }), $board);
        }
        $views[$board]['legacy'] = $table(array_filter($live, static fn (array $row): bool => $row['kind'] === 'legacy'
            && !in_array($row['status'], self::TERMINAL, true)), $board);
        $views[$board]['mode'] = $state === 'bootstrap'
            ? "Bootstrap mode: only explicitly authorized TASK-00001 may execute under T-00008's exception. General cutover awaits independent acceptance."
            : 'Active lifecycle: approved, authorized TASKs form the execution frontier.';
        foreach (array_keys(self::LAYOUT) as $directory) {
            $base = $this->planning.'/'.$directory;
            $index = $base.'/README.md';
            $views[$index]['records'] = $table(array_filter($live, static fn (array $row): bool => dirname($row['path']) === $base), $index);
            $archive = $base.'/archive/README.md';
            $archived = array_filter($records, static fn (array $row): bool => dirname($row['path']) === $base.'/archive');
            if ($archived !== [] || file_exists($archive)) {
                $views[$archive]['records'] = $table($archived, $archive);
            }
        }
        $roadmap = $this->planning.'/ROADMAP.md';
        $views[$roadmap]['epics'] = $table(array_filter($live, static fn (array $row): bool => $row['kind'] === 'epic'), $roadmap);
        ksort($live, SORT_STRING);
        $frontier = [];
        foreach ($live as $row) {
            if (!in_array($row['kind'], ['epic', 'requirement'], true)) {
                continue;
            }
            $children = self::children($row, $records);
            $views[$row['path']]['children'] = $table($children, $row['path']);
            if ($children !== [] || in_array($row['status'], self::TERMINAL, true)) {
                continue;
            }
            $action = ($row['data']['approved'] ?? '') !== 'yes' ? 'Accept requirements before decomposition'
                : ($row['kind'] === 'epic' ? 'Decompose into TICKETs' : 'Decompose into TASKs after prerequisites');
            $reasons = self::unavailable($row, $records, $state);
            $frontier[] = '- '.self::link($row, $roadmap).': '.$action.($reasons === [] ? '' : '; '.implode('; ', $reasons)).'.';
        }
        $views[$roadmap]['frontier'] = $frontier === [] ? 'None.' : implode("\n", $frontier);
        return $views;
    }

    private function closeParents(array &$records, array &$documents): void
    {
        foreach (['requirement', 'epic'] as $kind) {
            foreach ($records as $id => $record) {
                if ($record['kind'] !== $kind || $record['archived'] || in_array($record['status'], self::TERMINAL, true)) {
                    continue;
                }
                $statuses = array_column(self::children($record, $records), 'status');
                if ($statuses === [] || array_diff($statuses, self::TERMINAL) !== []) {
                    continue;
                }
                $status = in_array('done', $statuses, true) ? 'done' : 'wontfix';
                $path = $record['path'];
                [$header, $body] = explode("\n---\n", substr($documents[$path], 4), 2);
                $header = preg_replace('/^status:[^\n]*$/m', 'status: '.$status, $header, 1);
                $documents[$path] = "---\n".$header."\n---\n".$body;
                $records[$id]['status'] = $records[$id]['data']['status'] = $status;
            }
        }
    }

    private function render(array &$documents, array $views): void
    {
        foreach ($views as $path => $sections) {
            foreach ($sections as $name => $content) {
                $start = '<!-- planning:'.$name.' -->';
                $end = '<!-- /planning:'.$name.' -->';
                if (!isset($documents[$path])) {
                    Native::require(basename($path) === 'README.md' && basename(dirname($path)) === 'archive',
                        'Missing view document: '.$this->relative($path));
                    $documents[$path] = '# Archived '.basename(dirname($path, 2))."\n\n$start\n$end\n";
                }
                $text = $documents[$path];
                Native::require(substr_count($text, $start) === 1 && substr_count($text, $end) === 1
                    && strpos($text, $start) < strpos($text, $end), $this->relative($path).': missing, duplicate, or reversed '.$name.' markers');
                [$before, $rest] = explode($start, $text, 2);
                [, $after] = explode($end, $rest, 2);
                $documents[$path] = $before.$start."\n".$content."\n".$end.$after;
            }
        }
        foreach ($documents as $path => $text) {
            if (str_starts_with(basename($path), '_') || (str_contains($this->relative($path), '/archive/') && basename($path) !== 'README.md')) {
                continue;
            }
            preg_match_all('/<!-- planning:([a-z]+) -->/', $text, $starts);
            preg_match_all('/<!-- \/planning:([a-z]+) -->/', $text, $ends);
            sort($starts[1]);
            sort($ends[1]);
            Native::require($starts[1] === $ends[1], $this->relative($path).': unmatched planning markers');
            foreach ($starts[1] as $name) {
                Native::require(isset($views[$path][$name]), $this->relative($path).': unknown generated view '.$name);
            }
        }
    }

    public function validate(bool $write): int
    {
        $records = $this->records();
        $state = $this->lifecycle($records);
        foreach ($records as $record) {
            if ($record['kind'] === 'task' && $record['status'] === 'in-progress') {
                $reasons = self::unavailable($record, $records, $state);
                Native::require($reasons === [], $record['id'].': active work has unresolved gates: '.implode('; ', $reasons));
            }
        }
        $originals = [];
        foreach (self::markdown($this->planning) as $path) {
            $originals[$path] = self::read($path);
        }
        $this->validateLinks($originals);
        $documents = $originals;
        $this->closeParents($records, $documents);
        $active = count(array_filter($records, static fn (array $row): bool => !in_array($row['status'], self::TERMINAL, true)));
        $tasks = count(array_filter($records, static fn (array $row): bool => $row['kind'] === 'task'));
        $this->render($documents, $this->views($records, $state));
        $this->validateLinks($documents);
        [$status] = HostProcess::process(['git', '-c', 'safe.directory='.$this->root, 'check-ignore', '-q', '.runs/planning-check'], $this->root);
        Native::require($status === 0, '.runs/ must be gitignored');
        $stale = array_filter($documents, static fn (string $text, string $path): bool => ($originals[$path] ?? null) !== $text, ARRAY_FILTER_USE_BOTH);
        Native::require($write || $stale === [], 'Stale generated views (run ./bin/planning-check --write): '.implode(', ', array_map($this->relative(...), array_keys($stale))));
        foreach (array_keys($stale) as $path) {
            Native::require(!is_link($path) && Native::canonical($path) === $path && Native::beneath($path, $this->planning), 'Refusing to write an aliased view: '.$path);
        }
        foreach ($stale as $path => $text) {
            Native::require(is_dir(dirname($path)) || @mkdir(dirname($path), 0777, true), 'Cannot create view directory: '.dirname($path));
            Native::require(@file_put_contents($path, $text) === strlen($text), 'Cannot write view: '.$path);
        }
        printf("Planning validation passed: %d records, %d active, %d TASKs; lifecycle=%s; refreshed=%d\n",
            count($records), $active, $tasks, $state, count($stale));
        return 0;
    }
}
