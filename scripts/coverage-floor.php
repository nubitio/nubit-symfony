<?php

declare(strict_types=1);

/**
 * Fails when line coverage drops under the floors below.
 *
 *     php scripts/coverage-floor.php var/coverage/clover.xml
 *
 * The floors sit a little under what the suite measures, so that a change which removes tests, or adds code
 * without any, is seen in the pull request that does it. Raise them when coverage grows; never lower one to
 * make a pull request pass.
 *
 * Measured with unit and integration tests together (`composer coverage`): most of what the bundles do only
 * exists once a container is compiled and a database answers, and a figure without the integration suite
 * says a third of the code is tested when four fifths is.
 */

const TOTAL_FLOOR = 83.5;

const PACKAGE_FLOORS = [
    'admin-bundle' => 84.0,
    'api-platform' => 76.0,
    'platform' => 84.0,
    'sequence-bundle' => 81.0,
    'tenant-bundle' => 84.0,
    'workflow-bundle' => 88.0,
];

$path = $argv[1] ?? 'var/coverage/clover.xml';
$report = is_file($path) ? simplexml_load_file($path) : false;
if (false === $report) {
    fwrite(STDERR, sprintf("No coverage report at %s. Run `composer coverage` first.\n", $path));

    exit(2);
}

/** @var array<string, array{int, int}> $packages statements and covered statements, by package */
$packages = array_fill_keys(array_keys(PACKAGE_FLOORS), [0, 0]);
$total = [0, 0];

foreach ($report->xpath('//file') ?: [] as $file) {
    if (1 !== preg_match('#/packages/([^/]+)/src/#', (string) $file['name'], $match)) {
        continue;
    }

    $statements = (int) $file->metrics['statements'];
    $covered = (int) $file->metrics['coveredstatements'];

    $packages[$match[1]] ??= [0, 0];
    $packages[$match[1]][0] += $statements;
    $packages[$match[1]][1] += $covered;
    $total[0] += $statements;
    $total[1] += $covered;
}

$percent = static fn(array $lines): float => 0 === $lines[0] ? 0.0 : floor(10_000 * $lines[1] / $lines[0]) / 100;

$failed = false;
$line = static function (string $name, array $lines, ?float $floor) use ($percent, &$failed): void {
    $measured = $percent($lines);
    $under = null !== $floor && $measured < $floor;
    $failed = $failed || $under;

    printf(
        "%-16s %6.2f %%  %5d of %5d lines  %s%s\n",
        $name,
        $measured,
        $lines[1],
        $lines[0],
        null === $floor ? 'no floor: add one to scripts/coverage-floor.php' : sprintf('floor %.0f %%', $floor),
        $under ? '  << UNDER THE FLOOR' : '',
    );
};

ksort($packages);
foreach ($packages as $name => $lines) {
    $line($name, $lines, PACKAGE_FLOORS[$name] ?? null);
}
$line('total', $total, TOTAL_FLOOR);

if (0 === $total[0]) {
    fwrite(STDERR, "The report covers no file under packages/*/src.\n");

    exit(2);
}

exit($failed ? 1 : 0);
