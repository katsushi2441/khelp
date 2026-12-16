<?php
declare(strict_types=1);
/**
 * 管理画面。入金の確認・作業の記録（1回ずつ決まった時間を消し込む）・依頼の完了。
 * 作業の記録と取消は管理者だけ。お客様が自分で消し込みを消せると台帳の意味がなくなる。
 */
require __DIR__ . '/inc/lib.php';
require __DIR__ . '/inc/ui.php';
khelp_session();

$self = 'admin.php';
$msg = ''; $err = '';
$act = (string)($_POST['act'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $act === 'login') {
    $pw = (string)($_POST['password'] ?? '');
    $hash = KHELP_ADMIN_HASH !== '' ? KHELP_ADMIN_HASH : (KHELP_DEMO ? password_hash('demo', PASSWORD_DEFAULT) : '');
    if (!khelp_csrf_ok()) { $err = '画面を開き直してください。'; }
    elseif (!khelp_rate('login-fail:' . khelp_ip(), 10, 3600)) { $err = 'しばらく時間をおいてください。'; }
    elseif ($hash !== '' && password_verify($pw, $hash)) {
        session_regenerate_id(true);
        $_SESSION['khelp_admin'] = 1;
        khelp_log('admin', 'login', khelp_ip());
        header('Location: ' . $self, true, 303); exit;
    } else { $err = 'パスワードが違います。'; }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $act === 'logout' && khelp_csrf_ok()) {
    $_SESSION = []; session_destroy();
    header('Location: ' . $self, true, 303); exit;
}

if (!khelp_is_admin()) {
    khelp_head('管理画面｜' . KHELP_SERVICE_NAME, '');
    echo '<h1>管理画面</h1><div class="card" style="max-width:420px">';
    if ($err !== '') { echo '<div class="err">' . h($err) . '</div>'; }
    if (KHELP_DEMO) { echo '<p class="lead">見本のパスワードは <b>demo</b> です。</p>'; }
    echo '<form method="post"><input type="hidden" name="csrf" value="' . h(khelp_csrf()) . '"><input type="hidden" name="act" value="login">'
       . '<label>パスワード</label><input type="password" name="password" required autocomplete="current-password">'
       . '<p style="margin-top:14px"><button class="btn" type="submit">ログイン</button></p></form></div>';
    khelp_foot();
    exit;
}

/* ---------------- 操作 ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!khelp_csrf_ok()) { $err = '画面を開き直して、もう一度お試しください。'; }
    else {
        $id = (int)($_POST['id'] ?? 0);
        switch ($act) {
            case 'work':
                $cid = (int)($_POST['customer_id'] ?? 0);
                $rid = (int)($_POST['request_id'] ?? 0);
                $c = khelp_customer($cid);
                if (!$c) { $err = 'お客様が見つかりません。'; break; }
                $note = mb_substr(trim(str_replace(["\r\n", "\r"], "\n", (string)($_POST['note'] ?? ''))), 0, 2000);
                $title = mb_substr(trim((string)($_POST['title'] ?? '')), 0, 120);
                [$ok, $res] = khelp_add_work($cid, $rid > 0 ? $rid : null, (string)($_POST['date'] ?? ''), $title, $note, 'admin');
                if (!$ok) { $err = (string)$res; break; }
                $who = ($c['company'] !== '' ? $c['company'] . "\n" : '') . $c['name'] . ' 様';
                $sent = khelp_mail($c['email'], '【作業のご報告】' . $title . '（残り ' . khelp_fmt_min($res['left']) . '）',
                    "$who\n\n作業をしましたので、ご報告します。\n\n作業日：" . (string)$_POST['date'] . "\n件名：$title\n"
                    . ($note !== '' ? "内容：\n$note\n" : '') . "\n消し込んだ時間：" . khelp_fmt_min(KHELP_UNIT_MIN) . "\n残り時間：" . khelp_fmt_min($res['left'])
                    . "\n\n作業の記録と残り時間は、お客様専用のページでいつでも見られます。\n" . khelp_my_url($c));
                if (!empty($_POST['done']) && $rid > 0) {
                    khelp_db()->prepare("UPDATE requests SET status = 'done', done_at = ? WHERE id = ? AND customer_id = ?")->execute([khelp_now(), $rid, $cid]);
                }
                $msg = ($c['company'] ?: $c['name']) . ' の作業「' . $title . '」で' . khelp_fmt_min(KHELP_UNIT_MIN) . 'を消し込みました。残りは ' . khelp_fmt_min($res['left']) . ' です。'
                    . ($sent ? 'お客様へ報告のメールを送りました。' : '');
                if (!$sent) { $err = '報告のメールを送れませんでした（消し込みは済んでいます）。メールの設定を確かめ、お客様へは別の方法でお知らせください。'; }
                break;
            case 'req_done': case 'req_cancel': case 'req_open':
                $to = ['req_done' => 'done', 'req_cancel' => 'cancelled', 'req_open' => 'open'][$act];
                khelp_db()->prepare('UPDATE requests SET status = ?, done_at = ? WHERE id = ?')->execute([$to, $to === 'open' ? '' : khelp_now(), $id]);
                khelp_log('admin', $act, '#' . $id);
                $msg = '依頼 #' . $id . ' を「' . ['done' => '完了', 'cancelled' => '取り下げ', 'open' => '対応中'][$to] . '」にしました。';
                break;
            case 'paid':
                $msg = khelp_mark_paid($id, 'admin') ? '入金を確認済みにして、お客様へお知らせしました。' : 'この注文はすでに処理されています。';
                break;
            case 'check_card':
            case 'cancel_order':
                // カードの注文は、取り消す前にも Stripe に支払いを確かめる（払ったあと戻らずに画面を閉じたお客様がいるため）
                $o = khelp_order($id);
                if ($o && $o['method'] === 'card' && $o['status'] === 'pending' && (string)$o['stripe_session'] !== '' && !KHELP_DEMO) {
                    try { $o = khelp_confirm_checkout((string)$o['stripe_session']) ?? $o; }
                    catch (Throwable $e) { $err = 'Stripe に確かめられませんでした。時間をおいてお試しください。'; khelp_log('system', 'stripe_error', 'admin ' . $e->getMessage()); break; }
                    if ($o['status'] === 'paid') { $msg = $o['no'] . ' は支払い済みでした。入金済みにして、お客様へお知らせしました。'; break; }
                }
                if ($act === 'check_card') { $msg = ($o['no'] ?? '') . ' はまだ支払われていません。'; break; }
                $msg = khelp_cancel_order($id, 'admin') ? '注文を取り消しました。' : 'この注文はすでに処理されています。';
                break;
            case 'rekey':
                // お客様専用の URL が社外に出たときなどに作り直す。古い URL はすぐ開けなくなり、新しい URL を登録のメールアドレスへ送る
                $c = khelp_customer($id);
                if (!$c) { $err = 'お客様が見つかりません。'; break; }
                khelp_db()->prepare('UPDATE customers SET ckey = ? WHERE id = ?')->execute([bin2hex(random_bytes(20)), $id]);
                $c = khelp_customer($id);
                khelp_log('admin', 'rekey', 'customer:' . $id);
                $ok = khelp_mail($c['email'], '【お客様ページのURLを変えました】' . KHELP_SERVICE_NAME,
                    (($c['company'] !== '' ? $c['company'] . "\n" : '') . $c['name'] . " 様\n\nお客様専用のページの URL を新しくしました。前の URL は開けなくなりました。\n\n"
                    . khelp_my_url($c) . "\n\nこのURLを知っている人は誰でも開けます。社外の人に渡さないでください。"));
                $msg = ($c['company'] ?: $c['name']) . ' のお客様ページの URL を作り直しました。' . ($ok ? '新しい URL をお客様へメールで送りました。' : '');
                if (!$ok) { $err = '新しい URL のメールを送れませんでした。お客様のページの URL を別の方法でお伝えください。'; }
                break;
            case 'work_del':
                $w = khelp_delete_work($id, 'admin');
                $msg = $w ? '作業「' . $w['title'] . '」の記録を取り消しました（' . khelp_fmt_min((int)$w['minutes']) . 'を戻しました）。お客様へのメールは送っていません。' : '記録が見つかりません。';
                break;
        }
    }
}

/* ---------------- 表示 ---------------- */
$db = khelp_db();
$customers = $db->query('SELECT * FROM customers ORDER BY id DESC')->fetchAll();
$cmap = [];
foreach ($customers as $c) { $cmap[(int)$c['id']] = $c; }
$cname = fn(int $id) => isset($cmap[$id]) ? ($cmap[$id]['company'] !== '' ? $cmap[$id]['company'] . '・' : '') . $cmap[$id]['name'] : '?';
$open = $db->query("SELECT * FROM requests WHERE status = 'open' ORDER BY id")->fetchAll();
$closed = $db->query("SELECT * FROM requests WHERE status <> 'open' ORDER BY id DESC LIMIT 30")->fetchAll();
$pendingBank = $db->query("SELECT * FROM orders WHERE status = 'pending' AND method = 'bank' ORDER BY id")->fetchAll();
$pendingCard = $db->query("SELECT * FROM orders WHERE status = 'pending' AND method = 'card' ORDER BY id DESC LIMIT 20")->fetchAll();
$works = $db->query('SELECT * FROM works ORDER BY id DESC LIMIT 50')->fetchAll();
$csrf = khelp_csrf();
$today = date('Y-m-d');
$unit = khelp_fmt_min(KHELP_UNIT_MIN);
$hid = fn(array $kv) => implode('', array_map(fn($k, $v) => '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">', array_keys($kv), $kv));
$btn = fn(string $act, int $id, string $label, string $cls = 'gray', string $confirm = '') =>
    '<form method="post" class="inline"' . ($confirm !== '' ? ' onsubmit="return confirm(' . h(json_encode($confirm, JSON_UNESCAPED_UNICODE)) . ')"' : '') . '>'
    . '<input type="hidden" name="csrf" value="' . h(khelp_csrf()) . '"><input type="hidden" name="act" value="' . h($act) . '"><input type="hidden" name="id" value="' . $id . '">'
    . '<button class="btn small ' . $cls . '" type="submit">' . h($label) . '</button></form> ';

khelp_head('管理画面｜' . KHELP_SERVICE_NAME, '');
?>
<div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap">
  <h1>管理画面</h1>
  <form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="act" value="logout"><button class="btn small gray">ログアウト</button></form>
</div>
<?php if ($msg !== ''): ?><div class="msg"><?= h($msg) ?></div><?php endif; ?>
<?php if ($err !== ''): ?><div class="err"><?= h($err) ?></div><?php endif; ?>

<div class="card">
  <h2>対応中のご依頼（<?= count($open) ?>件）</h2>
  <p class="lead">「<?= h($unit) ?>を消し込む」を押すと、作業を1回記録して<?= h($unit) ?>を減らし、お客様へ報告のメールを送ります。1回の作業は<?= h($unit) ?>までです。</p>
  <?php if (!$open): ?><p class="lead">ありません。</p><?php endif; ?>
  <?php foreach ($open as $r): $cid = (int)$r['customer_id']; [, , $left] = khelp_balance($cid); ?>
    <div class="feat" id="r<?= (int)$r['id'] ?>" style="margin:12px 0">
      <p style="margin:0"><b>#<?= (int)$r['id'] ?> <?= h($r['title']) ?></b>　<span class="badge"><?= h($cname($cid)) ?></span>
        <span class="badge <?= $left < KHELP_UNIT_MIN ? 'pending' : 'paid' ?>">残り <?= h(khelp_fmt_min($left)) ?></span>
        <small><?= h($r['created_at']) ?></small></p>
      <pre><?= h($r['body']) ?></pre>
      <form method="post">
        <?= $hid(['csrf' => $csrf, 'act' => 'work', 'customer_id' => $cid, 'request_id' => (int)$r['id']]) ?>
        <div class="grid" style="grid-template-columns:160px 1fr">
          <div><label>作業日</label><input type="date" name="date" value="<?= h($today) ?>" required></div>
          <div><label>件名 <small>（お客様に見えます）</small></label><input type="text" name="title" value="<?= h($r['title']) ?>" maxlength="120" required></div>
        </div>
        <label>やったこと <small>（お客様に見えます・任意）</small></label><textarea name="note" style="min-height:70px" maxlength="2000"></textarea>
        <label style="font-weight:400"><input type="checkbox" name="done" value="1"> この作業で依頼を完了にする</label>
        <p style="margin:8px 0 0"><button class="btn small" type="submit"<?= $left < KHELP_UNIT_MIN ? ' disabled' : '' ?> onclick="return confirm('<?= h($unit) ?>を消し込んで、お客様へ報告のメールを送ります。よろしいですか？')"><?= h($unit) ?>を消し込む</button></p>
      </form>
      <p style="margin:8px 0 0"><?= $btn('req_done', (int)$r['id'], '時間を使わずに完了にする') ?><?= $btn('req_cancel', (int)$r['id'], '取り下げ') ?>
        <a href="<?= h(khelp_my_url($cmap[$cid])) ?>" target="_blank" rel="noopener">お客様のページ</a></p>
    </div>
  <?php endforeach; ?>
</div>

<div class="card">
  <h2>入金待ち（銀行振込・<?= count($pendingBank) ?>件）</h2>
  <?php if (!$pendingBank): ?><p class="lead">ありません。</p><?php else: ?>
  <div class="tw"><table><tr><th>番号</th><th>お客様</th><th>時間</th><th>金額（税込）</th><th>受付</th><th></th></tr>
  <?php foreach ($pendingBank as $o): ?><tr><td><?= h($o['no']) ?></td><td><?= h($cname((int)$o['customer_id'])) ?><?= $o['system_note'] !== '' ? '<br><small>' . h(mb_strimwidth($o['system_note'], 0, 120, '…')) . '</small>' : '' ?></td><td><?= h(khelp_fmt_min((int)$o['minutes'])) ?></td>
    <td><?= khelp_yen((int)$o['amount']) ?></td><td><?= h(substr($o['created_at'], 0, 16)) ?></td>
    <td><?= $btn('paid', (int)$o['id'], '入金を確認した', '', $o['no'] . ' の入金を確認済みにして、お客様へお知らせします。') ?><?= $btn('cancel_order', (int)$o['id'], '取り消す', 'gray', $o['no'] . ' を取り消します。') ?></td></tr><?php endforeach; ?>
  </table></div><?php endif; ?>
  <?php if ($pendingCard): ?>
  <h3>カードの決済が終わっていない注文</h3>
  <p class="lead">決済の画面に進んだまま、まだ支払いを確かめられていない注文です。お客様が支払ったあと元の画面に戻らずに閉じると、ここに残ります。「Stripe に確かめる」で支払い済みなら入金済みになります（取り消すときも先に確かめます）。</p>
  <div class="tw"><table><tr><th>番号</th><th>お客様</th><th>金額（税込）</th><th>受付</th><th></th></tr>
  <?php foreach ($pendingCard as $o): ?><tr><td><?= h($o['no']) ?></td><td><?= h($cname((int)$o['customer_id'])) ?></td><td><?= khelp_yen((int)$o['amount']) ?></td>
    <td><?= h(substr($o['created_at'], 0, 16)) ?></td><td><?= $btn('check_card', (int)$o['id'], 'Stripe に確かめる', '') ?><?= $btn('cancel_order', (int)$o['id'], '取り消す', 'gray', $o['no'] . ' を取り消します（先に Stripe に支払いを確かめます）。') ?></td></tr><?php endforeach; ?>
  </table></div><?php endif; ?>
</div>

<div class="card">
  <h2>お客様（<?= count($customers) ?>件）</h2>
  <?php if (!$customers): ?><p class="lead">まだいません。</p><?php else: ?>
  <div class="tw"><table><tr><th>お客様</th><th>メール</th><th>残り</th><th>使った</th><th>入金待ち</th><th></th></tr>
  <?php foreach ($customers as $c): [$b, $u, $l, $p] = khelp_balance((int)$c['id']);
        $sn = $db->prepare("SELECT system_note FROM orders WHERE customer_id = ? AND system_note <> '' ORDER BY id DESC LIMIT 1"); $sn->execute([(int)$c['id']]); $sn = (string)$sn->fetchColumn(); ?>
    <tr><td><?= h($cname((int)$c['id'])) ?><?= $sn !== '' ? '<br><small>保守したいシステム：' . h(mb_strimwidth($sn, 0, 160, '…')) . '</small>' : '' ?></td><td><?= h($c['email']) ?></td><td><b><?= h(khelp_fmt_min($l)) ?></b></td><td><?= h(khelp_fmt_min($u)) ?></td>
      <td><?= $p > 0 ? h(khelp_fmt_min($p)) : '' ?></td><td><a href="<?= h(khelp_my_url($c)) ?>" target="_blank" rel="noopener">お客様のページ</a>
        <?= $btn('rekey', (int)$c['id'], 'URL を作り直す', 'gray', 'このお客様のページの URL を作り直します。前の URL は開けなくなり、新しい URL をお客様へメールで送ります。') ?></td></tr>
  <?php endforeach; ?></table></div>
  <h3>依頼の無い作業を記録する</h3>
  <p class="lead">電話やメールで受けた作業など。<?= h($unit) ?>を消し込み、お客様へ報告のメールを送ります。</p>
  <form method="post">
    <?= $hid(['csrf' => $csrf, 'act' => 'work']) ?>
    <div class="grid" style="grid-template-columns:1fr 160px">
      <div><label>お客様</label><select name="customer_id"><?php foreach ($customers as $c): [, , $l] = khelp_balance((int)$c['id']); ?><option value="<?= (int)$c['id'] ?>"<?= $l < KHELP_UNIT_MIN ? ' disabled' : '' ?>><?= h($cname((int)$c['id'])) ?>（残り <?= h(khelp_fmt_min($l)) ?>）</option><?php endforeach; ?></select></div>
      <div><label>作業日</label><input type="date" name="date" value="<?= h($today) ?>" required></div>
    </div>
    <label>件名 <small>（お客様に見えます）</small></label><input type="text" name="title" maxlength="120" required>
    <label>やったこと <small>（お客様に見えます・任意）</small></label><textarea name="note" style="min-height:70px" maxlength="2000"></textarea>
    <p style="margin:8px 0 0"><button class="btn small" type="submit" onclick="return confirm('<?= h($unit) ?>を消し込んで、お客様へ報告のメールを送ります。よろしいですか？')"><?= h($unit) ?>を消し込む</button></p>
  </form><?php endif; ?>
</div>

<div class="card">
  <h2>作業の記録（新しい50件）</h2>
  <?php if (!$works): ?><p class="lead">まだありません。</p><?php else: ?>
  <div class="tw"><table><tr><th>作業日</th><th>お客様</th><th>件名</th><th>時間</th><th></th></tr>
  <?php foreach ($works as $w): ?><tr><td><?= h($w['work_date']) ?></td><td><?= h($cname((int)$w['customer_id'])) ?></td>
    <td><?= h($w['title']) ?><?= $w['request_id'] !== null ? ' <small>(#' . (int)$w['request_id'] . ')</small>' : '' ?></td><td><?= h(khelp_fmt_min((int)$w['minutes'])) ?></td>
    <td><?= $btn('work_del', (int)$w['id'], '取り消す', 'gray', '「' . $w['title'] . '」の記録を取り消して、時間を戻します。') ?></td></tr><?php endforeach; ?>
  </table></div><?php endif; ?>
</div>

<div class="card">
  <h2>済んだご依頼（新しい30件）</h2>
  <?php if (!$closed): ?><p class="lead">まだありません。</p><?php else: ?>
  <div class="tw"><table><tr><th>番号</th><th>お客様</th><th>件名</th><th>状態</th><th></th></tr>
  <?php foreach ($closed as $r): ?><tr><td>#<?= (int)$r['id'] ?></td><td><?= h($cname((int)$r['customer_id'])) ?></td><td><?= h($r['title']) ?></td>
    <td><span class="badge <?= $r['status'] === 'done' ? 'done' : '' ?>"><?= $r['status'] === 'done' ? '完了' : '取り下げ' ?></span></td>
    <td><?= $btn('req_open', (int)$r['id'], '対応中に戻す') ?></td></tr><?php endforeach; ?>
  </table></div><?php endif; ?>
</div>
<?php khelp_foot();
