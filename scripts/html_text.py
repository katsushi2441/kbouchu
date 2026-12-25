#!/usr/bin/env python3
"""公表ページの HTML を文字にする（調べもの用）: python3 scripts/html_text.py ファイル"""
import re, sys, html
s = open(sys.argv[1], "rb").read().decode("utf-8", "replace")
s = re.sub(r"<(script|style)[^>]*>.*?</\1>", "", s, flags=re.S)
s = re.sub(r'<a[^>]+href="([^"]+)"[^>]*>(.*?)</a>', lambda m: m[2] + " [" + m[1] + "]", s, flags=re.S)
s = html.unescape(re.sub(r"<[^>]+>", "\n", s))
print("\n".join(x.strip() for x in s.splitlines() if x.strip()))
