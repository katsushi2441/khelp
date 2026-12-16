<?php
declare(strict_types=1);
/** 画面の共通部分。明るい配色だけ（暗い配色は持たない）。 */

function khelp_head(string $title, string $desc, string $canonical = '', bool $noindex = true, string $jsonld = ''): void
{
    $og = KHELP_OG_IMAGE !== '' ? '<meta property="og:image" content="' . h(KHELP_OG_IMAGE) . '"><meta name="twitter:card" content="summary_large_image">' : '';
    $can = $canonical !== '' ? '<link rel="canonical" href="' . h($canonical) . '"><meta property="og:url" content="' . h($canonical) . '">' : '';
    echo '<!doctype html><html lang="ja"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<meta name="referrer" content="no-referrer">'
       . '<title>' . h($title) . '</title><meta name="description" content="' . h($desc) . '">'
       . '<meta name="robots" content="' . ($noindex ? 'noindex,nofollow' : 'index,follow,max-image-preview:large') . '">'
       . $can . '<meta property="og:type" content="website"><meta property="og:title" content="' . h($title) . '">'
       . '<meta property="og:description" content="' . h($desc) . '">' . $og
       . ($jsonld !== '' ? '<script type="application/ld+json">' . $jsonld . '</script>' : '')
       . '<style>' . khelp_css() . '</style>' . ($noindex ? '' : KHELP_EXTRA_HEAD) . '</head><body>';  // 計測のタグは検索に出すページだけ（お客様の URL を外へ送らない）
    echo '<header class="site"><div class="wrap">';
    echo '<a class="brand" href="' . h(KHELP_BASE . '/') . '">'
       . (KHELP_LOGO !== '' ? '<img src="' . h(KHELP_LOGO) . '" alt="">' : '')
       . '<span><b>' . h(KHELP_SERVICE_NAME) . '</b>' . (KHELP_OPERATOR !== '' ? '<small>' . h(KHELP_OPERATOR) . '</small>' : '') . '</span></a>';
    echo '<nav>';
    foreach (KHELP_NAV as $n) { echo '<a href="' . h($n[1]) . '">' . h($n[0]) . '</a>'; }
    echo '</nav></div></header>';
    if (KHELP_DEMO) {
        echo '<div class="demo-bar"><div class="wrap">これはデモです（データは見る人ごとの見本で、2日で消えます。メールは送らずに画面の下に出します）。'
           . '<a href="' . h(KHELP_BASE . '/my.php?k=' . str_repeat('a1', 20)) . '">見本のお客様のページ</a>'
           . '<a href="' . h(KHELP_BASE . '/admin.php') . '">管理画面（パスワード demo）</a>'
           . (KHELP_DEMO_GET_URL !== '' ? '<a href="' . h(KHELP_DEMO_GET_URL) . '">この仕組みを入手する</a>' : '') . '</div></div>';
    }
    echo '<main class="wrap">';
}

function khelp_foot(): void
{
    $links = [];
    if (KHELP_LEGAL_URL !== '') { $links[] = '<a href="' . h(KHELP_LEGAL_URL) . '">特定商取引法に基づく表記</a>'; }
    if (KHELP_TERMS_URL !== '') { $links[] = '<a href="' . h(KHELP_TERMS_URL) . '">利用規約</a>'; }
    $links[] = '<a href="' . h(KHELP_BASE . '/my.php') . '">お客様ページ</a>';
    echo '</main><footer class="site"><div class="wrap">';
    if (KHELP_DEMO) {
        $mails = khelp_demo_mails();
        if ($mails) {
            echo '<div class="demo-mail"><b>見本のため、送らずにここへ出したメール</b>';
            foreach ($mails as $m) { echo '<pre>宛先: ' . h($m['to']) . "\n件名: " . h($m['subject']) . "\n\n" . h($m['body']) . '</pre>'; }
            echo '</div>';
        }
    }
    echo KHELP_FOOTER_HTML;
    echo '<p class="links">' . implode(' · ', $links) . '</p>';
    echo '</div></footer></body></html>';
}

/** 共有・コピーのボタン（見出しの直下に置く） */
function khelp_share(string $url, string $text): string
{
    $u = rawurlencode($url); $t = rawurlencode($text);
    return '<div class="share">'
        . '<a href="https://x.com/intent/post?text=' . $t . '&url=' . $u . '" target="_blank" rel="noopener">X でシェア</a>'
        . '<a href="https://www.facebook.com/sharer/sharer.php?u=' . $u . '" target="_blank" rel="noopener">Facebook</a>'
        . '<a href="https://social-plugins.line.me/lineit/share?url=' . $u . '" target="_blank" rel="noopener">LINE</a>'
        . '<button type="button" onclick="navigator.clipboard.writeText(' . h(json_encode($text . "\n" . $url, JSON_UNESCAPED_UNICODE)) . ');this.textContent=\'コピーしました\'">紹介文とURLをコピー</button>'
        . '</div>';
}

function khelp_css(): string
{
    return <<<CSS
:root{--a:#12a99f;--a-dark:#0a726b;--ink:#1f2d38;--sub:#5d6b7a;--line:#d6e2e6;--bg:#f4f9f9;--warn:#b54708;--warnbg:#fff6e5}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--ink);font:16px/1.8 "Hiragino Sans","Noto Sans JP","Yu Gothic",sans-serif;-webkit-text-size-adjust:100%}
a{color:var(--a-dark)}
.wrap{max-width:980px;margin:0 auto;padding:0 16px}
header.site{background:#fff;border-bottom:1px solid var(--line)}
header.site .wrap{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:10px 16px}
.brand{display:flex;align-items:center;gap:10px;text-decoration:none;color:var(--ink);min-width:0}
.brand img{width:42px;height:42px;border-radius:50%;object-fit:cover;flex:none}
.brand b{display:block;font-size:17px;line-height:1.3}
.brand small{display:block;font-size:12px;color:var(--sub);line-height:1.3}
header nav{display:flex;gap:8px;flex-wrap:wrap}
header nav a{font-size:13px;padding:5px 12px;border:1px solid var(--line);border-radius:999px;text-decoration:none;background:#fff}
main{padding:22px 16px 40px}
h1{font-size:clamp(24px,5vw,34px);line-height:1.4;margin:10px 0 6px}
h2{font-size:21px;line-height:1.5;margin:0 0 10px}
h3{font-size:17px;margin:18px 0 6px}
.lead{color:var(--sub);margin:0 0 6px}
.card{background:#fff;border:1px solid var(--line);border-radius:18px;padding:22px;margin:18px 0;box-shadow:0 10px 30px rgba(20,60,70,.05);overflow-wrap:anywhere}
.hero{background:linear-gradient(135deg,#e5f7f5,#fff);border:1px solid var(--line);border-radius:22px;padding:26px 22px;margin-top:8px;display:flex;gap:20px;align-items:center}
.hero .txt{flex:1;min-width:0}
.hero img.mascot{width:150px;height:auto;flex:none}
@media(max-width:640px){.hero{flex-direction:column;align-items:flex-start}.hero img.mascot{width:110px;align-self:center}}
.price{font-size:30px;font-weight:800;color:var(--a-dark);line-height:1.3}
.price small{font-size:14px;color:var(--sub);font-weight:500;margin-left:6px}
.btn{display:inline-block;background:linear-gradient(135deg,var(--a),var(--a-dark));color:#fff;border:0;border-radius:999px;padding:12px 26px;font-size:16px;font-weight:700;text-decoration:none;cursor:pointer}
.btn.ghost{background:#fff;color:var(--a-dark);border:1px solid var(--a)}
.btn.small{padding:6px 14px;font-size:13px}
.btn.gray{background:#eef2f4;color:var(--ink)}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:14px}
.feat{background:#f7fbfb;border:1px solid var(--line);border-radius:14px;padding:16px}
.feat b{display:block;font-size:16px;margin-bottom:4px}
.steps{counter-reset:s;list-style:none;padding:0;margin:0}
.steps li{counter-increment:s;position:relative;padding:0 0 12px 44px}
.steps li:before{content:counter(s);position:absolute;left:0;top:0;width:30px;height:30px;border-radius:50%;background:var(--a);color:#fff;text-align:center;line-height:30px;font-weight:700}
.tags{display:flex;flex-wrap:wrap;gap:8px;margin:8px 0}
.tags span{background:#e5f7f5;color:var(--a-dark);border-radius:999px;padding:3px 12px;font-weight:700;font-size:14px}
.tw{overflow-x:auto}
table{border-collapse:collapse;width:100%;font-size:15px}
th,td{border-bottom:1px solid var(--line);padding:8px 6px;text-align:left;vertical-align:top}
th{color:var(--sub);font-weight:600;white-space:nowrap}
label{display:block;font-weight:700;margin:12px 0 4px}
label small{font-weight:400;color:var(--sub)}
input[type=text],input[type=email],input[type=tel],input[type=password],input[type=date],select,textarea{width:100%;font-size:16px;padding:10px 12px;border:1px solid #bccbd0;border-radius:10px;background:#fff;font-family:inherit}
textarea{min-height:120px}
.radio{display:flex;gap:16px;flex-wrap:wrap;font-weight:400}
.radio label{font-weight:400;display:flex;align-items:center;gap:6px;margin:4px 0}
.msg{background:#e7f7ee;border:1px solid #a6dcbc;border-radius:12px;padding:12px 16px;margin:14px 0}
.err{background:#fdecec;border:1px solid #f2b8b8;border-radius:12px;padding:12px 16px;margin:14px 0;color:#8a1f1f}
.warn{background:var(--warnbg);border:1px solid #f3d19e;border-radius:12px;padding:12px 16px;margin:14px 0;color:var(--warn)}
.big{font-size:44px;font-weight:800;color:var(--a-dark);line-height:1.2}
.stat{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px}
.stat div{background:#f7fbfb;border:1px solid var(--line);border-radius:14px;padding:14px}
.stat small{display:block;color:var(--sub)}
.stat b{font-size:24px}
.badge{display:inline-block;font-size:12px;border-radius:999px;padding:1px 10px;background:#eef2f4;color:var(--sub);white-space:nowrap}
.badge.open{background:#fff3d6;color:#8a5a00}.badge.done{background:#e7f7ee;color:#1d6b3f}.badge.paid{background:#e7f7ee;color:#1d6b3f}.badge.pending{background:#fff3d6;color:#8a5a00}
.share{display:flex;flex-wrap:wrap;gap:8px;margin:10px 0 4px}
.share a,.share button{font-size:13px;padding:5px 12px;border:1px solid var(--line);border-radius:999px;background:#fff;color:var(--ink);text-decoration:none;cursor:pointer;font-family:inherit}
.faq dt{font-weight:700;margin-top:14px}
.faq dd{margin:4px 0 0;color:#33414d}
.inline{display:inline}
pre{white-space:pre-wrap;word-break:break-word;background:#f7fbfb;border:1px solid var(--line);border-radius:10px;padding:10px;font-size:13px}
.demo-bar{background:#fff6da;border-bottom:1px solid #f0dda3;font-size:14px;padding:8px 0}
.demo-bar a{margin-left:12px;font-weight:700}
.demo-mail{margin:16px 0;padding:12px;border:2px dashed var(--a);border-radius:14px;background:#fff}
footer.site{border-top:1px solid var(--line);background:#fff;padding:18px 0 30px;font-size:13.5px;color:var(--sub)}
footer .links{margin:8px 0 0}
CSS;
}
