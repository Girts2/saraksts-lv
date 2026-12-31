<?php
/**
 * lib/buves_trauksme.php — e-pasts, ja Reģistra nakts būve neizdodas. Sauc cron/dispatch.php ik 5 minūtes.
 *
 * KĀPĒC: 22.–31.12.2026 būve krita katru nakti. Vietne strādāja ar vecajiem datiem, kļūda bija tikai žurnālā,
 * un desmit naktis to neviens nepamanīja.
 *
 * KAD SŪTA (skatās build_state/build_state.json, tāpēc nav svarīgi, kas būvi palaida vai kā tā beidzās):
 *   1) stāvoklis "error" — kļūda vai nokauta būve (admin_buve_nomirusi); viena vēstule par katru neizdevušos būvi;
 *   2) pēdējā izdevusies būve vecāka par BT_VECUMS_H — būve nav sākta vai ir iestrēgusi; reizi diennaktī;
 *      tikai, ja ikdienas būve grafikā ir ieslēgta;
 *   3) pirmā izdevusies būve pēc brīdinājuma — "atkal kārtībā".
 * Ja pats sistēmas cron nestrādā, vēstules nebūs — to rāda admin panelis (dispatch_last.txt).
 *
 * PRET VĒSTUĻU PLŪDIEM: atzīmi par nosūtīšanu raksta PIRMS mail(). Ja atzīmi saglabāt nevar, nesūta (citādi
 * vēstule ietu ik 5 minūtes). Ja mail() atsaka, mēģina vēlreiz pēc BT_ATKARTOT_S.
 *
 *   php lib/buves_trauksme.php --tests   # nosūta vienu pārbaudes vēstuli, stāvokli nemaina
 */
declare(strict_types=1);

require_once __DIR__ . '/applog.php';
require_once __DIR__ . '/admin_jobs.php';

const BT_DARBS = 'registrs.build_full';
const BT_VECUMS_H = 27;          // būve sākas 02:00 un ilgst līdz ~35 min
const BT_ATKARTOT_S = 3600;
const BT_NO = 'info@example.com';
const BT_SANEMEJI = [BT_NO, 'admin@example.com'];   // kā iznemsana.php; pakotnē otro aizvieto build_download.secrets.php

/** Kodē un nosūta. -f: aploksnes sūtītājs saraksts.lv domēnā, citādi DMARC fail (sk. iznemsana.php). */
function bt_sutit(string $temats, string $teksts): bool {
    return @mail(implode(', ', BT_SANEMEJI), mb_encode_mimeheader($temats, 'UTF-8', 'B', "\r\n"),
        chunk_split(base64_encode($teksts), 76, "\r\n"),
        'From: Saraksts.lv <' . BT_NO . ">\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n",
        '-f' . BT_NO);
}

/** "2026-12-31 03:51:01" (Rīgas laiks) → Unix; 0, ja nav derīgs. */
function bt_laiks(mixed $s): int {
    if (!is_string($s) || $s === '') return 0;
    $d = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $s, new DateTimeZone('Europe/Riga'));
    return $d ? $d->getTimestamp() : 0;
}

function bt_datums(int $t): string {
    return $t > 0 ? (new DateTimeImmutable("@$t"))->setTimezone(new DateTimeZone('Europe/Riga'))->format('d.m.Y. H:i') : 'nav zināms';
}

/**
 * Ko sūtīt. Tīra funkcija: $st = build_state.json, $m = mūsu atmiņa, $grafiks = ikdienas būve ieslēgta.
 * @return array{0:?array{veids:string,atslega:string,temats:string,teksts:string}, 1:array} [vēstule|null, jaunā atmiņa]
 */
function bt_izvertet(array $st, array $m, bool $grafiks, int $tagad): array {
    $statuss = (string)($st['status'] ?? '');
    $upd = bt_laiks($st['updated'] ?? null);
    if ($statuss === 'ok' && $upd > (int)($m['pedeja_ok'] ?? 0)) $m['pedeja_ok'] = $upd;
    // Pirmā palaišana bez zināmas veiksmīgas būves: vecumu skaita no šī brīža, ne no 1970. gada.
    if (empty($m['pedeja_ok'])) $m['pedeja_ok'] = $tagad;
    $ok = (int)$m['pedeja_ok'];
    $kops = 'Vietne strādā, bet rāda datus no pēdējās izdevušās būves: ' . bt_datums($ok) . ".\n";
    $kur = "\nSīkāk: admin panelis → Reģistrs (žurnāls build_state/build.log).\n";

    // 'trauksme' = kad nosūtīts pēdējais brīdinājums. "Atkal izdevās" — tikai par būvi PĒC tā; citādi (pēdējā būve
    // laba, bet nākamā nav sākusies) jāpārbauda vecums zemāk.
    if ($statuss === 'ok' && !empty($m['trauksme']) && $upd > (int)$m['trauksme']) {
        $br = array_filter((array)($st['bridinajumi'] ?? []), 'is_string');
        return [['veids' => 'labi', 'atslega' => 'labi|' . $upd, 'temats' => 'Saraksts.lv: būve atkal izdevās',
            'teksts' => 'Reģistra būve izdevās ' . bt_datums($upd) . ", dati ir atjaunoti.\n"
                . ($br ? "\nAvoti, kas šoreiz netika atjaunoti:\n- " . implode("\n- ", $br) . "\n" : '')], $m];
    }
    if ($statuss === 'error') {
        $n = max(0, intdiv($tagad - $ok, 86400));
        return [['veids' => 'kluda', 'atslega' => 'kluda|' . ($st['updated'] ?? '') . '|' . ($st['pid'] ?? ''),
            'temats' => 'Saraksts.lv: būve neizdevās' . ($n >= 1 ? " (dati $n d. veci)" : ''),
            'teksts' => 'Reģistra būve neizdevās ' . bt_datums($upd) . ".\n\nKļūda: " . mb_substr((string)($st['error'] ?? 'nav norādīta'), 0, 1500) . "\n\n$kops$kur"], $m];
    }
    // "running" ar svaigu stāvokļa maiņu — būve strādā (lejupielāde var ilgt līdz 25 min bez izmaiņām).
    if ($statuss === 'running' && $upd > $tagad - 5400) return [null, $m];
    if ($grafiks && $tagad - $ok > BT_VECUMS_H * 3600) return [bt_vecs($ok, $tagad, $kops, $kur), $m];
    return [null, $m];
}

function bt_vecs(int $ok, int $tagad, string $kops, string $kur): array {
    $diena = (new DateTimeImmutable("@$tagad"))->setTimezone(new DateTimeZone('Europe/Riga'))->format('Y-m-d');
    return ['veids' => 'veca', 'atslega' => "veca|$diena", 'temats' => 'Saraksts.lv: nakts būve nav notikusi',
        'teksts' => 'Pēdējās ' . intdiv($tagad - $ok, 3600) . " stundās nav bijis nevienas izdevušās Reģistra būves, un kļūdas ieraksta arī nav: būve nav sākusies vai ir iestrēgusi.\n\n$kops$kur"];
}

/** Viena pārbaude. $sutit un $dir — testiem. Atgriež nosūtītās vēstules veidu vai null. */
function buves_trauksme(?callable $sutit = null, ?string $dir = null, ?string $stavoklis = null, ?array $grafiks = null, ?int $tagad = null): ?string {
    $tagad ??= time();
    $fails = ($dir ?? admin_state_dir()) . '/buves_trauksme.json';
    $sf = $stavoklis ?? (string)(admin_all_jobs()[BT_DARBS]['state_file'] ?? '');
    $st = is_file($sf) ? json_decode((string)@file_get_contents($sf), true) : [];
    if (!is_array($st)) return null;    // failu tieši tagad raksta — nākamreiz
    $ier = ($grafiks ?? admin_schedule_load())[BT_DARBS] ?? [];
    $katru = !empty($ier['enabled']) && empty($ier['days']);

    $fp = @fopen($fails, 'c+');
    if ($fp === false || !flock($fp, LOCK_EX | LOCK_NB)) return null;
    try {
        $m = json_decode((string)stream_get_contents($fp), true);
        $m = is_array($m) ? $m : [];
        $rakstit = static function (array $m) use ($fp): bool {
            $j = (string)json_encode($m, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            return rewind($fp) && fwrite($fp, $j) === strlen($j) && ftruncate($fp, strlen($j)) && fflush($fp);
        };
        [$v, $jauns] = bt_izvertet($st, $m, $katru, $tagad);
        if ($v === null || ($m['atslega'] ?? '') === $v['atslega']) {
            // Neizdevusies sūtīšana: tā pati vēstule vēlreiz pēc stundas.
            if ($v === null || empty($m['atkartot']) || $tagad < (int)$m['atkartot']) {
                if ($jauns !== $m) $rakstit($jauns);
                return null;
            }
        }
        $jauns['atslega'] = $v['atslega'];
        $jauns['nosutits'] = $tagad;
        $iepr = $jauns['trauksme'] ?? 0;
        $jauns['trauksme'] = $v['veids'] !== 'labi' ? $tagad : 0;
        unset($jauns['atkartot']);
        if (!$rakstit($jauns)) {
            applog_event('ERROR', 'cron', 'buves_trauksme', 'nevar saglabāt atzīmi, vēstuli nesūtu: ' . $v['temats'], true);
            return null;
        }
        if (!($sutit ?? 'bt_sutit')($v['temats'], $v['teksts'])) {
            $jauns['atkartot'] = $tagad + BT_ATKARTOT_S;
            if ($v['veids'] === 'labi') $jauns['trauksme'] = $iepr;
            $rakstit($jauns);
            applog_event('WARN', 'cron', 'buves_trauksme', 'mail() atgrieza false: ' . $v['temats'], true);
            return null;
        }
        applog_event('INFO', 'cron', 'buves_trauksme', 'nosūtīts: ' . $v['temats']);
        return $v['veids'];
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

if (PHP_SAPI === 'cli' && realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    if (!in_array('--tests', $argv, true)) { echo "Lietošana: php lib/buves_trauksme.php --tests\n"; exit(2); }
    $ok = bt_sutit('Saraksts.lv: būves brīdinājuma pārbaude', "Šī ir pārbaudes vēstule. Ja nakts būve neizdosies, brīdinājums atnāks uz šo adresi.\n");
    echo $ok ? "mail(): pieņemts\n" : "mail(): ATTEIKTS\n";
    exit($ok ? 0 : 1);
}
