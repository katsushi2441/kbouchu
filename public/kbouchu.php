<?php
/**
 * Kurage 防虫管理台帳（kbouchu）
 *
 * 害虫駆除会社が、お客様（食品工場など）→ 事業所 → 区域 → 捕虫器・トラップを台帳にし、調査（種類ごとの捕獲数・写真）、
 * 会社とお客様で決めた管理の基準を超えた所、原因と対策の追跡、薬剤の使用記録、月次の報告の印刷を受け持つ。
 * 調べていないトラップは「未調査」のまま残し、0匹にしない。食品の安全・薬剤の選び方・認証への適合は判定しない。
 *
 *   ?p=           ホーム            ?p=clients お客様     ?p=client&id=      ?p=sites 事業所     ?p=site&id= 事業所（区域・トラップ・基準・記録）
 *   ?p=survey_new&site= 調査を始める  ?p=survey&id= 調査1回   ?p=area_in&survey=&area= 区域ごとに入れる   ?p=surveys 調査の記録
 *   ?p=map&site=  図面              ?p=trap&id= トラップの推移  ?p=trend&site= 推移のグラフ    ?p=cases 原因と対策   ?p=chems 薬剤
 *   ?p=report&site=&ym= 月次の報告   ?p=rules 決まりと出どころ
 *
 * 入る合言葉は2つ：事務（全部の画面）と、現場（調査の記録・薬剤の記録・図面を見る）。
 *
 * 置くもの: kbouchu.php / kbouchu_seido.php / kbouchu_chart.php / kbouchu_print.php / kbouchu-mascot.png / kbouchu_config.php
 * データ : kbouchu_data/（SQLite と写真・図面・PDF。初回に .htaccess で外から読めないようにする）
 * 必要  : PHP 8.1 以上・PDO SQLite・mbstring・GD
 *
 * MIT License / (c) 株式会社エクスブリッジ
 */
declare(strict_types=1);
date_default_timezone_set('Asia/Tokyo');
require __DIR__ . '/kbouchu_seido.php';
require __DIR__ . '/kbouchu_chart.php';
require __DIR__ . '/kbouchu_print.php';
define('BC_HOME', PHP_SAPI === 'cli' && !getenv('BC_WEB_TEST') ? __DIR__ : dirname((string)($_SERVER['SCRIPT_FILENAME'] ?? __FILE__)));
if (is_file(BC_HOME . '/kbouchu_config.php')) require BC_HOME . '/kbouchu_config.php';
function bc_def(string $k, $v): void { if (!defined($k)) define($k, $v); }
bc_def('BC_ORG_NAME', '株式会社サンプル防虫');       // 画面と報告書に出す会社の名前
bc_def('BC_ORG_TEL', '');                            // 報告書に出す電話番号
bc_def('BC_ORG_REG', '');                            // 報告書に出す登録の番号など（書いたとおりに出す）
bc_def('BC_PASS', '');                               // 事務の合言葉（空のままでは入れない。デモを除く）
bc_def('BC_PASS_FIELD', '');                         // 現場の合言葉（空なら、現場の入口は無い）
bc_def('BC_DATA_DIR', BC_HOME . '/kbouchu_data');
bc_def('BC_DEMO', false);                            // デモ（訪問者ごとに別のデータを作り、2日で消す）
bc_def('BC_API_TOKEN', '');                          // AI（MCP）の窓口の合言葉（空なら窓口は閉じている）
bc_def('BC_FILE_MAX_MB', 10);
bc_def('BC_BRAND_COLOR', '#3f5aa6');
const BC_NAME = 'Kurage 防虫管理台帳';
const BC_FIELD_EDIT_DAYS = 7;                        // 現場の合言葉で、調査と薬剤の記録を直せる日数（それより前は事務が直す）
const BC_SCHEMA = 1;

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function bc_self(): string { return (string)strtok((string)($_SERVER['REQUEST_URI'] ?? '/kbouchu.php'), '?'); }
function bc_u(string $p = '', array $q = array()): string { $q = ($p !== '' ? array('p' => $p) : array()) + $q; return bc_self() . ($q ? '?' . http_build_query($q) : ''); }
function bc_https(): bool { return (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' && $_SERVER['HTTPS'] !== '') || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'; }
function bc_path(): string { return rtrim(str_replace('\\', '/', dirname(bc_self())), '/') . '/'; }
function bc_now(): string { return date('Y-m-d H:i:s'); }
function bc_today(): string { return defined('BC_TODAY') ? BC_TODAY : date('Y-m-d'); }
/** 日付の入力を Y-m-d にする（2026-04-01・2026/4/1・2026年4月1日・令和8年4月1日・20260401）。読めない・暦に無い日付は ''。 */
function bc_date(string $s): string
{
    $s = trim(mb_convert_kana($s, 'as', 'UTF-8'));
    $era = array('令和' => 2018, 'R' => 2018, '平成' => 1988, 'H' => 1988, '昭和' => 1925, 'S' => 1925);
    $rng = array(2018 => array('2019-05-01', '9999-12-31'), 1988 => array('1989-01-08', '2019-04-30'), 1925 => array('1926-12-25', '1989-01-07'));
    if (preg_match('/^(令和|平成|昭和|R|H|S)\s*(\d{1,2}|元)\s*[年.\/-]\s*(\d{1,2})\s*[月.\/-]\s*(\d{1,2})\s*日?$/u', $s, $m)) {
        $b = $era[$m[1]]; $y = ($m[2] === '元' ? 1 : (int)$m[2]) + $b; $mo = (int)$m[3]; $d = (int)$m[4];
        if (!checkdate($mo, $d, $y)) return '';
        $r = sprintf('%04d-%02d-%02d', $y, $mo, $d); return $r >= $rng[$b][0] && $r <= $rng[$b][1] ? $r : '';
    }
    if (preg_match('/^(\d{4})\s*[年.\/-]\s*(\d{1,2})\s*[月.\/-]\s*(\d{1,2})\s*日?$/u', $s, $m) || preg_match('/^(\d{4})(\d{2})(\d{2})$/', $s, $m)) { $y = (int)$m[1]; $mo = (int)$m[2]; $d = (int)$m[3]; }
    else return '';
    return $y >= 1900 && checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : '';
}
function bc_ym(string $s): string { return preg_match('/^(\d{4})-(\d{2})$/', $s, $m) && (int)$m[2] >= 1 && (int)$m[2] <= 12 && (int)$m[1] >= 2000 ? $s : ''; }
function bc_days(string $from, string $to): int { return (int)round((strtotime($to . ' 12:00') - strtotime($from . ' 12:00')) / 86400); }
function bc_add_days(string $ymd, int $n): string { return $ymd === '' ? '' : date('Y-m-d', strtotime($ymd . ' 12:00 ' . ($n >= 0 ? '+' : '') . $n . ' days')); }
/** 月を足す。足した先の月に同じ日が無ければ、その月の最後の日にする。 */
function bc_add_months(string $ymd, int $months): string
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m)) return '';
    $t = (int)$m[1] * 12 + (int)$m[2] - 1 + $months; $y = intdiv($t, 12); $mo = $t % 12 + 1;
    return sprintf('%04d-%02d-%02d', $y, $mo, min((int)$m[3], (int)date('t', mktime(0, 0, 0, $mo, 1, $y))));
}
function bc_month_end(string $ymd): string { return date('Y-m-t', strtotime(substr($ymd, 0, 7) . '-01 12:00')); }
/** 時刻の入力を HH:MM にする。読めないものは null。 */
function bc_time(string $s): ?string
{
    $s = trim(mb_convert_kana($s, 'as', 'UTF-8')); if ($s === '') return '';
    if (!preg_match('/^(\d{1,2})\s*[:時]\s*(\d{1,2})\s*分?$/u', $s, $m) || (int)$m[1] > 23 || (int)$m[2] > 59) return null;
    return sprintf('%02d:%02d', $m[1], $m[2]);
}
/** 整数の入力（全角も）。読めなければ null。 */
function bc_int(string $s): ?int { $s = trim(mb_convert_kana($s, 'as', 'UTF-8')); return preg_match('/^\d{1,5}$/', $s) ? (int)$s : null; }
/** 小数の入力（全角も）。読めなければ null。 */
function bc_dec(string $s): ?string { $s = trim(mb_convert_kana($s, 'as', 'UTF-8')); return preg_match('/^\d{1,7}(\.\d{1,4})?$/D', $s) ? $s : null; }

/* ================= 入力欄の決まり ================= */
/** k=列 l=見出し t=text|date|time|select|textarea|check|int|dec o=選ぶ欄 ph=例 w=幅（1=全幅・2=半分・3=3分の1） req=必須 help=説明 g=見出し */
function bc_spec(string $t): array
{
    $no = array('' => '（未確認）'); $every = $no; foreach (bc_every() as $k => $e) $every[$k] = $e[0]; $inn = '社内のメモ（報告・CSV・AI には出ません）';
    $S = array(
        'client' => array(
            array('k' => 'name', 'l' => 'お客様の名前', 'req' => 1, 'ph' => '例：見本食品株式会社', 'w' => 2), array('k' => 'kana', 'l' => 'ふりがな', 'w' => 2),
            array('k' => 'person', 'l' => 'お客様の担当', 'w' => 3), array('k' => 'tel', 'l' => '電話番号', 'w' => 3), array('k' => 'email', 'l' => 'メール', 'w' => 3), array('k' => 'send', 'l' => '報告の送り方', 't' => 'select', 'o' => $no + bc_send_ways(), 'w' => 3), array('k' => 'address', 'l' => '住所', 'w' => 2),
            array('g' => '契約', 'k' => 'contract', 'l' => '契約の中身（メモ。印刷には出ません）', 'ph' => '例：毎月1回の調査と月次の報告', 'w' => 1), array('k' => 'contract_from', 'l' => '契約の始まり', 't' => 'date', 'w' => 3), array('k' => 'contract_to', 'l' => '契約の終わり', 't' => 'date', 'w' => 3),
            array('k' => 'note', 'l' => $inn, 't' => 'textarea', 'w' => 1),
        ),
        'site' => array(
            array('k' => 'name', 'l' => '事業所の名前', 'req' => 1, 'ph' => '例：見本第一工場', 'w' => 2), array('k' => 'address', 'l' => '所在地', 'w' => 2, 'help' => '画面と調査表に出ます。CSV と AI には出ません'),
            array('k' => 'person', 'l' => 'お客様の現場の担当', 'w' => 3), array('k' => 'every', 'l' => '定期の調査の回数（契約）', 't' => 'select', 'o' => $every, 'w' => 3, 'help' => '会社が契約に合わせて決める値です。空なら期限は「未確認」と出ます'), array('k' => 'start_on', 'l' => '調査を始める日', 't' => 'date', 'w' => 3),
            array('k' => 'next_on', 'l' => '次の調査の予定日', 't' => 'date', 'w' => 3), array('k' => 'next_person', 'l' => '次の担当', 'w' => 3), array('k' => 'state', 'l' => 'いまの状態', 't' => 'select', 'o' => bc_site_states(), 'w' => 3), array('k' => 'end_on', 'l' => '調査が終わった日', 't' => 'date', 'w' => 3),
            array('k' => 'note', 'l' => '現場への連絡（報告・CSV・AI には出ません）', 't' => 'textarea', 'ph' => '例：入る前に受付で名前を書く・白衣と帽子に着替える', 'w' => 1),
        ),
        'area' => array(
            array('k' => 'name', 'l' => '区域の名前', 'req' => 1, 'ph' => '例：包装室', 'w' => 2), array('k' => 'zone', 'l' => '区分', 't' => 'select', 'o' => $no + bc_zones(), 'w' => 3), array('k' => 'sort', 'l' => '回る順番', 't' => 'int', 'ph' => '例：10', 'w' => 3), array('k' => 'note', 'l' => $inn, 'w' => 1),
        ),
        'trap' => array(
            array('k' => 'no', 'l' => '番号', 'req' => 1, 'ph' => '例：L-01', 'w' => 3, 'help' => '本体に貼る番号。けたをそろえると並びがきれいです'), array('k' => 'kind', 'l' => '種類', 't' => 'select', 'o' => $no + bc_trap_kinds(), 'w' => 3), array('k' => 'place', 'l' => '置き場所', 'req' => 1, 'ph' => '例：北側の出入口の内側', 'w' => 3),
            array('k' => 'from_on', 'l' => '置いた日', 't' => 'date', 'req' => 1, 'w' => 3, 'help' => 'この日からあとの調査の対象になります'), array('k' => 'to_on', 'l' => '外した日', 't' => 'date', 'w' => 3, 'help' => '場所を大きく動かすときは、外した日を入れて新しい番号にすると、推移が混ざりません'), array('k' => 'note', 'l' => $inn, 'w' => 1),
        ),
        'limit' => array(
            array('k' => 'per', 'l' => '数え方', 't' => 'select', 'o' => array('' => '（選ぶ）') + bc_pers(), 'req' => 1, 'w' => 3), array('k' => 'kind', 'l' => 'トラップの種類', 't' => 'select', 'o' => array('' => 'どの種類も') + bc_trap_kinds(), 'w' => 3),
            array('k' => 'n', 'l' => '何匹を超えたら', 't' => 'int', 'req' => 1, 'w' => 3, 'help' => 'ちょうどの数は「超えた」に入りません。0 と入れると、1匹から出ます'), array('k' => 'from_on', 'l' => '使い始める日', 't' => 'date', 'req' => 1, 'w' => 3), array('k' => 'to_on', 'l' => '使い終わる日', 't' => 'date', 'w' => 3),
            array('k' => 'agreed', 'l' => 'だれと、いつ決めたか', 'req' => 1, 'ph' => '例：2026-04-01 見本食品 品質管理課と', 'w' => 1, 'help' => '報告に「会社とお客様で決めた基準」として載ります'),
        ),
        'survey' => array(
            array('k' => 'done_on', 'l' => '調べた日', 't' => 'date', 'req' => 1, 'w' => 3), array('k' => 'since', 'l' => '前に回収・交換した日', 't' => 'date', 'w' => 3, 'help' => '捕獲の期間。報告に載ります'), array('k' => 'kind', 'l' => '種類', 't' => 'select', 'o' => bc_survey_kinds(), 'req' => 1, 'w' => 3),
            array('k' => 'person', 'l' => '調べた人', 'req' => 1, 'w' => 3), array('k' => 't_from', 'l' => '始めた時刻', 't' => 'time', 'w' => 3), array('k' => 't_to', 'l' => '終えた時刻', 't' => 'time', 'w' => 3),
            array('k' => 'findings', 'l' => '全体のようす（報告に載ります）', 't' => 'textarea', 'w' => 1), array('k' => 'memo', 'l' => $inn, 'w' => 1),
        ),
        'case' => array(
            array('k' => 'found_on', 'l' => '見つけた日', 't' => 'date', 'req' => 1, 'w' => 3), array('k' => 'what', 'l' => '見つけたこと', 't' => 'textarea', 'req' => 1, 'w' => 1),
            array('g' => 'お客様への知らせ', 'k' => 'told_on', 'l' => '知らせた日', 't' => 'date', 'w' => 3), array('k' => 'told_how', 'l' => '知らせ方・相手', 'w' => 3), array('k' => 'reply', 'l' => 'お客様の返事', 'w' => 3),
            array('g' => '原因', 'k' => 'cause', 'l' => '原因の見立て', 't' => 'select', 'o' => array('' => '（まだ調べていない）') + bc_causes(), 'w' => 3), array('k' => 'cause_text', 'l' => 'そう考えた理由', 'ph' => '例：シャッターの下に1cmほどの隙間', 'w' => 2),
            array('g' => '対策', 'k' => 'who', 'l' => 'する人・頼んだ先', 'ph' => '例：お客様の設備課', 'w' => 3), array('k' => 'plan_on', 'l' => '予定の日', 't' => 'date', 'w' => 3), array('k' => 'done_on', 'l' => '対策が終わった日', 't' => 'date', 'w' => 3), array('k' => 'action', 'l' => 'した対策', 't' => 'textarea', 'w' => 1),
            array('g' => '効果の確かめ', 'k' => 'check_on', 'l' => '確かめた日', 't' => 'date', 'w' => 3), array('k' => 'check_how', 'l' => '確かめ方と結果', 'ph' => '例：次の調査で 2匹（前は12匹）', 'w' => 2, 'help' => '確かめた日と結果が入るまで、「対策がまだ」の一覧に残ります'),
            array('k' => 'memo', 'l' => $inn, 'w' => 1),
        ),
        'chem' => array(
            array('k' => 'used_on', 'l' => '使った日', 't' => 'date', 'req' => 1, 'w' => 3), array('k' => 'person', 'l' => '使った人', 'req' => 1, 'w' => 3), array('k' => 'target', 'l' => '対象の虫など', 'w' => 3),
            array('k' => 'name', 'l' => '薬剤名（製品の名前）', 'req' => 1, 'w' => 2), array('k' => 'cls', 'l' => '製品の表示の区分', 't' => 'select', 'o' => $no + bc_chem_classes(), 'w' => 2, 'help' => '製品のラベルに書いてあるとおりに選びます。使ってよいかは判断しません'),
            array('k' => 'reg', 'l' => '承認番号・登録番号（表示のとおり）', 'w' => 3), array('k' => 'amount', 'l' => '使った量', 't' => 'dec', 'req' => 1, 'w' => 3), array('k' => 'unit', 'l' => '単位', 't' => 'select', 'o' => array('' => '（選ぶ）') + bc_units(), 'req' => 1, 'w' => 3), array('k' => 'dilute', 'l' => 'うすめ方', 'ph' => '例：原液・10倍', 'w' => 3),
            array('k' => 'place', 'l' => '使った場所', 'req' => 1, 'ph' => '例：排水溝の周り', 'w' => 3), array('k' => 'method', 'l' => '使い方', 'ph' => '例：すき間に塗布', 'w' => 3),
            array('k' => 'care', 'l' => '食品・包材・機械を汚さないためにしたこと', 'ph' => '例：製造の終わったあと・機械に覆い・作業後に拭き取り', 'w' => 1), array('k' => 'told_on', 'l' => 'お客様に知らせた日', 't' => 'date', 'w' => 3), array('k' => 'memo', 'l' => $inn, 'w' => 2),
        ),
    );
    return $S[$t];
}

/* ================= データの置き場 ================= */
function bc_sandbox(): string
{
    static $id = null;
    if ($id !== null) return $id;
    $id = '';
    if (!BC_DEMO) return $id;
    $c = (string)($_COOKIE['bc_d'] ?? '');
    if (preg_match('/^[a-f0-9]{16}$/', $c) && is_dir(BC_DATA_DIR . '/demo/' . $c)) $id = $c;
    elseif (preg_match('/bot|crawl|spider|slurp|preview|fetch|curl|python|http|monitor/i', (string)($_SERVER['HTTP_USER_AGENT'] ?? 'bot'))) return $id = '0000000000000000';
    else $id = bin2hex(random_bytes(8));
    if ($id !== $c && PHP_SAPI !== 'cli') setcookie('bc_d', $id, array('expires' => time() + 86400 * 2, 'path' => rtrim(str_replace('\\', '/', dirname(bc_self())), '/') . '/', 'secure' => bc_https(), 'httponly' => true, 'samesite' => 'Lax'));
    return $id;
}
function bc_dir(): string
{
    $d = BC_DATA_DIR . (BC_DEMO ? '/demo/' . bc_sandbox() : '');
    if (!is_dir($d)) {
        mkdir($d, 0700, true);
        if (BC_DEMO) bc_demo_sweep();
    }
    if (!is_file(BC_DATA_DIR . '/.htaccess')) @file_put_contents(BC_DATA_DIR . '/.htaccess', "Require all denied\n");
    return $d;
}
function bc_rmtree(string $d): void
{
    foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: array() as $f) is_dir($f) ? bc_rmtree($f) : @unlink($f);
    @rmdir($d);
}
function bc_demo_sweep(): void { foreach (glob(BC_DATA_DIR . '/demo/*', GLOB_ONLYDIR) ?: array() as $d) if (filemtime($d) < time() - 86400 * 2) bc_rmtree($d); }
function bc_ensure_table(PDO $db, string $table, array $spec, string $extra): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS ' . $table . ' (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at TEXT, updated_at TEXT' . ($extra !== '' ? ', ' . $extra : '') . ')');
    $have = array_column($db->query('PRAGMA table_info(' . $table . ')')->fetchAll(), 'name');
    foreach ($spec as $f) if (!in_array($f['k'], $have, true)) $db->exec('ALTER TABLE ' . $table . ' ADD COLUMN ' . $f['k'] . ' ' . (in_array($f['t'] ?? 'text', array('check', 'int'), true) ? 'INTEGER NOT NULL DEFAULT 0' : "TEXT NOT NULL DEFAULT ''"));
}
function bc_db(): PDO
{
    static $db = null;
    if ($db) return $db;
    $db = new PDO('sqlite:' . bc_dir() . '/kbouchu.sqlite', null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
    $db->exec('PRAGMA busy_timeout=8000'); $db->exec('PRAGMA journal_mode=' . (BC_DEMO ? 'DELETE' : 'WAL')); $db->exec('PRAGMA foreign_keys=ON');
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() !== BC_SCHEMA) bc_tx(fn() => bc_schema($db), $db);
    if (BC_DEMO) { @touch(bc_dir()); if (bc_set('demo') === 'seed') bc_demo_once(); }
    return $db;
}

/** 表を作る・列を足す。ほかの人と同時に開いても1回だけ流れるよう、書き込みの鍵を取ってから確かめる。 */
function bc_schema(PDO $db): void
{
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() === BC_SCHEMA) return;
    $db->exec('CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT)'); $db->exec('CREATE TABLE IF NOT EXISTS onces (k TEXT PRIMARY KEY, at TEXT NOT NULL)');
    bc_ensure_table($db, 'clients', bc_spec('client'), '');
    bc_ensure_table($db, 'sites', bc_spec('site'), 'client_id INTEGER NOT NULL REFERENCES clients(id)');
    bc_ensure_table($db, 'areas', bc_spec('area'), 'site_id INTEGER NOT NULL REFERENCES sites(id)');
    bc_ensure_table($db, 'traps', bc_spec('trap'), 'area_id INTEGER NOT NULL REFERENCES areas(id), plan_id INTEGER NOT NULL DEFAULT 0, px REAL, py REAL');
    $db->exec('CREATE TABLE IF NOT EXISTS species (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL UNIQUE, stop INTEGER NOT NULL DEFAULT 0, created_at TEXT, updated_at TEXT)');
    bc_ensure_table($db, 'limits', bc_spec('limit'), 'site_id INTEGER NOT NULL REFERENCES sites(id), area_id INTEGER NOT NULL DEFAULT 0, species_id INTEGER NOT NULL DEFAULT 0');
    bc_ensure_table($db, 'surveys', bc_spec('survey'), "site_id INTEGER NOT NULL REFERENCES sites(id), area_id INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT '', draft_by TEXT NOT NULL DEFAULT ''");
    // 1台ごとの結果。行が無い＝未調査。counts は種類の番号→匹数。place は調べたときの置き場所の写し
    $db->exec("CREATE TABLE IF NOT EXISTS survey_traps (id INTEGER PRIMARY KEY AUTOINCREMENT, survey_id INTEGER NOT NULL REFERENCES surveys(id), trap_id INTEGER NOT NULL REFERENCES traps(id), st TEXT NOT NULL CHECK (st IN ('zero','n','na')), counts TEXT NOT NULL DEFAULT '{}', note TEXT NOT NULL DEFAULT '', changed INTEGER NOT NULL DEFAULT 0, place TEXT NOT NULL DEFAULT '', created_at TEXT, updated_at TEXT, UNIQUE(survey_id, trap_id))");
    bc_ensure_table($db, 'cases', bc_spec('case'), 'site_id INTEGER NOT NULL REFERENCES sites(id), area_id INTEGER NOT NULL DEFAULT 0, trap_id INTEGER NOT NULL DEFAULT 0, species_id INTEGER NOT NULL DEFAULT 0, survey_id INTEGER');
    bc_ensure_table($db, 'chems', bc_spec('chem'), 'site_id INTEGER NOT NULL REFERENCES sites(id), area_id INTEGER NOT NULL DEFAULT 0');
    $db->exec("CREATE TABLE IF NOT EXISTS reports (id INTEGER PRIMARY KEY AUTOINCREMENT, site_id INTEGER NOT NULL REFERENCES sites(id), ym TEXT NOT NULL, comment TEXT NOT NULL DEFAULT '', draft TEXT NOT NULL DEFAULT '', draft_by TEXT NOT NULL DEFAULT '', sent_on TEXT NOT NULL DEFAULT '', created_at TEXT, updated_at TEXT, UNIQUE(site_id, ym))");
    $db->exec("CREATE TABLE IF NOT EXISTS files (id INTEGER PRIMARY KEY AUTOINCREMENT, owner TEXT NOT NULL, owner_id INTEGER NOT NULL, trap_id INTEGER NOT NULL DEFAULT 0, name TEXT NOT NULL, path TEXT NOT NULL, mime TEXT NOT NULL DEFAULT '', size INTEGER NOT NULL DEFAULT 0, caption TEXT NOT NULL DEFAULT '', pub INTEGER NOT NULL DEFAULT 0, created_at TEXT, updated_at TEXT)");
    foreach (array('s_c ON sites(client_id)', 'a_s ON areas(site_id)', 't_a ON traps(area_id)', 'v_s ON surveys(site_id, done_on)', 'r_t ON survey_traps(trap_id)', 'c_s ON cases(site_id)', 'm_s ON chems(site_id, used_on)', 'l_s ON limits(site_id)', 'f_o ON files(owner, owner_id)') as $x) $db->exec('CREATE INDEX IF NOT EXISTS ' . $x);
    if (!(int)$db->query('SELECT COUNT(*) FROM species')->fetchColumn()) { $q = $db->prepare('INSERT INTO species (name, created_at) VALUES (?, ?)'); foreach (bc_species_init() as $n) $q->execute(array($n, bc_now())); if (BC_DEMO) $db->exec("INSERT OR IGNORE INTO settings VALUES ('demo', 'seed')"); }
    $db->exec('PRAGMA user_version = ' . BC_SCHEMA);
}
/** 書き込みの鍵を先に取ってまとめて書く。途中で投げたら全部もどす。中で重ねて呼んだら、外側に含める。 */
function bc_tx(callable $f, ?PDO $db = null)
{
    static $in = false; $db ??= bc_db(); if ($in) return $f();
    $db->exec('BEGIN IMMEDIATE'); $in = true;
    try { $r = $f(); $db->exec('COMMIT'); return $r; } catch (Throwable $e) { $db->exec('ROLLBACK'); throw $e; } finally { $in = false; }
}
/** 画面を開いたときに付ける印。同じ画面から何度送られても、はじめの1回だけ true になる（bc_tx の中で使う）。 */
function bc_once(): bool
{
    $k = is_string($_POST['once'] ?? null) && preg_match('/^[a-f0-9]{24}$/D', $_POST['once']) ? $_POST['once'] : ''; if ($k === '') return true;
    bc_exec('DELETE FROM onces WHERE at < ?', array(date('Y-m-d H:i:s', time() - 86400 * 7))); $s = bc_db()->prepare('INSERT OR IGNORE INTO onces (k, at) VALUES (?, ?)'); $s->execute(array($k, bc_now())); return $s->rowCount() === 1;
}
function bc_once_field(): string { return '<input type="hidden" name="once" value="' . bin2hex(random_bytes(12)) . '">'; }
/** 新しい行を1つだけ足す。同じ画面の2回目なら 0。 */
function bc_add(string $table, array $v, ?callable $after = null): int { return bc_tx(function () use ($table, $v, $after) { if (!bc_once()) return 0; $id = bc_insert($table, $v); if ($after) $after($id); return $id; }); }
function bc_one(string $sql, array $a = array()): ?array { $s = bc_db()->prepare($sql); $s->execute($a); return $s->fetch() ?: null; }
function bc_all(string $sql, array $a = array()): array { $s = bc_db()->prepare($sql); $s->execute($a); return $s->fetchAll(); }
function bc_exec(string $sql, array $a = array()): void { bc_db()->prepare($sql)->execute($a); }
function bc_count(string $sql, array $a = array()): int { return (int)array_values(bc_one($sql, $a) ?? array(0))[0]; }
function bc_set(string $k, ?string $v = null): string
{
    if ($v !== null) { bc_exec('INSERT INTO settings (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v', array($k, $v)); return $v; }
    return (string)(bc_one('SELECT v FROM settings WHERE k = ?', array($k))['v'] ?? '');
}
function bc_insert(string $table, array $v): int
{
    $v += array('created_at' => bc_now(), 'updated_at' => bc_now());
    bc_exec('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($v)) . ') VALUES (' . implode(', ', array_fill(0, count($v), '?')) . ')', array_values($v));
    return (int)bc_db()->lastInsertId();
}
function bc_update(string $table, int $id, array $v): void
{
    $v['updated_at'] = bc_now();
    bc_exec('UPDATE ' . $table . ' SET ' . implode(', ', array_map(fn($k) => $k . ' = ?', array_keys($v))) . ' WHERE id = ?', array_merge(array_values($v), array($id)));
}
function bc_get(string $table, int $id): ?array { return $id ? bc_one('SELECT * FROM ' . $table . ' WHERE id = ?', array($id)) : null; }
function bc_json(string $s): array { $a = json_decode($s, true); return is_array($a) ? $a : array(); }
/** 「近い」とみる日数など（会社で決める値。法令の値ではない）。戻り値 [初めの値, 下限, 上限, 見出し]。 */
function bc_soon_spec(): array { return array('survey' => array(7, 1, 60, '調査の期限が「近い」とみる日数'), 'contract' => array(60, 1, 180, '契約の終わりが「近い」とみる日数')); }
function bc_soon(string $what): int { [$d, $lo, $hi] = bc_soon_spec()[$what]; $v = (int)bc_set('soon_' . $what); return $v >= $lo && $v <= $hi ? $v : $d; }
/** 虫の種類。番号 => [名前, 使わなくした]。 */
function bc_species(bool $all = true): array { $o = array(); foreach (bc_all('SELECT * FROM species ORDER BY id') as $s) if ($all || !(int)$s['stop']) $o[(int)$s['id']] = array($s['name'], (int)$s['stop']); return $o; }
function bc_sname(int $id): string { return $id ? (string)(bc_get('species', $id)['name'] ?? '？') : '合計'; }

/* ================= 事業所・期限 ================= */
const BC_SSQL = 'SELECT s.*, c.name cname, c.kana ckana FROM sites s JOIN clients c ON c.id = s.client_id';
function bc_sites(int $client = 0): array { return bc_all(BC_SSQL . ($client ? ' WHERE s.client_id = ?' : '') . ' ORDER BY c.kana, c.name, s.name, s.id', $client ? array($client) : array()); }
function bc_site(int $id): ?array { return $id ? bc_one(BC_SSQL . ' WHERE s.id = ?', array($id)) : null; }
function bc_areas(int $site): array { return bc_all('SELECT * FROM areas WHERE site_id = ? ORDER BY sort, id', array($site)); }
const BC_TSQL = 'SELECT t.*, a.name aname, a.site_id, a.sort FROM traps t JOIN areas a ON a.id = t.area_id';
function bc_traps(int $site): array { return bc_all(BC_TSQL . ' WHERE a.site_id = ? ORDER BY a.sort, a.id, t.no, t.id', array($site)); }
function bc_trap(int $id): ?array { return $id ? bc_one(BC_TSQL . ' WHERE t.id = ?', array($id)) : null; }
/** その日に置いてあるか。 */
function bc_live(array $t, string $d): bool { return $t['from_on'] <= $d && ($t['to_on'] === '' || $t['to_on'] >= $d); }
/** 前の定期の調査の日。1台も調べていない記録・AI の下書きは数えない。 */
function bc_last_survey(int $site): string { return (string)(bc_one("SELECT MAX(v.done_on) d FROM surveys v WHERE v.site_id = ? AND v.status = '' AND v.kind = 'teiki' AND EXISTS (SELECT 1 FROM survey_traps r WHERE r.survey_id = v.id AND r.st IN ('zero','n'))", array($site))['d'] ?? ''); }
/** 次の定期の調査の期限。か月の回数は暦の月で数え、前の調査の月から n か月あとの月末。初めては、始める月を1か月目とする。 */
function bc_next_due(string $every, string $last, string $start): string
{
    $e = bc_every()[$every] ?? null; if (!$e || ($last === '' && $start === '')) return '';
    if ($e[1] === 'd') return bc_add_days($last !== '' ? $last : $start, $e[2]);
    return bc_month_end($last !== '' ? bc_add_months(substr($last, 0, 7) . '-01', $e[2]) : bc_add_months(substr($start, 0, 7) . '-01', $e[2] - 1));
}
/** 期限。st=over|near|ok|unknown（未確認）|na（休止・終了）。分からないものは ok にしない。 */
function bc_due(array $s): array
{
    $last = bc_last_survey((int)$s['id']);
    if ($s['state'] !== 'use') return array('st' => 'na', 'date' => '', 'last' => $last, 'why' => bc_site_states()[$s['state']] ?? '');
    $d = bc_next_due((string)$s['every'], $last, (string)$s['start_on']);
    if ($d === '') return array('st' => 'unknown', 'date' => '', 'last' => $last, 'why' => $s['every'] === '' ? '調査の回数が未入力' : '前の調査も、始める日も入っていない');
    $n = bc_days(bc_today(), $d);
    return array('st' => $n < 0 ? 'over' : ($n <= bc_soon('survey') ? 'near' : 'ok'), 'date' => $d, 'last' => $last, 'why' => bc_every()[$s['every']][0] . '・' . ($last !== '' ? '前の調査 ' . $last : '始める日 ' . $s['start_on']));
}

/* ================= 捕獲数 ================= */
/** 期間の調査 × その日に置いてあったトラップ。r_st が null の行は未調査。集計・グラフ・報告は、全部ここから数える。 */
function bc_facts(int $site, string $from, string $to, int $survey = 0): array
{
    $w = $survey ? 'v.id = ?' : "v.site_id = ? AND v.status = '' AND v.done_on BETWEEN ? AND ?";
    return array_map(function ($f) { $f['c'] = $f['r_st'] === 'n' ? array_map('intval', bc_json((string)$f['counts'])) : array(); return $f; },
        bc_all("SELECT v.id vid, v.done_on, t.id tid, t.no, t.kind, t.place, a.id aid, a.name aname, a.zone, r.st r_st, r.counts, r.note r_note, r.changed, r.place r_place FROM surveys v JOIN areas a ON a.site_id = v.site_id AND (v.area_id = 0 OR v.area_id = a.id) JOIN traps t ON t.area_id = a.id AND t.from_on <= v.done_on AND (t.to_on = '' OR t.to_on >= v.done_on) LEFT JOIN survey_traps r ON r.survey_id = v.id AND r.trap_id = t.id WHERE $w ORDER BY v.done_on, v.id, a.sort, a.id, t.no, t.id", $survey ? array($survey) : array($site, $from, $to)));
}
/** 1台の数。調べていない・調べられないなら null（0 ではない）。 */
function bc_val(array $f, int $sp = 0): ?int { return in_array($f['r_st'], array('zero', 'n'), true) ? ($sp ? (int)($f['c'][$sp] ?? 0) : array_sum($f['c'])) : null; }
/** 行のまとまりを数える。total は1台も調べていなければ null。 */
function bc_sum(array $facts, int $sp = 0): array
{
    $o = array('all' => count($facts), 'done' => 0, 'blank' => 0, 'na' => 0, 'total' => null);
    foreach ($facts as $f) { $v = bc_val($f, $sp); if ($v !== null) { $o['done']++; $o['total'] = (int)$o['total'] + $v; } else $o[$f['r_st'] === 'na' ? 'na' : 'blank']++; }
    return $o;
}
/** 数の文字。1台も調べていなければ「未調査」、一部なら残りの台数を添える。 */
function bc_sum_text(array $s): string
{
    if (!$s['all']) return '対象のトラップなし'; $r = implode('・', array_filter(array($s['blank'] ? '未調査 ' . $s['blank'] . '台' : '', $s['na'] ? '調べられない ' . $s['na'] . '台' : ''))); if ($s['total'] === null) return '未調査' . ($s['na'] ? '（' . $r . '）' : '');
    return $s['total'] . '匹（' . $s['done'] . '台を調べた' . ($r !== '' ? '・' . $r : '') . '）';
}
function bc_group(array $facts, string $k): array { $o = array(); foreach ($facts as $f) $o[$f[$k]][] = $f; return $o; }
/** 種類ごとの合計（多い順）。調べた分だけ。 */
function bc_by_species(array $facts): array { $o = array(); foreach ($facts as $f) foreach ($f['c'] as $k => $n) $o[$k] = ($o[$k] ?? 0) + $n; $o = array_filter($o); arsort($o); return $o; }
function bc_counts_text(array $c): string { $o = array(); $sp = bc_species(); foreach ($c as $k => $n) if ($n) $o[] = ($sp[$k][0] ?? '？') . ' ' . $n; return implode('・', $o); }
/** 月ごとの数（終わりの月まで n か月）。調査の無い月・調べたトラップの無い月は v=null。part=未調査か調べられないトラップがあった。 */
function bc_months(int $site, string $ym, int $n = 12, int $area = 0, int $trap = 0, int $sp = 0, ?array $facts = null): array
{
    $from = bc_add_months($ym . '-01', 1 - $n); $facts ??= bc_facts($site, $from, bc_month_end($ym . '-01')); $o = array(); $by = array();
    foreach ($facts as $f) if ((!$area || (int)$f['aid'] === $area) && (!$trap || (int)$f['tid'] === $trap)) $by[substr($f['done_on'], 0, 7)][] = $f;
    for ($i = 0; $i < $n; $i++) { $m = substr(bc_add_months($from, $i), 0, 7); $s = bc_sum($by[$m] ?? array(), $sp); $o[] = array('ym' => $m, 'v' => $s['total'], 'surveys' => count(array_unique(array_column($by[$m] ?? array(), 'vid'))), 'part' => $s['blank'] + $s['na'] > 0) + $s; }
    return $o;
}

/* ================= 管理の基準（会社とお客様が決めた数） ================= */
function bc_limits(int $site, string $on = ''): array { $a = bc_all('SELECT * FROM limits WHERE site_id = ? ORDER BY from_on, id', array($site)); return $on === '' ? $a : array_values(array_filter($a, fn($l) => bc_live($l, $on))); }
function bc_limit_text(array $l): string { $a = (int)$l['area_id'] ? (string)(bc_get('areas', (int)$l['area_id'])['name'] ?? '？') : 'すべての区域'; return $a . '・' . ($l['kind'] !== '' ? bc_trap_kinds()[$l['kind']] . '・' : '') . bc_sname((int)$l['species_id']) . '：' . (bc_pers()[$l['per']] ?? '') . ' ' . $l['n'] . '匹を超えたら'; }
/** 1回の調査で、基準を超えた所。同じ所に2つ以上当たるときは、いちばん小さい基準を出す。未調査は超えたとも、超えていないともしない。 */
function bc_over(array $facts, array $limits): array
{
    $o = array(); $put = function (string $key, array $x) use (&$o) { if (!isset($o[$key]) || $x['n'] < $o[$key]['n']) $o[$key] = $x; };
    foreach ($limits as $l) {
        $sp = (int)$l['species_id']; $in = array_filter($facts, fn($f) => (!(int)$l['area_id'] || (int)$f['aid'] === (int)$l['area_id']) && ($l['kind'] === '' || $f['kind'] === $l['kind'])); $n = (int)$l['n'];
        if ($l['per'] === 'trap') { foreach ($in as $f) { $v = bc_val($f, $sp); if ($v !== null && $v > $n) $put('t' . $f['tid'] . ':' . $sp, array('area_id' => (int)$f['aid'], 'trap_id' => (int)$f['tid'], 'species_id' => $sp, 'got' => $v, 'n' => $n, 'where' => $f['aname'] . ' ' . $f['no'] . '（' . ($f['r_place'] ?: $f['place']) . '）')); } }
        else foreach (bc_group($in, 'aid') as $aid => $g) { $s = bc_sum($g, $sp); if ($s['total'] !== null && $s['total'] > $n) $put('a' . $aid . ':' . $sp, array('area_id' => (int)$aid, 'trap_id' => 0, 'species_id' => $sp, 'got' => $s['total'], 'n' => $n, 'where' => $g[0]['aname'] . ' の合計')); }
    }
    return $o;
}
/** 期間の、基準を超えた所（日付つき）。 */
function bc_over_range(int $site, array $facts): array { $o = array(); foreach (bc_group($facts, 'vid') as $vid => $g) foreach (bc_over($g, bc_limits($site, $g[0]['done_on'])) as $x) $o[] = $x + array('done_on' => $g[0]['done_on'], 'vid' => (int)$vid); return $o; }
function bc_over_text(array $x): string { return bc_sname($x['species_id']) . ' ' . $x['got'] . '匹（決めた基準 ' . $x['n'] . '匹を超えた）'; }

/* ================= 原因と対策 ================= */
/** open=対策がまだ・check=効果の確かめがまだ・done=終わった */
function bc_case_state(array $c): string { return $c['done_on'] === '' || trim((string)$c['action']) === '' ? 'open' : ($c['check_on'] === '' || trim((string)$c['check_how']) === '' ? 'check' : 'done'); }
function bc_case_open(array $c): bool { return bc_case_state($c) !== 'done'; }
function bc_case_touched(array $c): bool { foreach (array('told_on', 'told_how', 'reply', 'cause', 'cause_text', 'who', 'plan_on', 'done_on', 'action', 'check_on', 'check_how', 'memo') as $k) if ((string)$c[$k] !== '') return true; return (bool)bc_files('case', (int)$c['id']); }
function bc_cases(int $site = 0, bool $open = true): array
{
    $r = bc_all('SELECT k.*, s.name sname, s.client_id, c.name cname, a.name aname, t.no tno, t.place tplace FROM cases k JOIN sites s ON s.id = k.site_id JOIN clients c ON c.id = s.client_id LEFT JOIN areas a ON a.id = k.area_id LEFT JOIN traps t ON t.id = k.trap_id' . ($site ? ' WHERE k.site_id = ' . $site : '') . ' ORDER BY k.found_on, k.id'); return $open ? array_values(array_filter($r, 'bc_case_open')) : $r;
}
function bc_case_where(array $c): string { return trim(($c['aname'] ?? '') . ' ' . ($c['tno'] ?? '')) ?: '事業所の全体'; }
/** 調査で基準を超えた所から、対策の記録を作る。同じ所・同じ種類で終わっていないものがあれば、新しく作らず、その続きとする。 */
function bc_sync(int $vid): array
{
    $v = bc_get('surveys', $vid); $msg = array(); if (!$v || $v['status'] !== '') return $msg; $site = (int)$v['site_id'];
    $key = fn(array $c) => ((int)$c['trap_id'] ? 't' . $c['trap_id'] : 'a' . $c['area_id']) . ':' . $c['species_id'];
    $over = bc_over(bc_facts($site, '', '', $vid), bc_limits($site, $v['done_on'])); $mine = array(); $prev = array();
    foreach (bc_all('SELECT * FROM cases WHERE site_id = ? ORDER BY found_on, id', array($site)) as $c) { if ((int)$c['survey_id'] === $vid) $mine[$key($c)] = $c; elseif ($c['survey_id'] !== null && $c['found_on'] <= $v['done_on'] && bc_case_open($c)) $prev[$key($c)] ??= $c; }
    foreach ($over as $k => $x) {
        $t = $x['where'] . '：' . bc_over_text($x);
        if (isset($mine[$k])) { if ($mine[$k]['what'] !== $t || $mine[$k]['found_on'] !== $v['done_on']) bc_update('cases', (int)$mine[$k]['id'], array('what' => $t, 'found_on' => $v['done_on'])); }
        elseif (isset($prev[$k])) $msg[] = $x['where'] . ' の ' . bc_sname($x['species_id']) . ' は、' . $prev[$k]['found_on'] . ' に見つけた記録の続きです（対策か確かめがまだ）。';
        else bc_insert('cases', array('site_id' => $site, 'area_id' => $x['area_id'], 'trap_id' => $x['trap_id'], 'species_id' => $x['species_id'], 'survey_id' => $vid, 'found_on' => $v['done_on'], 'what' => $t));
    }
    foreach ($mine as $k => $c) if (!isset($over[$k])) { if (bc_case_touched($c)) $msg[] = '「' . mb_strimwidth($c['what'], 0, 60, '…') . '」は、いまの数では基準を超えていませんが、対策の記録が入っているので残しています。'; else bc_exec('DELETE FROM cases WHERE id = ?', array((int)$c['id'])); }
    return $msg;
}
/** 基準を足した・直したとき、その日からあとの調査をもう一度あてる。 */
function bc_resync(int $site, string $from): void { foreach (bc_all("SELECT id FROM surveys WHERE site_id = ? AND status = '' AND done_on >= ? ORDER BY done_on, id", array($site, $from)) as $v) bc_sync((int)$v['id']); }

/* ================= 1台ごとの記録 ================= */
/** 送られた1台分を読む。戻り値 [行（未調査なら null）, エラー]。 */
function bc_read_trap($in, string $no): array
{
    $in = is_array($in) ? $in : array(); $s = fn(string $k) => is_string($in[$k] ?? null) ? trim(mb_scrub($in[$k], 'UTF-8')) : ''; $st = $s('st'); $c = array(); $sp = bc_species();
    foreach (is_array($in['c'] ?? null) ? $in['c'] : array() as $k => $n) {
        $n = is_scalar($n) ? trim((string)$n) : ''; if ($n === '' || !isset($sp[(int)$k])) continue; $x = bc_int($n);
        if ($x === null) return array(null, $no . '：' . $sp[(int)$k][0] . '「' . mb_substr($n, 0, 20) . '」は、0 から 99999 までの整数で入れてください。'); if ($x > 0) $c[(int)$k] = $x;
    }
    $note = mb_substr($s('note'), 0, 500); $ch = !empty($in['changed']) ? 1 : 0; ksort($c);
    if ($st !== '' && !isset(bc_marks()[$st])) return array(null, $no . '：結果の値が選ぶ欄にありません。');
    if ($st === '' && ($c || $note !== '' || $ch)) return array(null, $no . '：数かメモが入っていますが、結果を選んでいません。「捕獲なし」「捕獲あり」「調べられない」のどれかを押してください。');
    if ($st === '') return array(null, '');
    if ($st === 'n' && !$c) return array(null, $no . '：「捕獲あり」のときは、種類ごとの数を入れてください。');
    if ($st !== 'n' && $c) return array(null, $no . '：「' . bc_marks()[$st] . '」なのに、数が入っています。');
    if ($st === 'na' && $note === '') return array(null, $no . '：調べられなかった理由を書いてください。');
    return array(array('st' => $st, 'counts' => (string)json_encode((object)$c), 'note' => $note, 'changed' => $ch), '');
}
/** 1台分の中身の印。画面を開いたときと変わったかを比べる。 */
function bc_row_hash(?array $r): string { return $r ? substr(hash('sha256', $r['st'] . '|' . $r['counts'] . '|' . $r['note'] . '|' . (int)$r['changed']), 0, 12) : 'none'; }
function bc_row(int $vid, int $tid): ?array { return bc_one('SELECT * FROM survey_traps WHERE survey_id = ? AND trap_id = ?', array($vid, $tid)); }
function bc_put_row(int $vid, array $t, ?array $new): void
{
    $cur = bc_row($vid, (int)$t['id']);
    if (!$new) { if ($cur) bc_exec('DELETE FROM survey_traps WHERE id = ?', array((int)$cur['id'])); } elseif ($cur) bc_update('survey_traps', (int)$cur['id'], $new); else bc_insert('survey_traps', $new + array('survey_id' => $vid, 'trap_id' => (int)$t['id'], 'place' => $t['place']));
}
function bc_check_survey(array $v, array $site, int $area): string
{
    if ($v['done_on'] > bc_today()) return '調べた日が、今日より後になっています。';
    if ($v['since'] !== '' && $v['since'] > $v['done_on']) return '前に回収・交換した日が、調べた日より後になっています。';
    if ($v['t_from'] !== '' && $v['t_to'] !== '' && $v['t_to'] < $v['t_from']) return '終えた時刻が、始めた時刻より前になっています。';
    if ($v['kind'] === 'teiki' && $area) return '定期の調査は、事業所の全部の区域が対象です。区域をしぼるときは、ほかの種類を選んでください。';
    foreach (bc_traps((int)$site['id']) as $t) if (bc_live($t, $v['done_on'])) return '';
    return 'その日に置いてあるトラップがありません。トラップの「置いた日」を確かめてください。';
}
/** その調査の対象のトラップを、区域ごとに。 */
function bc_survey_traps(array $v): array { $o = array(); foreach (bc_traps((int)$v['site_id']) as $t) if (bc_live($t, $v['done_on']) && (!(int)$v['area_id'] || (int)$v['area_id'] === (int)$t['area_id'])) $o[(int)$t['area_id']][] = $t; return $o; }
/** 未調査の残る調査（60日より前は出さない）。 */
function bc_unfinished(): array { $o = array(); foreach (bc_all("SELECT v.*, s.name sname FROM surveys v JOIN sites s ON s.id = v.site_id WHERE v.status = '' AND v.done_on >= ? ORDER BY v.done_on DESC, v.id DESC", array(bc_add_days(bc_today(), -60))) as $v) { $s = bc_sum(bc_facts(0, '', '', (int)$v['id'])); if ($s['blank']) $o[] = $v + array('blank' => $s['blank'], 'all' => $s['all']); } return $o; }

/* ================= 月次の報告 ================= */
function bc_month(array $site, string $ym): array
{
    $id = (int)$site['id']; $a = $ym . '-01'; $z = bc_month_end($a); $facts = bc_facts($id, $a, $z); $pm = bc_add_months($a, -1); $all = bc_cases($id, false); $in = fn(string $d) => $d !== '' && substr($d, 0, 7) === $ym;
    return array('surveys' => bc_all("SELECT * FROM surveys WHERE site_id = ? AND status = '' AND done_on BETWEEN ? AND ? ORDER BY done_on, id", array($id, $a, $z)), 'facts' => $facts, 'sum' => bc_sum($facts), 'prev' => bc_sum(bc_facts($id, $pm, bc_month_end($pm))), 'over' => bc_over_range($id, $facts),
        'limits' => array_values(array_filter(bc_limits($id), fn($l) => $l['from_on'] <= $z && ($l['to_on'] === '' || $l['to_on'] >= $a))), 'cases' => array_values(array_filter($all, fn($c) => $c['found_on'] <= $z && (bc_case_open($c) || $in($c['found_on']) || $in($c['done_on']) || $in($c['check_on'])))),
        'chems' => bc_chems($id, $a, $z), 'report' => bc_one('SELECT * FROM reports WHERE site_id = ? AND ym = ?', array($id, $ym)));
}
function bc_chems(int $site = 0, string $from = '', string $to = '9999'): array { return bc_all('SELECT m.*, s.name sname, c.name cname, a.name aname FROM chems m JOIN sites s ON s.id = m.site_id JOIN clients c ON c.id = s.client_id LEFT JOIN areas a ON a.id = m.area_id WHERE m.used_on BETWEEN ? AND ?' . ($site ? ' AND m.site_id = ' . $site : '') . ' ORDER BY m.used_on DESC, m.id DESC', array($from, $to)); }
function bc_report_save(int $site, string $ym, array $v): void { bc_tx(function () use ($site, $ym, $v) { $r = bc_one('SELECT id FROM reports WHERE site_id = ? AND ym = ?', array($site, $ym)); $r ? bc_update('reports', (int)$r['id'], $v) : bc_insert('reports', array('site_id' => $site, 'ym' => $ym) + $v); }); }
/** 調査の記録がある月で、送った日がまだ入っていない報告（この月より前だけ）。 */
function bc_unsent(): array { return bc_all("SELECT DISTINCT v.site_id, s.name sname, substr(v.done_on, 1, 7) ym FROM surveys v JOIN sites s ON s.id = v.site_id LEFT JOIN reports r ON r.site_id = v.site_id AND r.ym = substr(v.done_on, 1, 7) WHERE v.status = '' AND substr(v.done_on, 1, 7) < ? AND COALESCE(r.sent_on, '') = '' ORDER BY ym DESC, s.name", array(substr(bc_today(), 0, 7))); }

/* ================= ログイン ================= */
// 入った印は、置いたフォルダ・役割・合言葉のハッシュから作る（同じホストに複数置いても混ざらない・合言葉を変えると入り直し）
function bc_fp(string $role): string { return hash('sha256', BC_HOME . "\0" . $role . "\0" . ($role === 'office' ? (string)BC_PASS : (string)BC_PASS_FIELD)); }
function bc_csrf(): string { if (empty($_SESSION['bc_csrf'])) $_SESSION['bc_csrf'] = bin2hex(random_bytes(16)); return '<input type="hidden" name="csrf" value="' . h($_SESSION['bc_csrf']) . '">'; }
function bc_csrf_ok(): bool { return isset($_SESSION['bc_csrf'], $_POST['csrf']) && is_string($_POST['csrf']) && hash_equals((string)$_SESSION['bc_csrf'], $_POST['csrf']); }
function bc_session_start(): void
{
    session_name('kbouchu_' . substr(hash('sha256', BC_HOME . "\0" . BC_PASS . "\0" . BC_PASS_FIELD), 0, 12));
    ini_set('session.use_strict_mode', '1'); ini_set('session.use_only_cookies', '1');
    session_set_cookie_params(array('lifetime' => 0, 'path' => bc_path(), 'secure' => bc_https(), 'httponly' => true, 'samesite' => 'Lax'));
    session_start();
}
/** 'office'（事務）・'field'（現場）・''（入っていない）。デモは画面で切り替える。 */
function bc_role(): string
{
    if (BC_DEMO) return ($_SESSION['bc_demo_role'] ?? '') === 'field' ? 'field' : 'office';
    foreach (array('office' => (string)BC_PASS, 'field' => (string)BC_PASS_FIELD) as $r => $p) if ($p !== '' && isset($_SESSION['bc_in']) && hash_equals(bc_fp($r), (string)$_SESSION['bc_in'])) return $r;
    return '';
}
function bc_in(): bool { return bc_role() !== ''; }
function bc_office(): bool { return bc_role() === 'office'; }
/** 合言葉から役割を出す。合わなければ ''。 */
function bc_pass_role($p): string
{
    if (!is_string($p) || $p === '') return '';
    if (BC_DEMO) return $p === 'demo' ? bc_role() : '';
    if (BC_PASS !== '' && hash_equals((string)BC_PASS, $p)) return 'office';
    return BC_PASS_FIELD !== '' && hash_equals((string)BC_PASS_FIELD, $p) ? 'field' : '';
}
function bc_post(): bool { return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'; }
function bc_go(string $url): void { header('Location: ' . $url); }
/**
 * 合言葉を試す回数（同じ接続元から10分で10回まちがえるまで）。確かめる前に1回と数え、合っていたら消す。
 * ファイルに鍵を掛けて読み書きするので、同時に何本送られても数え落とさない。false なら止めている。
 */
function bc_gate(string $file): bool
{
    $h = @fopen(bc_dir() . '/' . $file, 'c+'); if (!$h) return false;
    flock($h, LOCK_EX); $now = time(); $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $a = json_decode((string)stream_get_contents($h), true) ?: array();
    foreach ($a as $k => $ts) { $a[$k] = array_values(array_filter((array)$ts, fn($t) => $t > $now - 600)); if (!$a[$k]) unset($a[$k]); }
    $ok = count($a[$ip] ?? array()) < 10; if ($ok) $a[$ip][] = $now;
    ftruncate($h, 0); rewind($h); fwrite($h, (string)json_encode($a)); fflush($h); flock($h, LOCK_UN); fclose($h);
    return $ok;
}
/** 合っていた1回を数えから外す（まちがいの回数は残す）。 */
function bc_gate_ok(string $file): void
{
    $h = @fopen(bc_dir() . '/' . $file, 'c+'); if (!$h) return;
    flock($h, LOCK_EX); $ip = (string)($_SERVER['REMOTE_ADDR'] ?? ''); $a = json_decode((string)stream_get_contents($h), true) ?: array();
    if (!empty($a[$ip])) { array_pop($a[$ip]); if (!$a[$ip]) unset($a[$ip]); }
    ftruncate($h, 0); rewind($h); fwrite($h, (string)json_encode($a)); fflush($h); flock($h, LOCK_UN); fclose($h);
}

/* ================= 画面の共通部品 ================= */
function bc_head(string $title): void
{
    header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff'); header('Referrer-Policy: same-origin'); header('X-Frame-Options: SAMEORIGIN');
    $robots = !BC_DEMO;   // 社内に置く前提なので、デモ以外は検索に出さない
    if ($robots) header('X-Robots-Tag: noindex');
    $c = h(BC_BRAND_COLOR);
    echo '<!doctype html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">'
       . ($robots ? '<meta name="robots" content="noindex">' : '') . '<meta name="color-scheme" content="light only"><meta name="theme-color" content="' . $c . '"><title>' . h($title) . '</title><style>'
       . ':root{--b:' . $c . ';--bd:#2b3f7a;--ink:#1b2329;--mut:#55626c;--line:#dbe1ee;--paper:#f6f8fc;--soft:#e8edf8}'
       . '*{box-sizing:border-box}html,body{overflow-x:hidden;max-width:100%}'
       . 'body{margin:0;background:var(--paper);color:var(--ink);font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","Hiragino Sans","Noto Sans JP",Meiryo,sans-serif;line-height:1.7;-webkit-text-size-adjust:100%}'
       . 'img{max-width:100%}.wrap{max-width:1140px;margin:0 auto;padding:14px}a{color:var(--bd)}'
       . 'header.top{background:#fff;border-bottom:3px solid var(--b)}header.top .wrap{display:flex;align-items:center;gap:10px;padding:9px 14px;flex-wrap:wrap}'
       . 'a.brand{display:flex;align-items:center;gap:8px;color:var(--ink);text-decoration:none;font-weight:900;font-size:16.5px;min-width:0}a.brand img{width:32px;height:36px;object-fit:contain;flex:0 0 auto}a.brand small{display:block;font-size:11px;font-weight:400;color:var(--mut);line-height:1.2}'
       . 'nav.tabs{display:flex;gap:6px;flex-wrap:wrap;margin-left:auto;align-items:center}nav.tabs a{font-size:13px;padding:5px 11px;border:1px solid var(--line);border-radius:99px;text-decoration:none;color:var(--mut);background:#fff;white-space:nowrap}nav.tabs a.on{border-color:var(--b);color:var(--bd);font-weight:800}'
       . '.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:16px;margin:12px 0;min-width:0}'
       . 'h1{font-size:21px;margin:2px 0 8px;line-height:1.4;word-break:break-word}h2{font-size:16.5px;margin:0 0 8px}h3{font-size:15px;margin:12px 0 6px}p{margin:0 0 8px}.mut{color:var(--mut);font-size:13.5px}'
       . '.btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;background:var(--b);color:#fff;border:0;border-radius:12px;padding:11px 18px;font-size:15px;font-weight:800;cursor:pointer;text-decoration:none;font-family:inherit;-webkit-appearance:none}'
       . '.btn.ghost{background:#fff;color:var(--bd);border:2px solid var(--b)}.btn.gray{background:#fff;color:var(--mut);border:2px solid #ccd7de}.btn.sm{font-size:13px;padding:6px 12px;border-radius:9px;white-space:nowrap}'
       . '.lv{display:inline-block;border-radius:7px;padding:1px 9px;font-size:12.5px;font-weight:900;white-space:nowrap}.lv.over,.lv.leak,.lv.trouble,.lv.notfixed,.lv.ng{background:#fdeaea;color:#a11d1d;border:1px solid #eab6b6}.lv.near,.lv.draft,.lv.unknown,.lv.hold{background:#fff4d6;color:#7a5200;border:1px solid #ecd08a}.lv.ok,.lv.fixed{background:#e7f5ea;color:#1c5e2c;border:1px solid #addcb7}.lv.gray,.lv.na{background:#eef0f2;color:#4b5563;border:1px solid #d1d5db}'
       . 'input[type=text],input[type=time],input[type=password],input[type=search],input[type=file],select,textarea{width:100%;font-size:16px;font-family:inherit;border:2px solid var(--line);border-radius:11px;padding:9px 12px;background:#fff;color:var(--ink)}textarea{min-height:80px;line-height:1.7}'
       . 'label.f{display:block;font-size:13px;font-weight:800;margin:10px 0 4px}label.c{display:inline-flex;gap:6px;align-items:flex-start;margin:10px 12px 2px 0;font-size:14.5px;font-weight:700}label.c input{margin-top:6px}.req{color:#b42318}'
       . '.fg{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:0 12px}.fg>*{min-width:0}.w1{grid-column:span 6}.w2{grid-column:span 3}.w3{grid-column:span 2}.fg h3.g{grid-column:span 6;border-top:1px dashed var(--line);padding-top:10px;margin:14px 0 0;color:var(--bd)}'
       . '.grid2{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:12px}.grid2>*{min-width:0}.grid4{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px}.grid4>*{min-width:0}'
       . '.scroll-x{overflow-x:auto;-webkit-overflow-scrolling:touch;max-width:100%}table{border-collapse:collapse;width:100%;font-size:13.5px}th,td{border-bottom:1px solid var(--line);padding:7px 9px;text-align:left;vertical-align:top;word-break:break-word}th{background:#ebeffa;white-space:nowrap;font-size:12.5px}td.n,th.n{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}td.d{white-space:nowrap}'
       . 'dl.meta{display:grid;grid-template-columns:max-content minmax(0,1fr);gap:3px 14px;margin:0;font-size:13.5px}dl.meta dt{color:var(--mut)}dl.meta dd{margin:0;word-break:break-word}'
       . '.stat{background:#fff;border:1px solid var(--line);border-radius:14px;padding:12px 14px;min-width:0;display:block}.stat b{display:block;font-size:24px;line-height:1.2}.stat span{font-size:12.5px;color:var(--mut)}a.stat{text-decoration:none;color:var(--ink)}.stat b.ng{color:#a11d1d}'
       . '.note{background:#fff8e6;border:1px solid #e9c46a;color:#5e4500;border-radius:10px;padding:8px 12px;font-size:13px;margin:10px 0}.info{background:#eef2fb;border:1px solid #bcc8e6;color:#2b3f7a;border-radius:10px;padding:8px 12px;font-size:13px;margin:10px 0}'
       . '.demo{background:#fff8e6;border:1px solid #e3b440;color:#6b4d00;border-radius:10px;padding:8px 12px;font-size:13px;margin:10px 0}.err{background:#fdeaea;border:1px solid #eab6b6;color:#8a2f2f;border-radius:10px;padding:8px 12px;font-size:14px;margin:10px 0}.ok-msg{background:#e7f5ea;border:1px solid #addcb7;color:#1c5e2c;border-radius:10px;padding:8px 12px;font-size:14px;margin:10px 0}'
       . '.bar{display:flex;gap:8px;align-items:center;flex-wrap:wrap}.bar select{width:auto;max-width:100%}.bar input[type=search]{max-width:320px}li{overflow-wrap:anywhere}'
       . '.photos{display:grid;grid-template-columns:repeat(auto-fill,minmax(160px,1fr));gap:10px}.photos figure{margin:0;background:#f5f7fb;border:1px solid var(--line);border-radius:10px;padding:6px}.photos img{width:100%;height:130px;object-fit:cover;border-radius:6px;display:block}.photos figcaption{font-size:12.5px;color:var(--mut);margin-top:4px;word-break:break-all}.photos .pdf{display:flex;align-items:center;justify-content:center;height:130px;background:#fff;border:1px dashed var(--line);border-radius:6px;font-weight:900;color:var(--bd);text-decoration:none}'
       . 'details.box{background:#f8fafd;border:1px solid var(--line);border-radius:12px;padding:10px 14px;margin:8px 0}'
       . '[hidden]{display:none!important}footer{text-align:center;font-size:12px;color:var(--mut);padding:14px 0 calc(26px + env(safe-area-inset-bottom))}footer a{color:var(--mut)}'
       . '@media(max-width:760px){.grid2{grid-template-columns:minmax(0,1fr)}.grid4{grid-template-columns:repeat(2,minmax(0,1fr))}.w2,.w3{grid-column:span 6}nav.tabs{margin-left:0;width:100%}.scroll-x>table{min-width:680px}.scroll-x>table.stack{min-width:0}.stack,.stack tbody,.stack tr,.stack td{display:block}.stack tr:first-child{display:none}.stack tr{border-bottom:1px solid var(--line);padding:8px 0}.stack td{border:0;padding:3px 0}}'
       . '@media print{header.top,.noprint,footer,.demo,.owner-bar{display:none!important}body{background:#fff;font-size:10.5pt}.card{border:0;padding:0;margin:0 0 10px}.wrap{max-width:none;padding:0}th{background:#eee!important;-webkit-print-color-adjust:exact;print-color-adjust:exact}.scroll-x{overflow:visible}}'
       . '</style></head><body>';
}
function bc_top(string $on = ''): void
{
    $tabs = bc_office() ? array('' => 'ホーム', 'sites' => '事業所', 'clients' => 'お客様', 'surveys' => '調査', 'cases' => '原因と対策', 'chems' => '薬剤', 'report' => '月次の報告') : array('' => 'きょうの調査', 'sites' => '事業所', 'surveys' => '調査', 'chems' => '薬剤');
    echo '<header class="top"><div class="wrap"><a class="brand" href="' . h(bc_u()) . '"><img src="kbouchu-mascot.png" width="32" height="36" alt="Kurage"><span>' . BC_NAME . '<small>' . h(BC_ORG_NAME) . (bc_role() === 'field' ? '・現場' : '') . '</small></span></a>';
    if ($on !== 'login') { echo '<nav class="tabs">'; foreach ($tabs as $p => $t) echo '<a class="' . ($p === $on ? 'on' : '') . '" href="' . h(bc_u($p)) . '">' . h($t) . '</a>'; echo '</nav>'; }
    echo '</div></header><div class="wrap">';
    if (BC_DEMO) echo '<div class="demo bar" style="justify-content:space-between"><span>これはデモです。入っているのは架空の会社と工場の見本で、あなた専用です（ほかの人には見えません）。2日たつと消えます。</span><form method="post" action="' . h(bc_u('role')) . '">' . bc_csrf() . '<button class="btn gray sm" name="role" value="' . (bc_office() ? 'field' : 'office') . '">' . (bc_office() ? '現場の画面にする' : '事務の画面に戻す') . '</button></form></div>';
}
/** 画面と印刷の下に必ず出す断り。 */
function bc_disclaimer(): string { return 'この台帳は、調べたトラップの捕獲数などの記録です。食品の安全、駆除の効果、薬剤の選び方と使い方、FSSC22000 などの認証への適合を判定するものではありません。管理の基準は会社とお客様が決めた数で、公の基準ではありません。'; }
function bc_foot(): void
{
    echo '<p class="mut noprint" style="margin-top:16px">' . h(bc_disclaimer()) . (bc_in() ? '確かめる先は <a href="' . h(bc_u('rules')) . '">決まりと出どころ</a> に載せています。' : '') . '</p></div><footer>' . BC_NAME;
    if (bc_in()) echo '　<a href="' . h(bc_u('rules')) . '">決まりと出どころ</a>';
    if (bc_office()) echo '　<a href="' . h(bc_u('settings')) . '">設定</a>';
    if (!BC_DEMO && bc_in()) echo '　<a href="' . h(bc_u('logout')) . '">ログアウト</a>';
    if (BC_DEMO) echo '<p style="margin:6px 0">これはデモです。<a href="./#ref=kbouchu-demo-foot">製品の説明を見る</a></p>';
    echo '</footer><script>document.querySelectorAll("[data-now]").forEach(function(b){b.addEventListener("click",function(){var d=new Date();document.getElementById(b.dataset.now).value=("0"+d.getHours()).slice(-2)+":"+("0"+d.getMinutes()).slice(-2)})});document.querySelectorAll("form[data-once]").forEach(function(f){f.addEventListener("submit",function(e){if(f.dataset.sent){e.preventDefault();return}f.dataset.sent=1});addEventListener("pageshow",function(){delete f.dataset.sent})})</script></body></html>';
}
function bc_404(string $why = '見つかりません', int $code = 404): void { http_response_code($code); bc_head($why . '｜' . BC_NAME); bc_top(''); echo '<div class="card"><h1>' . h($why) . '</h1><a class="btn" href="' . h(bc_u()) . '">はじめの画面へ</a></div>'; bc_foot(); }
function bc_msgs(string $msg, string $err): string { return ($msg !== '' ? '<div class="ok-msg">' . h($msg) . '</div>' : '') . ($err !== '' ? '<div class="err">' . nl2br(h($err)) . '</div>' : ''); }
function bc_tag(string $cls, string $text): string { return '<span class="lv ' . h($cls) . '">' . h($text) . '</span>'; }
function bc_flash(?string $s = null): string { if ($s !== null) { $_SESSION['bc_flash'] = $s; return ''; } $m = (string)($_SESSION['bc_flash'] ?? ''); unset($_SESSION['bc_flash']); return $m; }
function bc_fields(array $spec, array $v): string
{
    $o = '<div class="fg">';
    foreach ($spec as $f) {
        $k = $f['k']; $t = $f['t'] ?? 'text'; $val = (string)($v[$k] ?? ''); $w = 'w' . ($f['w'] ?? 2);
        if (!empty($f['g'])) $o .= '<h3 class="g" data-g="' . h($k) . '">' . h($f['g']) . '</h3>';
        $lab = h($f['l']) . (!empty($f['req']) ? ' <span class="req">*</span>' : ''); $help = !empty($f['help']) ? '<p class="mut" style="margin:2px 0 0">' . h($f['help']) . '</p>' : '';
        if ($t === 'check') { $o .= '<div class="' . $w . '" data-f="' . h($k) . '"><label class="c"><input type="checkbox" id="f_' . h($k) . '" name="' . h($k) . '" value="1"' . ((int)$val ? ' checked' : '') . '> <span>' . $lab . '</span></label>' . $help . '</div>'; continue; }
        $o .= '<div class="' . $w . '" data-f="' . h($k) . '"><label class="f" for="f_' . h($k) . '">' . $lab . '</label>';
        if ($t === 'select' || $t === 'ref') { $o .= '<select id="f_' . h($k) . '" name="' . h($k) . '">'; foreach ($f['o'] ?? array('' => '（なし）') as $ok => $ot) $o .= '<option value="' . h($ok) . '"' . ((string)$ok === $val ? ' selected' : '') . '>' . h($ot) . '</option>'; $o .= '</select>'; }
        elseif ($t === 'textarea') $o .= '<textarea id="f_' . h($k) . '" name="' . h($k) . '">' . h($val) . '</textarea>';
        elseif ($t === 'time') $o .= '<div class="bar"><input type="time" id="f_' . h($k) . '" name="' . h($k) . '" value="' . h($val) . '"><button type="button" class="btn gray sm" data-now="f_' . h($k) . '">いま</button></div>';
        else $o .= '<input type="text" id="f_' . h($k) . '" name="' . h($k) . '" value="' . h($val) . '" placeholder="' . h($f['ph'] ?? ($t === 'date' ? '2026-04-01' : '')) . '"' . ($t === 'dec' ? ' inputmode="decimal"' : ($t === 'int' ? ' inputmode="numeric"' : '')) . ($t === 'date' ? ' autocomplete="off"' : '') . '>';
        $o .= $help . '</div>';
    }
    return $o . '</div>';
}
/** 送られた値を欄の決まりで読む。戻り値は [値, エラー]。読めない値は、黙って空にしない。 */
function bc_read(array $spec, array $src): array
{
    $v = array(); $err = '';
    foreach ($spec as $f) {
        $k = $f['k']; $t = $f['t'] ?? 'text'; $in = $src[$k] ?? ''; $in = is_scalar($in) ? (string)$in : '';
        if ($t === 'check') { $v[$k] = $in !== '' && $in !== '0' ? 1 : 0; continue; }
        $raw = trim(mb_scrub($in, 'UTF-8')); $e = '';
        if (!empty($f['req']) && $raw === '') $e = $f['l'] . ($t === 'select' ? 'を選んでください。' : 'を入れてください。');
        if ($t === 'date' && $raw !== '') { $d = bc_date($raw); if ($d === '') $e = $f['l'] . '「' . mb_substr($raw, 0, 30) . '」は、暦に無いか読めない日付です。2026-04-01 のように入れてください。'; $raw = $d ?: $raw; }
        if ($t === 'time' && $raw !== '') { $x = bc_time($raw); if ($x === null) $e = $f['l'] . '「' . mb_substr($raw, 0, 30) . '」は、読めない時刻です。9:30 のように入れてください。'; $raw = $x ?? $raw; }
        if ($t === 'dec' && $raw !== '') { $x = bc_dec($raw); if ($x === null) $e = $f['l'] . '「' . mb_substr($raw, 0, 30) . '」は、数で入れてください（例 1.5）。'; $raw = $x ?? $raw; }
        if ($t === 'int' && $raw !== '') { $x = bc_int($raw); if ($x === null) $e = $f['l'] . '「' . mb_substr($raw, 0, 30) . '」は、整数で入れてください。'; $raw = $x ?? $raw; }
        if ($t === 'select' && !array_key_exists($raw, $f['o'])) { $e = $f['l'] . 'の値が選ぶ欄にありません。'; $raw = ''; }
        if ($e !== '' && $err === '') $err = $e;
        $v[$k] = $t === 'int' && is_int($raw) ? $raw : mb_substr((string)$raw, 0, $t === 'textarea' ? 4000 : 300);
    }
    return array($v, $err);
}
function bc_h1(string $t, string $btn = ''): string { return '<div class="bar" style="justify-content:space-between"><h1>' . h($t) . '</h1><div class="bar noprint">' . $btn . '</div></div>'; }
function bc_a(string $label, string $p, array $q = array(), string $cls = 'btn ghost sm'): string { return '<a class="' . $cls . '" href="' . h(bc_u($p, $q)) . '">' . h($label) . '</a>'; }
/** $stack=true は、スマホで1行ずつ縦に並べる（押す所が画面の外に出ないように）。 */
function bc_table(array $head, array $rows, string $empty, bool $stack = false): string
{
    if (!$rows) return '<p class="mut">' . h($empty) . '</p>';
    $o = '<div class="scroll-x"><table' . ($stack ? ' class="stack"' : '') . '><tr>'; foreach ($head as $x) $o .= '<th>' . h($x) . '</th>'; $o .= '</tr>';
    foreach ($rows as $r) { $o .= '<tr>'; foreach ($r as $c) $o .= '<td>' . $c . '</td>'; $o .= '</tr>'; }
    return $o . '</table></div>';
}
/** 期限の文字（画面と印刷の両方で使う）。分からないものは「未確認」。 */
function bc_due_text(array $d): string
{
    if ($d['st'] === 'unknown') return '未確認';
    if ($d['st'] === 'na') return $d['why'];
    $n = bc_days(bc_today(), $d['date']); return $d['date'] . '（' . ($n < 0 ? -$n . '日過ぎた' : 'あと' . $n . '日') . '）';
}
function bc_due_cell(array $d): string
{
    if ($d['st'] === 'na') return bc_tag('gray', $d['why']);
    $why = '<br><span class="mut">' . h($d['why']) . '</span>'; if ($d['st'] === 'unknown') return bc_tag('unknown', '未確認') . $why;
    $n = bc_days(bc_today(), $d['date']); return '<b style="white-space:nowrap">' . h($d['date']) . '</b> ' . bc_tag($d['st'], $n < 0 ? -$n . '日過ぎた' : 'あと' . $n . '日') . $why;
}
function bc_un(string $s): string { return $s !== '' ? h($s) : bc_tag('unknown', '未確認'); }
function bc_g(string $k): string { return is_string($_GET[$k] ?? '') ? trim($_GET[$k] ?? '') : ''; }
function bc_p(string $k, int $n = 4000): string { return is_string($_POST[$k] ?? '') ? mb_substr(trim(mb_scrub($_POST[$k] ?? '', 'UTF-8')), 0, $n) : ''; }
function bc_gi(string $k): int { return is_scalar($_GET[$k] ?? 0) ? (int)($_GET[$k] ?? 0) : 0; }
function bc_dup(): void { bc_flash('この記録は、もう保存されています。'); }
function bc_select(string $name, array $opts, string $cur, string $label): string { $o = '<label class="f" for="f_' . $name . '">' . h($label) . '</label><select id="f_' . $name . '" name="' . $name . '">'; foreach ($opts as $k => $t) $o .= '<option value="' . h($k) . '"' . ((string)$k === $cur ? ' selected' : '') . '>' . h($t) . '</option>'; return $o . '</select>'; }
/** 事業所の区域を選ぶ欄の中身。 */
function bc_area_opts(int $site, string $zero): array { $o = array(0 => $zero); foreach (bc_areas($site) as $a) $o[(int)$a['id']] = $a['name']; return $o; }
/** 登録と直しの共通の形。$top は欄の上に足すもの。 */
function bc_edit_form(string $title, array $spec, array $v, string $err, string $del, string $tab, string $lead = '', string $top = '', string $after = ''): void
{
    bc_head($title . '｜' . BC_NAME); bc_top($tab);
    echo '<div class="card"><h1>' . h($title) . '</h1>' . ($lead !== '' ? '<p class="mut">' . h($lead) . '</p>' : '') . bc_msgs('', $err) . '<form method="post" enctype="multipart/form-data" data-once>' . bc_csrf() . bc_once_field() . $top . bc_fields($spec, $v) . $after . '<p style="margin-top:14px"><button class="btn" name="save" value="1">保存する</button></p></form>'
       . ($del !== '' ? '<form method="post" onsubmit="return confirm(\'消します。元に戻せません。よろしいですか？\')">' . bc_csrf() . '<button class="btn gray sm" name="del" value="1">' . h($del) . '</button></form>' : '') . '</div>';
}
/* ----- 写真・図面・書類 ----- */
function bc_files(string $owner, int $id, bool $pub = false): array { return bc_all('SELECT * FROM files WHERE owner = ? AND owner_id = ?' . ($pub ? ' AND pub = 1' : '') . ' ORDER BY id', array($owner, $id)); }
/** 写真を読み直して書き出す。スマホの写真に入っている撮影の場所（GPS）などの情報は、ここで落ちる。長い辺は 1600px まで。戻り値はエラーの言葉。 */
function bc_photo_write(string $src, string $mime, string $dst): string
{
    $s = @getimagesize($src); if (!$s || $s[0] < 1 || $s[1] < 1) return '写真を読めませんでした。';
    if ($s[0] * $s[1] > 50000000) return '写真の画素数が大きすぎます（5,000万画素まで）。';
    @ini_set('memory_limit', '512M'); $im = $mime === 'image/png' ? @imagecreatefrompng($src) : @imagecreatefromjpeg($src); if (!$im) return '写真を読めませんでした。';
    $o = 1; if ($mime === 'image/jpeg' && function_exists('exif_read_data')) $o = (int)((@exif_read_data($src) ?: array())['Orientation'] ?? 1);
    $k = min(1, 1600 / max($s[0], $s[1])); $w = max(1, (int)round($s[0] * $k)); $h = max(1, (int)round($s[1] * $k));
    $n = imagecreatetruecolor($w, $h); imagefill($n, 0, 0, imagecolorallocate($n, 255, 255, 255)); imagecopyresampled($n, $im, 0, 0, 0, 0, $w, $h, $s[0], $s[1]); imagedestroy($im);
    $deg = array(3 => 180, 6 => -90, 8 => 90)[$o] ?? 0; if ($deg) { $r = imagerotate($n, $deg, 0); if ($r) $n = $r; }
    return imagejpeg($n, $dst, 82) ? '' : '写真を置けませんでした。';
}
/** アップロードされたファイルを置く。写真と図面は JPEG に書き直す。PDF は事業所の書類だけ。戻り値はエラーの言葉（'' なら置けた・送られていない）。 */
function bc_save_file(string $owner, int $id, array $f, string $caption = '', int $pub = 0, int $trap = 0): string
{
    if (($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return '';
    if ($f['error'] !== UPLOAD_ERR_OK) return 'ファイルを受け取れませんでした（大きすぎる可能性があります）。';
    $max = (BC_DEMO ? 3 : (int)BC_FILE_MAX_MB) * 1024 * 1024; if ($f['size'] > $max) return 'ファイルは ' . ($max / 1048576) . 'MB までです。';
    $pdf = $owner === 'site'; $head = (string)file_get_contents($f['tmp_name'], false, null, 0, 8); $dir = bc_dir() . '/files'; if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $mime = str_starts_with($head, "\xFF\xD8\xFF") ? 'image/jpeg' : ($head === "\x89PNG\r\n\x1A\n" ? 'image/png' : ($pdf && str_starts_with($head, '%PDF-') ? 'application/pdf' : ''));
    if ($mime === '') return $pdf ? 'ファイルは PDF・JPEG・PNG を選んでください。' : ($owner === 'plan' ? '図面は JPEG か PNG を選んでください（PDF の図面は、画像にしてから足します）。' : '写真は JPEG か PNG を選んでください。');
    $name = bin2hex(random_bytes(12)) . ($mime === 'application/pdf' ? '.pdf' : '.jpg');
    if ($mime === 'application/pdf') { if (!copy($f['tmp_name'], $dir . '/' . $name)) return 'ファイルを置けませんでした。'; }
    else { $e = bc_photo_write($f['tmp_name'], $mime, $dir . '/' . $name); if ($e !== '') return $e; $mime = 'image/jpeg'; }
    bc_insert('files', array('owner' => $owner, 'owner_id' => $id, 'trap_id' => $trap, 'name' => mb_substr(basename((string)$f['name']), 0, 120), 'path' => $name, 'mime' => $mime, 'size' => (int)filesize($dir . '/' . $name), 'caption' => mb_substr(trim(mb_scrub($caption, 'UTF-8')), 0, 120), 'pub' => $pub));
    return '';
}
/** 複数のファイル（name="photo[]"）をまとめて置く。 */
function bc_save_files(string $owner, int $id, array $files, string $cap, int $pub, int $trap = 0): string
{
    if (!isset($files['name']) || !is_array($files['name'])) return ''; $errs = array();
    foreach (array_keys($files['name']) as $i) { $e = bc_save_file($owner, $id, array('name' => $files['name'][$i], 'tmp_name' => $files['tmp_name'][$i], 'error' => $files['error'][$i], 'size' => $files['size'][$i]), $cap, $pub, $trap); if ($e !== '') $errs[] = $e; }
    return implode(' ', array_unique($errs));
}
function bc_delete_files(string $owner, int $id): void { foreach (bc_files($owner, $id) as $f) @unlink(bc_dir() . '/files/' . basename((string)$f['path'])); bc_exec('DELETE FROM files WHERE owner = ? AND owner_id = ?', array($owner, $id)); }
/** 送る前に、スマホの中で写真を小さくする（電波の弱い所でも送れるように）。できない端末では、そのまま送る。 */
function bc_shrink_js(): string
{
    return '<script>document.querySelectorAll("input[type=file][data-shrink]").forEach(function(el){el.addEventListener("change",async function(){if(el.dataset.busy||!window.createImageBitmap||!window.DataTransfer)return;var f=el.closest("form"),bs=f.querySelectorAll("button"),n=el.parentNode.querySelector(".shr");el.dataset.busy=1;bs.forEach(function(b){b.disabled=true});n.textContent="写真を準備しています…";try{var dt=new DataTransfer();for(var x of el.files){if(!/^image\/(jpeg|png)$/.test(x.type)){dt.items.add(x);continue}try{var b=await createImageBitmap(x,{imageOrientation:"from-image"}),k=Math.min(1,1600/Math.max(b.width,b.height)),c=document.createElement("canvas");c.width=Math.round(b.width*k);c.height=Math.round(b.height*k);var g=c.getContext("2d");g.fillStyle="#fff";g.fillRect(0,0,c.width,c.height);g.drawImage(b,0,0,c.width,c.height);var y=await new Promise(function(r){c.toBlob(r,"image/jpeg",0.82)});dt.items.add(y?new File([y],x.name.replace(/\.\w+$/,"")+".jpg",{type:"image/jpeg"}):x)}catch(e){dt.items.add(x)}}el.files=dt.files}catch(e){}n.textContent=el.files.length+" 枚";bs.forEach(function(b){b.disabled=false});delete el.dataset.busy})})</script>';
}
function bc_file_caption(array $f): string { $t = (int)$f['trap_id'] ? bc_trap((int)$f['trap_id']) : null; return trim(($t ? $t['aname'] . ' ' . $t['no'] . ' ' : '') . $f['caption']); }
function bc_files_block(string $owner, int $id): string
{
    $fs = bc_files($owner, $id); if (!$fs) return '<p class="mut">まだありません。</p>'; $o = '<div class="photos">'; $rep = in_array($owner, array('survey', 'case'), true);
    foreach ($fs as $f) {
        $u = h(bc_u('file', array('id' => $f['id']))); $pdf = $f['mime'] === 'application/pdf'; $n = h(bc_file_caption($f) ?: ($pdf ? $f['name'] : '写真 ' . $f['id']));
        $o .= '<figure><a ' . ($pdf ? 'class="pdf" ' : '') . 'href="' . $u . '" target="_blank" rel="noopener">' . ($pdf ? 'PDF' : '<img src="' . $u . '" alt="' . $n . '" loading="lazy">') . '</a><figcaption>' . $n . ($rep ? '<br>' . bc_tag((int)$f['pub'] ? 'ok' : 'gray', (int)$f['pub'] ? '報告に載せる' : '社内だけ') : '') . '</figcaption>';
        if (bc_office()) $o .= '<form method="post" class="bar" action="' . h(bc_u('file_edit', array('id' => $f['id']))) . '">' . bc_csrf() . ($rep ? '<button class="btn gray sm" name="pub" value="' . ((int)$f['pub'] ? 0 : 1) . '">' . ((int)$f['pub'] ? '社内だけにする' : '報告に載せる') . '</button>' : '') . '<button class="btn gray sm" name="del" value="1" onclick="return confirm(\'このファイルを消します。元に戻せません。\')">消す</button></form>';
        $o .= '</figure>';
    }
    return $o . '</div>';
}
function bc_photo_input(string $extra = ''): string { return '<h3 class="g" style="margin-top:14px">写真</h3><div><input type="file" name="photo[]" multiple accept="image/jpeg,image/png" data-shrink aria-label="写真"><p class="mut shr" style="margin:4px 0"></p></div><p class="mut">人の顔・製造の中身・ほかの会社の名前が写っていないか確かめてください。撮った場所の情報（GPS）は、保存のときに落とします。</p>' . $extra . '<input type="text" name="cap" placeholder="写真の説明（例：粘着シートのようす）" aria-label="写真の説明"><label class="c"><input type="checkbox" name="pub" value="1"> <span>この写真を報告に載せる</span></label>'; }

/* ================= 入口 ================= */
/** 現場の合言葉で開ける画面。ここに無い画面（お客様・基準・報告・CSV・設定など）は、サーバー側で断る。 */
function bc_field_pages(): array { return array('', 'sites', 'site', 'survey_new', 'survey', 'survey_edit', 'area_in', 'surveys', 'map', 'trap', 'chems', 'chem_edit', 'file', 'print', 'rules', 'role'); }
if (PHP_SAPI !== 'cli' || getenv('BC_WEB_TEST')) {
    if (($_GET['api'] ?? '') === 'mcp') { bc_api_mcp(); exit; }
    bc_session_start();
    $p = is_string($_GET['p'] ?? '') ? (string)($_GET['p'] ?? '') : ''; $id = bc_gi('id');
    if ($p === 'logout') { $_SESSION = array(); session_regenerate_id(true); bc_go(bc_u()); exit; }
    if ($p === 'login' || !bc_in()) { bc_page_login(); exit; }
    if (bc_post() && !$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) { bc_404('送った写真が大きすぎて、受け取れませんでした。枚数を減らして、もう一度送ってください（記録は保存されていません）', 413); exit; }
    if (bc_post() && !bc_csrf_ok()) { bc_404('画面が古くなっています。前の画面を開き直して、もう一度送ってください', 400); exit; }
    $pages = array('' => 'home', 'role' => 'role'); foreach (array('clients', 'client', 'client_edit', 'sites', 'site', 'site_edit', 'area_edit', 'trap', 'trap_edit', 'limit_edit', 'map', 'survey_new', 'survey', 'survey_edit', 'area_in', 'surveys', 'due', 'trend', 'cases', 'case_edit', 'chems', 'chem_edit', 'report', 'import', 'csv', 'print', 'file', 'file_edit', 'settings', 'rules') as $x) $pages[$x] = $x;
    if (!isset($pages[$p]) || ($p === 'role' && !BC_DEMO)) bc_404();
    elseif (!bc_office() && !in_array($p, bc_field_pages(), true)) bc_404('この画面は、事務の合言葉で入ったときだけ開けます', 403);
    else ('bc_page_' . $pages[$p])($id);
    exit;
}

function bc_page_role(): void { if (bc_post()) $_SESSION['bc_demo_role'] = ($_POST['role'] ?? '') === 'field' ? 'field' : 'office'; bc_go(bc_u()); }
function bc_page_login(): void
{
    $err = '';
    if (bc_post()) {
        if (!bc_gate('login_fail.json')) { http_response_code(429); $err = '合言葉の間違いが続いたため、しばらく止めています。10分ほどたってから入ってください。'; }
        elseif (($r = bc_pass_role($_POST['pass'] ?? null)) !== '') { bc_gate_ok('login_fail.json'); session_regenerate_id(true); $_SESSION = array('bc_in' => bc_fp($r)); bc_go(bc_u()); return; }
        else { $err = BC_PASS === '' ? '合言葉（BC_PASS）が設定されていません。kbouchu_config.php に書いてください。' : '合言葉が違います。'; usleep(400000); }
    }
    bc_head('ログイン｜' . BC_NAME); bc_top('login');
    echo '<div class="card" style="max-width:440px;margin:30px auto"><h1>ログイン</h1>' . bc_msgs('', $err) . '<form method="post" action="' . h(bc_u('login')) . '"><label class="f" for="pass">合言葉</label><input type="password" id="pass" name="pass" autocomplete="current-password"><p style="margin-top:12px"><button class="btn">入る</button></p></form></div>';
    bc_foot();
}
function bc_slink(array $s, string $id = 'id', string $n = 'name'): string { return '<a href="' . h(bc_u('site', array('id' => $s[$id]))) . '"><b>' . h($s[$n]) . '</b></a>'; }
function bc_start(int $site): string { return bc_a('調査を始める', 'survey_new', array('site' => $site), 'btn sm'); }

function bc_page_home(): void
{
    $of = bc_office(); $n = array('over' => 0, 'near' => 0, 'unknown' => 0); $soon = array(); $ord = array('over' => 0, 'near' => 1, 'unknown' => 2); $t = bc_today(); $ss = bc_sites(); $plan = array();
    foreach ($ss as $s) { $d = bc_due($s); if (isset($n[$d['st']])) { $n[$d['st']]++; $soon[] = array($ord[$d['st']], $d['date'], $s, $d); } if ($s['state'] === 'use' && $s['next_on'] !== '' && $s['next_on'] <= $t && $s['next_on'] > $d['last']) $plan[] = $s; }
    usort($soon, fn($a, $b) => array($a[0], $a[1]) <=> array($b[0], $b[1])); $cs = bc_cases(); $un = bc_unfinished();
    bc_head(($of ? 'ホーム' : 'きょうの調査') . '｜' . BC_NAME); bc_top(''); echo bc_msgs(bc_flash(), '') . bc_h1($of ? 'きょうの確認' : 'きょうの調査　' . $t, $of ? bc_a('トラップを CSV で入れる', 'import') : '');
    $st = fn(string $p, int $x, string $l, bool $ng) => ($of ? '<a class="stat" href="' . h(bc_u($p)) . '">' : '<span class="stat">') . '<b' . ($ng && $x ? ' class="ng"' : '') . '>' . $x . '</b><span>' . h($l) . '</span>' . ($of ? '</a>' : '</span>');
    echo '<div class="grid4">' . $st('due', $n['over'], '期限を過ぎた調査', true) . $st('due', $n['near'], '期限が近い調査', false) . $st('cases', count($cs), '対策か確かめがまだ', true) . $st('surveys', count($un), '未調査のトラップが残る調査', true) . '</div>';
    if (!$ss) echo '<div class="info">はじめに、お客様 → 事業所 → 区域 → トラップの順に入れます。トラップが多いときは CSV でまとめて入れられます。</div>';
    echo '<div class="card"><h2>きょうまでの予定（まだ調べていない）</h2>' . bc_table(array('予定の日', '事業所', '担当', ''), array_map(fn($s) => array('<b style="white-space:nowrap">' . h($s['next_on']) . '</b>' . ($s['next_on'] < $t ? ' ' . bc_tag('over', '過ぎた') : ''), bc_slink($s) . '<br><span class="mut">' . h($s['cname']) . '</span>', h($s['next_person']) ?: bc_tag('unknown', '未定'), bc_start((int)$s['id'])), $plan), 'きょうまでの予定で、まだのものはありません。', true) . '</div>';
    if ($un) echo '<div class="card"><h2>未調査のトラップが残っている調査</h2>' . bc_table(array('調べた日', '事業所', '残り', ''), array_map(fn($v) => array(h($v['done_on']), h($v['sname']), bc_tag('unknown', '未調査 ' . $v['blank'] . '台') . ' <span class="mut">／' . $v['all'] . '台</span>', bc_a('続きを入れる', 'survey', array('id' => $v['id']), 'btn sm')), array_slice($un, 0, 10)), '', true) . '</div>';
    if ($of) {
        $dr = bc_all("SELECT v.*, s.name sname FROM surveys v JOIN sites s ON s.id = v.site_id WHERE v.status = 'draft' ORDER BY v.id DESC"); $rd = bc_all("SELECT r.*, s.name sname FROM reports r JOIN sites s ON s.id = r.site_id WHERE r.draft <> '' ORDER BY r.id DESC");
        if ($dr || $rd) {
            echo '<div class="card"><h2>AI の下書き（まだ記録になっていません）</h2><ul>';
            foreach ($dr as $r) echo '<li><a href="' . h(bc_u('survey', array('id' => $r['id']))) . '">' . h($r['done_on'] . ' 調査の記録：' . $r['sname']) . '</a> <span class="mut">' . h($r['draft_by']) . '</span></li>';
            foreach ($rd as $r) echo '<li><a href="' . h(bc_u('report', array('site' => $r['site_id'], 'ym' => $r['ym']))) . '">' . h($r['ym'] . ' 月次の報告のひとこと：' . $r['sname']) . '</a> <span class="mut">' . h($r['draft_by']) . '</span></li>'; echo '</ul></div>';
        }
        $al = array(); foreach ($cs as $c) { if ($c['told_on'] === '') $al[] = array('お客様に知らせた日が入っていません：' . $c['sname'] . ' ' . mb_strimwidth($c['what'], 0, 70, '…'), 'case_edit', array('id' => $c['id'])); if ($c['done_on'] === '' && $c['plan_on'] !== '' && $c['plan_on'] < $t) $al[] = array('対策の予定の日を過ぎています：' . $c['sname'] . ' ' . bc_case_where($c) . '（' . $c['plan_on'] . '）', 'case_edit', array('id' => $c['id'])); }
        foreach (bc_unsent() as $r) $al[] = array($r['ym'] . ' の報告を送った日が入っていません：' . $r['sname'], 'report', array('site' => $r['site_id'], 'ym' => $r['ym']));
        foreach ($ss as $s) if ($s['state'] === 'use' && !bc_limits((int)$s['id'], $t)) $al[] = array('管理の基準が決まっていません：' . $s['name'] . '（超えた所の一覧が出ません）', 'site', array('id' => $s['id']));
        foreach (bc_all("SELECT c.* FROM clients c WHERE c.contract_to <> '' AND EXISTS (SELECT 1 FROM sites s WHERE s.client_id = c.id AND s.state <> 'end')") as $c) { $x = bc_days($t, $c['contract_to']); if ($x <= bc_soon('contract')) $al[] = array('契約の終わり ' . $c['contract_to'] . ($x < 0 ? '（過ぎています）' : '（あと' . $x . '日）') . '：' . $c['name'], 'client', array('id' => $c['id'])); }
        if ($al) { echo '<div class="card"><h2>確かめること</h2><ul>'; foreach (array_slice($al, 0, 15) as $x) echo '<li><a href="' . h(bc_u($x[1], $x[2])) . '">' . h($x[0]) . '</a></li>'; echo '</ul>' . (count($al) > 15 ? '<p class="mut">ほか ' . (count($al) - 15) . ' 件</p>' : '') . '</div>'; }
        if ($cs) echo '<div class="card"><h2>基準を超えた所など（対策か確かめがまだ）</h2>' . bc_case_table(array_slice($cs, 0, 8), true) . (count($cs) > 8 ? '<p>' . bc_a('全部を見る（' . count($cs) . ' 件）', 'cases') . '</p>' : '') . '</div>';
    }
    echo '<div class="card"><h2>期限を過ぎた・近い・未確認の調査</h2>' . bc_table(array('事業所', 'お客様', '期限', ''), array_map(fn($x) => array(bc_slink($x[2]), h($x[2]['cname']), bc_due_cell($x[3]), bc_start((int)$x[2]['id'])), array_slice($soon, 0, 20)), '期限を過ぎた・近い・未確認の調査はありません。', true) . '</div>';
    bc_foot();
}
function bc_case_table(array $a, bool $who): string
{
    return bc_table(array_merge(array('見つけた日'), $who ? array('事業所') : array(), array('所・見つけたこと', '原因の見立て', '対策と確かめ')), array_map(function ($c) use ($who) {
        $st = bc_case_state($c); $n = $st !== 'done';
        return array_merge(array('<span style="white-space:nowrap">' . h($c['found_on']) . '</span>' . ($n ? '<br><span class="mut">' . bc_days($c['found_on'], bc_today()) . '日前</span>' : '')), $who ? array(bc_slink($c, 'site_id', 'sname') . '<br><span class="mut">' . h($c['cname']) . '</span>') : array(),
            array('<b>' . h(bc_case_where($c)) . '</b><br>' . h(mb_strimwidth($c['what'], 0, 160, '…')) . '<br>' . ($c['told_on'] !== '' ? '<span class="mut">お客様へ ' . h($c['told_on']) . '</span>' : bc_tag('unknown', 'お客様へまだ')), $c['cause'] !== '' ? h(bc_causes()[$c['cause']]) . '<br><span class="mut">' . h($c['cause_text']) . '</span>' : bc_tag('unknown', 'まだ調べていない'),
                bc_tag(array('open' => 'over', 'check' => 'near', 'done' => 'ok')[$st], array('open' => '対策がまだ', 'check' => '確かめがまだ', 'done' => '終わった ' . $c['check_on'])[$st]) . ($c['action'] !== '' ? '<br>' . h($c['done_on'] . ' ' . mb_strimwidth($c['action'], 0, 80, '…')) : ($c['plan_on'] !== '' ? '<br>予定 ' . h($c['plan_on'] . ' ' . $c['who']) : '')) . (bc_office() ? '<br>' . bc_a($n ? '原因と対策を入れる' : '開く', 'case_edit', array('id' => $c['id'])) : ''))); }, $a), '対策か確かめがまだの記録はありません。', true);
}

/* ----- お客様 ----- */
function bc_page_clients(): void
{
    $q = bc_g('q'); $a = bc_all('SELECT * FROM clients' . ($q !== '' ? ' WHERE name LIKE ? OR kana LIKE ?' : '') . ' ORDER BY kana, name', $q !== '' ? array("%$q%", "%$q%") : array());
    bc_head('お客様｜' . BC_NAME); bc_top('clients'); echo bc_msgs(bc_flash(), '') . bc_h1('お客様', bc_a('お客様を足す', 'client_edit', array(), 'btn sm') . bc_a('CSV', 'csv', array('t' => 'clients'))) . '<form class="bar"><input type="hidden" name="p" value="clients"><input type="search" name="q" value="' . h($q) . '" placeholder="名前・ふりがな"><button class="btn sm">探す</button></form><div class="card">';
    echo bc_table(array('お客様', '事業所', '契約の終わり'), array_map(fn($c) => array('<a href="' . h(bc_u('client', array('id' => $c['id']))) . '"><b>' . h($c['name']) . '</b></a><br><span class="mut">' . h($c['contract']) . '</span>', implode('<br>', array_map('bc_slink', bc_sites((int)$c['id']))) ?: '—', bc_un($c['contract_to'])), $a), 'お客様はまだありません。', true) . '</div>'; bc_foot();
}
function bc_page_client(int $id): void
{
    $c = bc_get('clients', $id); if (!$c) { bc_404('お客様が見つかりません'); return; }
    bc_head($c['name'] . '｜' . BC_NAME); bc_top('clients'); echo bc_msgs(bc_flash(), '') . bc_h1($c['name'], bc_a('直す', 'client_edit', array('id' => $id)) . bc_a('事業所を足す', 'site_edit', array('client' => $id), 'btn sm'));
    echo '<div class="card"><dl class="meta"><dt>担当・連絡先</dt><dd>' . h(implode('　', array_filter(array($c['person'], $c['tel'], $c['email'], $c['address']), 'strlen'))) . '</dd><dt>報告の送り方</dt><dd>' . bc_un(bc_send_ways()[$c['send']] ?? '') . '</dd><dt>契約の中身</dt><dd>' . bc_un($c['contract']) . '</dd><dt>契約の期間</dt><dd>' . bc_un($c['contract_from']) . ' 〜 ' . bc_un($c['contract_to']) . '</dd><dt>社内のメモ</dt><dd>' . nl2br(h($c['note'])) . '</dd></dl></div><div class="card"><h2>事業所</h2>' . bc_site_table(bc_sites($id)) . '</div>'; bc_foot();
}
function bc_page_client_edit(int $id): void
{
    $c = $id ? bc_get('clients', $id) : array(); if ($c === null) { bc_404('お客様が見つかりません'); return; } $err = ''; $v = $c; $s = bc_spec('client');
    if (bc_post() && isset($_POST['del']) && $id) {
        if (bc_count('SELECT COUNT(*) FROM sites WHERE client_id = ?', array($id))) $err = '事業所のあるお客様は消せません。先に事業所を消してください。'; else { bc_exec('DELETE FROM clients WHERE id = ?', array($id)); bc_flash('お客様を消しました。'); bc_go(bc_u('clients')); return; }
    } elseif (bc_post()) {
        [$v, $err] = bc_read($s, $_POST); if ($err === '' && $v['contract_from'] !== '' && $v['contract_to'] !== '' && $v['contract_to'] < $v['contract_from']) $err = '契約の終わりが、始まりより前になっています。';
        if ($err === '') { if ($id) bc_update('clients', $id, $v); elseif (!($id = bc_add('clients', $v))) { bc_dup(); bc_go(bc_u('clients')); return; } bc_flash('保存しました。'); bc_go(bc_u('client', array('id' => $id))); return; }
    }
    bc_edit_form($id ? 'お客様を直す' : 'お客様を足す', $s, $v, $err, $id ? 'お客様を消す' : '', 'clients'); bc_foot();
}

/* ----- 事業所 ----- */
function bc_site_table(array $ss): string
{
    return bc_table(array('事業所', 'トラップ', '次の期限', ''), array_map(function ($s) { $n = count(array_filter(bc_traps((int)$s['id']), fn($t) => bc_live($t, bc_today()))); return array(bc_slink($s) . '<br><span class="mut">' . h($s['cname']) . '</span>', $n . '台', bc_due_cell(bc_due($s)) . ($s['next_on'] !== '' ? '<br><span class="mut">予定 ' . h($s['next_on'] . ' ' . $s['next_person']) . '</span>' : ''), $s['state'] === 'use' ? bc_start((int)$s['id']) : ''); }, $ss), '事業所はまだありません。', true);
}
function bc_page_sites(): void
{
    $q = bc_g('q'); $end = bc_g('f') === 'end'; $ss = array_values(array_filter(bc_sites(), fn($s) => ($q === '' || mb_stripos($s['name'] . ' ' . $s['cname'] . ' ' . $s['ckana'] . ' ' . $s['address'], $q) !== false) && ($s['state'] === 'use') !== $end));
    bc_head('事業所｜' . BC_NAME); bc_top('sites'); echo bc_msgs(bc_flash(), '') . bc_h1('事業所', bc_office() ? bc_a('期限の一覧', 'due') . bc_a('トラップを CSV で入れる', 'import') : '') . '<form class="bar"><input type="hidden" name="p" value="sites"><input type="search" name="q" value="' . h($q) . '" placeholder="事業所・お客様・所在地"><select name="f" aria-label="状態"><option value="">調査中</option><option value="end"' . ($end ? ' selected' : '') . '>休止中・終了</option></select><button class="btn sm">探す</button></form><div class="card">' . bc_site_table($ss) . '</div>'; bc_foot();
}
function bc_page_due(): void
{
    $ord = array('over' => 0, 'near' => 1, 'unknown' => 2, 'ok' => 3); $o = array(); foreach (bc_sites() as $s) { $d = bc_due($s); if (isset($ord[$d['st']])) $o[] = array($ord[$d['st']], $d['date'], $s, $d); } usort($o, fn($a, $b) => array($a[0], $a[1]) <=> array($b[0], $b[1]));
    bc_head('期限の一覧｜' . BC_NAME); bc_top('sites'); echo bc_h1('調査の期限の一覧', bc_a('CSV に書き出す', 'csv', array('t' => 'sites'))) . '<div class="card">' . bc_table(array('事業所', 'お客様', '期限', '予定', ''), array_map(fn($x) => array(bc_slink($x[2]), h($x[2]['cname']), bc_due_cell($x[3]), h(trim($x[2]['next_on'] . ' ' . $x[2]['next_person'])) ?: '—', bc_start((int)$x[2]['id'])), $o), '調査中の事業所はありません。', true) . '<p class="mut">期限は、契約の回数と、前の「定期の調査」の日から出します。毎月などの回数は暦の月で数え、月末を期限にします。1台も調べていない記録と、臨時の調査では進みません。</p></div>'; bc_foot();
}
/** いまの状態の文字（前の調査の結果）。 */
function bc_last_facts(int $site): array { $v = bc_one("SELECT id FROM surveys WHERE site_id = ? AND status = '' ORDER BY (kind = 'teiki') DESC, done_on DESC, id DESC LIMIT 1", array($site)); $o = array(); if ($v) foreach (bc_facts(0, '', '', (int)$v['id']) as $f) $o[(int)$f['tid']] = $f; return $o; }
function bc_fact_tag(?array $f, bool $over = false): string
{
    if (!$f) return '<span class="mut">まだ調べていない</span>'; $v = bc_val($f); if ($v === null) return bc_tag($f['r_st'] === 'na' ? 'hold' : 'unknown', $f['r_st'] === 'na' ? '調べられない' : '未調査') . ($f['r_note'] ? '<br><span class="mut">' . h($f['r_note']) . '</span>' : '');
    return '<b>' . $v . '匹</b>' . ($over ? ' ' . bc_tag('over', '基準を超えた') : '') . ($v ? '<br><span class="mut">' . h(bc_counts_text($f['c'])) . '</span>' : '');
}
function bc_page_site(int $id): void
{
    $s = bc_site($id); if (!$s) { bc_404('事業所が見つかりません'); return; } $of = bc_office(); $t = bc_today(); $lf = bc_last_facts($id); $on = $lf ? reset($lf)['done_on'] : ''; $ov = array(); if ($lf) foreach (bc_over(array_values($lf), bc_limits($id, $on)) as $x) if ($x['trap_id']) $ov[$x['trap_id']] = 1;
    bc_head($s['name'] . '｜' . BC_NAME); bc_top('sites'); echo bc_msgs(bc_flash(), '') . '<p class="mut">' . ($of ? '<a href="' . h(bc_u('client', array('id' => $s['client_id']))) . '">' . h($s['cname']) . '</a>' : h($s['cname'])) . '</p>' . bc_h1($s['name'], ($s['state'] === 'use' ? bc_start($id) : '') . bc_a('図面', 'map', array('site' => $id)) . bc_a('空の調査表', 'print', array('f' => 'sheet', 'site' => $id)) . ($of ? bc_a('推移のグラフ', 'trend', array('site' => $id)) . bc_a('月次の報告', 'report', array('site' => $id)) . bc_a('直す', 'site_edit', array('id' => $id)) : bc_a('薬剤を使った', 'chem_edit', array('site' => $id))));
    if ($s['note'] !== '') echo '<div class="info"><b>現場への連絡</b><br>' . nl2br(h($s['note'])) . '</div>';
    echo '<div class="card"><h2>調査</h2><dl class="meta"><dt>次の期限</dt><dd>' . bc_due_cell(bc_due($s)) . '</dd><dt>予定</dt><dd>' . bc_un(trim($s['next_on'] . ' ' . $s['next_person'])) . '</dd><dt>所在地</dt><dd>' . bc_un($s['address']) . '</dd><dt>現場の担当</dt><dd>' . bc_un($s['person']) . '</dd></dl></div>';
    $by = array(); foreach (bc_traps($id) as $x) $by[(int)$x['area_id']][] = $x; echo '<div class="card">' . bc_h1x('区域とトラップ', $of ? bc_a('区域を足す', 'area_edit', array('site' => $id)) . ($by || bc_areas($id) ? bc_a('トラップを足す', 'trap_edit', array('site' => $id)) : '') : '') . ($on !== '' ? '<p class="mut">結果は ' . h($on) . ' の調査のものです。</p>' : '');
    foreach (bc_areas($id) as $a) echo '<h3>' . h($a['name']) . ' <span class="mut">' . h(bc_zones()[$a['zone']] ?? '区分は未確認') . '</span> ' . ($of ? bc_a('直す', 'area_edit', array('id' => $a['id']), 'mut') : '') . '</h3>' . bc_table(array('番号', '種類・置き場所', '前の結果'), array_map(fn($x) => array('<a href="' . h(bc_u('trap', array('id' => $x['id']))) . '"><b>' . h($x['no']) . '</b></a>', h(bc_trap_kinds()[$x['kind']] ?? '種類は未確認') . '<br><span class="mut">' . h($x['place']) . '</span>', bc_live($x, $t) ? bc_fact_tag($lf[(int)$x['id']] ?? null, isset($ov[(int)$x['id']])) : bc_tag('gray', $x['from_on'] > $t ? $x['from_on'] . ' から' : '外した ' . $x['to_on'])), $by[(int)$a['id']] ?? array()), 'この区域にトラップはまだありません。', true);
    if (!bc_areas($id)) echo '<p class="mut">区域がまだありません。</p>'; echo '</div>';
    $ls = bc_limits($id); echo '<div class="card">' . bc_h1x('管理の基準（会社とお客様で決めた数）', $of ? bc_a('基準を足す', 'limit_edit', array('site' => $id)) : '') . bc_table(array('基準', '期間', '決めたとき'), array_map(fn($l) => array(($of ? '<a href="' . h(bc_u('limit_edit', array('id' => $l['id']))) . '">' : '<span>') . h(bc_limit_text($l)) . ($of ? '</a>' : '</span>'), h($l['from_on'] . ' 〜 ' . $l['to_on']), h($l['agreed'])), $ls), '基準はまだ決まっていません。決めて入れるまで、「超えた所」の一覧は出ません。', true) . '<p class="mut">公の基準ではありません。契約に合わせて、お客様と決めた数を入れてください。</p></div>';
    $cs = bc_cases($id, false); echo '<div class="card">' . bc_h1x('原因と対策', $of ? bc_a('調査のほかで分かったことを足す', 'case_edit', array('site' => $id)) : '') . bc_case_table(array_reverse($cs), false) . '</div>';
    echo '<div class="card"><h2>調査の記録</h2>' . bc_survey_table(bc_all('SELECT v.*, s.name sname FROM surveys v JOIN sites s ON s.id = v.site_id WHERE v.site_id = ?' . ($of ? '' : " AND v.status = ''") . ' ORDER BY v.done_on DESC, v.id DESC LIMIT 24', array($id)), false) . '</div><div class="card">' . bc_h1x('薬剤の使用記録', bc_a('薬剤を使った', 'chem_edit', array('site' => $id))) . bc_chem_table(array_slice(bc_chems($id), 0, 10), false) . '</div>';
    if ($of) echo '<div class="card"><h2>書類（社内だけ。報告には出ません）</h2>' . bc_files_block('site', $id) . '<form method="post" enctype="multipart/form-data" data-once action="' . h(bc_u('site_edit', array('id' => $id))) . '">' . bc_csrf() . bc_once_field() . '<div class="bar" style="margin-top:10px"><input type="file" name="file" accept=".pdf,.jpg,.jpeg,.png" aria-label="書類" style="max-width:360px"><input type="text" name="caption" placeholder="例：契約の仕様書" aria-label="書類の説明" style="max-width:220px"><button class="btn sm" name="upload" value="1">足す</button></div></form></div>';
    bc_foot();
}
function bc_h1x(string $t, string $btn): string { return '<div class="bar" style="justify-content:space-between"><h2>' . h($t) . '</h2><div class="bar noprint">' . $btn . '</div></div>'; }
function bc_page_site_edit(int $id): void
{
    $x = $id ? bc_site($id) : array('client_id' => bc_gi('client'), 'state' => 'use'); $c = $x ? bc_get('clients', (int)$x['client_id']) : null; if (!$c) { bc_404($id ? '事業所が見つかりません' : 'お客様が見つかりません'); return; } $err = ''; $v = $x; $s = bc_spec('site');
    if (bc_post() && isset($_POST['upload']) && $id) { $e = bc_tx('bc_once') ? bc_save_file('site', $id, $_FILES['file'] ?? array(), bc_p('caption', 120)) : ''; bc_flash($e !== '' ? $e : 'ファイルを足しました。'); bc_go(bc_u('site', array('id' => $id))); return; }
    if (bc_post() && isset($_POST['del']) && $id) {
        if (bc_count('SELECT COUNT(*) FROM surveys WHERE site_id = ?', array($id)) + bc_count('SELECT COUNT(*) FROM chems WHERE site_id = ?', array($id)) && $x['state'] !== 'end') $err = '調査か薬剤の記録がある事業所は、「終了」にしてから消してください。お客様と決めた保存の期間が過ぎているかも確かめてください。';
        else { bc_site_delete($id); bc_flash('事業所と、その記録・写真・図面を消しました。'); bc_go(bc_u('client', array('id' => $c['id']))); return; }
    } elseif (bc_post()) {
        [$v, $err] = bc_read($s, $_POST); if ($err === '' && $v['state'] === 'end' && $v['end_on'] === '') $err = '終了にするときは、調査が終わった日を入れてください。'; if ($err === '' && $v['end_on'] !== '' && $v['start_on'] !== '' && $v['end_on'] < $v['start_on']) $err = '終わった日が、始める日より前になっています。';
        if ($err === '' && bc_one('SELECT id FROM sites WHERE client_id = ? AND name = ? AND id <> ?', array((int)$c['id'], $v['name'], $id))) $err = '同じ名前の事業所があります。';
        if ($err === '') { if ($id) bc_update('sites', $id, $v); elseif (!($id = bc_add('sites', $v + array('client_id' => (int)$c['id'])))) { bc_dup(); bc_go(bc_u('client', array('id' => $c['id']))); return; } bc_flash('保存しました。'); bc_go(bc_u('site', array('id' => $id))); return; }
    }
    bc_edit_form($id ? '事業所を直す' : '事業所を足す', $s, $v, $err, $id ? '事業所を消す（記録・写真・図面も消えます）' : '', 'sites', $c['name']); bc_foot();
}
function bc_site_delete(int $id): void
{
    bc_tx(function () use ($id) {
        foreach (array('survey' => 'surveys', 'case' => 'cases') as $o => $t) foreach (bc_all("SELECT id FROM $t WHERE site_id = ?", array($id)) as $r) bc_delete_files($o, (int)$r['id']); bc_delete_files('site', $id); bc_delete_files('plan', $id);
        bc_exec('DELETE FROM survey_traps WHERE survey_id IN (SELECT id FROM surveys WHERE site_id = ?)', array($id)); bc_exec('DELETE FROM traps WHERE area_id IN (SELECT id FROM areas WHERE site_id = ?)', array($id)); foreach (array('cases', 'surveys', 'limits', 'chems', 'reports', 'areas') as $t) bc_exec("DELETE FROM $t WHERE site_id = ?", array($id)); bc_exec('DELETE FROM sites WHERE id = ?', array($id));
    });
}
function bc_page_area_edit(int $id): void
{
    $x = $id ? bc_get('areas', $id) : array('site_id' => bc_gi('site'), 'sort' => 10 * (1 + count(bc_areas(bc_gi('site'))))); $s = $x ? bc_site((int)$x['site_id']) : null; if (!$s) { bc_404('区域か事業所が見つかりません'); return; } $err = ''; $v = $x; $sp = bc_spec('area'); $back = bc_u('site', array('id' => $s['id']));
    if (bc_post() && isset($_POST['del']) && $id) { if (bc_count('SELECT COUNT(*) FROM traps WHERE area_id = ?', array($id)) + bc_count('SELECT COUNT(*) FROM limits WHERE area_id = ?', array($id)) + bc_count('SELECT COUNT(*) FROM cases WHERE area_id = ?', array($id)) + bc_count('SELECT COUNT(*) FROM chems WHERE area_id = ?', array($id)) + bc_count('SELECT COUNT(*) FROM surveys WHERE area_id = ?', array($id))) $err = 'トラップ・基準・記録のある区域は消せません。'; else { bc_exec('DELETE FROM areas WHERE id = ?', array($id)); bc_flash('区域を消しました。'); bc_go($back); return; } }
    elseif (bc_post()) { [$v, $err] = bc_read($sp, $_POST); $v['sort'] = (int)$v['sort']; if ($err === '' && bc_one('SELECT id FROM areas WHERE site_id = ? AND name = ? AND id <> ?', array((int)$s['id'], $v['name'], $id))) $err = '同じ名前の区域があります。'; if ($err === '') { if ($id) bc_update('areas', $id, $v); else bc_add('areas', $v + array('site_id' => (int)$s['id'])); bc_flash('保存しました。'); bc_go($back); return; } }
    bc_edit_form($id ? '区域を直す' : '区域を足す', $sp, $v, $err, $id ? '区域を消す' : '', 'sites', $s['name']); bc_foot();
}
function bc_check_trap(array $v, int $area, int $id): string
{
    $a = bc_get('areas', $area); if (!$a) return '区域を選んでください。';
    if (bc_one('SELECT t.id FROM traps t JOIN areas a ON a.id = t.area_id WHERE a.site_id = ? AND t.no = ? AND t.id <> ?', array((int)$a['site_id'], $v['no'], $id))) return 'この事業所に、同じ番号のトラップがあります。';
    if ($v['to_on'] !== '' && $v['to_on'] < $v['from_on']) return '外した日が、置いた日より前になっています。';
    if ($id) {
        $r = bc_one('SELECT MIN(v.done_on) lo, MAX(v.done_on) hi FROM survey_traps r JOIN surveys v ON v.id = r.survey_id WHERE r.trap_id = ?', array($id)); $old = bc_get('traps', $id);
        if ($r['lo'] !== null && ($r['lo'] < $v['from_on'] || ($v['to_on'] !== '' && $r['hi'] > $v['to_on']))) return 'このトラップを調べた記録（' . $r['lo'] . '〜' . $r['hi'] . '）が、置いてある期間の外になります。日付を確かめてください。';
        if ($r['lo'] !== null && (int)$old['area_id'] !== $area) return '調べた記録があるトラップの区域は変えられません（前の月の集計が変わるため）。外した日を入れて、新しい番号で足してください。';
        if ($r['lo'] !== null && $old['kind'] !== $v['kind'] && $old['kind'] !== '') return '調べた記録があるトラップの種類は変えられません。外した日を入れて、新しい番号で足してください。';
    }
    return '';
}
function bc_page_trap_edit(int $id): void
{
    $x = $id ? bc_trap($id) : array('site_id' => bc_gi('site'), 'from_on' => bc_today(), 'area_id' => bc_gi('area')); $s = $x ? bc_site((int)$x['site_id']) : null; if (!$s) { bc_404('トラップか事業所が見つかりません'); return; } $err = ''; $v = $x; $sp = bc_spec('trap'); $ar = (int)$x['area_id']; $as = array(); foreach (bc_areas((int)$s['id']) as $a) $as[(int)$a['id']] = $a['name']; $back = bc_u('site', array('id' => $s['id']));
    if (bc_post() && isset($_POST['del']) && $id) { if (bc_count('SELECT COUNT(*) FROM survey_traps WHERE trap_id = ?', array($id)) + bc_count('SELECT COUNT(*) FROM cases WHERE trap_id = ?', array($id))) $err = '調べた記録があるトラップは消せません。「外した日」を入れてください。'; else { bc_exec('DELETE FROM traps WHERE id = ?', array($id)); bc_flash('トラップを消しました。'); bc_go($back); return; } }
    elseif (bc_post()) {
        $ar = (int)bc_p('area_id'); [$v, $err] = bc_read($sp, $_POST); if ($err === '' && !isset($as[$ar])) $err = '区域を選んでください。'; if ($err === '') $err = bc_check_trap($v, $ar, $id);
        if ($err === '') { if ($id) bc_tx(function () use ($id, $v, $ar, $s, $x) { bc_update('traps', $id, $v + array('area_id' => $ar)); if ($v['kind'] !== $x['kind']) bc_resync((int)$s['id'], $v['from_on']); }); else bc_add('traps', $v + array('area_id' => $ar)); bc_flash($v['no'] . ' を保存しました。'); bc_go(isset($_POST['more']) ? bc_u('trap_edit', array('site' => $s['id'], 'area' => $ar)) : $back); return; }
    }
    bc_edit_form($id ? 'トラップを直す' : 'トラップを足す', $sp, $v, $err, $id ? 'トラップを消す' : '', 'sites', $s['name'], '<div style="max-width:420px">' . bc_select('area_id', array('' => '（選ぶ）') + $as, (string)($ar ?: ''), '区域 *') . '</div>', $id ? '' : '<label class="c"><input type="checkbox" name="more" value="1" checked> <span>続けて、この区域に足す</span></label>'); bc_foot();
}
/** 1台ごとの推移。1回の調査を1本の棒にする。 */
function bc_page_trap(int $id): void
{
    $t = bc_trap($id); if (!$t) { bc_404('トラップが見つかりません'); return; } $fs = array_slice(array_values(array_filter(bc_facts((int)$t['site_id'], '', '9999'), fn($f) => (int)$f['tid'] === $id)), -16); $s = bc_site((int)$t['site_id']); $lim = null;
    foreach (bc_limits((int)$s['id'], bc_today()) as $l) if ($l['per'] === 'trap' && !(int)$l['species_id'] && (!(int)$l['area_id'] || (int)$l['area_id'] === (int)$t['area_id']) && ($l['kind'] === '' || $l['kind'] === $t['kind']) && ($lim === null || (int)$l['n'] < $lim[0])) $lim = array((int)$l['n'], 'いまの基準 ' . $l['n'] . '匹（合計・決めた数）');
    bc_head($t['no'] . '｜' . BC_NAME); bc_top('sites'); echo '<style>' . bc_chart_css() . '</style>' . bc_msgs(bc_flash(), '') . '<p class="mut">' . bc_slink($s) . '　' . h($t['aname']) . '</p>' . bc_h1($t['no'] . '　' . $t['place'], bc_a('図面', 'map', array('site' => $s['id'])) . (bc_office() ? bc_a('直す', 'trap_edit', array('id' => $id)) : ''));
    echo '<div class="card"><h2>調査ごとの捕獲数（種類の合計・新しい16回まで）</h2>' . ($fs ? bc_columns(array_map(fn($f) => array('l' => (int)substr($f['done_on'], 5, 2) . '/' . (int)substr($f['done_on'], 8), 'v' => bc_val($f), 'none' => $f['r_st'] === 'na' ? '調べられない' : '未調査', 'tip' => $f['done_on'] . '：' . (($v = bc_val($f)) === null ? ($f['r_st'] === 'na' ? '調べられない ' . $f['r_note'] : '未調査') : $v . '匹 ' . bc_counts_text($f['c']))), $fs), array('title' => $t['no'] . ' の調査ごとの捕獲数', 'line' => $lim)) : '') . bc_table(array('調べた日', '結果', '置き場所', 'メモ'), array_map(fn($f) => array(h($f['done_on']), bc_fact_tag($f), h($f['r_place'] ?? $f['place']), h((string)$f['r_note']) . ((int)$f['changed'] ? ' ' . bc_tag('gray', '交換した') : '')), array_reverse($fs)), 'まだ調べた記録がありません。') . '</div>' . bc_chart_js(); bc_foot();
}
function bc_page_limit_edit(int $id): void
{
    $x = $id ? bc_get('limits', $id) : array('site_id' => bc_gi('site'), 'from_on' => bc_today(), 'area_id' => 0, 'species_id' => 0, 'n' => ''); $s = $x ? bc_site((int)$x['site_id']) : null; if (!$s) { bc_404('基準か事業所が見つかりません'); return; } $sid = (int)$s['id']; $err = ''; $v = $x; $sp = bc_spec('limit'); $back = bc_u('site', array('id' => $sid)); $as = bc_area_opts($sid, 'すべての区域'); $ss = array(0 => '種類の合計'); foreach (bc_species(false) as $k => $n) $ss[$k] = $n[0]; if ((int)$x['species_id']) $ss[(int)$x['species_id']] = bc_sname((int)$x['species_id']);
    $used = $id && bc_count("SELECT COUNT(*) FROM surveys WHERE site_id = ? AND status = '' AND done_on >= ? AND (? = '' OR done_on <= ?)", array($sid, $x['from_on'], $x['to_on'], $x['to_on']));
    if (bc_post() && isset($_POST['del']) && $id) { if ($used) $err = 'この基準で見た調査があるので消せません。「使い終わる日」を入れてください。'; else { bc_exec('DELETE FROM limits WHERE id = ?', array($id)); bc_flash('基準を消しました。'); bc_go($back); return; } }
    elseif (bc_post()) {
        [$v, $err] = bc_read($sp, $_POST); $v['area_id'] = (int)bc_p('area_id'); $v['species_id'] = (int)bc_p('species_id'); if ($err === '' && (!isset($as[$v['area_id']]) || !isset($ss[$v['species_id']]))) $err = '区域か種類の値が選ぶ欄にありません。'; if ($err === '' && $v['to_on'] !== '' && $v['to_on'] < $v['from_on']) $err = '使い終わる日が、使い始める日より前になっています。';
        if ($err === '' && $used) foreach (array('per', 'kind', 'n', 'from_on', 'area_id', 'species_id') as $k) if ((string)$v[$k] !== (string)$x[$k]) $err = 'この基準で見た調査があるので、数や範囲は変えられません（前の報告と食い違うため）。「使い終わる日」を入れて、新しい基準を足してください。';
        if ($err === '') { if ($id) bc_tx(function () use ($id, $v, $sid) { bc_update('limits', $id, $v); bc_resync($sid, $v['from_on']); }); else bc_add('limits', $v + array('site_id' => $sid), fn() => bc_resync($sid, $v['from_on'])); bc_flash('基準を保存しました。使い始める日からあとの調査に当てはめています。'); bc_go($back); return; }
    }
    bc_edit_form($id ? '管理の基準を直す' : '管理の基準を足す', $sp, $v, $err, $id ? '基準を消す' : '', 'sites', $s['name'] . '　会社とお客様が契約に合わせて決めた数を入れます。公の基準ではないので、見本の数は出していません。', '<div class="grid2"><div>' . bc_select('area_id', $as, (string)$v['area_id'], '区域') . '</div><div>' . bc_select('species_id', $ss, (string)$v['species_id'], '虫の種類') . '</div></div>'); bc_foot();
}

/* ----- 図面 ----- */
function bc_pin(array $t, ?array $f, bool $over): string
{
    $v = $f ? bc_val($f) : null; $x = !$f ? array('p0', '—') : ($v === null ? ($f['r_st'] === 'na' ? array('pu', '不可') : array('pu', '未')) : ($over ? array('po', $v . '！') : array($v ? 'pn' : 'pz', (string)$v)));
    return '<a class="pin ' . $x[0] . '" style="left:' . round((float)$t['px'], 2) . '%;top:' . round((float)$t['py'], 2) . '%" href="' . h(bc_u('trap', array('id' => $t['id']))) . '" title="' . h($t['no'] . ' ' . $t['place']) . '">' . h($t['no']) . ' <b>' . h($x[1]) . '</b></a>';
}
function bc_map_css(): string { return '.plan{position:relative;border:1px solid #c2ccd6;border-radius:8px;overflow:hidden;background:#fff}.plan img{display:block;width:100%;height:auto}.pin{position:absolute;transform:translate(-50%,-50%);font-size:12px;line-height:1.3;padding:2px 7px;border-radius:99px;border:2px solid #fff;box-shadow:0 0 0 1px #47525c;background:#fff;color:#191919;text-decoration:none;white-space:nowrap}.pin.pn{background:#cce3fd}.pin.po{background:#a11d1d;color:#fff}.pin.pu{background:#fff4d6;border-style:dashed;border-color:#7a5200}.pin.p0{background:#eef0f2}.pick .plan{cursor:crosshair}'; }
function bc_map_legend(): string { return '<p class="mut">番号のあとの数字は匹数。「！」は決めた基準を超えた所、「未」は未調査、「不可」は調べられなかった所、「—」は前の調査の対象でなかった所です。</p>'; }
/** 図面1枚。 */
function bc_plan_html(array $plan, array $traps, array $lf, array $ov): string { $o = '<div class="plan" data-plan="' . $plan['id'] . '"><img src="' . h(bc_u('file', array('id' => $plan['id']))) . '" alt="' . h('図面 ' . $plan['caption']) . '">'; foreach ($traps as $t) if ((int)$t['plan_id'] === (int)$plan['id'] && $t['px'] !== null) $o .= bc_pin($t, $lf[(int)$t['id']] ?? null, isset($ov[(int)$t['id']])); return $o . '</div>'; }
function bc_over_traps(int $site, array $lf): array { $o = array(); if ($lf) foreach (bc_over(array_values($lf), bc_limits($site, reset($lf)['done_on'])) as $x) if ($x['trap_id']) $o[$x['trap_id']] = 1; return $o; }
function bc_page_map(): void
{
    $sid = bc_gi('site'); $s = bc_site($sid); if (!$s) { bc_404('事業所が見つかりません'); return; } $of = bc_office(); $err = ''; $plans = bc_files('plan', $sid); $pids = array_map('intval', array_column($plans, 'id')); $live = array_values(array_filter(bc_traps($sid), fn($t) => bc_live($t, bc_today()))); $here = bc_u('map', array('site' => $sid));
    if (bc_post()) {
        if (!$of) { bc_404('図面を直せるのは、事務の合言葉で入ったときだけです', 403); return; }
        if (isset($_POST['upload'])) { $err = ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE ? '図面の画像を選んでください。' : (bc_tx('bc_once') ? bc_save_file('plan', $sid, $_FILES['file'], bc_p('caption', 120)) : ''); if ($err === '') { bc_flash('図面を足しました。トラップを選んでから、図面の上を押すと位置が入ります。'); bc_go($here); return; } }
        else {
            $t = bc_trap((int)bc_p('trap')); $pl = (int)bc_p('plan'); $x = bc_p('px', 20); $y = bc_p('py', 20); $num = '/^\d{1,3}(\.\d{1,6})?$/D';
            if (!$t || (int)$t['site_id'] !== $sid) $err = 'トラップを選んでください。'; elseif (isset($_POST['off'])) { bc_update('traps', (int)$t['id'], array('plan_id' => 0, 'px' => null, 'py' => null)); bc_flash($t['no'] . ' を図面から外しました。'); bc_go($here); return; }
            elseif (!in_array($pl, $pids, true)) $err = '図面を選んでください。'; elseif (!preg_match($num, $x) || !preg_match($num, $y) || $x > 100 || $y > 100) $err = '位置は 0 から 100 までの数で入れてください。'; else { bc_update('traps', (int)$t['id'], array('plan_id' => $pl, 'px' => (float)$x, 'py' => (float)$y)); bc_flash($t['no'] . ' の位置を保存しました。'); bc_go($here); return; }
        }
    }
    $lf = bc_last_facts($sid); $ov = bc_over_traps($sid, $lf); $no = array_values(array_filter($live, fn($t) => !in_array((int)$t['plan_id'], $pids, true)));
    bc_head('図面｜' . BC_NAME); bc_top('sites'); echo '<style>' . bc_map_css() . '</style>' . bc_msgs(bc_flash(), $err) . '<p class="mut">' . bc_slink($s) . '</p>' . bc_h1('図面とトラップの位置', $plans ? bc_a('図面を印刷', 'print', array('f' => 'map', 'site' => $sid)) : '') . ($lf ? '<p class="mut">結果は ' . h(reset($lf)['done_on']) . ' の調査のものです。</p>' : '');
    if ($of && $plans && $live) {
        $o = array('' => '（トラップを選ぶ）'); foreach ($live as $t) $o[$t['id']] = $t['no'] . ' ' . $t['aname'] . ' ' . $t['place'] . (in_array((int)$t['plan_id'], $pids, true) ? '' : '（位置なし）'); $po = array(); foreach ($plans as $i => $p) $po[$p['id']] = $p['caption'] ?: '図面 ' . ($i + 1);
        echo '<form method="post" class="card noprint" id="pos">' . bc_csrf() . '<h2>位置を入れる</h2><p class="mut">トラップを選んで、下の図面の上を押します。数で入れることもできます（左から・上からの％）。</p><div class="fg"><div class="w2">' . bc_select('trap', $o, (string)($no[0]['id'] ?? ''), 'トラップ') . '</div><div class="w2">' . bc_select('plan', $po, '', '図面') . '</div><div class="w3"><label class="f" for="px">左から（％）</label><input type="text" id="px" name="px" inputmode="decimal"></div><div class="w3"><label class="f" for="py">上から（％）</label><input type="text" id="py" name="py" inputmode="decimal"></div></div><p class="bar" style="margin-top:10px"><button class="btn sm" name="put" value="1">位置を保存</button><button class="btn gray sm" name="off" value="1">図面から外す</button></p></form>';
    }
    echo $plans ? bc_map_legend() : '<div class="info">図面はまだありません。JPEG か PNG の平面図を足すと、トラップの位置と前の結果を重ねて見られます。</div>'; echo '<div class="' . ($of ? 'pick' : '') . '">';
    foreach ($plans as $i => $p) echo '<div class="card"><h2>' . h($p['caption'] ?: '図面 ' . ($i + 1)) . '</h2>' . bc_plan_html($p, $live, $lf, $ov) . ($of ? '<form method="post" style="margin-top:8px" action="' . h(bc_u('file_edit', array('id' => $p['id']))) . '" onsubmit="return confirm(\'この図面を消します。トラップの位置も外れます。\')">' . bc_csrf() . '<button class="btn gray sm" name="del" value="1">この図面を消す</button></form>' : '') . '</div>';
    echo '</div>'; if ($no) echo '<div class="card"><h2>図面に位置の無いトラップ</h2><p>' . h(implode('、', array_map(fn($t) => $t['no'] . '（' . $t['aname'] . '）', $no))) . '</p></div>';
    if ($of) echo '<form method="post" enctype="multipart/form-data" data-once class="card noprint">' . bc_csrf() . bc_once_field() . '<h2>図面を足す</h2><p class="mut">お客様の工場の図面です。置いてよいか、お客様に確かめてから入れてください。AI の窓口には出しません。</p><div class="bar"><input type="file" name="file" accept="image/jpeg,image/png" aria-label="図面" style="max-width:360px"><input type="text" name="caption" placeholder="例：1階" aria-label="図面の名前" style="max-width:200px"><button class="btn sm" name="upload" value="1">足す</button></div></form><script>(function(){var f=document.getElementById("pos");if(!f)return;document.querySelectorAll(".pick .plan").forEach(function(d){d.addEventListener("click",function(e){if(!f.trap.value||e.target.closest(".pin"))return;var r=d.getBoundingClientRect();f.px.value=((e.clientX-r.left)/r.width*100).toFixed(2);f.py.value=((e.clientY-r.top)/r.height*100).toFixed(2);f.plan.value=d.dataset.plan;f.querySelector("[name=put]").click()})})})()</script>';
    bc_foot();
}

/* ----- 調査 ----- */
function bc_can_edit(string $status, string $on): bool { return bc_office() || ($status === '' && $on >= bc_add_days(bc_today(), -BC_FIELD_EDIT_DAYS)); }
function bc_survey_table(array $vs, bool $who): string
{
    return bc_table(array_merge(array('調べた日'), $who ? array('事業所') : array(), array('捕獲数', '基準を超えた所', '調べた人')), array_map(function ($v) use ($who) {
        $f = bc_facts(0, '', '', (int)$v['id']); $s = bc_sum($f); $ls = bc_limits((int)$v['site_id'], $v['done_on']); $o = count(bc_over($f, $ls));
        return array_merge(array('<a href="' . h(bc_u('survey', array('id' => $v['id']))) . '"><b style="white-space:nowrap">' . h($v['done_on']) . '</b></a><br><span class="mut">' . h(bc_survey_kinds()[$v['kind']] ?? '') . '</span>' . ($v['status'] === 'draft' ? '<br>' . bc_tag('draft', 'AI の下書き') : '')), $who ? array(bc_slink($v, 'site_id', 'sname')) : array(), array(($s['total'] === null ? bc_tag('unknown', bc_sum_text($s)) : h(bc_sum_text($s))) . ($s['blank'] && $s['total'] !== null ? ' ' . bc_tag('unknown', '未調査あり') : ''), !$ls ? '<span class="mut">基準が決まっていない</span>' : ($o ? bc_tag('over', $o . ' か所') : ($s['total'] === null ? '—' : '記録なし')), h($v['person']))); }, $vs), '調査の記録はまだありません。', true);
}
function bc_page_surveys(): void
{
    $ym = bc_ym(bc_g('ym')); $w = array(); $a = array(); if ($ym !== '') { $w[] = 'substr(v.done_on, 1, 7) = ?'; $a[] = $ym; } if (!bc_office()) $w[] = "v.status = ''"; $vs = bc_all('SELECT v.*, s.name sname FROM surveys v JOIN sites s ON s.id = v.site_id' . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY v.done_on DESC, v.id DESC LIMIT 100', $a);
    bc_head('調査の記録｜' . BC_NAME); bc_top('surveys'); echo bc_msgs(bc_flash(), '') . bc_h1('調査の記録', bc_office() ? bc_a('CSV に書き出す', 'csv', array('t' => 'surveys')) : '') . '<form class="bar"><input type="hidden" name="p" value="surveys"><input type="text" name="ym" value="' . h($ym) . '" placeholder="年月（2026-04）" aria-label="年月" style="max-width:160px"><button class="btn sm">しぼる</button></form><div class="card">' . bc_survey_table($vs, true) . (count($vs) === 100 ? '<p class="mut">新しい 100 件までを出しています。年月でしぼってください。</p>' : '') . '</div>'; bc_foot();
}
function bc_page_survey_new(): void
{
    $sid = bc_gi('site'); $s = bc_site($sid); if (!$s) { bc_404('事業所が見つかりません'); return; } $err = ''; $sp = array_slice(bc_spec('survey'), 0, 6); $ar = 0; $as = bc_area_opts($sid, '全部の区域'); $last = bc_last_survey($sid); $same = null;
    $v = array('done_on' => bc_today(), 'since' => $last, 'kind' => 'teiki', 'person' => $_SESSION['bc_person'] ?? '', 't_from' => date('H:i'));
    if ($s['state'] !== 'use') { bc_404('この事業所は「' . bc_site_states()[$s['state']] . '」です。調査中に戻してから始めてください', 400); return; }
    if (bc_post()) {
        [$v, $err] = bc_read($sp, $_POST); $ar = (int)bc_p('area_id'); if ($err === '' && !isset($as[$ar])) $err = '区域の値が選ぶ欄にありません。'; if ($err === '') $err = bc_check_survey($v, $s, $ar);
        if ($err === '') {
            $_SESSION['bc_person'] = $v['person'];
            $id = bc_tx(function () use ($v, $sid, $ar, &$same) { if (!bc_once()) return 0; $same = bc_one("SELECT * FROM surveys WHERE site_id = ? AND done_on = ? AND kind = ? AND area_id = ? AND status = ''", array($sid, $v['done_on'], $v['kind'], $ar)); if ($same && !isset($_POST['twice'])) { bc_exec('DELETE FROM onces WHERE k = ?', array((string)($_POST['once'] ?? ''))); return -1; } return bc_insert('surveys', $v + array('site_id' => $sid, 'area_id' => $ar)); });
            if ($id > 0) { bc_go(bc_u('survey', array('id' => $id))); return; } if ($id === 0) { bc_dup(); bc_go(bc_u('site', array('id' => $sid))); return; }
        }
    }
    $top = $same ? '<div class="note">同じ日・同じ種類の調査が、もうあります（' . h($same['person']) . '）。手分けして調べるときは、新しく作らず、その調査に続きを入れてください。<p style="margin:8px 0">' . bc_a('その調査に続きを入れる', 'survey', array('id' => $same['id']), 'btn sm') . '</p><label class="c"><input type="checkbox" name="twice" value="1"> <span>別の調査として、もう1つ作る</span></label></div>' : '';
    bc_head('調査を始める｜' . BC_NAME); bc_top('surveys'); echo '<p class="mut">' . bc_slink($s) . '　' . h($s['cname']) . '</p><div class="card"><h1>調査を始める</h1>' . bc_msgs('', $err) . ($s['note'] !== '' ? '<div class="info">' . nl2br(h($s['note'])) . '</div>' : '') . '<form method="post" data-once>' . bc_csrf() . bc_once_field() . $top . bc_fields($sp, $v) . '<div style="max-width:420px">' . bc_select('area_id', $as, (string)$ar, '調べる区域') . '<p class="mut" style="margin:2px 0 0">定期の調査は、全部の区域が対象です。</p></div><p class="save" style="margin-top:14px"><button class="btn" name="save" value="1">始める（区域ごとに入れる）</button></p></form></div>'; bc_foot();
}
function bc_page_survey(int $id): void
{
    $v = bc_get('surveys', $id); $s = $v ? bc_site((int)$v['site_id']) : null; if (!$s || ($v['status'] !== '' && !bc_office())) { bc_404('調査の記録が見つかりません'); return; } $of = bc_office(); $draft = $v['status'] === 'draft'; $can = bc_can_edit($v['status'], $v['done_on']); $err = '';
    if (bc_post()) {
        if (!$of) { bc_404('この操作は、事務の合言葉で入ったときだけできます', 403); return; }
        if (isset($_POST['confirm']) && $draft) { $msg = bc_tx(function () use ($id) { bc_update('surveys', $id, array('status' => '')); return bc_sync($id); }); bc_flash('下書きを確かめて記録にしました。' . implode(' ', $msg)); bc_go(bc_u('survey', array('id' => $id))); return; }
        if (isset($_POST['del'])) {
            if (array_filter(bc_all('SELECT * FROM cases WHERE survey_id = ?', array($id)), 'bc_case_touched')) $err = 'この調査で見つけた所に、対策の記録が入っているので消せません。';
            else { bc_tx(function () use ($id) { bc_exec('DELETE FROM cases WHERE survey_id = ?', array($id)); bc_exec('DELETE FROM survey_traps WHERE survey_id = ?', array($id)); bc_delete_files('survey', $id); bc_exec('DELETE FROM surveys WHERE id = ?', array($id)); }); bc_flash('調査の記録を消しました。'); bc_go(bc_u('site', array('id' => $s['id']))); return; }
        }
    }
    $facts = bc_facts(0, '', '', $id); $sum = bc_sum($facts); $ls = bc_limits((int)$s['id'], $v['done_on']); $ov = bc_over($facts, $ls); $bt = array(); foreach ($ov as $x) if ($x['trap_id']) $bt[$x['trap_id']] = 1; $by = bc_group($facts, 'aid');
    bc_head('調査 ' . $v['done_on'] . '｜' . BC_NAME); bc_top('surveys'); echo bc_msgs(bc_flash(), $err) . '<p class="mut">' . bc_slink($s) . '　' . h($s['cname']) . '</p>' . bc_h1('調査　' . $v['done_on'], ($can ? bc_a('日付・ようすを直す', 'survey_edit', array('id' => $id)) : '') . ($of && !$draft ? bc_a('この回の結果を印刷', 'print', array('f' => 'survey', 'id' => $id)) : ''));
    if ($draft) echo '<div class="note">これは AI の下書き（' . h($v['draft_by']) . '）です。数を確かめて「確かめて記録にする」を押すまで、期限・集計・報告・基準を超えた所に入りません。</div>';
    echo '<div class="card"><h2>' . h(bc_sum_text($sum)) . '</h2><p class="mut">' . h(implode('・', array_filter(array(bc_survey_kinds()[$v['kind']] ?? '', (int)$v['area_id'] ? (string)(bc_get('areas', (int)$v['area_id'])['name'] ?? '') . 'だけ' : '', '調べた人 ' . $v['person'], $v['since'] !== '' ? '捕獲の期間 ' . $v['since'] . ' から ' . bc_days($v['since'], $v['done_on']) . '日' : '捕獲の期間は未確認')))) . '</p>' . ($v['findings'] !== '' ? '<p>' . nl2br(h($v['findings'])) . '</p>' : '');
    if (!$ls) echo '<div class="note">この事業所は、管理の基準が決まっていません。超えた所は出ません。</div>'; elseif ($ov) { echo '<h3>決めた基準を超えた所</h3><ul>'; foreach ($ov as $x) echo '<li><b>' . h($x['where']) . '</b>　' . h(bc_over_text($x)) . '</li>'; echo '</ul>'; } elseif ($sum['total'] !== null) echo '<p>調べた分では、決めた基準を超えた所の記録はありません。' . ($sum['blank'] + $sum['na'] ? '<b>未調査・調べられないトラップのことは分かりません。</b>' : '') . '</p>'; echo '</div>';
    foreach ($by as $aid => $g) { $x = bc_sum($g); echo '<div class="card">' . bc_h1x($g[0]['aname'] . '　' . ($x['done'] + $x['na']) . '／' . $x['all'] . '台', $can ? bc_a($x['blank'] === $x['all'] ? '入れる' : ($x['blank'] ? '続きを入れる' : '直す'), 'area_in', array('survey' => $id, 'area' => $aid), $x['blank'] ? 'btn sm' : 'btn ghost sm') : '') . bc_table(array('番号', '置き場所', '結果'), array_map(fn($f) => array('<b>' . h($f['no']) . '</b>', h($f['r_place'] ?? $f['place']), bc_fact_tag($f, isset($bt[(int)$f['tid']]))), $g), '', true) . '</div>'; }
    $ph = bc_files('survey', $id); if ($ph) echo '<div class="card"><h2>写真</h2>' . bc_files_block('survey', $id) . '</div>';
    if ($of) echo '<div class="card noprint bar">' . ($draft ? '<form method="post">' . bc_csrf() . '<button class="btn" name="confirm" value="1">確かめて記録にする</button></form>' : '') . '<form method="post" onsubmit="return confirm(\'この調査の記録と写真を消します。元に戻せません。\')">' . bc_csrf() . '<button class="btn gray sm" name="del" value="1">この調査を消す</button></form></div>'; bc_foot();
}
function bc_page_survey_edit(int $id): void
{
    $x = bc_get('surveys', $id); $s = $x ? bc_site((int)$x['site_id']) : null; if (!$s) { bc_404('調査の記録が見つかりません'); return; } if (!bc_can_edit($x['status'], $x['done_on'])) { bc_404('この記録は、事務の合言葉で入ったときだけ直せます（現場で直せるのは' . BC_FIELD_EDIT_DAYS . '日以内の記録です）', 403); return; } $err = ''; $v = $x; $sp = bc_spec('survey');
    if (bc_post()) {
        [$v, $err] = bc_read($sp, $_POST); if ($err === '') $err = bc_check_survey($v, $s, (int)$x['area_id']);
        if ($err === '') foreach (bc_all(BC_TSQL . ' JOIN survey_traps r ON r.trap_id = t.id WHERE r.survey_id = ?', array($id)) as $t) if (!bc_live($t, $v['done_on'])) { $err = 'その日に ' . $t['no'] . ' は置いてありません。もう結果が入っているので、日付を変えられません。'; break; }
        if ($err === '') { $msg = bc_tx(function () use ($id, $v) { bc_update('surveys', $id, $v); return bc_sync($id); }); bc_flash('保存しました。' . implode(' ', $msg)); bc_go(bc_u('survey', array('id' => $id))); return; }
    }
    bc_edit_form('調査の日付・ようすを直す', $sp, $v, $err, '', 'surveys', $s['name']); bc_foot();
}
/** 区域ごとに、1台ずつの結果を入れる。変えた分だけを保存し、ほかの人が先に入れた分は上書きしない。 */
function bc_page_area_in(): void
{
    $vid = bc_gi('survey'); $aid = bc_gi('area'); $v = bc_get('surveys', $vid); $s = $v ? bc_site((int)$v['site_id']) : null; if (!$s) { bc_404('調査の記録が見つかりません'); return; } if (!bc_can_edit($v['status'], $v['done_on'])) { bc_404('この記録は、事務の合言葉で入ったときだけ直せます（現場で直せるのは' . BC_FIELD_EDIT_DAYS . '日以内の記録です）', 403); return; }
    $all = bc_survey_traps($v); $ts = $all[$aid] ?? array(); if (!$ts) { bc_404('この区域に、調べるトラップがありません'); return; } $ids = array_keys($all); $next = $ids[array_search($aid, $ids, true) + 1] ?? 0; $err = ''; $T = is_array($_POST['t'] ?? null) ? $_POST['t'] : array(); $sp = bc_species(); $area = bc_get('areas', $aid);
    if (bc_post()) {
        $new = array(); $errs = array(); foreach ($ts as $t) { if (!isset($T[$t['id']])) continue; [$r, $e] = bc_read_trap($T[$t['id']], $t['no']); if ($e !== '') $errs[] = $e; else $new[(int)$t['id']] = $r; }
        if ($errs) $err = "保存していません。次を直してください。\n" . implode("\n", $errs);
        else {
            [$n, $lost, $msg, $first] = bc_tx(function () use ($ts, $new, $T, $vid) {
                $n = 0; $lost = array(); foreach ($ts as $t) { $i = (int)$t['id']; if (!array_key_exists($i, $new)) continue; $h = bc_row_hash($new[$i]); $base = is_string($T[$i]['b'] ?? null) ? $T[$i]['b'] : 'none'; if ($h === $base) continue; $cur = bc_row_hash(bc_row($vid, $i)); if ($cur === $h) continue; if ($cur !== $base) { $lost[] = $t['no'] . '（入れようとした結果：' . ($new[$i] ? ($new[$i]['st'] === 'n' ? bc_counts_text(bc_json($new[$i]['counts'])) : bc_marks()[$new[$i]['st']]) : '未調査') . '）'; continue; } bc_put_row($vid, $t, $new[$i]); $n++; }
                return array($n, $lost, bc_sync($vid), bc_once()); });
            $fe = ''; if ($first) { $pt = (int)bc_p('ptrap'); if (!in_array($pt, array_map('intval', array_column($ts, 'id')), true)) $pt = 0; $fe = bc_save_files('survey', $vid, $_FILES['photo'] ?? array(), bc_p('cap', 120), isset($_POST['pub']) ? 1 : 0, $pt); }
            $x = bc_sum(array_filter(bc_facts(0, '', '', $vid), fn($f) => (int)$f['aid'] === $aid)); bc_flash(trim($area['name'] . '：' . $n . '台を保存しました。' . bc_sum_text($x) . '。' . ($lost ? '【ほかの人が先に入れていたので、変えていません】' . implode('、', $lost) . ' ' : '') . ($fe !== '' ? '【写真】' . $fe . ' ' : '') . implode(' ', $msg)));
            bc_go(isset($_POST['next']) && $next && !$lost ? bc_u('area_in', array('survey' => $vid, 'area' => $next)) : bc_u('survey', array('id' => $vid))); return;
        }
    }
    $prev = array(); $pv = bc_one("SELECT id FROM surveys WHERE site_id = ? AND status = '' AND kind = 'teiki' AND (done_on < ? OR (done_on = ? AND id < ?)) ORDER BY done_on DESC, id DESC LIMIT 1", array((int)$s['id'], $v['done_on'], $v['done_on'], $vid)); if ($pv) foreach (bc_facts(0, '', '', (int)$pv['id']) as $f) $prev[(int)$f['tid']] = $f;
    bc_head($area['name'] . ' を入れる｜' . BC_NAME); bc_top('surveys'); echo '<style>.it{border:1px solid var(--line);border-radius:14px;padding:12px;margin:12px 0;background:#fff}.it.blank{border-left:6px solid #c79a2a}.it.set{border-left:6px solid #7e8ea0}.seg{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:6px;margin-top:8px}.seg label{position:relative;display:block}.seg input{position:absolute;opacity:0;width:100%;height:100%;margin:0;cursor:pointer}.seg span{word-break:keep-all;display:flex;align-items:center;justify-content:center;min-height:46px;text-align:center;border:2px solid var(--line);border-radius:11px;padding:6px 2px;font-size:14px;font-weight:800;background:#fff;color:var(--mut);line-height:1.25}.seg input:focus-visible+span{outline:3px solid #8fa3dd}.seg input:checked+span{border-color:#c79a2a;background:#fff4d6;color:#7a5200}.seg input[value=zero]:checked+span{border-color:#47525c;background:#eef0f2;color:var(--ink)}.seg input[value=n]:checked+span{border-color:#257de0;background:#cce3fd;color:#0e3d7e}.cnt{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px 14px;margin-top:10px}.cnt>div{display:grid;grid-template-columns:minmax(0,1fr) 44px 64px 44px;gap:4px;align-items:center;font-size:14px;font-weight:700}.cnt button{height:44px;border:2px solid var(--line);border-radius:10px;background:#fff;font-size:20px;font-weight:800;color:var(--bd);cursor:pointer;touch-action:manipulation}.cnt input{text-align:center;padding:8px 2px!important}@media(max-width:760px){.cnt{grid-template-columns:minmax(0,1fr)}.seg span{font-size:13px}.save{position:sticky;bottom:0;background:var(--paper);padding:10px 0;margin:0;border-top:1px solid var(--line);z-index:2}.save .btn{flex:1 1 0;padding:12px 6px}}</style>';
    echo '<p class="mut">' . bc_slink($s) . '　<a href="' . h(bc_u('survey', array('id' => $vid))) . '">調査 ' . h($v['done_on']) . '</a></p><h1>' . h($area['name']) . ' <span class="mut">' . (array_search($aid, $ids, true) + 1) . '／' . count($ids) . ' 区域・' . count($ts) . '台</span></h1>' . bc_msgs(bc_flash(), $err) . '<p class="mut">押していないトラップは「未調査」のまま残り、0匹には数えません。「捕獲あり」で数を入れなかった種類は、0匹として残ります。</p><form method="post" enctype="multipart/form-data" data-once>' . bc_csrf() . bc_once_field();
    foreach ($ts as $t) {
        $i = (int)$t['id']; $r = bc_row($vid, $i); $hash = bc_row_hash($r); $P = is_array($T[$i] ?? null) ? $T[$i] : null; $st = $P ? (is_string($P['st'] ?? '') ? ($P['st'] ?? '') : '') : ($r['st'] ?? ''); $c = $P ? (is_array($P['c'] ?? null) ? $P['c'] : array()) : ($r ? bc_json($r['counts']) : array()); $note = $P ? (is_string($P['note'] ?? '') ? ($P['note'] ?? '') : '') : ($r['note'] ?? ''); if ($P && is_string($P['b'] ?? null)) $hash = $P['b']; $ch = $P ? !empty($P['changed']) : (int)($r['changed'] ?? 0); $pf = $prev[$i] ?? null; $pvv = $pf ? bc_val($pf) : null;
        echo '<fieldset class="it ' . ($st === '' ? 'blank' : 'set') . '" data-t="' . $i . '"><legend style="font-weight:900;font-size:17px;padding:0 6px">' . h($t['no']) . '</legend><div>' . h($t['place']) . ' <span class="mut">' . h(bc_trap_kinds()[$t['kind']] ?? '') . '・前の調査 ' . ($pf ? ($pvv === null ? ($pf['r_st'] === 'na' ? '調べられない' : '未調査') : $pvv . '匹') : 'なし') . '</span></div><input type="hidden" name="t[' . $i . '][b]" value="' . h($hash) . '"><div class="seg">';
        foreach (array('zero' => '捕獲なし<br>0匹', 'n' => '捕獲あり', 'na' => '調べ<wbr>られない', '' => '未調査') as $m => $l) echo '<label><input type="radio" name="t[' . $i . '][st]" value="' . $m . '"' . ($st === $m ? ' checked' : '') . '><span><i style="font-style:normal">' . $l . '</i></span></label>';
        echo '</div><div class="cnt"' . ($st === 'n' ? '' : ' hidden') . '>'; foreach ($sp as $k => $n) { if ($n[1] && empty($c[$k])) continue; $x = is_scalar($c[$k] ?? '') ? (string)($c[$k] ?? '') : ''; echo '<div><span id="n' . $i . '_' . $k . '">' . h($n[0]) . '</span><button type="button" data-d="-1" aria-label="' . h($n[0]) . 'を1減らす">−</button><input type="text" inputmode="numeric" name="t[' . $i . '][c][' . $k . ']" value="' . h($x) . '" aria-labelledby="n' . $i . '_' . $k . '"><button type="button" data-d="1" aria-label="' . h($n[0]) . 'を1増やす">＋</button></div>'; }
        echo '</div><div class="ext"' . ($st === '' ? ' hidden' : '') . '><label class="c"><input type="checkbox" name="t[' . $i . '][changed]" value="1"' . ($ch ? ' checked' : '') . '> <span>捕虫紙・トラップを替えた</span></label><input type="text" name="t[' . $i . '][note]" value="' . h($note) . '" placeholder="メモ・調べられなかった理由（報告に載ります）" aria-label="' . h($t['no']) . ' のメモ"></div></fieldset>';
    }
    $po = array('' => '区域の全体'); foreach ($ts as $t) $po[$t['id']] = $t['no'] . ' ' . $t['place']; echo '<div class="card">' . bc_photo_input('<div style="max-width:420px;margin-bottom:8px">' . bc_select('ptrap', $po, '', 'どのトラップの写真か') . '</div>') . '</div><p class="save bar">' . ($next ? '<button class="btn" name="next" value="1">保存して次の区域へ</button>' : '') . '<button class="btn ' . ($next ? 'ghost' : '') . '" name="save" value="1">保存して一覧へ</button></p></form>' . bc_shrink_js();
    echo '<script>document.querySelectorAll(".it").forEach(function(d){var c=d.querySelector(".cnt"),x=d.querySelector(".ext");function go(){var v=(d.querySelector(".seg input:checked")||{}).value||"";c.hidden=v!=="n";x.hidden=v==="";d.className="it "+(v===""?"blank":"set");if(v!=="n")c.querySelectorAll("input").forEach(function(i){i.value=""})}d.addEventListener("change",function(e){if(e.target.type==="radio")go()});c.addEventListener("click",function(e){var b=e.target.closest("button");if(!b)return;var i=b.parentNode.querySelector("input"),n=Math.max(0,Math.min(99999,(parseInt(i.value,10)||0)+parseInt(b.dataset.d,10)));i.value=n||""})})</script>'; bc_foot();
}

/* ----- 推移のグラフ ----- */
function bc_page_trend(): void
{
    $sid = bc_gi('site'); $s = bc_site($sid); if (!$s) { bc_404('事業所が見つかりません'); return; } $ym = bc_ym(bc_g('ym')) ?: substr(bc_today(), 0, 7); $ar = bc_gi('area'); $sp = bc_gi('sp'); $n = bc_gi('n') === 24 ? 24 : 12; $as = bc_area_opts($sid, 'すべての区域'); $ss = array(0 => '種類の合計'); foreach (bc_species() as $k => $x) $ss[$k] = $x[0]; if (!isset($as[$ar])) $ar = 0; if (!isset($ss[$sp])) $sp = 0;
    $from = bc_add_months($ym . '-01', 1 - $n); $facts = bc_facts($sid, $from, bc_month_end($ym . '-01')); $m = bc_months($sid, $ym, $n, $ar, 0, $sp, $facts); $pick = array_values(array_filter($facts, fn($f) => !$ar || (int)$f['aid'] === $ar)); $what = $as[$ar] . '・' . $ss[$sp];
    bc_head('推移のグラフ｜' . BC_NAME); bc_top('sites'); echo '<style>' . bc_chart_css() . '</style><p class="mut">' . bc_slink($s) . '</p>' . bc_h1('捕獲数の推移', bc_a('CSV に書き出す', 'csv', array('t' => 'months', 'site' => $sid)));
    echo '<form class="bar noprint"><input type="hidden" name="p" value="trend"><input type="hidden" name="site" value="' . $sid . '"><label class="mut">終わりの月 <input type="text" name="ym" value="' . h($ym) . '" style="width:110px"></label><select name="n" aria-label="期間"><option value="12">12か月</option><option value="24"' . ($n === 24 ? ' selected' : '') . '>24か月</option></select>'; foreach (array('area' => array($as, $ar, '区域'), 'sp' => array($ss, $sp, '虫の種類')) as $k => $x) { echo '<select name="' . $k . '" aria-label="' . $x[2] . '">'; foreach ($x[0] as $i => $l) echo '<option value="' . $i . '"' . ($i === $x[1] ? ' selected' : '') . '>' . h($l) . '</option>'; echo '</select>'; } echo '<button class="btn sm">見る</button></form>';
    echo '<div class="card"><h2>月ごとの捕獲数（' . h($what) . '）</h2>' . bc_columns(bc_month_points($m), array('title' => '月ごとの捕獲数 ' . $what, 'every' => $n === 24 ? 2 : 1, 'w' => 760, 'min' => 600)) . bc_chart_note($m) . '<details class="box"><summary>表で見る</summary>' . bc_month_table($m) . '</details><p class="mut">調査の回数や台数が変わると、合計も変わります。月どうしを比べるときは、表の「1台・1回あたり」もあわせて見てください。</p></div>';
    if (!$ar && count(bc_areas($sid)) > 1) echo '<div class="card"><h2>区域ごと（' . h($ss[$sp]) . '・目盛りは同じ）</h2>' . bc_area_multi($sid, $ym, $n, $sp, $facts) . '</div>';
    $rank = array(); foreach (bc_group($pick, 'tid') as $g) { $x = bc_sum($g, $sp); $rank[] = array($x['total'] ?? -1, $g[0], $x); } usort($rank, fn($a, $b) => $b[0] <=> $a[0]); $top = max(1, $rank[0][0] ?? 1);
    echo '<div class="card"><h2>トラップごと（この期間・' . h($ss[$sp]) . '）</h2>' . bc_table(array('番号', '置き場所', '捕獲数', '調べた回数', '未調査・調べられない'), array_map(fn($r) => array('<a href="' . h(bc_u('trap', array('id' => $r[1]['tid']))) . '"><b>' . h($r[1]['no']) . '</b></a><br><span class="mut">' . h($r[1]['aname']) . '</span>', h($r[1]['place']), $r[2]['total'] === null ? bc_tag('unknown', '未調査') : '<div style="display:flex;align-items:center;gap:8px"><b style="min-width:3.2em;text-align:right">' . $r[2]['total'] . '匹</b><span style="flex:1;min-width:60px"><i style="display:block;height:12px;border-radius:0 4px 4px 0;background:#257de0;width:' . round(100 * $r[2]['total'] / $top, 1) . '%"></i></span></div>', $r[2]['done'] . '回', $r[2]['blank'] + $r[2]['na'] ? ($r[2]['blank'] + $r[2]['na']) . '回' : '0回'), $rank), 'この期間の調査はありません。') . '</div>';
    $bs = bc_by_species($pick); echo '<div class="card"><h2>種類ごと（この期間・' . h($as[$ar]) . '）</h2>' . bc_table(array('種類', '捕獲数'), array_map(fn($k, $c) => array(h(bc_sname((int)$k)), $c . '匹'), array_keys($bs), $bs), '捕獲した記録はありません（調べていないトラップのことは分かりません）。') . '</div>' . bc_chart_js(); bc_foot();
}
/** 区域ごとの小さいグラフを、同じ目盛りで並べる。 */
function bc_area_multi(int $sid, string $ym, int $n, int $sp, array $facts): string
{
    $ms = array(); $max = 0; foreach (bc_areas($sid) as $a) { $m = bc_months($sid, $ym, $n, (int)$a['id'], 0, $sp, $facts); if (!array_sum(array_column($m, 'all'))) continue; $ms[] = array($a, $m); foreach ($m as $x) $max = max($max, (int)$x['v']); }
    $o = '<div class="multi">'; foreach ($ms as [$a, $m]) $o .= '<div><h3>' . h($a['name']) . '</h3>' . bc_columns(bc_month_points($m), array('title' => $a['name'] . ' の月ごとの捕獲数', 'w' => 340, 'h' => 160, 'min' => 280, 'max' => $max, 'every' => $n === 24 ? 6 : 3)) . '</div>'; return $o . '</div>' . bc_chart_note(array_merge(array(), ...array_column($ms, 1)));
}

/* ----- 原因と対策 ----- */
function bc_page_cases(): void
{
    $all = bc_g('f') === 'all'; bc_head('原因と対策｜' . BC_NAME); bc_top('cases'); echo bc_msgs(bc_flash(), '') . bc_h1('基準を超えた所などの、原因と対策', bc_a($all ? 'まだのものだけ' : '終わったものも見る', 'cases', $all ? array() : array('f' => 'all')) . bc_a('CSV に書き出す', 'csv', array('t' => 'cases'))) . '<div class="card">' . bc_case_table(bc_cases(0, !$all), true) . '<p class="mut">調査の数が決めた基準を超えると、自動で入ります。同じ所・同じ種類の記録が終わっていないあいだは、続きとして扱います。</p></div>'; bc_foot();
}
function bc_check_case(array $v): string
{
    if ($v['found_on'] > bc_today()) return '見つけた日が、今日より後になっています。';
    foreach (array('told_on' => '知らせた日', 'done_on' => '対策が終わった日', 'check_on' => '確かめた日') as $k => $l) if ($v[$k] !== '' && ($v[$k] > bc_today() || $v[$k] < $v['found_on'])) return $l . 'は、見つけた日から今日までの日付で入れてください。';
    if ($v['done_on'] !== '' && $v['action'] === '') return '対策が終わった日を入れるときは、した対策も入れてください。'; if ($v['done_on'] === '' && $v['action'] !== '') return 'した対策が入っています。対策が終わった日も入れてください（途中のことは「お客様の返事」か社内のメモへ）。';
    if ($v['check_on'] !== '' && $v['done_on'] === '') return '確かめた日の前に、対策が終わった日を入れてください。'; if ($v['check_on'] !== '' && $v['check_on'] < $v['done_on']) return '確かめた日が、対策が終わった日より前になっています。';
    return ($v['check_on'] !== '') !== ($v['check_how'] !== '') ? '効果の確かめは、確かめた日と、確かめ方と結果の両方を入れてください。' : '';
}
function bc_page_case_edit(int $id): void
{
    $x = $id ? bc_get('cases', $id) : array('site_id' => bc_gi('site'), 'found_on' => bc_today(), 'area_id' => 0); $s = $x ? bc_site((int)$x['site_id']) : null; if (!$s) { bc_404('記録か事業所が見つかりません'); return; } $sid = (int)$s['id']; $err = ''; $v = $x; $sp = bc_spec('case'); $lk = !empty($x['survey_id']); $as = bc_area_opts($sid, '事業所の全体'); $back = bc_u('site', array('id' => $sid));
    if (bc_post() && isset($_POST['del']) && $id) { if ($lk) $err = '調査の数から作った記録は、調査のほうを直してください。'; else { bc_tx(function () use ($id) { bc_delete_files('case', $id); bc_exec('DELETE FROM cases WHERE id = ?', array($id)); }); bc_flash('記録を消しました。'); bc_go($back); return; } }
    elseif (bc_post()) {
        [$v, $err] = bc_read($sp, $lk ? array('found_on' => $x['found_on'], 'what' => $x['what']) + $_POST : $_POST); $v['area_id'] = $lk ? (int)$x['area_id'] : (int)bc_p('area_id'); if ($err === '' && !isset($as[$v['area_id']])) $err = '区域の値が選ぶ欄にありません。'; if ($err === '') $err = bc_check_case($v);
        if ($err === '') { $first = true; if ($id) $first = bc_tx(function () use ($id, $v) { bc_update('cases', $id, $v); return bc_once(); }); else { $id = bc_add('cases', $v + array('site_id' => $sid)); $first = $id > 0; } $fe = $first ? bc_save_files('case', $id, $_FILES['photo'] ?? array(), bc_p('cap', 120), isset($_POST['pub']) ? 1 : 0) : ''; bc_flash($first ? '保存しました。' . ($fe !== '' ? '【写真】' . $fe : '') : 'この記録は、もう保存されています。'); bc_go($back); return; }
    }
    if ($lk) $sp = array_values(array_filter($sp, fn($f) => !in_array($f['k'], array('found_on', 'what'), true)));
    bc_edit_form($id ? '原因と対策' : '見つけたことを足す', $sp, $v, $err, $id && !$lk ? 'この記録を消す' : '', 'cases', $s['name'] . '　' . $s['cname'], $lk ? '<div class="note"><b>' . h($x['found_on']) . '</b>　' . h($x['what']) . '</div>' : '<div style="max-width:420px">' . bc_select('area_id', $as, (string)($v['area_id'] ?? 0), '区域') . '</div>', bc_photo_input()); if ($id) echo '<div class="card"><h2>付いている写真</h2>' . bc_files_block('case', $id) . '</div>'; echo bc_shrink_js(); bc_foot();
}

/* ----- 薬剤 ----- */
function bc_chem_table(array $a, bool $who): string
{
    return bc_table(array_merge(array('使った日'), $who ? array('事業所') : array(), array('薬剤と量', '場所', '使った人')), array_map(fn($m) => array_merge(array((bc_can_edit('', $m['used_on']) ? '<a href="' . h(bc_u('chem_edit', array('id' => $m['id']))) . '">' : '<span>') . '<b style="white-space:nowrap">' . h($m['used_on']) . '</b>' . (bc_can_edit('', $m['used_on']) ? '</a>' : '</span>')), $who ? array(bc_slink($m, 'site_id', 'sname')) : array(), array('<b>' . h($m['name']) . '</b>　' . h($m['amount'] . bc_unit($m['unit'])) . ($m['dilute'] !== '' ? '（' . h($m['dilute']) . '）' : '') . '<br><span class="mut">' . h((bc_chem_classes()[$m['cls']] ?? '表示の区分は未確認') . ($m['reg'] !== '' ? '・' . $m['reg'] : '')) . '</span>', h(trim($m['aname'] . ' ' . $m['place'])) . ($m['target'] !== '' ? '<br><span class="mut">対象 ' . h($m['target']) . '</span>' : ''), h($m['person']))), $a), '薬剤の使用記録はまだありません。', true);
}
function bc_page_chems(): void
{
    bc_head('薬剤の使用記録｜' . BC_NAME); bc_top('chems'); echo bc_msgs(bc_flash(), '') . bc_h1('薬剤の使用記録', bc_office() ? bc_a('CSV に書き出す', 'csv', array('t' => 'chems')) : '') . '<div class="note">使ったことの記録です。薬剤が使えるか、量や使い方が正しいかは判断しません。製品の表示と安全データシート（SDS）、お客様の決まりを確かめてください。</div><div class="card"><p class="mut">足すのは、事業所の画面からです。</p>' . bc_chem_table(array_slice(bc_chems(), 0, 200), true) . '</div>'; bc_foot();
}
function bc_page_chem_edit(int $id): void
{
    $x = $id ? bc_get('chems', $id) : array('site_id' => bc_gi('site'), 'used_on' => bc_today(), 'area_id' => 0, 'person' => $_SESSION['bc_person'] ?? ''); $s = $x ? bc_site((int)$x['site_id']) : null; if (!$s) { bc_404('薬剤の記録か事業所が見つかりません'); return; } if ($id && !bc_can_edit('', $x['used_on'])) { bc_404('この記録は、事務の合言葉で入ったときだけ直せます（現場で直せるのは' . BC_FIELD_EDIT_DAYS . '日以内の記録です）', 403); return; }
    $sid = (int)$s['id']; $err = ''; $v = $x; $sp = bc_spec('chem'); if (!bc_office()) $sp = array_values(array_filter($sp, fn($f) => $f['k'] !== 'memo')); $as = bc_area_opts($sid, '（区域の外・全体）'); $back = bc_u('site', array('id' => $sid));
    if (bc_post() && isset($_POST['del']) && $id) { if (!bc_office()) { bc_404('記録を消せるのは、事務の合言葉で入ったときだけです', 403); return; } bc_exec('DELETE FROM chems WHERE id = ?', array($id)); bc_flash('薬剤の記録を消しました。'); bc_go($back); return; }
    if (bc_post()) {
        [$v, $err] = bc_read($sp, $_POST); $v['area_id'] = (int)bc_p('area_id'); if ($err === '' && !isset($as[$v['area_id']])) $err = '区域の値が選ぶ欄にありません。'; if ($err === '') $err = bc_check_chem($v);
        if ($err === '') { $_SESSION['bc_person'] = $v['person']; $ok = true; if ($id) bc_update('chems', $id, $v); else $ok = bc_add('chems', $v + array('site_id' => $sid)) > 0; $ok ? bc_flash('薬剤の記録を保存しました。') : bc_dup(); bc_go($back); return; }
    }
    bc_edit_form($id ? '薬剤の記録を直す' : '薬剤を使った', $sp, $v, $err, $id && bc_office() ? 'この記録を消す' : '', 'chems', $s['name'], '<div class="note">使う前に、製品の表示と安全データシート（SDS）、お客様の工場の決まりを確かめてください。この画面は、使ってよいかを判断しません。</div><div style="max-width:420px">' . bc_select('area_id', $as, (string)$v['area_id'], '区域') . '</div>'); bc_foot();
}
function bc_check_chem(array $v): string { if ($v['used_on'] > bc_today()) return '使った日が、今日より後になっています。'; if ((float)$v['amount'] <= 0) return '使った量は、0 より大きい数で入れてください。'; return $v['told_on'] !== '' && $v['told_on'] > bc_today() ? 'お客様に知らせた日が、今日より後になっています。' : ''; }

/* ----- 月次の報告 ----- */
function bc_claim_check(string $t, bool $ok): string { $w = $ok ? '' : bc_claim($t); return $w !== '' ? '「' . $w . '」という言い切りがあります。調べた範囲のことだけを書いているか読み直して、下の「読み直した」に印を付けてから、もう一度保存してください。' : ''; }
function bc_page_report(): void
{
    $sid = bc_gi('site'); $ym = bc_ym(bc_g('ym')) ?: substr(bc_add_months(substr(bc_today(), 0, 7) . '-01', -1), 0, 7); $s = bc_site($sid); $err = ''; $r = $s ? bc_one('SELECT * FROM reports WHERE site_id = ? AND ym = ?', array($sid, $ym)) : null; $cm = (string)($r['comment'] ?? ''); $df = (string)($r['draft'] ?? ''); $sent = (string)($r['sent_on'] ?? '');
    if ($s && bc_post()) {
        $t = bc_p('comment');
        if (isset($_POST['drop'])) { bc_report_save($sid, $ym, array('draft' => '', 'draft_by' => '')); bc_flash('下書きを捨てました。'); }
        elseif (isset($_POST['sent'])) { $x = bc_p('sent_on', 30); $d = bc_date($x); if ($x !== '' && ($d === '' || $d > bc_today() || $d < $ym . '-01')) { $err = '送った日「' . $x . '」は、報告の月から今日までの日付で入れてください。'; $sent = $x; } else { bc_report_save($sid, $ym, array('sent_on' => $d)); bc_flash('送った日を保存しました。'); } }
        else { $err = bc_claim_check($t, isset($_POST['read_ok'])); if ($err === '') { bc_report_save($sid, $ym, array('comment' => $t) + (isset($_POST['adopt']) ? array('draft' => '', 'draft_by' => '') : array())); bc_flash(isset($_POST['adopt']) ? '下書きを確かめて、報告のひとことにしました。' : 'ひとことを保存しました。'); } elseif (isset($_POST['adopt'])) $df = $t; else $cm = $t; }
        if ($err === '') { bc_go(bc_u('report', array('site' => $sid, 'ym' => $ym))); return; }
    }
    bc_head('月次の報告｜' . BC_NAME); bc_top('report'); echo bc_msgs(bc_flash(), $err) . bc_h1('月次の報告') . '<form class="bar noprint"><input type="hidden" name="p" value="report"><select name="site" aria-label="事業所"><option value="0">すべての事業所</option>'; foreach (bc_sites() as $x) echo '<option value="' . $x['id'] . '"' . ((int)$x['id'] === $sid ? ' selected' : '') . '>' . h($x['cname'] . ' ' . $x['name']) . '</option>'; echo '</select><label class="mut">年月 <input type="text" name="ym" value="' . h($ym) . '" style="width:120px"></label><button class="btn sm">見る</button></form>';
    if (!$s) { echo '<div class="card"><h2>' . h($ym) . ' の報告</h2>' . bc_table(array('事業所', 'この月の調査', '捕獲数', '送った日', ''), array_map(function ($x) use ($ym) { $m = bc_month($x, $ym); $a = array('site' => $x['id'], 'ym' => $ym); return array(bc_slink($x) . '<br><span class="mut">' . h($x['cname']) . '</span>', count($m['surveys']) . ' 回', $m['surveys'] ? h(bc_sum_text($m['sum'])) : '調査なし', ($m['report']['sent_on'] ?? '') !== '' ? h($m['report']['sent_on']) : '—', bc_a('報告を作る', 'report', $a) . ' ' . bc_a('印刷する', 'print', array('f' => 'month') + $a)); }, bc_sites()), '事業所はまだありません。', true) . '</div>'; bc_foot(); return; }
    $ok = '<label class="c"><input type="checkbox" name="read_ok" value="1"> <span>「問題なし」などの言い切りは、調べた範囲のことだと分かるように書いた（読み直した）</span></label>'; $m = bc_month($s, $ym); $mo = bc_months($sid, $ym);
    if ($df !== '') echo '<div class="card"><h2>AI の下書き</h2><div class="note">' . h($r['draft_by'] ?? '') . ' の下書きです。確かめて直し、押すまで報告に入りません。</div><form method="post">' . bc_csrf() . '<textarea name="comment" aria-label="AI の下書き" style="min-height:120px">' . h($df) . '</textarea>' . $ok . '<p class="bar" style="margin-top:8px"><button class="btn sm" name="adopt" value="1">確かめて報告に入れる</button><button class="btn gray sm" name="drop" value="1">捨てる</button></p></form></div>';
    echo '<style>' . bc_chart_css() . '</style><div class="card"><h2>' . h($s['cname'] . '　' . $s['name'] . '　' . $ym) . '</h2><form method="post">' . bc_csrf() . '<label class="f" for="cm">お客様へのひとこと（報告に載ります）</label><textarea id="cm" name="comment" style="min-height:110px">' . h($cm) . '</textarea>' . $ok . '<p class="bar" style="margin-top:8px"><button class="btn sm">保存する</button>' . bc_a('報告を印刷する', 'print', array('f' => 'month', 'site' => $sid, 'ym' => $ym)) . '</p></form><form method="post" class="bar">' . bc_csrf() . '<label class="mut">送った日 <input type="text" name="sent_on" value="' . h($sent) . '" placeholder="' . h(bc_today()) . '" style="width:140px"></label><button class="btn gray sm" name="sent" value="1">送った日を保存</button></form></div>';
    $ph = 0; foreach ($m['surveys'] as $v) $ph += count(bc_files('survey', (int)$v['id'], true)); echo '<div class="card"><h2>この月の調査</h2>' . bc_survey_table($m['surveys'], false) . '<p>この月の捕獲数：<b>' . h($m['surveys'] ? bc_sum_text($m['sum']) : '調査なし') . '</b>　前の月：' . h($m['prev']['all'] ? bc_sum_text($m['prev']) : '調査なし') . '</p>' . ($m['sum']['blank'] ? '<div class="note">未調査のトラップがあります。報告にも「未調査」と印刷します。</div>' : '') . '<p class="mut">報告に載る写真 ' . $ph . ' 枚・基準を超えた所 ' . ($m['limits'] ? count($m['over']) . ' 件' : '（基準が決まっていない）') . '・薬剤 ' . count($m['chems']) . ' 件</p></div><div class="card"><h2>月ごとの捕獲数</h2>' . bc_columns(bc_month_points($mo), array('title' => '月ごとの捕獲数', 'w' => 760, 'min' => 600)) . bc_chart_note($mo) . '<details class="box"><summary>表で見る</summary>' . bc_month_table($mo) . '</details></div>' . bc_chart_js(); bc_foot();
}

/* ----- 決まり・設定 ----- */
function bc_page_rules(): void
{
    bc_head('決まりと出どころ｜' . BC_NAME); bc_top('rules');
    echo '<div class="card"><h1>決まりと出どころ</h1><div class="note">' . h(bc_disclaimer()) . '</div>' . bc_table(array('決まり', '中身', '出どころ'), array_map(fn($r) => array('<b>' . h($r[0]) . '</b>', h($r[1]), '<span class="mut">' . h($r[2]) . '</span>'), bc_rule_rows()), '', true) . '</div><div class="card"><h2>この台帳では決められないこと（確かめる先）</h2>' . bc_table(array('確かめること', '確かめる先'), array_map(fn($r) => array(h($r[0]), h($r[1])), bc_ask_rows()), '', true) . '</div><div class="card"><h2>確かめた法令の版（' . BC_CHECKED_ON . '）</h2><ul>';
    foreach (bc_laws() as $l) echo '<li><a href="https://laws.e-gov.go.jp/law/' . h($l['id']) . '" rel="noopener">' . h($l['name']) . '</a>（' . h($l['num']) . '）<br><span class="mut">' . h($l['ver']) . '</span></li>'; echo '</ul><h2>厚生労働省の公表物</h2><ul>'; foreach (bc_sources() as $s) echo '<li><a href="' . h($s[1]) . '" rel="noopener">' . h($s[0]) . '</a></li>'; echo '</ul></div>'; bc_foot();
}
function bc_page_settings(): void
{
    $err = '';
    if (bc_post() && isset($_POST['sp'])) {
        $N = is_array($_POST['s'] ?? null) ? $_POST['s'] : array(); $stop = is_array($_POST['stop'] ?? null) ? $_POST['stop'] : array(); $add = bc_p('new', 40); $up = array(); $seen = array();
        foreach (bc_species() as $k => $x) { $n = is_string($N[$k] ?? null) ? mb_substr(trim(mb_scrub($N[$k], 'UTF-8')), 0, 40) : $x[0]; if ($n === '') $err = '種類の名前が空です。使わないときは「使わない」に印を付けてください。'; if (isset($seen[$n])) $err = '同じ名前の種類が2つあります（' . $n . '）。'; $seen[$n] = 1; $up[$k] = array('name' => $n, 'stop' => isset($stop[$k]) ? 1 : 0); } if ($add !== '' && isset($seen[$add])) $err = '同じ名前の種類があります（' . $add . '）。';
        if ($err === '') { bc_tx(function () use ($up, $add) { foreach ($up as $k => $v) bc_exec('UPDATE species SET name = ? WHERE id = ?', array("\x01" . $k, $k)); foreach ($up as $k => $v) bc_update('species', (int)$k, $v); if ($add !== '') bc_insert('species', array('name' => $add)); }); bc_flash('虫の種類を保存しました。'); bc_go(bc_u('settings')); return; }
    } elseif (bc_post()) { $n = array(); foreach (bc_soon_spec() as $k => [$d, $lo, $hi, $l]) { $x = bc_int(bc_p($k, 10)); if ($x === null || $x < $lo || $x > $hi) { $err = $l . 'は ' . $lo . '〜' . $hi . ' の整数で入れてください。'; break; } $n[$k] = $x; } if ($err === '') { foreach ($n as $k => $x) bc_set('soon_' . $k, (string)$x); bc_flash('保存しました。'); bc_go(bc_u('settings')); return; } }
    bc_head('設定｜' . BC_NAME); bc_top('settings'); echo bc_msgs(bc_flash(), $err) . '<div class="card"><h1>設定</h1><p class="mut">会社で決める値です（法令の値ではありません）。</p><form method="post">' . bc_csrf(); foreach (bc_soon_spec() as $k => [$d, $lo, $hi, $l]) echo '<label class="f" for="s_' . $k . '">' . h($l) . '（' . $lo . '〜' . $hi . '）</label><input type="text" id="s_' . $k . '" name="' . $k . '" value="' . h(isset($_POST[$k]) ? bc_p($k, 10) : (string)bc_soon($k)) . '" inputmode="numeric" style="max-width:140px">';
    echo '<p style="margin-top:14px"><button class="btn">保存する</button></p></form></div><div class="card"><h2>虫の種類</h2><p class="mut">現場で分けやすい呼び名です（公の分類ではありません）。名前を変えると、前の記録の呼び名も変わります。別の虫にするときは、名前を変えずに新しく足してください。</p><form method="post" data-once>' . bc_csrf() . '<div class="scroll-x"><table class="stack"><tr><th>名前</th><th>使わない</th></tr>'; foreach (bc_species() as $k => $x) echo '<tr><td><input type="text" name="s[' . $k . ']" value="' . h($x[0]) . '" aria-label="種類の名前"></td><td><label class="c" style="margin:0"><input type="checkbox" name="stop[' . $k . ']" value="1"' . ($x[1] ? ' checked' : '') . '> <span>使わない</span></label></td></tr>'; echo '<tr><td><input type="text" name="new" placeholder="足す種類の名前" aria-label="足す種類の名前"></td><td></td></tr></table></div><p style="margin-top:12px"><button class="btn" name="sp" value="1">種類を保存する</button></p></form></div>';
    echo '<div class="card"><h2>会社の名前・合言葉など</h2><p>サーバーの kbouchu_config.php で決めます：BC_ORG_NAME（会社の名前）・BC_ORG_TEL（電話）・BC_ORG_REG（報告に出す登録の番号など）・BC_PASS（事務の合言葉）・BC_PASS_FIELD（現場の合言葉）・BC_API_TOKEN（AI の窓口）・BC_FILE_MAX_MB・BC_DATA_DIR・BC_BRAND_COLOR。</p></div><div class="card"><h2>CSV</h2><p class="mut">社内のメモは、どの CSV にも出しません。</p><p class="bar">'; foreach (bc_csv_names() as $t => $l) if ($t !== 'template') echo bc_a($l, 'csv', array('t' => $t)); echo bc_a('トラップを CSV で入れる', 'import') . '</p></div>'; bc_foot();
}

/* ----- CSV ----- */
function bc_csv_out(string $name) { header('Content-Type: text/csv; charset=utf-8'); header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($name . '_' . date('Ymd') . '.csv')); $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF"); return $o; }
/** 表計算で式として動く頭の文字（前に空白や改行があっても、全角でも）には ' を付ける。数だけの値はそのまま。 */
function bc_csv_cell($x): string { $x = (string)$x; return preg_match('/^[\s\x{3000}\x00-\x1F]*[=+\-@＝＋－＠|%]/u', $x) && !preg_match('/^-?\d+(\.\d+)?$/D', $x) || preg_match('/^[\t\r\n]/', $x) ? "'" . $x : $x; }
function bc_put($o, array $row): void { fputcsv($o, array_map('bc_csv_cell', $row), ',', '"', ''); }

function bc_csv_names(): array { return array('clients' => 'お客様', 'sites' => '事業所と期限', 'traps' => 'トラップ', 'limits' => '管理の基準', 'surveys' => '調査の結果', 'cases' => '原因と対策', 'chems' => '薬剤の使用記録', 'months' => '月ごとの捕獲数', 'template' => 'トラップの取り込みの見本'); }
function bc_import_cols(): array { return array('cname' => 'お客様', 'sname' => '事業所', 'aname' => '区域', 'no' => '番号', 'kind' => '種類', 'place' => '置き場所', 'from_on' => '置いた日'); }
function bc_page_csv(): void { $t = bc_g('t'); if (!isset(bc_csv_names()[$t])) { bc_404(); return; } $o = bc_csv_out(bc_csv_names()[$t]); bc_csv_rows($t, function (array $r) use ($o) { bc_put($o, $r); }, bc_gi('site')); fclose($o); }
/** CSV の中身。社内のメモは出さない。調べていないトラップの数は空にして、結果の欄に「未調査」と書く。 */
function bc_csv_rows(string $t, callable $put, int $site = 0): void
{
    $sp = bc_species(); $A = array(); foreach (bc_all('SELECT id, name FROM areas') as $a) $A[(int)$a['id']] = $a['name']; $ss = bc_sites(); if ($site) $ss = array_values(array_filter($ss, fn($s) => (int)$s['id'] === $site));
    if ($t === 'template') { $put(array_values(bc_import_cols())); $put(array('見本食品株式会社', '見本第一工場', '包装室', 'L-01', '捕虫器（ライト）', '北側の出入口の内側', '2026-04-01')); }
    elseif ($t === 'clients') { $put(array('お客様', 'ふりがな', '担当', '電話番号', 'メール', '住所', '報告の送り方', '契約の始まり', '契約の終わり', '事業所の数')); foreach (bc_all('SELECT * FROM clients ORDER BY kana, name') as $c) $put(array($c['name'], $c['kana'], $c['person'], $c['tel'], $c['email'], $c['address'], bc_send_ways()[$c['send']] ?? '未確認', $c['contract_from'], $c['contract_to'], count(bc_sites((int)$c['id'])))); }
    elseif ($t === 'sites') { $put(array('お客様', '事業所', '調査の回数', '状態', '前の定期の調査', '次の期限', '予定の日', '担当')); foreach ($ss as $s) { $d = bc_due($s); $put(array($s['cname'], $s['name'], bc_every()[$s['every']][0] ?? '未確認', bc_site_states()[$s['state']] ?? '', $d['last'], bc_due_text($d), $s['next_on'], $s['next_person'])); } }
    elseif ($t === 'traps') { $put(array_merge(array_values(bc_import_cols()), array('外した日', '図面の位置'))); foreach ($ss as $s) foreach (bc_traps((int)$s['id']) as $x) $put(array($s['cname'], $s['name'], $x['aname'], $x['no'], bc_trap_kinds()[$x['kind']] ?? '', $x['place'], $x['from_on'], $x['to_on'], (int)$x['plan_id'] ? 'あり' : 'なし')); }
    elseif ($t === 'limits') { $put(array('お客様', '事業所', '区域', 'トラップの種類', '虫の種類', '数え方', '何匹を超えたら', '使い始める日', '使い終わる日', 'だれと、いつ決めたか')); foreach ($ss as $s) foreach (bc_limits((int)$s['id']) as $l) $put(array($s['cname'], $s['name'], (int)$l['area_id'] ? $A[(int)$l['area_id']] : 'すべて', $l['kind'] !== '' ? bc_trap_kinds()[$l['kind']] : 'すべて', bc_sname((int)$l['species_id']), bc_pers()[$l['per']] ?? '', $l['n'], $l['from_on'], $l['to_on'], $l['agreed'])); }
    elseif ($t === 'surveys') { $put(array_merge(array('お客様', '事業所', '調べた日', '調査の種類', '区域', '番号', '置き場所', '結果', '合計'), array_column($sp, 0), array('交換した', 'メモ'))); foreach ($ss as $s) foreach (bc_facts((int)$s['id'], '', '9999') as $f) { $v = bc_val($f); $put(array_merge(array($s['cname'], $s['name'], $f['done_on'], bc_survey_kinds()[bc_get('surveys', (int)$f['vid'])['kind']] ?? '', $f['aname'], $f['no'], $f['r_place'] ?? $f['place'], $f['r_st'] === null ? '未調査' : bc_marks()[$f['r_st']], $v ?? ''), array_map(fn($k) => $v === null ? '' : (int)($f['c'][$k] ?? 0), array_keys($sp)), array((int)$f['changed'] ? 'はい' : '', (string)$f['r_note']))); } }
    elseif ($t === 'cases') { $put(array('お客様', '事業所', '区域', '番号', '見つけた日', '見つけたこと', '知らせた日', '知らせ方', 'お客様の返事', '原因の見立て', '理由', 'する人', '予定の日', '対策が終わった日', 'した対策', '確かめた日', '確かめ方と結果', '状態')); foreach (bc_cases($site, false) as $c) $put(array($c['cname'], $c['sname'], $c['aname'], $c['tno'], $c['found_on'], $c['what'], $c['told_on'], $c['told_how'], $c['reply'], bc_causes()[$c['cause']] ?? 'まだ調べていない', $c['cause_text'], $c['who'], $c['plan_on'], $c['done_on'], $c['action'], $c['check_on'], $c['check_how'], array('open' => '対策がまだ', 'check' => '確かめがまだ', 'done' => '終わった')[bc_case_state($c)])); }
    elseif ($t === 'chems') { $put(array('お客様', '事業所', '使った日', '区域', '場所', '薬剤名', '製品の表示の区分', '承認・登録番号', '量', '単位', 'うすめ方', '使い方', '対象', '使った人', '汚さないためにしたこと', 'お客様に知らせた日')); foreach (bc_chems($site) as $m) $put(array($m['cname'], $m['sname'], $m['used_on'], $m['aname'], $m['place'], $m['name'], bc_chem_classes()[$m['cls']] ?? '未確認', $m['reg'], $m['amount'], bc_unit($m['unit']), $m['dilute'], $m['method'], $m['target'], $m['person'], $m['care'], $m['told_on'])); }
    elseif ($t === 'months') { $put(array('お客様', '事業所', '区域', '年月', '調査の回数', '捕獲数', '調べた台数（のべ）', '未調査（のべ）', '調べられない（のべ）')); $ym = substr(bc_today(), 0, 7); foreach ($ss as $s) { $id = (int)$s['id']; $f = bc_facts($id, bc_add_months($ym . '-01', -23), bc_month_end($ym . '-01')); foreach (array(0 => 'すべて') + array_column(bc_areas($id), 'name', 'id') as $aid => $an) foreach (bc_months($id, $ym, 24, (int)$aid, 0, 0, $f) as $m) if ($m['surveys']) $put(array($s['cname'], $s['name'], $an, $m['ym'], $m['surveys'], $m['v'] ?? '未調査', $m['done'], $m['blank'], $m['na'])); } }
}
/** トラップの CSV を読む。1行でも読めなければ何も入れない。戻り値 [足した数, 直した数, エラーの配列, 読まなかった見出し]。空の欄は、前の値を消さない。 */
function bc_import(string $csv): array
{
    if (str_starts_with($csv, "\xEF\xBB\xBF")) $csv = substr($csv, 3); if (!mb_check_encoding($csv, 'UTF-8')) { if (!mb_check_encoding($csv, 'SJIS-win')) return array(0, 0, array('文字コードを読めません。UTF-8 か Shift_JIS で保存してください。'), array()); $csv = mb_convert_encoding($csv, 'UTF-8', 'SJIS-win'); }
    $f = fopen('php://temp', 'r+'); fwrite($f, $csv); rewind($f); $cols = bc_import_cols(); $head = array_map(fn($x) => trim((string)$x), fgetcsv($f, 0, ',', '"', '') ?: array()); $at = array(); foreach ($cols as $k => $l) { $i = array_search($l, $head, true); if ($i !== false) $at[$k] = $i; } $skip = array_values(array_filter(array_diff($head, $cols), 'strlen')); $must = array('cname', 'sname', 'aname', 'no');
    foreach ($must as $k) if (!isset($at[$k])) return array(0, 0, array('見出しの行に「' . $cols[$k] . '」がありません。'), $skip);
    $err = array(); $add = 0; $upd = 0; $line = 1; $seen = array(); $stop = new RuntimeException('import');
    try { bc_tx(function () use ($f, $at, $cols, $must, &$err, &$add, &$upd, &$line, &$seen, $stop) {
        while (($r = fgetcsv($f, 0, ',', '"', '')) !== false) {
            $line++; if (count($r) === 1 && trim((string)$r[0]) === '') continue; if ($line > 3001) { $err[] = '1度に入れられるのは 3,000 行までです。'; break; } $v = array(); $e = '';
            foreach ($at as $k => $i) { $x = trim((string)($r[$i] ?? '')); $v[$k] = mb_substr(preg_match("/^'[\s\x{3000}]*[=+\-@＝＋－＠|%]/u", $x) ? substr($x, 1) : $x, 0, 300); } foreach ($must as $k) if ($v[$k] === '' && !$e) $e = '「' . $cols[$k] . '」が空です';
            if (!$e && ($v['kind'] ?? '') !== '') { $x = array_search($v['kind'], bc_trap_kinds(), true); if ($x === false) $e = '種類「' . $v['kind'] . '」は、' . implode('・', bc_trap_kinds()) . ' のどれかにしてください'; else $v['kind'] = $x; }
            if (!$e && ($v['from_on'] ?? '') !== '') { $x = bc_date($v['from_on']); if ($x === '') $e = '置いた日「' . $v['from_on'] . '」は、暦に無いか読めない日付です'; else $v['from_on'] = $x; }
            $key = json_encode(array($v['cname'], $v['sname'], $v['no'])); if (!$e && isset($seen[$key])) $e = $seen[$key] . ' 行目と同じ番号です'; $seen[$key] ??= $line;
            if (!$e) {
                $c = bc_all('SELECT id FROM clients WHERE name = ?', array($v['cname'])); if (count($c) > 1) $e = '同じ名前のお客様が2つあります。画面から入れてください';
                else {
                    $cid = $c ? (int)$c[0]['id'] : bc_insert('clients', array('name' => $v['cname'])); $s = bc_one('SELECT id FROM sites WHERE client_id = ? AND name = ?', array($cid, $v['sname'])); $sid = $s ? (int)$s['id'] : bc_insert('sites', array('client_id' => $cid, 'name' => $v['sname'], 'state' => 'use')); $a = bc_one('SELECT id FROM areas WHERE site_id = ? AND name = ?', array($sid, $v['aname'])); $aid = $a ? (int)$a['id'] : bc_insert('areas', array('site_id' => $sid, 'name' => $v['aname'], 'sort' => 10 * (1 + count(bc_areas($sid)))));
                    $o = bc_one(BC_TSQL . ' WHERE a.site_id = ? AND t.no = ?', array($sid, $v['no'])); $n = array_filter(array_intersect_key($v, array('kind' => 1, 'place' => 1, 'from_on' => 1)), fn($x) => $x !== '');
                    if (!$o && (($n['place'] ?? '') === '' || ($n['from_on'] ?? '') === '')) $e = '新しいトラップには、置き場所と置いた日が要ります'; else { $w = $n + ($o ?? array('kind' => '', 'to_on' => '')) + array('no' => $v['no']); $e = rtrim(bc_check_trap($w, $aid, (int)($o['id'] ?? 0)), '。'); }
                    if ($e === '') { if ($o) { bc_update('traps', (int)$o['id'], $n + array('area_id' => $aid)); if (($n['kind'] ?? $o['kind']) !== $o['kind']) bc_resync($sid, $w['from_on']); $upd++; } else { bc_insert('traps', $n + array('area_id' => $aid, 'no' => $v['no'])); $add++; } }
                }
            }
            if ($e) { $err[] = $line . ' 行目：' . $e; if (count($err) >= 20) break; }
        }
        if ($line === 1) $err[] = '中身の行がありません。'; if ($err) throw $stop;
    }); } catch (RuntimeException $x) { if ($x !== $stop) throw $x; return array(0, 0, $err, $skip); }
    return array($add, $upd, array(), $skip);
}
function bc_page_import(): void
{
    $err = '';
    if (bc_post()) { $f = $_FILES['csv'] ?? array(); if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || $f['size'] > 5 * 1048576) $err = 'CSV ファイル（5MB まで）を選んでください。'; else { [$a, $u, $e, $sk] = bc_import((string)file_get_contents($f['tmp_name'])); if ($e) $err = "読めない行があるので、何も入れていません。\n" . implode("\n", $e); else { bc_flash('トラップを ' . $a . ' 台足し、' . $u . ' 台を直しました。' . ($sk ? '読まなかった列：' . mb_strimwidth(implode('・', $sk), 0, 120, '…') . '。' : '')); bc_go(bc_u('sites')); return; } } }
    bc_head('トラップを CSV で入れる｜' . BC_NAME); bc_top('sites'); echo '<div class="card"><h1>トラップを CSV で入れる</h1>' . bc_msgs('', $err) . '<p>見出しの行は、見本のとおりにしてください。お客様・事業所・区域が無ければ作ります。同じ事業所に同じ番号があれば、入っている欄だけを直します（空の欄は前の値を残します）。1行でも読めなければ、何も入れません。UTF-8 と Shift_JIS を読めます。</p><p>' . bc_a('見本の CSV', 'csv', array('t' => 'template')) . '</p><form method="post" enctype="multipart/form-data">' . bc_csrf() . '<input type="file" name="csv" accept=".csv,text/csv" aria-label="CSV"><p style="margin-top:12px"><button class="btn">読み込む</button></p></form></div>'; bc_foot();
}

/* ----- ファイル ----- */
function bc_page_file(int $id): void
{
    $f = bc_get('files', $id); $path = $f ? bc_dir() . '/files/' . basename((string)$f['path']) : ''; if (!$f || !is_file($path) || (!bc_office() && !in_array($f['owner'], array('survey', 'plan'), true))) { bc_404('ファイルが見つかりません'); return; }
    header('Content-Type: ' . (in_array($f['mime'], array('image/jpeg', 'application/pdf'), true) ? $f['mime'] : 'application/octet-stream')); header('X-Content-Type-Options: nosniff'); header('X-Robots-Tag: noindex'); header('Cache-Control: private, no-store'); header("Content-Disposition: inline; filename*=UTF-8''" . rawurlencode($f['mime'] === 'application/pdf' ? 'document_' . $id . '.pdf' : 'photo_' . $id . '.jpg')); readfile($path);
}
function bc_page_file_edit(int $id): void
{
    $f = bc_get('files', $id); if (!$f || !bc_post()) { bc_404(); return; } $o = (int)$f['owner_id'];
    if (isset($_POST['del'])) { bc_tx(function () use ($id, $f) { if ($f['owner'] === 'plan') bc_exec('UPDATE traps SET plan_id = 0, px = NULL, py = NULL WHERE plan_id = ?', array($id)); bc_exec('DELETE FROM files WHERE id = ?', array($id)); }); @unlink(bc_dir() . '/files/' . basename((string)$f['path'])); } elseif (in_array($f['owner'], array('survey', 'case'), true)) bc_update('files', $id, array('pub' => ($_POST['pub'] ?? '') === '1' ? 1 : 0));
    bc_go(array('site' => bc_u('site', array('id' => $o)), 'plan' => bc_u('map', array('site' => $o)), 'survey' => bc_u('survey', array('id' => $o)), 'case' => bc_u('case_edit', array('id' => $o)))[$f['owner']]);
}

/* ================= AI（MCP）の窓口 ================= */
// 読むだけ＋下書きだけ。防犯上の情報・町名と番地・連絡先・社内のメモ・鍵の番号と居場所・写真は、ここから出さない。
function bc_api_mcp(): void
{
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); header('X-Robots-Tag: noindex');
    $out = function (int $c, array $a): void { http_response_code($c); echo json_encode($a, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); }; $tok = (string)BC_API_TOKEN;
    if ($tok === '' || BC_DEMO) { $out(404, array('ok' => false, 'error' => 'AI の窓口は閉じています（BC_API_TOKEN が空）')); return; }
    if (!bc_post()) { $out(405, array('ok' => false, 'error' => 'POST で呼んでください')); return; }
    if (!bc_gate('mcp_fail.json')) { $out(429, array('ok' => false, 'error' => '合言葉の間違いが続いたため、しばらく止めています')); return; }
    if (!hash_equals($tok, (string)($_SERVER['HTTP_X_KBOUCHU_TOKEN'] ?? ''))) { usleep(300000); $out(401, array('ok' => false, 'error' => '合言葉（トークン）が違います')); return; }
    bc_gate_ok('mcp_fail.json'); $in = json_decode((string)file_get_contents('php://input'), true); if (!is_array($in)) { $out(400, array('ok' => false, 'error' => '本文は JSON で送ってください')); return; }
    $res = bc_mcp_cmd(is_string($in['cmd'] ?? null) ? $in['cmd'] : '', is_array($in['args'] ?? null) ? $in['args'] : array());
    if (isset($res['_error'])) { $out($res['_code'], array('ok' => false, 'error' => $res['_error'])); return; } $out(200, array('ok' => true, 'result' => $res));
}
function bc_mcp_site(array $s): array { $d = bc_due($s); return array('id' => (int)$s['id'], 'client_id' => (int)$s['client_id'], 'client' => $s['cname'], 'name' => $s['name'], 'every' => bc_every()[$s['every']][0] ?? null, 'state' => bc_site_states()[$s['state']] ?? null, 'due' => array('text' => bc_due_text($d), 'state' => $d['st'], 'date' => $d['date'] ?: null, 'last' => $d['last'] ?: null, 'why' => $d['why']), 'next_on' => $s['next_on'] ?: null); }
function bc_mcp_counts(array $c): array { $o = array(); foreach ($c as $k => $n) $o[bc_sname((int)$k)] = $n; return $o; }
function bc_mcp_sum(array $s): array { return array('text' => bc_sum_text($s), 'total' => $s['total'], 'traps_checked' => $s['done'], 'traps_not_surveyed' => $s['blank'], 'traps_could_not_check' => $s['na']); }
function bc_mcp_survey(array $v): array
{
    $f = bc_facts(0, '', '', (int)$v['id']); $ls = bc_limits((int)$v['site_id'], $v['done_on']);
    return array('id' => (int)$v['id'], 'site_id' => (int)$v['site_id'], 'done_on' => $v['done_on'], 'since' => $v['since'] ?: null, 'kind' => bc_survey_kinds()[$v['kind']] ?? null, 'is_ai_draft' => $v['status'] === 'draft', 'result' => bc_mcp_sum(bc_sum($f)), 'limits_agreed' => (bool)$ls, 'over_agreed_limit' => array_values(array_map(fn($x) => $x['where'] . '：' . bc_over_text($x), bc_over($f, $ls))), 'findings' => $v['findings'],
        'traps' => array_map(fn($x) => array('no' => $x['no'], 'area' => $x['aname'], 'place' => $x['r_place'] ?? $x['place'], 'result' => $x['r_st'] === null ? '未調査' : bc_marks()[$x['r_st']], 'total' => bc_val($x), 'counts' => (object)bc_mcp_counts($x['c']), 'note' => (string)$x['r_note']), $f));
}
function bc_mcp_case(array $c): array { return array('id' => (int)$c['id'], 'site_id' => (int)$c['site_id'], 'site' => $c['sname'], 'where' => bc_case_where($c), 'found_on' => $c['found_on'], 'what' => $c['what'], 'told_client_on' => $c['told_on'] ?: null, 'client_reply' => $c['reply'], 'cause' => bc_causes()[$c['cause']] ?? null, 'cause_reason' => $c['cause_text'], 'planned_on' => $c['plan_on'] ?: null, 'action' => $c['action'], 'action_done_on' => $c['done_on'] ?: null, 'effect_checked_on' => $c['check_on'] ?: null, 'effect' => $c['check_how'], 'state' => array('open' => '対策がまだ', 'check' => '効果の確かめがまだ', 'done' => '終わった')[bc_case_state($c)]); }
function bc_mcp_chem(array $m): array { return array('site_id' => (int)$m['site_id'], 'site' => $m['sname'], 'used_on' => $m['used_on'], 'area' => $m['aname'], 'place' => $m['place'], 'name' => $m['name'], 'label_class' => bc_chem_classes()[$m['cls']] ?? null, 'reg_no' => $m['reg'], 'amount' => $m['amount'] . bc_unit($m['unit']), 'dilute' => $m['dilute'], 'method' => $m['method'], 'target' => $m['target'], 'care' => $m['care']); }
/** MCP の命令（試験から直接呼べるように分けてある）。 */
function bc_mcp_cmd(string $cmd, array $a): array
{
    $note = bc_disclaimer() . '「未調査」「調べられない」（total が null）は、0匹という意味ではない。連絡先・所在地・人の名前・図面・写真・社内のメモは、この窓口からは出さない。'; $int = fn(string $k) => is_numeric($a[$k] ?? null) ? (int)$a[$k] : 0; $str = fn(string $k, int $n = 300) => is_scalar($a[$k] ?? null) ? mb_substr(trim(mb_scrub((string)$a[$k], 'UTF-8')), 0, $n) : ''; $bad = fn(string $e, int $c = 400) => array('_error' => $e, '_code' => $c); $sid = $int('site_id'); $site = bc_site($sid);
    if ($cmd === 'summary') { $n = array('over' => 0, 'near' => 0, 'unknown' => 0); $ss = bc_sites(); foreach ($ss as $s) { $x = bc_due($s)['st']; if (isset($n[$x])) $n[$x]++; } return array('today' => bc_today(), 'org' => BC_ORG_NAME, 'clients' => bc_count('SELECT COUNT(*) FROM clients'), 'sites' => count($ss), 'overdue' => $n['over'], 'soon' => $n['near'], 'unknown' => $n['unknown'], 'cases_not_finished' => count(bc_cases()), 'surveys_with_unsurveyed_traps' => count(bc_unfinished()), 'reports_not_sent' => count(bc_unsent()), 'ai_drafts_waiting' => bc_count("SELECT COUNT(*) FROM surveys WHERE status = 'draft'") + bc_count("SELECT COUNT(*) FROM reports WHERE draft <> ''"), 'note' => $note); }
    if ($cmd === 'sites') { if (!$sid) return array('sites' => array_map('bc_mcp_site', bc_sites()), 'note' => $note); if (!$site) return $bad('事業所が見つかりません', 404); return array('site' => bc_mcp_site($site), 'traps' => array_map(fn($t) => array('no' => $t['no'], 'area' => $t['aname'], 'kind' => bc_trap_kinds()[$t['kind']] ?? null, 'place' => $t['place'], 'from_on' => $t['from_on'], 'to_on' => $t['to_on'] ?: null), bc_traps($sid)), 'species' => array_values(array_column(bc_species(false), 0)), 'agreed_limits' => array_map(fn($l) => array('text' => bc_limit_text($l), 'from_on' => $l['from_on'], 'to_on' => $l['to_on'] ?: null, 'agreed' => $l['agreed']), bc_limits($sid)), 'note' => $note); }
    if ($cmd === 'surveys') { if (!$site) return $bad('site_id の事業所が見つかりません', 404); return array('site' => $site['name'], 'surveys' => array_map('bc_mcp_survey', bc_all('SELECT * FROM surveys WHERE site_id = ? ORDER BY done_on DESC, id DESC LIMIT ' . max(1, min(12, $int('limit') ?: 3)), array($sid))), 'note' => $note); }
    if ($cmd === 'cases') return array('cases' => array_map('bc_mcp_case', bc_cases($sid, empty($a['include_done']))), 'note' => $note);
    if ($cmd === 'chems') return array('chems' => array_map('bc_mcp_chem', array_slice(bc_chems($sid), 0, 100)), 'note' => $note . '薬剤が使えるか、量や使い方が正しいかは判断しない。');
    if ($cmd === 'trend') { if (!$site) return $bad('site_id の事業所が見つかりません', 404); $ym = bc_ym($str('ym')) ?: substr(bc_today(), 0, 7); $f = bc_facts($sid, bc_add_months($ym . '-01', -11), bc_month_end($ym . '-01')); $R = fn(array $ms) => array_map(fn($m) => array('ym' => $m['ym'], 'surveys' => $m['surveys']) + ($m['surveys'] ? bc_mcp_sum($m) : array('text' => '調査なし', 'total' => null)), $ms); $o = array(); foreach (bc_areas($sid) as $x) $o[$x['name']] = $R(bc_months($sid, $ym, 12, (int)$x['id'], 0, 0, $f)); return array('site' => $site['name'], 'all' => $R(bc_months($sid, $ym, 12, 0, 0, 0, $f)), 'areas' => $o, 'note' => $note); }
    if ($cmd === 'month') { if (!$site) return $bad('site_id の事業所が見つかりません', 404); $ym = bc_ym($str('ym')); if ($ym === '') return $bad('ym は 2026-04 の形で入れてください'); $m = bc_month($site, $ym); return array('site' => bc_mcp_site($site), 'ym' => $ym, 'surveys' => array_map('bc_mcp_survey', $m['surveys']), 'total' => $m['surveys'] ? bc_mcp_sum($m['sum']) : array('text' => '調査なし', 'total' => null), 'previous_month' => $m['prev']['all'] ? bc_mcp_sum($m['prev']) : array('text' => '調査なし', 'total' => null), 'by_species' => (object)bc_mcp_counts(bc_by_species($m['facts'])), 'agreed_limits' => array_map('bc_limit_text', $m['limits']), 'over_agreed_limit' => array_map(fn($x) => $x['done_on'] . ' ' . $x['where'] . '：' . bc_over_text($x), $m['over']), 'cases' => array_map('bc_mcp_case', $m['cases']), 'chems' => array_map('bc_mcp_chem', $m['chems']), 'comment' => $m['report']['comment'] ?? '', 'sent_on' => ($m['report']['sent_on'] ?? '') ?: null, 'note' => $note); }
    if ($cmd === 'draft_survey') {
        if (!$site || $site['state'] !== 'use') return $bad('site_id の、調査中の事業所が見つかりません'); $sp = array_values(array_filter(bc_spec('survey'), fn($f) => $f['k'] !== 'memo')); [$v, $e] = bc_read($sp, $a); if ($e === '') $e = bc_check_survey($v, $site, 0); if ($e !== '') return $bad($e); $by = array(); foreach (bc_traps($sid) as $t) if (bc_live($t, $v['done_on'])) $by[$t['no']] = $t; $names = array(); foreach (bc_species(false) as $k => $n) $names[$n[0]] = $k; $rows = array();
        foreach (is_array($a['traps'] ?? null) ? $a['traps'] : array() as $x) {
            $no = is_scalar($x['no'] ?? null) ? (string)$x['no'] : ''; if (!isset($by[$no])) return $bad('番号「' . mb_substr($no, 0, 30) . '」のトラップは、その日にこの事業所にありません'); if (isset($rows[$no])) return $bad('番号「' . $no . '」が2回あります'); $c = array(); foreach (is_array($x['counts'] ?? null) ? $x['counts'] : array() as $n => $k) { if (!isset($names[$n])) return $bad('虫の種類「' . mb_substr((string)$n, 0, 30) . '」は登録にありません（sites で site_id を渡すと、使える種類が分かります）'); $c[$names[$n]] = is_scalar($k) ? (string)$k : 'x'; }
            [$r, $e] = bc_read_trap(array('st' => $x['st'] ?? '', 'c' => $c, 'note' => $x['note'] ?? ''), $no); if ($e !== '') return $bad($e); if ($r) $rows[$no] = $r;
        }
        if (!$rows) return $bad('traps に、調べたトラップを1台以上入れてください'); $id = bc_tx(function () use ($v, $sid, $rows, $by, $str) { $id = bc_insert('surveys', $v + array('site_id' => $sid, 'status' => 'draft', 'draft_by' => $str('by', 60) ?: 'AI の窓口')); foreach ($rows as $no => $r) bc_put_row($id, $by[$no], $r); return $id; });
        return array('draft_id' => $id, 'result' => bc_sum_text(bc_sum(bc_facts(0, '', '', $id))), 'review' => '台帳のホームの「AI の下書き」で、人が数を確かめて「確かめて記録にする」を押すまで、期限・集計・報告に入りません。', 'path' => '?p=survey&id=' . $id, 'note' => $note);
    }
    if ($cmd === 'draft_report') { if (!$site) return $bad('site_id の事業所が見つかりません'); $ym = bc_ym($str('ym')); $t = $str('comment', 4000); if ($ym === '' || $t === '') return $bad('ym（2026-04 の形）と comment を入れてください'); $w = bc_claim($t); if ($w !== '') return $bad('「' . $w . '」という言い切りは使えません。調べた範囲の数と、未調査の台数を書いてください'); bc_report_save($sid, $ym, array('draft' => $t, 'draft_by' => $str('by', 60) ?: 'AI の窓口')); return array('review' => '「月次の報告」で人が「確かめて報告に入れる」を押すまで、報告に入りません。', 'path' => '?p=report&site=' . $sid . '&ym=' . $ym); }
    if ($cmd === 'rules') return array('rules' => array_map(fn($r) => array('title' => $r[0], 'text' => $r[1], 'basis' => $r[2]), bc_rule_rows()), 'ask' => array_map(fn($r) => array('what' => $r[0], 'where' => $r[1]), bc_ask_rows()), 'laws' => bc_laws(), 'sources' => bc_sources(), 'checked_on' => BC_CHECKED_ON, 'note' => $note);
    return $bad('知らない cmd です: ' . mb_substr($cmd, 0, 40));
}

/* ================= デモの見本 ================= */
/** 見本は、同時に開かれても1回だけ入れる。 */
function bc_demo_once(): void { bc_tx(function () { if (bc_set('demo') === 'seed') { bc_set('demo', 'done'); bc_demo_seed(); } }); }
function bc_demo_seed(): void { $f = BC_HOME . '/demo_seed/seed.php'; if (is_file($f)) { require_once $f; bc_demo_seed_run(); } }
