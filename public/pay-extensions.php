<?php
// ============================================================
// BraidedbyAGB — Pay for extensions (owner-approved 11 Dec 2026,
// docs/mockups/2026-12-extensions-request.png)
// FILE: /public/pay-extensions.php  (route: /pay?ext=TOKEN, included by pay.php)
// The owner priced the client's extension request in admin; the client pays
// it in full here by card (Stripe) or says they have sent a bank transfer.
// The amount always comes from the database, never from the browser.
// ============================================================
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/stripe.php';

$token = preg_replace('/[^a-f0-9]/', '', (string)($_GET['ext'] ?? ''));
$db    = getDB();
$bk    = null;
if ($token !== '') {
    $st = $db->prepare("SELECT b.*, c.name AS c_name, c.email AS c_email, s.name AS s_name, sv.variant_name
                        FROM bookings b
                        JOIN customers c ON c.id = b.customer_id
                        JOIN services  s ON s.id = b.service_id
                        LEFT JOIN service_variants sv ON sv.id = b.variant_id
                        WHERE b.ext_token = ? AND b.ext_requested = 1 AND b.ext_price IS NOT NULL
                          AND b.status NOT IN ('cancelled','late_cancelled','rejected')
                        LIMIT 1");
    $st->execute([$token]);
    $bk = $st->fetch() ?: null;
}

// Back from Stripe (card): confirm server-side, then re-read the booking.
if ($bk && !$bk['ext_paid'] && !empty($_GET['payment_intent'])) {
    try {
        $pi = stripeRetrievePaymentIntent(sanitize($_GET['payment_intent']));
        if ((int)($pi['metadata']['booking_id'] ?? 0) === (int)$bk['id']) finalizeStripePayment($db, $pi, 'return_page');
    } catch (Throwable $e) { error_log('pay-extensions return: ' . $e->getMessage()); }
    $st->execute([$token]);
    $bk = $st->fetch() ?: null;
}

$error = '';
$bankNoted = false;
if ($bk && !$bk['ext_paid'] && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['pay_action'] ?? '') === 'bank_transfer') {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        $error = 'Security error. Please refresh and try again.';
    } else {
        $db->prepare("UPDATE bookings SET ext_paid_method = 'bank_transfer' WHERE id = ? AND ext_paid = 0")->execute([$bk['id']]);
        try {
            require_once __DIR__ . '/../includes/mailer.php';
            sendMail(SITE_EMAIL, 'Extensions bank transfer: ' . $bk['booking_ref'] . ' · ' . $bk['c_name'], emailWrapper("
                <h2>Extensions bank transfer sent</h2>
                <p><strong>" . htmlspecialchars($bk['c_name']) . "</strong> says they have sent <strong>" . formatPrice($bk['ext_price']) . "</strong> for their extensions
                (booking " . htmlspecialchars($bk['booking_ref']) . ", " . formatDate($bk['booked_date'], 'D j M') . ").</p>
                <p>When it arrives, open the booking and tap <strong>Mark extensions paid</strong>.</p>
                <p><a href='" . ADMIN_URL . "/bookings/{$bk['id']}' style='background:#7A0050;color:#fff;padding:12px 24px;text-decoration:none;border-radius:6px;display:inline-block'>View booking</a></p>"));
        } catch (Throwable $e) { error_log('pay-extensions bank notify: ' . $e->getMessage()); }
        $bankNoted = true;
    }
}

$canCard  = $bk && !$bk['ext_paid'] && !$bankNoted && stripeConfigured();
$price    = $bk ? formatPrice($bk['ext_price']) : '';
$bankName = getSetting('bank_account_name', 'BraidedbyAGB');
$bankSort = getSetting('bank_sort_code', '');
$bankAcc  = getSetting('bank_account_number', '');
$first    = $bk ? (trim(explode(' ', (string)$bk['c_name'])[0]) ?: 'there') : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <link rel="icon" type="image/png" href="/favicon-96x96.png" sizes="96x96">
  <link rel="icon" type="image/svg+xml" href="/favicon.svg">
  <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png">
  <title>Pay for extensions — BraidedbyAGB</title>
  <meta name="robots" content="noindex,nofollow">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;600;700;800;900&family=Lato:wght@300;400;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="/assets/css/brand.css">
<?php include __DIR__ . '/../includes/brand-styles.php'; ?>
  <link rel="stylesheet" href="/assets/css/global.css">
  <?php if ($canCard): ?><script src="https://js.stripe.com/v3/"></script><?php endif; ?>
  <style>
    body { background: var(--color-bg); }
    .px-wrap { max-width: 520px; margin: 0 auto; padding: var(--space-8) var(--space-4) var(--space-16); }
    .px-logo { text-align:center; margin-bottom: var(--space-6); }
    .px-logo a { font-family: var(--font-primary); font-weight: 900; font-size: 1.4rem; color: var(--color-deep-purple); text-decoration: none; }
    .px-card { background:#fff; border:1px solid var(--color-border); border-radius: var(--border-radius-lg); padding: var(--space-6); }
    .px-card h2 { font-family: var(--font-primary); color: var(--color-deep-purple); font-size: 1.25rem; margin: 0 0 6px; }
    .px-muted { color: var(--color-text-muted); font-size: 0.88rem; line-height: 1.55; }
    .px-sum { background: var(--color-bg-light, #F9EEF9); border-radius: 10px; padding: 10px 14px; margin: 14px 0; }
    .px-row { display:flex; justify-content:space-between; gap:12px; padding:7px 0; border-bottom:1px solid var(--color-border); font-size:0.88rem; }
    .px-row:last-child { border-bottom:0; }
    .px-row span:first-child { color: var(--color-text-muted); }
    .px-tot { font-family: var(--font-primary); font-weight: 800; color: var(--color-deep-purple); font-size: 1.3rem; }
    .px-err { background:#FDE8E8; border:1px solid #F5A8A8; border-radius: var(--border-radius); padding: 10px 12px; color: var(--color-error); font-size: 0.85rem; margin-bottom: 12px; }
    .px-bank { background: var(--color-bg-light, #F9EEF9); border:1px solid var(--color-border); border-radius: 10px; padding: 12px 14px; margin: 12px 0; font-size: 0.88rem; line-height: 1.8; }
    .px-bank b { font-family: var(--font-primary); color: var(--color-deep-purple); }
    #px-element { margin: 14px 0; }
  </style>
<?php include __DIR__ . '/../includes/gtag.php'; ?>
</head>
<body>
<div class="px-wrap">
  <div class="px-logo"><a href="/">✨ BraidedbyAGB</a></div>

<?php if (!$bk): ?>
  <div class="px-card" style="text-align:center">
    <p style="font-size:2.5rem;margin:0 0 8px">🔒</p>
    <h2>Link not found</h2>
    <p class="px-muted">This payment link is not valid any more. Please message us if you need to pay for your extensions.</p>
    <a href="<?= waUrl() ?>" class="btn btn-primary" target="_blank" rel="noopener" style="margin-top:12px">💬 WhatsApp us</a>
  </div>

<?php elseif ($bk['ext_paid']): ?>
  <div class="px-card" style="text-align:center">
    <p style="font-size:2.5rem;margin:0 0 8px">💜</p>
    <h2>Extensions paid, thank you!</h2>
    <p class="px-muted">We've received <strong><?= $price ?></strong> for your extensions. See you on <strong><?= formatDate($bk['booked_date'], 'D j M') ?></strong> at <?= formatTime($bk['booked_time']) ?>.</p>
    <a href="/" class="btn btn-primary" style="margin-top:12px">Back to home</a>
  </div>

<?php elseif ($bankNoted): ?>
  <div class="px-card" style="text-align:center">
    <p style="font-size:2.5rem;margin:0 0 8px">🏦</p>
    <h2>Thank you!</h2>
    <p class="px-muted">We'll confirm by email once your transfer of <strong><?= $price ?></strong> arrives.</p>
  </div>

<?php else: ?>
  <div class="px-card">
    <h2>Hi <?= htmlspecialchars($first) ?>, your extensions 💜</h2>
    <p class="px-muted" style="margin:0">For your <?= htmlspecialchars($bk['s_name']) ?><?= $bk['variant_name'] ? ' (' . htmlspecialchars($bk['variant_name']) . ')' : '' ?> on <strong><?= formatDate($bk['booked_date'], 'D j M') ?>, <?= formatTime($bk['booked_time']) ?></strong>.</p>
    <div class="px-sum">
      <?php if (!empty($bk['ext_colours'])): ?><div class="px-row"><span>Colours</span><span><?= htmlspecialchars($bk['ext_colours']) ?></span></div><?php endif; ?>
      <div class="px-row"><span>Extensions (paid in full)</span><span class="px-tot"><?= $price ?></span></div>
    </div>
    <?php if ($error): ?><div class="px-err"><?= htmlspecialchars($error) ?></div><?php endif; ?>

    <?php if ($canCard): ?>
      <div id="px-element"></div>
      <div id="px-error" class="px-err" style="display:none"></div>
      <button type="button" id="px-pay" class="btn btn-primary w-full btn-lg" style="justify-content:center" onclick="payExtensions()">Pay <?= $price ?> by card</button>
      <p class="px-muted" style="text-align:center;font-size:0.75rem;margin:8px 0 0">🔒 Secured by Stripe</p>
      <button type="button" class="btn btn-outline-primary w-full" style="justify-content:center;margin-top:14px" onclick="document.getElementById('px-bankbox').style.display='';this.style.display='none'">Pay by bank transfer instead</button>
    <?php endif; ?>

    <div id="px-bankbox" style="<?= $canCard ? 'display:none' : '' ?>">
      <div class="px-bank">
        Bank: <b><?= htmlspecialchars($bankName) ?></b><br>
        <?php if ($bankSort): ?>Sort code: <b><?= htmlspecialchars($bankSort) ?></b><br><?php endif; ?>
        <?php if ($bankAcc): ?>Account no: <b><?= htmlspecialchars($bankAcc) ?></b><br><?php endif; ?>
        Amount: <b><?= $price ?></b><br>
        Reference: <b><?= htmlspecialchars($bk['booking_ref']) ?></b>
      </div>
      <form method="POST" action="/pay?ext=<?= htmlspecialchars($token) ?>">
        <input type="hidden" name="pay_action" value="bank_transfer">
        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
        <button type="submit" class="btn btn-primary w-full" style="justify-content:center">I've sent the transfer</button>
      </form>
    </div>
    <p class="px-muted" style="margin-top:14px;font-size:0.8rem">This is separate from your deposit. Your appointment balance is still paid on the day.</p>
  </div>

  <?php if ($canCard): ?>
  <script>
  var stripe = Stripe('<?= STRIPE_PUBLIC_KEY ?>');
  var els = stripe.elements({ mode: 'payment', amount: <?= (int)round((float)$bk['ext_price'] * 100) ?>, currency: 'gbp', locale: 'en-GB', paymentMethodTypes: ['card'] });
  var el = els.create('payment', { layout: 'tabs' });
  el.mount('#px-element');
  var PAGE = '/pay?ext=<?= htmlspecialchars($token) ?>';
  function payExtensions() {
    var btn = document.getElementById('px-pay'), err = document.getElementById('px-error');
    btn.disabled = true; btn.textContent = 'Processing…'; err.style.display = 'none';
    els.submit().then(function (r) {
      if (r.error) throw new Error(r.error.message || 'Please check your card details.');
      return fetch('/api/pay-extensions-intent', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ token: '<?= htmlspecialchars($token) ?>' }) });
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (d.error) throw new Error(d.error);
      return stripe.confirmPayment({ elements: els, clientSecret: d.client_secret, confirmParams: { return_url: window.location.origin + PAGE }, redirect: 'if_required' })
        .then(function (res) {
          if (res.error) throw new Error(res.error.message);
          window.location.href = PAGE + '&payment_intent=' + encodeURIComponent(res.paymentIntent.id);
        });
    }).catch(function (e) {
      err.textContent = e.message || 'Payment failed. Please try again or pay by bank transfer.';
      err.style.display = ''; btn.disabled = false; btn.textContent = 'Pay <?= $price ?> by card';
    });
  }
  </script>
  <?php endif; ?>
<?php endif; ?>
</div>
</body>
</html>
