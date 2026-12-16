<?php
declare(strict_types=1);
/**
 * Kurage Help — 時間チケット制の保守サービスを売り、使った時間を消し込む仕組み。
 *
 * 【残り時間は保存しない】
 * 残り時間は「入金済みの注文の時間 − 作業の記録の時間」で毎回求める。
 * 残り時間を別に持つと、注文の取消や作業の取消のたびに二か所を直すことになり、
 * 片方だけ直した瞬間にお客様の画面と請求がずれる。
 *
 * 【分で持つ】
 * 台帳の中は整数の「分」。消し込みの単位（既定60分＝1時間）も設定で決める。
 *
 * 【入金済みだけが買った時間】
 * 振込の入金待ちの注文は時間に足さない。管理者が入金を確かめてはじめて足す。
 * カードは Stripe から戻ってきた決済の番号を Stripe に問い合わせ、支払い済みと
 * 金額が合っていることを確かめてから足す（webhook は使わない）。
 */

date_default_timezone_set('Asia/Tokyo');
ini_set('display_errors', '0');   // 警告に混ざるサーバー上の場所や設定を、画面に出さない
mb_internal_encoding('UTF-8');

$__cfg = dirname(__DIR__) . '/config.php';
if (is_file($__cfg)) { require $__cfg; }
unset($__cfg);

$__defaults = [
    'KHELP_DEMO'            => false,           // 見本。メールを送らず、決済も見本で済ませる
    'KHELP_SITE'            => 'https://example.jp',
    'KHELP_BASE'            => '/helpdesk',
    'KHELP_SERVICE_NAME'    => 'Kurage Help 保守サービス',
    'KHELP_OPERATOR'        => '株式会社◯◯',
    'KHELP_HOURS_PER_TICKET'=> 10,              // 1枚のチケットの時間
    'KHELP_TICKET_PRICE'    => 100000,          // 1枚の価格（税別・円）
    'KHELP_TAX_RATE'        => 10,              // 消費税（%）
    'KHELP_MAX_TICKETS'     => 5,               // 1回の注文で買える枚数
    'KHELP_UNIT_MIN'        => 60,              // 1回の作業で消し込む時間（分）
    'KHELP_LANGS'           => ['PHP', 'Python', 'Java', 'Rust', 'JavaScript / TypeScript'],
    'KHELP_ADMIN_HASH'      => '',              // password_hash() の値
    'KHELP_ADMIN_EMAILS'    => '',              // 通知と控えの宛先（カンマ区切り）
    'KHELP_MAIL_FROM'       => '',
    'KHELP_MAIL_FROM_NAME'  => '',
    'KHELP_STRIPE_SECRET'   => '',
    'KHELP_KV_CONFIG'       => '',              // $KV_STRIPE['secret'] を定義している PHP（同じ鍵を使い回すとき）
    'KHELP_STRIPE_API'      => 'https://api.stripe.com/v1',
    'KHELP_BANK'            => [],              // [['金融機関', '…'], ['口座', '…'], ['口座名義', '…']]
    'KHELP_LEGAL_URL'       => '',              // 特定商取引法に基づく表記
    'KHELP_TERMS_URL'       => '',
    'KHELP_LOGO'            => '',
    'KHELP_HOME_URL'        => '',
    'KHELP_HOME_NAME'       => '',
    'KHELP_NAV'             => [],              // [['名前', 'URL'], …]
    'KHELP_FOOTER_HTML'     => '',
    'KHELP_OG_IMAGE'        => '',
    'KHELP_EXTRA_HEAD'      => '',              // 計測などを head に足す
    'KHELP_DATA_DIR'        => dirname(__DIR__) . '/data',
    'KHELP_API_TOKEN'       => '',              // ほかの販売の窓口から時間を足す入口（api.php）の合言葉。空なら入口を閉じる
    'KHELP_DEMO_GET_URL'    => '',              // デモの帯に出す「この仕組みを入手」の行き先
    'KHELP_MAIL_LOG'        => '',              // 試験用。ここに書けばメールは送らずファイルに残す
];
foreach ($__defaults as $__k => $__v) { if (!defined($__k)) { define($__k, $__v); } }
unset($__defaults, $__k, $__v);

/* ------------------------------------------------------------------ 共通 */

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function khelp_url(string $path = ''): string { return rtrim(KHELP_SITE, '/') . KHELP_BASE . '/' . ltrim($path, '/'); }

function khelp_now(): string { return date('Y-m-d H:i:s'); }

function khelp_ticket_tax_in(): int { return (int)round(KHELP_TICKET_PRICE * (100 + KHELP_TAX_RATE) / 100); }

/** 分を「◯時間」「◯時間◯分」で出す。マイナスもそのまま出す（買った時間を超えたことが見えるように）。 */
function khelp_fmt_min(int $m): string
{
    $sign = $m < 0 ? '−' : '';
    $m = abs($m);
    $hh = intdiv($m, 60); $mm = $m % 60;
    if ($mm === 0) { return $sign . $hh . '時間'; }
    return $sign . ($hh > 0 ? $hh . '時間' : '') . $mm . '分';
}

function khelp_yen(int $n): string { return number_format($n) . '円'; }

function khelp_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) { return; }
    session_name('khelp_sess');
    session_set_cookie_params(['lifetime' => 0, 'path' => KHELP_BASE . '/', 'secure' => !empty($_SERVER['HTTPS']),
        'httponly' => true, 'samesite' => 'Lax']);
    session_start();
    if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(24)); }
}

function khelp_csrf(): string { khelp_session(); return (string)$_SESSION['csrf']; }

function khelp_csrf_ok(): bool
{
    khelp_session();
    return hash_equals((string)$_SESSION['csrf'], (string)($_POST['csrf'] ?? ''));
}

function khelp_ip(): string { return (string)($_SERVER['REMOTE_ADDR'] ?? ''); }

/* ------------------------------------------------------------------ 台帳（SQLite） */

function khelp_db(): PDO
{
    static $db = null;
    if ($db) { return $db; }
    $dir = KHELP_DATA_DIR;
    if (!is_dir($dir)) { @mkdir($dir, 0700, true); }
    if (!is_file($dir . '/.htaccess')) { @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n"); }
    $seed = false;
    if (KHELP_DEMO) {
        // 見本は見る人ごとに別の台帳（ほかの人の入力が見えない・壊されない）。2日で消す
        khelp_session();
        if (empty($_SESSION['demo_id'])) { $_SESSION['demo_id'] = bin2hex(random_bytes(10)); }
        $root = $dir . '/demo';
        if (!is_dir($root)) { @mkdir($root, 0700, true); }
        if (random_int(1, 50) === 1) { khelp_demo_cleanup($root); }
        $dir = $root . '/' . $_SESSION['demo_id'];
        if (!is_dir($dir)) { @mkdir($dir, 0700, true); $seed = true; }
    }
    $db = new PDO('sqlite:' . $dir . '/khelp.sqlite', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $db->exec('PRAGMA busy_timeout = 10000');
    $db->exec('PRAGMA foreign_keys = ON');
    $db->exec(<<<SQL
CREATE TABLE IF NOT EXISTS customers (
  id INTEGER PRIMARY KEY, email TEXT NOT NULL UNIQUE, company TEXT NOT NULL DEFAULT '', name TEXT NOT NULL DEFAULT '',
  phone TEXT NOT NULL DEFAULT '', ckey TEXT NOT NULL UNIQUE, created_at TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS orders (
  id INTEGER PRIMARY KEY, no TEXT UNIQUE, customer_id INTEGER NOT NULL REFERENCES customers(id),
  tickets INTEGER NOT NULL, minutes INTEGER NOT NULL, amount INTEGER NOT NULL, method TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'pending', stripe_session TEXT NOT NULL DEFAULT '', system_note TEXT NOT NULL DEFAULT '',
  created_at TEXT NOT NULL, paid_at TEXT NOT NULL DEFAULT '');
CREATE TABLE IF NOT EXISTS requests (
  id INTEGER PRIMARY KEY, customer_id INTEGER NOT NULL REFERENCES customers(id), title TEXT NOT NULL, body TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'open', created_at TEXT NOT NULL, done_at TEXT NOT NULL DEFAULT '');
CREATE TABLE IF NOT EXISTS works (
  id INTEGER PRIMARY KEY, customer_id INTEGER NOT NULL REFERENCES customers(id), request_id INTEGER,
  work_date TEXT NOT NULL, minutes INTEGER NOT NULL, title TEXT NOT NULL, note TEXT NOT NULL DEFAULT '',
  created_by TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS hits (k TEXT NOT NULL, at INTEGER NOT NULL);
CREATE INDEX IF NOT EXISTS hits_k ON hits(k, at);
CREATE TABLE IF NOT EXISTS log (id INTEGER PRIMARY KEY, at TEXT NOT NULL, actor TEXT NOT NULL, action TEXT NOT NULL, detail TEXT NOT NULL);
SQL);
    // 2026-12-17 ほかの窓口からの時間の追加（api.php）。ext_ref で同じ注文を二重に足さない
    $cols = array_column($db->query('PRAGMA table_info(orders)')->fetchAll(), 'name');
    if (!in_array('ext_ref', $cols, true)) { $db->exec("ALTER TABLE orders ADD COLUMN ext_ref TEXT NOT NULL DEFAULT ''"); }
    if (!in_array('source', $cols, true)) { $db->exec("ALTER TABLE orders ADD COLUMN source TEXT NOT NULL DEFAULT ''"); }
    $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS orders_ext_ref ON orders(ext_ref) WHERE ext_ref <> ''");
    if ($seed) { khelp_demo_seed($db); }
    return $db;
}

function khelp_log(string $actor, string $action, string $detail): void
{
    khelp_db()->prepare('INSERT INTO log(at, actor, action, detail) VALUES(?,?,?,?)')
        ->execute([khelp_now(), $actor, $action, $detail]);
}

/** 回数の上限。$k の記録が $sec 秒以内に $max 件あれば false。通れば1件足す。 */
function khelp_rate(string $k, int $max, int $sec): bool
{
    $db = khelp_db();
    $now = time();
    $db->prepare('DELETE FROM hits WHERE at < ?')->execute([$now - 86400 * 2]);
    $st = $db->prepare('SELECT COUNT(*) FROM hits WHERE k = ? AND at >= ?');
    $st->execute([$k, $now - $sec]);
    if ((int)$st->fetchColumn() >= $max) { return false; }
    $db->prepare('INSERT INTO hits(k, at) VALUES(?, ?)')->execute([$k, $now]);
    return true;
}

/* ------------------------------------------------------------------ お客様・残り時間 */

function khelp_customer_by_key(string $k): ?array
{
    if (!preg_match('/^[0-9a-f]{40}$/', $k)) { return null; }
    $st = khelp_db()->prepare('SELECT * FROM customers WHERE ckey = ?');
    $st->execute([$k]);
    return $st->fetch() ?: null;
}

function khelp_customer(int $id): ?array
{
    $st = khelp_db()->prepare('SELECT * FROM customers WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** 同じメールなら同じお客様（同じ専用ページ）。会社名などは新しい入力で上書きする。 */
function khelp_upsert_customer(string $email, string $company, string $name, string $phone): array
{
    $db = khelp_db();
    $st = $db->prepare('SELECT * FROM customers WHERE email = ?');
    $st->execute([$email]);
    $c = $st->fetch();
    if ($c) {
        // 空で届いた項目は前の値を残す（ほかの窓口から名前を省いて時間を足しても、名前が消えない）
        $db->prepare('UPDATE customers SET company = ?, name = ?, phone = ? WHERE id = ?')
            ->execute([$company !== '' ? $company : $c['company'], $name !== '' ? $name : $c['name'], $phone !== '' ? $phone : $c['phone'], $c['id']]);
        return khelp_customer((int)$c['id']);
    }
    $db->prepare('INSERT INTO customers(email, company, name, phone, ckey, created_at) VALUES(?,?,?,?,?,?)')
        ->execute([$email, $company, $name, $phone, bin2hex(random_bytes(20)), khelp_now()]);
    return khelp_customer((int)$db->lastInsertId());
}

/** [買った分, 使った分, 残り, 入金待ちの分]（いずれも分） */
function khelp_balance(int $cid): array
{
    $db = khelp_db();
    $st = $db->prepare("SELECT COALESCE(SUM(minutes),0) FROM orders WHERE customer_id = ? AND status = 'paid'");
    $st->execute([$cid]); $bought = (int)$st->fetchColumn();
    $st = $db->prepare("SELECT COALESCE(SUM(minutes),0) FROM orders WHERE customer_id = ? AND status = 'pending' AND method = 'bank'");
    $st->execute([$cid]); $pending = (int)$st->fetchColumn();
    $st = $db->prepare('SELECT COALESCE(SUM(minutes),0) FROM works WHERE customer_id = ?');
    $st->execute([$cid]); $used = (int)$st->fetchColumn();
    return [$bought, $used, $bought - $used, $pending];
}

function khelp_my_url(array $c): string { return khelp_url('my.php?k=' . $c['ckey']); }

/* ------------------------------------------------------------------ 注文 */

function khelp_create_order(array $c, int $tickets, string $method, string $note): array
{
    $db = khelp_db();
    $db->prepare('INSERT INTO orders(customer_id, tickets, minutes, amount, method, system_note, created_at) VALUES(?,?,?,?,?,?,?)')
        ->execute([$c['id'], $tickets, $tickets * KHELP_HOURS_PER_TICKET * 60, $tickets * khelp_ticket_tax_in(), $method, $note, khelp_now()]);
    $id = (int)$db->lastInsertId();
    $no = 'HD' . date('Ymd') . '-' . sprintf('%04d', $id);
    $db->prepare('UPDATE orders SET no = ? WHERE id = ?')->execute([$no, $id]);
    khelp_log('customer:' . $c['id'], 'order', "$no $method {$tickets}枚");
    return khelp_order($id);
}

function khelp_order(int $id): ?array
{
    $st = khelp_db()->prepare('SELECT * FROM orders WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** 入金待ち→入金済み。すでに入金済み・取消なら何もしない（二重に時間を足さない・二重にメールを送らない）。 */
function khelp_mark_paid(int $id, string $actor, string $session = ''): bool
{
    $st = khelp_db()->prepare("UPDATE orders SET status = 'paid', paid_at = ?, stripe_session = CASE WHEN ? = '' THEN stripe_session ELSE ? END
                               WHERE id = ? AND status = 'pending'");
    $st->execute([khelp_now(), $session, $session, $id]);
    if ($st->rowCount() !== 1) { return false; }
    $o = khelp_order($id);
    khelp_log($actor, 'paid', $o['no']);
    khelp_mail_paid($o);
    return true;
}

function khelp_cancel_order(int $id, string $actor): bool
{
    $st = khelp_db()->prepare("UPDATE orders SET status = 'cancelled' WHERE id = ? AND status = 'pending'");
    $st->execute([$id]);
    if ($st->rowCount() !== 1) { return false; }
    khelp_log($actor, 'cancel', (string)khelp_order($id)['no']);
    return true;
}

/**
 * ほかの販売の窓口（自社の受注の仕組み・請求書払いなど）で売れた時間を足す。お支払いはその窓口で済んでいる前提。
 * $ref はその窓口の注文番号。同じ $ref は二度足さない（呼び直しても安全）。
 * @return array{0:bool,1:string|array}
 */
function khelp_grant(string $email, string $company, string $name, string $phone, int $hours, int $amount, string $source, string $ref, string $note): array
{
    $email = strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { return [false, 'メールアドレスの形が正しくありません']; }
    if ($hours < 1 || $hours > 1000) { return [false, '時間は1〜1000で指定してください']; }
    if (!preg_match('/^[A-Za-z0-9_.:\-]{1,80}$/', $ref)) { return [false, 'ref（窓口の注文番号）の形が正しくありません']; }
    $db = khelp_db();
    $st = $db->prepare('SELECT * FROM orders WHERE ext_ref = ?');
    $st->execute([$ref]);
    if ($dup = $st->fetch()) { return [true, ['order' => $dup, 'duplicate' => true]]; }
    $c = khelp_upsert_customer($email, mb_substr($company, 0, 100), mb_substr($name !== '' ? $name : $company, 0, 60), mb_substr($phone, 0, 30));
    $db->prepare("INSERT INTO orders(customer_id, tickets, minutes, amount, method, status, system_note, created_at, paid_at, ext_ref, source)
                  VALUES(?,?,?,?,'external','paid',?,?,?,?,?)")
        ->execute([$c['id'], intdiv($hours, max(1, KHELP_HOURS_PER_TICKET)), $hours * 60, max(0, $amount), mb_substr($note, 0, 3000), khelp_now(), khelp_now(), $ref, mb_substr($source, 0, 40)]);
    $id = (int)$db->lastInsertId();
    $no = 'HD' . date('Ymd') . '-' . sprintf('%04d', $id);
    $db->prepare('UPDATE orders SET no = ? WHERE id = ?')->execute([$no, $id]);
    khelp_log('api:' . $source, 'grant', "$no $ref {$hours}時間 customer:{$c['id']}");
    $o = khelp_order($id);
    khelp_mail_paid($o);
    return [true, ['order' => $o, 'duplicate' => false]];
}

/* ------------------------------------------------------------------ 依頼と作業 */

function khelp_add_request(array $c, string $title, string $body): int
{
    $db = khelp_db();
    $db->prepare('INSERT INTO requests(customer_id, title, body, created_at) VALUES(?,?,?,?)')
        ->execute([$c['id'], $title, $body, khelp_now()]);
    $id = (int)$db->lastInsertId();
    khelp_log('customer:' . $c['id'], 'request', "#$id $title");
    return $id;
}

function khelp_request(int $id): ?array
{
    $st = khelp_db()->prepare('SELECT * FROM requests WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/**
 * 作業を1回記録して、決まった単位（既定1時間）を消し込む。
 * 残りが1単位に満たなければ記録しない（買っていない時間を使わせない）。
 * 確認と書き込みを同じトランザクションに入れ、同時に2人が押しても残りを割らない。
 * @return array{0:bool,1:string|array}
 */
function khelp_add_work(int $cid, ?int $requestId, string $date, string $title, string $note, string $actor): array
{
    $title = trim($title);
    if ($title === '') { return [false, '作業の件名を入れてください。']; }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) { return [false, '作業日の形が正しくありません。']; }
    $db = khelp_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        if ($requestId !== null) {
            $r = khelp_request($requestId);
            if (!$r || (int)$r['customer_id'] !== $cid) { $db->exec('ROLLBACK'); return [false, '依頼が見つかりません。']; }
        }
        [, , $left] = khelp_balance($cid);
        if ($left < KHELP_UNIT_MIN) {
            $db->exec('ROLLBACK');
            return [false, '残り時間が ' . khelp_fmt_min($left) . ' なので記録できません。追加のチケットをご案内してください。'];
        }
        $db->prepare('INSERT INTO works(customer_id, request_id, work_date, minutes, title, note, created_by, created_at) VALUES(?,?,?,?,?,?,?,?)')
            ->execute([$cid, $requestId, $date, KHELP_UNIT_MIN, $title, $note, $actor, khelp_now()]);
        $wid = (int)$db->lastInsertId();
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
    khelp_log($actor, 'work', "#$wid customer:$cid $title");
    [, , $left] = khelp_balance($cid);
    return [true, ['id' => $wid, 'left' => $left]];
}

function khelp_delete_work(int $id, string $actor): ?array
{
    $st = khelp_db()->prepare('SELECT * FROM works WHERE id = ?');
    $st->execute([$id]);
    $w = $st->fetch();
    if (!$w) { return null; }
    khelp_db()->prepare('DELETE FROM works WHERE id = ?')->execute([$id]);
    khelp_log($actor, 'work_delete', "#$id customer:{$w['customer_id']} {$w['title']}");
    return $w;
}

/* ------------------------------------------------------------------ メール */

function khelp_admin_emails(): array
{
    $out = [];
    foreach (explode(',', (string)KHELP_ADMIN_EMAILS) as $a) {
        $a = trim($a);
        if ($a !== '' && filter_var($a, FILTER_VALIDATE_EMAIL)) { $out[] = $a; }
    }
    return $out;
}

/** 見本で送ったことにしたメール。画面を移っても見えるようにセッションに置き、出したら消す */
function khelp_demo_mails(?array $add = null): array
{
    khelp_session();
    if ($add) { $_SESSION['demo_mails'][] = $add; $_SESSION['demo_mails'] = array_slice($_SESSION['demo_mails'], -10); return []; }
    $m = $_SESSION['demo_mails'] ?? [];
    $_SESSION['demo_mails'] = [];
    return $m;
}

/** 見本の台帳のうち、2日より古いものを消す */
function khelp_demo_cleanup(string $root): void
{
    foreach ((array)glob($root . '/*', GLOB_ONLYDIR) as $d) {
        if (filemtime($d) < time() - 86400 * 2) {
            foreach ((array)glob($d . '/*') as $f) { @unlink($f); }
            @rmdir($d);
        }
    }
}

/** 見本の台帳の最初の中身（お客様2件・注文・依頼・作業） */
function khelp_demo_seed(PDO $db): void
{
    $now = time();
    $t = fn(int $daysAgo) => date('Y-m-d H:i:s', $now - 86400 * $daysAgo);
    $d = fn(int $daysAgo) => date('Y-m-d', $now - 86400 * $daysAgo);
    $ins = fn(string $sql, array $v) => $db->prepare($sql)->execute($v);
    $ins('INSERT INTO customers(id, email, company, name, phone, ckey, created_at) VALUES(1,?,?,?,?,?,?)',
        ['yamada@example.jp', '見本工業株式会社', '山田 太郎', '052-000-0000', str_repeat('a1', 20), $t(40)]);
    $ins('INSERT INTO customers(id, email, company, name, phone, ckey, created_at) VALUES(2,?,?,?,?,?,?)',
        ['sato@example.jp', '見本商事株式会社', '佐藤 花子', '', str_repeat('b2', 20), $t(2)]);
    $h = KHELP_HOURS_PER_TICKET * 60; $p = khelp_ticket_tax_in();
    $ins("INSERT INTO orders(id, no, customer_id, tickets, minutes, amount, method, status, system_note, created_at, paid_at) VALUES(1,?,1,1,?,?,'card','paid',?,?,?)",
        ['HD' . date('Ymd', $now - 86400 * 40) . '-0001', $h, $p, '受発注の社内システム。PHP 8 と MySQL。5年前に他社が開発。ソースは自社の GitHub にあります。', $t(40), $t(40)]);
    $ins("INSERT INTO orders(id, no, customer_id, tickets, minutes, amount, method, status, system_note, created_at) VALUES(2,?,2,1,?,?,'bank','pending',?,?)",
        ['HD' . date('Ymd', $now - 86400 * 2) . '-0002', $h, $p, '予約サイト（Python・Django）。開発した会社と連絡が取れなくなった。', $t(2)]);
    $ins("INSERT INTO requests(id, customer_id, title, body, status, created_at, done_at) VALUES(1,1,?,?,'done',?,?)",
        ['受注一覧に「納期」の列を足したい', "受注一覧の画面に、納期の列を足してください。\n納期の近い順に並べ替えられると助かります。", $t(30), $t(28)]);
    $ins("INSERT INTO requests(id, customer_id, title, body, status, created_at) VALUES(2,1,?,?,'open',?)",
        ['CSV の取り込みで文字化けする', "取引先からもらった CSV（Excel で保存したもの）を取り込むと、会社名が文字化けします。", $t(1)]);
    $ins("INSERT INTO works(customer_id, request_id, work_date, minutes, title, note, created_by, created_at) VALUES(1,1,?,?,?,?,'admin',?)",
        [$d(29), KHELP_UNIT_MIN, '納期の列を追加', '受注一覧に納期の列を足し、並べ替えられるようにしました。', $t(29)]);
    $ins("INSERT INTO works(customer_id, request_id, work_date, minutes, title, note, created_by, created_at) VALUES(1,1,?,?,?,?,'admin',?)",
        [$d(28), KHELP_UNIT_MIN, '納期の列の表示の確認と手直し', 'スマホの幅で列がはみ出していたので直しました。', $t(28)]);
}

/** 控えは管理者へ Bcc。宛先が管理者自身なら Bcc しない。 */
function khelp_mail(string $to, string $subject, string $body): bool
{
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) { return false; }
    $body .= "\n\n--\n" . KHELP_SERVICE_NAME . "\n" . khelp_url() . "\n" . KHELP_OPERATOR . "\n";
    if (KHELP_DEMO) { khelp_demo_mails(['to' => $to, 'subject' => $subject, 'body' => $body]); return true; }
    if (KHELP_MAIL_LOG !== '') {
        file_put_contents(KHELP_MAIL_LOG, json_encode(['to' => $to, 'subject' => $subject, 'body' => $body, 'bcc' => khelp_admin_emails()], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
        return true;
    }
    $from = (string)KHELP_MAIL_FROM;
    if ($from === '') { return false; }
    $name = (string)(KHELP_MAIL_FROM_NAME ?: KHELP_SERVICE_NAME);
    $hd = ['From: =?UTF-8?B?' . base64_encode($name) . "?= <$from>", "Reply-To: $from", 'MIME-Version: 1.0',
           'Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: base64'];
    $bcc = array_values(array_filter(khelp_admin_emails(), fn($a) => strcasecmp($a, $to) !== 0));
    if ($bcc) { $hd[] = 'Bcc: ' . implode(', ', $bcc); }
    return (bool)@mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', chunk_split(base64_encode($body)),
        implode("\r\n", $hd), '-f' . $from);
}

function khelp_mail_admins(string $subject, string $body): void
{
    $a = khelp_admin_emails();
    if ($a) { khelp_mail($a[0], $subject, $body); }
}

function khelp_bank_text(): string
{
    $t = '';
    foreach (KHELP_BANK as $row) { $t .= '　' . $row[0] . '：' . $row[1] . "\n"; }
    return $t;
}

/** 振込の注文を受けたとき（カードは支払いが済んでから khelp_mail_paid で知らせる） */
function khelp_mail_order(array $o): void
{
    if ($o['method'] !== 'bank') { return; }
    $c = khelp_customer((int)$o['customer_id']);
    $hours = (int)$o['minutes'] / 60;
    $who = ($c['company'] !== '' ? $c['company'] . "\n" : '') . $c['name'] . ' 様';
    if ($o['method'] === 'bank') {
        khelp_mail($c['email'], '【ご注文受付】' . KHELP_SERVICE_NAME . '（' . $o['no'] . '）',
            "$who\n\nご注文ありがとうございます。\n下記の口座へお振込みください。ご入金を確認できましたら、時間をお使いいただけるようにしてメールでお知らせします。\n\n"
            . "ご注文番号：{$o['no']}\n内容：{$hours}時間（チケット{$o['tickets']}枚）\n金額：" . khelp_yen((int)$o['amount']) . "（税込）\n\n"
            . "■ お振込先\n" . khelp_bank_text() . "　※ 振込手数料はお客様のご負担でお願いいたします。\n　※ ご依頼人名の前にご注文番号をお書きください。\n\n"
            . "■ お客様専用のページ（残り時間の確認・保守のご依頼）\n" . khelp_my_url($c) . "\nこのURLを知っている人は誰でも開けます。社外の人に渡さないでください。");
    }
    khelp_mail_admins('【新しい注文・入金待ち】' . $o['no'] . '（銀行振込）',
        "ご注文番号：{$o['no']}\n会社：{$c['company']}\nお名前：{$c['name']}\nメール：{$c['email']}\n電話：{$c['phone']}\n"
        . "内容：{$hours}時間（{$o['tickets']}枚）" . khelp_yen((int)$o['amount']) . "（税込）\n\n■ 保守したいシステム\n{$o['system_note']}\n\n管理画面：" . khelp_url('admin.php'));
}

function khelp_mail_paid(array $o): void
{
    $c = khelp_customer((int)$o['customer_id']);
    [, , $left] = khelp_balance((int)$c['id']);
    $who = ($c['company'] !== '' ? $c['company'] . "\n" : '') . $c['name'] . ' 様';
    khelp_mail($c['email'], '【お支払い確認】' . KHELP_SERVICE_NAME . '（' . $o['no'] . '）',
        "$who\n\n" . ($o['method'] === 'bank' ? 'ご入金を確認しました。' : 'お支払いを確認しました。') . "ありがとうございます。\n\n"
        . "ご注文番号：{$o['no']}\n追加した時間：" . khelp_fmt_min((int)$o['minutes']) . "\n残り時間：" . khelp_fmt_min($left) . "\n\n"
        . "保守のご依頼は、お客様専用のページからどうぞ。残り時間と作業の記録もここで見られます。\n" . khelp_my_url($c)
        . "\nこのURLを知っている人は誰でも開けます。社外の人に渡さないでください。");
    if ($o['method'] !== 'bank') {
        khelp_mail_admins(($o['method'] === 'external' ? '【時間を追加・' . ($o['source'] ?? '') . ' ' . ($o['ext_ref'] ?? '') . '】' : '【新しい注文・カード支払い済み】') . $o['no'],
            "会社：{$c['company']}\nお名前：{$c['name']}\nメール：{$c['email']}\n電話：{$c['phone']}\n"
            . "内容：" . khelp_fmt_min((int)$o['minutes']) . "（{$o['tickets']}枚）" . khelp_yen((int)$o['amount']) . "（税込）\n残り時間：" . khelp_fmt_min($left)
            . "\n\n■ 保守したいシステム\n{$o['system_note']}\n\n管理画面：" . khelp_url('admin.php'));
    }
}

/* ------------------------------------------------------------------ Stripe */

function khelp_stripe_secret(): string
{
    if (KHELP_STRIPE_SECRET !== '') { return KHELP_STRIPE_SECRET; }
    static $kv = null;   // 別のシステムの設定は1回だけ読む（2回読むと定数の二重定義になる）
    if ($kv !== null) { return $kv; }
    $kv = '';
    if (KHELP_KV_CONFIG !== '' && is_file(KHELP_KV_CONFIG)) {
        return $kv = (static function (string $f): string {
            $KV_STRIPE = [];
            include $f;
            return is_array($KV_STRIPE) ? (string)($KV_STRIPE['secret'] ?? '') : '';
        })(KHELP_KV_CONFIG);
    }
    return '';
}

function khelp_card_ready(): bool { return KHELP_DEMO || khelp_stripe_secret() !== ''; }

function khelp_stripe(string $method, string $path, array $params = [], string $idem = ''): array
{
    $ch = curl_init(rtrim(KHELP_STRIPE_API, '/') . $path . ($method === 'GET' && $params ? '?' . http_build_query($params) : ''));
    $hd = ['Authorization: Bearer ' . khelp_stripe_secret()];
    if ($idem !== '') { $hd[] = 'Idempotency-Key: ' . $idem; }
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $hd, CURLOPT_CUSTOMREQUEST => $method]);
    if ($method === 'POST') { curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params)); }
    $res = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $j = json_decode((string)$res, true);
    if ($code !== 200 || !is_array($j)) {
        throw new RuntimeException('Stripe ' . $code . ' ' . (is_array($j) ? (string)($j['error']['message'] ?? '') : ''));
    }
    return $j;
}

/** Checkout を開く URL。見本では Stripe を通さず、支払い済みとして戻す。 */
function khelp_checkout_url(array $o): string
{
    $c = khelp_customer((int)$o['customer_id']);
    if (KHELP_DEMO) { return khelp_url('done.php?demo=' . $o['id'] . '&k=' . $c['ckey']); }
    $s = khelp_stripe('POST', '/checkout/sessions', [
        'mode' => 'payment',
        'customer_email' => $c['email'],
        'client_reference_id' => (string)$o['id'],
        'metadata' => ['order_id' => (string)$o['id'], 'order_no' => $o['no']],
        'line_items' => [[
            'quantity' => (int)$o['tickets'],
            'price_data' => ['currency' => 'jpy', 'unit_amount' => khelp_ticket_tax_in(),
                'product_data' => ['name' => KHELP_SERVICE_NAME . ' ' . KHELP_HOURS_PER_TICKET . '時間チケット']],
        ]],
        'success_url' => khelp_url('done.php?sid={CHECKOUT_SESSION_ID}'),
        'cancel_url' => khelp_url('order.php?cancel=' . $o['id'] . '&k=' . $c['ckey']),
    ], 'khelp-order-' . $o['id']);
    khelp_db()->prepare('UPDATE orders SET stripe_session = ? WHERE id = ?')->execute([(string)$s['id'], $o['id']]);
    return (string)$s['url'];
}

/** 決済の番号を Stripe に問い合わせ、注文に残した番号・支払い済み・金額・通貨が合えば入金済みにする。
 *  お客様が決済のあと戻ってきたとき（done.php）と、管理者が「Stripe に確かめる」を押したときに呼ぶ。 */
function khelp_confirm_checkout(string $sid): ?array
{
    if (!preg_match('/^cs_[A-Za-z0-9_]{10,200}$/', $sid)) { return null; }
    $s = khelp_stripe('GET', '/checkout/sessions/' . rawurlencode($sid));
    $o = khelp_order((int)($s['metadata']['order_id'] ?? 0));
    if (!$o || $o['method'] !== 'card') { return null; }
    if ((string)$o['stripe_session'] !== '' && !hash_equals((string)$o['stripe_session'], $sid)) {
        khelp_log('stripe', 'session_mismatch', $o['no'] . ' ' . $sid);
        return null;
    }
    if (($s['payment_status'] ?? '') !== 'paid') { return $o; }
    if ((int)($s['amount_total'] ?? -1) !== (int)$o['amount'] || strtolower((string)($s['currency'] ?? '')) !== 'jpy') {
        khelp_log('stripe', 'mismatch', $o['no'] . ' ' . $sid);
        return $o;
    }
    khelp_mark_paid((int)$o['id'], 'stripe', $sid);
    return khelp_order((int)$o['id']);
}

/* ------------------------------------------------------------------ 管理者 */

function khelp_is_admin(): bool { khelp_session(); return !empty($_SESSION['khelp_admin']); }
