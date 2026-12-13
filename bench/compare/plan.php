<?php

/**
 * The plan, for continuous.sh and for humans:
 *
 *   php bench/compare/plan.php next      the first sample without a result (prints nothing when all are done)
 *   php bench/compare/plan.php status    done / failed / total, per pass
 *   php bench/compare/plan.php list      every sample id, in order
 */

declare(strict_types=1);

use Bench\Plan;

require __DIR__ . '/vendor/autoload.php';

$samples = Plan::samples();
switch ($argv[1] ?? 'status') {
    case 'next':
        $next = array_find($samples, static fn(array $s): bool => !is_file(Plan::resultFile($s['id'])));
        echo $next['id'] ?? '';
        break;
    case 'list':
        echo implode("\n", array_column($samples, 'id')), "\n";
        break;
    default:
        $done = 0;
        $failed = 0;
        foreach ($samples as $s) {
            $file = Plan::resultFile($s['id']);
            if (is_file($file)) {
                $done++;
                $failed += isset(json_decode((string) file_get_contents($file), true)['error']) ? 1 : 0;
            }
        }

        printf("%d of %d samples measured (%d failed, %.0f%%)\n", $done, count($samples), $failed, $done / count($samples) * 100);
}
