<?php

declare(strict_types=1);

// Haalt "wat is er nieuw" van één versie uit CHANGELOG.md:  php notities.php 5.3.0 <pad naar CHANGELOG.md>

[, $version, $file] = $argv + ['', '', ''];
$changelog = str_replace("\r\n", "\n", (string) file_get_contents($file));
if (preg_match('/^## ' . preg_quote($version, '/') . '(?![\d.]).*?\n(.*?)(?=^## |\z)/ms', $changelog, $m) !== 1 || trim($m[1]) === '') {
    fwrite(STDERR, "::error::In CHANGELOG.md staat niets over versie $version.\n");
    exit(1);
}
echo trim($m[1]) . "\n";
