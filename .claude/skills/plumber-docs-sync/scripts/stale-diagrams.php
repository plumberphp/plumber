<?php

declare(strict_types=1);

// Diagram source links that no longer point at the same code: for each docs/diagrams/<name>.json source
// {path, line, end_line}, compares its pinned meta.repository.revision with HEAD and reports the source if its
// lines were edited, shifted (with the new start line) or the file is gone. Exit 1 if any.
// Usage: php .claude/skills/plumber-docs-sync/scripts/stale-diagrams.php [name…]

// The checkout you run it from (a worktree too), else the one this script lives in.
$root = trim((string) shell_exec('git rev-parse --show-toplevel 2>/dev/null')) ?: dirname(__DIR__, 4);
// Names are paths under docs/diagrams without .json: a blog post's diagrams are blog/<slug>/<name>.
$names = array_slice($argv, 1) ?: array_map(static fn(string $f): string => substr(
    $f,
    strlen("$root/docs/diagrams/"),
    -5,
), [...glob("$root/docs/diagrams/*.json"), ...glob("$root/docs/diagrams/blog/*/*.json")]);

/** @return list<array{int, int, int, int}> hunks as [oldStart, oldCount, newStart, newCount] */
$hunks = static function (string $revision, string $path) use ($root): array {
    static $cache = [];
    $diff =
        $cache["$revision:$path"] ??= (string) shell_exec(sprintf(
            'git -C %s diff -U0 %s HEAD -- %s 2>/dev/null',
            escapeshellarg($root),
            escapeshellarg($revision),
            escapeshellarg($path),
        ));
    preg_match_all('/^@@ -(\d+)(?:,(\d+))? \+(\d+)(?:,(\d+))? @@/m', $diff, $m, PREG_SET_ORDER);
    return array_map(static fn(array $h): array => [
        (int) $h[1],
        ($h[2] ?? '') === '' ? 1 : (int) $h[2],
        (int) $h[3],
        ($h[4] ?? '') === '' ? 1 : (int) $h[4],
    ], $m);
};

$stale = 0;
foreach ($names as $name) {
    $diagram = json_decode(file_get_contents("$root/docs/diagrams/$name.json"), true, flags: JSON_THROW_ON_ERROR);
    $revision = $diagram['meta']['repository']['revision'] ?? null;
    if ($revision === null) {
        continue;
    }
    $sources = [];
    $walk = static function (array $node) use (&$walk, &$sources): void {
        foreach ($node as $key => $value) {
            if ($key === 'sources' && is_array($value)) {
                foreach ($value as $s) {
                    if (isset($s['path'], $s['line'])) {
                        $sources[$s['path'] . ':' . $s['line']] = [
                            $s['path'],
                            (int) $s['line'],
                            (int) ($s['end_line'] ?? $s['line']),
                        ];
                    }
                }
            } elseif (is_array($value)) {
                $walk($value);
            }
        }
    };
    $walk($diagram);

    $problems = [];
    foreach ($sources as [$path, $start, $end]) {
        if (!file_exists("$root/$path")) {
            $problems[] = "$path gone";
            continue;
        }
        $shift = 0;
        foreach ($hunks($revision, $path) as [$oldStart, $oldCount, , $newCount]) {
            // A pure insertion (count 0) sits after line oldStart; otherwise it covers oldStart..oldStart+count-1.
            $first = $oldCount === 0 ? $oldStart + 1 : $oldStart;
            $last = $oldCount === 0 ? $oldStart : $oldStart + $oldCount - 1;
            if ($first <= $end && $last >= $start) {
                $problems[] = "$path:$start-$end edited";
                continue 2;
            }
            if ($last < $start) {
                $shift += $newCount - $oldCount;
            }
        }
        if ($shift !== 0) {
            $problems[] = sprintf('%s:%d-%d now %d-%d', $path, $start, $end, $start + $shift, $end + $shift);
        }
    }
    if ($problems !== []) {
        $stale++;
        printf("%s (pinned %s)\n  %s\n", $name, substr($revision, 0, 12), implode("\n  ", array_unique($problems)));
    }
}

exit($stale > 0 ? 1 : 0);
