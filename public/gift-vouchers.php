<?php
// ============================================================
// BraidedbyAGB — Buy a gift voucher (owner-approved 13 Dec 2026,
// docs/mockups/2026-12-gift-voucher.png)
// FILE: /public/gift-vouchers.php   (URL: /gift/ via gift/index.php)
// The amount is checked on the server; the voucher only becomes active once
// Stripe confirms the payment (webhook or the return below).
// ============================================================
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/stripe.php';
require_once __DIR__ . '/../includes/vouchers.php';

$db   = getDB();
$done = null;   // the paid voucher, after returning from Stripe
if (!empty($_GET['payment_intent'])) {
    try {
        $pi = stripeRetrievePaymentIntent(sanitize($_GET['payment_intent']));
        if (($pi['metadata']['kind'] ?? '') === 'voucher') {
            finalizeStripePayment($db, $pi, 'return_page');
            $s = $db->prepare("SELECT * FROM gift_vouchers WHERE id = ? AND stripe_id = ?");
            $s->execute([(int)($pi['metadata']['voucher_id'] ?? 0), $pi['id']]);
            $done = $s->fetch() ?: null;
            if ($done && $done['status'] !== 'active') $done['_processing'] = true;
        }
    } catch (Throwable $e) { error_log('gift-vouchers return: ' . $e->getMessage()); }
}
$canCard = stripeConfigured();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <link rel="icon" type="image/png" href="/favicon-96x96.png" sizes="96x96">
  <link rel="icon" type="image/svg+xml" href="/favicon.svg">
  <link rel="shortcut icon" href="/favicon.ico">
  <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png">
  <link rel="manifest" href="/site.webmanifest">
  <title>Gift Vouchers — BraidedbyAGB</title>
  <meta name="description" content="Give the gift of braids. BraidedbyAGB gift vouchers from £20, sent by email, valid for 12 months.">
  <link rel="canonical" href="https://braidedbyagb.co.uk/gift/">
  <meta property="og:type" content="website">
  <meta property="og:url" content="https://braidedbyagb.co.uk/gift/">
  <meta property="og:title" content="Gift Vouchers — BraidedbyAGB">
  <meta property="og:description" content="Give the gift of braids. Sent by email, valid for 12 months.">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;600;700;800;900&family=Lato:ital,wght@0,300;0,400;0,700;1,300&family=Cormorant+Garamond:ital,wght@1,600&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="/assets/css/brand.css">
<?php include __DIR__ . '/../includes/brand-styles.php'; ?>
  <link rel="stylesheet" href="/assets/css/global.css">
  <link rel="stylesheet" href="/assets/css/pages.css">
  <?php if ($canCard && !$done): ?><script src="https://js.stripe.com/v3/"></script><?php endif; ?>
  <style>
    .gv-wrap { max-width: 560px; margin: -40px auto 0; padding: 0 16px 64px; position: relative; z-index: 2; }
    .gv-card { background:#fff; border:1px solid var(--color-border); border-radius: var(--border-radius-lg); padding: 22px; box-shadow: 0 10px 30px rgba(122,0,80,.08); }
    .gv-lbl { font-family: var(--font-primary); font-weight: 700; font-size: .78rem; color: var(--color-deep-purple); margin: 16px 0 6px; display:block; }
    .gv-amts { display:grid; grid-template-columns: repeat(4, 1fr); gap: 8px; }
    .gv-amt { border:1.5px solid var(--color-border); border-radius: 10px; background:#fff; padding: 12px 0; font-family: var(--font-primary); font-weight: 800; font-size: 1rem; color: var(--color-deep-purple); cursor:pointer; }
    .gv-amt small { display:block; font-size: .62rem; font-weight: 600; }
    .gv-amt.on { background: var(--color-primary); border-color: var(--color-primary); color:#fff; }
    .gv-in { width:100%; box-sizing:border-box; border:1px solid var(--color-border); border-radius: 8px; padding: 11px 12px; font-size: 16px; font-family: inherit; margin-bottom: 8px; }
    .gv-seg { display:flex; gap:8px; }
    .gv-seg button { flex:1; border:1.5px solid var(--color-border); border-radius: 8px; background:#fff; padding: 10px; font-weight:700; font-size: .85rem; color: var(--color-deep-purple); cursor:pointer; font-family: inherit; }
    .gv-seg button.on { border-color: var(--color-primary); background:#FBEFF8; }
    .gv-fine { font-size: .78rem; color: var(--color-text-muted); text-align:center; margin-top: 10px; }
    .gv-err { background:#FDE8E8; border:1px solid #F5A8A8; border-radius: 8px; padding: 10px 12px; color: var(--color-error,#c0392b); font-size: .85rem; margin-top: 12px; display:none; }
    #gv-element { margin-top: 16px; }
    .gv-terms { margin: 0; padding-left: 18px; font-size: .9rem; line-height: 1.55; color: var(--color-text); }
    .gv-terms li { margin: 8px 0; }
    .gv-voucher { border-radius: 16px; padding: 22px 20px; background: linear-gradient(145deg,#7A0050 0%,#A8146E 55%,#CC1A8A 100%); color:#fff; position: relative; margin: 14px 0; }
    .gv-voucher:before { content:""; position:absolute; inset:8px; border:1px solid rgba(240,192,48,.6); border-radius: 11px; pointer-events:none; }
    .gv-v-title { font-family: 'Cormorant Garamond', serif; font-style: italic; font-size: 2rem; color: var(--color-gold); line-height:1; }
    .gv-v-amt { font-family: var(--font-primary); font-weight: 900; font-size: 2.8rem; line-height: 1.1; }
    .gv-v-code { display:inline-block; margin-top: 12px; background:#fff; color: var(--color-deep-purple); font-family: var(--font-primary); font-weight: 900; letter-spacing: .14em; border-radius: 6px; padding: 7px 12px; }
  </style>
<?php include __DIR__ . '/../includes/gtag.php'; ?>
</head>
<body>
<?php include __DIR__ . '/../includes/nav.php'; ?>
<main class="page-content">

  <section class="page-hero" style="padding:50px 0 95px">
    <div class="page-hero-bg"></div>
    <div class="container">
      <div class="page-hero-content" data-animate="fadeUp">
        <p class="section-label" style="justify-content:center;color:var(--color-gold)"><span>The perfect present</span></p>
        <?php $gvOcc = voucherOccasion(); ?>
        <h1 class="page-hero-title"><?= htmlspecialchars($gvOcc['title']) ?> 🎁</h1>
        <p class="page-hero-subtitle"><?= htmlspecialchars($gvOcc['body']) ?> From £20, delivered straight to their inbox.</p>
        <p class="page-hero-subtitle" style="font-size:.9rem;margin-top:6px">Perfect for birthdays, Mother's Day, Valentine's Day, graduations and Christmas, or just because.</p>
      </div>
    </div>
  </section>

  <div class="gv-wrap">
<?php if ($done): ?>
    <div class="gv-card" style="text-align:center">
      <?php if (!empty($done['_processing'])): ?>
        <h2 style="font-family:var(--font-primary);color:var(--color-deep-purple)">Payment received, thank you!</h2>
        <p style="color:var(--color-text-muted)">We're just confirming it. Your voucher will arrive by email within a few minutes at <strong><?= htmlspecialchars($done['buyer_email']) ?></strong>.</p>
      <?php else: ?>
        <h2 style="font-family:var(--font-primary);color:var(--color-deep-purple);margin-top:0">Thank you, <?= htmlspecialchars(trim(explode(' ', $done['buyer_name'])[0])) ?> 💜</h2>
        <p style="color:var(--color-text-muted);margin:0">
          <?= $done['send_to'] === 'recipient'
              ? 'The voucher has been emailed to <strong>' . htmlspecialchars($done['recipient_name']) . '</strong>, and a copy sent to you.'
              : 'The voucher has been emailed to you at <strong>' . htmlspecialchars($done['buyer_email']) . '</strong>.' ?>
        </p>
        <div class="gv-voucher" style="text-align:left">
          <div style="font-family:var(--font-primary);font-weight:900">BraidedbyAGB</div>
          <div class="gv-v-title" style="margin-top:12px">Gift Voucher</div>
          <div class="gv-v-amt">£<?= number_format((float)$done['amount'], 0) ?></div>
          <div>For <strong><?= htmlspecialchars($done['recipient_name']) ?></strong></div>
          <div class="gv-v-code"><?= htmlspecialchars($done['code']) ?></div>
          <div style="font-size:.75rem;opacity:.9;margin-top:8px">Valid until <?= date('j F Y', strtotime($done['expires_at'])) ?></div>
        </div>
      <?php endif; ?>
      <a href="/" class="btn btn-primary" style="margin-top:8px">Back to home</a>
    </div>
<?php elseif (!$canCard): ?>
    <div class="gv-card" style="text-align:center">
      <p>Online voucher payment isn't available right now. Message us on WhatsApp and we'll sort your voucher.</p>
      <a href="<?= waUrl() ?>" class="btn btn-primary" target="_blank" rel="noopener">💬 WhatsApp us</a>
    </div>
<?php else: ?>
    <div class="gv-card">
      <span class="gv-lbl" style="margin-top:0">Amount</span>
      <div class="gv-amts">
        <?php foreach (VOUCHER_PRESETS as $i => $p): ?>
          <button type="button" class="gv-amt<?= $p === 100 ? ' on' : '' ?>" data-amt="<?= $p ?>">£<?= $p ?></button>
        <?php endforeach; ?>
        <button type="button" class="gv-amt" data-amt="other">Other<small>£<?= VOUCHER_MIN ?>+</small></button>
      </div>
      <input class="gv-in" id="gv-other" type="number" inputmode="numeric" min="<?= VOUCHER_MIN ?>" max="<?= VOUCHER_MAX ?>" step="1" placeholder="Amount in £ (<?= VOUCHER_MIN ?> to <?= VOUCHER_MAX ?>)" style="display:none;margin-top:8px">

      <span class="gv-lbl">Who is it for?</span>
      <input class="gv-in" id="gv-recipient" maxlength="120" placeholder="Their name, e.g. Chioma">
      <textarea class="gv-in" id="gv-message" maxlength="300" rows="2" placeholder="Your message (optional), e.g. Merry Christmas sis! 💜"></textarea>

      <span class="gv-lbl">Send the voucher to</span>
      <div class="gv-seg">
        <button type="button" class="on" data-to="buyer">Me, I'll give it</button>
        <button type="button" data-to="recipient">Them by email</button>
      </div>
      <input class="gv-in" id="gv-recipient-email" type="email" placeholder="Their email" style="display:none;margin-top:8px">

      <span class="gv-lbl">Your details</span>
      <input class="gv-in" id="gv-name" maxlength="120" placeholder="Your name" autocomplete="name">
      <input class="gv-in" id="gv-email" type="email" placeholder="Your email" autocomplete="email">

      <div id="gv-element"></div>
      <div class="gv-err" id="gv-err"></div>
      <button type="button" class="btn btn-gold btn-lg w-full" id="gv-pay" style="justify-content:center;margin-top:16px" onclick="buyVoucher()">Pay £100 &amp; get voucher</button>
      <p class="gv-fine">Valid 12 months · Can be given to anyone · Not exchangeable for cash · <a href="#terms">How it works</a><br>🔒 Secured by Stripe</p>
    </div>
<?php endif; ?>
    <div class="gv-card" id="terms" style="margin-top:16px">
      <h2 style="font-family:var(--font-primary);color:var(--color-deep-purple);font-size:1.1rem;margin:0 0 4px">How gift vouchers work</h2>
      <?php include __DIR__ . '/../includes/voucher-terms.php'; ?>
    </div>
  </div>
</main>
<?php include __DIR__ . '/../includes/footer.php'; ?>
<script src="/assets/js/main.js"></script>
<?php if ($canCard && !$done): ?>
<script>
(function () {
  var amount = 100, sendTo = 'buyer';
  var stripe = Stripe('<?= STRIPE_PUBLIC_KEY ?>');
  var els = stripe.elements({ mode: 'payment', amount: amount * 100, currency: 'gbp', locale: 'en-GB' });
  els.create('payment', { layout: 'tabs' }).mount('#gv-element');
  var payBtn = document.getElementById('gv-pay'), err = document.getElementById('gv-err'), other = document.getElementById('gv-other');

  function setAmount(a) {
    amount = a;
    var ok = a >= <?= VOUCHER_MIN ?> && a <= <?= VOUCHER_MAX ?> && Math.round(a) === a;
    payBtn.textContent = ok ? 'Pay £' + a + ' & get voucher' : 'Choose an amount';
    if (ok) els.update({ amount: a * 100 });
  }
  document.querySelectorAll('.gv-amt').forEach(function (b) {
    b.addEventListener('click', function () {
      document.querySelectorAll('.gv-amt').forEach(function (x) { x.classList.toggle('on', x === b); });
      if (b.dataset.amt === 'other') { other.style.display = ''; other.focus(); setAmount(parseInt(other.value, 10) || 0); }
      else { other.style.display = 'none'; setAmount(parseInt(b.dataset.amt, 10)); }
    });
  });
  other.addEventListener('input', function () { setAmount(parseInt(other.value, 10) || 0); });
  document.querySelectorAll('.gv-seg button').forEach(function (b) {
    b.addEventListener('click', function () {
      sendTo = b.dataset.to;
      document.querySelectorAll('.gv-seg button').forEach(function (x) { x.classList.toggle('on', x === b); });
      document.getElementById('gv-recipient-email').style.display = sendTo === 'recipient' ? '' : 'none';
    });
  });

  function fail(msg) { err.textContent = msg; err.style.display = 'block'; payBtn.disabled = false; setAmount(amount); }
  window.buyVoucher = function () {
    err.style.display = 'none';
    var v = function (id) { return document.getElementById(id).value.trim(); };
    if (!(amount >= <?= VOUCHER_MIN ?> && amount <= <?= VOUCHER_MAX ?>)) return fail('Please choose an amount between £<?= VOUCHER_MIN ?> and £<?= VOUCHER_MAX ?>.');
    if (!v('gv-recipient')) return fail('Please enter who the voucher is for.');
    if (sendTo === 'recipient' && !/^\S+@\S+\.\S+$/.test(v('gv-recipient-email'))) return fail("Please enter their email address.");
    if (!v('gv-name') || !/^\S+@\S+\.\S+$/.test(v('gv-email'))) return fail('Please enter your name and email.');
    payBtn.disabled = true; payBtn.textContent = 'Processing…';
    els.submit().then(function (r) {
      if (r.error) throw new Error(r.error.message || 'Please check your payment details.');
      return fetch('/api/voucher-intent', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({
        amount: amount, recipient_name: v('gv-recipient'), message: v('gv-message'), send_to: sendTo,
        recipient_email: v('gv-recipient-email'), buyer_name: v('gv-name'), buyer_email: v('gv-email') }) });
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (d.error) throw new Error(d.error);
      var back = window.location.origin + '/gift/';
      return stripe.confirmPayment({ elements: els, clientSecret: d.client_secret, confirmParams: { return_url: back }, redirect: 'if_required' })
        .then(function (res) {
          if (res.error) throw new Error(res.error.message);
          window.location.href = back + '?payment_intent=' + encodeURIComponent(res.paymentIntent.id);
        });
    }).catch(function (e) { fail(e.message || 'Payment failed. Please try again.'); });
  };
})();
</script>
<?php endif; ?>
</body>
</html>
