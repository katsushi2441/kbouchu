#!/usr/bin/env python3
"""条文を項ごとに1行で見る（調べもの用）: python3 scripts/egov_show.py outputs/egov/<ID>.json 条番号 ... [-n 文字数]"""
import sys, os
sys.path.insert(0, os.path.dirname(__file__))
from egov_text import load, article, txt
args = sys.argv[2:]; lim = 400
if "-n" in args:
    i = args.index("-n"); lim = int(args[i + 1]); del args[i:i + 2]
d, root = load(sys.argv[1])
print(d["revision_info"]["law_revision_id"])
for num in args:
    a = article(root, num)
    if a is None:
        print("====", num, "（無い）"); continue
    cap = a.find("ArticleCaption")
    print("====", num, txt(cap) if cap is not None else "")
    for p in a.iter("Paragraph"):
        print(f"  [{p.get('Num')}]", txt(p).replace("\n", "")[:lim])
