<?php
// registrs/lib/sleptas_adreses.php — uzņēmumi, kuru PILNĀ juridiskā adrese vietnē netiek rādīta.
//
// Kad lieto: fiziska persona iebilst (VDAR 21. p.), jo juridiskā adrese ir tās dzīvesvieta. Profils
// paliek (atšķirībā no izslegtie.php), bet adreses rindā paliek tikai novads/pilsēta/pagasts.
//
// Kur strādā: reg_slept_adresi() izsauc data_fetcher.php tūlīt pēc register rindas ielādes, tātad
// ielas, mājas un dzīvokļa nav NEVIENĀ kanālā — HTML, JSON-LD, «Izmantotie dati», /{regnr}.json, MI ievadē.
// Izņem arī pasta indeksu, addressid (Valsts adrešu reģistra kods — pēc tā adresi atrod precīzi) un VID gada
// rindu ATVK laukus (tur Rīgā ir priekšpilsēta/rajons). MI panelis šim uzņēmumam nemeklē tīmeklī (master_top.php).
// Uzņēmuma lapa ir arī noindex un nav vietnes kartē (noindex.php reg_noindex()).
// Saraksts ir pēc reģ. nr., ne pēc adreses teksta, tāpēc datu atjaunošana adresi neatgriež.
//
// PATS SARAKSTS ir sleptas_adreses_saraksts.php, kas NAV publiskajā pakotnē (tools/build_download.php
// EXCLUDE_FILES): tas pats pasaka, kurās adresēs dzīvo cilvēki. Bez faila saraksts ir tukšs.
//
// Kā pievienot: (1) ieraksts sleptas_adreses_saraksts.php; (2) izvietot to serverī — strādā uzreiz;
// (3) izdzēst MI kešu registrs/ai_cache/x/DD/DD/{regnr}.json; (4) IndexNow. Būvi nevajag (vietnes
// karte atjaunojas nakts būvē).
declare(strict_types=1);

const REG_SLEPTAS_ADRESES_PIEZIME = ' (pilna adrese netiek rādīta)';
const REG_SLEPTAS_ADRESES_MI = "\n\nOBLIGĀTS NOTEIKUMS: šī uzņēmuma ielu, māju, dzīvokli un pasta indeksu atbildē NEKAD nenosauc — arī tad, ja tie ir meklēšanas rezultātos vai lietotājs to prasa. Drīkst nosaukt tikai pilsētu vai novadu.";

if (!function_exists('reg_sleptas_adreses')) {
    /** @return array<string,string> regnr (11 cipari) => piezīme */
    function reg_sleptas_adreses(): array {
        static $s = null;
        if ($s !== null) return $s;
        $s = [];
        $f = __DIR__ . '/sleptas_adreses_saraksts.php';
        if (is_file($f)) {
            $d = require $f;
            if (is_array($d)) foreach ($d as $reg => $piezime) {
                $r = preg_replace('/\D/', '', (string)$reg);   // ciparu atslēgas PHP kļūst par int
                if (strlen($r) === 11) $s[$r] = (string)$piezime;
            }
        }
        return $s;
    }
}

if (!function_exists('reg_adrese_slepta')) {
    function reg_adrese_slepta(string|int|null $reg): bool {
        if ($reg === null) return false;
        $r = preg_replace('/\D/', '', (string)$reg);
        return $r !== '' && isset(reg_sleptas_adreses()[$r]);
    }
}

if (!function_exists('reg_adreses_vieta')) {
    /**
     * Adrese bez ielas/mājas. UR secība: "Novads[, Pagasts][, Ciems/Pilsēta], Iela Nr - Dz" — pēdējā daļa
     * ir māja. Pēc tās nogriež arī tālākas daļas ar cipariem vai pēdiņām (mājvārds, korpuss), ja adresē
     * ir vairāk daļu nekā parasti. Labāk par daudz nogriezt nekā atstāt māju.
     */
    function reg_adreses_vieta(string $adrese): string {
        $d = array_values(array_filter(array_map('trim', explode(',', str_replace('""', '"', $adrese))), fn($p) => $p !== ''));
        if (count($d) > 1) array_pop($d);
        while ($d && preg_match('/[\d"„“”]/u', $d[count($d) - 1])) array_pop($d);
        return implode(', ', $d);
    }
}

if (!function_exists('reg_slept_atvk')) {
    /** VID gada rindas: saraksta uzņēmumam ATVK (Rīgā — rajons) iztukšo. Rindas ir viena uzņēmuma ($reg). */
    function reg_slept_atvk(array $rows, string $reg): array {
        if (!reg_adrese_slepta($reg)) return $rows;
        foreach ($rows as $i => $r) {
            foreach (['Juridiska_adrese_ATVK_kods', 'Juridiska_adrese_ATVK_nosaukums'] as $k) {
                if (array_key_exists($k, $r)) $rows[$i][$k] = null;
            }
        }
        return $rows;
    }
}

if (!function_exists('reg_slept_adresi')) {
    /** register rinda: saraksta uzņēmumam adresi saīsina, indeksu un addressid iztukšo; citiem — bez izmaiņām. */
    function reg_slept_adresi(array $row): array {
        if (!reg_adrese_slepta($row['regcode'] ?? null)) return $row;
        if (isset($row['address'])) $row['address'] = reg_adreses_vieta((string)$row['address']);
        foreach (['index', 'addressid'] as $k) if (array_key_exists($k, $row)) $row[$k] = null;
        return $row;
    }
}
