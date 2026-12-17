<?php
declare(strict_types=1);

// Daily reminders from the command line (cron over SSH, or by hand): php bin/reminders.php [YYYY-MM-DD]
// The date argument is only for testing what would be sent on another day; it really sends.
require dirname(__DIR__) . '/bootstrap.php';

$today = $argv[1] ?? date('Y-m-d');
$stats = \App\Services\ReminderService::run($today);
echo "OK $today deadlines={$stats['deadlines']} customers={$stats['customers']} errors={$stats['errors']}\n";
