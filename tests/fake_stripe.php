<?php
// 試験用の偽の Stripe。php -S で動かす。セッションは /tmp ではなく tests/.fake_stripe/ に置く。
$dir = __DIR__ . '/.fake_stripe'; @mkdir($dir);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $path === '/v1/checkout/sessions') {
    parse_str(file_get_contents('php://input'), $p);
    $id = 'cs_test_' . bin2hex(random_bytes(8));
    $amt = (int)$p['line_items'][0]['price_data']['unit_amount'] * (int)$p['line_items'][0]['quantity'];
    $s = ['id' => $id, 'url' => 'https://fake.stripe/' . $id, 'metadata' => $p['metadata'], 'amount_total' => $amt,
          'currency' => 'jpy', 'payment_status' => 'unpaid', 'success_url' => $p['success_url']];
    file_put_contents("$dir/$id.json", json_encode($s));
    echo json_encode($s); exit;
}
if (preg_match('#^/v1/checkout/sessions/(cs_[A-Za-z0-9_]+)$#', $path, $m)) {
    $f = "$dir/{$m[1]}.json";
    if (!is_file($f)) { http_response_code(404); echo '{"error":{"message":"no"}}'; exit; }
    echo file_get_contents($f); exit;
}
// 試験から「支払った」ことにする: /pay/<id>?amount=…
if (preg_match('#^/pay/(cs_[A-Za-z0-9_]+)$#', $path, $m)) {
    $f = "$dir/{$m[1]}.json"; $s = json_decode(file_get_contents($f), true);
    $s['payment_status'] = 'paid';
    if (isset($_GET['amount'])) { $s['amount_total'] = (int)$_GET['amount']; }
    file_put_contents($f, json_encode($s)); echo '{"ok":true}'; exit;
}
http_response_code(404); echo '{"error":{"message":"not found"}}';
