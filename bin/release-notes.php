<?php

declare(strict_types=1);

// Markdown release notes from the conventional commits in a range: `php bin/release-notes.php v0.8.2 HEAD`.
// Breaking changes come first (a `!` after the type or scope, or a `BREAKING CHANGE:` footer, whose text is quoted:
// docs/guide/upgrading.md is written from it), then one section per type with the commits grouped by scope.
// Merge commits are skipped. GitHub's generated notes list pull requests only, which misses direct pushes.

if ($argc !== 3) {
    fwrite(STDERR, data: "Usage: php bin/release-notes.php <from> <to>\n");
    exit(2);
}

[, $from, $to] = $argv;
$root = dirname(__DIR__);

$command = sprintf(
    'git -C %s log --no-merges --reverse --format=%s %s 2>&1',
    escapeshellarg($root),
    escapeshellarg('%h%x1f%s%x1f%b%x1e'),
    escapeshellarg("{$from}..{$to}"),
);
$lines = [];
$status = 0;
exec($command, $lines, $status);
$log = implode("\n", $lines);

if ($status !== 0) {
    fwrite(STDERR, "git log failed:\n{$log}\n");
    exit(1);
}

/** The section order and titles; a type that isn't listed goes under "Other changes". */
const TYPES = [
    'feat' => 'Features',
    'fix' => 'Bug fixes',
    'perf' => 'Performance',
    'refactor' => 'Refactoring',
    'docs' => 'Documentation',
    'test' => 'Tests',
    'build' => 'Build',
    'ci' => 'CI',
    'chore' => 'Chores',
    'style' => 'Style',
    'revert' => 'Reverts',
];

/** @var list<array{type: string, scope: string, subject: string, hash: string, breaking: bool, notes: list<string>}> $commits */
$commits = [];

foreach (explode("\x1e", $log) as $record) {
    $record = trim($record);

    if ($record === '') {
        continue;
    }

    [$hash, $subject, $body] = [...explode("\x1f", $record, limit: 3), '', ''];
    $type = 'other';
    $scope = '';
    $breaking = false;

    if (preg_match('/^(\w+)(?:\(([^)]*)\))?(!)?: (.+)$/', $subject, $parts) === 1) {
        $type = strtolower($parts[1]);
        $scope = $parts[2];
        $breaking = $parts[3] === '!';
        $subject = $parts[4];
    }

    // A footer runs from its token to the next blank line or footer token; the quoted text keeps its wrapping.
    $notes = [];
    $note = null;

    foreach (explode("\n", $body) as $line) {
        if (preg_match('/^BREAKING[ -]CHANGE: ?(.*)$/', $line, $footer) === 1) {
            if ($note !== null) {
                $notes[] = $note;
            }

            $note = $footer[1];
            continue;
        }

        if ($note === null) {
            continue;
        }

        if (trim($line) === '' || preg_match('/^[\w-]+(?:: | #)/', $line) === 1) {
            $notes[] = $note;
            $note = null;
            continue;
        }

        $note .= ' ' . trim($line);
    }

    if ($note !== null) {
        $notes[] = $note;
    }

    $commits[] = [
        'type' => $type,
        'scope' => $scope,
        'subject' => $subject,
        'hash' => $hash,
        'breaking' => $breaking || $notes !== [],
        'notes' => array_map(trim(...), $notes),
    ];
}

/** @param array{scope: string, subject: string, hash: string, ...} $commit */
$entry = static fn(array $commit): string => sprintf(
    '- %s%s (%s)',
    $commit['scope'] === '' ? '' : "**{$commit['scope']}:** ",
    $commit['subject'],
    $commit['hash'],
);

/**
 * Scoped entries sorted by scope, unscoped last; usort is stable, so git's order (oldest first) holds within a scope.
 *
 * @template T of array{scope: string, ...}
 *
 * @param list<T> $group
 *
 * @return list<T>
 */
$byScope = static function (array $group): array {
    usort(
        $group,
        /**
         * @param T $a
         * @param T $b
         */
        static fn(array $a, array $b): int => [$a['scope'] === '', $a['scope']] <=> [$b['scope'] === '', $b['scope']],
    );

    return $group;
};

$out = [];
$breaking = array_values(array_filter(
    $commits,
    /** @param array{breaking: bool, ...} $commit */
    static fn(array $commit): bool => $commit['breaking'],
));

if ($breaking !== []) {
    $out[] = '## Breaking changes';
    $out[] = '';

    foreach ($byScope($breaking) as $commit) {
        $out[] = $entry($commit);

        foreach ($commit['notes'] as $note) {
            $out[] = '  > ' . $note;
        }
    }

    $out[] = '';
}

$grouped = [];

foreach ($commits as $commit) {
    $grouped[array_key_exists($commit['type'], TYPES) ? $commit['type'] : 'other'][] = $commit;
}

foreach ([...TYPES, 'other' => 'Other changes'] as $type => $title) {
    if (!array_key_exists($type, $grouped)) {
        continue;
    }

    $out[] = "## {$title}";
    $out[] = '';

    foreach ($byScope($grouped[$type]) as $commit) {
        $out[] = $entry($commit);
    }

    $out[] = '';
}

echo implode("\n", $out);
