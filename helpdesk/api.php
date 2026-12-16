<?php
declare(strict_types=1);
/**
 * ほかの販売の窓口とつなぐ入口。合言葉（KHELP_API_TOKEN）が必要。空なら閉じている。
 *
 *   POST api.php  Authorization: Bearer <合言葉>（届かないサーバーでは X-Khelp-Token: <合言葉>）  Content-Type: application/json
 *   {"action":"grant","email":"…","company":"…","name":"…","phone":"…","hours":10,"amount":110000,"source":"vibe","ref":"vibe-…","note":"…"}
 *     → 時間を足す（お支払いはその窓口で済んでいる前提）。同じ ref は二度足さない。
 *     hours は 1〜1000。company・name・phone を空で送ると、登録済みの値をそのまま残す。
 *     足した注文は入金済みとして入り、管理画面からは取り消せない（試すときは本番に送らない）。
 *   {"action":"balance","email":"…"}
 *     → 残り時間（分）とお客様ページの URL。お客様がいなければ found:false
 */
require __DIR__ . '/inc/lib.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function out(int $code, array $body): never
{
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { out(405, ['ok' => false, 'error' => 'POST だけ']); }
$auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
$tok = preg_match('/^Bearer\s+(\S+)$/', $auth, $m) ? $m[1] : '';
// FastCGI のサーバー（heteml など）では Authorization が PHP に届かないことがあるので、独自のヘッダーでも受ける
if ($tok === '') { $tok = trim((string)($_SERVER['HTTP_X_KHELP_TOKEN'] ?? '')); }
if (KHELP_API_TOKEN === '' || $tok === '' || !hash_equals((string)KHELP_API_TOKEN, $tok)) {
    if (!khelp_rate('api-fail:' . khelp_ip(), 20, 3600)) { out(429, ['ok' => false, 'error' => 'しばらく待ってください']); }
    out(403, ['ok' => false, 'error' => '合言葉が違います']);
}
$in = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($in)) { out(400, ['ok' => false, 'error' => 'JSON を送ってください']); }
$s = fn($k) => trim((string)($in[$k] ?? ''));

switch ($s('action')) {
    case 'grant':
        [$ok, $res] = khelp_grant($s('email'), $s('company'), $s('name'), $s('phone'), (int)($in['hours'] ?? 0),
            (int)($in['amount'] ?? 0), $s('source'), $s('ref'), $s('note'));
        if (!$ok) { out(400, ['ok' => false, 'error' => $res]); }
        $o = $res['order'];
        [, , $left] = khelp_balance((int)$o['customer_id']);
        out(200, ['ok' => true, 'duplicate' => $res['duplicate'], 'order_no' => $o['no'], 'added_min' => (int)$o['minutes'], 'left_min' => $left]);
    case 'balance':
        $st = khelp_db()->prepare('SELECT * FROM customers WHERE email = ?');
        $st->execute([strtolower($s('email'))]);
        $c = $st->fetch();
        if (!$c) { out(200, ['ok' => true, 'found' => false]); }
        [$b, $u, $l, $p] = khelp_balance((int)$c['id']);
        out(200, ['ok' => true, 'found' => true, 'bought_min' => $b, 'used_min' => $u, 'left_min' => $l, 'pending_min' => $p, 'my_url' => khelp_my_url($c)]);
    default:
        out(400, ['ok' => false, 'error' => 'action は grant か balance']);
}
