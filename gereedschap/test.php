<?php

declare(strict_types=1);

// Test het ondertekenen met een wegwerpsleutel:  php gereedschap/test.php

$pair = sodium_crypto_sign_keypair();
$public = base64_encode(sodium_crypto_sign_publickey($pair));
$secret = base64_encode(sodium_crypto_sign_secretkey($pair));
$other = base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()));
$directory = sys_get_temp_dir() . '/bn-onderteken-' . bin2hex(random_bytes(6));
mkdir($directory);

$package = static function (array $files, string $version = '9.9.9', array $extra = []) use ($directory): void {
    array_map(unlink(...), glob("$directory/*") ?: []);
    $zip = new ZipArchive();
    $zip->open("$directory/pakket.zip", ZipArchive::CREATE);
    foreach ($extra + $files as $name => $contents) {
        $zip->addFromString($name, $contents);
    }
    $zip->addFromString('manifest.json', (string) json_encode(['product' => 'blacknode', 'version' => $version, 'files' => array_map(static fn (string $c): string => hash('sha256', $c), $files)]));
    $zip->close();
    file_put_contents("$directory/notities.md", "- Nieuw: één ding\n");
};
/** @return array{int, string} */
$sign = static function (string $key, ?string $trusted) use ($directory): array {
    $env = ['RELEASE_SLEUTEL' => $key, 'PATH' => (string) getenv('PATH')] + ($trusted !== null ? ['TEST_PUBLIEKE_SLEUTEL' => $trusted] : []);
    $process = proc_open([PHP_BINARY, __DIR__ . '/onderteken.php', '9.9.9', $directory], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, $env);
    $output = (string) stream_get_contents($pipes[1]);

    return [proc_close($process), $output];
};
$check = static function (string $name, bool $ok, string $output = ''): void {
    echo ($ok ? 'ok    ' : 'FOUT  ') . $name . "\n";
    if (!$ok) {
        echo $output;
        exit(1);
    }
};
$refused = static fn (array $result, string $why): bool => $result[0] === 1 && str_contains($result[1], $why) && !is_file("$directory/latest.json.sig");

$files = ['blacknode/a.php' => '<?php // a', 'public_html/b.txt' => 'b'];

$package($files);
$result = $sign($secret, $public);
$latest = (string) @file_get_contents("$directory/latest.json");
$data = json_decode($latest, true);
$zip = new ZipArchive();
$zip->open("$directory/blacknode-9.9.9.zip");
$valid = static fn (string $message, string $signature): bool => sodium_crypto_sign_verify_detached((string) base64_decode($signature, true), $message, (string) base64_decode($public, true));
$check('een goed pakket wordt ondertekend', $result[0] === 0 && $valid($latest, (string) file_get_contents("$directory/latest.json.sig"))
    && $valid((string) $zip->getFromName('manifest.json'), (string) $zip->getFromName('manifest.sig'))
    && $data['sha256'] === hash_file('sha256', "$directory/blacknode-9.9.9.zip") && $data['notes'] === '- Nieuw: één ding', $result[1]);
$check('de sleutel staat nergens in de uitvoer of de bestanden', !str_contains($result[1] . $latest, $secret));

$package($files);
$check('een onbekende sleutel wordt geweigerd', $refused($r = $sign($other, $public), 'hoort niet bij'), $r[1]);
$package($files);
$check('zonder testsleutel telt alleen de echte publieke sleutel', $refused($r = $sign($secret, null), 'hoort niet bij'), $r[1]);
$package($files);
$check('zonder sleutel stopt het', $refused($r = $sign('', $public), 'RELEASE_SLEUTEL ontbreekt'), $r[1]);
$package($files, '9.9.8');
$check('een andere versie wordt geweigerd', $refused($r = $sign($secret, $public), 'niet versie'), $r[1]);
$package($files, '9.9.9', ['blacknode/a.php' => 'veranderd']);
$check('een veranderd bestand wordt geweigerd', $refused($r = $sign($secret, $public), 'klopt niet met het manifest'), $r[1]);
$package($files, '9.9.9', ['blacknode/extra.php' => 'x']);
$check('een extra bestand wordt geweigerd', $refused($r = $sign($secret, $public), 'klopt niet met het manifest'), $r[1]);

array_map(unlink(...), glob("$directory/*") ?: []);
rmdir($directory);
