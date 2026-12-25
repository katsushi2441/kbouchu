#!/usr/bin/env python3
"""画面を通しで確かめる（playwright・Pillow・/usr/bin/python3）。どちらか片方だけでもよい。関係しない部分は並べて流す（合わせて1分ほど）。
  tests/serve_local.sh 18407          （普通の置き場。同じホストに a/・b/・c/ の3つ。事務 localtest-a、現場 field-a、AI の窓口 testtoken-a）
  tests/serve_local.sh 18409 demo     （デモの置き場。見本が入る。リポジトリだけ）
  /usr/bin/python3 tests/e2e.py --plain http://127.0.0.1:18407 --demo http://127.0.0.1:18409
撮影は outputs/shots/、印刷は outputs/print/（PNG と PDF）。もう一度流すときは serve_local.sh からやり直す（10分10回の数えと、入れたデータが残るため）。"""
import argparse
import concurrent.futures as cf
import datetime
import io
import json
import os
import pathlib
import re
import subprocess
import sys
import threading
import time
import urllib.error
import urllib.parse
import urllib.request

from PIL import Image
from playwright.sync_api import sync_playwright

ROOT = pathlib.Path(__file__).resolve().parent.parent
ap = argparse.ArgumentParser(); ap.add_argument("--plain"); ap.add_argument("--demo"); ap.add_argument("--part"); A = ap.parse_args()
SHOTS = ROOT / "outputs" / "shots"; PRINT = ROOT / "outputs" / "print"; TMP = ROOT / "outputs" / "e2e_tmp"
for d in (SHOTS, PRINT, TMP):
    d.mkdir(parents=True, exist_ok=True)
errors, n = [], [0]
UA = "Mozilla/5.0 (X11; Linux x86_64) Chrome/130 e2e-browser"
TODAY = datetime.date.today(); D = lambda k: (TODAY + datetime.timedelta(days=k)).isoformat()


def check(what, got, want=True):
    n[0] += 1; ok = got == want
    print(f"  {'OK' if ok else 'NG'}  {what}" + ("" if ok else f": {got!r}（答え {want!r}）"))
    if not ok:
        errors.append(what)


def no_overflow(page):
    return page.evaluate("""() => { const w = window.innerWidth; if (document.scrollingElement.scrollWidth > w + 1 || document.body.scrollWidth > w + 1) return false;
        return ![...document.querySelectorAll('body *')].some(e => !e.closest('.scroll-x,.scroll') && e.getBoundingClientRect().right > w + 2); }""")


def whole(page):
    b = page.content(); return "</html>" in b and not re.search(r"(Warning|Notice|Deprecated|Fatal error)</b>|Uncaught", b)


def mcp(url, token, cmd, args=None):
    req = urllib.request.Request(url + "?api=mcp", data=json.dumps({"cmd": cmd, "args": args or {}}).encode(), headers={"Content-Type": "application/json", **({"X-KBOUCHU-Token": token} if token else {})})
    try:
        with urllib.request.urlopen(req, timeout=30) as r:
            return r.status, json.loads(r.read())["result"]
    except urllib.error.HTTPError as e:
        return e.code, json.loads(e.read() or b"{}")


def raw(url, data=None, headers=None):
    class NoRedir(urllib.request.HTTPRedirectHandler):
        def redirect_request(self, *a, **k):
            return None
    try:
        r = urllib.request.build_opener(NoRedir).open(urllib.request.Request(url, data=urllib.parse.urlencode(data).encode() if data is not None else None, headers=headers or {}), timeout=60)
    except urllib.error.HTTPError as e:
        r = e
    return r.status, r.headers, r.read().decode("utf-8", "replace")


def at_once(png, jobs):
    """同時に送る。"""
    go = threading.Event(); poke = threading.Thread(target=lambda: [raw(png) for _ in iter(lambda: go.wait(0.2), True)], daemon=True); poke.start()
    with cf.ThreadPoolExecutor(12) as ex:
        res = list(ex.map(lambda f: f(), jobs))
    go.set(); poke.join(); return res


def photo(name, size=(2000, 1000)):
    """場所の情報（GPS）入りの JPEG を作る。"""
    im = Image.new("RGB", size, "#9fc4d6"); ex = Image.Exif(); ex[0x010E] = "GPS-SECRET-PLACE"; ex.get_ifd(0x8825).update({1: "N", 2: (35.0, 10.0, 30.0), 3: "E", 4: (136.0, 54.0, 20.0)}); f = TMP / name; im.save(f, exif=ex, quality=85); return f


class Run:
    def __init__(self, p):
        self.br = p.chromium.launch()

    def ctx(self, w=1280, h=900, **k):
        c = self.br.new_context(viewport={"width": w, "height": h}, locale="ja-JP", accept_downloads=True, user_agent=UA, **k); g = c.new_page()
        g.on("pageerror", lambda e: errors.append(f"JS: {e}")); g.on("dialog", lambda d: d.accept()); return c, g


def press(loc):
    """押して、次の画面が開くまで待つ（前の画面を読んでしまわないように）。"""
    with loc.page.expect_navigation():
        loc.click()


def login(page, u, pw):
    page.goto(u); page.fill("#pass", pw); press(page.locator("button.btn").first)


def csv(page, url):
    with page.expect_download() as d:
        page.evaluate("u => { const a = document.createElement('a'); a.href = u; document.body.appendChild(a); a.click(); a.remove(); }", url)
    return pathlib.Path(d.value.path()).read_text(encoding="utf-8-sig")


def save(page):
    press(page.locator("button[name=save]").first)


def new_id(page):
    return int(re.search(r"[?&]id=(\d+)", page.url)[1])


def add(page, u, what, q, **v):
    """画面から1つ足す。"""
    page.goto(u + f"?p={what}_edit{q}")
    for k, x in v.items():
        el = page.locator(f"#f_{k}"); el.select_option(x) if el.evaluate("e => e.tagName") == "SELECT" else el.fill(x)
    save(page)


def trap_id(page, u, site, no):
    page.goto(u + f"?p=site&id={site}"); return int(re.search(r"id=(\d+)", page.locator("a[href*='p=trap&id=']", has=page.locator(f"b:text-is('{no}')")).first.get_attribute("href"))[1])


def setup(page, u, client="試験食品", every="m1"):
    """お客様・事業所・区域2つ・トラップ3台。"""
    add(page, u, "client", "", name=client); c = new_id(page); add(page, u, "site", f"&client={c}", name="試験工場", every=every, start_on="2026-01-10"); s = new_id(page)
    add(page, u, "area", f"&site={s}", name="包装室"); add(page, u, "area", f"&site={s}", name="倉庫"); page.goto(u + f"?p=trap_edit&site={s}"); ar = page.eval_on_selector_all("#f_area_id option", "o => o.map(x => x.value).filter(x => x)")
    for a, no in ((ar[0], "L-1"), (ar[0], "L-2"), (ar[1], "S-1")):
        page.goto(u + f"?p=trap_edit&site={s}&area={a}"); page.fill("#f_no", no); page.select_option("#f_kind", "light"); page.fill("#f_place", no + "の壁"); page.fill("#f_from_on", "2026-01-10"); page.uncheck("input[name=more]"); save(page)
    return c, s, [int(x) for x in ar], {n: trap_id(page, u, s, n) for n in ("L-1", "L-2", "S-1")}


def survey(page, u, site, day, kind="teiki", who="試験 一郎"):
    page.goto(u + f"?p=survey_new&site={site}"); page.fill("#f_done_on", day); page.fill("#f_since", ""); page.select_option("#f_kind", kind); page.fill("#f_person", who); save(page); return new_id(page) if "p=survey&id=" in page.url else 0


def st(page, tid, m):
    page.locator(f"input[name='t[{tid}][st]'][value='{m}']").check(force=True)


def cookie(ctx, path):
    return "; ".join(f"{c['name']}={c['value']}" for c in ctx.cookies() if c["path"] == path)


def hidden(page, sel):
    return {x.get_attribute("name"): x.get_attribute("value") for x in page.locator(sel + " input[type=hidden]").all()}


# ---------------------------------------------------------------- 普通の置き場 a：入れて、直して、出す
def part_work(r, P):
    U = P + "/a/kbouchu.php"; ctx, page = r.ctx(); T = lambda: page.inner_text("body"); login(page, U, "localtest-a"); check("事務の合言葉で入れる", "きょうの確認" in T())
    print("■ お客様 → 事業所 → 区域 → トラップ")
    page.goto(U + "?p=client_edit"); page.fill("#f_name", '<b>試験</b> 食品"\''); page.fill("#f_tel", "090-SECRET-TEL"); page.fill("#f_person", "秘密 花子"); save(page); check("タグが効かない（XSS）", "<b>試験</b> 食品" in T() and page.locator("h1 b, .card b b").count() == 0); cx = new_id(page)
    page.goto(U + f"?p=site_edit&client={cx}"); page.fill("#f_name", "期限の工場"); page.select_option("#f_every", "m1"); page.fill("#f_start_on", "2026-02-30"); page.fill("#f_address", "秘密町1-2"); save(page)
    check("無い日付を断る", "暦に無いか読めない日付" in T()); check("入れた値は残る", page.input_value("#f_start_on"), "2026-02-30"); page.fill("#f_start_on", "令和8年1月10日"); page.fill("#f_note", "ひみつの連絡"); save(page); check("事業所を足せる（和暦）", "2026-01-31" in T())
    cid, sid, ar, t = setup(page, U); check("区域とトラップを足せる", all(x in T() for x in ("包装室", "倉庫", "L-1", "L-2", "S-1"))); check("基準は初めから入っていない", "基準はまだ決まっていません" in T())
    page.goto(U + f"?p=trap_edit&site={sid}&area={ar[1]}"); page.fill("#f_no", "L-1"); page.fill("#f_place", "x"); save(page); check("同じ番号を断る", "同じ番号のトラップ" in T())
    page.goto(U + f"?p=limit_edit&site={sid}"); check("基準の数の見本を出さない", page.input_value("#f_n"), ""); page.select_option("#f_per", "trap"); page.fill("#f_n", "10"); page.fill("#f_from_on", "2026-01-10"); save(page); check("決めた相手と日付が要る", "だれと、いつ決めたか" in T() and "p=limit_edit" in page.url); page.fill("#f_agreed", "試験食品と 2026-01-10"); save(page); check("基準を足せる", "10匹を超えたら" in T())

    print("■ 調査")
    page.goto(U + f"?p=survey_new&site={sid}"); page.fill("#f_person", "試験 一郎"); page.fill("#f_done_on", D(1)); save(page); check("先の日付を断る", "今日より後" in T()); v1 = survey(page, U, sid, D(-1)); check("調査を始められる・初めは全部「未調査」", v1 > 0 and T().count("未調査") >= 4 and "0匹" not in T().split("この台帳は")[0])
    page.goto(U + f"?p=site&id={sid}"); check("1台も調べていない調査で、期限は進まない", "始める日 2026-01-10" in T())
    page.goto(U + f"?p=area_in&survey={v1}&area={ar[0]}"); check("初めはどのトラップも選んでいない", page.locator(".seg input:checked:not([value=''])").count(), 0); check("まとめて0匹にするボタンは無い", page.locator("button", has_text=re.compile("全部|まとめて")).count(), 0)
    st(page, t["L-1"], "n"); check("捕獲ありを押すと、数の欄が出る", page.locator(f".it[data-t='{t['L-1']}'] .cnt").is_visible()); save(page); check("捕獲ありに数が要る", "種類ごとの数を入れて" in T() and "保存していません" in T()); check("選んだ印は残る", page.locator(f"input[name='t[{t['L-1']}][st]'][value=n]").is_checked())
    plus = page.locator(f".it[data-t='{t['L-1']}'] button[data-d='1']"); [plus.nth(0).click() for _ in range(3)]; page.locator(f".it[data-t='{t['L-1']}'] button[data-d='-1']").nth(0).click(); page.locator(f".it[data-t='{t['L-1']}'] .cnt input").nth(1).fill("１２"); st(page, t["L-2"], "na"); save(page); check("調べられないには理由が要る", "調べられなかった理由" in T()); page.fill(f"input[name='t[{t['L-2']}][note]']", "荷物で手が届かない")
    page.set_input_files("input[name='photo[]']", [str(photo("a.jpg")), str(photo("b.jpg", (800, 600)))]); page.fill("input[name=cap]", "捕虫紙"); page.check("input[name=pub]"); page.select_option("#f_ptrap", str(t["L-1"])); page.wait_for_timeout(700); save(page); x = T()
    check("保存できる・＋−と全角の数", "14匹" in x and "2台を保存しました" in x); check("調べられない・未調査が残る", "調べられない 1台" in x and "未調査 1台" in x); check("基準を超えた所が出る", "決めた基準 10匹を超えた" in x); check("写真が2枚付き、トラップの番号が出る", (page.locator(".photos img").count(), "包装室 L-1 捕虫紙" in x), (2, True))
    src = urllib.parse.urljoin(page.url, page.locator(".photos img").first.get_attribute("src")); b = page.request.get(src).body(); im = Image.open(io.BytesIO(b)); check("写真の場所の情報（GPS）が落ちている", b"GPS-SECRET" not in b and not im.getexif()); check("小さくしてある", max(im.size) <= 1600); check("写真は、入らないと見られない", "合言葉" in raw(src)[2])
    page.goto(U + f"?p=site&id={sid}"); check("調べたら期限が進む", "前の調査 " + D(-1) in T()); page.goto(U); check("ホームに、未調査の残る調査が出る", "未調査 1台" in T() and "対策がまだ" in T())
    # 手分け：同じ画面を2人が開き、後の人が先の人の記録を消さない
    q = f"?p=area_in&survey={v1}&area={ar[0]}"; page.goto(U + q); p2 = ctx.new_page(); p2.on("dialog", lambda d: d.accept()); p2.goto(U + q); p2.locator(f".it[data-t='{t['L-1']}'] .cnt input").nth(0).fill("5"); save(p2); page.locator(f".it[data-t='{t['L-1']}'] .cnt input").nth(0).fill("9"); st(page, t["L-2"], "zero"); page.fill(f"input[name='t[{t['L-2']}][note]']", ""); save(page); x = T()
    check("ほかの人が先に入れた台は変えず、知らせる", "ほかの人が先に入れていた" in x and "17匹" in x); check("ほかの台は保存する", "1台を保存しました" in x); p2.close()
    # 同じ画面から2回送る（調査・薬剤）
    page.goto(U + f"?p=survey_new&site={sid}"); h = hidden(page, "form[data-once]"); f = {**h, "done_on": D(-2), "since": "", "kind": "rinji", "person": "x", "area_id": "0", "t_from": "", "t_to": "", "save": "1"}; ck = cookie(ctx, "/a/"); png = P + "/a/kbouchu-mascot.png"; res = at_once(png, [lambda: raw(U + f"?p=survey_new&site={sid}", f, {"Cookie": ck})[0]] * 6); page.goto(U + "?p=surveys"); check("同じ画面から6回同時に送っても、調査は1つ", (set(res), page.locator(f"a[href*='p=survey&id=']", has_text=D(-2)).count()), ({302}, 1))
    page.goto(U + f"?p=chem_edit&site={sid}"); h = hidden(page, "form[data-once]"); f = {**h, "used_on": D(-1), "person": "x", "name": "試験の薬剤", "amount": "1.5", "unit": "mL", "place": "入口", "area_id": "0", "save": "1"}; at_once(png, [lambda: raw(U + f"?p=chem_edit&site={sid}", f, {"Cookie": ck})[0]] * 6); page.goto(U + "?p=chems"); check("薬剤も1件だけ・小数を入れられる", (page.locator("td b", has_text="試験の薬剤").count(), "1.5mL" in T()), (1, True))
    page.goto(U + f"?p=chem_edit&site={sid}"); page.fill("#f_person", "x"); page.fill("#f_name", "y"); page.fill("#f_place", "z"); page.select_option("#f_unit", "g"); page.fill("#f_amount", "すこし"); save(page); check("量が数でないと断る", "数で入れてください" in T())
    page.goto(U + f"?p=survey_new&site={sid}"); page.fill("#f_done_on", D(-1)); save(page); check("同じ日の調査があれば、続きへ案内する", "その調査に続きを入れる" in T())

    print("■ 基準・原因と対策")
    page.goto(U + f"?p=site&id={sid}"); press(page.locator("a", has_text="10匹を超えたら").first); page.fill("#f_n", "99"); save(page); check("使った基準の数は変えさせない", "変えられません" in T()); page.goto(U + "?p=cases"); press(page.locator("a", has_text="原因と対策を入れる").first); kid = new_id(page)
    page.fill("#f_done_on", D(0)); save(page); check("終わった日だけでは進まない", "した対策も入れて" in T()); page.fill("#f_action", "隙間をふさいだ"); save(page); page.goto(U + "?p=cases"); check("効果を確かめるまで一覧に残る", "確かめがまだ" in T() and "隙間をふさいだ" in T()); page.goto(U + f"?p=case_edit&id={kid}"); page.fill("#f_check_on", D(0)); save(page); check("確かめ方と結果も要る", "両方を入れて" in T()); page.fill("#f_check_how", "次の調査で2匹"); save(page); page.goto(U + "?p=cases"); check("確かめると一覧から外れる", "隙間をふさいだ" in T(), False)

    print("■ 図面・推移・報告")
    plan = TMP / "plan.png"; Image.new("RGB", (900, 600), "#f5f7fb").save(plan); fake = TMP / "fake.png"; fake.write_text("<?php echo 1;"); page.goto(U + f"?p=map&site={sid}"); page.set_input_files("input[name=file]", str(fake)); press(page.locator("button[name=upload]")); check("中身が画像でないファイルを断る", "JPEG か PNG を選んで" in T() and page.locator(".plan").count() == 0)
    page.set_input_files("input[name=file]", str(plan)); press(page.locator("button[name=upload]")); page.select_option("#f_trap", str(t["L-1"])); bx = page.locator(".plan").bounding_box()
    with page.expect_navigation():
        page.locator(".plan img").click(position={"x": bx["width"] * .25, "y": bx["height"] * .5})
    m = re.search(r"left:([\d.]+)%;top:([\d.]+)%", page.locator(".pin").first.get_attribute("style")); check("図面を押した所にトラップが入る", abs(float(m[1]) - 25) < 1.5 and abs(float(m[2]) - 50) < 1.5); check("図面に前の数と、超えた印が出る", "17！" in page.locator(".pin").first.inner_text()); ym = D(-1)[:7]
    page.goto(U + f"?p=trend&site={sid}&ym={ym}"); check("推移のグラフ：調査の無い月を0匹にしない", page.locator("svg").count() >= 2 and "調査なし" in T())
    page.goto(U + f"?p=report&site={sid}&ym={ym}"); page.fill("#cm", "今月は問題ありませんでした。"); press(page.locator("button", has_text="保存する").first); check("「問題ありません」の言い切りを、読み直すまで保存しない", "言い切りがあります" in T()); page.fill("#cm", "倉庫の S-1 は未調査です。"); press(page.locator("button", has_text="保存する").first); check("ひとことを保存できる", "ひとことを保存しました" in T())
    page.goto(U + f"?p=print&f=month&site={sid}&ym={ym}"); x = T(); check("月次の報告：未調査を出し、グラフ・基準・薬剤が載る", all(w in x for w in ("未調査", "試験食品と 2026-01-10", "試験の薬剤", "17匹")) and page.locator("svg").count() >= 1 and "問題ありません" not in x); check("月次の報告に写真が載る", page.locator(".ph img").count(), 2); check("月次の報告に連絡先・所在地・社内のことが出ない", [w for w in ("SECRET-TEL", "秘密町", "ひみつ") if w in x], [])

    print("■ CSV")
    f = TMP / "imp.csv"; f.write_text("お客様,事業所,区域,番号,種類,置き場所,置いた日,社内の列\n=HYPERLINK(1),=1+1,区A,1,捕虫器（ライト）, @SUM(A1),2026-04-01,ひみつの列\n", encoding="utf-8"); page.goto(U + "?p=import"); page.set_input_files("input[name=csv]", str(f)); press(page.locator("form button.btn").first); check("取り込み・知らない列は読まずに知らせる", "1 台足し" in T() and "読まなかった列：社内の列" in T())
    g = TMP / "imp2.csv"; g.write_text("お客様,事業所,区域,番号,種類,置き場所,置いた日\n甲,乙,丙,1,,入口,2026-04-01\n甲,乙,丙,2,,入口,2026-02-30\n", encoding="utf-8"); page.goto(U + "?p=import"); page.set_input_files("input[name=csv]", str(g)); press(page.locator("form button.btn").first); check("1行でも読めなければ、何も入れない", "3 行目" in T() and "何も入れていません" in T()); page.goto(U + "?p=clients"); check("お客様も作られていない", page.locator("td b", has_text="甲").count(), 0)
    c = csv(page, U + "?p=csv&t=traps"); check("書き出しで式にしない", "'=HYPERLINK(1)" in c and "'=1+1" in c and not re.search(r'(^|,|")[\s]*[=@]', c, re.M)); c = csv(page, U + "?p=csv&t=surveys"); check("調査の CSV：未調査の合計は空", re.search(r"S-1の壁\"?,\"?未調査\"?,(\"\")?,", c) is not None)
    for k in ("clients", "sites", "limits", "cases", "chems", "months", "template"):
        c = csv(page, U + "?p=csv&t=" + k); check(f"CSV {k}（中身があり、社内のことは出ない）", len(c) > 20 and "ひみつ" not in c)
    page.goto(U + "?p=settings"); page.locator("form input[type=text]").first.fill("9999"); press(page.locator("form button.btn").first); check("設定の範囲外を断る", "整数で入れて" in T()); page.goto(U + "?p=settings"); page.fill("input[name=new]", "試験虫"); press(page.locator("button[name=sp]")); check("虫の種類を足せる", page.locator("input[value='試験虫']").count(), 1)
    check("無いページは404", page.goto(U + "?p=zzz").status, 404); check("無い事業所は404", page.goto(U + "?p=site&id=999").status, 404); check("CSRF の印の無い送信を断る", page.request.post(U + "?p=client_edit", form={"name": "だめ"}).status, 400)

    print("■ AI の窓口")
    A_ = "testtoken-a"; check("合言葉なしは401", mcp(U, "", "summary")[0], 401); check("b の合言葉で a は開かない", mcp(U, "testtoken-b", "summary")[0], 401); c0, x = mcp(U, A_, "summary"); check("概要を読める", (c0, x["sites"]), (200, 3))
    dr = {"site_id": sid, "done_on": D(0), "person": "二郎", "kind": "teiki", "traps": [{"no": "L-1", "st": "n", "counts": {"コバエ類": 3}}]}; c0, x = mcp(U, A_, "draft_survey", dr); check("下書きを作れる・入れない台は未調査のまま", (c0, "未調査 2台" in x["result"]), (200, True)); did = x["draft_id"]
    check("無い番号・知らない虫を断る", [mcp(U, A_, "draft_survey", {**dr, "traps": [{"no": n_, "st": "n", "counts": {k: 1}}]})[0] for n_, k in (("Z-9", "コバエ類"), ("L-1", "宇宙虫"))], [400, 400]); check("言い切りのひとことを断る", mcp(U, A_, "draft_report", {"site_id": sid, "ym": ym, "comment": "異常はありません"})[0], 400); check("足す・消す命令は無い", [mcp(U, A_, k, {})[0] for k in ("add_site", "delete_survey")], [400, 400])
    al = json.dumps([mcp(U, A_, k, v)[1] for k, v in (("sites", {}), ("sites", {"site_id": sid}), ("surveys", {"site_id": sid}), ("cases", {"include_done": True}), ("chems", {}), ("trend", {"site_id": sid}), ("month", {"site_id": sid, "ym": ym}))], ensure_ascii=False); check("窓口に連絡先・所在地・人の名前・社内のことが出ない", [w for w in ("秘密", "SECRET-TEL", "ひみつ", "試験 一郎") if w in al], [])
    page.goto(U); check("ホームに AI の下書きが出る", "AI の下書き" in T()); page.goto(U + f"?p=print&f=survey&id={did}"); check("下書きは印刷できない", "印刷するものが見つかりません" in T()); page.goto(U + f"?p=site&id={sid}"); check("下書きで期限は動かない", "前の調査 " + D(-1) in T()); page.goto(U + f"?p=survey&id={did}"); press(page.locator("button[name=confirm]")); check("人が確かめると記録になる", "下書きを確かめて記録にしました" in T())
    msgs = "\n".join(json.dumps(m) for m in ({"jsonrpc": "2.0", "id": 1, "method": "initialize", "params": {"protocolVersion": "2025-06-18", "capabilities": {}, "clientInfo": {"name": "t", "version": "1"}}}, {"jsonrpc": "2.0", "method": "notifications/initialized"}, {"jsonrpc": "2.0", "id": 2, "method": "tools/list"}, {"jsonrpc": "2.0", "id": 3, "method": "tools/call", "params": {"name": "bc_sites", "arguments": {}}})) + "\n"
    o = subprocess.run(["php", str(ROOT / "public" / "kbouchu_mcp.php")], input=msgs, capture_output=True, text=True, timeout=60, env={"PATH": os.environ["PATH"], "KBOUCHU_URL": U, "KBOUCHU_TOKEN": A_}); L = {x.get("id"): x for x in map(json.loads, filter(None, o.stdout.splitlines()))}
    tools = [x["name"] for x in L[2]["result"]["tools"]]; check("ブリッジは10個・読むだけ＋下書き", (len(tools), [x for x in tools if re.search("add|update|delete|save", x)]), (10, [])); check("ブリッジで期限を読める", "過ぎた" in L[3]["result"]["content"][0]["text"])

    print("■ 全部の画面をスマホ幅で")
    page.set_viewport_size({"width": 390, "height": 844}); bad = []; q = ("", "?p=clients", f"?p=client&id={cid}", f"?p=client_edit&id={cid}", "?p=sites", "?p=sites&f=end", "?p=due", f"?p=site&id={sid}", f"?p=site_edit&id={sid}", f"?p=area_edit&id={ar[0]}", f"?p=trap&id={t['L-1']}", f"?p=trap_edit&id={t['L-1']}", f"?p=limit_edit&site={sid}", f"?p=map&site={sid}", f"?p=survey_new&site={sid}", f"?p=survey&id={v1}", f"?p=survey_edit&id={v1}", f"?p=area_in&survey={v1}&area={ar[0]}", "?p=surveys", f"?p=trend&site={sid}", f"?p=trend&site={sid}&n=24", "?p=cases", "?p=cases&f=all", f"?p=case_edit&id={kid}", "?p=chems", "?p=chem_edit&id=1", "?p=report", f"?p=report&site={sid}&ym={ym}", "?p=import", "?p=settings", "?p=rules", f"?p=print&f=month&site={sid}&ym={ym}", f"?p=print&f=survey&id={v1}", f"?p=print&f=sheet&site={sid}", f"?p=print&f=map&site={sid}")
    for x in q:
        s = page.goto(U + x).status
        if s != 200 or not no_overflow(page) or not whole(page):
            bad.append((x, s))
    check(f"{len(q)}画面が開き、横にはみ出さない", bad, [])


# ---------------------------------------------------------------- b：ログインの分離・試す回数
def part_gate(r, P):
    U = P + "/a/kbouchu.php"; V = P + "/b/kbouchu.php"; ctx, page = r.ctx(); T = lambda: page.inner_text("body")
    print("■ ログイン")
    s0, h, b = raw(V); ck = h.get("Set-Cookie", ""); check("noindex（ヘッダーとページ）", (h.get("X-Robots-Tag"), 'name="robots" content="noindex"' in b), ("noindex", True)); check("Cookie は HttpOnly・SameSite=Lax・置いたフォルダだけ", "httponly" in ck.lower() and "samesite=lax" in ck.lower() and "path=/b/" in ck.lower()); check("http では Secure を付けない", "secure" in ck.lower(), False); check("https では Secure", "secure" in raw(V, headers={"X-Forwarded-Proto": "https"})[1].get("Set-Cookie", "").lower())
    bad = [q for q in ("clients", "site&id=1", "csv&t=clients", "print&f=month&site=1&ym=2026-04", "print&f=map&site=1", "file&id=1", "settings", "area_in&survey=1&area=1", "map&site=1") if "合言葉" not in raw(V + "?p=" + q)[2]]; check("入る前はどの画面も見えない", bad, [])
    login(page, V, "localtest-b"); check("合言葉で入れる", "きょうの確認" in T()); page.goto(U); check("同じホストの別の台帳には入れない", "合言葉" in T() and "きょうの確認" not in T()); cs = ctx.cookies(); own = [c for c in cs if c["path"] == "/b/"][0]; oth = [c for c in cs if c["path"] == "/a/"][0]
    b = raw(U, headers={"Cookie": f"{oth['name']}={own['value']}; {own['name']}={own['value']}"})[2]; check("b の印を a の名前で送っても入れない", "合言葉" in b and "きょうの確認" not in b)
    cfg = ROOT / "outputs/local/b/kbouchu_config.php"
    if cfg.is_file():
        s = cfg.read_text(); cfg.write_text(s.replace("'localtest-b'", "'changed-b'")); time.sleep(3); page.goto(V); check("合言葉を変えると、前の印では入れない", "きょうの確認" in T(), False); cfg.write_text(s); time.sleep(3)

    print("■ 試す回数（10分10回）"); png = P + "/b/kbouchu-mascot.png"
    res = at_once(png, [lambda i=i: raw(V + "?p=login", {"pass": f"x{i}"})[0] for i in range(24)]); check("ログイン：同時に24回送っても10回まで", (res.count(200), res.count(429)), (10, 14)); check("止まっている間は、正しい合言葉でも入れない", [raw(V + "?p=login", {"pass": x})[0] for x in ("localtest-b", "field-b")], [429, 429])
    res = at_once(png, [lambda i=i: mcp(V, f"bad{i}", "summary")[0] for i in range(16)]); check("AI の窓口：同時に16回送っても10回まで", (res.count(401), res.count(429)), (10, 6)); check("ほかの台帳は止まらない", raw(U + "?p=login", {"pass": "localtest-a"})[0], 302)


# ---------------------------------------------------------------- c：現場の範囲（スマホ）
def part_role(r, P):
    U = P + "/c/kbouchu.php"; ctx, page = r.ctx(); login(page, U, "localtest-c"); cid, sid, ar, t = setup(page, U); page.goto(U + f"?p=client_edit&id={cid}"); page.fill("#f_tel", "090-SECRET-TEL"); save(page); old = survey(page, U, sid, D(-30)); v = survey(page, U, sid, D(-1)); page.goto(U + f"?p=case_edit&site={sid}"); page.fill("#f_what", "試験の記録"); save(page)
    mcp(U, "testtoken-c", "draft_survey", {"site_id": sid, "done_on": D(0), "person": "x", "kind": "teiki", "traps": [{"no": "L-1", "st": "zero"}]}); page.goto(U); did = int(re.search(r"id=(\d+)", page.locator("a", has_text="調査の記録：").first.get_attribute("href"))[1])
    print("■ 現場（スマホ）"); c2, m = r.ctx(390, 844, is_mobile=True, has_touch=True); M = lambda: m.inner_text("body"); login(m, U, "field-c"); check("現場で入れる", "きょうの調査" in M() and "月次の報告" not in M()); ng = []; ym = D(-1)[:7]
    for q in ("clients", f"client&id={cid}", f"client_edit&id={cid}", f"site_edit&id={sid}", f"area_edit&site={sid}", f"trap_edit&site={sid}", f"limit_edit&site={sid}", "due", f"trend&site={sid}", "cases", "case_edit&id=1", "report", f"report&site={sid}", "csv&t=clients", "csv&t=surveys", "import", "settings", "file_edit&id=1", f"print&f=month&site={sid}&ym={ym}", f"print&f=survey&id={v}"):
        if m.goto(U + "?p=" + q).status != 403:
            ng.append(q)
    check("事務の画面はどれも403", ng, []); check("AI の下書きは現場に見せない", m.goto(U + f"?p=survey&id={did}").status, 404); check("30日前の記録は直せない", [m.goto(U + x).status for x in (f"?p=survey_edit&id={old}", f"?p=area_in&survey={old}&area={ar[0]}")], [403, 403]); m.goto(U + f"?p=survey_edit&id={v}"); h = hidden(m, "form"); check("現場は調査も薬剤も図面も消せない・足せない", [m.request.post(U + q, form={**h, "del": "1", "upload": "1"}).status for q in (f"?p=survey&id={v}", f"?p=map&site={sid}")], [403, 403])
    out = []
    for q in ("", f"?p=site&id={sid}", "?p=sites", "?p=surveys", f"?p=survey&id={v}"):
        m.goto(U + q); out += [q] if "SECRET-TEL" in m.content() else []
    check("お客様の電話番号は現場に出ない", out, [])
    m.goto(U + f"?p=site&id={sid}"); b = m.locator("a", has_text="調査を始める").first.bounding_box(); check("スマホ：調査を始めるが画面の幅に収まる", b["x"] >= 0 and b["x"] + b["width"] <= 390); m.locator("a", has_text="調査を始める").first.tap(); m.wait_for_url("**p=survey_new**"); m.locator("button[data-now=f_t_from]").tap(); check("「いま」で時刻が入る", re.match(r"\d\d:\d\d$", m.input_value("#f_t_from")) is not None); m.fill("#f_person", "現場 花子"); m.fill("#f_since", ""); press(m.locator("button[name=save]")); w = new_id(m)
    press(m.locator("a", has_text="入れる").first); check("スマホ：横にはみ出さない", no_overflow(m)); b = m.locator(".seg label").first.bounding_box(); check("押す所が指の大きさ（高さ44以上）", b["height"] >= 44 and b["width"] >= 70); L1 = m.locator(f".it[data-t='{t['L-1']}']"); L1.locator(".seg label").nth(1).tap(); pl = L1.locator("button[data-d='1']").first; b = pl.bounding_box(); check("＋も指の大きさ", b["height"] >= 44 and b["width"] >= 44); pl.tap(); pl.tap(); m.locator(f".it[data-t='{t['L-2']}'] .seg label").nth(0).tap(); press(m.locator("button[name=next]")); check("保存して次の区域へ進む", "2台を保存しました" in M() and "倉庫" in m.inner_text("h1")); m.locator(".seg label").nth(0).tap(); press(m.locator("button[name=save]")); check("スマホで調査が終わる", "2匹（3台を調べた）" in M())
    m.goto(U + f"?p=chem_edit&site={sid}"); check("薬剤の画面：前の名前が入り、社内のメモは出ない", (m.input_value("#f_person"), m.locator("#f_memo").count()), ("現場 花子", 0)); m.fill("#f_name", "現場の薬剤"); m.fill("#f_amount", "10"); m.select_option("#f_unit", "g"); m.fill("#f_place", "入口"); save(m); check("現場で薬剤を残せる", "現場の薬剤" in M()); m.goto(U + f"?p=print&f=sheet&site={sid}"); check("空の調査表は印刷できる", "防虫の調査表" in M() and "SECRET" not in M()); check("図面は見られる", m.goto(U + f"?p=map&site={sid}").status, 200); check("現場の合言葉で、b には入れない", "きょうの調査" in raw(P + "/b/kbouchu.php", headers={"Cookie": cookie(c2, "/c/")})[2], False)


# ---------------------------------------------------------------- デモ
def part_demo_pc(r, P):
    U = P + "/kbouchu.php"; ctx, page = r.ctx(); T = lambda: page.inner_text("body"); print("■ デモ（画面）"); page.goto(U); dr = "?" + page.locator("a", has_text="調査の記録：").first.get_attribute("href").split("?")[1]; page.goto(U + "?p=surveys"); last = "?" + page.locator("a[href*='p=survey&id=']").filter(has_text=re.compile(r"-10$")).first.get_attribute("href").split("?")[1]
    for name, q in {"home": "", "clients": "?p=clients", "client": "?p=client&id=1", "sites": "?p=sites", "due": "?p=due", "site": "?p=site&id=1", "map": "?p=map&site=1", "trap": "?p=trap&id=1", "trend": "?p=trend&site=1", "survey_new": "?p=survey_new&site=1", "survey": last, "draft": dr, "area_in": last.replace("p=survey&id=", "p=area_in&area=4&survey="), "surveys": "?p=surveys", "cases": "?p=cases&f=all", "case": "?p=case_edit&id=1", "limit": "?p=limit_edit&site=1", "chems": "?p=chems", "chem": "?p=chem_edit&site=1", "report": "?p=report&site=1", "import": "?p=import", "rules": "?p=rules", "settings": "?p=settings"}.items():
        s = page.goto(U + q); check(f"開く {name}", s.status == 200 and whole(page)); page.screenshot(path=str(SHOTS / f"{name}.png"), full_page=True)
    check("デモは noindex を付けない", page.locator("meta[name=robots]").count(), 0); page.goto(U); x = T(); check("見本に、過ぎた・未確認・未調査・対策がまだ・下書きの例がある", [w for w in ("日過ぎた", "未確認", "未調査", "対策がまだ", "AI の下書き") if w not in x], []); check("デモでは AI の窓口は閉じている", mcp(U, "x", "summary")[0], 404)
    page.goto(U + "?p=trend&site=1"); page.locator("svg .pt").nth(7).hover(); check("グラフの棒に触れると数が出る", page.locator("#vtip").is_visible() and "匹" in page.locator("#vtip").inner_text()); page.locator("svg .pt").nth(5).focus(); check("キーでも読める・調査の無い月は「調査なし」", "調査なし" in page.locator("#vtip").inner_text())


def part_demo_paper(r, P):
    U = P + "/kbouchu.php"; ctx, page = r.ctx(); T = lambda: page.inner_text("body"); print("■ デモ（説明のページ・印刷・スマホ）"); page.goto(P + "/")
    if page.locator('script[type="application/ld+json"]').count():
        ld = json.loads(page.locator('script[type="application/ld+json"]').inner_text()); check("JSON-LD", sorted(x["@type"] for x in ld["@graph"]), ["BreadcrumbList", "FAQPage", "SoftwareApplication", "WebPage"])
    check("説明のページ（価格・無料を書いていない）", "防虫管理" in page.title() and "無料" not in T() and not re.search(r"\d円", T())); page.screenshot(path=str(SHOTS / "lp.png"), full_page=True); page.goto(U + "?p=report&site=1"); ym = page.locator("[name=ym]").input_value(); page.goto(U + "?p=surveys"); last = page.locator("a[href*='p=survey&id=']").filter(has_text=re.compile(r"-10$")).first.get_attribute("href").split("id=")[1]
    for name, q in {"geppou": f"f=month&site=1&ym={ym}", "ikkai": f"f=survey&id={last}", "chousahyou": "f=sheet&site=1", "zumen": "f=map&site=1"}.items():
        s = page.goto(U + "?p=print&" + q); x = T(); check(f"印刷 {name}（断りが付き、連絡先が出ない）", s.status == 200 and whole(page) and "判定するものではありません" in x and "000-1111" not in x and "白衣" not in x); page.emulate_media(media="print"); check(f"印刷 {name}：紙でも、グラフの棒と図面の印が消えない", name not in ("geppou", "zumen") or page.locator({"geppou": "svg .vb", "zumen": ".pin"}[name]).first.is_visible()); page.emulate_media(media="null"); page.screenshot(path=str(PRINT / f"{name}.png"), full_page=True); page.pdf(path=str(PRINT / f"{name}.pdf"), prefer_css_page_size=True)
    c2, p2 = r.ctx(); p2.goto(U + "?p=client_edit"); p2.fill("#f_name", "ほかの訪問者"); save(p2); page.goto(U + "?p=clients"); check("訪問者ごとに別のデータ", "ほかの訪問者" in T(), False)
    c3, m = r.ctx(390, 844, is_mobile=True, has_touch=True, device_scale_factor=2)
    for name, q in {"home": "", "site": "?p=site&id=1", "area_in": f"?p=area_in&survey={last}&area=4", "map": "?p=map&site=1", "trend": "?p=trend&site=1", "report": "?p=report&site=1"}.items():
        m.goto(U + q); check(f"スマホ幅 {name}", no_overflow(m) and whole(m)); m.screenshot(path=str(SHOTS / f"mobile_{name}.png"), full_page=True)
    m.goto(U); press(m.locator("button[value=field]")); check("現場の画面に切り替えられる", "きょうの調査" in m.inner_text("h1") and m.goto(U + "?p=clients").status == 403); m.goto(U); m.screenshot(path=str(SHOTS / "mobile_field.png"), full_page=True); b = [x.bounding_box() for x in m.locator("a[href*='p=survey_new'], a[href*='p=survey&id']").all()]; check("きょうの調査：どのボタンも画面の幅に収まる", len(b) >= 3 and all(x["x"] >= 0 and x["x"] + x["width"] <= 390 for x in b)); m.goto(P + "/"); check("スマホ幅 説明のページ", no_overflow(m))


PARTS = {"work": (part_work, "plain"), "gate": (part_gate, "plain"), "role": (part_role, "plain"), "demo_pc": (part_demo_pc, "demo"), "demo_paper": (part_demo_paper, "demo")}
if A.part:
    f, k = PARTS[A.part]; png = getattr(A, k).rstrip("/") + ("/a" if k == "plain" else "") + "/kbouchu-mascot.png"
    # php -S は、接続の取り合いに負けた働き手が次の接続まで待つことがある（製品ではなく試験用サーバーの癖）。画像を取り続けて起こす
    threading.Thread(target=lambda: [raw(png) for _ in iter(lambda: time.sleep(0.4), 1)], daemon=True).start()
    with sync_playwright() as p:
        run = Run(p)
        try:
            f(run, getattr(A, k).rstrip("/"))
        except Exception as e:  # noqa: BLE001 途中で止まったら NG に数える
            errors.append(f"途中で止まった：{type(e).__name__} {str(e)[:600]}")
        run.br.close()
    print(f"@@{n[0]} {json.dumps(errors, ensure_ascii=False)}", flush=True); os._exit(1 if errors else 0)
t0 = time.time(); go = [k for k, v in PARTS.items() if getattr(A, v[1])]; url = [x for k in ("plain", "demo") if getattr(A, k) for x in (f"--{k}", getattr(A, k))]
ps = {k: subprocess.Popen([sys.executable, __file__, "--part", k, *url], stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True) for k in go}; total, bad = 0, []
for k, x in ps.items():
    o = x.communicate()[0]; m = re.search(r"^@@(\d+) (.*)$", o, re.M); print(f"===== {k}\n" + re.sub(r"^@@.*\n?", "", o, flags=re.M))
    if m:
        total += int(m[1]); bad += [f"{k}: {e}" for e in json.loads(m[2])]
    else:
        bad.append(f"{k}: 結果が出なかった")
print(f"{'NG ' + str(len(bad)) if bad else 'OK'}（{total} 件・{time.time() - t0:.0f}秒）")
for e in bad:
    print("  NG:", e)
sys.exit(1 if bad else 0)
