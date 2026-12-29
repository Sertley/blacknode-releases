<?php

declare(strict_types=1);

// Kiest welke kwartalen van Common Crawl in de opzoeklijst horen: de nieuwste, en de nieuwste die er geen maand mee deelt.
//
//   php gereedschap/links-kiezen.php <aantal bestanden per lijst> < namen-van-bestanden-die-er-al-staan
//
// Uitvoer, voor GITHUB_OUTPUT:
//   lijsten  de twee gekozen lijsten, nieuwste eerst
//   maken    welke daarvan nog niet (helemaal) klaarstaan
//   bewaren  lijsten die mogen blijven staan: de tussenliggende zijn over een paar maanden zelf de tweede

const MAP = 'https://data.commoncrawl.org/projects/hyperlinkgraph/';
const MAANDEN = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];

/** De naam van het kwartaal dat eindigt in deze maand (maanden geteld vanaf het jaar nul). */
function naam(int $einde): string
{
    $jaar = intdiv($einde - 2, 12);
    $laatste = intdiv($einde, 12);

    return $jaar . ($laatste !== $jaar ? sprintf('-%02d', $laatste % 100) : '') . '-' . implode('-', array_map(static fn (int $maand): string => MAANDEN[$maand % 12], [$einde - 2, $einde - 1, $einde]));
}

function bestaat(string $lijst): bool
{
    for ($poging = 1; $poging <= 6; $poging++) {
        $curl = curl_init(MAP . "cc-main-$lijst/domain/cc-main-$lijst-domain-edges.txt.gz");
        curl_setopt_array($curl, [CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_USERAGENT => 'BlackNode-linklijst']);
        curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($status === 200 || $status === 404) {
            return $status === 200;
        }
        sleep(20 * $poging); // 403 en 503 betekenen hier: te druk.
    }
    fwrite(STDERR, "Common Crawl antwoordt niet (HTTP $status).\n");
    exit(1);
}

if (($argv[1] ?? '') === 'test') {
    $goed = [[2026, 12, '2026-oct-nov-dec'], [2026, 1, '2025-26-nov-dec-jan'], [2026, 2, '2025-26-dec-jan-feb'], [2026, 3, '2026-jan-feb-mar'], [2100, 1, '2099-00-nov-dec-jan']];
    foreach ($goed as [$jaar, $maand, $verwacht]) {
        if (naam($jaar * 12 + $maand - 1) !== $verwacht) {
            exit("FOUT  $verwacht\n");
        }
    }
    exit("ok    namen van kwartalen\n");
}

$delen = (int) ($argv[1] ?? 0);
$delen > 0 || exit("Gebruik: php links-kiezen.php <aantal bestanden per lijst>\n");
$aanwezig = [];
while (($regel = fgets(STDIN)) !== false) {
    if (preg_match('/^(.+)-\d{3}\.gz$/', trim($regel), $deel) === 1) {
        $aanwezig[$deel[1]] = ($aanwezig[$deel[1]] ?? 0) + 1;
    }
}

$nu = (int) gmdate('Y') * 12 + (int) gmdate('n') - 1;
$nieuwste = $tweede = null;
for ($einde = $nu; $einde > $nu - 12 && $tweede === null; $einde--) {
    if (($nieuwste === null || $einde <= $nieuwste - 3) && bestaat(naam($einde))) {
        $nieuwste === null ? $nieuwste = $einde : $tweede = $einde;
    }
}
if ($nieuwste === null) {
    fwrite(STDERR, "Geen enkel kwartaal van het afgelopen jaar gevonden.\n");
    exit(1);
}
$lijsten = array_map(naam(...), array_values(array_filter([$nieuwste, $tweede])));
echo 'lijsten=' . json_encode($lijsten) . "\n";
echo 'maken=' . json_encode(array_values(array_filter($lijsten, static fn (string $lijst): bool => ($aanwezig[$lijst] ?? 0) !== $delen))) . "\n";
echo 'bewaren=' . json_encode(array_map(naam(...), range($nieuwste, $tweede ?? $nieuwste))) . "\n";
