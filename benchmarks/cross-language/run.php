<?php

declare(strict_types=1);

/**
 * Runs every cross-language harness and renders a comparison table.
 *
 * Every included library supports regex constraints in route paths
 * ({id:\d+} or the library's equivalent); the dynamic scenario always uses one.
 *
 * Prerequisites:
 *   composer install
 *   npm install --prefix benchmarks/cross-language/node
 *   go (for the Go harness), cargo (Rust), mvn + JDK 21+ (Java)
 *
 * Usage:
 *   php benchmarks/cross-language/run.php [--no-install]
 */

$here = __DIR__;
$install = !in_array('--no-install', $argv, true);
$results = [];
$skipped = [];

if ($install && !is_dir($here . '/node/node_modules')) {
    echo "Installing node dependencies...\n";
    passthru('npm install --prefix ' . escapeshellarg($here . '/node') . ' --silent 2>&1');
}

$bun = (getenv('HOME') ?: '') . '/.bun/bin/bun';

$runs = [
    'php' => 'php ' . escapeshellarg($here . '/php/bench.php'),
    'node/find-my-way' => 'node ' . escapeshellarg($here . '/node/run.mjs'),
    'node/hono' => 'node ' . escapeshellarg($here . '/node/hono.mjs'),
];

if (is_executable($bun)) {
    $runs['bun/find-my-way'] = 'BENCH_LANG=bun ' . escapeshellarg($bun) . ' run ' . escapeshellarg($here . '/node/run.mjs');
    $runs['bun/hono'] = 'BENCH_LANG=bun ' . escapeshellarg($bun) . ' run ' . escapeshellarg($here . '/node/hono.mjs');
} else {
    $skipped['bun'] = 'bun binary not found at ' . $bun;
}

if (is_dir($here . '/rust')) {
    $runs['rust/actix-router'] = 'cargo run --release --quiet --bin actix --manifest-path '
        . escapeshellarg($here . '/rust/Cargo.toml');
}

if (is_dir($here . '/go')) {
    $runs['go'] = 'cd ' . escapeshellarg($here . '/go')
        . ' && go mod tidy >/dev/null 2>&1; go run .';
}

if (is_dir($here . '/java')) {
    $runs['java'] = 'cd ' . escapeshellarg($here . '/java')
        . ' && mvn -q dependency:build-classpath -Dmdep.outputFile=target/cp.txt'
        . ' && mkdir -p target/classes'
        . ' && javac -d target/classes -cp "$(cat target/cp.txt)" Bench.java'
        . ' && java -cp "target/classes:$(cat target/cp.txt)" Bench';
}

foreach ($runs as $name => $command) {
    echo "▶ {$name}\n";

    $output = [];
    $code = 0;
    exec($command . ' 2>&1', $output, $code);

    if ($code !== 0) {
        $skipped[$name] = 'exit code ' . $code . ': ' . implode(' | ', array_slice($output, 0, 3));

        continue;
    }

    $before = count($results);

    foreach ($output as $line) {
        $decoded = json_decode($line, true);

        if (is_array($decoded) && isset($decoded['scenario'], $decoded['impl'], $decoded['ns_per_op'])) {
            $results[] = $decoded;
        }
    }

    if (count($results) === $before) {
        $skipped[$name] = 'no JSON rows parsed: ' . implode(' | ', array_slice($output, 0, 3));
    }
}

if ($skipped !== []) {
    echo "\nSkipped implementations:\n";

    foreach ($skipped as $name => $reason) {
        echo "  - {$name}: {$reason}\n";
    }
}

if ($results === []) {
    echo "\nNo results collected. Run the installers first.\n";
    exit(1);
}

$scenarioOrder = ['static_hit', 'dynamic_hit', 'miss'];

usort($results, static function (array $a, array $b) use ($scenarioOrder): int {
    $orderA = array_search($a['scenario'], $scenarioOrder, true);
    $orderB = array_search($b['scenario'], $scenarioOrder, true);
    $orderA = $orderA === false ? PHP_INT_MAX : $orderA;
    $orderB = $orderB === false ? PHP_INT_MAX : $orderB;

    return [$orderA, $a['ns_per_op']] <=> [$orderB, $b['ns_per_op']];
});

echo "\n| Scenario | Implementation | Language | ns/op | ops/sec |\n";
echo "|---|---|---|---:|---:|\n";

foreach ($results as $row) {
    printf(
        "| %s | %s | %s | %.2f | %s |\n",
        $row['scenario'],
        $row['impl'],
        $row['lang'],
        (float) $row['ns_per_op'],
        number_format((int) $row['ops_per_sec']),
    );
}

file_put_contents($here . '/results.json', json_encode($results, JSON_PRETTY_PRINT) . "\n");

echo "\nResults written to benchmarks/cross-language/results.json\n";
