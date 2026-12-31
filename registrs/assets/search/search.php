<?php
require_once __DIR__ . '/../../../lib/applog.php';
applog_boot('registrs');   // kopīgais notikumu žurnāls (lib/applog.php)
// projects/python_generator/templates/php_backend/search.php

header('Content-Type: application/json; charset=utf-8');

$db_file = __DIR__ . '/companies.sqlite';
$results = [];

if (!is_string($_GET['term'] ?? null)) {   // arī ?term[]=x
    echo json_encode($results);
    exit;
}

$term = trim($_GET['term']);

// Pārbaudām, vai meklēšanas termiņš nav tukšs, bet noņemam minimālā garuma ierobežojumu šeit,
// jo to kontrolē JavaScript puse.
if (!empty($term)) {
    if (!file_exists($db_file)) {
        http_response_code(500);
        echo json_encode(['error' => 'Meklēšanas datubāze nav atrasta.']);
        exit;
    }

    try {
        $pdo = new PDO('sqlite:' . $db_file);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        $normalized_search_term = mb_strtolower($term, 'UTF-8');
        // Reģ. numurs ar atstarpēm vai PVN prefiksu: «4000 3032 949», «LV40003032949».
        $cip = preg_replace('/^lv/', '', preg_replace('/[\s.\-]+/u', '', $normalized_search_term));
        if (preg_match('/^\d{11}$/', $cip)) $normalized_search_term = $cip;
        $cleaned_normalized_search_term = preg_replace('/[^\p{L}\p{N}\s]/u', '', $normalized_search_term);
        $cleaned_normalized_search_term = preg_replace('/\s+/', ' ', $cleaned_normalized_search_term);

        $words_for_fts = preg_split('/\s+/', $cleaned_normalized_search_term, -1, PREG_SPLIT_NO_EMPTY);
        $fts_query_parts = array_map(function($word) {
            return $word . '*';
        }, $words_for_fts);
        $fts_query = implode(' ', $fts_query_parts);
        $search_term_word_count = count($words_for_fts);

        // Ja pēc tīrīšanas nepaliek neviena meklējama zīme (piem. termiņš satur tikai
        // pieturzīmes), tukšs `MATCH ''` mestu FTS5 kļūdu -> atgriežam tukšu sarakstu.
        if ($fts_query === '') {
            echo json_encode([]);
            exit;
        }

        // Papildu varianti, ja pamata meklējums nedod pilnu sarakstu (audits 2026-12-31): indeksā nosaukums ir BEZ juridiskās
        // formas un pieturzīmes tur dala vārdus, tāpēc «SIA Rimi Latvia», «A/S Olainfarm», «D&D Latvija» neatrada neko.
        $varianti = [[$fts_query, $cleaned_normalized_search_term, $search_term_word_count]];
        $forma = '(?:sia|as|a\/s|ik|iu|z\/s|zs|ks|ps|sabiedrība ar ierobežotu atbildību|akciju sabiedrība|individuālais komersants|zemnieku saimniecība|biedrība|nodibinājums)';
        $bez = trim((string)preg_replace(['/^\s*' . $forma . '(?=[\s,"„“”«]+)/u', '/[\s,"“”»]+' . $forma . '\s*$/u'], ' ', $normalized_search_term));
        foreach ([$bez, $normalized_search_term] as $v) {   // vispirms bez formas: «a/s swedbank» → Swedbank, ne «a* s* …»
            $v = trim((string)preg_replace('/[^\p{L}\p{N}]+/u', ' ', $v));
            $vv = preg_split('/\s+/u', $v, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $m = implode(' ', array_map(static fn($w) => $w . '*', $vv));
            if ($vv && !in_array($m, array_column($varianti, 0), true)) $varianti[] = [$m, $v, count($vv)];
        }

        // LABOJUMS: Mainām LIMIT no 8 uz 25
        $stmt = $pdo->prepare("
            SELECT
                c.regcode,
                c.original_name
            FROM
                companies_fts fts
            JOIN
                companies c ON fts.rowid = c.rowid
            WHERE
                companies_fts MATCH :fts_query
            ORDER BY
                CASE WHEN TRIM(SUBSTR(c.search_helper, LENGTH(c.regcode) + 2)) = :exact_term THEN 0 ELSE 1 END ASC,
                CASE WHEN (LENGTH(TRIM(SUBSTR(c.search_helper, LENGTH(c.regcode) + 2))) - LENGTH(REPLACE(TRIM(SUBSTR(c.search_helper, LENGTH(c.regcode) + 2)), ' ', '')) + 1) = :search_term_word_count THEN 0 ELSE 1 END ASC,
                fts.rank,
                c.original_name ASC
            LIMIT 25
        ");

        $pec_koda = [];
        foreach ($varianti as [$m, $precizi, $skaits]) {
            if (count($pec_koda) >= 25) break;
            $stmt->bindValue(':fts_query', $m, PDO::PARAM_STR);
            $stmt->bindValue(':exact_term', $precizi, PDO::PARAM_STR);
            $stmt->bindValue(':search_term_word_count', $skaits, PDO::PARAM_INT);
            $stmt->execute();
            foreach ($stmt->fetchAll() as $rinda) $pec_koda['r' . $rinda['regcode']] ??= $rinda;
        }
        $results = array_slice(array_values($pec_koda), 0, 25);
        // Izņemtie profili (registrs/lib/izslegtie.php). Būve tos no companies.sqlite jau izmet;
        // šis filtrs sedz laiku līdz nākamajai būvei pēc jauna ieraksta.
        require_once __DIR__ . '/../../lib/izslegtie.php';
        if (reg_izslegtie()) {
            $results = array_values(array_filter($results, fn($r) => !reg_izslegts((string)($r['regcode'] ?? ''))));
        }

    } catch (PDOException $e) {
        error_log("Database error: " . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Datubāzes vaicājuma kļūda.']);
        exit;
    }
}

echo json_encode($results);
?>