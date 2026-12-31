<?php
/**
 * registrs/mi/claude_stream.php — Claude Messages API straume MI panelim «Padziļinātā izpēte».
 *
 * Paneļa galvenais modelis kopš 2026-12-31 ir claude-sonnet-5-6 (A/B: test_data/ab_panelis_2026-12-31_claude;
 * teksti saturīgāki, bet ~2× lēnāki par gemini-4-hydrogen). Claude var nebūt pieejams
 * (kredīti, limits, pārslodze) — tāpēc master_top.php vienmēr prot pāriet uz Gemini, ja šeit atbildes nav.
 *
 * Lieto divi: templates/master_top.php (ask_ai) un bin/panel_ab.php (salīdzinājumi) — lai A/B mēra to pašu kodu.
 * Tīrs curl + SSE, kā viss paneļa ceļš: serverī citu bibliotēku nav.
 *
 * ATSLĒGA nekad nav docroot (tātad arī ne publiskajā pakotnē). Meklē: vide ANTHROPIC_API_KEY →
 * <docroot>/../.saraksts_atslegas/anthropic_key → ~/.config/saraksts/anthropic_key.
 */
declare(strict_types=1);

const REG_CLAUDE_MODELIS = 'claude-sonnet-5-6';
const REG_CLAUDE_EFFORT = 'low';
const REG_CLAUDE_MAX_TOKENS = 24576;
const REG_CLAUDE_MEKLEJUMI = 4;          // griesti vienai atbildei: katrs meklējums ievadē ieliek ~10 tūkst. tokenu
const REG_CLAUDE_PIRMAIS_S = 75;         // ja tik ilgi nav neviena vārda, atmet un pāriet uz Gemini

function reg_claude_atslega(): string
{
    static $k = null;
    if ($k !== null) return $k;
    $k = trim((string)getenv('ANTHROPIC_API_KEY'));
    $vietas = [dirname(__DIR__, 3) . '/.saraksts_atslegas/anthropic_key'];
    if ((string)getenv('HOME') !== '') $vietas[] = getenv('HOME') . '/.config/saraksts/anthropic_key';
    foreach ($vietas as $f) if ($k === '') $k = trim((string)@file_get_contents($f));
    return $k;
}

/** Pauze pēc kļūmes: kamēr tā spēkā, apmeklētājs negaida Claude atteikumu, bet uzreiz dabū Gemini. */
function reg_claude_pauzes_fails(): string { return dirname(__DIR__) . '/ai_cache/claude_pauze.json'; }

function reg_claude_pauze(): ?array
{
    $p = json_decode((string)@file_get_contents(reg_claude_pauzes_fails()), true);
    return is_array($p) && (int)($p['lidz'] ?? 0) > time() ? $p : null;
}

function reg_claude_pieejams(): bool { return reg_claude_atslega() !== '' && reg_claude_pauze() === null; }

/** Cik ilgi pēc šīs kļūmes Claude neaiztikt (sekundes; 0 = tikai šo atbildi). */
function reg_claude_pauzes_ilgums(array $r): int
{
    $h = (int)$r['http'];
    if ($h === 401 || $h === 402 || $h === 403 || stripos($r['err'], 'credit balance') !== false) return 3600;   // atslēga vai kredīti
    if ($h === 429) return max(30, min(900, (int)$r['retry_after'] ?: 60));
    if ($h === 0 || $h >= 500 || str_contains($r['err'], 'overloaded')) return 120;
    return 0;                                                   // refusal, 400 — citam uzņēmumam var izdoties
}

function reg_claude_ieslegt_pauzi(array $r): int
{
    $s = reg_claude_pauzes_ilgums($r);
    if ($s > 0) @file_put_contents(reg_claude_pauzes_fails(), json_encode(['lidz' => time() + $s, 'iemesls' => mb_substr($r['err'], 0, 200)], JSON_UNESCAPED_UNICODE), LOCK_EX);
    return $s;
}

/**
 * Viena atbilde. $emit('teksts', gabals) — atbildes teksts (apvienots ~0,1 s porcijās); $emit('ping', '') — dzīvības zīme.
 * Domāšanu regulē effort (izslēgt nevar). Meklēšana tieša (allowed_callers=direct): bez starpposma koda izpildes.
 * @return array ok, sakts (vai kāds vārds jau nosūtīts), http, err, retry_after, text, finish, in, cached, out, think,
 *               meklejumi, queries, avoti [url => virsraksts], ttfb, sec, prasijumi [katra gājiena usage]
 */
function reg_claude_stream(string $prompt, callable $emit, array $opt = []): array
{
    $opt += ['modelis' => REG_CLAUDE_MODELIS, 'effort' => REG_CLAUDE_EFFORT, 'meklet' => true, 'meklejumi' => REG_CLAUDE_MEKLEJUMI, 'pirmais_s' => REG_CLAUDE_PIRMAIS_S];
    $url = (getenv('AB_ANTHROPIC_URL') ?: 'https://api.anthropic.com') . '/v1/messages';   // vide — tikai testiem
    $t0 = microtime(true);
    $r = ['ok' => false, 'sakts' => false, 'http' => 0, 'err' => '', 'retry_after' => 0, 'text' => '', 'finish' => '', 'in' => 0, 'cached' => 0,
        'out' => 0, 'think' => 0, 'meklejumi' => 0, 'queries' => [], 'avoti' => [], 'ttfb' => null, 'sec' => 0.0, 'prasijumi' => []];
    $messages = [['role' => 'user', 'content' => $prompt]];
    $porcija = ''; $pedejais = $t0;
    $izliet = function () use (&$porcija, &$pedejais, $emit) { if ($porcija !== '') { $emit('teksts', $porcija); $porcija = ''; } $pedejais = microtime(true); };

    for ($gajiens = 0; $gajiens < 4; $gajiens++) {              // pause_turn: gara meklēšana jāturpina ar to pašu saturu
        $buf = ''; $jels = ''; $blocks = []; $u = []; $r['finish'] = '';
        $ev = function (array $j) use (&$r, &$blocks, &$u, &$porcija, &$pedejais, $izliet, $emit, $t0) {
            $i = (int)($j['index'] ?? 0);
            switch ($j['type'] ?? '') {
                case 'message_start': $u = (array)($j['message']['usage'] ?? []); break;
                case 'ping': $emit('ping', ''); break;
                case 'content_block_start': $blocks[$i] = (array)$j['content_block'] + ['_json' => '']; $emit('ping', ''); break;
                case 'content_block_delta':
                    $d = (array)$j['delta'];
                    switch ($d['type'] ?? '') {
                        case 'text_delta':
                            $blocks[$i]['text'] = ($blocks[$i]['text'] ?? '') . $d['text'];
                            if ($d['text'] === '') break;
                            $r['ttfb'] ??= microtime(true) - $t0; $r['sakts'] = true; $r['text'] .= $d['text']; $porcija .= $d['text'];
                            if (microtime(true) - $pedejais > 0.1) $izliet();
                            break;
                        case 'input_json_delta': $blocks[$i]['_json'] .= $d['partial_json']; break;
                        case 'thinking_delta': $blocks[$i]['thinking'] = ($blocks[$i]['thinking'] ?? '') . $d['thinking']; break;
                        case 'signature_delta': $blocks[$i]['signature'] = $d['signature']; break;
                        case 'citations_delta':
                            $blocks[$i]['citations'][] = $d['citation'];
                            if (!empty($d['citation']['url'])) $r['avoti'][(string)$d['citation']['url']] = (string)($d['citation']['title'] ?? '');
                            break;
                    }
                    break;
                case 'content_block_stop':
                    if (($blocks[$i]['_json'] ?? '') !== '') $blocks[$i]['input'] = json_decode($blocks[$i]['_json'], true) ?: new stdClass();
                    if (($blocks[$i]['type'] ?? '') === 'server_tool_use' && is_array($blocks[$i]['input'] ?? null) && !empty($blocks[$i]['input']['query'])) $r['queries'][] = (string)$blocks[$i]['input']['query'];
                    break;
                case 'message_delta':                           // usage te ir kumulatīvs — pārraksta message_start
                    $r['finish'] = (string)($j['delta']['stop_reason'] ?? $r['finish']);
                    $u = array_merge($u, array_filter((array)($j['usage'] ?? []), fn($x) => $x !== null));
                    break;
                case 'error': $r['err'] = ($j['error']['type'] ?? 'error') . ': ' . ($j['error']['message'] ?? ''); break;
            }
        };
        $payload = ['model' => $opt['modelis'], 'max_tokens' => REG_CLAUDE_MAX_TOKENS, 'stream' => true,
            'output_config' => ['effort' => $opt['effort']], 'messages' => $messages];
        if ($opt['meklet']) $payload['tools'] = [['type' => 'web_search_20260318', 'name' => 'web_search', 'max_uses' => (int)$opt['meklejumi'],
            'allowed_callers' => ['direct'], 'user_location' => ['type' => 'approximate', 'timezone' => 'Europe/Riga']]];   // country LV API noraida (400)
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => false, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_TIMEOUT => 240,
            CURLOPT_LOW_SPEED_LIMIT => 1, CURLOPT_LOW_SPEED_TIME => 40,      // API sūta ping; 40 s klusums = pārrāvums
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'anthropic-version: 2026-10-21', 'x-api-key: ' . reg_claude_atslega()],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            CURLOPT_HEADERFUNCTION => function ($c, $l) use (&$r) { if (stripos($l, 'retry-after:') === 0) $r['retry_after'] = (int)trim(substr($l, 12)); return strlen($l); },
            CURLOPT_WRITEFUNCTION => function ($c, $chunk) use (&$buf, &$jels, &$r, $ev, $opt, $t0) {
                if (strlen($jels) < 2000) $jels .= $chunk;          // ne-200 atbilde ir parasts JSON
                $buf .= $chunk;
                while (($p = strpos($buf, "\n")) !== false) {
                    $l = rtrim(substr($buf, 0, $p), "\r"); $buf = substr($buf, $p + 1);
                    if (str_starts_with($l, 'data:') && is_array($j = json_decode(trim(substr($l, 5)), true))) $ev($j);
                }
                if (!$r['sakts'] && microtime(true) - $t0 > $opt['pirmais_s']) { $r['err'] = 'pirmais vārds nav saņemts ' . $opt['pirmais_s'] . ' s'; return 0; }
                return strlen($chunk);
            },
        ]);
        curl_exec($ch);
        $r['http'] = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (curl_errno($ch) !== 0 && $r['err'] === '') $r['err'] = 'curl ' . curl_errno($ch) . ': ' . curl_error($ch);
        unset($ch);
        if ($r['http'] !== 200) { $e = json_decode($jels, true); if (isset($e['error']['message'])) $r['err'] = (string)$e['error']['message']; elseif ($r['err'] === '') $r['err'] = 'HTTP ' . $r['http']; break; }

        $in = (int)($u['input_tokens'] ?? 0) + (int)($u['cache_read_input_tokens'] ?? 0) + (int)($u['cache_creation_input_tokens'] ?? 0);
        $th = (int)($u['output_tokens_details']['thinking_tokens'] ?? 0);
        $r['in'] += $in; $r['cached'] += (int)($u['cache_read_input_tokens'] ?? 0);
        $r['think'] += $th; $r['out'] += max(0, (int)($u['output_tokens'] ?? 0) - $th);
        $r['meklejumi'] += (int)($u['server_tool_use']['web_search_requests'] ?? 0);
        $r['prasijumi'][] = $u;
        if ($r['err'] !== '' || $r['finish'] !== 'pause_turn') break;
        ksort($blocks);
        $messages = [$messages[0], ['role' => 'assistant', 'content' => array_merge($messages[1]['content'] ?? [],
            array_map(fn($b) => array_diff_key($b, ['_json' => 1]), array_values($blocks)))]];
    }
    $izliet();
    $r['queries'] = array_values(array_unique($r['queries']));
    $r['sec'] = microtime(true) - $t0;
    // Derīga tikai ar normālām beigām: refusal, pause_turn (griesti) un pārrauta straume nav.
    $r['ok'] = $r['http'] === 200 && $r['err'] === '' && trim($r['text']) !== '' && in_array($r['finish'], ['end_turn', 'max_tokens'], true);
    if (!$r['ok'] && $r['err'] === '') $r['err'] = 'stop_reason=' . ($r['finish'] ?: 'nav (straume pārtrūka)');
    return $r;
}

/**
 * Avotu rinda atbildes beigās (Anthropic prasa rādīt meklēšanas avotus). Saites tekstā ir VIETNE, ne raksta virsraksts:
 * virsrakstos mēdz būt fizisku personu vārdi, ko panelis nedrīkst nosaukt.
 */
function reg_claude_avotu_rinda(array $avoti, int $max = 8): string
{
    $s = []; $n = [];
    foreach (array_keys($avoti) as $url) {
        $h = preg_replace('/^www\./', '', strtolower((string)parse_url((string)$url, PHP_URL_HOST)));
        if (!preg_match('#^https?://#i', (string)$url) || !preg_match('/^[a-z0-9.-]+\.[a-z0-9-]+$/', (string)$h) || count($s) >= $max) continue;
        $n[$h] = ($n[$h] ?? 0) + 1;
        $s[] = '[' . $h . ($n[$h] > 1 ? ' (' . $n[$h] . ')' : '') . '](' . strtr((string)$url, ['(' => '%28', ')' => '%29', ' ' => '%20', '<' => '%3C', '>' => '%3E', "\n" => '', "\r" => '']) . ')';
    }
    return $s ? "\n\n**Avoti internetā:** " . implode(' · ', $s) : '';
}
