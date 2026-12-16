#!/usr/bin/env python3
"""Kurage Help の通しの試験。手元で php -S を2つ（本体と偽の Stripe）動かし、
申し込み → 振込の入金確認 → 依頼 → 消し込み → カード決済 → 取消 まで確かめる。
本番には触らない。作るものはすべて tests/.site/ と tests/.fake_stripe/ の中。

  /usr/bin/python3 tests/test_flow.py
"""
import json, os, re, shutil, socket, sqlite3, subprocess, sys, time
from pathlib import Path
import requests

ROOT = Path(__file__).resolve().parent.parent
T = ROOT / "tests"
SITE = T / ".site"
FAKE = T / ".fake_stripe"
MAILS = SITE / "mails.jsonl"
OK = FAIL = 0


def check(cond, label):
    global OK, FAIL
    if cond:
        OK += 1; print("  OK  ", label)
    else:
        FAIL += 1; print("  NG  ", label)


def free_port():
    s = socket.socket(); s.bind(("127.0.0.1", 0)); p = s.getsockname()[1]; s.close(); return p


def mails():
    if not MAILS.exists(): return []
    return [json.loads(l) for l in MAILS.read_text().splitlines() if l.strip()]


def csrf(html):
    m = re.search(r'name="csrf" value="([0-9a-f]+)"', html); return m.group(1) if m else ""


def db():
    f = SITE / "helpdesk" / "data" / "khelp.sqlite"
    if not f.exists():
        return _empty()
    return sqlite3.connect(f)


def _empty():
    c = sqlite3.connect(":memory:"); c.execute("create table orders(x)"); return c


shutil.rmtree(SITE, ignore_errors=True); shutil.rmtree(FAKE, ignore_errors=True)
shutil.copytree(ROOT / "helpdesk", SITE / "helpdesk", ignore=shutil.ignore_patterns("config.php", "data"))
P, PS = free_port(), free_port()
pwhash = subprocess.run(["php", "-r", 'echo password_hash("pw-test", PASSWORD_DEFAULT);'], capture_output=True, text=True).stdout
(SITE / "helpdesk" / "config.php").write_text(f"""<?php
define('KHELP_SITE', 'http://127.0.0.1:{P}');
define('KHELP_BASE', '/helpdesk');
define('KHELP_SERVICE_NAME', '試験 保守サービス');
define('KHELP_OPERATOR', '試験株式会社');
define('KHELP_ADMIN_HASH', '{pwhash}');
define('KHELP_ADMIN_EMAILS', 'admin@example.jp');
define('KHELP_MAIL_FROM', 'info@example.jp');
define('KHELP_MAIL_LOG', '{MAILS}');
define('KHELP_STRIPE_SECRET', 'sk_test_x');
define('KHELP_STRIPE_API', 'http://127.0.0.1:{PS}/v1');
define('KHELP_API_TOKEN', 'tok-test-123');
define('KHELP_EXTRA_HEAD', '<!--extra-->');
define('KHELP_BANK', [['金融機関', '試験銀行 本店'], ['口座', '普通 1234567'], ['口座名義', 'シケン']]);
""")
procs = [subprocess.Popen(["php", "-S", f"127.0.0.1:{P}", "-t", str(SITE)], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL),
         subprocess.Popen(["php", "-S", f"127.0.0.1:{PS}", str(T / "fake_stripe.php")], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)]
time.sleep(0.8)
B = f"http://127.0.0.1:{P}/helpdesk/"
try:
    print("紹介ページ")
    s = requests.Session()
    r = s.get(B)
    check(r.status_code == 200 and "100,000円" in r.text and "税込110,000円" in r.text, "価格（税別100,000・税込110,000）が出る")
    check("他社が開発したシステム" in r.text and "Rust" in r.text, "対象（他社開発・言語）が出る")
    check('"@type":"FAQPage"' in r.text and "index,follow" in r.text, "検索に出す設定と FAQ の構造化データ")
    tok = csrf(r.text)

    print("申し込み（振込）")
    form = {"csrf": tok, "company": "試験商事", "name": "山田 太郎", "email": "yamada@example.jp", "phone": "",
            "system_note": "受発注の社内システム。PHP 8。他社が開発。", "tickets": "1", "method": "bank"}
    r = s.post(B + "order.php", data={**form, "csrf": "bad"}, allow_redirects=False)
    check(r.status_code == 303 and not db().execute("select count(*) from orders").fetchone()[0], "CSRF が違えば注文を作らない")
    r = s.post(B + "order.php", data={**form, "website": "spam"}, allow_redirects=False)
    check(db().execute("select count(*) from orders").fetchone()[0] == 0, "ボットの欄が埋まっていれば注文を作らない")
    r = s.post(B + "order.php", data=form)
    check("お振込先" in r.text and "普通 1234567" in r.text and "110,000円" in r.text, "振込先と金額が出る")
    ckey = db().execute("select ckey from customers where email='yamada@example.jp'").fetchone()[0]
    m = mails()
    check(any(x["to"] == "yamada@example.jp" and "【ご注文受付】" in x["subject"] and ckey in x["body"] for x in m), "お客様へ注文受付と専用ページの URL")
    check(any(x["to"] == "admin@example.jp" and "入金待ち" in x["subject"] for x in m), "管理者へ入金待ちの知らせ")

    print("お客様ページ")
    my = B + "my.php?k=" + ckey
    r = s.get(my)
    check("入金待ち" in r.text and '<p class="big">0時間</p>' in r.text, "入金前は残り0時間・入金待ちが出る")
    r = requests.get(B + "my.php?k=" + "0" * 40)
    check("開けません" in r.text and "山田" not in r.text, "違うキーでは開けない")
    r = s.post(my, data={"csrf": csrf(s.get(my).text), "k": ckey, "act": "request", "title": "納期の列を足したい", "body": "受注一覧に納期の列を足してください。"})
    check("ご依頼を受け付けました" in r.text and "#1" in r.text, "依頼を送れる")
    check(any(x["to"] == "admin@example.jp" and "【保守のご依頼】#1" in x["subject"] for x in mails()), "管理者へ依頼の知らせ")

    print("管理画面")
    a = requests.Session()
    r = a.get(B + "admin.php")
    r = a.post(B + "admin.php", data={"csrf": csrf(r.text), "act": "login", "password": "nope"})
    check("パスワードが違います" in r.text, "違うパスワードでは入れない")
    r = a.post(B + "admin.php", data={"csrf": csrf(r.text), "act": "login", "password": "pw-test"})
    check("対応中のご依頼" in r.text, "正しいパスワードで入れる")
    t = csrf(r.text)
    r = a.post(B + "admin.php", data={"csrf": t, "act": "work", "customer_id": "1", "request_id": "1", "date": "2026-12-17", "title": "納期の列", "note": ""})
    check("記録できません" in r.text, "入金前（残り0）は消し込めない")
    r = a.post(B + "admin.php", data={"csrf": t, "act": "paid", "id": "1"})
    check("入金を確認済み" in r.text, "入金を確認済みにできる")
    r = a.post(B + "admin.php", data={"csrf": t, "act": "paid", "id": "1"})
    check("すでに処理" in r.text, "二度押しても時間は二重に足さない")
    check(any(x["to"] == "yamada@example.jp" and "【お支払い確認】" in x["subject"] and "10時間" in x["body"] for x in mails()), "お客様へ入金確認（残り10時間）")
    n0 = len(mails())
    r = a.post(B + "admin.php", data={"csrf": t, "act": "work", "customer_id": "1", "request_id": "1", "date": "2026-12-17", "title": "納期の列を追加", "note": "一覧に列を足した"})
    check("残りは 9時間" in r.text, "1回で1時間を消し込む（残り9時間）")
    check(any(x["to"] == "yamada@example.jp" and "【作業のご報告】" in x["subject"] and "残り時間：9時間" in x["body"] for x in mails()[n0:]), "お客様へ作業の報告")
    r = a.post(B + "admin.php", data={"csrf": t, "act": "work", "customer_id": "1", "request_id": "1", "date": "2026-12-18", "title": "続き", "note": "", "done": "1"})
    check("残りは 8時間" in r.text and db().execute("select status from requests where id=1").fetchone()[0] == "done", "完了にしながら消し込める")
    wid = db().execute("select max(id) from works").fetchone()[0]
    r = a.post(B + "admin.php", data={"csrf": t, "act": "work_del", "id": str(wid)})
    check("取り消しました" in r.text and db().execute("select count(*) from works").fetchone()[0] == 1, "作業の記録を取り消せる（時間が戻る）")
    r = a.post(B + "admin.php", data={"csrf": t, "act": "work", "customer_id": "1", "date": "2026-12-19", "title": "電話で受けた設定変更", "note": ""})
    check("残りは 8時間" in r.text, "依頼の無い作業も消し込める")
    r = a.post(B + "admin.php", data={"csrf": t, "act": "work", "customer_id": "1", "date": "bad", "title": "x"})
    check("作業日の形" in r.text, "日付が変なら記録しない")
    r = requests.post(B + "admin.php", data={"csrf": t, "act": "paid", "id": "1"})
    check("パスワード" in r.text and "入金を確認済み" not in r.text, "ログインしていない人は操作できない")
    r = s.get(my)
    check('<p class="big">8時間</p>' in r.text and "納期の列を追加" in r.text and "電話で受けた設定変更" in r.text, "お客様ページに残り8時間と作業の記録")

    print("カード決済")
    s2 = requests.Session()
    tok = csrf(s2.get(B).text)
    r = s2.post(B + "order.php", data={**form, "csrf": tok, "method": "card", "tickets": "2"}, allow_redirects=False)
    loc = r.headers.get("Location", "")
    check(r.status_code == 303 and loc.startswith("https://fake.stripe/cs_test_"), "カードは Stripe の決済画面へ")
    sid = loc.rsplit("/", 1)[1]
    o2 = db().execute("select id, amount, status from orders where stripe_session=?", (sid,)).fetchone()
    check(o2 and o2[1] == 220000 and o2[2] == "pending", "2枚で税込220,000円・まだ入金待ち")
    check(not any("カード支払い済み" in x["subject"] for x in mails()), "支払い前は管理者へ知らせない")
    r = requests.get(B + "done.php?sid=" + sid)
    check("確認中" in r.text, "支払い前に戻っても入金済みにしない")
    requests.get(f"http://127.0.0.1:{PS}/pay/{sid}")
    r = requests.get(B + "done.php?sid=" + sid)
    check("お支払いありがとうございます" in r.text and "28時間" in r.text, "支払い後は入金済み（残り8+20=28時間）")
    requests.get(B + "done.php?sid=" + sid)
    paid_mails = [x for x in mails() if "【お支払い確認】" in x["subject"]]
    check(len(paid_mails) == 2 and db().execute("select count(*) from orders where status='paid'").fetchone()[0] == 2, "同じ決済で二度戻っても二重に足さない")
    check(any("カード支払い済み" in x["subject"] and "受発注の社内システム" in x["body"] for x in mails()), "管理者へカードの注文（システムの説明つき）")

    tok = csrf(s2.get(B).text)
    r = s2.post(B + "order.php", data={**form, "csrf": tok, "method": "card"}, allow_redirects=False)
    sid3 = r.headers["Location"].rsplit("/", 1)[1]
    requests.get(f"http://127.0.0.1:{PS}/pay/{sid3}?amount=1")
    r = requests.get(B + "done.php?sid=" + sid3)
    check("確認中" in r.text, "金額が合わなければ入金済みにしない")

    tok = csrf(s2.get(B).text)
    r = s2.post(B + "order.php", data={**form, "csrf": tok, "method": "card"}, allow_redirects=False)
    oid4 = db().execute("select max(id) from orders").fetchone()[0]
    r = requests.get(B + f"order.php?cancel={oid4}&k={ckey}")
    check("中断しました" in r.text and db().execute("select status from orders where id=?", (oid4,)).fetchone()[0] == "cancelled", "決済を中断すると注文を取り消す")
    r = requests.get(B + f"order.php?o={oid4}&k=" + "1" * 40)
    check(r.status_code == 404, "他人のキーでは注文を見られない")

    print("払ったあと戻らずに閉じた注文")
    tok = csrf(s2.get(B).text)
    r = s2.post(B + "order.php", data={**form, "csrf": tok, "method": "card"}, allow_redirects=False)
    sid5 = r.headers["Location"].rsplit("/", 1)[1]
    oid5 = db().execute("select id from orders where stripe_session=?", (sid5,)).fetchone()[0]
    r = a.get(B + "admin.php")
    r = a.post(B + "admin.php", data={"csrf": csrf(r.text), "act": "check_card", "id": str(oid5)})
    check("まだ支払われていません" in r.text, "支払っていなければそのまま")
    requests.get(f"http://127.0.0.1:{PS}/pay/{sid5}")
    r = a.post(B + "admin.php", data={"csrf": csrf(r.text), "act": "cancel_order", "id": str(oid5)})
    check("支払い済みでした" in r.text and db().execute("select status from orders where id=?", (oid5,)).fetchone()[0] == "paid", "取り消す前に Stripe に確かめ、払っていれば入金済みにする")

    print("計測のタグ")
    check("<!--extra-->" in requests.get(B).text and "<!--extra-->" not in requests.get(B + "my.php?k=" + ckey).text, "計測のタグはトップだけ・お客様ページには入れない")

    print("使い切り")
    for i in range(38):
        a.post(B + "admin.php", data={"csrf": t, "act": "work", "customer_id": "1", "date": "2026-12-20", "title": f"作業{i}", "note": ""})
    r = a.post(B + "admin.php", data={"csrf": t, "act": "work", "customer_id": "1", "date": "2026-12-20", "title": "超え", "note": ""})
    left = 40 * 60 - db().execute("select sum(minutes) from works").fetchone()[0]
    check(left == 0 and "記録できません" in r.text, "残り0になったらそれ以上消し込めない")
    r = s.get(my)
    check("チケットの追加が必要" in r.text, "お客様ページに追加の案内")

    print("URL の再送")
    n0 = len(mails())
    r = s.get(B + "my.php"); r = s.post(B + "my.php", data={"csrf": csrf(r.text), "act": "resend", "email": "nobody@example.jp"})
    check("お送りしました" in r.text and len(mails()) == n0, "登録の無いメールでも同じ画面・メールは送らない")
    r = s.get(B + "my.php"); r = s.post(B + "my.php", data={"csrf": csrf(r.text), "act": "resend", "email": "yamada@example.jp"})
    check(any(x["to"] == "yamada@example.jp" and "【お客様ページのURL】" in x["subject"] and ckey in x["body"] for x in mails()[n0:]), "登録のあるメールへ URL を送る")

    print("ほかの窓口から時間を足す（api.php）")
    API = B + "api.php"
    r = requests.post(API, json={"action": "balance", "email": "yamada@example.jp"}, headers={"Authorization": "Bearer nope"})
    check(r.status_code == 403, "合言葉が違えば断る")
    H = {"Authorization": "Bearer tok-test-123"}
    g = {"action": "grant", "email": "Sato@Example.jp", "company": "佐藤工業", "name": "佐藤 花子", "hours": 20, "amount": 220000, "source": "vibe", "ref": "vibe-abc123", "note": "代理店経由"}
    n0 = len(mails())
    r = requests.post(API, json=g, headers=H); j = r.json()
    check(r.status_code == 200 and j["ok"] and not j["duplicate"] and j["left_min"] == 1200, "20時間を足せる（新しいお客様）")
    check(any(x["to"] == "sato@example.jp" and "【お支払い確認】" in x["subject"] and "my.php?k=" in x["body"] for x in mails()[n0:]), "お客様へ専用ページの URL")
    check(any(x["to"] == "admin@example.jp" and "【時間を追加・vibe vibe-abc123】" in x["subject"] for x in mails()[n0:]), "管理者へ追加の知らせ")
    n1 = len(mails())
    r = requests.post(API, json=g, headers=H); j = r.json()
    check(j["ok"] and j["duplicate"] and j["left_min"] == 1200 and len(mails()) == n1, "同じ ref は二度足さない・メールも送らない")
    r = requests.post(API, json={**g, "ref": "bad ref!"}, headers=H)
    check(r.status_code == 400, "ref の形が変なら断る")
    r = requests.post(API, json={"action": "balance", "email": "sato@example.jp"}, headers=H); j = r.json()
    check(j["found"] and j["left_min"] == 1200 and "my.php?k=" in j["my_url"], "残り時間とお客様ページの URL を返す")
    r = requests.post(API, json={"action": "balance", "email": "none@example.jp"}, headers=H)
    check(r.json() == {"ok": True, "found": False}, "いないお客様は found:false")
    r = requests.get(r.json() and API)
    check(r.status_code == 405, "GET は受けない")

    r = requests.post(API, json={**g, "ref": "vibe-abc124", "company": "", "name": "", "hours": 1}, headers=H); j = r.json()
    row = db().execute("select company, name from customers where email='sato@example.jp'").fetchone()
    check(j["ok"] and tuple(row) == ("佐藤工業", "佐藤 花子"), "名前を空で送っても登録済みの名前を残す")

    print("お客様の URL を作り直す")
    old = db().execute("select ckey from customers where email='yamada@example.jp'").fetchone()[0]
    r = a.get(B + "admin.php"); n0 = len(mails())
    r = a.post(B + "admin.php", data={"csrf": csrf(r.text), "act": "rekey", "id": "1"})
    new = db().execute("select ckey from customers where email='yamada@example.jp'").fetchone()[0]
    check(new != old and "作り直しました" in r.text, "管理画面で URL を作り直せる")
    check(any(x["to"] == "yamada@example.jp" and new in x["body"] for x in mails()[n0:]), "新しい URL をお客様へメールで送る")
    check(requests.get(B + "my.php?k=" + old).status_code == 404 and requests.get(B + "my.php?k=" + new).status_code == 200, "前の URL は開けない・新しい URL は開ける")
    check("保守したいシステム：" in r.text, "管理画面のお客様に、保守したいシステムの説明が出る")

    print("画面に出す文字のエスケープ")
    s3 = requests.Session(); tok = csrf(s3.get(B).text)
    s3.post(B + "order.php", data={**form, "csrf": tok, "email": "x@example.jp", "company": "<script>alert(1)</script>"})
    k3 = db().execute("select ckey from customers where email='x@example.jp'").fetchone()[0]
    r = s3.get(B + "my.php?k=" + k3)
    check("<script>alert(1)" not in r.text and "&lt;script&gt;" in r.text, "会社名の <script> はそのまま出さない")
finally:
    for p in procs: p.terminate()

print(f"\n成功 {OK} 件 / 失敗 {FAIL} 件")
sys.exit(1 if FAIL else 0)
