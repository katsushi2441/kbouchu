<?php
/**
 * Kurage 防虫管理台帳 — 印刷（独自の書式）。お客様への月次の報告・調査1回分の報告・空の調査表・図面。
 * 連絡先・現場への連絡・社内のメモは印刷しない。未調査のトラップは「未調査」と印刷し、0匹とは書かない。
 * MIT License / (c) 株式会社エクスブリッジ
 */
function bc_print_head(string $title, bool $land = false): void
{
    header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff'); header('Referrer-Policy: same-origin'); header('X-Frame-Options: SAMEORIGIN');
    if (!BC_DEMO) header('X-Robots-Tag: noindex');
    $w = $land ? '277mm' : '190mm';
    echo '<!doctype html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">' . (!BC_DEMO ? '<meta name="robots" content="noindex">' : '') . '<title>' . h($title) . '</title><style>'
       . '@page{size:A4 ' . ($land ? 'landscape' : 'portrait') . ';margin:10mm}*{box-sizing:border-box}body{margin:0;font-family:"Hiragino Sans","Noto Sans JP","Noto Sans CJK JP","Yu Gothic",sans-serif;color:#000;font-size:9.5pt;line-height:1.5;background:#e8ebf2}'
       . '.sheet{background:#fff;max-width:' . $w . ';margin:12px auto;padding:9mm;box-shadow:0 1px 4px rgba(0,0,0,.15)}h1{font-size:15pt;text-align:center;margin:0 0 3mm;letter-spacing:.08em}h2{font-size:11pt;margin:4mm 0 2mm;border-left:4px solid #3f5aa6;padding-left:2mm;break-after:avoid}h3{font-size:9.5pt;margin:0 0 1mm;break-after:avoid}'
       . 'table{border-collapse:collapse;width:100%;margin:0 0 3mm}tr{break-inside:avoid}th,td{border:1px solid #000;padding:1.2mm 1.6mm;vertical-align:top;text-align:left;word-break:break-word}th{background:#e8edf8;font-weight:700;font-size:8.5pt}thead{display:table-header-group}.nb{white-space:nowrap}'
       . '.un{font-weight:700;text-decoration:underline}.mut{color:#444;font-size:8.5pt}.foot{font-size:8pt;color:#333;margin-top:3mm;border-top:1px solid #999;padding-top:2mm}.bar{max-width:' . $w . ';margin:10px auto 0;display:flex;gap:8px;flex-wrap:wrap;padding:0 6px}.bar button,.bar a{font-size:14px;padding:7px 14px;border-radius:8px;border:1px solid #3f5aa6;background:#fff;color:#2b3f7a;text-decoration:none;cursor:pointer}'
       . '.to{font-size:12pt;border-bottom:1px solid #000;display:inline-block;padding:0 8mm 1mm 0;margin-bottom:2mm}.from{text-align:right;font-size:9.5pt}.box{border:1px solid #000;padding:2mm 3mm;margin:0 0 3mm;white-space:pre-wrap}.fig{break-inside:avoid}.ph{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:3mm;margin:0 0 3mm}.ph figure{margin:0;break-inside:avoid}.ph img{width:100%;height:42mm;object-fit:contain;background:#f2f4f7;border:1px solid #999}.ph figcaption{font-size:8pt}'
       . bc_chart_css() . '.multi{display:grid;grid-template-columns:repeat(2,minmax(0,1fr))!important;gap:3mm}.multi>div{break-inside:avoid}'
       . '@media print{body{background:#fff}.sheet{box-shadow:none;margin:0;padding:0;max-width:none}.bar{display:none}*{-webkit-print-color-adjust:exact;print-color-adjust:exact}}@media(max-width:760px){.scroll-x{overflow-x:auto}.sheet{padding:4mm;margin:6px}.scroll{overflow-x:auto}.scroll table{min-width:640px}.ph{grid-template-columns:repeat(2,minmax(0,1fr))}.multi{grid-template-columns:minmax(0,1fr)!important}}'
       . '</style></head><body>';
}
function bc_print_bar(string $more = ''): void { echo '<div class="bar"><button onclick="print()">印刷する</button>' . $more . '<a href="' . h(bc_u()) . '">台帳に戻る</a></div><div class="sheet">'; }
function bc_print_foot(): void { echo '<p class="foot">' . h(bc_disclaimer()) . '「未調査」「調べられない」は、0匹という意味ではありません。</p></div></body></html>'; }
function bc_pun(string $s, string $w = '未確認'): string { return $s !== '' ? nl2br(h($s)) : '<span class="un">' . h($w) . '</span>'; }
function bc_ptable(array $head, array $rows, string $empty): string
{
    if (!$rows) return '<p>' . h($empty) . '</p>';
    $o = '<div class="scroll"><table><thead><tr>'; foreach ($head as $x) $o .= '<th>' . h($x) . '</th>'; $o .= '</tr></thead><tbody>';
    foreach ($rows as $r) { $o .= '<tr>'; foreach ($r as $c) $o .= '<td>' . $c . '</td>'; $o .= '</tr>'; } return $o . '</tbody></table></div>';
}
function bc_page_print(int $id): void
{
    $f = bc_g('f'); $s = bc_site(bc_gi('site'));
    if ($f === 'sheet' && $s) { bc_print_sheet($s); return; }
    if ($f === 'map' && $s) { bc_print_map($s); return; }
    if (!bc_office()) { bc_404('この印刷は、事務の合言葉で入ったときだけ開けます', 403); return; }
    if ($f === 'month' && $s && ($ym = bc_ym(bc_g('ym'))) !== '') { bc_print_month($s, $ym); return; }
    if ($f === 'survey' && ($v = bc_get('surveys', $id)) && $v['status'] === '') { bc_print_survey($v); return; }
    bc_404('印刷するものが見つかりません');
}
function bc_print_from(): string { return '<p class="from">' . h(BC_ORG_NAME) . (BC_ORG_TEL !== '' ? '　' . h(BC_ORG_TEL) : '') . (BC_ORG_REG !== '' ? '<br>' . h(BC_ORG_REG) : '') . '<br>作成日 ' . h(bc_today()) . '</p>'; }
function bc_print_surveys(array $vs): string
{
    return bc_ptable(array('調べた日', '種類', '捕獲の期間', '調べた人', '調べた台数'), array_map(function ($v) { $x = bc_sum(bc_facts(0, '', '', (int)$v['id'])); return array('<span class="nb">' . h($v['done_on']) . '</span>' . ($v['t_from'] !== '' || $v['t_to'] !== '' ? '<br>' . h($v['t_from'] . '〜' . $v['t_to']) : ''), h(bc_survey_kinds()[$v['kind']] ?? '') . ((int)$v['area_id'] ? '<br>' . h((string)(bc_get('areas', (int)$v['area_id'])['name'] ?? '')) . 'だけ' : ''), $v['since'] !== '' ? h($v['since']) . ' から ' . bc_days($v['since'], $v['done_on']) . '日' : bc_pun(''), h($v['person']), $x['done'] . '／' . $x['all'] . '台' . ($x['blank'] ? '<br><span class="un">未調査 ' . $x['blank'] . '台</span>' : '') . ($x['na'] ? '<br><span class="un">調べられない ' . $x['na'] . '台</span>' : '')); }, $vs), '');
}
function bc_print_cell(?array $f, bool $over): string
{
    if (!$f) return '対象外'; $v = bc_val($f); $n = (string)$f['r_note'] !== '' ? '<br><span class="mut">' . nl2br(h($f['r_note'])) . '</span>' : '';
    return ($v === null ? '<span class="un">' . ($f['r_st'] === 'na' ? '調べられない' : '未調査') . '</span>' : '<b>' . $v . '匹</b>' . ($over ? ' <b class="nb">基準を超えた</b>' : '') . ($v ? '<br>' . h(bc_counts_text($f['c'])) : '')) . ((int)$f['changed'] ? '<br><span class="mut">交換した</span>' : '') . $n;
}
/** トラップ別の表（列＝調査。多いときは4回ずつに分ける）。 */
function bc_print_traps(array $vs, array $facts, array $over): string
{
    $by = array(); $tr = array(); foreach ($facts as $f) { $by[(int)$f['tid']][(int)$f['vid']] = $f; $tr[(int)$f['tid']] ??= $f; } $ov = array(); foreach ($over as $x) if ($x['trap_id']) $ov[$x['trap_id'] . ':' . $x['vid']] = 1; $o = '';
    foreach (array_chunk($vs, 4) as $ch) $o .= bc_ptable(array_merge(array('区域', '番号', '置き場所'), array_column($ch, 'done_on')), array_map(fn($t) => array_merge(array(h($t['aname']), '<b class="nb">' . h($t['no']) . '</b>', h($t['r_place'] ?: $t['place'])), array_map(fn($v) => bc_print_cell($by[(int)$t['tid']][(int)$v['id']] ?? null, isset($ov[$t['tid'] . ':' . $v['id']])), $ch)), array_values($tr)), '');
    return $o;
}
/** 区域 × 種類の表（調べた分だけ）。 */
function bc_print_areas(array $facts): string
{
    $sp = array_keys(bc_by_species($facts)); $rows = array(); foreach (bc_group($facts, 'aid') as $g) { $x = bc_sum($g); $c = bc_by_species($g); $rows[] = array_merge(array(h($g[0]['aname']), $x['total'] === null ? '<span class="un">未調査</span>' : '<b>' . $x['total'] . '</b>'), array_map(fn($k) => $x['total'] === null ? '—' : (string)($c[$k] ?? 0), $sp), array($x['blank'] + $x['na'] ? '<span class="un">のべ ' . ($x['blank'] + $x['na']) . '台</span>' : '0台')); }
    return bc_ptable(array_merge(array('区域', '合計（匹）'), array_map(fn($k) => bc_sname((int)$k), $sp), array('未調査・調べられない')), $rows, '');
}
function bc_print_limits(array $ls): string { return $ls ? '<ul style="margin:0 0 3mm;padding-left:5mm">' . implode('', array_map(fn($l) => '<li>' . h(bc_limit_text($l)) . '　<span class="mut">（決めたとき：' . h($l['agreed']) . '）</span></li>', $ls)) . '</ul>' : '<p><span class="un">管理の基準は決まっていません</span>（超えたかどうかは出していません）。</p>'; }
function bc_print_cases(array $a): string
{
    return bc_ptable(array('見つけた日', '所・見つけたこと', '原因の見立て', '対策', '効果の確かめ'), array_map(fn($c) => array('<span class="nb">' . h($c['found_on']) . '</span>', nl2br(h($c['what'])), ($c['cause'] !== '' ? h(bc_causes()[$c['cause']]) : '<span class="un">まだ調べていない</span>') . ($c['cause_text'] !== '' ? '<br>' . h($c['cause_text']) : ''), $c['done_on'] !== '' ? h($c['done_on']) . '<br>' . nl2br(h($c['action'])) : '<span class="un">対策がまだ</span>' . ($c['plan_on'] !== '' ? '<br><span class="nb">予定 ' . h($c['plan_on']) . '</span>' : '') . ($c['who'] !== '' ? '<br>' . h($c['who']) : ''), $c['check_on'] !== '' ? h($c['check_on']) . '<br>' . h($c['check_how']) : '<span class="un">まだ</span>'), $a), '');
}
function bc_print_photos(array $vs, array $cases = array()): string
{
    $o = ''; $put = function (string $d, array $f) use (&$o) { $o .= '<figure><img src="' . h(bc_u('file', array('id' => $f['id']))) . '" alt=""><figcaption>' . h($d . ' ' . bc_file_caption($f)) . '</figcaption></figure>'; };
    foreach ($vs as $v) foreach (bc_files('survey', (int)$v['id'], true) as $f) $put($v['done_on'], $f); foreach ($cases as $c) foreach (bc_files('case', (int)$c['id'], true) as $f) $put(bc_case_where($c), $f); return $o !== '' ? '<h2>写真</h2><div class="ph">' . $o . '</div>' : '';
}
function bc_print_month(array $s, string $ym): void
{
    $m = bc_month($s, $ym); $id = (int)$s['id']; [$y, $mo] = array_map('intval', explode('-', $ym)); $from = bc_add_months($ym . '-01', -11); $facts = bc_facts($id, $from, bc_month_end($ym . '-01')); $ms = bc_months($id, $ym, 12, 0, 0, 0, $facts); $open = count(array_filter($m['cases'], 'bc_case_open'));
    bc_print_head('防虫の月次の報告 ' . $s['cname'] . ' ' . $s['name'] . ' ' . $ym); bc_print_bar();
    echo '<h1>防虫の月次の報告　' . $y . '年' . $mo . '月</h1><div class="to">' . h($s['cname']) . '　' . h($s['name']) . '　御中</div>' . bc_print_from(); if (($m['report']['comment'] ?? '') !== '') echo '<div class="box">' . h($m['report']['comment']) . '</div>';
    echo '<table><tr><th style="width:56mm">この月の調査</th><td>' . ($m['surveys'] ? count($m['surveys']) . ' 回' : '<span class="un">調査の記録はありません</span>（この月のようすは分かりません）') . '</td></tr><tr><th>捕獲数（調べた分の合計）</th><td>' . ($m['surveys'] ? h(bc_sum_text($m['sum'])) : '—') . '</td></tr><tr><th>前の月</th><td>' . h($m['prev']['all'] ? bc_sum_text($m['prev']) : '調査なし') . '</td></tr><tr><th>決めた基準を超えた所</th><td>' . (!$m['limits'] ? '<span class="un">基準が決まっていません</span>' : ($m['over'] ? '<b>' . count($m['over']) . ' 件</b>' : ($m['sum']['total'] !== null ? '調べた分では、超えた記録はありません' : '—'))) . '</td></tr><tr><th>対策か確かめがまだのもの（作成日の時点）</th><td>' . ($open ? '<b>' . $open . ' 件</b>' : '記録はありません') . '</td></tr></table>';
    if ($m['surveys']) echo '<h2>調査</h2>' . bc_print_surveys($m['surveys']); foreach ($m['surveys'] as $v) if ($v['findings'] !== '') echo '<div class="box">' . h($v['done_on'] . '　' . $v['findings']) . '</div>';
    echo '<h2>会社とお客様で決めた管理の基準</h2>' . bc_print_limits($m['limits']);
    if ($m['over']) echo '<h2>基準を超えた所</h2>' . bc_ptable(array('調べた日', '所', '数'), array_map(fn($x) => array('<span class="nb">' . h($x['done_on']) . '</span>', h($x['where']), h(bc_over_text($x))), $m['over']), '');
    if ($m['cases']) echo '<h2>原因と対策（作成日の時点）</h2>' . bc_print_cases($m['cases']);
    echo '<div class="fig"><h2>月ごとの捕獲数（12か月・全部の区域・種類の合計）</h2>' . bc_columns(bc_month_points($ms), array('title' => '月ごとの捕獲数', 'w' => 720, 'h' => 220)) . bc_chart_note($ms) . '</div>' . bc_print_month_rows($ms);
    if (count(bc_areas($id)) > 1) echo '<h2>区域ごとの推移（目盛りは同じ）</h2>' . bc_area_multi($id, $ym, 12, 0, $facts);
    if ($m['surveys']) echo '<h2>区域・種類ごとの捕獲数（この月）</h2>' . bc_print_areas($m['facts']) . '<h2>トラップごとの結果（この月）</h2>' . bc_print_traps($m['surveys'], $m['facts'], $m['over']);
    echo '<h2>薬剤の使用記録（この月）</h2>' . bc_ptable(array('使った日', '薬剤名・製品の表示', '量・うすめ方', '場所・使い方', '使った人', '汚さないためにしたこと'), array_map(fn($c) => array('<span class="nb">' . h($c['used_on']) . '</span>', '<b>' . h($c['name']) . '</b><br>' . bc_pun(bc_chem_classes()[$c['cls']] ?? '') . ($c['reg'] !== '' ? '<br>' . h($c['reg']) : ''), h($c['amount'] . bc_unit($c['unit'])) . ($c['dilute'] !== '' ? '<br>' . h($c['dilute']) : ''), h(trim($c['aname'] . ' ' . $c['place'])) . ($c['method'] !== '' ? '<br>' . h($c['method']) : '') . ($c['target'] !== '' ? '<br>対象 ' . h($c['target']) : ''), h($c['person']), bc_pun($c['care'], '記入なし')), array_reverse($m['chems'])), 'この月に、薬剤を使った記録はありません。') . bc_print_photos($m['surveys'], $m['cases']); bc_print_foot();
}
/** 12か月の数を、横に並べた小さい表で（6か月ずつ）。 */
function bc_print_month_rows(array $ms): string
{
    $o = ''; foreach (array_chunk($ms, 6) as $c) $o .= '<table><tr><th style="width:26mm">月</th>' . implode('', array_map(fn($m) => '<th>' . h($m['ym']) . '</th>', $c)) . '</tr><tr><th>捕獲数（匹）</th>' . implode('', array_map(fn($m) => '<td>' . ($m['v'] === null ? '<span class="un">' . ($m['surveys'] ? '未調査' : '調査なし') . '</span>' : $m['v']) . '</td>', $c)) . '</tr><tr><th>調査・のべ台数</th>' . implode('', array_map(fn($m) => '<td>' . ($m['surveys'] ? $m['surveys'] . '回・' . $m['done'] . '台' . ($m['part'] ? '＊' : '') : '—') . '</td>', $c)) . '</tr></table>'; return $o;
}
function bc_print_survey(array $v): void
{
    $s = bc_site((int)$v['site_id']); $f = bc_facts(0, '', '', (int)$v['id']); $ls = bc_limits((int)$s['id'], $v['done_on']); $ov = array_map(fn($x) => $x + array('vid' => (int)$v['id'], 'done_on' => $v['done_on']), array_values(bc_over($f, $ls))); $x = bc_sum($f);
    bc_print_head('防虫の調査の報告 ' . $s['name'] . ' ' . $v['done_on']); bc_print_bar(); echo '<h1>防虫の調査の報告</h1><div class="to">' . h($s['cname']) . '　' . h($s['name']) . '　御中</div>' . bc_print_from() . bc_print_surveys(array($v)) . '<p>捕獲数：<b>' . h(bc_sum_text($x)) . '</b></p>' . ($v['findings'] !== '' ? '<div class="box">' . h($v['findings']) . '</div>' : '') . '<h2>会社とお客様で決めた管理の基準</h2>' . bc_print_limits($ls);
    if ($ls) echo $ov ? '<h2>基準を超えた所</h2>' . bc_ptable(array('所', '数'), array_map(fn($o) => array(h($o['where']), h(bc_over_text($o))), $ov), '') : ($x['total'] !== null ? '<p>調べた分では、決めた基準を超えた所の記録はありません。</p>' : '');
    echo '<h2>区域・種類ごとの捕獲数</h2>' . bc_print_areas($f) . '<h2>トラップごとの結果</h2>' . bc_print_traps(array($v), $f, $ov) . bc_print_photos(array($v)); bc_print_foot();
}
/** 現場で書き込む空の調査表。数は台帳に入れ直す。 */
function bc_print_sheet(array $s): void
{
    $sp = array_values(array_column(bc_species(false), 0)); bc_print_head('調査表 ' . $s['name'], true); bc_print_bar(); echo '<h1>防虫の調査表</h1><p>' . h($s['cname'] . '　' . $s['name']) . '　／　調べた日　　　　　年　　月　　日　／　調べた人　　　　　　　　　／　前に回収・交換した日　　　　　年　　月　　日</p>';
    $rows = array(); foreach (bc_traps((int)$s['id']) as $t) if (bc_live($t, bc_today())) $rows[] = array_merge(array(h($t['aname']), '<b class="nb">' . h($t['no']) . '</b>', h($t['place']), '<span class="nb">□ 0匹</span><br><span class="nb">□ 不可</span>'), array_fill(0, count($sp), ''), array('')); echo bc_ptable(array_merge(array('区域', '番号', '置き場所', '結果'), $sp, array('メモ・調べられない理由')), $rows, '置いてあるトラップはありません。') . '<p class="mut">捕獲が無いときは「0匹」に印を付けます。印も数も無い行は「未調査」です。</p>'; bc_print_foot();
}
function bc_print_map(array $s): void
{
    $id = (int)$s['id']; $lf = bc_last_facts($id); $ov = bc_over_traps($id, $lf); $ts = array_values(array_filter(bc_traps($id), fn($t) => bc_live($t, bc_today()))); $ps = bc_files('plan', $id); bc_print_head('図面 ' . $s['name'], true); echo '<style>' . bc_map_css() . '.plan{break-inside:avoid;width:fit-content;max-width:100%}.plan img{width:auto;max-width:min(100%,257mm);max-height:122mm}</style>'; bc_print_bar(); echo '<h1>トラップの配置　' . h($s['cname'] . ' ' . $s['name']) . '</h1><p>' . h(BC_ORG_NAME) . '　作成日 ' . h(bc_today()) . ($lf ? '　数は ' . h(reset($lf)['done_on']) . ' の調査の結果' : '') . '</p>' . bc_map_legend();
    foreach ($ps as $i => $p) echo '<h2>' . h($p['caption'] ?: '図面 ' . ($i + 1)) . '</h2>' . bc_plan_html($p, $ts, $lf, $ov); if (!$ps) echo '<p>図面はまだありません。</p>'; bc_print_foot();
}
