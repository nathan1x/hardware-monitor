<?php // the settings page's Check now, as plain text
header('Content-Type: text/plain; charset=utf-8');
foreach (['hba', 'watch'] as $part) passthru('timeout 90 /usr/bin/php ' . escapeshellarg(__DIR__ . "/$part.php") . ' check 2>&1');
