<?php
/**
 * Kurage 防虫管理台帳 — グラフ（SVG・外部の部品なし）。1つの系列だけを1色で描く。
 * 調べていない月・回は棒を描かず「未調査」「調査なし」と書く（0匹の棒と見分けがつくように）。
 * MIT License / (c) 株式会社エクスブリッジ
 */
/** 目盛りの上の端。1・2・5 の並びのきりのよい数。 */
function bc_nice(int $max): int { if ($max <= 4) return 4; $p = 10 ** (int)floor(log10($max)); foreach (array(1, 2, 4, 5, 8, 10) as $k) if ($k * $p >= $max) return (int)($k * $p); return $max; }
/**
 * 縦の棒。$pts = [ ['l'=>下の文字, 'v'=>数|null, 'none'=>数が無いときの文字, 'part'=>一部だけ調べた, 'tip'=>説明] ]
 * $o: title=読み上げの題 w,h=大きさ max=目盛りの上（並べて比べるとき、そろえる） line=[数, 文字]（決めた基準） every=下の文字の間引き
 */
function bc_columns(array $pts, array $o = array()): string
{
    $W = $o['w'] ?? 640; $H = $o['h'] ?? 220; $L = 38; $R = 10; $line = $o['line'] ?? null; $T = $line ? 40 : 20; $B = 40; $n = max(1, count($pts)); $vs = array_filter(array_column($pts, 'v'), 'is_int');
    $max = bc_nice(max($o['max'] ?? 0, $vs ? max($vs) : 0, $line ? $line[0] : 0)); $band = ($W - $L - $R) / $n; $bw = min(24, $band - 4); $y = fn($v) => round($T + ($H - $T - $B) * (1 - $v / $max), 1); $base = $y(0); $top = $vs ? max($vs) : null; $lab = false;
    $s = '<div class="viz scroll-x"><svg viewBox="0 0 ' . $W . ' ' . $H . '" style="min-width:' . ($o['min'] ?? min($W, 560)) . 'px" role="group" aria-label="' . h($o['title'] ?? '捕獲数') . '">';
    foreach (array(0, $max / 4, $max / 2, $max * 3 / 4, $max) as $g) if ($g == (int)$g && ($g == 0 || $g == $max || $g == $max / 2 || $H > 170)) $s .= '<line class="' . ($g == 0 ? 'ax' : 'gr') . '" x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . $y($g) . '" y2="' . $y($g) . '"/><text class="tk" x="' . ($L - 6) . '" y="' . ($y($g) + 4) . '" text-anchor="end">' . number_format($g) . '</text>';
    $bars = ''; $txt = '';
    foreach (array_values($pts) as $i => $p) {
        $cx = round($L + $band * ($i + 0.5), 1); $v = $p['v']; $tip = h($p['tip'] ?? $p['l']); $bars .= '<g class="pt" tabindex="0" role="img" aria-label="' . $tip . '" data-tip="' . $tip . '"><rect class="hit" x="' . round($L + $band * $i, 1) . '" y="' . $T . '" width="' . round($band, 1) . '" height="' . ($H - $T) . '"/>';
        if ($v === null) $txt .= '<text class="no" text-anchor="start" transform="translate(' . ($cx + 4) . ' ' . ($base - 6) . ') rotate(-90)">' . h($p['none'] ?? '未調査') . '</text>';
        elseif ($v > 0) { $yy = $y($v); $r = min(4, $bw / 2, $base - $yy); $x = $cx - $bw / 2; $bars .= '<path class="vb" d="M' . $x . ' ' . $base . 'V' . ($yy + $r) . 'Q' . $x . ' ' . $yy . ' ' . ($x + $r) . ' ' . $yy . 'H' . ($x + $bw - $r) . 'Q' . ($x + $bw) . ' ' . $yy . ' ' . ($x + $bw) . ' ' . ($yy + $r) . 'V' . $base . 'Z"/>'; }
        $bars .= '</g>'; $last = $i === $n - 1; if ($v !== null && (($v === $top && $top > 0 && !$lab) || $last || $v === 0)) { $txt .= '<text class="vl" x="' . $cx . '" y="' . ($y($v) - 6) . '" text-anchor="middle">' . number_format($v) . '</text>'; if ($v === $top) $lab = true; }
        if ($i % ($o['every'] ?? 1) === 0 || $last) $txt .= '<text class="tk" x="' . $cx . '" y="' . ($base + 16) . '" text-anchor="middle">' . h($p['l']) . '</text>'; if (!empty($p['part']) && $v !== null) $txt .= '<text class="tk" x="' . $cx . '" y="' . ($base + 31) . '" text-anchor="middle">＊</text>';
    }
    $s .= $bars . $txt; if ($line) $s .= '<line class="lim" x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . $y($line[0]) . '" y2="' . $y($line[0]) . '"/><line class="lim" x1="' . $L . '" x2="' . ($L + 26) . '" y1="10" y2="10"/><text class="lt" x="' . ($L + 32) . '" y="14">' . h($line[1]) . '</text>';
    return $s . '</svg></div>';
}
function bc_month_points(array $months): array
{
    return array_map(function ($m) { $l = (int)substr($m['ym'], 5) . '月'; return array('l' => $l, 'v' => $m['v'], 'none' => $m['surveys'] ? '未調査' : '調査なし', 'part' => $m['part'], 'tip' => $m['ym'] . '：' . ($m['surveys'] ? bc_sum_text($m) . '・調査 ' . $m['surveys'] . '回' : '調査なし')); }, $months);
}
/** グラフと同じ中身の表。 */
function bc_month_table(array $months): string
{
    $o = '<div class="scroll-x scroll"><table class="num"><thead><tr><th>月</th><th class="n">調査</th><th class="n">捕獲数</th><th class="n">調べた台数（のべ）</th><th class="n">1台・1回あたり</th><th class="n">未調査</th><th class="n">調べられない</th></tr></thead><tbody>';
    foreach ($months as $m) $o .= '<tr><td>' . h($m['ym']) . '</td><td class="n">' . ($m['surveys'] ? $m['surveys'] . '回' : '調査なし') . '</td><td class="n">' . ($m['v'] !== null ? number_format($m['v']) . '匹' : ($m['surveys'] ? '<b class="un">未調査</b>' : '—')) . '</td><td class="n">' . $m['done'] . '</td><td class="n">' . ($m['done'] ? number_format($m['v'] / $m['done'], 1) : '—') . '</td><td class="n">' . $m['blank'] . '</td><td class="n">' . $m['na'] . '</td></tr>';
    return $o . '</tbody></table></div>';
}
function bc_chart_note(array $months): string { $a = array(); if (array_filter($months, fn($m) => $m['part'] && $m['v'] !== null)) $a[] = '＊ 未調査か調べられないトラップがあった月。数は、調べた分だけです'; if (array_filter($months, fn($m) => $m['v'] === null)) $a[] = '「調査なし」「未調査」は、0匹という意味ではありません'; return $a ? '<p class="mut vn">' . h(implode('。', $a)) . '。</p>' : ''; }
function bc_chart_css(): string
{
    return '.viz svg{width:100%;height:auto;display:block;font-family:inherit}.viz text{font-size:12px;fill:#666}.viz .vl{fill:#191919;font-weight:700}.viz .no{fill:#666;font-size:11px}.viz .gr{stroke:#e7e7e7}.viz .ax{stroke:#c2c2c2}.viz .vb{fill:#257de0}.viz .hit{fill:transparent}.viz .pt{outline:none}.viz .pt:hover .vb,.viz .pt:focus .vb{fill:#1757ac}.viz .pt:focus-visible .hit{stroke:#1757ac;stroke-width:1.5}.viz .lim{stroke:#666;stroke-width:1.5;stroke-dasharray:6 4}.viz .lt{fill:#191919;font-weight:700;stroke:#fff;stroke-width:3px;paint-order:stroke}'
        . '.multi{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}.multi>*{min-width:0;break-inside:avoid}.multi h3{margin:0 0 2px;font-size:13.5px}@media(max-width:760px){.multi{grid-template-columns:minmax(0,1fr)}}table.num td.n,table.num th.n{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}.un{text-decoration:underline}.vn{margin:4px 0 8px}#vtip{position:fixed;z-index:9;background:#191919;color:#fff;font-size:12.5px;font-weight:700;border-radius:8px;padding:6px 10px;max-width:260px;pointer-events:none}';
}
function bc_chart_js(): string
{
    return '<div id="vtip" class="noprint" hidden></div><script>(function(){var t=document.getElementById("vtip");function show(g,x,y){t.textContent=g.dataset.tip;t.hidden=false;var w=t.offsetWidth,h=t.offsetHeight;t.style.left=Math.max(6,Math.min(innerWidth-w-6,x-w/2))+"px";t.style.top=Math.max(6,y-h-12)+"px"}document.querySelectorAll(".viz").forEach(function(v){v.scrollLeft=v.scrollWidth});document.querySelectorAll(".viz .pt").forEach(function(g){g.addEventListener("pointermove",function(e){show(g,e.clientX,e.clientY)});g.addEventListener("pointerleave",function(){t.hidden=true});g.addEventListener("focus",function(){var r=g.getBoundingClientRect();show(g,r.left+r.width/2,r.top+20)});g.addEventListener("blur",function(){t.hidden=true})})})()</script>';
}
