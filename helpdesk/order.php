<?php
declare(strict_types=1);
/** 申し込みを受けて注文を作る（カードは Stripe へ、振込は振込先を出す）。注文の確認画面も兼ねる。 */
require __DIR__ . '/inc/lib.php';
require __DIR__ . '/inc/ui.php';
khelp_session();

function back_with(string $err): never
{
    $_SESSION['order_err'] = $err;
    $_SESSION['order_old'] = array_intersect_key($_POST, array_flip(['company', 'name', 'email', 'phone', 'system_note', 'tickets', 'method']));
    header('Location: ./#order', true, 303);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!khelp_csrf_ok()) { back_with('画面を開き直して、もう一度お申し込みください。'); }
    if (trim((string)($_POST['website'] ?? '')) !== '') { back_with('送信できませんでした。'); }
    $p = fn($k, $n) => mb_substr(trim(str_replace(["\r\n", "\r"], "\n", (string)($_POST[$k] ?? ''))), 0, $n);
    $company = $p('company', 100); $name = $p('name', 60); $email = strtolower($p('email', 200));
    $phone = $p('phone', 30); $note = $p('system_note', 3000);
    $tickets = (int)($_POST['tickets'] ?? 0); $method = (string)($_POST['method'] ?? '');
    if ($name === '') { back_with('お名前を入れてください。'); }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { back_with('メールアドレスの形が正しくありません。'); }
    if (mb_strlen($note) < 10) { back_with('保守したいシステムのことを、もう少し詳しく書いてください。'); }
    if ($tickets < 1 || $tickets > KHELP_MAX_TICKETS) { back_with('枚数を選んでください。'); }
    if (!($method === 'card' && khelp_card_ready()) && !($method === 'bank' && KHELP_BANK)) { back_with('お支払い方法を選んでください。'); }
    if (!khelp_rate('order:' . khelp_ip(), 10, 86400)) { back_with('今日はこれ以上お申し込みを受け付けられません。お問い合わせください。'); }

    $c = khelp_upsert_customer($email, $company, $name, $phone);
    $o = khelp_create_order($c, $tickets, $method, $note);
    khelp_mail_order($o);
    if ($method === 'card') {
        try {
            header('Location: ' . khelp_checkout_url($o), true, 303);
            exit;
        } catch (Throwable $e) {
            khelp_log('system', 'stripe_error', $o['no'] . ' ' . $e->getMessage());
            khelp_cancel_order((int)$o['id'], 'system');
            back_with('カード決済の画面を開けませんでした。時間をおいてお試しいただくか、銀行振込をお選びください。');
        }
    }
    header('Location: order.php?o=' . $o['id'] . '&k=' . $c['ckey'], true, 303);
    exit;
}

/* ---- 注文の確認（お客様専用のキーが必要） ---- */
$c = khelp_customer_by_key((string)($_GET['k'] ?? ''));
$oid = (int)($_GET['o'] ?? $_GET['cancel'] ?? 0);
$o = $oid ? khelp_order($oid) : null;
if (!$c || !$o || (int)$o['customer_id'] !== (int)$c['id']) {
    http_response_code(404);
    khelp_head('ご注文が見つかりません', '');
    echo '<div class="card"><h2>ご注文が見つかりません</h2><p>URL をお確かめください。<a href="./">トップへ</a></p></div>';
    khelp_foot();
    exit;
}
$cancelled = false;
if (isset($_GET['cancel']) && $o['method'] === 'card' && $o['status'] === 'pending') {
    $cancelled = khelp_cancel_order((int)$o['id'], 'customer:' . $c['id']);
    $o = khelp_order((int)$o['id']);
}

khelp_head('ご注文 ' . $o['no'] . '｜' . KHELP_SERVICE_NAME, '');
?>
<h1>ご注文 <?= h($o['no']) ?></h1>
<?php if ($cancelled): ?>
  <div class="warn">カードのお支払いを中断しました。このご注文は取り消しました。もう一度お申し込みいただけます。</div>
  <p><a class="btn" href="./#order">申し込みに戻る</a></p>
<?php elseif ($o['status'] === 'paid'): ?>
  <div class="msg">お支払いを確認しました。お客様専用のページから保守のご依頼ができます。</div>
  <p><a class="btn" href="<?= h(khelp_my_url($c)) ?>">お客様専用のページへ</a></p>
<?php elseif ($o['status'] === 'pending' && $o['method'] === 'bank'): ?>
  <div class="msg">ご注文を受け付けました。同じ内容をメール（<?= h($c['email']) ?>）でもお送りしました。</div>
  <div class="card">
    <h2>お振込先</h2>
    <div class="tw"><table>
      <?php foreach (KHELP_BANK as $row): ?><tr><th><?= h($row[0]) ?></th><td><?= h($row[1]) ?></td></tr><?php endforeach; ?>
      <tr><th>金額</th><td><b><?= khelp_yen((int)$o['amount']) ?></b>（税込）</td></tr>
      <tr><th>ご依頼人名</th><td>ご注文番号「<?= h($o['no']) ?>」のあとに会社名かお名前</td></tr>
    </table></div>
    <p class="lead" style="margin-top:10px">振込手数料はお客様のご負担でお願いいたします。ご入金を確認できましたら、時間をお使いいただけるようにしてメールでお知らせします。</p>
  </div>
  <p><a class="btn ghost" href="<?= h(khelp_my_url($c)) ?>">お客様専用のページへ</a></p>
<?php else: ?>
  <div class="card"><p>このご注文は<?= $o['status'] === 'cancelled' ? '取り消されています' : 'お支払いの確認待ちです' ?>。</p>
  <p><a class="btn ghost" href="<?= h(khelp_my_url($c)) ?>">お客様専用のページへ</a></p></div>
<?php endif;
khelp_foot();
