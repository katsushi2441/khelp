<?php
declare(strict_types=1);
/** サービスの紹介と、チケットの申し込み。 */
require __DIR__ . '/inc/lib.php';
require __DIR__ . '/inc/ui.php';
khelp_session();

$hours = KHELP_HOURS_PER_TICKET;
$priceEx = KHELP_TICKET_PRICE;
$priceIn = khelp_ticket_tax_in();
$hourEx = intdiv($priceEx, max(1, $hours));
$unitH = khelp_fmt_min(KHELP_UNIT_MIN);
$langs = KHELP_LANGS;
$name = KHELP_SERVICE_NAME;
$canon = khelp_url();

$title = $name . '｜1時間' . number_format($hourEx) . '円（税別）の時間チケット制・他社開発のWebシステムも保守';
$desc = $name . 'は、年間の保守契約の代わりに、使う時間だけを買う保守です。' . $hours . '時間チケット 税別' . number_format($priceEx)
      . '円（税込' . number_format($priceIn) . '円）。ソースコードがあれば、他社が開発したWebアプリケーションも、カスタマイズ・不具合の修正をお受けします。'
      . '対応言語は ' . implode('・', $langs) . '。残り時間はお客様専用のページでいつでも見られます。';

$faq = [
    ['他社が開発したシステムでも頼めますか？', 'はい。ソースコードがあれば、当社の製品でも、OSS でも、他社が開発したシステムでもお受けします。ソースコードが無いシステムはお受けできません。'],
    ['どんなシステムが対象ですか？', 'Web アプリケーションです。言語は ' . implode('・', $langs) . ' に対応します。'],
    ['どんな作業を頼めますか？', 'カスタマイズ（機能の追加・変更）と、不具合の修正です。'],
    ['時間はどう減りますか？', '1回の作業は' . $unitH . 'までで、1回ごとに' . $unitH . 'を消し込みます。' . $unitH . 'より短く終わった作業も' . $unitH . 'として数えます。'],
    ['1回で終わらない作業はどうなりますか？', '回を分けて進めます。1回ごとに' . $unitH . 'を消し込みます。'],
    ['残り時間はどこで分かりますか？', 'ご購入のあとにお送りする、お客様専用のページでいつでも見られます。作業の記録（日付と件名）も同じページに出ます。'],
    ['支払い方法は？', 'クレジットカードと銀行振込です。銀行振込は、ご入金を確認してから時間をお使いいただけます。'],
    ['時間が足りなくなったら？', 'チケットを追加でお買い求めください。同じメールアドレスでお申し込みいただくと、残り時間に足されます。'],
];

$ld = [
    '@context' => 'https://schema.org',
    '@graph' => [
        ['@type' => 'Service', 'name' => $name, 'description' => $desc, 'url' => $canon,
         'provider' => ['@type' => 'Organization', 'name' => KHELP_OPERATOR],
         'serviceType' => 'Webアプリケーションの保守（カスタマイズ・不具合の修正）',
         'areaServed' => 'JP',
         'offers' => ['@type' => 'Offer', 'name' => $hours . '時間チケット', 'price' => $priceIn, 'priceCurrency' => 'JPY', 'url' => $canon,
                      'availability' => 'https://schema.org/InStock']],
        ['@type' => 'FAQPage', 'mainEntity' => array_map(fn($q) => ['@type' => 'Question', 'name' => $q[0],
            'acceptedAnswer' => ['@type' => 'Answer', 'text' => $q[1]]], $faq)],
    ],
];

if (KHELP_DEMO) {
    // デモは仕組み（Kurage Help）そのものを紹介する題名・説明にする
    $title = 'Kurage Help デモ｜保守を時間チケットで売り、使った時間を消し込む仕組み';
    $desc = 'Kurage Help は、年間の保守契約の代わりに時間チケットで保守を売り、作業のたびに管理者が時間を消し込む仕組みです。'
          . 'お客様は専用のページで残り時間と作業の記録を見られます。カード（Stripe）と銀行振込に対応。PHP と SQLite で、自社のサーバーに置けます。このデモでは申し込み・お客様ページ・管理画面を試せます。';
    $ld = ['@context' => 'https://schema.org', '@type' => 'SoftwareApplication', 'name' => 'Kurage Help',
           'applicationCategory' => 'BusinessApplication', 'operatingSystem' => 'PHP が動くサーバー',
           'description' => $desc, 'url' => $canon, 'inLanguage' => 'ja',
           'publisher' => ['@type' => 'Organization', 'name' => '株式会社エクスブリッジ', 'url' => 'https://exbridge.jp/']];
}
khelp_head($title, $desc, $canon, false, json_encode($ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
$err = (string)($_SESSION['order_err'] ?? ''); unset($_SESSION['order_err']);
$old = (array)($_SESSION['order_old'] ?? []); unset($_SESSION['order_old']);
$o = fn($k, $d = '') => h($old[$k] ?? $d);
?>
<div class="hero">
  <div class="txt">
    <h1><?= h($name) ?></h1>
    <p class="lead" style="font-size:18px;color:var(--ink)"><b>年間の保守契約の代わりに、使う時間だけを買う保守です。</b><br>
      ソースコードがあれば、<b>他社が開発したシステムでも</b>お受けします。</p>
    <p class="price"><?= number_format($priceEx) ?>円<small>税別（税込<?= number_format($priceIn) ?>円）／<?= $hours ?>時間チケット</small></p>
    <p class="lead">1時間あたり <?= number_format($hourEx) ?>円（税別）。1回の作業は<?= h($unitH) ?>まで、使った回数だけ減ります。</p>
    <p style="margin-top:14px"><a class="btn" href="#order">チケットを申し込む</a>
      <a class="btn ghost" href="my.php" style="margin-left:6px">お客様ページ</a></p>
  </div>
  <?php if (KHELP_LOGO !== ''): ?><img class="mascot" src="<?= h(KHELP_LOGO) ?>" alt=""><?php endif; ?>
</div>
<?= khelp_share($canon, $name . '｜年間の保守契約の代わりに、使う時間だけを買う保守。' . $hours . '時間チケット 税別' . number_format($priceEx) . '円') ?>

<div class="card">
  <h2>お受けするもの</h2>
  <div class="grid">
    <div class="feat"><b>Web アプリケーション</b>社内の業務システム、受発注・予約・会員管理のサイトなど、ブラウザで使うシステム。</div>
    <div class="feat"><b>誰が作ったものでも</b>当社の製品、OSS、他社が開発したシステム。<b>ソースコードがあること</b>が条件です。</div>
    <div class="feat"><b>カスタマイズと不具合の修正</b>機能の追加・変更と、動かない・おかしいところの修正。</div>
  </div>
  <h3>対応する言語</h3>
  <div class="tags"><?php foreach ($langs as $l): ?><span><?= h($l) ?></span><?php endforeach; ?></div>
</div>

<div class="card">
  <h2>使い方</h2>
  <ol class="steps">
    <li><b>チケットを買う</b> — <?= $hours ?>時間チケットを、カードか銀行振込で。保守したいシステムのことも書いてください。</li>
    <li><b>お客様専用のページが届く</b> — 残り時間の確認と、保守のご依頼はここから。</li>
    <li><b>依頼する</b> — 直したいこと・足したいことを書いて送ります。</li>
    <li><b>作業のたびに<?= h($unitH) ?>ずつ減る</b> — 1回の作業は<?= h($unitH) ?>まで。作業のたびに、日付と件名、残り時間をメールでお知らせします。</li>
    <li><b>足りなくなったら追加</b> — 同じメールアドレスで申し込むと、残り時間に足されます。</li>
  </ol>
</div>

<div class="card">
  <h2>よくある質問</h2>
  <dl class="faq"><?php foreach ($faq as $q): ?><dt><?= h($q[0]) ?></dt><dd><?= h($q[1]) ?></dd><?php endforeach; ?></dl>
</div>

<div class="card" id="order">
  <h2>チケットを申し込む</h2>
  <?php if ($err !== ''): ?><div class="err"><?= h($err) ?></div><?php endif; ?>
  <form method="post" action="order.php">
    <input type="hidden" name="csrf" value="<?= h(khelp_csrf()) ?>">
    <div style="position:absolute;left:-9999px" aria-hidden="true"><input type="text" name="website" tabindex="-1" autocomplete="off"></div>
    <label>会社名 <small>（個人の方は空欄で）</small></label>
    <input type="text" name="company" maxlength="100" value="<?= $o('company') ?>" autocomplete="organization">
    <label>お名前</label>
    <input type="text" name="name" maxlength="60" required value="<?= $o('name') ?>" autocomplete="name">
    <label>メールアドレス <small>（お客様専用のページのURLをお送りします）</small></label>
    <input type="email" name="email" maxlength="200" required value="<?= $o('email') ?>" autocomplete="email">
    <label>電話番号 <small>（任意）</small></label>
    <input type="tel" name="phone" maxlength="30" value="<?= $o('phone') ?>" autocomplete="tel">
    <label>保守したいシステム <small>（何のシステムか・言語・誰が作ったか・ソースコードの置き場所など）</small></label>
    <textarea name="system_note" maxlength="3000" required placeholder="例）受発注の社内システム。PHP 8 と MySQL。5年前に他社が開発。ソースは自社の GitHub にあります。"><?= $o('system_note') ?></textarea>
    <label>枚数</label>
    <select name="tickets"><?php for ($i = 1; $i <= KHELP_MAX_TICKETS; $i++): ?>
      <option value="<?= $i ?>"<?= (int)($old['tickets'] ?? 1) === $i ? ' selected' : '' ?>><?= $i ?>枚（<?= $i * $hours ?>時間）税込<?= number_format($i * $priceIn) ?>円</option><?php endfor; ?></select>
    <label>お支払い方法</label>
    <div class="radio">
      <?php if (khelp_card_ready()): ?><label><input type="radio" name="method" value="card"<?= ($old['method'] ?? 'card') === 'card' ? ' checked' : '' ?>> クレジットカード</label><?php endif; ?>
      <?php if (KHELP_BANK): ?><label><input type="radio" name="method" value="bank"<?= ($old['method'] ?? (khelp_card_ready() ? '' : 'bank')) === 'bank' ? ' checked' : '' ?>> 銀行振込</label><?php endif; ?>
    </div>
    <?php if (KHELP_LEGAL_URL !== ''): ?><p class="lead" style="margin-top:10px">お申し込みの前に<a href="<?= h(KHELP_LEGAL_URL) ?>" target="_blank" rel="noopener">特定商取引法に基づく表記</a>をご確認ください。</p><?php endif; ?>
    <p style="margin-top:16px"><button class="btn" type="submit">申し込む</button></p>
  </form>
</div>
<?php khelp_foot();
