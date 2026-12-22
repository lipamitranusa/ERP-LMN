<?php

// Run from backend while the suite is idle. This probe only acquires named locks.
use Symfony\Component\Process\Process;

require_once __DIR__.'/../vendor/autoload.php';

if (isset($argv[1])) {
    foreach (simplexml_load_file(__DIR__.'/../phpunit.xml')->php->env as $item) {
        $name = (string) $item['name'];
        if (getenv($name) === false) {
            putenv($name.'='.(string) $item['value']);
        }
    }
    require __DIR__.'/bootstrap.php';
    echo "LOCK ACQUIRED\n";
    flush();
    if ($argv[1] === 'hold') {
        sleep(60);
    }
    exit(0);
}

$probe = fn (string $mode) => new Process([PHP_BINARY, __FILE__, $mode], dirname(__DIR__));
$owner = $probe('hold');
$owner->start();
try {
    if (! $owner->waitUntil(fn ($type, $output) => str_contains($output, 'LOCK ACQUIRED'))) {
        throw new RuntimeException('Probe could not acquire the idle database.');
    }
    $contender = $probe('once');
    $contender->run();
    if ($contender->isSuccessful()
        || ! str_contains($contender->getOutput().$contender->getErrorOutput(), 'Another test process owns')
        || str_contains($contender->getOutput(), 'LOCK ACQUIRED')) {
        throw new RuntimeException('Contender did not fail in bootstrap.');
    }
    echo "PASS first owner and non-blocking rejection before application boot.\n";
} finally {
    // Only the child created by this probe is terminated.
    $owner->stop(0);
}
$probe('once')->mustRun();
echo "PASS acquired after forced termination of the owned child.\n";
$probe('once')->mustRun();
echo "PASS acquired again after normal child exit.\n";
