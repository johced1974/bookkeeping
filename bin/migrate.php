<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

$applied = App\Core\Migrator::migrate();
echo $applied ? 'Applied: ' . implode(', ', $applied) . PHP_EOL : 'Nothing to migrate.' . PHP_EOL;
