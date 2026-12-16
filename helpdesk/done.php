<?php
declare(strict_types=1);
/** Stripe Checkout から戻ってきたところ。決済の番号を Stripe に問い合わせて入金済みにする。 */
require __DIR__ . '/inc/lib.php';
require __DIR__ . '/inc/ui.php';
khelp_session();

$o = null;
$failed = false;
if (KHELP_DEMO && isset($_GET['demo'])) {
    $c = khelp_customer_by_key((string)($_GET['k'] ?? ''));
    $x = khelp_order((int)$_GET['demo']);
    if ($c && $x && (int)$x['customer_id'] === (int)$c['id'] && $x['method'] === 'card') {
        khelp_mark_paid((int)$x['id'], 'demo');
        $o = khelp_order((int)$x['id']);
    }
} else {
    try {
        $o = khelp_confirm_checkout((string)($_GET['sid'] ?? ''));
    } catch (Throwable $e) {
        $failed = true;
        khelp_log('system', 'stripe_error', 'done ' . $e->getMessage());
    }
}

khelp_head('お支払い｜' . KHELP_SERVICE_NAME, '');
if ($o && $o['status'] === 'paid') {
    $c = khelp_customer((int)$o['customer_id']);
    [, , $left] = khelp_balance((int)$c['id']);
    echo '<h1>お支払いありがとうございます</h1><div class="msg">ご注文 ' . h($o['no']) . ' のお支払いを確認しました。'
       . h(khelp_fmt_min((int)$o['minutes'])) . 'を足して、残りは <b>' . h(khelp_fmt_min($left)) . '</b> です。</div>'
       . '<div class="card"><p>お客様専用のページから、保守のご依頼と残り時間の確認ができます。同じURLをメール（' . h($c['email']) . '）でもお送りしました。</p>'
       . '<p><a class="btn" href="' . h(khelp_my_url($c)) . '">お客様専用のページへ</a></p></div>';
} elseif ($o) {
    echo '<h1>お支払いの確認中です</h1><div class="warn">ご注文 ' . h($o['no']) . ' のお支払いをまだ確認できていません。'
       . '数分たってからこのページを開き直してください。変わらないときはお問い合わせください。</div>';
} else {
    echo '<h1>お支払いを確認できませんでした</h1><div class="err">' . ($failed ? '決済の確認に失敗しました。' : 'URL が正しくありません。')
       . 'カードのお支払いが済んでいる場合は、お手数ですがお問い合わせください。</div>';
}
khelp_foot();
