<?php
/**
 * Kurage 防虫管理台帳 — MCP サーバー（手元の PC に置くブリッジ・1ファイル・依存ライブラリなし）。
 *
 * サーバーに置いた kbouchu.php の AI の窓口（?api=mcp）を、HTTPS 越しに Claude Code / Claude Desktop / Codex などの AI につなぐ。
 * AI ができるのは、読むこと（概要・事業所とトラップ・調査・基準を超えた所と対策・推移・薬剤・月の記録・決まり）と、調査の記録と月次の報告のひとことの下書きを作ることだけ。
 * 下書きは人が台帳の画面で確かめるまで、記録・期限・集計・報告に入らない。登録・変更・削除はできない。
 * お客様の連絡先・所在地・人の名前・図面・写真・現場への連絡・社内のメモは、サーバーの側で出さない。
 *
 * サーバー側の準備: kbouchu_config.php に合言葉を入れる（未定義・空なら窓口は閉じている）
 *   define('BC_API_TOKEN', '（php -r "echo bin2hex(random_bytes(32));" で作った文字列）');
 *
 * 手元の PC での登録（Claude Code）:
 *   claude mcp add kbouchu \
 *     -e KBOUCHU_URL=https://example.co.jp/bouchu/kbouchu.php \
 *     -e KBOUCHU_TOKEN=（サーバーに入れた合言葉） \
 *     -- php /path/to/kbouchu_mcp.php
 *
 * プロトコル: MCP stdio transport（JSON-RPC 2.0・1行1メッセージ）。
 * MIT License / (c) 株式会社エクスブリッジ
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$URL = getenv('KBOUCHU_URL') ?: '';
$TOKEN = getenv('KBOUCHU_TOKEN') ?: '';

if ($URL === '' || $TOKEN === '') {
    fwrite(STDERR, "KBOUCHU_URL と KBOUCHU_TOKEN を環境変数で渡してください。\n例: claude mcp add kbouchu -e KBOUCHU_URL=https://example.co.jp/bouchu/kbouchu.php -e KBOUCHU_TOKEN=xxxx -- php " . __FILE__ . "\n");
    exit(1);
}
if (stripos($URL, 'https://') !== 0 && stripos($URL, 'http://127.0.0.1') !== 0 && stripos($URL, 'http://localhost') !== 0) {
    fwrite(STDERR, "KBOUCHU_URL は https:// で指定してください（合言葉とお客様の情報が平文で流れるため）。\n");
    exit(1);
}

function bc_api(string $cmd, array $args): array
{
    $ch = curl_init($GLOBALS['URL'] . (strpos($GLOBALS['URL'], '?') === false ? '?' : '&') . 'api=mcp');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['cmd' => $cmd, 'args' => $args], JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-KBOUCHU-Token: ' . $GLOBALS['TOKEN']],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false,
    ]);
    $body = curl_exec($ch); $err = curl_error($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($body === false) { return [false, 'サーバーにつながりません: ' . $err]; }
    $j = json_decode((string)$body, true);
    if (!is_array($j)) { return [false, 'API の応答が JSON ではありません（HTTP ' . $code . '）。KBOUCHU_URL が kbouchu.php を指しているか確かめてください。']; }
    if (empty($j['ok'])) { return [false, (string)($j['error'] ?? 'エラー（HTTP ' . $code . '）')]; }
    return [true, json_encode($j['result'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)];
}

$S = fn(array $props, array $req = []) => ['type' => 'object', 'properties' => $props ?: new stdClass(), 'required' => $req];
$int = fn(string $d) => ['type' => 'integer', 'description' => $d];
$str = fn(string $d) => ['type' => 'string', 'description' => $d];
$en = fn(array $e, string $d) => ['type' => 'string', 'enum' => $e, 'description' => $d];
$TOOLS = [
    ['name' => 'bc_summary', 'description' => '概要：お客様と事業所の数、期限を過ぎた・近い・未確認の調査、対策か確かめがまだの数、未調査の残る調査、送った日が入っていない報告、AI の下書きの数。', 'inputSchema' => $S([])],
    ['name' => 'bc_sites', 'description' => '事業所の一覧と調査の期限。site_id を渡すと、その事業所のトラップ・使える虫の種類・会社とお客様で決めた管理の基準も。', 'inputSchema' => $S(['site_id' => $int('事業所の id')])],
    ['name' => 'bc_surveys', 'description' => '調査の記録（新しい順）。トラップごとの結果と種類ごとの捕獲数。total が null は未調査か調べられないという意味で、0匹ではない。', 'inputSchema' => $S(['site_id' => $int('事業所の id'), 'limit' => $int('何回分か（1〜12・初めは3）')], ['site_id'])],
    ['name' => 'bc_cases', 'description' => '決めた基準を超えた所などの、原因と対策と効果の確かめ。初めは終わっていないものだけ。', 'inputSchema' => $S(['site_id' => $int('事業所の id。省くと全部'), 'include_done' => ['type' => 'boolean', 'description' => '終わったものも読む']])],
    ['name' => 'bc_trend', 'description' => '月ごとの捕獲数の推移（12か月・全体と区域ごと）。調査の無い月と未調査は total が null。', 'inputSchema' => $S(['site_id' => $int('事業所の id'), 'ym' => $str('終わりの年月（2026-04）。省くと今月')], ['site_id'])],
    ['name' => 'bc_month', 'description' => 'ひと月の調査・種類ごとの数・基準を超えた所・対策・薬剤（月次の報告の材料）。', 'inputSchema' => $S(['site_id' => $int('事業所の id'), 'ym' => $str('年月（2026-04）')], ['site_id', 'ym'])],
    ['name' => 'bc_chems', 'description' => '薬剤の使用記録。使ってよいか・量が正しいかは判断しない。', 'inputSchema' => $S(['site_id' => $int('事業所の id。省くと全部')])],
    ['name' => 'bc_draft_survey', 'description' => '調査の記録の下書きを作る。人が台帳の画面で数を確かめるまで記録にならない。調べていないトラップは推し量らず、traps に入れない（未調査のまま残る）。', 'inputSchema' => $S(['site_id' => $int('事業所の id'), 'done_on' => $str('調べた日（2026-04-01・今日まで）'), 'since' => $str('前に回収・交換した日'), 'kind' => $en(['teiki', 'kouka', 'irai', 'rinji'], 'teiki=定期・kouka=対策のあとの確かめ・irai=お客様の依頼・rinji=そのほかの臨時'), 'person' => $str('調べた人'), 't_from' => $str('始めた時刻（09:30）'), 't_to' => $str('終えた時刻'), 'findings' => $str('全体のようす'),
        'traps' => ['type' => 'array', 'description' => '調べたトラップだけ', 'items' => ['type' => 'object', 'properties' => ['no' => $str('トラップの番号（bc_sites で確かめる）'), 'st' => $en(['zero', 'n', 'na'], 'zero=捕獲なし（調べて0匹）・n=捕獲あり・na=調べられない（note に理由）'), 'counts' => ['type' => 'object', 'description' => '虫の種類の名前 => 匹数（st が n のとき）。名前は bc_sites の species のとおり', 'additionalProperties' => ['type' => 'integer']], 'note' => $str('メモ・調べられなかった理由')], 'required' => ['no', 'st']]], 'by' => $str('下書きを作った者の名前')], ['site_id', 'done_on', 'kind', 'person', 'traps'])],
    ['name' => 'bc_draft_report', 'description' => '月次の報告の「お客様へのひとこと」の下書きを作る。人が画面で確かめるまで報告に入らない。「問題ありません」「適合」「安全です」などの言い切りは断る。', 'inputSchema' => $S(['site_id' => $int('事業所の id'), 'ym' => $str('年月（2026-04）'), 'comment' => $str('ひとこと'), 'by' => $str('下書きを作った者の名前')], ['site_id', 'ym', 'comment'])],
    ['name' => 'bc_rules', 'description' => '食品衛生と建物の衛生・薬剤に関わる決まり、確かめる先、条文の出どころ。', 'inputSchema' => $S([])],
];
$MAP = []; foreach ($TOOLS as $t) $MAP[$t['name']] = substr($t['name'], 3);

function reply($id, array $result): void { fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], JSON_UNESCAPED_UNICODE) . "\n"); fflush(STDOUT); }
function reply_err($id, int $code, string $msg): void { fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $msg]], JSON_UNESCAPED_UNICODE) . "\n"); fflush(STDOUT); }

while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);
    if ($line === '') { continue; }
    $m = json_decode($line, true);
    if (!is_array($m)) { reply_err(null, -32700, 'Parse error'); continue; }
    $id = $m['id'] ?? null;
    $method = (string)($m['method'] ?? '');
    if ($id === null) { continue; }   // 通知（notifications/initialized など）には返事をしない
    switch ($method) {
        case 'initialize':
            reply($id, ['protocolVersion' => (string)($m['params']['protocolVersion'] ?? '2025-06-18'), 'capabilities' => ['tools' => new stdClass()],
                'serverInfo' => ['name' => 'kbouchu', 'version' => '0.1.0'],
                'instructions' => 'Kurage 防虫管理台帳（害虫駆除会社が、食品工場などのトラップの捕獲数と対策を記録する台帳）の窓口です。数は調べたトラップの記録で、食品の安全・駆除の効果・認証への適合の判定ではありません。「未調査」「調べられない」（total が null）は0匹という意味ではないので、そのまま伝えてください。管理の基準は会社とお客様が決めた数で、公の基準として伝えないでください。薬剤の選び方や量は勧めず、製品の表示と安全データシートを確かめるよう伝えてください。連絡先・人の名前・図面・写真はこの窓口からは出ません。調査の記録と報告のひとことは下書きだけ作れ、人が画面で確かめるまで記録になりません。']);
            break;
        case 'ping': reply($id, []); break;
        case 'tools/list': reply($id, ['tools' => $TOOLS]); break;
        case 'tools/call':
            $name = (string)($m['params']['name'] ?? '');
            $args = (array)($m['params']['arguments'] ?? []);
            if (!isset($MAP[$name])) {
                reply($id, ['content' => [['type' => 'text', 'text' => 'この機能は使えません: ' . $name]], 'isError' => true]); break;
            }
            [$ok, $text] = bc_api($MAP[$name], $args);
            reply($id, ['content' => [['type' => 'text', 'text' => $text]], 'isError' => !$ok]);
            break;
        default: reply_err($id, -32601, 'Method not found: ' . $method);
    }
}
