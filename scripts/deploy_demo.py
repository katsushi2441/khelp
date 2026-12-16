#!/usr/bin/env python3
"""デモの公開。https://proto.exbridge.jp/khelp/
見本のモード（KHELP_DEMO）。メールは送らず画面に出し、カードの決済も見本で済ませる。データは見る人ごとの台帳で2日で消える。
設定（config.php）はここで作って置く。サーバーの data/ の中身には触らない。
  /usr/bin/python3 scripts/deploy_demo.py --go
認証は aixec/.env の FTP_HOST / FTP_USER / FTP_PASS。"""
import argparse, ftplib, io, os, subprocess, sys
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SRC = os.path.join(ROOT, 'helpdesk')
REMOTE = '/web/proto_exbridge_jp/khelp'
OGP = '/home/kojima/work/khelp-sales/ogp/khelp.png'
GET_URL = os.environ.get('KHELP_GET_URL', 'https://kappstore.exbridge.jp/app.php?id=fdd4759d85933a71#ref=khelp-demo')

CONFIG = r"""<?php
// デモの設定（scripts/deploy_demo.py が作る）
define('KHELP_DEMO', true);
define('KHELP_SITE', 'https://proto.exbridge.jp');
define('KHELP_BASE', '/khelp');
define('KHELP_SERVICE_NAME', 'Kurage Help 見本の保守サービス');
define('KHELP_OPERATOR', '見本の会社');
define('KHELP_BANK', [['金融機関', '見本銀行 本店'], ['口座', '普通 0000000'], ['口座名義', 'ミホンノカイシャ']]);
define('KHELP_LOGO', 'https://kappstore.exbridge.jp/assets/kurage-face-192.webp');
define('KHELP_HOME_URL', 'https://proto.exbridge.jp/khelp/');
define('KHELP_HOME_NAME', 'Kurage Help デモ');
define('KHELP_NAV', [['Kurage App Store', 'https://kappstore.exbridge.jp/#ref=khelp-demo'], ['デモの一覧', 'https://proto.exbridge.jp/#ref=khelp-demo']]);
define('KHELP_FOOTER_HTML', '<p>Kurage Help のデモ — 開発 <a href="https://exbridge.jp/profile.html#ref=khelp-demo">株式会社エクスブリッジ</a>（名古屋市瑞穂区）</p>');
define('KHELP_OG_IMAGE', 'https://proto.exbridge.jp/khelp/ogp.png');
define('KHELP_DEMO_GET_URL', '%GET%');
define('KHELP_EXTRA_HEAD', "<script>(function(){var s=document.createElement('script');s.src='https://kurage.exbridge.jp/simpletrack.php?url='+encodeURIComponent(location.href)+'&ref='+encodeURIComponent(document.referrer);s.async=true;document.head.appendChild(s)})();</script>");
""".replace('%GET%', GET_URL.replace("'", ''))

HTACCESS_EXTRA = 'AddHandler php-script .php\n'


def main():
    ap = argparse.ArgumentParser(); ap.add_argument('--go', action='store_true'); a = ap.parse_args()
    files = []
    for dp, dn, fn in os.walk(SRC):
        dn[:] = [d for d in dn if d != 'data']
        for n in fn:
            rel = os.path.relpath(os.path.join(dp, n), SRC)
            if rel in ('config.php', 'api.php') or rel.endswith('.example'):
                continue  # 本番の設定は出さない。デモに api の入口は要らない
            files.append(rel)
    for rel in files:
        if rel.endswith('.php'):
            subprocess.run(['php', '-l', os.path.join(SRC, rel)], check=True, stdout=subprocess.DEVNULL)
    blobs = {rel: open(os.path.join(SRC, rel), 'rb').read() for rel in files}
    blobs['.htaccess'] = (HTACCESS_EXTRA + blobs['.htaccess'].decode()).encode()
    blobs['config.php'] = CONFIG.encode()
    blobs['ogp.png'] = open(OGP, 'rb').read()
    for rel in sorted(blobs):
        print('up:', rel, len(blobs[rel]))
    if not a.go:
        print('（--go で置く）'); return
    f = ftplib.FTP(); f.encoding = 'utf-8'
    f.connect(os.environ['FTP_HOST'], 21, timeout=60); f.login(os.environ['FTP_USER'], os.environ['FTP_PASS'])
    for d in (REMOTE, REMOTE + '/inc', REMOTE + '/data', REMOTE + '/data/demo'):
        try: f.mkd(d)
        except ftplib.error_perm: pass
    # PHP（apache）が見本の台帳を作れるように
    for d in (REMOTE + '/data', REMOTE + '/data/demo'):
        try: f.sendcmd('SITE CHMOD 777 ' + d)
        except ftplib.error_perm as e: print('chmod:', d, e)
    f.storbinary(f'STOR {REMOTE}/data/.htaccess', io.BytesIO(b'Require all denied\nDeny from all\n'))
    for rel, b in sorted(blobs.items()):
        f.storbinary(f'STOR {REMOTE}/{rel}.new', io.BytesIO(b))
        f.rename(f'{REMOTE}/{rel}.new', f'{REMOTE}/{rel}')
    f.quit()
    print('published: https://proto.exbridge.jp/khelp/')


if __name__ == '__main__':
    sys.exit(main())
