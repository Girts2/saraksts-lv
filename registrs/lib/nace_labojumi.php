<?php
// registrs/lib/nace_labojumi.php — pārbaudīti pamatdarbības (NACE) koda labojumi.
//
// Vietnes nozares kods ir VID gada kopas «Komersantu samaksātie nodokļi» jaunākā gada rinda. Tajā kods
// ir iesaldēts: ja uzņēmums to VID izlabo, veco rindu nemaina, un jaunais kods parādās tikai ar nākamā
// gada rindu (kopai kopš 2025. gada vidus vairs nav publicēšanas termiņa). Šis saraksts to aizstāj.
//
// NOTEIKUMS: ierakstu pievieno TIKAI, ja citu kodu rāda pati VID publiskojamo datu bāze
// (www6.vid.gov.lv → juridiskā persona → «Pamatdarbības NACE kods»). Uzņēmuma vēstule, CSP vai Lursoft
// kods NAV pamats — avots visiem paliek VID.
//
// Labojums attiecas tikai uz rindu (gads + vecais kods), ko tas labo. Tāpēc tas pats zaudē spēku, kad VID
// publicē jaunāku gadu vai izlabo šo pašu rindu — tad ierakstu var izdzēst.
//
// Lieto visi nozares koda lasītāji: page_builder.php (uzņēmuma lapa, JSON, MI), build/section_nozare.php,
// section_struktura.php, section_pensionars.php, prepare.php (nace_stats). Jēldatu tabulā «Izmantotie dati»
// paliek VID kopas vērtība. Pēc ieraksta pievienošanas vajag būvi (registrs.build_nodl), citādi lapa jau
// rāda jauno kodu, bet nozares saraksti un rangi — veco.
declare(strict_types=1);

// regnr => [gads, ko labo; kods VID kopā; pareizais kods; kad pārbaudīts VID datubāzē] (kodi bez punkta)
const REG_NACE_LABOJUMI = [
    '40103290409' => ['gads' => 2024, 'kopa' => '1020', 'kods' => '0322', 'parbaudits' => '2026-12-31'],
];

if (!function_exists('reg_nace_labojums')) {
    /** Labojuma ieraksts šai VID rindai vai null. */
    function reg_nace_labojums(string|int|null $reg, mixed $gads, mixed $kods, array $saraksts = REG_NACE_LABOJUMI): ?array {
        $l = $saraksts[trim((string)$reg)] ?? null;
        if ($l === null || !is_numeric((string)$gads) || (int)$gads !== $l['gads']) return null;
        return str_replace('.', '', trim((string)$kods)) === $l['kopa'] ? $l : null;
    }
}

if (!function_exists('reg_nace_labots')) {
    /** VID rindas NACE kods: izlabotais, ja šai rindai ir ieraksts, citādi tas pats (nemainīts tips). */
    function reg_nace_labots(string|int|null $reg, mixed $gads, mixed $kods): mixed {
        return reg_nace_labojums($reg, $gads, $kods)['kods'] ?? $kods;
    }
}
