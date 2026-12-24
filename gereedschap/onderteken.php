<?php

declare(strict_types=1);

// Ondertekent een klaargezet pakket:  php onderteken.php 5.3.0 <map>
//
// In de map staan pakket.zip (zonder handtekening) en notities.md. Erbij komen blacknode-<versie>.zip, latest.json en
// latest.json.sig, precies zoals blacknode/dev/release.php ze maakt.
//
// Leest het pakket alleen als gegevens en voert er niets uit uit. De release-sleutel komt uit de omgevingsvariabele
// RELEASE_SLEUTEL en wordt nooit getoond of naar schijf geschreven.

/** De publieke sleutel die de sites kennen: dezelfde als PUBLIC in blacknode/app/Update/ReleaseKey.php. */
const PUBLIC_KEY = 'iSJIk2DYZG2bEIIvpN5GfYX9HQfGfGyk9pctNGfrK+4=';
const REPOSITORY = 'Sertley/blacknode-releases';

$fail = static function (string $message): never {
    fwrite(STDERR, "::error::Gestopt: $message\n");
    exit(1);
};

[, $version, $directory] = $argv + ['', '', ''];
if (preg_match('/^\d+\.\d+\.\d+$/', $version) !== 1 || !is_file("$directory/pakket.zip") || !is_file("$directory/notities.md")) {
    $fail('gebruik: php onderteken.php <versie> <map met pakket.zip en notities.md>');
}

// 1. Klopt het pakket? Elk bestand moet in het manifest staan, met de juiste hash.
$target = "$directory/blacknode-$version.zip";
copy("$directory/pakket.zip", $target);
$zip = new ZipArchive();
if ($zip->open($target, ZipArchive::CHECKCONS) !== true) {
    $fail('het pakket is geen geldige zip.');
}
$manifest = (string) $zip->getFromName('manifest.json');
$data = json_decode($manifest, true);
if (!is_array($data) || ($data['product'] ?? null) !== 'blacknode' || !is_array($data['files'] ?? null) || $data['files'] === []) {
    $fail('het manifest in het pakket is ongeldig.');
}
if (($data['version'] ?? null) !== $version) {
    $fail("het pakket is niet versie $version.");
}
$left = $data['files'];
for ($i = 0; $i < $zip->numFiles; $i++) {
    $name = (string) $zip->getNameIndex($i);
    if ($name === 'manifest.json') {
        continue;
    }
    $hash = $left[$name] ?? null;
    if (!is_string($hash) || !hash_equals($hash, hash('sha256', (string) $zip->getFromIndex($i)))) {
        $fail("een bestand in het pakket klopt niet met het manifest ($name).");
    }
    unset($left[$name]);
}
if ($left !== []) {
    $fail('er ontbreken bestanden in het pakket (' . array_key_first($left) . ').');
}

// 2. De sleutel, en of de sites die kennen.
$secret = base64_decode(trim((string) getenv('RELEASE_SLEUTEL')), true);
putenv('RELEASE_SLEUTEL');
if ($secret === false || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
    $fail('het geheim RELEASE_SLEUTEL ontbreekt of is niet de inhoud van release-signing.key.');
}
$public = (string) base64_decode(getenv('TEST_PUBLIEKE_SLEUTEL') ?: PUBLIC_KEY, true);
$sign = static function (string $message) use ($secret, $public, $fail): string {
    $signature = sodium_crypto_sign_detached($message, $secret);
    if (!sodium_crypto_sign_verify_detached($signature, $message, $public)) {
        $fail('deze sleutel hoort niet bij de publieke sleutel van de sites; ze zouden deze versie weigeren.');
    }

    return base64_encode($signature);
};

// 3. Het pakket en latest.json ondertekenen.
$zip->addFromString('manifest.sig', $sign($manifest));
if (!$zip->close()) {
    $fail('het ondertekende pakket kon niet worden opgeslagen.');
}
$latest = json_encode([
    'product' => 'blacknode',
    'version' => $version,
    'url' => 'https://github.com/' . REPOSITORY . "/releases/download/v$version/blacknode-$version.zip",
    'sha256' => hash_file('sha256', $target),
    'size' => filesize($target),
    'published_at' => gmdate('c'),
    'notes' => trim((string) file_get_contents("$directory/notities.md")),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
file_put_contents("$directory/latest.json", $latest);
file_put_contents("$directory/latest.json.sig", $sign($latest));

echo 'BlackNode ' . $version . ' is ondertekend (' . count($data['files']) . " bestanden) en de handtekening klopt.\n";
