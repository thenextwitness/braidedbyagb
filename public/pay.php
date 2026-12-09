<?php
// ============================================================
// BraidedbyAGB — Direct Client Payment Page
// FILE: /public/pay.php  (route: /pay?token=xxxx)
// Lets a client pay their deposit directly via an admin-sent link.
// ============================================================
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';

$token = sanitize($_GET['token'] ?? '');
$error = '';
$paid  = false;

// ── Load booking by token ─────────────────────────────────
$bk = null;
if ($token) {
    $db   = getDB();
    $stmt = $db->prepare("
        SELECT b.*, c.name AS c_name, c.email AS c_email, c.phone AS c_phone,
               s.name AS s_name, sv.variant_name,
               b.payment_method_allowed
        FROM bookings b
        JOIN customers c ON c.id = b.customer_id
        JOIN services  s ON s.id = b.service_id
        LEFT JOIN service_variants sv ON sv.id = b.variant_id
        WHERE b.payment_token = ?
          AND b.deposit_paid  = 0
          AND b.status NOT IN ('cancelled','completed')
        LIMIT 1
    ");
    $stmt->execute([$token]);
    $bk = $stmt->fetch();
}

// Booked by the WhatsApp assistant (docs/mockups/2026-12-whatsapp-agent-details.png):
// the client confirms name + email and ticks the policies here, and the held
// time runs out if they don't pay in time.
$waHold = null; $waExpired = false;
if ($bk) {
    require_once __DIR__ . '/../includes/whatsapp.php';
    $waHold = wappHoldForBooking($db, (int)$bk['id']);
    if ($waHold && wappHoldExpired($waHold)) { $waExpired = true; $bk = null; }
}

// An owner-made booking only holds its time once paid (owner, 9 Dec 2026), so
// check nobody else has booked that time before taking a deposit for it.
$timeTaken = false;
if ($bk && !empty($bk['admin_created']) && unpaidOwnerBookingClash((int)$bk['id']) !== null) {
    $timeTaken = true; $bk = null;
}

if (!$token || !$bk) {
    // Token invalid, used, or booking already paid
    $pageInvalid = true;
} else {
    $db = $db ?? getDB();
    $allowed = $bk['payment_method_allowed'] ?? 'both';
    // Default tab: prefer stripe if allowed, else bank
    $defaultTab = ($allowed === 'bank_transfer') ? 'bank' : 'stripe';
}

// ── Handle bank-transfer acknowledgement (POST) ───────────
if (!isset($pageInvalid) && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['pay_action'] ?? '') === 'bank_transfer') {
    $waErr = '';
    if (verifyCsrf($_POST['csrf_token'] ?? '') && $waHold) {
        $waErr = wappApplyPayDetails($db, (int)$bk['id'], $_POST);
        if ($waErr === '') {
            $db->prepare("UPDATE wa_holds SET status = 'paying' WHERE booking_id = ? AND status = 'held'")->execute([(int)$bk['id']]);
            $re = $db->prepare("SELECT name, email FROM customers WHERE id = (SELECT customer_id FROM bookings WHERE id = ?)");
            $re->execute([(int)$bk['id']]);
            if ($r = $re->fetch()) { $bk['c_name'] = $r['name']; $bk['c_email'] = $r['email']; }
        }
    }
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        $error = 'Security error — please refresh and try again.';
    } elseif ($waErr !== '') {
        $error = $waErr;
    } else {
        $db->prepare("
            UPDATE bookings
            SET payment_method = 'bank_transfer',
                payment_token  = NULL
            WHERE id = ? AND deposit_paid = 0
        ")->execute([$bk['id']]);

        // Record a pending payment row so admin can see it
        $exists = $db->prepare("SELECT id FROM payments WHERE booking_id=? AND type='deposit'")->execute([$bk['id']]);
        $payRow = $db->prepare("SELECT id FROM payments WHERE booking_id=? AND type='deposit'")->execute([$bk['id']]);
        if (!$db->query("SELECT COUNT(*) FROM payments WHERE booking_id={$bk['id']} AND type='deposit'")->fetchColumn()) {
            $db->prepare("
                INSERT INTO payments (booking_id, amount, currency, type, method, status)
                VALUES (?,?,'GBP','deposit','bank_transfer','pending')
            ")->execute([$bk['id'], $bk['deposit_amount']]);
        }

        // Notify admin
        try {
            require_once __DIR__ . '/../includes/mailer.php';
            $mail = createMailer();
            $mail->addAddress(SITE_EMAIL);
            $mail->Subject = 'Bank Transfer Initiated — ' . $bk['booking_ref'] . ' — ' . $bk['c_name'];
            $mail->Body    = emailWrapper("
                <h2>Bank Transfer Initiated</h2>
                <div class='detail-box'>
                  <table>
                    <tr><td>Client</td><td>{$bk['c_name']} ({$bk['c_email']})</td></tr>
                    <tr><td>Booking</td><td>{$bk['booking_ref']}</td></tr>
                    <tr><td>Service</td><td>{$bk['s_name']}" . ($bk['variant_name'] ? ' — ' . $bk['variant_name'] : '') . "</td></tr>
                    <tr><td>Date</td><td>" . formatDate($bk['booked_date'], 'l, j F Y') . "</td></tr>
                    <tr><td>Time</td><td>" . formatTime($bk['booked_time']) . "</td></tr>
                    <tr><td>Deposit due</td><td>" . formatPrice($bk['deposit_amount']) . "</td></tr>
                  </table>
                </div>
                <p>The client has confirmed they will send the bank transfer. Please confirm receipt in the admin panel.</p>
                <p><a href='" . ADMIN_URL . "/bookings/{$bk['id']}' style='background:#7A0050;color:#fff;padding:12px 24px;text-decoration:none;border-radius:6px;display:inline-block'>View Booking</a></p>
            ");
            $mail->send();

            // Send the bank details confirmation to the client
            $clientArr = ['name' => $bk['c_name'], 'email' => $bk['c_email']];
            emailBankTransferConfirm($bk, $clientArr);
        } catch (Throwable $e) {
            error_log('Pay.php bank notify error: ' . $e->getMessage());
        }

        $paid = true;
        $paidMethod = 'bank_transfer';
    }
}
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
  <title>Pay Deposit — BraidedbyAGB</title>
  <meta name="robots" content="noindex,nofollow">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;600;700;800;900&family=Lato:ital,wght@0,300;0,400;0,700;1,300&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="/assets/css/brand.css">
<?php include __DIR__ . '/../includes/brand-styles.php'; ?>
  <link rel="stylesheet" href="/assets/css/global.css">
  <?php if (!isset($pageInvalid) && !$paid && in_array($allowed, ['stripe','both'])): ?>
  <script src="https://js.stripe.com/v3/"></script>
  <?php endif; ?>
  <style>
    body { background: var(--color-bg); }
    .pay-wrap {
      max-width: 820px;
      margin: 0 auto;
      padding: var(--space-8) var(--space-4) var(--space-16);
    }
    .pay-logo {
      text-align: center;
      margin-bottom: var(--space-8);
    }
    .pay-logo a {
      font-family: var(--font-primary);
      font-weight: 900;
      font-size: 1.4rem;
      color: var(--color-deep-purple);
      text-decoration: none;
    }
    .pay-grid {
      display: grid;
      grid-template-columns: 1fr 1.4fr;
      gap: var(--space-6);
      align-items: start;
    }
    @media (max-width: 640px) {
      .pay-grid { grid-template-columns: 1fr; }
    }
    .pay-card {
      background: var(--color-white);
      border: 1px solid var(--color-border);
      border-radius: var(--border-radius-lg);
      padding: var(--space-7);
    }
    .pay-summary-title {
      font-family: var(--font-primary);
      font-weight: 800;
      font-size: 0.65rem;
      letter-spacing: 0.15em;
      text-transform: uppercase;
      color: var(--color-text-muted);
      margin-bottom: var(--space-5);
    }
    .pay-row {
      display: flex;
      justify-content: space-between;
      align-items: baseline;
      font-size: 0.85rem;
      padding: var(--space-2) 0;
      border-bottom: 1px solid var(--color-border);
    }
    .pay-row:last-child { border-bottom: none; }
    .pay-row .pl { color: var(--color-text-muted); }
    .pay-row .pv { font-weight: 600; color: var(--color-text); }
    .pay-row.deposit-row .pv { color: var(--color-primary); font-size: 1.1rem; font-family: var(--font-primary); font-weight: 800; }
    .tab-row {
      display: flex;
      gap: 0;
      border: 1.5px solid var(--color-border);
      border-radius: var(--border-radius);
      overflow: hidden;
      margin-bottom: var(--space-6);
    }
    .tab-btn {
      flex: 1;
      padding: var(--space-3) var(--space-4);
      font-family: var(--font-primary);
      font-weight: 700;
      font-size: 0.8rem;
      text-align: center;
      cursor: pointer;
      border: none;
      background: var(--color-white);
      color: var(--color-text-muted);
      transition: background 0.15s, color 0.15s;
    }
    .tab-btn.active {
      background: var(--color-primary);
      color: var(--color-white);
    }
    .tab-pane { display: none; }
    .tab-pane.active { display: block; }
    /* The Stripe Payment Element renders its own bordered fields; just give the
       wrapper some breathing room below it before the Pay button. */
    /* Deposit now / spread the full price (owner-approved 23 Nov 2026) */
    .pm-opt { display:block; width:100%; text-align:left; position:relative; cursor:pointer; border:2px solid var(--color-border);
              border-radius:12px; background:#fff; padding:11px 13px; margin-bottom:8px; font-size:0.85rem; line-height:1.45; color:var(--color-text); }
    .pm-opt strong { display:block; font-family:var(--font-primary); color:var(--color-deep-purple); }
    .pm-opt.on { border-color:var(--color-primary); background:var(--color-bg-light,#F9EEF9); }
    .pm-amt { position:absolute; right:12px; top:11px; font-family:var(--font-primary); font-weight:800; color:var(--color-primary); }
    .pm-chips { display:flex; flex-wrap:wrap; gap:6px; margin-top:6px; }
    .pm-chip { border-radius:6px; padding:3px 8px; font:700 11px Arial,Helvetica,sans-serif; color:#0A0A0A; }
    .pm-chip.kl { background:#FFB3C7; } .pm-chip.cp { background:#B2FCE4; } .pm-chip.pp { background:#FFC439; color:#003087; }
    #stripe-payment-element {
      margin-bottom: var(--space-5);
    }
    .bank-detail-box {
      background: var(--color-bg-light);
      border: 1px solid var(--color-border);
      border-radius: var(--border-radius);
      padding: var(--space-5);
      margin-bottom: var(--space-5);
    }
    .bank-detail-row {
      display: flex;
      gap: var(--space-3);
      align-items: baseline;
      font-size: 0.85rem;
      margin-bottom: var(--space-2);
    }
    .bank-detail-row .bdl { color: var(--color-text-muted); min-width: 110px; }
    .bank-detail-row .bdv { font-weight: 700; font-family: var(--font-primary); color: var(--color-deep-purple); }
    .pay-error {
      background: #FDE8E8;
      border: 1px solid #F5A8A8;
      border-radius: var(--border-radius);
      padding: var(--space-3) var(--space-4);
      color: var(--color-error);
      font-size: var(--text-sm);
      margin-bottom: var(--space-5);
    }
    .secure-note {
      text-align: center;
      font-size: 0.72rem;
      color: var(--color-text-muted);
      margin-top: var(--space-4);
    }
    .invalid-page {
      text-align: center;
      padding: var(--space-16) var(--space-4);
    }
  </style>
<?php include __DIR__ . '/../includes/gtag.php'; ?>
</head>
<body>

<div class="pay-wrap">

  <div class="pay-logo">
    <a href="/">✨ BraidedbyAGB</a>
  </div>

<?php if (isset($pageInvalid)): ?>
  <!-- ── Invalid / Expired token ─────────────────────────── -->
  <div class="pay-card invalid-page">
    <p style="font-size:3rem;margin-bottom:var(--space-4)">🔒</p>
    <h2 style="font-family:var(--font-primary);color:var(--color-deep-purple);margin-bottom:var(--space-3)">
      <?= $waExpired ? 'This time has been released' : ($timeTaken ? 'This time is no longer available' : 'Link Not Found') ?>
    </h2>
    <p style="color:var(--color-text-muted);max-width:380px;margin:0 auto var(--space-6)">
      <?php if ($waExpired): ?>
      We held this appointment for you for a short while, but the deposit wasn't paid in time, so the time was released.
      Message us on WhatsApp and we'll find you another time.
      <?php elseif ($timeTaken): ?>
      Sorry, this appointment time was booked by someone else before the deposit was paid, so nothing has been charged.
      Please contact us and we'll find you another time.
      <?php else: ?>
      This payment link is invalid, has already been used, or has expired.
      Please contact us if you need to make a payment.
      <?php endif; ?>
    </p>
    <div style="display:flex;gap:var(--space-3);justify-content:center;flex-wrap:wrap">
      <a href="<?= waUrl() ?>?text=Hi%2C%20I%20need%20help%20with%20my%20booking%20payment"
         class="btn btn-primary" target="_blank" rel="noopener">💬 WhatsApp Us</a>
      <a href="/contact" class="btn btn-outline-primary">Contact Page</a>
    </div>
  </div>

<?php elseif ($paid): ?>
  <!-- ── Payment submitted successfully ─────────────────── -->
  <div class="pay-card" style="text-align:center;padding:var(--space-10)">
    <?php if (($paidMethod ?? '') === 'bank_transfer'): ?>
      <p style="font-size:3rem;margin-bottom:var(--space-4)">🏦</p>
      <h2 style="font-family:var(--font-primary);color:var(--color-deep-purple);margin-bottom:var(--space-3)">
        Transfer Details Noted!
      </h2>
      <p style="color:var(--color-text-muted);max-width:400px;margin:0 auto var(--space-4)">
        Thank you! Please send <strong><?= formatPrice($bk['deposit_amount']) ?></strong> to the bank details shown.
        Once we confirm receipt, your booking will be confirmed and you'll receive an email.
      </p>
      <div class="bank-detail-box" style="max-width:360px;margin:var(--space-5) auto;text-align:left">
        <?php
          $bankName   = getSetting('bank_account_name',   'BraidedbyAGB');
          $bankSort   = getSetting('bank_sort_code',       '');
          $bankAcc    = getSetting('bank_account_number',  '');
          $bankRef    = $bk['booking_ref'];
        ?>
        <div class="bank-detail-row"><span class="bdl">Bank:</span><span class="bdv"><?= htmlspecialchars($bankName) ?></span></div>
        <div class="bank-detail-row"><span class="bdl">Sort code:</span><span class="bdv"><?= htmlspecialchars($bankSort) ?></span></div>
        <?php if ($bankAcc): ?><div class="bank-detail-row"><span class="bdl">Account no:</span><span class="bdv"><?= htmlspecialchars($bankAcc) ?></span></div><?php endif; ?>
        <div class="bank-detail-row"><span class="bdl">Amount:</span><span class="bdv" style="color:var(--color-primary)"><?= formatPrice($bk['deposit_amount']) ?></span></div>
        <div class="bank-detail-row"><span class="bdl">Reference:</span><span class="bdv"><?= htmlspecialchars($bankRef) ?></span></div>
      </div>
      <a href="<?= waUrl() ?>?text=Hi%2C%20I%20have%20sent%20my%20deposit%20transfer%20for%20booking%20<?= urlencode($bk['booking_ref']) ?>"
         class="btn btn-primary" target="_blank" rel="noopener">
        Let Us Know via WhatsApp
      </a>
    <?php else: ?>
      <p style="font-size:3rem;margin-bottom:var(--space-4)">💜</p>
      <h2 style="font-family:var(--font-primary);color:var(--color-deep-purple);margin-bottom:var(--space-3)">
        Deposit Paid — You're Booked!
      </h2>
      <p style="color:var(--color-text-muted);max-width:400px;margin:0 auto var(--space-4)">
        Your deposit of <strong><?= formatPrice($bk['deposit_amount']) ?></strong> has been received.
        Your appointment is confirmed — we'll see you soon! 💅
      </p>
      <a href="/" class="btn btn-primary">Back to Home</a>
    <?php endif; ?>
  </div>

<?php else: ?>
  <!-- ── Payment form ────────────────────────────────────── -->
  <div class="pay-grid">

    <!-- Summary card -->
    <div class="pay-card">
      <div class="pay-summary-title">Your Booking</div>

      <div class="pay-row">
        <span class="pl">Client</span>
        <span class="pv"><?= htmlspecialchars($bk['c_name']) ?></span>
      </div>
      <div class="pay-row">
        <span class="pl">Service</span>
        <span class="pv"><?= htmlspecialchars($bk['s_name']) ?><?= $bk['variant_name'] ? '<br><small style="font-weight:400;color:var(--color-text-muted)">' . htmlspecialchars($bk['variant_name']) . '</small>' : '' ?></span>
      </div>
      <div class="pay-row">
        <span class="pl">Date</span>
        <span class="pv"><?= formatDate($bk['booked_date'], 'D, j M Y') ?></span>
      </div>
      <div class="pay-row">
        <span class="pl">Time</span>
        <span class="pv"><?= formatTime($bk['booked_time']) ?></span>
      </div>
      <div class="pay-row">
        <span class="pl">Total price</span>
        <span class="pv"><?= formatPrice($bk['total_price']) ?></span>
      </div>
      <div class="pay-row">
        <span class="pl">Balance on day</span>
        <span class="pv"><?= formatPrice($bk['remaining_balance']) ?></span>
      </div>
      <div class="pay-row deposit-row" style="margin-top:var(--space-3);padding-top:var(--space-3);border-top:2px solid var(--color-border)">
        <span class="pl" style="font-weight:700;color:var(--color-text)">Deposit due now</span>
        <span class="pv"><?= formatPrice($bk['deposit_amount']) ?></span>
      </div>

      <p style="font-size:0.72rem;color:var(--color-text-muted);margin-top:var(--space-4);line-height:1.6">
        This deposit secures your appointment. The remaining balance of <?= formatPrice($bk['remaining_balance']) ?> is due on the day.
      </p>
    </div>

    <!-- Payment card -->
    <div class="pay-card">
      <div class="pay-summary-title">Pay Deposit — <?= formatPrice($bk['deposit_amount']) ?></div>

      <?php if ($error): ?>
        <div class="pay-error"><?= htmlspecialchars($error) ?></div>
      <?php endif; ?>

      <?php if ($waHold): ?>
        <!-- WhatsApp booking: confirm details + policies before paying -->
        <div id="wa-details" style="margin-bottom:var(--space-5)">
          <p style="font-family:var(--font-primary);font-weight:700;color:var(--color-deep-purple);margin:0 0 4px">Check your details</p>
          <p style="font-size:0.78rem;color:var(--color-text-muted);margin:0 0 10px">
            We're holding this time for you until <strong><?= date('g:ia', strtotime($waHold['expires_at'])) ?></strong>.
          </p>
          <label class="form-label" for="wa-name" style="font-size:0.75rem">Full name</label>
          <input class="form-control" id="wa-name" type="text" autocomplete="name" maxlength="120" value="<?= htmlspecialchars($bk['c_name']) ?>" style="margin-bottom:10px">
          <label class="form-label" for="wa-email" style="font-size:0.75rem">Email (for your confirmation and receipt)</label>
          <input class="form-control" id="wa-email" type="email" autocomplete="email" maxlength="190" value="<?= htmlspecialchars($bk['c_email']) ?>" style="margin-bottom:10px">
          <label class="form-label" style="font-size:0.75rem">Phone (from WhatsApp)</label>
          <div class="form-control" style="background:var(--color-bg-light,#F9EEF9);margin-bottom:12px"><?= htmlspecialchars($bk['c_phone'] ? substr(preg_replace('/\s+/', '', $bk['c_phone']), 0, 2) . '••• ••••' . substr(preg_replace('/\s+/', '', $bk['c_phone']), -2) : '—') ?></div>
          <label style="display:flex;gap:8px;align-items:flex-start;font-size:0.82rem;margin-bottom:8px;cursor:pointer">
            <input type="checkbox" id="wa-optin" style="accent-color:var(--color-primary);width:16px;height:16px;margin-top:2px">
            <span>Send me offers and news by email (optional)</span>
          </label>
          <label style="display:flex;gap:8px;align-items:flex-start;font-size:0.82rem;cursor:pointer">
            <input type="checkbox" id="wa-policy" style="accent-color:var(--color-primary);width:16px;height:16px;margin-top:2px">
            <span>I have read and agree to the <a href="/policies" target="_blank" rel="noopener">BraidedbyAGB policies</a>, including the late arrival policy. <strong>Required</strong></span>
          </label>
          <div id="wa-details-error" class="pay-error" style="display:none;margin:10px 0 0"></div>
        </div>
      <?php endif; ?>

      <?php if (in_array($allowed, ['stripe','both'])):
        $payFullAmt = (float)$bk['deposit_amount'] + (float)$bk['remaining_balance']; ?>
        <div id="pay-mode-choice" style="margin-bottom:var(--space-4)">
          <p style="font-family:var(--font-primary);font-weight:700;color:var(--color-deep-purple);margin:0 0 8px">How would you like to pay?</p>
          <button type="button" class="pm-opt on" data-mode="deposit" onclick="choosePayMode('deposit')">
            <span class="pm-amt"><?= formatPrice($bk['deposit_amount']) ?></span>
            <strong>Pay the deposit now</strong>
            Card, Apple Pay, PayPal<?= $allowed === 'both' ? ' or bank transfer' : '' ?>. <?= formatPrice($bk['remaining_balance']) ?> left to pay on the day.
          </button>
          <button type="button" class="pm-opt" data-mode="spread" id="pm-spread-btn" onclick="choosePayMode('spread')">
            <span class="pm-amt"><?= formatPrice($payFullAmt) ?></span>
            <strong>Spread the full price</strong>
            Interest-free instalments, nothing to pay on the day.
            <span class="pm-chips" id="pm-spread-chips"></span>
          </button>
        </div>
      <?php endif; ?>

      <?php if ($allowed === 'both'): ?>
        <!-- Tabs -->
        <div class="tab-row">
          <button type="button" class="tab-btn active" id="tab-stripe" onclick="switchTab('stripe')">💳 Card / PayPal / Klarna</button>
          <button type="button" class="tab-btn" id="tab-bank" onclick="switchTab('bank')">🏦 Bank Transfer</button>
        </div>
      <?php endif; ?>

      <!-- ── Stripe card pane ───────────────────────────── -->
      <?php if (in_array($allowed, ['stripe','both'])): ?>
      <div class="tab-pane <?= $defaultTab === 'stripe' ? 'active' : '' ?>" id="pane-stripe">
        <div id="stripe-payment-element"></div>
        <div id="stripe-error" class="pay-error" style="display:none"></div>
        <button type="button" id="stripe-pay-btn" class="btn btn-primary w-full btn-lg"
                onclick="handleStripePay()" style="justify-content:center">
          Pay <?= formatPrice($bk['deposit_amount']) ?> Securely
        </button>
        <div class="secure-note">🔒 Secured by Stripe · Your card details are never stored on our servers</div>
      </div>
      <?php endif; ?>

      <!-- ── Bank transfer pane ─────────────────────────── -->
      <?php if (in_array($allowed, ['bank_transfer','both'])): ?>
      <div class="tab-pane <?= $defaultTab === 'bank' ? 'active' : '' ?>" id="pane-bank">

        <?php
          $bankName = getSetting('bank_account_name',   'BraidedbyAGB');
          $bankSort = getSetting('bank_sort_code',       '');
          $bankAcc  = getSetting('bank_account_number',  '');
        ?>

        <p style="font-size:0.85rem;color:var(--color-text-muted);margin-bottom:var(--space-4);line-height:1.6">
          Please send your deposit to the account below. Use your booking reference as the payment reference so we can match it.
        </p>

        <div class="bank-detail-box">
          <div class="bank-detail-row"><span class="bdl">Bank:</span><span class="bdv"><?= htmlspecialchars($bankName) ?></span></div>
          <div class="bank-detail-row"><span class="bdl">Sort code:</span><span class="bdv"><?= htmlspecialchars($bankSort) ?></span></div>
          <?php if ($bankAcc): ?><div class="bank-detail-row"><span class="bdl">Account no:</span><span class="bdv"><?= htmlspecialchars($bankAcc) ?></span></div><?php endif; ?>
          <div class="bank-detail-row"><span class="bdl">Amount:</span><span class="bdv" style="color:var(--color-primary)"><?= formatPrice($bk['deposit_amount']) ?></span></div>
          <div class="bank-detail-row">
            <span class="bdl">Reference:</span>
            <span class="bdv" style="display:flex;align-items:center;gap:6px">
              <?= htmlspecialchars($bk['booking_ref']) ?>
              <button type="button" onclick="copyRef('<?= htmlspecialchars($bk['booking_ref']) ?>')"
                      style="font-size:0.7rem;background:none;border:1px solid var(--color-border);border-radius:4px;padding:2px 6px;cursor:pointer;color:var(--color-text-muted)"
                      id="copy-ref-btn">Copy</button>
            </span>
          </div>
        </div>

        <form method="POST" action="/pay?token=<?= htmlspecialchars(urlencode($token)) ?>"<?= $waHold ? ' onsubmit="return waFillBankForm(this)"' : '' ?>>
          <?php if ($waHold): ?>
          <input type="hidden" name="wa_name"><input type="hidden" name="wa_email">
          <input type="hidden" name="wa_optin"><input type="hidden" name="wa_policy">
          <?php endif; ?>
          <input type="hidden" name="pay_action" value="bank_transfer">
          <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
          <button type="submit" class="btn btn-primary w-full btn-lg" style="justify-content:center">
            I've Sent the Transfer
          </button>
        </form>

        <p style="font-size:0.72rem;color:var(--color-text-muted);text-align:center;margin-top:var(--space-3)">
          Your appointment is held while we await payment. We'll confirm via email once received.
        </p>
      </div>
      <?php endif; ?>

    </div>
  </div><!-- /pay-grid -->

<?php endif; ?>

</div><!-- /pay-wrap -->

<?php if (!isset($pageInvalid) && !$paid): ?>
<script>
// ── WhatsApp booking: details + policies (checked again on the server) ──
var WA_BOOKING = <?= $waHold ? 'true' : 'false' ?>;
function waDetails() {
  if (!WA_BOOKING) return {};
  var name = document.getElementById('wa-name').value.trim();
  var email = document.getElementById('wa-email').value.trim();
  var err = '';
  if (name.length < 2) err = 'Please enter your full name.';
  else if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) err = 'Please enter a valid email address.';
  else if (!document.getElementById('wa-policy').checked) err = 'Please tick to agree to our policies before paying.';
  var box = document.getElementById('wa-details-error');
  box.textContent = err; box.style.display = err ? '' : 'none';
  if (err) { document.getElementById('wa-details').scrollIntoView({ behavior: 'smooth', block: 'center' }); return null; }
  return { wa_name: name, wa_email: email, wa_optin: document.getElementById('wa-optin').checked ? 1 : 0, wa_policy: 1 };
}
function waFillBankForm(form) {
  var d = waDetails();
  if (!d) return false;
  form.wa_name.value = d.wa_name; form.wa_email.value = d.wa_email;
  form.wa_optin.value = d.wa_optin; form.wa_policy.value = d.wa_policy;
  return true;
}

// ── Tab switching ─────────────────────────────────────────
function switchTab(tab) {
  document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
  document.querySelectorAll('.tab-pane').forEach(p => p.classList.remove('active'));
  var btn = document.getElementById('tab-' + tab);
  var pane = document.getElementById('pane-' + tab);
  if (btn) btn.classList.add('active');
  if (pane) pane.classList.add('active');
}

// ── Copy reference ────────────────────────────────────────
function copyRef(text) {
  navigator.clipboard.writeText(text).then(function() {
    var btn = document.getElementById('copy-ref-btn');
    btn.textContent = 'Copied!';
    setTimeout(function() { btn.textContent = 'Copy'; }, 2000);
  });
}

<?php if (in_array($allowed ?? 'both', ['stripe','both'])): ?>
// ── Stripe Payment Element (Card, PayPal, Klarna, Clearpay) ──
// Two choices (owner-approved 23 Nov 2026): the deposit, or the full price
// spread with Klarna / Clearpay / PayPal. If Stripe refuses a set of
// instalment methods, smaller sets are tried, then the option is hidden.
var stripe = Stripe('<?= STRIPE_PUBLIC_KEY ?>');
var DEPOSIT_PENCE = <?= (int)round($bk['deposit_amount'] * 100) ?>;
var FULL_PENCE    = <?= (int)round(((float)$bk['deposit_amount'] + (float)$bk['remaining_balance']) * 100) ?>;
var DEPOSIT_LABEL = <?= json_encode(formatPrice($bk['deposit_amount'])) ?>;
var FULL_LABEL    = <?= json_encode(formatPrice((float)$bk['deposit_amount'] + (float)$bk['remaining_balance'])) ?>;
var BNPL_TYPES = ['klarna', 'afterpay_clearpay'];
var SPREAD_SETS = [['klarna','afterpay_clearpay','paypal'], ['klarna','afterpay_clearpay'], ['klarna','paypal'],
                   ['afterpay_clearpay','paypal'], ['klarna'], ['afterpay_clearpay'], ['paypal']];
var spreadIdx = 0, spreadUnavailable = false, payFull = false, payElements = null, payElement = null, elKey = null;

function spreadTypes() { return SPREAD_SETS[spreadIdx]; }
function payBtnLabel() { return payFull ? ('Continue — spread ' + FULL_LABEL) : ('Pay ' + DEPOSIT_LABEL + ' Securely'); }
function renderSpreadChips() {
  var full = FULL_PENCE / 100;
  var labels = { klarna: 'Klarna · 3 × £' + (full / 3).toFixed(2), afterpay_clearpay: 'Clearpay · 4 × £' + (full / 4).toFixed(2), paypal: 'PayPal Pay in 3' };
  var cls = { klarna: 'kl', afterpay_clearpay: 'cp', paypal: 'pp' };
  var el = document.getElementById('pm-spread-chips');
  if (el) el.innerHTML = spreadTypes().map(function (t) { return '<span class="pm-chip ' + cls[t] + '">' + labels[t] + '</span>'; }).join('');
}
function buildPayElement() {
  var key = payFull ? 'spread:' + spreadTypes().join(',') : 'deposit';
  if (payElements && elKey === key) return;
  if (payElement) { try { payElement.destroy(); } catch (e) {} }
  var opts = { mode: 'payment', amount: payFull ? FULL_PENCE : DEPOSIT_PENCE, currency: 'gbp', locale: 'en-GB' };
  if (payFull) opts.paymentMethodTypes = spreadTypes().slice();
  payElements = stripe.elements(opts);
  payElement = payElements.create('payment', { layout: 'tabs' });
  payElement.mount('#stripe-payment-element');
  elKey = key;
  payElement.on('change', function (e) {
    if (!payFull && !spreadUnavailable && e && e.value && BNPL_TYPES.indexOf(e.value.type) !== -1) choosePayMode('spread');
  });
  payElement.on('loaderror', function () {
    if (!payFull) return;
    if (spreadIdx < SPREAD_SETS.length - 1) { spreadIdx++; elKey = null; renderSpreadChips(); buildPayElement(); return; }
    spreadUnavailable = true;
    var sb = document.getElementById('pm-spread-btn'); if (sb) sb.style.display = 'none';
    choosePayMode('deposit');
  });
  var btn = document.getElementById('stripe-pay-btn'); if (btn) btn.textContent = payBtnLabel();
}
function choosePayMode(mode) {
  if (mode === 'spread' && spreadUnavailable) return;
  payFull = (mode === 'spread');
  document.querySelectorAll('#pay-mode-choice .pm-opt').forEach(function (b) { b.classList.toggle('on', (b.dataset.mode === 'spread') === payFull); });
  var bankTab = document.getElementById('tab-bank');
  if (bankTab) bankTab.style.display = payFull ? 'none' : '';
  if (payFull) switchTab('stripe');
  buildPayElement();
}
renderSpreadChips();
buildPayElement();

function handleStripePay() {
  var btn     = document.getElementById('stripe-pay-btn');
  var errorEl = document.getElementById('stripe-error');
  var waD     = waDetails();
  if (waD === null) return;
  btn.disabled = true;
  btn.textContent = 'Processing…';
  errorEl.style.display = 'none';

  // Step 1: validate the entered payment details
  payElements.submit().then(function(res) {
    if (res.error) throw new Error(res.error.message || 'Please check your payment details.');

    // Step 2: create the PaymentIntent server-side (booking already exists)
    return fetch('/api/pay-booking-intent', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(Object.assign({ token: '<?= htmlspecialchars($token) ?>', pay_mode: payFull ? 'full' : 'deposit', spread_types: payFull ? spreadTypes() : undefined }, waD))
    });
  })
  .then(function(r) { return r.json(); })
  .then(function(data) {
    if (data.error) throw new Error(data.error);

    // Step 3: confirm — cards inline, Klarna/Clearpay/PayPal redirect out
    var returnUrl = window.location.origin + '/booking/confirmation?ref=' + encodeURIComponent(data.ref);
    return stripe.confirmPayment({
      elements: payElements,
      clientSecret: data.client_secret,
      confirmParams: { return_url: returnUrl },
      redirect: 'if_required'
    }).then(function(result) {
      if (result.error) throw new Error(result.error.message);
      var url = '/booking/confirmation?ref=' + encodeURIComponent(data.ref);
      if (result.paymentIntent && result.paymentIntent.id) url += '&payment_intent=' + encodeURIComponent(result.paymentIntent.id);
      window.location.href = url;
    });
  })
  .catch(function(err) {
    errorEl.textContent = err.message || 'Payment failed. Please try again or use bank transfer.';
    errorEl.style.display = '';
    btn.disabled = false;
    btn.textContent = payBtnLabel();
  });
}
<?php endif; ?>
</script>
<?php endif; ?>

<?php
// (Legacy ?paid=1 block removed — Stripe JS now redirects directly to /booking/confirmation?ref=...)
?>

</body>
</html>
