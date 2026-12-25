#!/usr/bin/env python3
"""一次情報との突き合わせ：kbouchu_seido.php の決まりの文を、e-Gov 法令API v2 の条文と版、厚生労働省の公表物で確かめる。
  /usr/bin/python3 tests/verify_egov.py          （取り直して outputs/ に置く。pdftotext が要る）
  /usr/bin/python3 tests/verify_egov.py --cache  （手元に取ってあるものを使う）
版（law_revision_id）が kbouchu_seido.php と違えば NG にする（条文を読み直して、seido と data/NOTICE.md を直す）。"""
import json
import pathlib
import re
import subprocess
import sys
import unicodedata
import urllib.request

ROOT = pathlib.Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT / "scripts"))
from egov_fetch import LAWS, fetch_all  # noqa: E402
from egov_text import article, load, txt  # noqa: E402

EG = ROOT / "outputs" / "egov"; GOV = ROOT / "outputs" / "gov"; GOV.mkdir(parents=True, exist_ok=True)
php = subprocess.run(["php", "-r", "require '" + str(ROOT / "public" / "kbouchu_seido.php") + "'; echo json_encode(array('laws' => bc_laws(), 'src' => bc_sources(), 'rules' => bc_rule_rows()), JSON_UNESCAPED_UNICODE);"], capture_output=True, text=True, check=True)
S = json.loads(php.stdout); bad, n = [], [0]
FILES = {"000706449": S["src"][0][1], "001467175": S["src"][1][1], "kokuji": S["src"][2][1], "03g": S["src"][3][1]}
if "--cache" not in sys.argv:
    fetch_all(LAWS)
    for f, u in FILES.items():
        b = urllib.request.urlopen(urllib.request.Request(u, headers={"User-Agent": "Mozilla/5.0 (law verify)"}), timeout=90).read()
        if u.endswith(".pdf"):
            (GOV / f"{f}.pdf").write_bytes(b); subprocess.run(["pdftotext", "-layout", str(GOV / f"{f}.pdf"), str(GOV / f"{f}.txt")], check=True)
        else:
            (GOV / f"{f}.html").write_bytes(b)


def check(what, ok):
    n[0] += 1
    print(f"  {'OK' if ok else 'NG'}  {what}")
    if not ok:
        bad.append(what)


def has(what, text, *words):
    miss = [w for w in words if unicodedata.normalize("NFKC", w) not in text]
    check(what + (f"（無い: {miss}）" if miss else ""), not miss)


def flat(f):
    if f == "kokuji":
        s = re.sub(r"<[^>]+>", "", (GOV / "kokuji.html").read_bytes().decode("cp932", "replace"))
    else:
        s = (GOV / f"{f}.txt").read_text(encoding="utf-8", errors="replace").replace("\f", "\n")
    s = re.sub(r"\n\s*-?\s*\d+\s*-?\s*\n", "\n", unicodedata.normalize("NFKC", s)); return re.sub(r"\s+", "", s)


print("■ 法令の版（e-Gov）")
R = {}
for x in S["laws"]:
    d, r = load(EG / f"{x['id']}.json"); R[x["id"]] = r; i = d["revision_info"]
    check(f"{x['name']} の版が {x['ver']}・いま施行されている", i["law_revision_id"] == x["ver"] and i.get("current_revision_status") == "CurrentEnforced")


def art(law, num):
    a = article(R[law], num); return unicodedata.normalize("NFKC", re.sub(r"\s+", "", txt(a))) if a is not None else ""


print("■ 条文")
SH, SR, KE, KO, KR, YA, NO = (x["id"] for x in S["laws"])
has("食品衛生法 第51条 営業者は基準に従い措置を定め、守る", art(SH, "51"), "施設の内外の清潔保持、ねずみ及び昆虫の駆除", "営業者", "必要な措置を定め")
has("同施行規則 第66条の2 記録と保存", art(SR, "66_2"), "衛生管理の実施状況を記録し", "消費されるまでの期間を踏まえ、合理的に設定する")
b = unicodedata.normalize("NFKC", re.sub(r"\s+", "", txt(R[SR]))); i = b.index("ねずみ及び昆虫対策"); t17 = b[i:i + 900]
has("別表第17 第5号 イ 侵入と繁殖を防ぐ", t17, "繁殖場所を排除", "網戸、トラップ及び排水溝の蓋等の設置により、ねずみ及び昆虫の施設内への侵入を防止")
has("別表第17 第5号 ロ 1年に2回以上・1年間保存・ただし書", t17, "一年に二回以上", "実施記録を一年間保存", "ただし", "統一的に調査を実施", "施設の状況に応じた方法及び頻度で実施することができる")
has("別表第17 第5号 ハ 薬剤で汚染しない", t17, "殺そ剤又は殺虫剤を使用する場合には、食品又は添加物を汚染しないようその取扱いに十分注意")
check("別表第17 第5号に、トラップで何匹までという数は無い", not re.search(r"[0-9〇一二三四五六七八九十百]+(匹|頭)", t17.split("六廃棄物")[0]))
has("建築物衛生法 第2条 特定建築物", art(KE, "2"), "興行場、百貨店、店舗、事務所", "特定建築物")
has("建築物衛生法 第4条 維持管理の基準", art(KE, "4"), "建築物環境衛生管理基準", "ねずみ、昆虫等の防除")
has("建築物衛生法 第12条の2 登録を受けることができる・6年", art(KE, "12_2"), "登録を受けることができる", "ねずみその他の人の健康を損なう事態を生じさせるおそれのある", "六年")
o = art(KO, "1"); has("施行令 第1条 三千平方メートル", o, "三千平方メートル", "百貨店", "旅館"); check("施行令 第1条に工場は挙がっていない", "工場" not in o)
has("施行規則 第4条の5 6月以内ごとに1回・承認を受けた医薬品又は医薬部外品", art(KR, "4_5"), "六月以内ごとに一回、定期に、統一的に調査を実施し", "承認を受けた医薬品又は医薬部外品を用いる")
has("医薬品医療機器等法 第2条 医薬部外品", art(YA, "2"), "人又は動物の保健のためにするねずみ、はえ、蚊、のみその他これらに類する生物の防除の目的のために使用される物")
has("農薬取締法 第2条 農薬", art(NO, "2"), "農作物(樹木及び農林産物を含む", "昆虫", "殺虫剤")
has("農薬取締法 第24条 表示のある農薬", art(NO, "24"), "使用してはならない"); has("農薬取締法 第25条 使用の基準", art(NO, "25"), "遵守すべき基準", "違反して、農薬を使用してはならない")

print("■ 厚生労働省の公表物")
has("告示119号 第六 2月以内ごとに1回", flat("kokuji"), "食料を取扱う区域並びに排水槽、阻集器及び廃棄物の保管設備の周辺等", "二月以内ごとに一回、その生息状況等を調査し")
has("解説：委託先の選定", flat("000706449"), "建築物ねずみ昆虫等防除業の登録を受けた事業者等、必要な専門知識を有する適切な事業者を選定する")
has("Q&A 問20：民間認証の取得を求めることはない", flat("001467175"), "FSSC22000", "これら民間認証の取得を求めることはありません")
has("維持管理マニュアル 第6章：目標水準の例", flat("03g"), "標準的な目標水準", "許容水準", "警戒水準")
print("■ 書き出し"); doc = (ROOT / "docs" / "03_sources.md").read_text(encoding="utf-8")
check("docs/03_sources.md が画面の決まり・版・出どころと同じ", all(w in doc for w in [r[1] for r in S["rules"]] + [x["ver"] for x in S["laws"]] + [x[1] for x in S["src"]]))
print(f"\n{'NG ' + str(len(bad)) if bad else 'OK'}（{n[0]} 件）")
for b in bad:
    print("  NG:", b)
sys.exit(1 if bad else 0)
