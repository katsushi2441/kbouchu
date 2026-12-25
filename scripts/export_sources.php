<?php
// 画面の「決まりと出どころ」と同じ中身を docs/03_sources.md に書き出す: php scripts/export_sources.php
require __DIR__ . '/../public/kbouchu_seido.php';
$o = "# 法令・公表物の出どころ\n\n確かめた日: " . BC_CHECKED_ON . "。画面の「決まりと出どころ」と同じ中身です（`public/kbouchu_seido.php` から書き出し）。\n\n## 決まり\n\n"; foreach (bc_rule_rows() as $r) $o .= "- **{$r[0]}**：{$r[1]}（{$r[2]}）\n";
$o .= "\n## この台帳では決められないこと（確かめる先）\n\n"; foreach (bc_ask_rows() as $r) $o .= "- {$r[0]} → {$r[1]}\n";
$o .= "\n## 確かめた法令の版（e-Gov 法令API v2）\n\n| 法令 | 番号 | 版 |\n|---|---|---|\n"; foreach (bc_laws() as $l) $o .= "| [{$l['name']}](https://laws.e-gov.go.jp/law/{$l['id']}) | {$l['num']} | `{$l['ver']}` |\n";
$o .= "\n## 厚生労働省の公表物\n\n"; foreach (bc_sources() as $s) $o .= "- {$s[0]}\n  {$s[1]}\n";
file_put_contents(__DIR__ . '/../docs/03_sources.md', $o);
