<?php
// デモのトップ：Kurage 防虫管理台帳 の説明。台帳の画面は kbouchu.php
$base = is_file(__DIR__ . '/kbouchu_seido.php') ? __DIR__ : dirname((string)$_SERVER['SCRIPT_FILENAME']);
require $base . '/kbouchu_seido.php';
$url = 'https://proto.exbridge.jp/kbouchu/';
$title = '防虫管理のシステム｜捕虫器・トラップの捕獲数の記録・推移のグラフ・月次の報告（Kurage 防虫管理台帳）';
$desc = '害虫駆除会社のための、食品工場などの防虫管理のシステムのデモです。捕虫器・トラップごとの捕獲数の記録、図面の上の位置、管理の基準を超えた所の一覧、原因と対策の追跡、薬剤の使用記録、月次の報告の印刷まで。スマホで現場から記録できます。';
$share = '【Kurage 防虫管理台帳】害虫駆除会社が、食品工場などのトラップの捕獲数と対策を1つの台帳で管理するシステムのデモ。スマホで記録、基準を超えた所は確かめるまで追跡、推移のグラフつきの月次の報告まで。';
$faq = array(
    array('管理の基準の数は、入っていますか？', '入っていません。何匹を超えたら対策するかは、会社とお客様が契約に合わせて決めて入れます。この台帳を作るときに調べた範囲では、食品工場のトラップの捕獲数について、国が決めた数は見つかりませんでした。基準を入れるまで「超えた所」の一覧は出ません。'),
    array('調べていないトラップは、報告でどうなりますか？', '「未調査」と印刷します。0匹にはなりません。荷物があって手が届かなかったときなどは「調べられない」と理由を残せます。グラフでも、調べていない月は棒を出さず文字で示します。'),
    array('防虫の調査は、どのくらいの間隔で行えばよいですか？', '契約で決めた回数を事業所ごとに入れ、そこから次の期限を出します。食品衛生法施行規則 別表第17には、ねずみと昆虫の駆除作業を年2回以上行うこと、効果のある別の方法に替えられることなどが書かれています。お客様の施設でどうするかは、保健所に確かめてください。'),
    array('FSSC22000 などの認証や監査に対応していますか？', '適合を約束するものではありません。記録の形や項目が足りるかは、お客様が受けている認証の審査機関に確かめてください。この台帳は、調べた数・対策・確かめの記録を残し、印刷と CSV で出します。'),
    array('薬剤の選び方や量も出ますか？', '出ません。使った薬剤の名前・表示の区分・量・場所・使った人を残す記録です。使ってよいか、量や使い方は、製品の表示と安全データシート（SDS）、お客様の工場の決まりを確かめてください。'),
    array('AI から使えますか？', 'Claude などから読む MCP の窓口があります。捕獲数の推移・基準を超えた所・対策を読み、調査の記録と月次のひとことの下書きを作れます。下書きは、人が画面で確かめるまで記録にも報告にもなりません。連絡先・人の名前・図面・写真は、窓口から出しません。'),
);
$ld = array('@context' => 'https://schema.org', '@graph' => array(
    array('@type' => 'WebPage', 'name' => $title, 'url' => $url, 'description' => $desc, 'inLanguage' => 'ja'),
    array('@type' => 'SoftwareApplication', 'name' => 'Kurage 防虫管理台帳', 'applicationCategory' => 'BusinessApplication', 'operatingSystem' => 'Web（PHP）', 'url' => $url, 'image' => $url . 'kbouchu-ogp.png', 'description' => $desc, 'publisher' => array('@type' => 'Organization', 'name' => '株式会社エクスブリッジ', 'url' => 'https://exbridge.jp/')),
    array('@type' => 'FAQPage', 'mainEntity' => array_map(fn($q) => array('@type' => 'Question', 'name' => $q[0], 'acceptedAnswer' => array('@type' => 'Answer', 'text' => $q[1])), $faq)),
    array('@type' => 'BreadcrumbList', 'itemListElement' => array(array('@type' => 'ListItem', 'position' => 1, 'name' => 'デモ一覧', 'item' => 'https://proto.exbridge.jp/'), array('@type' => 'ListItem', 'position' => 2, 'name' => 'Kurage 防虫管理台帳', 'item' => $url))),
));
function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
?><!doctype html>
<html lang="ja"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= e($title) ?></title>
<meta name="description" content="<?= e($desc) ?>">
<link rel="canonical" href="<?= e($url) ?>">
<meta name="robots" content="index,follow,max-image-preview:large">
<meta name="color-scheme" content="light only">
<meta property="og:type" content="website"><meta property="og:site_name" content="株式会社エクスブリッジ">
<meta property="og:title" content="<?= e($title) ?>"><meta property="og:description" content="<?= e($desc) ?>">
<meta property="og:url" content="<?= e($url) ?>"><meta property="og:image" content="<?= e($url) ?>kbouchu-ogp.png"><meta property="og:image:width" content="1200"><meta property="og:image:height" content="630"><meta property="og:locale" content="ja_JP">
<meta name="twitter:card" content="summary_large_image"><meta name="twitter:image" content="<?= e($url) ?>kbouchu-ogp.png">
<script type="application/ld+json"><?= json_encode($ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>
<style>
:root{--b:#3f5aa6;--bd:#2b3f7a;--ink:#1b2329;--mut:#55626c;--line:#dbe1ee;--paper:#f6f8fc}
*{box-sizing:border-box}html,body{overflow-x:hidden;max-width:100%}
body{margin:0;background:var(--paper);color:var(--ink);font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","Hiragino Sans","Noto Sans JP",sans-serif;line-height:1.8}
img{max-width:100%;height:auto}a{color:var(--bd)}
.wrap{width:min(1060px,calc(100% - 32px));margin:0 auto}
header{background:#fff;border-bottom:1px solid var(--line)}
header .wrap{display:flex;align-items:center;gap:10px;padding:12px 0}
header a.brand{display:flex;align-items:center;gap:9px;color:var(--ink);text-decoration:none;font-weight:900}
.brand-mark{width:32px;height:32px;object-fit:contain}
.hero{display:grid;grid-template-columns:minmax(0,1.4fr) minmax(0,.8fr);gap:28px;align-items:center;padding:36px 0 18px}
.hero>*{min-width:0}
.eyebrow{display:inline-block;background:#e8edf8;color:var(--bd);border-radius:99px;padding:4px 12px;font-size:12.5px;font-weight:900}
h1{font-size:clamp(25px,5.4vw,40px);line-height:1.35;margin:12px 0}
.lead{color:var(--mut);font-size:16.5px;margin:0 0 14px}
.mascot{width:240px;height:auto;object-fit:contain;justify-self:center}
.btns{display:flex;gap:10px;flex-wrap:wrap}
.btn{display:inline-flex;align-items:center;gap:6px;background:var(--b);color:#fff;font-weight:900;text-decoration:none;padding:13px 24px;border-radius:999px;border:0;font-size:16px;font-family:inherit;cursor:pointer}
.btn.ghost{background:#fff;color:var(--bd);border:1.5px solid var(--b)}
.pshare{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:0 0 18px}
.pshare .btn{padding:7px 15px;font-size:13.5px;background:#fff;color:var(--ink);border:1.5px solid #bcc8e6}
.pshare .btn.xb{background:#1b2329;color:#fff;border-color:#1b2329}.pshare .ok{font-size:13px;color:var(--bd);font-weight:800}
.hint{font-size:13px;color:var(--mut);margin-top:8px}
section{padding:22px 0}
h2{font-size:23px;margin:0 0 12px}
h3{font-size:17px;margin:0 0 6px}
.grid3{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
.grid2{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:18px 20px;box-shadow:0 1px 2px rgba(20,40,25,.04);min-width:0}
.card p{margin:0;font-size:15px;color:#2c373f}
.tag{display:inline-block;font-size:12px;font-weight:900;color:var(--bd);background:#e8edf8;border-radius:99px;padding:2px 10px;margin-bottom:8px}
.rule{border-left:6px solid var(--b)}
.scroll-x{overflow-x:auto;-webkit-overflow-scrolling:touch}
table{border-collapse:collapse;width:100%;font-size:14.5px;background:#fff}th,td{border:1px solid var(--line);padding:8px 10px;text-align:left;vertical-align:top}th{background:#ebeffa}
.steps{counter-reset:s;display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
.steps .card::before{counter-increment:s;content:counter(s);display:inline-flex;width:30px;height:30px;border-radius:50%;background:var(--b);color:#fff;font-weight:900;align-items:center;justify-content:center;margin-bottom:8px}
details{background:#fff;border:1px solid var(--line);border-radius:12px;padding:12px 16px;margin:0 0 10px}
summary{font-weight:800;cursor:pointer}details p{margin:8px 0 0;color:#2c373f}
footer{padding:26px 0 36px;text-align:center;font-size:13px;color:var(--mut)}footer a{color:var(--mut)}
@media(max-width:820px){.hero,.grid3,.grid2,.steps{grid-template-columns:minmax(0,1fr)}.mascot{width:150px}}</style><?php if (($_SERVER['HTTP_HOST'] ?? '') === 'proto.exbridge.jp'): ?><script>(function(){var s=document.createElement("script");s.src="https://kurage.exbridge.jp/simpletrack.php?url="+encodeURIComponent(location.href)+"&ref="+encodeURIComponent(document.referrer);s.async=true;document.head.appendChild(s)})();</script><?php endif; ?></head><body>
<header><div class="wrap"><a class="brand" href="./"><img class="brand-mark" src="https://exbridge.jp/images/logo-mark-128.png" width="32" height="32" alt="株式会社エクスブリッジ">Kurage 防虫管理台帳</a></div></header>
<main class="wrap">
<div class="hero">
  <div>
    <span class="eyebrow">食品工場などの防虫を受け持つ害虫駆除会社の方へ</span>
    <h1>トラップの捕獲数を、現場の記録から月次の報告まで1つの台帳で。</h1>
    <p class="lead">お客様の事業所・区域・トラップを登録すると、担当はスマホで1台ずつ捕獲数を入れられます。お客様と決めた基準を超えた所は、原因と対策を入れて効果を確かめるまで一覧に残ります。推移のグラフのついた月次の報告も印刷できます。</p>
    <div class="pshare">
      <a class="btn xb" target="_blank" rel="noopener" href="https://x.com/intent/post?<?= e(http_build_query(array('text' => $share, 'url' => $url . '#ref=x-share-kbouchu'))) ?>">𝕏 Xで共有</a>
      <button class="btn cp" type="button" data-copy="<?= e($share . "\n" . $url . '#ref=copy-kbouchu') ?>">紹介文とURLをコピー</button>
      <span class="ok" hidden>コピーしました</span>
    </div>
    <div class="btns"><a class="btn" href="kbouchu.php">デモを開く</a> <a class="btn ghost" href="https://kappstore.exbridge.jp/app.php?id=a01bae4f6564a061#ref=kbouchu-demo">導入版を見る</a></div>
    <p class="hint">架空の防虫会社と、食品会社・工場の見本が入っています。あなた専用で、2日で消えます。現場の画面にも切り替えられます。</p>
  </div>
  <img class="mascot" src="kbouchu-mascot.png" width="240" height="240" alt="Kurage のマスコット">
</div>
<section><h2>できること</h2><div class="grid3">
  <div class="card"><span class="tag">台帳</span><h3>区域とトラップ、図面の位置</h3><p>番号・種類・置き場所を登録し、工場の図面の上に位置を置けます。前の調査の結果が図面に重なります。</p></div>
  <div class="card"><span class="tag">調査</span><h3>スマホで1台ずつ捕獲数</h3><p>種類ごとの数を大きなボタンで入れます。何人かで手分けしても、先に入れた人の記録を消しません。写真の撮影場所の情報は保存のときに落とします。</p></div>
  <div class="card"><span class="tag">基準</span><h3>超えた所が一覧に並ぶ</h3><p>何匹を超えたら対策するかは、会社とお客様で決めて入れます。決めた相手と日付も報告に載ります。</p></div>
  <div class="card"><span class="tag">対策</span><h3>効果を確かめるまで追う</h3><p>知らせた日・原因の見立て・した対策・効果の確かめをつなげて残します。確かめが済むまで一覧から消えません。</p></div>
  <div class="card"><span class="tag">報告</span><h3>推移のグラフつきの月次の報告</h3><p>区域・トラップ・種類ごとの数と、12か月の推移を1つの報告に印刷します。調べていないトラップは「未調査」と出ます。</p></div>
  <div class="card"><span class="tag">薬剤</span><h3>薬剤の使用記録</h3><p>薬剤名・表示の区分・量・場所・使った人と、食品や機械を汚さないためにしたことを残します。</p></div>
</div></section>
<section><h2>決まりと出どころ</h2><div class="scroll-x"><table><tr><th>決まり</th><th>中身</th><th>出どころ</th></tr><?php foreach (bc_rule_rows() as $r): ?><tr><td><b><?= e($r[0]) ?></b></td><td><?= e($r[1]) ?></td><td><?= e($r[2]) ?></td></tr><?php endforeach; ?></table></div>
<p class="hint">確かめた日 <?= e(BC_CHECKED_ON) ?>。<?= e("この台帳は、食品の安全・薬剤の選び方と使い方・認証への適合を判定しません。") ?></p></section>
<section><h2>よくある質問</h2><?php foreach ($faq as $q): ?><details><summary><?= e($q[0]) ?></summary><p><?= e($q[1]) ?></p></details><?php endforeach; ?></section>
</main>
<footer>株式会社エクスブリッジ　<a href="https://exbridge.jp/">exbridge.jp</a></footer>
<script>document.querySelectorAll('.cp').forEach(function(b){b.addEventListener('click',function(){navigator.clipboard.writeText(b.dataset.copy).then(function(){var o=b.parentNode.querySelector('.ok');o.hidden=false;setTimeout(function(){o.hidden=true},2000)})})})</script>
</body></html>
