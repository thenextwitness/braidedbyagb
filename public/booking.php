<?php
// ============================================================
// BraidedbyAGB — Booking Page
// FILE: /public/booking.php
// ============================================================
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/portal-auth.php';

$db = getDB();

// Prefill the payer contact details for a signed-in client, so returning
// clients never re-type their name, email and phone. Guests see empty fields.
portalResumeFromRemember();
$prefill = ['name' => '', 'email' => '', 'phone' => '', 'optin' => true];
if (isClient()) {
    $pc = $db->prepare("SELECT name, email, phone, email_optin FROM customers WHERE id = ?");
    $pc->execute([currentClientId()]);
    if ($row = $pc->fetch()) {
        $prefill = [
            'name'  => (string)$row['name'],
            'email' => (string)$row['email'],
            'phone' => (string)($row['phone'] ?? ''),
            'optin' => (int)$row['email_optin'] === 1,
        ];
    }
}

// Pre-select service from URL slug e.g. /booking/box-braids
$serviceSlug = sanitize($_GET['service'] ?? '');
$preselected = null;
if ($serviceSlug) {
    $stmt = $db->prepare("SELECT * FROM services WHERE slug = ? AND is_active = 1");
    $stmt->execute([$serviceSlug]);
    $preselected = $stmt->fetch();
    if (!$preselected && ($to = serviceSlugRedirect($db, $serviceSlug))) {
        $qs = $_GET; unset($qs['service']);
        header('Location: /booking/' . rawurlencode($to) . ($qs ? '?' . http_build_query($qs) : ''), true, 301);
        exit;
    }
}
// "Book again" prefill (?variant=&addons=): same option + add-ons as a past booking.
$rebookVariant = (int)($_GET['variant'] ?? 0);
$rebookAddons  = array_values(array_filter(array_map('intval', explode(',', (string)($_GET['addons'] ?? '')))));

// Fetch all active services with variants
$services = $db->query("
    SELECT s.id, s.name, s.slug, s.description, s.duration_mins, s.category, s.prep_notes, s.price_from,
           " . serviceImageSql('s') . " AS image_url, s.is_new,
           JSON_ARRAYAGG(
               JSON_OBJECT(
                   'id', sv.id,
                   'name', sv.variant_name,
                   'price', sv.price,
                   'duration', sv.duration_mins
               )
           ) as variants_json
    FROM services s
    LEFT JOIN service_variants sv ON sv.service_id = s.id
    WHERE s.is_active = 1
    GROUP BY s.id
    ORDER BY s.display_order ASC
")->fetchAll();

// Up to 2 approved reviews per service, shown in the service's details box
// (owner-approved merge of the Services page into booking: docs/mockups/2026-11-services-in-booking.png).
$svcReviews = [];
try {
    $rq = $db->query("SELECT r.service_id, r.rating, r.review_text, c.name
                      FROM reviews r JOIN customers c ON c.id = r.customer_id
                      WHERE r.status = 'approved' AND r.service_id IS NOT NULL AND r.review_type = 'service'
                      ORDER BY r.is_featured DESC, r.approved_at DESC, r.id DESC");
    foreach ($rq->fetchAll() as $r) {
        $sid = (int)$r['service_id'];
        if (count($svcReviews[$sid] ?? []) >= 2) continue;
        $parts = preg_split('/\s+/', trim((string)$r['name']));
        $who   = ($parts[0] ?? '') . (isset($parts[1]) && $parts[1] !== '' ? ' ' . mb_substr($parts[1], 0, 1) . '.' : '');
        $svcReviews[$sid][] = ['rating' => max(1, min(5, (int)$r['rating'])), 'text' => html_entity_decode((string)$r['review_text'], ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'name' => html_entity_decode($who, ENT_QUOTES | ENT_HTML5, 'UTF-8')];
    }
} catch (Throwable $e) { $svcReviews = []; }

// Card facts: lowest price and the time range across the options.
$svcFacts = function (array $svc, array $variants): array {
    $prices = array_map(fn($v) => (float)$v['price'], $variants);
    $durs   = array_values(array_filter(array_map(fn($v) => (int)$v['duration'], $variants)));
    if (!$durs && (int)$svc['duration_mins'] > 0) $durs = [(int)$svc['duration_mins']];
    $fmt = function (int $m): string { return rtrim(rtrim(number_format($m / 60, 1), '0'), '.'); };
    $time = '';
    if ($durs) {
        $lo = min($durs); $hi = max($durs);
        if ($lo === $hi) $time = $lo < 60 ? $lo . ' mins' : $fmt($lo) . ($lo === 60 ? ' hr' : ' hrs');
        else             $time = $fmt($lo) . '–' . $fmt($hi) . ' hrs';
    }
    return ['from' => $prices ? min($prices) : (float)$svc['price_from'], 'time' => $time];
};

// Which styles ask about extensions (Admin → Services). Separate query so the
// page never breaks if the column isn't there yet.
$extMap = [];
try { foreach ($db->query("SELECT id, offers_extensions FROM services")->fetchAll() as $r) $extMap[(int)$r['id']] = (int)$r['offers_extensions']; }
catch (Throwable $e) { $extMap = []; }

// Build JS-friendly services object
$servicesJs = [];
$cardFacts  = [];
foreach ($services as $svc) {
    $variants = json_decode($svc['variants_json'], true);
    // Filter out null variants (services with no variants)
    $variants = array_values(array_filter($variants ?? [], fn($v) => $v['id'] !== null));
    $cardFacts[$svc['id']] = $svcFacts($svc, $variants);
    $servicesJs[$svc['id']] = [
        'id'          => $svc['id'],
        'name'        => $svc['name'],
        'slug'        => $svc['slug'],
        'duration'    => $svc['duration_mins'],
        'price_from'  => $svc['price_from'],
        'prep_notes'  => $svc['prep_notes'],
        'description' => $svc['description'],
        'image'       => (string)($svc['image_url'] ?? ''),
        'category'    => (string)($svc['category'] ?? ''),
        'ext'         => (int)($extMap[(int)$svc['id']] ?? 1),
        'from'        => $cardFacts[$svc['id']]['from'],
        'time'        => $cardFacts[$svc['id']]['time'],
        'reviews'     => $svcReviews[(int)$svc['id']] ?? [],
        'variants'    => array_values($variants),
    ];
}

$stripePublicKey = STRIPE_PUBLIC_KEY;
$depositPct      = (int)getSetting('deposit_percent', '30');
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
  <title>Book an Appointment — BraidedbyAGB</title>
  <meta name="description" content="Book your African hair braiding appointment with BraidedbyAGB in Farnborough, UK.">
  <link rel="canonical" href="https://braidedbyagb.co.uk/booking">
  <meta property="og:type" content="website">
  <meta property="og:url" content="https://braidedbyagb.co.uk/booking">
  <meta property="og:title" content="Book an Appointment — BraidedbyAGB">
  <meta property="og:description" content="Book your African hair braiding appointment with BraidedbyAGB in Farnborough, UK.">
  <meta property="og:image" content="https://braidedbyagb.co.uk/assets/images/braidedbyagblogo.png">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;600;700;800;900&family=Lato:ital,wght@0,300;0,400;0,700;1,300&family=Cormorant+Garamond:ital,wght@1,600&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="/assets/css/brand.css">
<?php include __DIR__ . '/../includes/brand-styles.php'; ?>
  <link rel="stylesheet" href="/assets/css/global.css">
  <link rel="stylesheet" href="/assets/css/pages.css">
  <link rel="stylesheet" href="/assets/css/booking.css?v=<?= @filemtime(__DIR__ . '/../assets/css/booking.css') ?: 1 ?>">
  <script src="https://js.stripe.com/v3/"></script>
  <style>
    /* ── Custom Request Nudge (Step 1 bottom) ── */
    .custom-request-nudge {
      margin-top: var(--space-5);
      border: 1.5px dashed rgba(204,26,138,0.35);
      border-radius: 12px;
      background: linear-gradient(135deg, #fdf6ff 0%, #fff5fb 100%);
      overflow: hidden;
    }
    .crn-inner {
      display: flex;
      align-items: center;
      gap: var(--space-4);
      padding: var(--space-4) var(--space-5);
      flex-wrap: wrap;
    }
    .crn-icon {
      font-size: 1.6rem;
      flex-shrink: 0;
    }
    .crn-text {
      flex: 1;
      min-width: 180px;
    }
    .crn-text strong {
      display: block;
      font-family: var(--font-primary);
      font-weight: 800;
      font-size: 0.88rem;
      color: var(--color-primary-dark);
      margin-bottom: 3px;
    }
    .crn-text span {
      font-size: 0.78rem;
      color: var(--color-text-muted);
      line-height: 1.5;
    }
    .crn-btn {
      flex-shrink: 0;
      padding: 9px 18px;
      background: var(--color-primary);
      color: #fff;
      font-family: var(--font-primary);
      font-weight: 700;
      font-size: 0.75rem;
      letter-spacing: 0.04em;
      text-decoration: none;
      border-radius: 8px;
      white-space: nowrap;
      transition: background 0.2s, transform 0.15s;
    }
    .crn-btn:hover {
      background: var(--color-primary-dark);
      transform: translateY(-1px);
    }
    @media (max-width: 500px) {
      .crn-inner { flex-direction: column; align-items: flex-start; gap: var(--space-3); }
      .crn-btn   { width: 100%; text-align: center; }
    }

    /* ── Sidebar Custom Request Card ── */
    .booking-custom-cta {
      margin-top: var(--space-5);
      background: linear-gradient(135deg, #fdf6ff, #fff5fb);
      border: 1px solid rgba(204,26,138,0.2);
      border-radius: 12px;
      padding: var(--space-4) var(--space-5);
    }
    .bcc-eyebrow {
      font-family: var(--font-primary);
      font-size: 0.7rem;
      font-weight: 800;
      letter-spacing: 0.1em;
      color: var(--color-primary);
      margin: 0 0 var(--space-2);
    }
    .bcc-body {
      font-size: var(--text-sm);
      color: var(--color-text-muted);
      line-height: 1.55;
      margin: 0 0 var(--space-3);
    }
    /* Extensions request (owner-approved 11 Dec 2026, docs/mockups/2026-12-extensions-request.png) */
    .ext-card { border:2px solid var(--color-primary); border-radius:14px; padding:var(--space-4); margin-bottom:var(--space-5); background:#FFF7FC; }
    .ext-card h4 { font-family:var(--font-primary); font-size:var(--text-md); margin:0 0 4px; color:var(--color-text); }
    .ext-opts { display:flex; gap:8px; margin-top:10px; }
    .ext-opt { flex:1; border:2px solid var(--color-border,#E8D8EE); border-radius:10px; padding:10px 6px; font-weight:700; font-size:var(--text-sm); background:#fff; cursor:pointer; color:var(--color-text); }
    .ext-opt.on { border-color:var(--color-primary); background:var(--color-primary); color:#fff; }
    .ext-lbl { font-weight:700; font-size:var(--text-sm); margin:14px 0 6px; }
    .ext-chips { display:flex; flex-wrap:wrap; gap:6px; }
    .ext-chip { display:flex; align-items:center; gap:6px; border:1.5px solid var(--color-border,#E8D8EE); border-radius:20px; padding:5px 10px 5px 5px; font-size:var(--text-xs); background:#fff; cursor:pointer; color:var(--color-text); }
    .ext-chip i { width:16px; height:16px; border-radius:50%; display:inline-block; border:1px solid rgba(0,0,0,.15); }
    .ext-chip.on { border-color:var(--color-primary); background:#FCE4F3; font-weight:700; }
    .ext-note { background:#FFF4DB; border-left:4px solid #D4A017; border-radius:8px; padding:9px 10px; font-size:var(--text-xs); margin-top:12px; line-height:1.5; }
  </style>
<?php include __DIR__ . '/../includes/gtag.php'; ?>
</head>
<body>
<?php include __DIR__ . '/../includes/nav.php'; ?>

<main class="page-content" style="background:var(--color-bg-light)">

  <section class="page-hero bg-light" style="padding:50px 0 100px">
    <div class="page-hero-bg"></div>
    <div class="container">
      <div class="page-hero-content">
        <p class="section-label" style="justify-content:center;color:var(--color-gold)"><span>Farnborough, UK</span></p>
        <h1 class="page-hero-title">Book Your Appointment</h1>
        <p class="page-hero-subtitle">Secure your spot with a <?= $depositPct ?>% deposit. Simple, fast, confirmed.</p>
      </div>
    </div>
  </section>

  <?php if (!isClient()): ?>
  <!-- Returning-client sign-in nudge (skippable; guests just book) -->
  <div class="container" style="margin-bottom:var(--space-4)">
    <div style="max-width:760px;margin:0 auto;background:#F9EEF9;border:1px solid #E8D8EE;border-radius:10px;padding:12px 18px;display:flex;flex-wrap:wrap;align-items:center;gap:8px;justify-content:center;text-align:center;font-size:var(--text-sm)">
      <span style="color:var(--color-text-muted)">Booked with us before?</span>
      <a href="/login" style="color:var(--color-primary);font-weight:700;text-decoration:none">Sign in to autofill your details →</a>
    </div>
  </div>
  <?php endif; ?>

  <!-- Install-app link (hidden by pwa.js once installed) -->
  <div class="container" style="margin-bottom:var(--space-4);text-align:center">
    <a href="#" data-agb-install style="display:inline-flex;align-items:center;gap:6px;color:var(--color-primary);font-weight:700;text-decoration:none;font-size:var(--text-sm)">
      📲 Install our app for faster booking next time
    </a>
  </div>

  <!-- Progress Bar -->
  <div class="booking-progress-bar">
    <div class="container">
      <div class="booking-steps-nav">
        <div class="step-nav-item active" data-step="1">
          <span class="step-nav-num">1</span>
          <span class="step-nav-label">Service</span>
        </div>
        <div class="step-nav-divider"></div>
        <div class="step-nav-item" data-step="2">
          <span class="step-nav-num">2</span>
          <span class="step-nav-label">Date & Time</span>
        </div>
        <div class="step-nav-divider"></div>
        <div class="step-nav-item" data-step="3">
          <span class="step-nav-num">3</span>
          <span class="step-nav-label">Your Details</span>
        </div>
        <div class="step-nav-divider"></div>
        <div class="step-nav-item" data-step="4">
          <span class="step-nav-num">4</span>
          <span class="step-nav-label">Extras</span>
        </div>
        <div class="step-nav-divider"></div>
        <div class="step-nav-item" data-step="5">
          <span class="step-nav-num">5</span>
          <span class="step-nav-label">Payment</span>
        </div>
      </div>
    </div>
  </div>

  <div class="container">
    <div class="booking-layout">

      <!-- ════════════════════════════════════════════ -->
      <!-- MAIN BOOKING STEPS                          -->
      <!-- ════════════════════════════════════════════ -->
      <div class="booking-main">

        <!-- STEP 1: Choose Service -->
        <div class="booking-step active" id="step-1">
          <div class="booking-step-header">
            <span class="step-number">1</span>
            <h2 class="step-title">Choose Your Service</h2>
          </div>
          <?php $svcGroups = groupServicesByCategory($services); $catKey = fn($n) => 'c' . substr(md5(strtolower((string)$n)), 0, 8); ?>
          <p class="service-pick-hint">Choose a group, then tap a style to see photos, prices and details.</p>
          <!-- Category buttons (owner-approved 23 Nov 2026, docs/mockups/2026-11-booking-categories.png) -->
          <?php if (count($svcGroups) > 1): ?>
          <div class="cat-chips" role="tablist" aria-label="Service groups">
            <button type="button" class="cat-chip on" data-cat="all" role="tab" aria-selected="true">All styles</button>
            <?php foreach (array_keys($svcGroups) as $catName): ?>
            <button type="button" class="cat-chip" data-cat="<?= $catKey($catName) ?>" role="tab" aria-selected="false"><?= htmlspecialchars($catName) ?></button>
            <?php endforeach; ?>
          </div>
          <?php endif; ?>

          <?php foreach ($svcGroups as $catName => $catServices): ?>
          <div class="service-cat-group" data-cat="<?= $catKey($catName) ?>">
          <h3 class="service-category-title"><?= htmlspecialchars($catName) ?></h3>
          <div class="service-select-grid">
            <?php foreach ($catServices as $svc):
              $isActive = $preselected && $preselected['id'] == $svc['id'];
            ?>
            <?php $cf = $cardFacts[$svc['id']] ?? ['from' => (float)$svc['price_from'], 'time' => '']; ?>
            <button class="service-select-card <?= $isActive ? 'selected' : '' ?>"
                    data-service-id="<?= (int)$svc['id'] ?>">
              <?php if (!empty($svc['image_url'])): ?>
                <span class="service-select-photo"><img src="<?= htmlspecialchars($svc['image_url']) ?>" alt="<?= htmlspecialchars($svc['name']) ?>" loading="lazy"></span>
              <?php else: ?>
                <span class="service-select-photo is-empty" aria-hidden="true">BRAIDEDBYAGB</span>
              <?php endif; ?>
              <?php if (!empty($svc['is_new'])): ?><span class="service-select-new">New</span><?php endif; ?>
              <span class="service-select-text">
                <span class="service-select-name"><?= htmlspecialchars($svc['name']) ?></span>
                <span class="service-select-price">From £<?= number_format((float)$cf['from'], 0) ?><?php if ($cf['time']): ?> <span class="service-select-time">· <?= htmlspecialchars($cf['time']) ?></span><?php endif; ?></span>
              </span>
            </button>
            <?php endforeach; ?>
          </div>
          </div><!-- /.service-cat-group -->
          <?php endforeach; ?>

          <!-- The chosen service's details, options, add-ons and Continue. Kept here
               until a service is tapped, then moved to sit right under that
               service's row (placeServiceOptions), so nobody scrolls past the list. -->
          <div id="service-options-home"></div>
          <div id="service-options">
          <div class="svc-panel">
          <div class="svc-panel-photo" id="svc-panel-photo" style="display:none"><img id="svc-panel-img" alt=""></div>
          <div class="svc-panel-body">
          <div id="svc-panel-head" style="display:none">
            <h3 class="svc-panel-name" id="svc-panel-name"></h3>
            <div class="svc-panel-chips" id="svc-panel-chips"></div>
          </div>
          <!-- Service description (shown once a service is chosen) -->
          <div id="service-desc-box" style="display:none;margin-top:var(--space-4);padding:var(--space-4);background:var(--color-bg-light,#faf7fb);border-left:4px solid var(--color-primary);border-radius:0 var(--border-radius-lg,8px) var(--border-radius-lg,8px) 0">
            <p id="service-desc-text" style="margin:0;font-size:var(--text-sm);color:var(--color-text,#3a2540);line-height:1.6"></p>
          </div>

          <!-- Variant selector (shown once a service is chosen) -->
          <div class="variant-section" id="variant-section" style="display:none">
            <h4 class="variant-title">Select Your Option</h4>
            <div class="variant-grid" id="variant-grid"></div>
          </div>

          <!-- Long styles (longer than the normal day): one long day, or two days in a
               row for a fee (owner-approved 23 Nov 2026, docs/mockups/2026-11-long-two-day.png) -->
          <div class="long-choice" id="long-choice" style="display:none">
            <h4 class="variant-title" id="long-choice-title">This style takes a long time. How would you like it?</h4>
            <button type="button" class="long-opt" data-two-day="0" onclick="chooseLongMode(false)">
              <strong>One long day</strong>
              <span id="long-one-text">Start from 7:00am. We finish the same day and the day is all yours.</span>
            </button>
            <button type="button" class="long-opt" data-two-day="1" onclick="chooseLongMode(true)">
              <span class="long-fee" id="long-fee-badge">+ £30</span>
              <strong>Two days in a row</strong>
              <span id="long-two-text">Half the time each day, same start time both days.</span>
            </button>
          </div>

          <!-- Add-ons -->
          <div class="addons-section" id="addons-section" style="display:none">
            <h4 class="addon-title">Optional Add-ons</h4>
            <div id="addon-list"></div>
          </div>

          <!-- Prep notes (tap to open) and client reviews -->
          <details class="svc-more" id="prep-note-box" style="display:none">
            <summary>📋 Before your appointment</summary>
            <p id="prep-note-text"></p>
          </details>
          <div id="svc-reviews"></div>

          <button class="btn btn-primary btn-lg w-full" id="step1-next" disabled onclick="goToStep(2)">
            Continue to Date & Time →
          </button>
          </div><!-- /.svc-panel-body -->
          </div><!-- /.svc-panel -->
          </div><!-- /#service-options -->

          <!-- Custom request nudge -->
          <div class="custom-request-nudge">
            <div class="crn-inner">
              <span class="crn-icon">✨</span>
              <div class="crn-text">
                <strong>Can't find your style?</strong>
                <span>Describe your dream look and we'll create a personalised quote just for you.</span>
              </div>
              <a href="/custom-request" class="crn-btn">Request Custom Style →</a>
            </div>
          </div>
        </div>


        <!-- STEP 2: Choose Date & Time -->
        <div class="booking-step" id="step-2">
          <div class="booking-step-header">
            <span class="step-number">2</span>
            <h2 class="step-title">Choose Date & Time</h2>
          </div>

          <!-- Mini calendar -->
          <div class="calendar-nav">
            <button class="cal-nav-btn" id="cal-prev">←</button>
            <h3 class="cal-month-title" id="cal-month-label"></h3>
            <button class="cal-nav-btn" id="cal-next">→</button>
          </div>
          <div class="calendar-grid" id="calendar-grid"></div>

          <!-- Time slots -->
          <div id="time-slots-section" style="display:none">
            <h4 class="time-slots-title">Available Times — <span id="selected-date-label"></span></h4>
            <div class="time-slots-grid" id="time-slots-grid">
              <p style="color:var(--color-text-muted);font-size:var(--text-sm)">Loading available times...</p>
            </div>
          </div>
          <input type="hidden" id="booking-date" name="date">
          <input type="hidden" id="booking-time" name="time">

          <div style="display:flex;gap:var(--space-4);margin-top:var(--space-6)">
            <button class="btn btn-outline-primary" onclick="goToStep(1)">← Back</button>
            <button class="btn btn-primary btn-lg flex-1" id="step2-next" disabled onclick="goToStep(3)">
              Continue to Your Details →
            </button>
          </div>
        </div>


        <!-- STEP 3: Your Details -->
        <div class="booking-step" id="step-3">
          <div class="booking-step-header">
            <span class="step-number">3</span>
            <h2 class="step-title">Your Details</h2>
          </div>

          <!-- Who is this appointment for? (per appointment) -->
          <div class="form-group">
            <label class="form-label" for="guest-name">Who is this appointment for? *</label>
            <input class="form-control" type="text" id="guest-name" placeholder="e.g. Myself, or Sarah (my daughter)" required>
            <span class="field-error">Please tell us who this appointment is for.</span>
            <span style="font-size:var(--text-xs);color:var(--color-text-muted);display:block;margin-top:4px">
              Booking for someone else too? Add their appointment to your cart, and pay one deposit at the end.
            </span>
          </div>

          <!-- Payer contact details — collected once for the whole booking -->
          <div id="payer-contact-block">
            <div class="form-row">
              <div class="form-group">
                <label class="form-label" for="client-name">Full Name *</label>
                <input class="form-control" type="text" id="client-name" placeholder="Your full name" required
                       value="<?= htmlspecialchars($prefill['name']) ?>">
                <span class="field-error">Please enter your name.</span>
              </div>
              <div class="form-group">
                <label class="form-label" for="client-phone">Phone Number *</label>
                <input class="form-control" type="tel" id="client-phone" placeholder="07700 000000" required
                       value="<?= htmlspecialchars($prefill['phone']) ?>">
                <span class="field-error">Please enter your phone number.</span>
              </div>
            </div>

            <div class="form-group">
              <label class="form-label" for="client-email">Email Address *</label>
              <input class="form-control" type="email" id="client-email" placeholder="your@email.com" required
                     value="<?= htmlspecialchars($prefill['email']) ?>">
              <span class="field-error">Please enter a valid email.</span>
            </div>

            <div class="form-group">
              <label style="display:flex;align-items:center;gap:var(--space-3);cursor:pointer">
                <input type="checkbox" id="email-optin" <?= $prefill['optin'] ? 'checked' : '' ?> style="accent-color:var(--color-primary);width:16px;height:16px">
                <span style="font-size:var(--text-sm);color:var(--color-text-muted)">
                  Send me offers, rebooking reminders and news by email. (You'll always get emails about your bookings, whatever you choose.)
                </span>
              </label>
            </div>
          </div>

          <!-- Shown for 2nd+ appointments instead of the contact block -->
          <div id="payer-locked-note" style="display:none;font-size:var(--text-sm);color:var(--color-text-muted);background:var(--color-bg-light);border-radius:8px;padding:var(--space-3) var(--space-4);margin-bottom:var(--space-4)">
            Booking under <strong id="payer-locked-name"></strong>. All appointments share one confirmation and one combined deposit.
          </div>

          <div class="form-group">
            <label class="form-label" for="client-notes">Additional Notes for this appointment (Optional)</label>
            <textarea class="form-control" id="client-notes" rows="3"
                      placeholder="Hair length, specific style preferences, any allergies..."></textarea>
          </div>

          <!-- Media consent (per appointment) -->
          <div class="form-group">
            <label class="form-label">📸 Photos &amp; videos</label>
            <p style="font-size:var(--text-xs);color:var(--color-text-muted);margin:0 0 var(--space-3)">
              We love sharing our work on social media. Are you happy for us to take photos/videos during or after this appointment?
            </p>
            <div class="media-consent-options" style="display:flex;flex-direction:column;gap:var(--space-2)">
              <label style="display:flex;align-items:center;gap:var(--space-3);cursor:pointer;font-size:var(--text-sm)">
                <input type="radio" name="media-consent" value="hair_face" style="accent-color:var(--color-primary);width:16px;height:16px"> Yes — hair &amp; me (my face may be shown)
              </label>
              <label style="display:flex;align-items:center;gap:var(--space-3);cursor:pointer;font-size:var(--text-sm)">
                <input type="radio" name="media-consent" value="hair" style="accent-color:var(--color-primary);width:16px;height:16px"> Yes — hair only (no face)
              </label>
              <label style="display:flex;align-items:center;gap:var(--space-3);cursor:pointer;font-size:var(--text-sm)">
                <input type="radio" name="media-consent" value="none" checked style="accent-color:var(--color-primary);width:16px;height:16px"> No, please don't
              </label>
            </div>
          </div>

          <div style="display:flex;gap:var(--space-4);margin-top:var(--space-6)">
            <button class="btn btn-outline-primary" onclick="goToStep(2)">← Back</button>
            <button class="btn btn-primary btn-lg flex-1" onclick="validateStep3()">
              Continue to Extras →
            </button>
          </div>
        </div>


        <!-- STEP 4: Extras (extensions request) -->
        <div class="booking-step" id="step-4">
          <div class="booking-step-header">
            <span class="step-number">4</span>
            <h2 class="step-title">Complete Your Look</h2>
          </div>

          <div class="ext-card" id="ext-card">
            <h4>Extensions</h4>
            <p style="margin:0;color:var(--color-text-muted);font-size:var(--text-sm)">Our prices are labour only. Would you like me to provide your extensions?</p>
            <div class="ext-opts">
              <button type="button" class="ext-opt on" id="ext-no"  onclick="setExtRequested(false)">No, I'll bring my own</button>
              <button type="button" class="ext-opt"    id="ext-yes" onclick="setExtRequested(true)">Yes, please provide</button>
            </div>
            <div id="ext-details" style="display:none">
              <p class="ext-lbl">Colour(s), pick up to 2 for a mix</p>
              <div class="ext-chips" id="ext-chips">
                <?php foreach (EXT_COLOURS as $ck => [$cl, $chex]):
                  $bg = $ck === 'ombre' ? 'linear-gradient(90deg,#1d1612,#b9793a)' : ($chex ?: '#fff'); ?>
                <button type="button" class="ext-chip" data-colour="<?= htmlspecialchars($ck) ?>" onclick="toggleExtColour(this)"><i style="background:<?= $bg ?>"></i><?= htmlspecialchars($cl) ?></button>
                <?php endforeach; ?>
              </div>
              <p class="ext-lbl">Anything else? (length, texture, mix)</p>
              <textarea class="form-control" id="ext-notes" rows="2" maxlength="500" placeholder="e.g. bum length, 1B with 27 peekaboo" oninput="draft.ext.notes = this.value"></textarea>
              <div class="ext-note">💳 I'll confirm the extension cost after you book. It must be <strong>paid in full before your appointment</strong>. You'll get a payment link by email.</div>
            </div>
          </div>

          <div style="display:flex;gap:var(--space-4);margin-top:var(--space-6)">
            <button class="btn btn-outline-primary" onclick="goToStep(3)">← Back</button>
            <button class="btn btn-primary btn-lg flex-1" onclick="addToCart()">
              Add to Cart →
            </button>
          </div>
        </div>


        <!-- STEP 5: Review & Pay -->
        <div class="booking-step" id="step-5">
          <div class="booking-step-header">
            <span class="step-number">5</span>
            <h2 class="step-title">Review & Pay</h2>
          </div>

          <!-- Add another appointment -->
          <button class="btn btn-outline-primary w-full" style="margin-bottom:var(--space-5)" onclick="addAnotherPerson()">
            ＋ Add another appointment to cart
          </button>

          <!-- Where? Salon vs Home service -->
          <div class="location-section" style="margin-bottom:var(--space-5)">
            <h4 style="margin:0 0 var(--space-3);color:var(--color-deep-purple);font-size:var(--text-md)">Where would you like your appointment?</h4>
            <div class="location-tabs" style="display:flex;gap:var(--space-3);flex-wrap:wrap">
              <button type="button" class="location-tab active" id="loc-salon" onclick="selectLocationType('salon')"
                      style="flex:1;min-width:140px;padding:var(--space-4);border:2px solid var(--color-primary);border-radius:var(--border-radius-lg,8px);background:var(--color-primary);color:#fff;cursor:pointer;font-weight:600">
                🏠 At the salon<br><span style="font-weight:400;font-size:var(--text-xs)">Farnborough — free</span>
              </button>
              <button type="button" class="location-tab" id="loc-home" onclick="selectLocationType('home')"
                      style="flex:1;min-width:140px;padding:var(--space-4);border:2px solid var(--color-border,#E8D8EE);border-radius:var(--border-radius-lg,8px);background:#fff;color:var(--color-text);cursor:pointer;font-weight:600">
                🚗 Home service<br><span id="home-tab-note" style="font-weight:400;font-size:var(--text-xs);color:var(--color-text-muted)">Bookings £<span id="home-min-label"></span>+</span>
              </button>
            </div>

            <!-- Home service details (shown when Home is chosen) -->
            <div id="home-service-details" style="display:none;margin-top:var(--space-4);padding:var(--space-4);background:var(--color-bg-light,#faf7fb);border-radius:var(--border-radius-lg,8px)">
              <div class="form-group">
                <label class="form-label" for="travel-area">Your area *</label>
                <select class="form-control" id="travel-area" onchange="onTravelAreaChange()">
                  <option value="">Select your area…</option>
                </select>
              </div>
              <div class="form-group">
                <label class="form-label" for="service-address">Full address (incl. postcode) *</label>
                <textarea class="form-control" id="service-address" rows="3" placeholder="House number and street, town, postcode" oninput="updatePayButtonState()"></textarea>
                <span style="font-size:var(--text-xs);color:var(--color-text-muted);display:block;margin-top:4px">
                  The travel fee is paid in full now, on top of your deposit.
                </span>
              </div>
            </div>
          </div>

          <!-- Booking summary review (cart) -->
          <div class="booking-review-table" id="booking-review-table"></div>

          <!-- Gift voucher (owner-approved 13 Dec 2026, docs/mockups/2026-12-gift-voucher.png) -->
          <div id="voucher-box" style="border:1px dashed var(--color-border);border-radius:var(--border-radius-lg);padding:12px 14px;margin-bottom:var(--space-4)">
            <button type="button" id="voucher-toggle" onclick="document.getElementById('voucher-form').style.display='';this.style.display='none'" style="background:none;border:0;padding:0;color:var(--color-primary);font-weight:700;cursor:pointer;font-size:var(--text-sm)">🎁 Have a gift voucher? Enter the code</button>
            <div id="voucher-form" style="display:none">
              <label class="form-label" for="voucher-code" style="margin-bottom:6px">Gift voucher code</label>
              <div style="display:flex;gap:8px">
                <input class="form-control" id="voucher-code" placeholder="AGB-XXXX-XXXX" autocomplete="off" autocapitalize="characters" style="flex:1;min-width:0;text-transform:uppercase;letter-spacing:.08em">
                <button type="button" class="btn btn-primary" id="voucher-apply-btn" onclick="applyVoucher()" style="padding:10px 16px">Apply</button>
              </div>
            </div>
            <div id="voucher-applied" style="display:none;align-items:center;justify-content:space-between;gap:8px;font-size:var(--text-sm);color:#166534">
              <span id="voucher-applied-text"></span>
              <button type="button" onclick="removeVoucher()" style="background:none;border:0;color:var(--color-text-muted);text-decoration:underline;cursor:pointer;font-size:var(--text-xs)">Remove</button>
            </div>
            <div id="voucher-err" style="display:none;color:var(--color-error,#c0392b);font-size:var(--text-sm);margin-top:6px"></div>
          </div>

          <!-- Policy checkbox — MUST tick before paying -->
          <div class="policy-checkbox" style="margin:var(--space-6) 0">
            <input type="checkbox" id="policy-checkbox">
            <label for="policy-checkbox">
              I have read and agree to the <a href="/policies" target="_blank">BraidedbyAGB policies</a>.
              Deposit non-refundable (can move to a new date once, with 48+ hours' notice) · £20 fee if 20+ mins late · prices are labour only.
            </label>
          </div>

          <!-- Deposit now, or spread the full price (owner-approved 23 Nov 2026,
               docs/mockups/2026-11-spread-full-price.png) -->
          <div class="long-choice pay-mode" id="pay-mode-choice">
            <h4 class="variant-title">How would you like to pay?</h4>
            <button type="button" class="long-opt on" data-mode="deposit" onclick="choosePayMode('deposit')">
              <span class="long-fee" id="pm-deposit-amt"></span>
              <strong>Pay the deposit now</strong>
              <span id="pm-deposit-text">Card, Apple Pay, PayPal or bank transfer.</span>
            </button>
            <button type="button" class="long-opt" data-mode="spread" id="pm-spread-btn" onclick="choosePayMode('spread')">
              <span class="long-fee" id="pm-spread-amt"></span>
              <strong>Spread the full price</strong>
              <span>Interest-free instalments, nothing to pay on the day.</span>
              <span class="pm-chips" id="pm-spread-chips"></span>
            </button>
          </div>

          <!-- Payment method tabs -->
          <div class="payment-tabs">
            <button class="payment-tab active" data-method="stripe" onclick="selectPaymentMethod('stripe', this)">
              💳 Card / PayPal / Klarna
            </button>
            <button class="payment-tab" data-method="bank_transfer" onclick="selectPaymentMethod('bank_transfer', this)">
              🏦 Bank Transfer
            </button>
          </div>

          <!-- Stripe payment section (Card, PayPal, Klarna, Clearpay via Payment Element) -->
          <div id="stripe-section">
            <div class="stripe-card-wrap">
              <label class="form-label">Payment Details</label>
              <div id="stripe-payment-element"></div>
              <div id="stripe-card-errors" class="stripe-error" role="alert"></div>
              <!-- Shown when Klarna/Clearpay is chosen: pay-in-3 covers the full price -->
              <div id="bnpl-note" style="display:none;margin-top:var(--space-3);padding:var(--space-3) var(--space-4);background:#f0fdf4;border:1px solid #86efac;border-radius:var(--radius-md,8px);font-size:var(--text-sm);color:#166534"></div>
            </div>
            <button class="btn btn-gold btn-lg w-full" id="stripe-pay-btn" disabled onclick="submitStripePayment()">Pay Deposit</button>
          </div>

          <!-- Everything due now is covered by a gift voucher: no payment needed -->
          <div id="voucher-only-section" style="display:none">
            <p style="background:#f0fdf4;border:1px solid #86efac;border-radius:8px;padding:10px 12px;color:#166534;font-size:var(--text-sm)">✓ Your gift voucher covers everything due today. Nothing to pay now.</p>
            <button class="btn btn-primary btn-lg w-full" id="voucher-confirm-btn" disabled onclick="submitVoucherOnly()">Confirm booking</button>
          </div>

          <!-- Bank transfer section -->
          <div id="bank-transfer-section" style="display:none">
            <div class="bank-transfer-box" id="bank-details-box">
              <!-- Populated by PHP via JS -->
            </div>
            <div class="policy-checkbox" style="margin:var(--space-4) 0">
              <input type="checkbox" id="bank-confirm-checkbox">
              <label for="bank-confirm-checkbox">
                I will transfer the deposit amount of <strong id="bank-deposit-label"></strong> within <strong>24 hours</strong>.
                I understand my booking will be automatically cancelled if payment is not received.
              </label>
            </div>
            <button class="btn btn-primary btn-lg w-full" id="bank-submit-btn" disabled onclick="submitBankTransfer()">
              Confirm Bank Transfer Booking
            </button>
          </div>

          <div style="display:flex;gap:var(--space-4);margin-top:var(--space-6)">
            <button class="btn btn-outline-primary" onclick="goToStep(4)">← Back</button>
          </div>
        </div>

      </div><!-- /booking-main -->


      <!-- ════════════════════════════════════════════ -->
      <!-- BOOKING SUMMARY SIDEBAR                     -->
      <!-- ════════════════════════════════════════════ -->
      <aside class="booking-sidebar">
        <div class="booking-summary">
          <div class="booking-summary-header">Your Booking Summary</div>
          <div class="booking-summary-body">

            <!-- Cart items (appointments already added) -->
            <div id="cart-items"></div>

            <!-- Current appointment being configured (draft) -->
            <div id="draft-summary">
              <div class="summary-row">
                <span class="label">Service</span>
                <span class="value" id="sum-service">—</span>
              </div>
              <div class="summary-row">
                <span class="label">Option</span>
                <span class="value" id="sum-variant">—</span>
              </div>
              <div class="summary-row">
                <span class="label">For</span>
                <span class="value" id="sum-guest">—</span>
              </div>
              <div class="summary-row">
                <span class="label">Date</span>
                <span class="value" id="sum-date">—</span>
              </div>
              <div class="summary-row">
                <span class="label">Time</span>
                <span class="value" id="sum-time">—</span>
              </div>
              <div class="summary-row" id="sum-day2-row" style="display:none">
                <span class="label">Day 2</span>
                <span class="value" id="sum-day2">—</span>
              </div>
              <div class="summary-row" id="sum-twoday-row" style="display:none">
                <span class="label">Two-day appointment</span>
                <span class="value" id="sum-twoday">—</span>
              </div>
              <div class="summary-row" id="sum-bh-row" style="display:none">
                <span class="label" id="sum-bh-label">Bank holiday fee</span>
                <span class="value" id="sum-bh">—</span>
              </div>
              <div class="summary-row" id="sum-addons-row" style="display:none">
                <span class="label">Add-ons</span>
                <span class="value" id="sum-addons">—</span>
              </div>
            </div>

            <div class="summary-row total">
              <span class="label" id="sum-total-label">Total Price</span>
              <span class="value" id="sum-total">—</span>
            </div>
            <div class="summary-row deposit">
              <span class="label">Deposit Due (<?= $depositPct ?>%)</span>
              <span class="value" id="sum-deposit">—</span>
            </div>
            <div class="summary-row">
              <span class="label">Balance on Day</span>
              <span class="value" id="sum-balance">—</span>
            </div>
          </div>
        </div>

        <!-- Trust signals -->
        <div class="booking-trust">
          <div class="trust-item">
            <span>🔒</span>
            <span>Secure payment via Stripe</span>
          </div>
          <div class="trust-item">
            <span>✓</span>
            <span>Instant email confirmation</span>
          </div>
          <div class="trust-item">
            <span>⏰</span>
            <span>24hr & 2hr reminders sent</span>
          </div>
          <div class="trust-item">
            <span>💬</span>
            <span>WhatsApp support always available</span>
          </div>
        </div>

        <!-- Custom request CTA -->
        <div class="booking-custom-cta">
          <p class="bcc-eyebrow">✨ Don't see your style?</p>
          <p class="bcc-body">Looking for something bespoke? Describe your dream look and we'll quote you personally.</p>
          <a href="/custom-request" class="btn btn-outline-primary w-full" style="margin-bottom:var(--space-3)">
            Request a Custom Style
          </a>
        </div>

        <!-- Need help -->
        <div style="margin-top:var(--space-5);text-align:center">
          <p style="font-size:var(--text-sm);color:var(--color-text-muted);margin-bottom:var(--space-3)">Questions? Get in touch:</p>
          <a href="<?= waUrl() ?>" class="btn btn-outline-primary w-full" target="_blank" rel="noopener">
            💬 WhatsApp Us
          </a>
        </div>
      </aside>

    </div><!-- /booking-layout -->
  </div>

</main>

<?php include __DIR__ . '/../includes/footer.php'; ?>

<script>
// ═══════════════════════════════════════════════════════════
// BOOKING JAVASCRIPT
// ═══════════════════════════════════════════════════════════

// All services data from PHP
const SERVICES    = <?= json_encode($servicesJs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const DEPOSIT_PCT = <?= $depositPct ?>;
// Long styles (owner-approved 23 Nov 2026): longer than the normal day = one long day or two days in a row.
const NORMAL_DAY_MINS = <?= (int) normalDayMins() ?>;
const TWO_DAY_FEE     = <?= json_encode(twoDayFee()) ?>;
// Bank holidays (England & Wales) for this year and the next two, and the fee added on them.
const BANK_HOLIDAYS    = <?= json_encode((function () { $y = (int)date('Y'); return ukBankHolidays($y) + ukBankHolidays($y + 1) + ukBankHolidays($y + 2); })()) ?>;
const BANK_HOLIDAY_FEE = <?= json_encode(bankHolidayFee()) ?>;
function bankHolidayFeeFor(it) {
  if (!it || !it.date) return 0;
  if (BANK_HOLIDAYS[it.date] || (it.twoDay && it.day2Date && BANK_HOLIDAYS[it.day2Date])) return Number(BANK_HOLIDAY_FEE) || 0;
  return 0;
}
const LONG_DAY_START  = <?= json_encode(date('g:ia', strtotime('2000-01-01 ' . longDayWindow()['start']))) ?>;
const STRIPE_KEY  = '<?= $stripePublicKey ?>';
const BANK_NAME   = '<?= htmlspecialchars(getSetting('bank_account_name', 'BraidedbyAGB')) ?>';
const BANK_SORT   = '<?= htmlspecialchars(getSetting('bank_sort_code', 'XX-XX-XX')) ?>';
const BANK_ACC    = '<?= htmlspecialchars(getSetting('bank_account_number', 'XXXXXXXX')) ?>';

// Home-service (mobile) config — editable via settings
const HOME_SERVICE_MIN = <?= (float)getSetting('home_service_min', '70') ?>;
const TRAVEL_FEES = <?= json_encode([
  ['key' => 'farnborough',         'label' => 'Farnborough',           'fee' => (float)getSetting('travel_fee_farnborough', '25')],
  ['key' => 'camberley_aldershot', 'label' => 'Camberley / Aldershot', 'fee' => (float)getSetting('travel_fee_camberley_aldershot', '30')],
  ['key' => 'further',             'label' => 'Further locations',     'fee' => (float)getSetting('travel_fee_further', '45')],
]) ?>;

// ═══ State: payer + cart + draft (current appointment) ═══
// The draft is the appointment currently being configured. When the customer
// taps "Add to Cart" it is pushed into `cart`. Contact details belong to the
// `payer` and are collected once. One combined deposit is paid for the whole cart.
function freshDraft() {
  return {
    serviceId: null, variantId: null, serviceName: '', variantName: '',
    servicePrice: 0, durationMins: 0,
    isLong: false, twoDay: false, twoDayFee: 0, day2Date: '',
    addons: [], date: '', time: '', guestName: '', notes: '',
    mediaConsent: 'none',
    ext: { req: false, colours: [], notes: '' },
  };
}

// ── Extensions request (step 4) ──────────────────────────
function renderExtCard() {
  if (!draft.ext) draft.ext = { req: false, colours: [], notes: '' };
  // Only styles that use extensions ask (Admin → Services → "Ask about extensions").
  const svc = SERVICES[draft.serviceId];
  const offered = !svc || Number(svc.ext) !== 0;
  document.getElementById('ext-card').style.display = offered ? '' : 'none';
  if (!offered) { draft.ext = { req: false, colours: [], notes: '' }; return; }
  document.getElementById('ext-no').classList.toggle('on', !draft.ext.req);
  document.getElementById('ext-yes').classList.toggle('on', !!draft.ext.req);
  document.getElementById('ext-details').style.display = draft.ext.req ? '' : 'none';
  document.querySelectorAll('#ext-chips .ext-chip').forEach(c => c.classList.toggle('on', draft.ext.colours.includes(c.dataset.colour)));
  document.getElementById('ext-notes').value = draft.ext.notes || '';
}
function setExtRequested(yes) { draft.ext.req = !!yes; renderExtCard(); }
function toggleExtColour(btn) {
  const k = btn.dataset.colour, list = draft.ext.colours, i = list.indexOf(k);
  if (i >= 0) list.splice(i, 1);
  else { if (list.length >= 2) list.shift(); list.push(k); }
  renderExtCard();
}
function extSummary(it) {
  if (!it.ext || !it.ext.req) return '';
  const names = (it.ext.colours || []).map(k => { const c = document.querySelector('#ext-chips [data-colour="' + k + '"]'); return c ? c.textContent.trim() : k; });
  return 'Extensions: ' + (names.length ? names.join(' + ') : 'colour to confirm') + ' (priced after booking)';
}
let draft = freshDraft();
let cart  = [];     // committed appointments (array of draft snapshots)
let payer = { name: '', email: '', phone: '', emailOptin: true, set: false };
let paymentMethod = 'stripe';

<?php if ($preselected): ?>
draft.serviceId = <?= $preselected['id'] ?>;
<?php endif; ?>

// ── Step navigation ─────────────────────────────────────
function goToStep(n) {
  document.querySelectorAll('.booking-step').forEach(s => s.classList.remove('active'));
  document.getElementById('step-' + n).classList.add('active');
  document.querySelectorAll('.step-nav-item').forEach((item, i) => {
    item.classList.toggle('active',   i < n);
    item.classList.toggle('complete', i < n - 1);
  });
  window.scrollTo({ top: 0, behavior: 'smooth' });
  if (n === 2) initCalendar();
  if (n === 3) showStep3PayerState();
  if (n === 4) renderExtCard();
  if (n === 5) renderPaymentStep();
}

// ── Service selection ────────────────────────────────────
document.querySelectorAll('.service-select-card').forEach(card => {
  card.addEventListener('click', function() {
    document.querySelectorAll('.service-select-card').forEach(c => c.classList.remove('selected'));
    this.classList.add('selected');
    selectService(parseInt(this.dataset.serviceId));
    placeServiceOptions(this, true);
  });
});

// ── Category buttons: show one group of styles at a time ("All styles" = every group).
function showServiceGroup(cat) {
  document.querySelectorAll('.cat-chip').forEach(b => {
    const on = b.dataset.cat === cat;
    b.classList.toggle('on', on);
    b.setAttribute('aria-selected', on ? 'true' : 'false');
  });
  document.querySelectorAll('.service-cat-group').forEach(g => {
    g.style.display = (cat === 'all' || g.dataset.cat === cat) ? '' : 'none';
  });
  // The open details box follows its service; if that service is now hidden, close it.
  const sel = document.querySelector('.service-select-card.selected');
  if (sel && sel.offsetParent === null) unplaceServiceOptions();
  else if (sel) placeServiceOptions(sel, false);
}
document.querySelectorAll('.cat-chip').forEach(b => b.addEventListener('click', () => {
  showServiceGroup(b.dataset.cat);
  const chips = document.querySelector('.cat-chips');
  if (chips) window.scrollTo({ top: chips.getBoundingClientRect().top + window.scrollY - 90, behavior: 'smooth' });
}));

// Open the chosen service's options right under its row (after the last card on
// the same line), instead of under the whole list. Re-placed if the screen is
// resized/rotated (rows change), and sent back home when the draft is reset.
function placeServiceOptions(card, scroll) {
  const panel = document.getElementById('service-options');
  if (!panel || !card) return;
  let last = card;
  for (let n = card.nextElementSibling; n && n.classList.contains('service-select-card'); n = n.nextElementSibling) {
    if (n.offsetTop !== card.offsetTop) break;
    last = n;
  }
  if (last.nextElementSibling !== panel) last.after(panel);
  panel.classList.add('in-grid');
  if (scroll) {
    const top = card.getBoundingClientRect().top + window.scrollY - 90;   // keep the chosen service in view above it
    window.scrollTo({ top: top, behavior: 'smooth' });
  }
}
function unplaceServiceOptions() {
  const panel = document.getElementById('service-options');
  const home  = document.getElementById('service-options-home');
  if (panel && home && home.nextElementSibling !== panel) home.after(panel);
  if (panel) panel.classList.remove('in-grid');
}
let placeOptionsTimer = null;
window.addEventListener('resize', () => {
  clearTimeout(placeOptionsTimer);
  placeOptionsTimer = setTimeout(() => {
    const sel = document.querySelector('.service-select-card.selected');
    if (sel) placeServiceOptions(sel, false);
  }, 150);
});

// "Book again": add-ons to tick once the chosen service's add-ons load (used once).
let pendingRebookAddons = <?= json_encode($rebookAddons) ?>;
<?php if ($preselected): ?>
// Pre-select service from URL (and, for "Book again", the same option)
window.addEventListener('DOMContentLoaded', () => {
  const preCard = document.querySelector('.service-select-card.selected');
  const preGroup = preCard ? preCard.closest('.service-cat-group') : null;
  if (preGroup) showServiceGroup(preGroup.dataset.cat);   // open the style's own group
  selectService(<?= (int)$preselected['id'] ?>);
  placeServiceOptions(document.querySelector('.service-select-card.selected'), false);
  const rebookVariant = <?= (int)$rebookVariant ?>;
  if (rebookVariant) {
    const vb = document.querySelector('.variant-btn[data-variant-id="' + rebookVariant + '"]');
    if (vb) vb.click();
  }
});
<?php endif; ?>

// ── Long styles: one long day or two days in a row ──────
function fmtHoursText(m) {
  const h = m / 60;
  return (Math.round(h * 2) / 2).toString().replace('.5', '½') + ' hours';
}
function updateLongChoice() {
  const box  = document.getElementById('long-choice');
  const mins = parseInt(draft.durationMins) || 0;
  draft.isLong = mins > NORMAL_DAY_MINS;
  draft.twoDay = false; draft.twoDayFee = 0; draft.day2Date = '';
  if (!box) return;
  if (!draft.isLong) { box.style.display = 'none'; return; }
  const half = Math.ceil(mins / 2);
  document.getElementById('long-choice-title').textContent = 'This style takes about ' + fmtHoursText(mins) + '. How would you like it?';
  document.getElementById('long-one-text').textContent = 'Start from ' + LONG_DAY_START + '. We finish the same day (about ' + fmtHoursText(mins) + ') and the day is all yours.';
  document.getElementById('long-two-text').textContent = 'About ' + fmtHoursText(half) + ' each day, same start time both days.';
  document.getElementById('long-fee-badge').textContent = '+ £' + Number(TWO_DAY_FEE).toFixed(TWO_DAY_FEE % 1 ? 2 : 0);
  box.style.display = 'block';
  chooseLongMode(false);
}
function chooseLongMode(twoDay) {
  draft.twoDay    = !!twoDay && draft.isLong;
  draft.twoDayFee = draft.twoDay ? Number(TWO_DAY_FEE) : 0;
  draft.day2Date  = '';
  document.querySelectorAll('.long-opt').forEach(b => b.classList.toggle('on', (b.dataset.twoDay === '1') === draft.twoDay));
  // A date/time picked for the other choice no longer applies.
  draft.time = '';
  const bt = document.getElementById('booking-time'); if (bt) bt.value = '';
  const n2 = document.getElementById('step2-next');   if (n2) n2.disabled = true;
  updateSummary();
}
// Minutes the chair is taken on EACH day of this appointment.
function perDayMins(it) {
  const m = parseInt(it.durationMins) || 60;
  return it.twoDay ? Math.ceil(m / 2) : m;
}

function escHtml(t) {
  return String(t == null ? '' : t).replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
}
function fmtMins(m) {
  if (m < 60) return m + 'm';
  const h = Math.floor(m / 60), r = m % 60;
  return h + 'h' + (r ? ' ' + r + 'm' : '');
}

function selectService(id) {
  const svc = SERVICES[id];
  if (!svc) return;
  draft.serviceId    = id;
  draft.serviceName  = svc.name;
  draft.variantId    = null;
  draft.variantName  = '';
  draft.servicePrice = parseFloat(svc.from || svc.price_from) || 0;   // lowest option price, same as the card
  draft.durationMins = parseInt(svc.duration) || 0;
  draft.addons       = [];
  updateLongChoice();

  // Show variants
  const variantSection = document.getElementById('variant-section');
  const variantGrid    = document.getElementById('variant-grid');
  variantGrid.innerHTML = '';

  if (svc.variants && svc.variants.length > 0) {
    variantSection.style.display = 'block';
    svc.variants.forEach(v => {
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'variant-btn';
      btn.dataset.variantId    = v.id;
      btn.dataset.variantName  = v.name;
      btn.dataset.variantPrice = v.price;
      btn.innerHTML = `<span class="variant-btn-name">${escHtml(v.name)}</span><span class="variant-btn-price">£${parseFloat(v.price).toFixed(0)}</span>`
        + (parseInt(v.duration) > 0 ? `<span class="variant-btn-time">⏱ ${fmtMins(parseInt(v.duration))}</span>` : '');
      btn.addEventListener('click', () => {
        document.querySelectorAll('.variant-btn').forEach(b => b.classList.remove('selected'));
        btn.classList.add('selected');
        draft.variantId    = v.id;
        draft.variantName  = v.name;
        draft.servicePrice = parseFloat(v.price);
        draft.durationMins = parseInt(v.duration) || parseInt(svc.duration) || 0;
        updateLongChoice();
        updateSummary();
        loadAddons(id);
        document.getElementById('step1-next').disabled = false;
      });
      variantGrid.appendChild(btn);
    });
  } else {
    // No variants — service has single price
    variantSection.style.display = 'none';
    loadAddons(id);
    document.getElementById('step1-next').disabled = false;
  }

  // Service description
  const descBox  = document.getElementById('service-desc-box');
  const descText = document.getElementById('service-desc-text');
  if (svc.description && svc.description.trim()) {
    descText.textContent = svc.description;
    descBox.style.display = 'block';
  } else {
    descBox.style.display = 'none';
  }

  // Prep notes
  const prepBox  = document.getElementById('prep-note-box');
  const prepText = document.getElementById('prep-note-text');
  if (svc.prep_notes && svc.prep_notes.trim()) {
    prepText.textContent = svc.prep_notes;
    prepBox.style.display = 'block';
    prepBox.open = false;
  } else {
    prepBox.style.display = 'none';
  }

  // Photo, name, chips and reviews (the old Services page, merged in)
  const photo = document.getElementById('svc-panel-photo');
  const img   = document.getElementById('svc-panel-img');
  if (svc.image) { img.src = svc.image; img.alt = svc.name; photo.style.display = ''; }
  else { img.removeAttribute('src'); photo.style.display = 'none'; }
  document.getElementById('svc-panel-head').style.display = '';
  document.getElementById('svc-panel-name').textContent = svc.name;
  const chips = [];
  if (svc.category) chips.push(svc.category);
  if (svc.time) chips.push('⏱ ' + svc.time);
  chips.push('From £' + parseFloat(svc.from || svc.price_from || 0).toFixed(0));
  document.getElementById('svc-panel-chips').innerHTML = chips.map(c => `<span class="svc-chip">${escHtml(c)}</span>`).join('');
  document.getElementById('svc-reviews').innerHTML = (svc.reviews || []).map(r =>
    `<div class="svc-review"><span class="svc-review-stars">${'★'.repeat(r.rating)}${'☆'.repeat(5 - r.rating)}</span> “${escHtml(r.text)}” <strong>${escHtml(r.name)}</strong></div>`).join('');

  updateSummary();
}

// ── Add-ons ──────────────────────────────────────────────
async function loadAddons(serviceId) {
  const addonSection = document.getElementById('addons-section');
  const addonList    = document.getElementById('addon-list');
  addonList.innerHTML = '';
  draft.addons = [];

  try {
    const res  = await fetch(`/api/addons?service_id=${serviceId}`);
    const data = await res.json();
    if (data.addons && data.addons.length > 0) {
      addonSection.style.display = 'block';
      data.addons.forEach(addon => {
        const div = document.createElement('div');
        div.className = 'addon-item';
        div.innerHTML = `
          <label style="display:flex;align-items:center;gap:var(--space-3);cursor:pointer;padding:var(--space-3) 0">
            <input type="checkbox" class="addon-checkbox"
                   data-addon-id="${addon.id}"
                   data-addon-name="${addon.name}"
                   data-addon-price="${addon.price}"
                   style="accent-color:var(--color-primary);width:16px;height:16px">
            <span style="flex:1;font-size:var(--text-sm)">${addon.name}</span>
            <span style="font-weight:700;color:var(--color-primary)">+£${parseFloat(addon.price).toFixed(2)}</span>
          </label>`;
        div.querySelector('input').addEventListener('change', function() {
          if (this.checked) {
            draft.addons.push({ id: addon.id, name: addon.name, price: parseFloat(addon.price) });
          } else {
            draft.addons = draft.addons.filter(a => a.id !== addon.id);
          }
          updateSummary();
        });
        addonList.appendChild(div);
        // "Book again": re-tick the add-ons from the past booking.
        if (pendingRebookAddons.indexOf(Number(addon.id)) !== -1) {
          const cb = div.querySelector('input');
          cb.checked = true;
          cb.dispatchEvent(new Event('change'));
        }
      });
    } else {
      addonSection.style.display = 'none';
    }
    pendingRebookAddons = [];
  } catch(e) {
    addonSection.style.display = 'none';
  }
}

// ── Calendar ─────────────────────────────────────────────
let calYear, calMonth;

function initCalendar() {
  const now = new Date();
  calYear  = now.getFullYear();
  calMonth = now.getMonth();
  renderCalendar();
}

function renderCalendar() {
  const monthNames = ['January','February','March','April','May','June',
                      'July','August','September','October','November','December'];
  document.getElementById('cal-month-label').textContent = monthNames[calMonth] + ' ' + calYear;

  const grid = document.getElementById('calendar-grid');
  grid.innerHTML = '';

  // Day headers
  ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'].forEach(d => {
    const h = document.createElement('div');
    h.className = 'cal-day-header';
    h.textContent = d;
    grid.appendChild(h);
  });

  const firstDay = new Date(calYear, calMonth, 1).getDay();
  const daysIn   = new Date(calYear, calMonth + 1, 0).getDate();
  const today    = new Date(); today.setHours(0,0,0,0);

  // Blank cells
  for (let i = 0; i < firstDay; i++) {
    const blank = document.createElement('div');
    blank.className = 'cal-day empty';
    grid.appendChild(blank);
  }

  for (let d = 1; d <= daysIn; d++) {
    const cell = document.createElement('button');
    cell.type = 'button';
    const date = new Date(calYear, calMonth, d);
    // Build date string from components — never use toISOString() which converts to UTC
    // and can shift the date by 1 day for UK BST users (UTC+1).
    const mm = String(calMonth + 1).padStart(2, '0');
    const dd = String(d).padStart(2, '0');
    const dateStr = `${calYear}-${mm}-${dd}`;
    cell.className = 'cal-day';
    cell.textContent = d;
    cell.dataset.date = dateStr;

    if (date < today) {
      cell.classList.add('cal-past');
      cell.disabled = true;
    } else if (date.getTime() === today.getTime()) {
      cell.classList.add('cal-today');
    }

    cell.addEventListener('click', function() {
      if (this.disabled || this.classList.contains('cal-blocked')) return;
      document.querySelectorAll('.cal-day').forEach(c => c.classList.remove('selected'));
      this.classList.add('selected');
      draft.date = dateStr;
      document.getElementById('booking-date').value = dateStr;
      document.getElementById('selected-date-label').textContent =
        date.toLocaleDateString('en-GB', { weekday:'long', day:'numeric', month:'long' });
      loadTimeSlots(dateStr);
      document.getElementById('time-slots-section').style.display = 'block';
      updateSummary();
    });
    grid.appendChild(cell);
  }

  // Fetch blocked dates and mark them
  fetch(`/api/availability?year=${calYear}&month=${calMonth + 1}`)
    .then(r => r.json())
    .then(data => {
      if (data.blocked) {
        data.blocked.forEach(dateStr => {
          const cell = grid.querySelector(`[data-date="${dateStr}"]`);
          if (cell) { cell.classList.add('cal-blocked'); cell.disabled = true; }
        });
      }
    }).catch(() => {});
}

document.getElementById('cal-prev').addEventListener('click', () => {
  calMonth--;
  if (calMonth < 0) { calMonth = 11; calYear--; }
  renderCalendar();
});
document.getElementById('cal-next').addEventListener('click', () => {
  calMonth++;
  if (calMonth > 11) { calMonth = 0; calYear++; }
  renderCalendar();
});

// ── Time slots (cart-aware) ──────────────────────────────
// Converts an "HH:MM[:SS]" time on a given date into a unix timestamp (seconds).
function slotStartTs(date, time) {
  const [h, m] = time.split(':');
  return new Date(date + 'T' + String(h).padStart(2,'0') + ':' + String(m).padStart(2,'0') + ':00').getTime() / 1000;
}
// Windows already taken by appointments in the cart on a given date.
function cartWindowsOn(date) {
  return cart
    .filter(it => it.date === date || (it.twoDay && it.day2Date === date))
    .map(it => {
      const s = slotStartTs(date, it.time);
      return [s, s + perDayMins(it) * 60];
    });
}
// A one-day long appointment in the cart takes that whole day.
function cartWholeDayOn(date) {
  return cart.some(it => it.isLong && !it.twoDay && it.date === date);
}

async function loadTimeSlots(date) {
  const grid = document.getElementById('time-slots-grid');
  grid.innerHTML = '<p style="color:var(--color-text-muted);font-size:var(--text-sm)">Loading...</p>';
  draft.time = '';
  document.getElementById('booking-time').value = '';
  document.getElementById('step2-next').disabled = true;

  try {
    const q    = `date=${date}&service_id=${draft.serviceId}` + (draft.variantId ? `&variant_id=${draft.variantId}` : '') + (draft.twoDay ? '&two_day=1' : '');
    const res  = await fetch(`/api/slots?${q}`);
    const data = await res.json();
    grid.innerHTML = '';

    if (!data.slots || data.slots.length === 0) {
      grid.innerHTML = '<p style="color:var(--color-text-muted);font-size:var(--text-sm);grid-column:1/-1">No available times on this date. Please choose another day.</p>';
      return;
    }

    // Cart-aware greying: a slot is also unavailable if THIS appointment's window
    // [start, start+duration) overlaps any appointment already in the cart that day.
    const durSec  = perDayMins(draft) * 60;
    const days    = draft.twoDay && data.day2 ? [date, data.day2] : [date];
    if (draft.twoDay && data.day2) {
      const d2 = new Date(data.day2 + 'T12:00:00').toLocaleDateString('en-GB', { weekday:'long', day:'numeric', month:'long' });
      document.getElementById('selected-date-label').textContent += ' & ' + d2 + ' (same start time both days)';
    }

    data.slots.forEach(slot => {
      let available = slot.available;
      for (const d of days) {
        if (!available) break;
        // A long one-day appointment needs an empty day; nothing joins a day that has one.
        if (cartWholeDayOn(d) || (draft.isLong && !draft.twoDay && cartWindowsOn(d).length)) { available = false; break; }
        const start = slotStartTs(d, slot.time);
        const end   = start + durSec;
        for (const w of cartWindowsOn(d)) {
          if (start < w[1] && end > w[0]) { available = false; break; }
        }
      }
      const btn = document.createElement('button');
      btn.type = 'button'; // prevent accidental form submission
      btn.className = 'time-slot' + (available ? '' : ' slot-blocked');
      btn.textContent = slot.label;
      btn.dataset.time = slot.time;
      btn.disabled = !available;
      if (available) {
        btn.addEventListener('click', function() {
          document.querySelectorAll('.time-slot').forEach(s => s.classList.remove('selected'));
          this.classList.add('selected');
          draft.time = slot.time;
          draft.day2Date = (draft.twoDay && slot.day2) ? slot.day2 : '';
          document.getElementById('booking-time').value = slot.time;
          document.getElementById('step2-next').disabled = false;
          updateSummary();
        });
      }
      grid.appendChild(btn);
    });
  } catch(e) {
    grid.innerHTML = '<p style="color:var(--color-error);font-size:var(--text-sm)">Could not load times. Please try again.</p>';
  }
}

// ── Step 3: show/hide payer contact depending on whether it's already set ──
function showStep3PayerState() {
  const block = document.getElementById('payer-contact-block');
  const note  = document.getElementById('payer-locked-note');
  if (payer.set) {
    block.style.display = 'none';
    note.style.display  = 'block';
    document.getElementById('payer-locked-name').textContent = payer.name;
  } else {
    block.style.display = 'block';
    note.style.display  = 'none';
  }
  // Pre-fill the guest field (first appointment defaults to "Myself")
  const guestInput = document.getElementById('guest-name');
  if (!guestInput.value) guestInput.value = (cart.length === 0 && !payer.set) ? 'Myself' : '';
}

// ── Step 3 validation ────────────────────────────────────
function validateStep3() {
  const guest = document.getElementById('guest-name').value.trim();
  if (!guest) {
    showToast('Please tell us who this appointment is for.', 'error');
    return;
  }

  // Collect payer contact details the first time only
  if (!payer.set) {
    const name  = document.getElementById('client-name').value.trim();
    const email = document.getElementById('client-email').value.trim();
    const phone = document.getElementById('client-phone').value.trim();
    if (!name || !email || !phone) {
      showToast('Please fill in all required fields.', 'error');
      return;
    }
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
      showToast('Please enter a valid email address.', 'error');
      return;
    }
    payer.name       = name;
    payer.email      = email;
    payer.phone      = phone;
    payer.emailOptin = document.getElementById('email-optin').checked;
    payer.set        = true;
  }

  draft.guestName    = guest;
  draft.notes        = document.getElementById('client-notes').value.trim();
  draft.mediaConsent = document.querySelector('input[name="media-consent"]:checked')?.value || 'none';
  // Nothing to ask in Extras (no shop, style doesn't use extensions): straight to the cart.
  const svc4 = SERVICES[draft.serviceId];
  if (svc4 && Number(svc4.ext) === 0) { draft.ext = { req: false, colours: [], notes: '' }; addToCart(); return; }
  goToStep(4);
}

// ── Cart management ──────────────────────────────────────
function addToCart() {
  if (!draft.serviceId || !draft.date || !draft.time) {
    showToast('Please complete the appointment details first.', 'error');
    return;
  }
  if (!draft.guestName) { showToast('Please tell us who this appointment is for.', 'error'); goToStep(3); return; }
  // Deep snapshot of the draft into the cart
  cart.push(JSON.parse(JSON.stringify(draft)));
  draft = freshDraft();
  resetDraftUI();
  updateSummary();
  showToast('Appointment added to your cart 🛍️', 'success');
  goToStep(5);
}

function addAnotherPerson() {
  // draft is already fresh after addToCart — return to step 1 to configure the next person
  resetDraftUI();
  goToStep(1);
  updateSummary();
}

function resetDraftUI() {
  document.querySelectorAll('.service-select-card').forEach(c => c.classList.remove('selected'));
  unplaceServiceOptions();
  document.querySelectorAll('.variant-btn').forEach(b => b.classList.remove('selected'));
  document.getElementById('variant-section').style.display   = 'none';
  document.getElementById('addons-section').style.display    = 'none';
  document.getElementById('prep-note-box').style.display     = 'none';
  document.getElementById('service-desc-box').style.display  = 'none';
  document.getElementById('svc-panel-head').style.display    = 'none';
  document.getElementById('svc-panel-photo').style.display   = 'none';
  document.getElementById('svc-reviews').innerHTML           = '';
  document.getElementById('long-choice').style.display       = 'none';
  document.getElementById('addon-list').innerHTML            = '';
  document.getElementById('step1-next').disabled             = true;
  document.getElementById('step2-next').disabled             = true;
  document.getElementById('time-slots-section').style.display = 'none';
  document.getElementById('booking-date').value = '';
  document.getElementById('booking-time').value = '';
  document.getElementById('guest-name').value   = '';
  document.getElementById('client-notes').value = '';
  const mcNone = document.querySelector('input[name="media-consent"][value="none"]');
  if (mcNone) mcNone.checked = true;
  document.querySelectorAll('.cal-day').forEach(c => c.classList.remove('selected'));
}

function removeCartItem(idx) {
  cart.splice(idx, 1);
  showToast('Appointment removed', 'default');
  if (cart.length === 0) { goToStep(1); }
  else { renderPaymentStep(); }
  updateSummary();
}

// ── Money helpers ────────────────────────────────────────
function itemTotal(it) {
  const base   = parseFloat(it.servicePrice) || 0;
  const addons = (it.addons || []).reduce((s, a) => s + parseFloat(a.price), 0);
  const twoDay = it.twoDay ? (parseFloat(it.twoDayFee) || 0) : 0;
  return base + addons + twoDay + bankHolidayFeeFor(it);
}
function getDeposit(total) {
  return Math.round(total * (DEPOSIT_PCT / 100) * 100) / 100;
}
function itemDeposit(it) { return getDeposit(itemTotal(it)); }
function draftTotal()    { return draft.serviceId ? itemTotal(draft) : 0; }
function cartTotal()     { return cart.reduce((s, it) => s + itemTotal(it), 0); }
function cartDeposit()   { return cart.reduce((s, it) => s + itemDeposit(it), 0); }

// ── Home service (mobile) location ───────────────────────
// Home service is a whole-booking choice (one visit, one travel fee), available
// only when the combined booking total is >= HOME_SERVICE_MIN. The travel fee is
// paid in full now, on top of the deposit.
let locationType  = 'salon';   // 'salon' | 'home'
let travelAreaKey = '';

function homeEligible()      { return cartTotal() >= HOME_SERVICE_MIN; }
function currentTravelFee()  {
  if (locationType !== 'home' || !travelAreaKey) return 0;
  const a = TRAVEL_FEES.find(f => f.key === travelAreaKey);
  return a ? a.fee : 0;
}
// Charged now: deposit + travel — or, for pay-in-3 (Klarna/Clearpay), the full
// services price + travel (the deposit becomes their first instalment).
function baseDueNow()        { return (payFull ? cartTotal() : cartDeposit()) + currentTravelFee(); }
// Gift voucher (owner-approved 13 Dec 2026). Same split as voucherSplit() on the server:
// covers what's due now first (deposit + travel), then comes off the balance on the day.
let voucher = null;   // { code, balance }
function voucherSplitNow() {
  const dueNow = cartDeposit() + currentTravelFee();
  if (!voucher || payFull) return { now: 0, later: 0, charge: baseDueNow() };
  let now = Math.min(voucher.balance, dueNow);
  let charge = Math.round((dueNow - now) * 100) / 100;
  if (charge > 0 && charge < 0.30) { now = Math.max(0, Math.round((dueNow - 0.30) * 100) / 100); charge = Math.round((dueNow - now) * 100) / 100; }
  const later = Math.max(0, Math.min(Math.round((voucher.balance - now) * 100) / 100, cartTotal() - cartDeposit()));
  return { now: Math.round(now * 100) / 100, later: Math.round(later * 100) / 100, charge: charge };
}
function amountDueNow()      { return voucherSplitNow().charge; }
async function applyVoucher() {
  const input = document.getElementById('voucher-code'), err = document.getElementById('voucher-err'), btn = document.getElementById('voucher-apply-btn');
  const code = input.value.trim();
  err.style.display = 'none';
  if (!code) { err.textContent = 'Please enter your voucher code.'; err.style.display = 'block'; return; }
  btn.disabled = true; btn.textContent = '…';
  try {
    const d = await (await fetch('/api/voucher-check?code=' + encodeURIComponent(code))).json();
    if (!d.valid) throw new Error(d.error || 'That code isn\u2019t valid.');
    voucher = { code: d.code, balance: Number(d.balance) };
    if (payFull) choosePayMode('deposit');
    document.getElementById('voucher-form').style.display = 'none';
    document.getElementById('voucher-applied').style.display = 'flex';
    document.getElementById('voucher-applied-text').textContent = '✓ £' + voucher.balance.toFixed(2) + ' gift voucher applied (' + voucher.code + ')';
    renderPaymentStep();
  } catch (e) { err.textContent = e.message; err.style.display = 'block'; }
  btn.disabled = false; btn.textContent = 'Apply';
}
function removeVoucher() {
  voucher = null;
  document.getElementById('voucher-applied').style.display = 'none';
  document.getElementById('voucher-form').style.display = '';
  document.getElementById('voucher-code').value = '';
  renderPaymentStep();
}
// Show the right way to finish: voucher covers it all, or card (bank transfer can't take a voucher).
function applyVoucherLayout() {
  const v = voucherSplitNow(), covered = voucher && v.charge <= 0;
  const tabs = document.querySelector('.payment-tabs'), bankTab = document.querySelector('.payment-tab[data-method="bank_transfer"]');
  const stripeTab = document.querySelector('.payment-tab[data-method="stripe"]'), spread = document.getElementById('pm-spread-btn');
  document.getElementById('voucher-only-section').style.display = covered ? 'block' : 'none';
  if (tabs) tabs.style.display = covered ? 'none' : '';
  if (spread && !spreadUnavailable) spread.style.display = voucher ? 'none' : '';
  if (bankTab) bankTab.style.display = (voucher || payFull) ? 'none' : '';
  if (voucher && paymentMethod === 'bank_transfer' && stripeTab) selectPaymentMethod('stripe', stripeTab);
  if (covered) { document.getElementById('stripe-section').style.display = 'none'; document.getElementById('bank-transfer-section').style.display = 'none'; }
  else if (paymentMethod === 'stripe') document.getElementById('stripe-section').style.display = 'block';
}
async function submitVoucherOnly() {
  const btn = document.getElementById('voucher-confirm-btn');
  btn.disabled = true; btn.textContent = 'Confirming...';
  try { await confirmCart('voucher'); }
  catch (e) { showToast(e.message || 'Error. Please try again.', 'error'); btn.disabled = false; btn.textContent = 'Confirm booking'; }
}
function homeReady() {
  if (locationType !== 'home') return true;
  return !!travelAreaKey && document.getElementById('service-address').value.trim().length > 5;
}
function homePayload() {
  return {
    service_location: locationType,
    travel_area:      locationType === 'home' ? travelAreaKey : null,
    travel_fee:       currentTravelFee(),
    service_address:  locationType === 'home' ? document.getElementById('service-address').value.trim() : null,
  };
}

function populateTravelAreas() {
  const sel = document.getElementById('travel-area');
  if (!sel || sel.options.length > 1) return;
  TRAVEL_FEES.forEach(f => {
    const o = document.createElement('option');
    o.value = f.key;
    o.textContent = `${f.label} — £${f.fee.toFixed(0)}`;
    sel.appendChild(o);
  });
}

function selectLocationType(type) {
  if (type === 'home' && !homeEligible()) {
    showToast(`Home service is available on bookings £${HOME_SERVICE_MIN.toFixed(0)} and above.`, 'error');
    return;
  }
  locationType = type;
  const salonBtn = document.getElementById('loc-salon');
  const homeBtn  = document.getElementById('loc-home');
  const on  = b => { b.style.background='var(--color-primary)'; b.style.color='#fff';               b.style.borderColor='var(--color-primary)';       b.classList.add('active'); };
  const off = b => { b.style.background='#fff';                 b.style.color='var(--color-text)';   b.style.borderColor='var(--color-border,#E8D8EE)'; b.classList.remove('active'); };
  if (type === 'home') { on(homeBtn); off(salonBtn); }
  else {
    on(salonBtn); off(homeBtn);
    travelAreaKey = '';
    const s = document.getElementById('travel-area'); if (s) s.value = '';
  }
  document.getElementById('home-service-details').style.display = type === 'home' ? 'block' : 'none';
  refreshPaymentAmount();
}

function onTravelAreaChange() {
  travelAreaKey = document.getElementById('travel-area').value;
  refreshPaymentAmount();
}

// Re-render the review + payment amount when the location/fee changes.
function refreshPaymentAmount() { renderPaymentStep(); }

function updatePayButtonState() {
  const policy = document.getElementById('policy-checkbox');
  const ready  = policy && policy.checked && homeReady();
  const payBtn = document.getElementById('stripe-pay-btn');
  if (payBtn) payBtn.disabled = !ready;
  const vBtn = document.getElementById('voucher-confirm-btn');
  if (vBtn) vBtn.disabled = !ready;
  const bankChk = document.getElementById('bank-confirm-checkbox');
  const bankBtn = document.getElementById('bank-submit-btn');
  if (bankBtn) bankBtn.disabled = !(ready && bankChk && bankChk.checked);
}

// ── Payment step ─────────────────────────────────────────
let stripe, elements, paymentElement, paymentHandlersBound = false;
// True while Klarna/Clearpay (pay in 3) is selected in the Payment Element.
// Those methods finance the FULL price, so we charge it all now and the
// customer owes nothing on the day. Card/PayPal/bank stay deposit-now.
let payFull = false;
const BNPL_TYPES = ['klarna', 'afterpay_clearpay'];
// "Spread the full price": instalment methods only. If Stripe refuses a set
// (a method switched off, or the amount outside its limits) the next smaller
// set is tried; if none load, the option is hidden and the deposit stays.
const SPREAD_SETS = [
  ['klarna', 'afterpay_clearpay', 'paypal'], ['klarna', 'afterpay_clearpay'], ['klarna', 'paypal'],
  ['afterpay_clearpay', 'paypal'], ['klarna'], ['afterpay_clearpay'], ['paypal']
];
let spreadSetIdx = 0, spreadUnavailable = false, elementsKey = null;
function spreadTypes() { return SPREAD_SETS[spreadSetIdx]; }

function choosePayMode(mode) {
  if (mode === 'spread' && (spreadUnavailable || voucher)) return;
  payFull = (mode === 'spread');
  document.querySelectorAll('#pay-mode-choice .long-opt').forEach(b => b.classList.toggle('on', (b.dataset.mode === 'spread') === payFull));
  // Bank transfer is deposit-only.
  const bankTab   = document.querySelector('.payment-tab[data-method="bank_transfer"]');
  const stripeTab = document.querySelector('.payment-tab[data-method="stripe"]');
  if (bankTab) bankTab.style.display = payFull ? 'none' : '';
  if (payFull && paymentMethod !== 'stripe' && stripeTab) selectPaymentMethod('stripe', stripeTab);
  if (stripeTab) stripeTab.textContent = payFull ? '💳 Klarna / Clearpay / PayPal' : '💳 Card / PayPal / Klarna';
  renderPaymentStep();
}

// (Re)build the Stripe Payment Element for the current mode; same mode = amount update only.
function ensurePaymentElement(pence) {
  if (!stripe) stripe = Stripe(STRIPE_KEY);
  const key = payFull ? 'spread:' + spreadTypes().join(',') : 'deposit';
  if (elements && elementsKey === key) { elements.update({ amount: pence }); return; }
  if (paymentElement) { try { paymentElement.destroy(); } catch (e) {} }
  const opts = { mode: 'payment', amount: pence, currency: 'gbp', locale: 'en-GB' };
  if (payFull) opts.paymentMethodTypes = spreadTypes().slice();
  elements = stripe.elements(opts);
  paymentElement = elements.create('payment', { layout: 'tabs' });
  paymentElement.mount('#stripe-payment-element');
  elementsKey = key;
  // In deposit mode, picking Klarna/Clearpay means they want to spread the full price.
  paymentElement.on('change', function (e) {
    if (!payFull && e && e.value && BNPL_TYPES.indexOf(e.value.type) !== -1 && !spreadUnavailable) choosePayMode('spread');
  });
  paymentElement.on('loaderror', function () {
    if (!payFull) return;
    if (spreadSetIdx < SPREAD_SETS.length - 1) { spreadSetIdx++; elementsKey = null; renderPaymentStep(); return; }
    spreadUnavailable = true;
    const sb = document.getElementById('pm-spread-btn'); if (sb) sb.style.display = 'none';
    showToast('Spreading the full price isn\u2019t available right now, so you can pay the deposit instead.', 'default');
    choosePayMode('deposit');
  });
}

// One place that sets the Stripe button text (rebuilt each time, so a failed
// payment can never strip out the amount and break later re-renders).
function setPayBtnLabel() {
  const btn = document.getElementById('stripe-pay-btn');
  if (!btn) return;
  const amt = '£' + amountDueNow().toFixed(2);
  btn.textContent = payFull ? ('Continue — spread ' + amt) : ('Pay Deposit — ' + amt);
}

function renderPaymentStep() {
  const deposit = cartDeposit();
  const total   = cartTotal();
  const balance = total - deposit;

  // Build the cart review
  let rows = '';
  cart.forEach((it, idx) => {
    const t = itemTotal(it);
    const d = itemDeposit(it);
    const extras = (it.addons || []).map(a => a.name);
    const extrasHtml = extras.length
      ? `<div class="summary-row"><span class="label" style="font-size:var(--text-xs)">+ ${extras.join(', ')}</span><span class="value"></span></div>` : '';
    rows += `
      <div class="booking-summary" style="margin-bottom:var(--space-4)">
        <div class="booking-summary-header" style="display:flex;justify-content:space-between;align-items:center">
          <span>${it.guestName || payer.name}</span>
          <button type="button" onclick="removeCartItem(${idx})"
                  style="background:none;border:none;color:#fff;font-size:0.75rem;cursor:pointer;text-decoration:underline">Remove</button>
        </div>
        <div class="booking-summary-body">
          <div class="summary-row"><span class="label">Service</span><span class="value">${it.serviceName}${it.variantName ? ' — ' + it.variantName : ''}</span></div>
          <div class="summary-row"><span class="label">Date</span><span class="value">${formatDateDisplay(it.date)}</span></div>
          <div class="summary-row"><span class="label">Time</span><span class="value">${formatTimeDisplay(it.time)}</span></div>
          ${extrasHtml}
          ${bankHolidayFeeFor(it) > 0 ? `<div class="summary-row"><span class="label">Bank holiday fee (${BANK_HOLIDAYS[it.date] || BANK_HOLIDAYS[it.day2Date] || 'bank holiday'})</span><span class="value">+£${bankHolidayFeeFor(it).toFixed(2)}</span></div>` : ''}
          <div class="summary-row"><span class="label">Price${bankHolidayFeeFor(it) > 0 ? ' (incl. bank holiday fee)' : ''}</span><span class="value">£${t.toFixed(2)}</span></div>
          <div class="summary-row deposit"><span class="label">Deposit (${DEPOSIT_PCT}%)</span><span class="value">£${d.toFixed(2)}</span></div>
        </div>
      </div>`;
  });

  // ── Home service gate + travel fee ──────────────────────
  const travelFee  = currentTravelFee();
  const depositNow = deposit + travelFee;              // deposit + full travel (card/PayPal/bank)
  const amountNow  = payFull ? total + travelFee : depositNow;   // what the Stripe button charges
  const dueLater   = payFull ? 0 : total - deposit;    // services balance (travel prepaid)

  const homeMinLabel = document.getElementById('home-min-label');
  if (homeMinLabel) homeMinLabel.textContent = HOME_SERVICE_MIN.toFixed(0);
  populateTravelAreas();
  const homeBtnEl = document.getElementById('loc-home');
  if (homeBtnEl) {
    const eligible = homeEligible();
    homeBtnEl.disabled     = !eligible;
    homeBtnEl.style.opacity = eligible ? '1' : '0.5';
    homeBtnEl.style.cursor  = eligible ? 'pointer' : 'not-allowed';
    // If the cart dropped below the threshold after a home selection, revert to salon.
    if (!eligible && locationType === 'home') {
      locationType = 'salon'; travelAreaKey = '';
      document.getElementById('home-service-details').style.display = 'none';
      const salonBtnEl = document.getElementById('loc-salon');
      salonBtnEl.style.background = 'var(--color-primary)'; salonBtnEl.style.color = '#fff'; salonBtnEl.classList.add('active');
      homeBtnEl.style.background = '#fff'; homeBtnEl.style.color = 'var(--color-text)'; homeBtnEl.classList.remove('active');
    }
  }

  const travelRow = travelFee > 0
    ? `<div class="summary-row"><span class="label">Home service travel (paid now)</span><span class="value">£${travelFee.toFixed(2)}</span></div>` : '';

  const vS = voucherSplitNow();
  document.getElementById('booking-review-table').innerHTML = `
    ${rows}
    <div class="booking-summary" style="margin-bottom:var(--space-6);border:2px solid var(--color-primary)">
      <div class="booking-summary-header">Combined Total — ${cart.length} appointment${cart.length !== 1 ? 's' : ''}${travelFee > 0 ? ' + home service' : ''}</div>
      <div class="booking-summary-body">
        <div class="summary-row"><span class="label">Services</span><span class="value">£${total.toFixed(2)}</span></div>
        ${travelRow}
        ${payFull
          ? `<div class="summary-row deposit"><span class="label">Spreading the full price (instalments)</span><span class="value">£${total.toFixed(2)}</span></div>`
          : `<div class="summary-row deposit"><span class="label">Deposit (${DEPOSIT_PCT}% of services)</span><span class="value">£${deposit.toFixed(2)}</span></div>`}
        ${vS.now > 0 ? `<div class="summary-row" style="color:#15803d"><span class="label">Gift voucher (today)</span><span class="value">−£${vS.now.toFixed(2)}</span></div>` : ''}
        <div class="summary-row total"><span class="label">Pay now${travelFee > 0 && !voucher ? (payFull ? ' (full price + travel)' : ' (deposit + travel)') : ''}</span><span class="value">£${vS.charge.toFixed(2)}</span></div>
        <div class="summary-row"><span class="label">Balance on the day</span><span class="value">£${dueLater.toFixed(2)}${payFull ? ' — nothing to pay' : ''}</span></div>
        ${vS.later > 0 ? `<div class="summary-row" style="color:#15803d"><span class="label">Gift voucher left, off the balance</span><span class="value">−£${vS.later.toFixed(2)}</span></div>
        <div class="summary-row total"><span class="label">To pay on the day</span><span class="value">£${(dueLater - vS.later).toFixed(2)}</span></div>` : ''}
      </div>
    </div>`;

  setPayBtnLabel();
  // Bank transfer is never pay-in-3 — it always shows the deposit amount.
  document.getElementById('bank-deposit-label').textContent    = '£' + depositNow.toFixed(2);
  const bnplNote = document.getElementById('bnpl-note');
  if (bnplNote) {
    bnplNote.style.display = payFull ? 'block' : 'none';
    bnplNote.textContent = payFull
      ? '✓ Your full appointment price (£' + amountNow.toFixed(2) + ') is spread in interest-free instalments, and there\'s nothing to pay on the day. The exact plan is confirmed at the Klarna, Clearpay or PayPal checkout. (If PayPal doesn\'t offer you Pay in 3, PayPal takes the full amount.)'
      : '';
  }

  // Bank details — reference uses the payer's first name + first appointment date
  const firstDate = cart.length ? cart[0].date : '';
  const payerFirst = (payer.name || '').split(' ')[0].toUpperCase() || 'BOOKING';
  document.getElementById('bank-details-box').innerHTML = `
    <h4 style="color:var(--color-deep-purple);margin-bottom:var(--space-4)">🏦 Bank Transfer Details</h4>
    <div class="bank-detail-row"><span>Account Name:</span><strong>${BANK_NAME}</strong></div>
    <div class="bank-detail-row"><span>Sort Code:</span><strong>${BANK_SORT}</strong></div>
    <div class="bank-detail-row"><span>Account Number:</span><strong>${BANK_ACC}</strong></div>
    <div class="bank-detail-row"><span>Reference:</span><strong>${payerFirst}-${firstDate.replace(/-/g,'')}</strong></div>
    <div class="bank-detail-row total"><span>Amount to Transfer:</span><strong style="color:var(--color-primary)">£${depositNow.toFixed(2)}</strong></div>
    <p style="font-size:var(--text-sm);color:var(--color-text-muted);margin-top:var(--space-4)">
      ⚠️ Please use your name as the payment reference. Your booking will be held for 24 hours pending confirmation of payment.
    </p>`;

  // Init the Stripe Payment Element (once). Deferred-intent flow: the element is
  // mounted now with the deposit amount, and the PaymentIntent is created only
  // when the customer clicks Pay. Cards confirm inline; Klarna/Clearpay/PayPal
  // redirect out and return to the confirmation page.
  const depositPence = Math.max(30, Math.round(amountDueNow() * 100));
  // The two choices at the top: amounts + instalment guide.
  const fullNow = total + travelFee;
  const pmDep = document.getElementById('pm-deposit-amt');
  if (pmDep) {
    pmDep.textContent = '£' + depositNow.toFixed(2);
    document.getElementById('pm-spread-amt').textContent = '£' + fullNow.toFixed(2);
    document.getElementById('pm-deposit-text').textContent = 'Card, Apple Pay, PayPal or bank transfer. £' + (total - deposit).toFixed(2) + ' left to pay on the day.';
    const labels = { klarna: 'Klarna · 3 × £' + (fullNow / 3).toFixed(2), afterpay_clearpay: 'Clearpay · 4 × £' + (fullNow / 4).toFixed(2), paypal: 'PayPal Pay in 3' };
    const cls    = { klarna: 'kl', afterpay_clearpay: 'cp', paypal: 'pp' };
    document.getElementById('pm-spread-chips').innerHTML = spreadTypes().map(t => `<span class="pm-chip ${cls[t]}">${labels[t]}</span>`).join('');
  }
  ensurePaymentElement(depositPence);
  applyVoucherLayout();
  updatePayButtonState();

  // Bind policy/bank checkbox handlers once
  if (!paymentHandlersBound) {
    document.getElementById('policy-checkbox').addEventListener('change', updatePayButtonState);
    document.getElementById('bank-confirm-checkbox').addEventListener('change', updatePayButtonState);
    paymentHandlersBound = true;
  }
}

function selectPaymentMethod(method, btn) {
  paymentMethod = method;
  document.querySelectorAll('.payment-tab').forEach(t => t.classList.remove('active'));
  btn.classList.add('active');
  document.getElementById('stripe-section').style.display        = method === 'stripe'        ? 'block' : 'none';
  document.getElementById('bank-transfer-section').style.display = method === 'bank_transfer' ? 'block' : 'none';
}

// ── Stripe payment submission (Payment Element, deferred intent) ──
async function submitStripePayment() {
  const btn   = document.getElementById('stripe-pay-btn');
  const errEl = document.getElementById('stripe-card-errors');
  const payLabel = '£' + amountDueNow().toFixed(2);
  if (!homeReady()) { showToast('Please select your area and enter your full address for home service.', 'error'); return; }
  btn.disabled = true;
  btn.textContent = 'Processing...';
  errEl.textContent = '';

  try {
    // 1. Validate the details entered in the Payment Element
    const { error: submitError } = await elements.submit();
    if (submitError) { errEl.textContent = submitError.message || 'Please check your payment details.'; resetStripeBtn(payLabel); return; }

    // 2. Create the pending booking(s) + PaymentIntent server-side
    const res = await fetch('/api/cart-intent', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        payer: { name: payer.name, email: payer.email, phone: payer.phone, email_optin: payer.emailOptin ? 1 : 0 },
        payment_method: 'stripe',
        pay_mode: payFull ? 'full' : 'deposit',   // "Spread the full price" charges the full price
        spread_types: payFull ? spreadTypes() : undefined,
        items: buildCartItems(),
        voucher_code: voucher ? voucher.code : undefined,
        expected_now: amountDueNow(),
        ...homePayload()
      })
    });
    const data = await res.json();
    if (data.error) throw new Error(data.error);

    // 3. Confirm — cards resolve inline; Klarna/Clearpay/PayPal redirect out.
    const returnUrl = window.location.origin + '/booking/confirmation?ref=' + encodeURIComponent(data.ref);
    const { error, paymentIntent } = await stripe.confirmPayment({
      elements,
      clientSecret: data.client_secret,
      confirmParams: { return_url: returnUrl },
      redirect: 'if_required'
    });
    if (error) { errEl.textContent = error.message || 'Payment failed. Please try again.'; resetStripeBtn(payLabel); return; }

    // No redirect required (e.g. card) — go to the confirmation page, which finalizes.
    let url = '/booking/confirmation?ref=' + encodeURIComponent(data.ref);
    if (paymentIntent && paymentIntent.id) url += '&payment_intent=' + encodeURIComponent(paymentIntent.id);
    window.location.href = url;
  } catch(e) {
    showToast(e.message || 'Payment failed. Please try again.', 'error');
    resetStripeBtn(payLabel);
  }
}

function resetStripeBtn() {
  const btn = document.getElementById('stripe-pay-btn');
  btn.disabled = false;
  setPayBtnLabel();
}

// ── Bank transfer submission ─────────────────────────────
async function submitBankTransfer() {
  const btn = document.getElementById('bank-submit-btn');
  btn.disabled = true;
  btn.textContent = 'Confirming...';
  try {
    await confirmCart('bank_transfer');
  } catch(e) {
    showToast(e.message || 'Error. Please try again.', 'error');
    btn.disabled = false;
    btn.textContent = 'Confirm Bank Transfer Booking';
  }
}

async function confirmCart(method) {
  if (!homeReady()) { throw new Error('Please select your area and enter your full address for home service.'); }
  const res = await fetch('/api/cart-intent', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
      payer: { name: payer.name, email: payer.email, phone: payer.phone, email_optin: payer.emailOptin ? 1 : 0 },
      payment_method: method,
      items: buildCartItems(),
      voucher_code: voucher ? voucher.code : undefined,
      expected_now: method === 'bank_transfer' ? undefined : amountDueNow(),
      ...homePayload()
    })
  });
  const data = await res.json();
  if (data.error) throw new Error(data.error);
  if (data.refs && data.refs.length) {
    window.location.href = '/booking/confirmation?ref=' + encodeURIComponent(data.refs[0]);
  }
}

function buildCartItems() {
  return cart.map(it => ({
    service_id:        it.serviceId,
    variant_id:        it.variantId,
    date:              it.date,
    time:              it.time,
    guest_name:        it.guestName,
    notes:             it.notes,
    addons:            (it.addons || []).map(a => a.id),
    media_consent:     it.mediaConsent || 'none',
    two_day:           it.twoDay ? 1 : 0,
    ext_requested:     it.ext && it.ext.req ? 1 : 0,
    ext_colours:       it.ext && it.ext.req ? it.ext.colours : [],
    ext_notes:         it.ext && it.ext.req ? (it.ext.notes || '') : '',
    total:             itemTotal(it),
    deposit:           itemDeposit(it)
  }));
}

// ── Sidebar summary (cart + current draft) ───────────────
function renderCartSidebar() {
  const wrap = document.getElementById('cart-items');
  if (!cart.length) { wrap.innerHTML = ''; return; }
  wrap.innerHTML = cart.map((it, idx) => `
    <div class="summary-row" style="align-items:flex-start;border-bottom:1px dashed var(--color-border,#E8D8EE);padding-bottom:6px;margin-bottom:6px">
      <span class="label" style="flex:1">
        <strong>${it.guestName || payer.name}</strong><br>
        <span style="font-size:var(--text-xs);color:var(--color-text-muted)">${it.serviceName}${it.variantName ? ' — ' + it.variantName : ''}<br>${formatDateDisplay(it.date)} · ${formatTimeDisplay(it.time)}${it.twoDay && it.day2Date ? '<br>Day 2: ' + formatDateDisplay(it.day2Date) + ' · ' + formatTimeDisplay(it.time) + ' (+£' + Number(it.twoDayFee).toFixed(2) + ')' : ''}${bankHolidayFeeFor(it) > 0 ? '<br>Bank holiday fee +£' + bankHolidayFeeFor(it).toFixed(2) : ''}${extSummary(it) ? '<br>' + extSummary(it).replace(/[<>&]/g, '') : ''}</span>
      </span>
      <span class="value" style="text-align:right">
        £${itemTotal(it).toFixed(2)}<br>
        <button type="button" onclick="removeCartItem(${idx})" style="background:none;border:none;color:var(--color-error,#c0392b);font-size:var(--text-xs);cursor:pointer;text-decoration:underline">Remove</button>
      </span>
    </div>`).join('');
}

function updateSummary() {
  renderCartSidebar();

  // Draft (current appointment) summary block
  const hasDraft = !!draft.serviceId;
  document.getElementById('draft-summary').style.display = hasDraft ? '' : 'none';
  if (hasDraft) {
    document.getElementById('sum-service').textContent = draft.serviceName || '—';
    document.getElementById('sum-variant').textContent = draft.variantName || (draft.servicePrice ? '£' + draft.servicePrice.toFixed(0) : '—');
    document.getElementById('sum-guest').textContent   = draft.guestName || '—';
    document.getElementById('sum-date').textContent    = draft.date ? formatDateDisplay(draft.date) : '—';
    document.getElementById('sum-time').textContent    = draft.time ? formatTimeDisplay(draft.time) : '—';
    document.getElementById('sum-day2-row').style.display   = draft.twoDay ? '' : 'none';
    document.getElementById('sum-twoday-row').style.display = draft.twoDay ? '' : 'none';
    document.getElementById('sum-day2').textContent   = draft.twoDay && draft.day2Date ? formatDateDisplay(draft.day2Date) + (draft.time ? ' · ' + formatTimeDisplay(draft.time) : '') : 'The next day, same time';
    document.getElementById('sum-twoday').textContent = '£' + Number(draft.twoDayFee || 0).toFixed(2);
    const bhFee = bankHolidayFeeFor(draft);
    document.getElementById('sum-bh-row').style.display = bhFee > 0 ? '' : 'none';
    document.getElementById('sum-bh').textContent = '£' + bhFee.toFixed(2);
    if (bhFee > 0) document.getElementById('sum-bh-label').textContent = 'Bank holiday fee (' + (BANK_HOLIDAYS[draft.date] || BANK_HOLIDAYS[draft.day2Date] || 'bank holiday') + ')';
    if (draft.addons.length) {
      document.getElementById('sum-addons-row').style.display = '';
      document.getElementById('sum-addons').textContent = draft.addons.map(a => a.name).join(', ');
    } else {
      document.getElementById('sum-addons-row').style.display = 'none';
    }
  }

  // Combined totals = everything in the cart + the in-progress draft
  const total   = cartTotal() + draftTotal();
  const deposit = cartDeposit() + (hasDraft ? draftDeposit() : 0);
  const balance = total - deposit;
  document.getElementById('sum-total-label').textContent = cart.length ? 'Combined Total' : 'Total Price';
  document.getElementById('sum-total').textContent   = total   ? '£' + total.toFixed(2)   : '—';
  document.getElementById('sum-deposit').textContent = deposit ? '£' + deposit.toFixed(2) : '—';
  document.getElementById('sum-balance').textContent = balance ? '£' + balance.toFixed(2) : '—';
}
function draftDeposit() { return getDeposit(draftTotal()); }

function formatDateDisplay(d) {
  if (!d) return '—';
  return new Date(d + 'T12:00:00').toLocaleDateString('en-GB', { weekday:'long', day:'numeric', month:'long', year:'numeric' });
}
function formatTimeDisplay(t) {
  if (!t) return '—';
  const [h, m] = t.split(':');
  const hr = parseInt(h);
  return `${hr > 12 ? hr - 12 : (hr === 0 ? 12 : hr)}:${m} ${hr >= 12 ? 'PM' : 'AM'}`;
}

// Init
updateSummary();
if (draft.serviceId) {
  document.querySelector(`[data-service-id="${draft.serviceId}"]`)?.classList.add('selected');
}
</script>

<script src="/assets/js/main.js"></script>
</body>
</html>
