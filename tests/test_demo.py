#!/usr/bin/env python3
"""デモ（KHELP_DEMO）の試験。見る人ごとの見本の台帳・見本のお客様ページ・管理画面 demo・見本の決済・メールを画面に出す。
  /usr/bin/python3 tests/test_demo.py
"""
import re, shutil, socket, subprocess, sys, time
from pathlib import Path
import requests
ROOT = Path(__file__).resolve().parent.parent
SITE = ROOT / "tests" / ".site_demo"
shutil.rmtree(SITE, ignore_errors=True)
shutil.copytree(ROOT / "helpdesk", SITE / "khelp", ignore=shutil.ignore_patterns("config.php", "data"))
s = socket.socket(); s.bind(("127.0.0.1", 0)); P = s.getsockname()[1]; s.close()
(SITE / "khelp" / "config.php").write_text(f"""<?php
define('KHELP_DEMO', true);
define('KHELP_SITE', 'http://127.0.0.1:{P}');
define('KHELP_BASE', '/khelp');
define('KHELP_BANK', [['金融機関', '見本銀行 本店'], ['口座', '普通 0000000'], ['口座名義', 'ミホン']]);
""")
srv = subprocess.Popen(["php", "-S", f"127.0.0.1:{P}", "-t", str(SITE)], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
time.sleep(0.7)
B = f"http://127.0.0.1:{P}/khelp/"
ok = fail = 0
def check(c, label):
    global ok, fail
    if c: ok += 1; print("  OK  ", label)
    else: fail += 1; print("  NG  ", label)
csrf = lambda h: (re.search(r'name="csrf" value="([0-9a-f]+)"', h) or [None, ""])[1]
try:
    a = requests.Session()
    r = a.get(B)
    check("これはデモです" in r.text and "見本のお客様のページ" in r.text, "デモの帯が出る")
    r = a.get(B + "my.php?k=" + "a1" * 20)
    check('<p class="big">8時間</p>' in r.text and "納期の列を追加" in r.text and "CSV の取り込み" in r.text, "見本のお客様ページ（残り8時間・作業・依頼）")
    r = a.get(B + "admin.php"); r = a.post(B + "admin.php", data={"csrf": csrf(r.text), "act": "login", "password": "demo"})
    check("対応中のご依頼" in r.text and "CSV の取り込み" in r.text and "見本商事" in r.text, "管理画面に demo で入れる（依頼・入金待ち）")
    r = a.post(B + "admin.php", data={"csrf": csrf(r.text), "act": "work", "customer_id": "1", "request_id": "2", "date": "2026-12-17", "title": "文字コードの判定を追加", "note": ""})
    check("残りは 7時間" in r.text and "見本のため、送らずにここへ出したメール" in r.text and "【作業のご報告】" in r.text, "消し込むと報告のメールを画面に出す")
    b = requests.Session()
    r = b.get(B + "my.php?k=" + "a1" * 20)
    check('<p class="big">8時間</p>' in r.text, "ほかの人の見本の台帳は別（8時間のまま）")
    r = b.get(B); t = csrf(r.text)
    r = b.post(B + "order.php", data={"csrf": t, "company": "試し", "name": "試し", "email": "t@example.jp", "system_note": "試しのシステムの説明です。", "tickets": "1", "method": "card"})
    check("お支払いありがとうございます" in r.text and "10時間" in r.text, "見本の決済で、すぐ入金済みになる")
    check("【お支払い確認】" in r.text, "画面を移っても見本のメールが出る")
    n = len(list((SITE / "khelp" / "data" / "demo").iterdir()))
    check(n == 2, "見る人ごとに台帳が1つずつ（2人で2つ）")
finally:
    srv.terminate()
    shutil.rmtree(SITE, ignore_errors=True)
print(f"\n成功 {ok} 件 / 失敗 {fail} 件"); sys.exit(1 if fail else 0)
