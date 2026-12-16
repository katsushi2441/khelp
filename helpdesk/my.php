<?php
declare(strict_types=1);
/**
 * お客様専用のページ。残り時間・作業の記録・依頼。
 * 入口は一人ずつの URL（my.php?k=40桁）。パスワードは持たない。
 * 見せるものは必ずそのお客様の id で絞って読む（全部読んでから画面で隠す作りにしない）。
 */
require __DIR__ . '/inc/lib.php';
require __DIR__ . '/inc/ui.php';
khelp_session();

$k = (string)($_GET['k'] ?? $_POST['k'] ?? '');
$c = $k !== '' ? khelp_customer_by_key($k) : null;

/* ---- URL を忘れた人：メールでもう一度送る（あるかないかは画面で分からないようにする） ---- */
if (!$c) {
    $sent = false; $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['act'] ?? '') === 'resend') {
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        if (!khelp_csrf_ok()) { $err = '画面を開き直して、もう一度お試しください。'; }
        elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) { $err = 'メールアドレスの形が正しくありません。'; }
        elseif (!khelp_rate('resend-ip:' . khelp_ip(), 10, 3600)) { $err = 'しばらく時間をおいてお試しください。'; }
        else {
            $st = khelp_db()->prepare('SELECT * FROM customers WHERE email = ?');
            $st->execute([$email]);
            $x = $st->fetch();
            if ($x && khelp_rate('resend:' . $email, 3, 3600)) {
                khelp_mail($email, '【お客様ページのURL】' . KHELP_SERVICE_NAME,
                    ($x['company'] !== '' ? $x['company'] . "\n" : '') . $x['name'] . " 様\n\nお客様専用のページのURLをお送りします。\n" . khelp_my_url($x)
                    . "\n\nこのURLを知っている人は誰でも開けます。社外の人に渡さないでください。\nお心当たりのない場合は、このメールを破棄してください。");
            }
            $sent = true;
        }
    }
    if ($k !== '') { http_response_code(404); }
    khelp_head('お客様ページ｜' . KHELP_SERVICE_NAME, '');
    echo '<h1>お客様ページ</h1>';
    if ($k !== '') { echo '<div class="err">この URL ではお客様ページを開けません。URL が途中で切れていないかお確かめください。</div>'; }
    echo '<div class="card"><h2>URL をメールでお送りします</h2>';
    if ($sent) {
        echo '<div class="msg">ご登録のメールアドレスであれば、お客様ページの URL をお送りしました。届かないときは、迷惑メールのフォルダもご覧ください。</div>';
    } else {
        if ($err !== '') { echo '<div class="err">' . h($err) . '</div>'; }
        echo '<p class="lead">チケットをお申し込みいただいたメールアドレスを入れてください。</p>'
           . '<form method="post"><input type="hidden" name="csrf" value="' . h(khelp_csrf()) . '"><input type="hidden" name="act" value="resend">'
           . '<label>メールアドレス</label><input type="email" name="email" required maxlength="200" autocomplete="email">'
           . '<p style="margin-top:14px"><button class="btn" type="submit">URL を送る</button></p></form>';
    }
    echo '<p style="margin-top:14px">まだお申し込みでない方は <a href="./#order">チケットのお申し込み</a> へ。</p></div>';
    khelp_foot();
    exit;
}

$cid = (int)$c['id'];
$msg = ''; $err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['act'] ?? '') === 'request') {
    $title = mb_substr(trim((string)($_POST['title'] ?? '')), 0, 120);
    $body = mb_substr(trim(str_replace(["\r\n", "\r"], "\n", (string)($_POST['body'] ?? ''))), 0, 5000);
    if (!khelp_csrf_ok()) { $err = '画面を開き直して、もう一度お送りください。'; }
    elseif ($title === '' || $body === '') { $err = '件名と内容を入れてください。'; }
    elseif (!khelp_rate('request:' . $cid, 20, 86400)) { $err = '今日はこれ以上ご依頼を受け付けられません。お問い合わせください。'; }
    else {
        $rid = khelp_add_request($c, $title, $body);
        [, , $left] = khelp_balance($cid);
        khelp_mail_admins('【保守のご依頼】#' . $rid . ' ' . $title,
            "会社：{$c['company']}\nお名前：{$c['name']}\nメール：{$c['email']}\n残り時間：" . khelp_fmt_min($left) . "\n\n■ 件名\n$title\n\n■ 内容\n$body\n\n管理画面：" . khelp_url('admin.php#r' . $rid));
        khelp_mail($c['email'], '【ご依頼を受け付けました】#' . $rid . ' ' . $title,
            ($c['company'] !== '' ? $c['company'] . "\n" : '') . $c['name'] . " 様\n\n保守のご依頼を受け付けました。\n\n■ 件名\n$title\n\n■ 内容\n$body\n\n"
            . "作業をしたら、そのたびに" . khelp_fmt_min(KHELP_UNIT_MIN) . "を消し込み、メールでお知らせします。\n残り時間：" . khelp_fmt_min($left) . "\n" . khelp_my_url($c));
        header('Location: my.php?k=' . $c['ckey'] . '&sent=' . $rid, true, 303);
        exit;
    }
}
if (isset($_GET['sent'])) { $msg = 'ご依頼を受け付けました（#' . (int)$_GET['sent'] . '）。確認のメールをお送りしました。'; }

[$bought, $used, $left, $pending] = khelp_balance($cid);
$db = khelp_db();
$st = $db->prepare('SELECT * FROM works WHERE customer_id = ? ORDER BY work_date DESC, id DESC'); $st->execute([$cid]); $works = $st->fetchAll();
$st = $db->prepare('SELECT * FROM requests WHERE customer_id = ? ORDER BY id DESC'); $st->execute([$cid]); $reqs = $st->fetchAll();
$st = $db->prepare("SELECT * FROM orders WHERE customer_id = ? AND (status = 'paid' OR (status = 'pending' AND method = 'bank')) ORDER BY id DESC"); $st->execute([$cid]); $orders = $st->fetchAll();
$byReq = [];
foreach ($works as $w) { if ($w['request_id'] !== null) { $byReq[(int)$w['request_id']] = ($byReq[(int)$w['request_id']] ?? 0) + (int)$w['minutes']; } }

khelp_head('お客様ページ｜' . KHELP_SERVICE_NAME, '');
$unit = khelp_fmt_min(KHELP_UNIT_MIN);
?>
<h1><?= h($c['company'] !== '' ? $c['company'] : $c['name'] . ' 様') ?> のページ</h1>
<p class="lead">このページの URL を知っている人は誰でも開けます。社外の人に渡さないでください。</p>
<?php if ($msg !== ''): ?><div class="msg"><?= h($msg) ?></div><?php endif; ?>
<?php if ($err !== ''): ?><div class="err"><?= h($err) ?></div><?php endif; ?>

<div class="card">
  <h2>残り時間</h2>
  <p class="big"><?= h(khelp_fmt_min($left)) ?></p>
  <div class="stat" style="margin-top:12px">
    <div><small>買った時間（入金済み）</small><b><?= h(khelp_fmt_min($bought)) ?></b></div>
    <div><small>使った時間</small><b><?= h(khelp_fmt_min($used)) ?></b></div>
    <?php if ($pending > 0): ?><div><small>入金待ち</small><b><?= h(khelp_fmt_min($pending)) ?></b></div><?php endif; ?>
  </div>
  <?php if ($pending > 0): ?><p class="lead" style="margin-top:10px">入金待ちの時間は、ご入金を確認してから残り時間に足します。</p><?php endif; ?>
  <?php if ($left < KHELP_UNIT_MIN): ?><div class="warn">残り時間が<?= h($unit) ?>に足りません。作業を始めるには、チケットの追加が必要です。</div><?php endif; ?>
  <p style="margin-top:12px"><a class="btn ghost" href="./#order">チケットを追加する</a></p>
  <p class="lead">1回の作業は<?= h($unit) ?>まで。作業のたびに<?= h($unit) ?>を消し込みます。</p>
</div>

<div class="card" id="request">
  <h2>保守を依頼する</h2>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= h(khelp_csrf()) ?>"><input type="hidden" name="k" value="<?= h($c['ckey']) ?>"><input type="hidden" name="act" value="request">
    <label>件名</label>
    <input type="text" name="title" maxlength="120" required placeholder="例）受注一覧に「納期」の列を足したい">
    <label>内容 <small>（どの画面で・何が起きているか・どうしたいか）</small></label>
    <textarea name="body" maxlength="5000" required></textarea>
    <p style="margin-top:14px"><button class="btn" type="submit">依頼を送る</button></p>
  </form>
</div>

<div class="card">
  <h2>ご依頼</h2>
  <?php if (!$reqs): ?><p class="lead">まだありません。</p><?php else: ?>
  <div class="tw"><table><tr><th>番号</th><th>件名</th><th>状態</th><th>使った時間</th><th>受付</th></tr>
  <?php foreach ($reqs as $r): ?><tr><td>#<?= (int)$r['id'] ?></td><td><?= h($r['title']) ?></td>
    <td><span class="badge <?= $r['status'] === 'done' ? 'done' : 'open' ?>"><?= $r['status'] === 'done' ? '完了' : ($r['status'] === 'cancelled' ? '取り下げ' : '対応中') ?></span></td>
    <td><?= h(khelp_fmt_min($byReq[(int)$r['id']] ?? 0)) ?></td><td><?= h(substr($r['created_at'], 0, 10)) ?></td></tr><?php endforeach; ?>
  </table></div><?php endif; ?>
</div>

<div class="card">
  <h2>作業の記録</h2>
  <?php if (!$works): ?><p class="lead">まだありません。</p><?php else: ?>
  <div class="tw"><table><tr><th>作業日</th><th>件名</th><th>時間</th></tr>
  <?php foreach ($works as $w): ?><tr><td><?= h($w['work_date']) ?></td><td><?= h($w['title']) ?><?= $w['request_id'] !== null ? ' <small>(#' . (int)$w['request_id'] . ')</small>' : '' ?><?= $w['note'] !== '' ? '<br><small>' . nl2br(h($w['note'])) . '</small>' : '' ?></td><td><?= h(khelp_fmt_min((int)$w['minutes'])) ?></td></tr><?php endforeach; ?>
  </table></div><?php endif; ?>
</div>

<div class="card">
  <h2>ご注文</h2>
  <?php if (!$orders): ?><p class="lead">まだありません。</p><?php else: ?>
  <div class="tw"><table><tr><th>番号</th><th>時間</th><th>金額（税込）</th><th>お支払い</th><th>状態</th></tr>
  <?php foreach ($orders as $o): ?><tr><td><?= h($o['no']) ?></td><td><?= h(khelp_fmt_min((int)$o['minutes'])) ?></td><td><?= khelp_yen((int)$o['amount']) ?></td>
    <td><?= ['bank' => '銀行振込', 'card' => 'カード', 'external' => '別のお申し込み'][$o['method']] ?? '' ?></td>
    <td><?php if ($o['status'] === 'paid'): ?><span class="badge paid">入金済み</span><?php else: ?><a href="order.php?o=<?= (int)$o['id'] ?>&amp;k=<?= h($c['ckey']) ?>"><span class="badge pending">入金待ち</span></a><?php endif; ?></td></tr><?php endforeach; ?>
  </table></div><?php endif; ?>
</div>
<?php khelp_foot();
