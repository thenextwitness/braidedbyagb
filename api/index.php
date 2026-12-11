<?php
// ============================================================
// BraidedbyAGB — API Router
// FILE: /api/index.php
// ============================================================
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/stripe.php';

header('Content-Type: application/json');
header('X-Content-Type-Options: nosniff');

// Global error handler — always return JSON, never empty
set_exception_handler(function(Throwable $e) {
    error_log('API fatal: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) header('Content-Type: application/json');
    http_response_code(500);
    echo json_encode(['error' => 'Server error. Please try again or contact us.']);
    exit;
});

$endpoint = sanitize($_GET['endpoint'] ?? '');

// Retired endpoints (removed 2026-10). They took the browser's word that a card
// payment had happened (confirm-*), charged any amount it sent (create-*-intent)
// or let anyone overwrite a booking's receipt; pay-booking marked a deposit paid from
// an unverified ID. Nothing calls them any more; the
// live checkout uses cart-intent / order-intent + Stripe-verified finalize.
// Answer 410 so a stale page fails loudly instead of creating a fake "paid" record.
if (in_array($endpoint, ['confirm-booking', 'confirm-cart', 'confirm-order',
                         'create-payment-intent', 'create-order-payment-intent',
                         'upload-receipt', 'pay-booking'], true)) {
    jsonResponse(['error' => 'This page is out of date. Please refresh and try again.'], 410);
}

switch ($endpoint) {

    // ── SLOTS ─────────────────────────────────────────────
    // Availability now comes from the one canonical builder in
    // includes/scheduling.php (availableSlotsForDay), which honours day/slot
    // blocks, the booking buffer, the opening-hours grid (Settings, default 09:30–21:00) and duration-aware
    // capacity. Behaviour is identical at capacity 1 (the default).
    case 'slots':
        $date      = sanitize($_GET['date'] ?? '');
        $serviceId = (int)($_GET['service_id'] ?? 0);
        if (!$date || !$serviceId) jsonResponse(['error' => 'Missing parameters'], 400);
        $db   = getDB();

        // Duration of the chosen OPTION when given (options can be much longer
        // than the service's own time), else the service's.
        $variantId = (int)($_GET['variant_id'] ?? 0);
        $stmt = $db->prepare("SELECT COALESCE(NULLIF(sv.duration_mins,0), NULLIF(s.duration_mins,0), 60)
                              FROM services s LEFT JOIN service_variants sv ON sv.id = ? AND sv.service_id = s.id
                              WHERE s.id = ?");
        $stmt->execute([$variantId ?: null, $serviceId]);
        $newDurMins = (int)($stmt->fetchColumn() ?: 60);

        // Long styles (longer than the normal day): one long day, or two days in a row.
        if (!empty($_GET['two_day']) && isLongDuration($newDurMins)) {
            jsonResponse(['slots' => availableTwoDaySlots($date, $newDurMins), 'mode' => 'two_day',
                          'part_mins' => twoDayPartMins($newDurMins), 'day2' => date('Y-m-d', strtotime($date . ' +1 day'))]);
        }
        jsonResponse(['slots' => availableSlotsForDay($date, $newDurMins),
                      'mode' => isLongDuration($newDurMins) ? 'long_day' : 'normal', 'duration_mins' => $newDurMins]);
        break;

    // ── AVAILABILITY ──────────────────────────────────────
    case 'availability':
        $year  = (int)($_GET['year']  ?? date('Y'));
        $month = (int)($_GET['month'] ?? date('n'));
        $db    = getDB();
        // Only return fully blocked dates (time_slot IS NULL) — partial slot blocks
        // do not grey out the whole date on the public calendar.
        $stmt  = $db->prepare("SELECT DISTINCT avail_date FROM availability WHERE YEAR(avail_date)=? AND MONTH(avail_date)=? AND is_blocked=1 AND time_slot IS NULL");
        $stmt->execute([$year, $month]);
        jsonResponse(['blocked' => array_column($stmt->fetchAll(), 'avail_date')]);
        break;

    // ── ADD-ONS ───────────────────────────────────────────
    case 'addons':
        $serviceId = (int)($_GET['service_id'] ?? 0);
        if (!$serviceId) jsonResponse(['addons' => []]);
        $db = getDB();
        // Per-service add-ons only — each service owns its add-ons and their prices.
        $stmt = $db->prepare("
            SELECT id, name, price
            FROM service_addons
            WHERE is_active = 1 AND service_id = ?
            ORDER BY id ASC
        ");
        $stmt->execute([$serviceId]);
        jsonResponse(['addons' => $stmt->fetchAll()]);
        break;

    // ── PIPELINE ──────────────────────────────────────────
    case 'pipeline':
        $serviceId = (int)($_GET['service_id'] ?? 0);
        if (!$serviceId) jsonResponse(['products' => []]);
        jsonResponse(['products' => getLinkedProducts($serviceId)]);
        break;

    // ── VALIDATE DISCOUNT ─────────────────────────────────
    // ── One-click unsubscribe from marketing emails (batch messages, "we miss
    //    you"). The link shows one button: a plain GET never unsubscribes,
    //    because some inboxes open links automatically to scan them.
    case 'unsubscribe':
        header('Content-Type: text/html; charset=utf-8');
        $tok = preg_replace('/[^a-f0-9]/', '', strtolower((string)($_GET['t'] ?? $_POST['t'] ?? '')));
        $who = null;
        if (strlen($tok) === 32) {
            $q = getDB()->prepare("SELECT id, name, email_optin FROM customers WHERE unsubscribe_token = ?");
            $q->execute([$tok]);
            $who = $q->fetch() ?: null;
        }
        $done = false;
        if ($who && $_SERVER['REQUEST_METHOD'] === 'POST') {
            getDB()->prepare("UPDATE customers SET email_optin = 0, email_optin_changed_at = NOW(), email_optin_source = 'unsubscribe' WHERE id = ?")->execute([(int)$who['id']]);
            $done = true;
        }
        $first = $who ? htmlspecialchars(trim(explode(' ', (string)$who['name'])[0]), ENT_QUOTES, 'UTF-8') : '';
        $t = htmlspecialchars($tok, ENT_QUOTES, 'UTF-8');
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
           . '<title>Email preferences — BraidedbyAGB</title><style>body{margin:0;background:#F9EEF9;font-family:Lato,Arial,sans-serif;color:#1A0014}'
           . '.c{max-width:480px;margin:60px auto;background:#fff;border-radius:14px;overflow:hidden;box-shadow:0 2px 8px rgba(75,0,130,.12)}'
           . '.h{background:linear-gradient(135deg,#4B0082,#800080);color:#D4AF37;text-align:center;padding:22px;font-weight:700;letter-spacing:2px;font-size:13px}'
           . '.b{padding:28px;text-align:center}h1{color:#4B0082;font-size:22px;margin:0 0 12px}p{line-height:1.6}'
           . 'button,a.k{display:inline-block;background:#800080;color:#fff;border:0;border-radius:6px;padding:12px 24px;font-weight:700;font-size:14px;text-decoration:none;cursor:pointer}</style></head><body>'
           . '<div class="c"><div class="h">BRAIDEDBYAGB</div><div class="b">';
        if (!$who) {
            echo '<h1>Link not recognised</h1><p>This unsubscribe link isn\'t valid. You can change your email choices in your account, or WhatsApp us and we\'ll do it for you.</p>';
        } elseif ($done || (int)$who['email_optin'] === 0) {
            echo "<h1>You're unsubscribed</h1><p>{$first}, you won't get any more marketing emails from us. You'll still receive emails about bookings you make.</p>"
               . '<p>Changed your mind? Turn emails back on any time in <a href="/account/profile">your account</a>.</p>';
        } else {
            echo "<h1>Unsubscribe, {$first}?</h1><p>You'll stop getting offers and \"we miss you\" emails. Emails about bookings you make will still come.</p>"
               . '<form method="POST" action="/api/unsubscribe"><input type="hidden" name="t" value="' . $t . '"><button>Unsubscribe me</button></form>';
        }
        echo '</div></div></body></html>';
        exit;

    case 'validate-discount':
        $code = strtoupper(sanitize($_GET['code'] ?? ''));
        if (!$code) jsonResponse(['valid' => false, 'error' => 'No code provided']);
        $db   = getDB();
        $stmt = $db->prepare("SELECT * FROM discount_codes WHERE code=? AND is_active=1 AND (uses_limit IS NULL OR uses_count < uses_limit) AND (expiry_date IS NULL OR expiry_date >= CURDATE()) LIMIT 1");
        $stmt->execute([$code]);
        $discount = $stmt->fetch();
        if (!$discount) jsonResponse(['valid' => false, 'error' => 'Invalid or expired discount code.']);
        jsonResponse(['valid' => true, 'code' => $code, 'type' => $discount['type'], 'value' => (float)$discount['value']]);
        break;

    // ── CART INTENT (pending-first booking + Payment Element) ─────────
    // Replaces the old create-payment-intent + confirm-cart two-step. Writes
    // the bookings as PENDING (deposit_paid=0) FIRST so the appointment slots
    // are held during the redirect, then (for card/Klarna/Clearpay/PayPal via
    // Stripe) creates a PaymentIntent with automatic_payment_methods and returns
    // its client_secret. Bank-transfer bookings are created and acknowledged
    // exactly as before. Stripe confirmation emails are sent by finalize (on
    // payment success), never here.
    case 'cart-intent':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonResponse(['error' => 'Method not allowed'], 405);
        $data   = json_decode(file_get_contents('php://input'), true) ?? [];
        $payer  = $data['payer'] ?? [];
        $items  = $data['items'] ?? [];
        $method = $data['payment_method'] ?? '';

        if (empty($payer['name']) || empty($payer['email']) || empty($payer['phone'])) {
            jsonResponse(['error' => 'Missing payer details'], 400);
        }
        if (!is_array($items) || count($items) === 0) {
            jsonResponse(['error' => 'Your cart is empty'], 400);
        }
        if (!in_array($method, ['stripe', 'bank_transfer'], true)) {
            jsonResponse(['error' => 'Invalid payment method'], 400);
        }
        foreach ($items as $idx => $it) {
            foreach (['service_id', 'date', 'time'] as $f) {
                if (empty($it[$f])) jsonResponse(['error' => 'Appointment ' . ($idx + 1) . " is missing: $f"], 400);
            }
        }
        // Anti-tampering: re-price every appointment from the database. A total or
        // deposit more than 1p away from the real price is refused (stale page or
        // edited request). Within 1p we keep the page's figures so the Stripe
        // charge equals the amount the customer saw. Pipeline product prices are
        // always taken from the database.
        $priceDb = getDB();
        foreach ($items as $idx => $it) {
            $sp = serverBookingItemPrice($priceDb, $it);
            if ($sp === null
                || abs((float)($it['total']   ?? -1) - $sp['total'])   > 0.01
                || abs((float)($it['deposit'] ?? -1) - $sp['deposit']) > 0.01) {
                error_log('cart-intent price mismatch on item ' . $idx . ': client ' . json_encode([$it['total'] ?? null, $it['deposit'] ?? null]) . ' server ' . json_encode($sp));
                jsonResponse(['error' => 'Prices have changed since you opened this page. Please refresh and try again.'], 409);
            }
            $items[$idx]['server_products']    = $sp['products'];
            $items[$idx]['server_two_day_fee'] = (float)($sp['two_day_fee'] ?? 0);
            $items[$idx]['server_bh_fee']      = (float)($sp['bank_holiday_fee'] ?? 0);
        }
        if ($method === 'stripe' && !stripeConfigured()) {
            jsonResponse(['error' => 'Card payment is not configured. Please use bank transfer.'], 500);
        }

        // ── Home service (mobile) — validated server-side, never trust client ──
        $svcLocation   = (($data['service_location'] ?? 'salon') === 'home') ? 'home' : 'salon';
        $travelAreaKey = $svcLocation === 'home' ? sanitize($data['travel_area'] ?? '') : '';
        $svcAddress    = $svcLocation === 'home' ? trim((string)($data['service_address'] ?? '')) : '';

        $travelFeeTable = [
            'farnborough'         => (float)getSetting('travel_fee_farnborough', '25'),
            'camberley_aldershot' => (float)getSetting('travel_fee_camberley_aldershot', '30'),
            'further'             => (float)getSetting('travel_fee_further', '45'),
        ];
        $homeMin   = (float)getSetting('home_service_min', '70');
        $travelFee = 0.0;

        if ($svcLocation === 'home') {
            if (!isset($travelFeeTable[$travelAreaKey])) {
                jsonResponse(['error' => 'Please choose a valid home-service area.'], 400);
            }
            if ($svcAddress === '' || mb_strlen($svcAddress) < 6) {
                jsonResponse(['error' => 'Please provide your full address for home service.'], 400);
            }
            // £70+ gate measured against the combined services total (client item totals,
            // consistent with how the deposit is computed).
            $servicesTotal = 0.0;
            foreach ($items as $it) $servicesTotal += (float)($it['total'] ?? 0);
            if ($servicesTotal < $homeMin) {
                jsonResponse(['error' => 'Home service is available on bookings £' . number_format($homeMin, 0) . ' and above.'], 400);
            }
            $travelFee = $travelFeeTable[$travelAreaKey];
        }

        // Authoritative amount charged now (pence) = deposit + full travel fee —
        // or, when the customer chose a pay-in-3 method (Klarna/Clearpay), the FULL
        // services price + travel: Klarna/Clearpay pay us in full and the customer
        // repays them in 3, so the deposit is simply their first instalment and
        // nothing is due on the day. Only honoured for card/Stripe payments.
        // Matches the amount the Payment Element was updated to client-side.
        $payFull      = $method === 'stripe' && (($data['pay_mode'] ?? '') === 'full');
        $depositTotal = 0.0; $itemsTotal = 0.0;
        foreach ($items as $it) {
            $depositTotal += (float)($it['deposit'] ?? 0);
            $itemsTotal   += (float)($it['total'] ?? 0);
        }
        $chargeTotal  = ($payFull ? $itemsTotal : $depositTotal) + $travelFee;
        // "Spread the full price" (owner-approved 23 Nov 2026): only instalment
        // methods, matching the Payment Element the client saw.
        $spreadTypes = null;
        if ($payFull) {
            $allowed     = ['klarna', 'afterpay_clearpay', 'paypal'];
            $spreadTypes = array_values(array_intersect($allowed, array_map('strval', (array)($data['spread_types'] ?? $allowed))));
            if (!$spreadTypes) $spreadTypes = $allowed;
        }
        $depositPence = (int) round($chargeTotal * 100);
        if ($method === 'stripe' && $depositPence < 30) {
            jsonResponse(['error' => 'Amount is too small to charge by card.'], 400);
        }

        // Shared group reference (created up-front so it can be stamped into the
        // PaymentIntent metadata for finalization).
        $groupRef = 'AGBC' . date('Y') . strtoupper(bin2hex(random_bytes(3)));

        // For card payments create the PaymentIntent BEFORE writing rows so a
        // Stripe failure leaves nothing behind.
        $clientSecret = null; $piId = null;
        if ($method === 'stripe') {
            try {
                $intent = stripeCreatePaymentIntent($depositPence, 'gbp', [
                    'kind'      => 'cart',
                    'group_ref' => $groupRef,
                    'pay_mode'  => $payFull ? 'full' : 'deposit',   // read by finalizeCartPayment
                    'source'    => 'braidedbyagb_booking',
                ], 'cart_' . $groupRef, $spreadTypes);
                $clientSecret = $intent['client_secret'] ?? null;
                $piId         = $intent['id'] ?? null;
            } catch (Throwable $e) {
                error_log('cart-intent PI error: ' . $e->getMessage());
                jsonResponse(['error' => 'Payment could not be initiated. Please try again.'], 500);
            }
            if (!$clientSecret || !$piId) jsonResponse(['error' => 'Payment could not be initiated. Please try again.'], 500);
        }

        $db = getDB();
        $db->beginTransaction();
        try {
            $customerId = findOrCreateCustomer(
                $db,
                sanitize($payer['name']),
                sanitizeEmail($payer['email']),
                sanitize($payer['phone']),
                (int)($payer['email_optin'] ?? 1)
            );
            if (!$customerId) { $db->rollBack(); jsonResponse(['error' => 'Could not create your customer record.'], 500); }

            if (isCustomerBlocked($db, $customerId)) {
                $db->rollBack();
                jsonResponse(['error' => 'We are unable to accept your booking at this time. Please contact us directly.'], 403);
            }

            $durStmt = $db->prepare("
                SELECT COALESCE(NULLIF(sv.duration_mins,0), NULLIF(s.duration_mins,0), 60) AS dur
                FROM services s LEFT JOIN service_variants sv ON sv.id = ? WHERE s.id = ?
            ");
            $insBooking = $db->prepare("
                INSERT INTO bookings
                    (booking_ref, cart_group_ref, customer_id, guest_name, service_id, variant_id,
                     booked_date, booked_time, payment_method, deposit_amount, deposit_paid,
                     total_price, remaining_balance, client_notes, policy_accepted, status,
                     service_location, travel_area, travel_fee, service_address, media_consent,
                     duration_mins, day2_date, day2_time, two_day_fee, bank_holiday_fee,
                     ext_requested, ext_colours, ext_notes)
                VALUES (?,?,?,?,?,?,?,?,?,?,0,?,?,?,1,'pending', ?,?,?,?,?, ?,?,?,?,?, ?,?,?)
            ");
            $insAddon   = $db->prepare("INSERT INTO booking_addons (booking_id, addon_id, price_charged) SELECT ?, id, price FROM service_addons WHERE id=?");
            $insPayment = $db->prepare("
                INSERT INTO payments (booking_id, stripe_id, amount, type, method, status, confirmed_by, confirmed_at)
                VALUES (?,?,?,'deposit',?, 'pending', NULL, NULL)
            ");

            $accepted = []; $createdRefs = []; $createdIds = []; $wholeDay = [];
            // Styles that don't use extensions never take an extensions request.
            $extOffered = function (int $sid) use ($db): bool {
                try { $q = $db->prepare("SELECT offers_extensions FROM services WHERE id = ?"); $q->execute([$sid]); $v = $q->fetchColumn(); return $v === false || (int)$v === 1; }
                catch (Throwable $e) { return true; }
            };
            foreach ($items as $idx => $it) {
                $serviceId = (int)$it['service_id'];
                $variantId = !empty($it['variant_id']) ? (int)$it['variant_id'] : null;
                $date      = sanitize($it['date']);
                $time      = sanitize($it['time']);

                $durStmt->execute([$variantId, $serviceId]);
                $durRow = $durStmt->fetch();
                $dur    = ($durRow && (int)$durRow['dur'] > 0) ? (int)$durRow['dur'] : 60;

                // Long styles (owner-approved 23 Nov 2026): one long day (whole day,
                // early start) or two days in a row (half each day, same start, fee).
                $twoDay  = !empty($it['two_day']);
                $isLong  = isLongDuration($dur);
                if ($twoDay && !$isLong) {
                    $db->rollBack();
                    jsonResponse(['error' => 'Two-day appointments are only for long styles. Please refresh and try again.'], 400);
                }
                $dayDur  = $twoDay ? twoDayPartMins($dur) : $dur;
                $date2   = $twoDay ? date('Y-m-d', strtotime($date . ' +1 day')) : null;
                $daysToCheck = $twoDay ? [$date, $date2] : [$date];

                $outside = false;
                foreach ($daysToCheck as $dHrs) if (!withinBusinessHours($time, $dayDur, $dHrs)) $outside = true;
                if ($outside) {
                    $db->rollBack();
                    jsonResponse(['error' => "The {$time} slot on {$date} is outside opening hours. Please pick another time."], 409);
                }
                foreach ($daysToCheck as $dChk) {
                    if (!isSlotAvailable($dChk, $time, $dayDur)) {
                        $db->rollBack();
                        jsonResponse(['error' => "The {$time} slot on {$dChk} was just taken. Please review your cart and pick another time."], 409);
                    }
                }
                $start = strtotime($date . ' ' . $time);
                $end   = $start + $dayDur * 60;
                foreach ($daysToCheck as $dChk) {
                    $s0 = strtotime($dChk . ' ' . $time); $e0 = $s0 + $dayDur * 60;
                    // A one-day long appointment needs the whole day to itself, even within one cart.
                    if (!empty($wholeDay[$dChk]) || (!$twoDay && $isLong && !empty($accepted[$dChk]))) {
                        $db->rollBack();
                        jsonResponse(['error' => "A long appointment needs the whole of {$dChk} to itself. Please choose another day for one of the appointments in your cart."], 409);
                    }
                    foreach (($accepted[$dChk] ?? []) as $win) {
                        if ($s0 < $win[1] && $e0 > $win[0]) {
                            $db->rollBack();
                            jsonResponse(['error' => "Two appointments in your cart overlap at {$time} on {$dChk}. Please adjust the times."], 409);
                        }
                    }
                }

                if (!empty($it['ext_requested']) && !$extOffered($serviceId)) $it['ext_requested'] = 0;
                $guest = trim((string)($it['guest_name'] ?? ''));
                if ($guest === '' || strcasecmp($guest, 'myself') === 0) $guest = null;
                else $guest = sanitize($guest);

                $itTotal   = (float)($it['total'] ?? 0);
                $itDeposit = (float)($it['deposit'] ?? 0);
                $itBalance = round($itTotal - $itDeposit, 2);

                // Travel fee is a per-visit charge — record it on the FIRST booking
                // of the cart only, so it is never double-counted across appointments.
                $travelFeeForRow = ($idx === 0) ? $travelFee : 0.0;

                // Per-appointment photo/video consent
                $mediaConsent = in_array(($it['media_consent'] ?? 'none'), ['none', 'hair', 'hair_face'], true)
                    ? $it['media_consent'] : 'none';

                $ref = generateBookingRef();
                $insBooking->execute([
                    $ref, $groupRef, $customerId, $guest, $serviceId, $variantId,
                    $date, $time, $method, $itDeposit, $itTotal, $itBalance, sanitize($it['notes'] ?? ''),
                    $svcLocation,
                    $svcLocation === 'home' ? $travelAreaKey : null,
                    $travelFeeForRow,
                    $svcLocation === 'home' ? $svcAddress : null,
                    $mediaConsent,
                    $twoDay ? $dayDur : null,
                    $date2,
                    $twoDay ? $time : null,
                    $twoDay ? (float)($it['server_two_day_fee'] ?? 0) : 0.0,
                    (float)($it['server_bh_fee'] ?? 0),
                    !empty($it['ext_requested']) ? 1 : 0,
                    !empty($it['ext_requested']) ? (extColoursLabel($it['ext_colours'] ?? []) ?: null) : null,
                    !empty($it['ext_requested']) ? (mb_substr(trim(sanitize((string)($it['ext_notes'] ?? ''))), 0, 500) ?: null) : null,
                ]);
                $bookingId = (int)$db->lastInsertId();

                if (!empty($it['addons']) && is_array($it['addons'])) {
                    foreach ($it['addons'] as $a) $insAddon->execute([$bookingId, (int)$a]);
                }
                if (!empty($it['server_products'])) {
                    $oRef   = generateOrderRef();
                    $pTotal = array_sum($it['server_products']);   // database prices, not the browser's
                    $db->prepare("INSERT INTO orders (order_ref, customer_id, booking_id, subtotal, total, status, delivery_type, payment_method, from_pipeline) VALUES (?,?,?,?,?,'pending','shipping',?,1)")
                       ->execute([$oRef, $customerId, $bookingId, $pTotal, $pTotal, $method]);
                    $orderId = (int)$db->lastInsertId();
                    $isP = $db->prepare("INSERT INTO order_items (order_id, product_id, quantity, price_charged) VALUES (?,?,1,?)");
                    foreach ($it['server_products'] as $prodId => $prodPrice) $isP->execute([$orderId, (int)$prodId, (float)$prodPrice]);
                }

                $insPayment->execute([$bookingId, $piId, $itDeposit, $method]);

                foreach ($daysToCheck as $dChk) {
                    $s0 = strtotime($dChk . ' ' . $time);
                    $accepted[$dChk][] = [$s0, $s0 + $dayDur * 60];
                }
                if (!$twoDay && $isLong) $wholeDay[$date] = true;
                $createdRefs[]     = $ref;
                $createdIds[]      = $bookingId;
            }

            $db->commit();
            // Website visitors card: remember where this client came from.
            require_once __DIR__ . '/../includes/visits.php';
            visitTagBookings($db, $createdIds);
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('cart-intent error: ' . $e->getMessage());
            jsonResponse(['error' => 'Your booking could not be saved. Please contact us directly.'], 500);
        }

        if ($method === 'stripe') {
            // Payment pending — emails are sent by finalize on success.
            jsonResponse(['success' => true, 'client_secret' => $clientSecret, 'group_ref' => $groupRef, 'ref' => $createdRefs[0] ?? '']);
        }

        // Bank transfer — acknowledge immediately (unchanged behaviour).
        try {
            if (is_readable(__DIR__ . '/../includes/mailer.php')) {
                require_once __DIR__ . '/../includes/mailer.php';
                $in    = implode(',', array_fill(0, count($createdIds), '?'));
                $eStmt = $db->prepare("
                    SELECT b.*, s.name AS service_name, sv.variant_name
                    FROM bookings b
                    JOIN services s ON s.id = b.service_id
                    LEFT JOIN service_variants sv ON sv.id = b.variant_id
                    WHERE b.id IN ($in)
                    ORDER BY b.booked_date ASC, b.booked_time ASC
                ");
                $eStmt->execute($createdIds);
                $emailItems = $eStmt->fetchAll();
                $payerArr   = ['name' => sanitize($payer['name']), 'email' => sanitizeEmail($payer['email']), 'phone' => sanitize($payer['phone'])];
                emailCartConfirmation($payerArr, $emailItems, $groupRef, 'bank_transfer');
                emailAdminNewCartBooking($payerArr, $emailItems, $groupRef);
            }
        } catch (Throwable $e) {
            error_log('cart-intent (bank) email error (non-fatal): ' . $e->getMessage());
        }
        jsonResponse(['success' => true, 'group_ref' => $groupRef, 'refs' => $createdRefs]);
        break;

    // ── ORDER INTENT (pending-first shop order + Payment Element) ─────
    // Replaces create-order-payment-intent + confirm-order. Writes the order as
    // PENDING, then for Stripe creates a PaymentIntent (automatic_payment_methods)
    // and returns its client_secret. Stock decrement, discount usage and
    // confirmation emails happen in finalize on payment success, so abandoned
    // card checkouts never consume stock. Bank transfer keeps prior behaviour.
    case 'order-intent':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonResponse(['error' => 'Method not allowed'], 405);
        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        foreach (['items','name','email','phone','payment_method','total'] as $f) {
            if (empty($data[$f])) jsonResponse(['error' => 'Missing: ' . $f], 400);
        }
        $method = $data['payment_method'];
        if (!in_array($method, ['stripe', 'bank_transfer'], true)) jsonResponse(['error' => 'Invalid payment method'], 400);
        if ($method === 'stripe' && !stripeConfigured()) {
            jsonResponse(['error' => 'Card payment is not configured. Please use bank transfer.'], 500);
        }

        $db = getDB();
        // Anti-tampering: every product must be on sale at exactly the database
        // price, in a positive whole quantity (a negative quantity would have
        // reduced the bill). Prices are then pinned to the database value.
        if (!is_array($data['items'])) jsonResponse(['error' => 'Your basket is empty'], 400);
        foreach ($data['items'] as $i => $item) {
            $pid = (int)($item['productId'] ?? 0);
            $vid = !empty($item['variantId']) ? (int)$item['variantId'] : null;
            $qty = filter_var($item['quantity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 99]]);
            $real = $pid > 0 ? serverProductPrice($db, $pid, $vid) : null;
            if ($qty === false || $real === null || abs((float)($item['price'] ?? -1) - $real) > 0.005) {
                error_log('order-intent price/qty mismatch on item ' . $i . ': ' . json_encode($item) . ' real ' . json_encode($real));
                jsonResponse(['error' => 'Your basket is out of date. Please refresh and try again.'], 409);
            }
            $data['items'][$i]['price']    = $real;
            $data['items'][$i]['quantity'] = $qty;
        }
        $db->beginTransaction();
        try {
            // NULL optin: a shop order must never change an email preference.
            $customerId = findOrCreateCustomer(
                $db,
                sanitize($data['name']),
                sanitizeEmail($data['email']),
                sanitize($data['phone'])
            );

            $discountAmount = 0; $discountCodeId = null;
            if (!empty($data['discount_code'])) {
                $dStmt = $db->prepare("SELECT * FROM discount_codes WHERE code=? AND is_active=1 AND (uses_limit IS NULL OR uses_count < uses_limit) AND (expiry_date IS NULL OR expiry_date >= CURDATE())");
                $dStmt->execute([strtoupper($data['discount_code'])]);
                $dc = $dStmt->fetch();
                if ($dc) {
                    $sub            = array_reduce($data['items'], fn($s,$i) => $s + $i['price'] * $i['quantity'], 0);
                    $discountAmount = $dc['type'] === 'percent' ? $sub * ($dc['value'] / 100) : min((float)$dc['value'], $sub);
                    $discountCodeId = $dc['id'];
                }
            }

            $sub      = array_reduce($data['items'], fn($s,$i) => $s + $i['price'] * $i['quantity'], 0);
            $shipping = $data['delivery_type'] === 'local_pickup' ? 0 : ($sub >= 50 ? 0 : 3.99);
            $total    = max(0, $sub - $discountAmount) + $shipping;
            $ref      = generateOrderRef();

            $stmt = $db->prepare("
                INSERT INTO orders
                    (order_ref, customer_id, subtotal, discount_amount, discount_code_id, shipping_cost,
                     total, status, delivery_type, delivery_address, payment_method, payment_status, stripe_payment_id)
                VALUES (?,?,?,?,?,?,?,'pending',?,?,?, 'pending', '')
            ");
            $stmt->execute([
                $ref, $customerId, $sub, $discountAmount, $discountCodeId, $shipping, $total,
                $data['delivery_type'], sanitize($data['delivery_address'] ?? ''), $method,
            ]);
            $orderId = (int)$db->lastInsertId();

            $iStmt = $db->prepare("INSERT INTO order_items (order_id, product_id, variant_id, quantity, price_charged) VALUES (?,?,?,?,?)");
            foreach ($data['items'] as $item) {
                $iStmt->execute([$orderId, (int)$item['productId'], $item['variantId'] ? (int)$item['variantId'] : null, (int)$item['quantity'], (float)$item['price']]);
            }

            // Bank transfer: reserve stock + discount usage now, acknowledge now
            // (mirrors previous confirm-order behaviour; payment stays pending).
            if ($method === 'bank_transfer') {
                foreach ($data['items'] as $item) {
                    decrementProductStock($db, (int)$item['productId'], !empty($item['variantId']) ? (int)$item['variantId'] : null, (int)$item['quantity']);
                }
                if ($discountCodeId) $db->prepare("UPDATE discount_codes SET uses_count = uses_count + 1 WHERE id=?")->execute([$discountCodeId]);
                // Remembered so cancelling the order puts the stock back (syncOrderStock).
                // Never allowed to fail the order.
                try { $db->prepare("UPDATE orders SET stock_deducted = 1 WHERE id = ?")->execute([$orderId]); }
                catch (Throwable $e) { error_log('order-intent stock flag: ' . $e->getMessage()); }
            }

            $db->commit();
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('order-intent error: ' . $e->getMessage());
            jsonResponse(['error' => 'Order could not be saved. Please try again or contact us.'], 500);
        }

        if ($method === 'stripe') {
            $totalPence = (int) round($total * 100);
            if ($totalPence < 30) jsonResponse(['error' => 'Order total is too small to charge by card.'], 400);
            try {
                $intent = stripeCreatePaymentIntent($totalPence, 'gbp', [
                    'kind'      => 'order',
                    'order_id'  => $orderId,
                    'order_ref' => $ref,
                    'source'    => 'braidedbyagb_shop',
                ], 'order_' . $orderId);
                $cs  = $intent['client_secret'] ?? null;
                $pid = $intent['id'] ?? null;
                if (!$cs || !$pid) throw new RuntimeException('No client secret');
                $db->prepare("UPDATE orders SET stripe_payment_id=? WHERE id=?")->execute([$pid, $orderId]);
                jsonResponse(['success' => true, 'client_secret' => $cs, 'ref' => $ref]);
            } catch (Throwable $e) {
                error_log('order-intent PI error: ' . $e->getMessage());
                // Void the unpaid pending order so it doesn't linger.
                $db->prepare("UPDATE orders SET status='cancelled' WHERE id=? AND payment_status='pending'")->execute([$orderId]);
                jsonResponse(['error' => 'Payment could not be initiated. Please try again.'], 500);
            }
        }

        // Bank transfer — acknowledge immediately (unchanged behaviour).
        try {
            if (is_readable(__DIR__ . '/../includes/mailer.php')) {
                require_once __DIR__ . '/../includes/mailer.php';
                $customer = ['name' => sanitize($data['name']), 'email' => sanitizeEmail($data['email'])];
                $orderRow = $db->query("SELECT * FROM orders WHERE id={$orderId}")->fetch();
                emailOrderConfirmation($orderRow, $customer, $data['items']);
                emailAdminNewOrder($orderRow, $customer, $data['items']);
            }
        } catch (Throwable $e) {
            error_log('order-intent (bank) email error (non-fatal): ' . $e->getMessage());
        }
        jsonResponse(['success' => true, 'ref' => $ref]);
        break;

    // ── PAY-BOOKING INTENT (deposit link, pay.php + Payment Element) ──
    // The booking already exists (admin-generated link). Validate the token,
    // create a PaymentIntent for the deposit, and return its client_secret.
    // finalize marks the deposit paid, clears the token and emails the receipt.
    case 'pay-booking-intent':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonResponse(['error' => 'Method not allowed'], 405);
        if (!stripeConfigured()) jsonResponse(['error' => 'Card payment is not configured.'], 500);
        $body  = json_decode(file_get_contents('php://input'), true) ?? [];
        $token = sanitize($body['token'] ?? '');
        if (!$token) jsonResponse(['error' => 'Missing token'], 400);

        $db   = getDB();
        $stmt = $db->prepare("
            SELECT id, booking_ref, deposit_amount, remaining_balance, payment_method_allowed, admin_created
            FROM bookings
            WHERE payment_token = ? AND deposit_paid = 0 AND status NOT IN ('cancelled','completed')
            LIMIT 1
        ");
        $stmt->execute([$token]);
        $bk = $stmt->fetch();
        if (!$bk) jsonResponse(['error' => 'Payment link is invalid or has already been used.'], 409);
        // Owner-made bookings hold their time only once paid: refuse if taken meanwhile.
        if (!empty($bk['admin_created']) && ($why = unpaidOwnerBookingClash((int)$bk['id']))) {
            jsonResponse(['error' => $why . ' Nothing has been charged. Please contact us for another time.'], 409);
        }

        // "Spread the full price" (owner-approved 23 Nov 2026): the full amount
        // (deposit + balance) with instalment methods only.
        $payFull = ($body['pay_mode'] ?? '') === 'full' && ($bk['payment_method_allowed'] ?? 'both') !== 'bank_transfer';
        $spread  = null;
        if ($payFull) {
            $allowedTypes = ['klarna', 'afterpay_clearpay', 'paypal'];
            $spread = array_values(array_intersect($allowedTypes, array_map('strval', (array)($body['spread_types'] ?? $allowedTypes))));
            if (!$spread) $spread = $allowedTypes;
        }
        $amount = $payFull ? (float)$bk['deposit_amount'] + (float)$bk['remaining_balance'] : (float)$bk['deposit_amount'];
        $pence  = (int) round($amount * 100);
        if ($pence < 30) jsonResponse(['error' => 'Deposit amount is invalid.'], 400);
        try {
            $intent = stripeCreatePaymentIntent($pence, 'gbp', [
                'kind'        => 'pay-booking',
                'booking_id'  => (int)$bk['id'],
                'booking_ref' => $bk['booking_ref'],
                'pay_mode'    => $payFull ? 'full' : 'deposit',
                'source'      => 'braidedbyagb_pay_link',
            ], 'paybk_' . $bk['id'] . ($payFull ? '_full_' . implode('-', $spread) : ''), $spread);
            $cs = $intent['client_secret'] ?? null;
            if (!$cs) throw new RuntimeException('No client secret');
            jsonResponse(['success' => true, 'client_secret' => $cs, 'ref' => $bk['booking_ref']]);
        } catch (Throwable $e) {
            error_log('pay-booking-intent PI error: ' . $e->getMessage());
            jsonResponse(['error' => 'Payment could not be initiated. Please try again.'], 500);
        }
        break;

    // ── PAY-EXTENSIONS INTENT (pay.php?ext=…) ──────────────────────
    // The owner priced the client's extension request; the link token finds the
    // booking and the amount always comes from the database.
    case 'pay-extensions-intent':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonResponse(['error' => 'Method not allowed'], 405);
        if (!stripeConfigured()) jsonResponse(['error' => 'Card payment is not configured.'], 500);
        $body  = json_decode(file_get_contents('php://input'), true) ?? [];
        $token = sanitize($body['token'] ?? '');
        if (!$token) jsonResponse(['error' => 'Missing token'], 400);
        $db   = getDB();
        $stmt = $db->prepare("SELECT id, booking_ref, ext_price FROM bookings
                              WHERE ext_token = ? AND ext_requested = 1 AND ext_paid = 0 AND ext_price IS NOT NULL
                                AND status NOT IN ('cancelled','late_cancelled','rejected') LIMIT 1");
        $stmt->execute([$token]);
        $bk = $stmt->fetch();
        if (!$bk) jsonResponse(['error' => 'This payment link is invalid or has already been paid.'], 409);
        $pence = (int) round((float)$bk['ext_price'] * 100);
        if ($pence < 30) jsonResponse(['error' => 'Amount is invalid.'], 400);
        try {
            $intent = stripeCreatePaymentIntent($pence, 'gbp', [
                'kind'        => 'extensions',
                'booking_id'  => (int)$bk['id'],
                'booking_ref' => $bk['booking_ref'],
                'source'      => 'braidedbyagb_ext_link',
            ], 'payext_' . $bk['id'] . '_' . $pence, ['card']);
            $cs = $intent['client_secret'] ?? null;
            if (!$cs) throw new RuntimeException('No client secret');
            jsonResponse(['success' => true, 'client_secret' => $cs, 'ref' => $bk['booking_ref']]);
        } catch (Throwable $e) {
            error_log('pay-extensions-intent PI error: ' . $e->getMessage());
            jsonResponse(['error' => 'Payment could not be started. Please try again.'], 500);
        }
        break;

    // ── COURSE ENROLMENT INTENT (Phase D3) ────────────────────────────
    // Validates the public enrolment form, creates the customer + trainee
    // profile + enrolment + pending payment, then returns a Stripe client
    // secret (full payment). Under-18 requires guardian consent. Seats are
    // checked inside a FOR UPDATE txn so the last seat can't oversell.
    case 'course-enrol-intent':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonResponse(['error' => 'Method not allowed'], 405);
        $body     = json_decode(file_get_contents('php://input'), true) ?? [];
        $courseId = (int)($body['course_id'] ?? 0);
        $cohortId = ($body['cohort_id'] ?? '') === '' ? null : (int)$body['cohort_id'];
        $name     = trim(sanitize($body['name'] ?? ''));
        $email    = strtolower(trim((string)($body['email'] ?? '')));
        $dob      = trim((string)($body['date_of_birth'] ?? ''));
        $gName    = trim(sanitize($body['guardian_name'] ?? ''));
        $gContact = trim(sanitize($body['guardian_contact'] ?? ''));
        $gConsent = !empty($body['guardian_consent']);

        if ($name === '' || !validateEmail($email)) jsonResponse(['error' => 'Please enter your name and a valid email.'], 400);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dob) || !strtotime($dob)) jsonResponse(['error' => 'Please enter a valid date of birth.'], 400);

        $db = getDB();
        $cs = $db->prepare("SELECT * FROM courses WHERE id=? AND is_active=1");
        $cs->execute([$courseId]);
        $course = $cs->fetch();
        if (!$course) jsonResponse(['error' => 'That course is not available.'], 404);

        $under18 = strtotime($dob) > strtotime('-18 years');
        if ($under18 && ($gName === '' || $gContact === '' || !$gConsent)) {
            jsonResponse(['error' => 'A parent/guardian name, contact and consent are required for under-18s.'], 400);
        }

        $price = round((float)$course['price'], 2);
        $pence = (int) round($price * 100);
        require_once __DIR__ . '/../includes/courses.php';

        $db->beginTransaction();
        try {
            // Resolve or create the customer (a trainee is just a customer).
            $q = $db->prepare("SELECT id FROM customers WHERE email=?"); $q->execute([$email]);
            $customerId = (int)($q->fetchColumn() ?: 0);
            if (!$customerId) {
                $db->prepare("INSERT INTO customers (name,email) VALUES (?,?)")->execute([$name, $email]);
                $customerId = (int)$db->lastInsertId();
            }
            // Learner profile (DOB + guardian) — created/updated lazily.
            $db->prepare("INSERT INTO trainee_profiles (customer_id,date_of_birth,guardian_name,guardian_contact,guardian_consent)
                          VALUES (?,?,?,?,?)
                          ON DUPLICATE KEY UPDATE date_of_birth=VALUES(date_of_birth), guardian_name=VALUES(guardian_name),
                            guardian_contact=VALUES(guardian_contact), guardian_consent=VALUES(guardian_consent)")
               ->execute([$customerId, $dob, $gName ?: null, $gContact ?: null, $gConsent ? 1 : 0]);

            if ($cohortId !== null) {
                $co = $db->prepare("SELECT id FROM course_cohorts WHERE id=? AND course_id=? AND is_active=1 FOR UPDATE");
                $co->execute([$cohortId, $courseId]);
                if (!$co->fetch()) { $db->rollBack(); jsonResponse(['error' => 'That cohort is not available.'], 409); }
            }

            // Reuse an unpaid pending enrolment for the same course+cohort; block if already enrolled.
            $ex = $db->prepare("SELECT id, status, payment_status FROM course_enrolments
                                WHERE customer_id=? AND course_id=? AND cohort_id <=> ? LIMIT 1");
            $ex->execute([$customerId, $courseId, $cohortId]);
            $existing = $ex->fetch();
            if ($existing && (in_array($existing['status'], ['active','completed'], true) || $existing['payment_status'] === 'paid')) {
                $db->rollBack(); jsonResponse(['error' => 'You are already enrolled on this course.'], 409);
            }
            if ($existing) {
                $enrolId = (int)$existing['id'];
                $db->prepare("UPDATE course_enrolments SET amount_due=? WHERE id=?")->execute([$price, $enrolId]);
            } else {
                if ($cohortId !== null && cohortSeatsLeft($db, $cohortId) < 1) {
                    $db->rollBack(); jsonResponse(['error' => 'Sorry, that cohort is now full.'], 409);
                }
                $db->prepare("INSERT INTO course_enrolments (customer_id,course_id,cohort_id,status,payment_status,amount_due)
                              VALUES (?,?,?,?,?,?)")
                   ->execute([$customerId,$courseId,$cohortId,'pending','unpaid',$price]);
                $enrolId = (int)$db->lastInsertId();
            }

            // Free course → enrol immediately, no payment.
            if ($pence < 30) {
                $db->prepare("UPDATE course_enrolments SET status='active', payment_status='paid' WHERE id=?")->execute([$enrolId]);
                $db->commit();
                jsonResponse(['success' => true, 'free' => true, 'enrolment_id' => $enrolId]);
            }

            $db->prepare("INSERT INTO course_payments (enrolment_id,amount,type,method,status) VALUES (?,?,?,?,'pending')")
               ->execute([$enrolId, $price, 'full', 'stripe']);
            $paymentId = (int)$db->lastInsertId();
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('course-enrol-intent error: ' . $e->getMessage());
            jsonResponse(['error' => 'Could not start enrolment. Please try again.'], 500);
        }

        if (!stripeConfigured()) jsonResponse(['error' => 'Card payment is not configured.'], 500);
        try {
            $intent = stripeCreatePaymentIntent($pence, 'gbp', [
                'kind'         => 'course',
                'payment_id'   => $paymentId,
                'enrolment_id' => $enrolId,
                'course_id'    => $courseId,
            ], 'course_' . $paymentId);
            $secret = $intent['client_secret'] ?? null;
            if (!$secret) throw new RuntimeException('No client secret');
            jsonResponse(['success' => true, 'client_secret' => $secret, 'enrolment_id' => $enrolId, 'title' => $course['title']]);
        } catch (Throwable $e) {
            error_log('course-enrol-intent PI error: ' . $e->getMessage());
            jsonResponse(['error' => 'Payment could not be initiated. Please try again.'], 500);
        }
        break;

    // ── FINALIZE PAYMENT (return-page fast path) ──────────────────────
    // Called by the confirmation pages after the customer returns from a
    // redirect payment method. Verifies the PaymentIntent server-side and
    // finalizes. Fully idempotent and also driven by the webhook.
    case 'finalize-payment':
        $pi = sanitize($_GET['payment_intent'] ?? ($_POST['payment_intent'] ?? ''));
        if (!$pi) jsonResponse(['error' => 'Missing payment_intent'], 400);
        if (!stripeConfigured()) jsonResponse(['error' => 'Stripe not configured'], 500);
        try {
            $intent = stripeRetrievePaymentIntent($pi);
            $result = finalizeStripePayment(getDB(), $intent, 'return_page');
            jsonResponse(['status' => $intent['status'] ?? 'unknown'] + $result);
        } catch (Throwable $e) {
            error_log('finalize-payment error: ' . $e->getMessage());
            jsonResponse(['error' => 'Could not verify payment.'], 500);
        }
        break;

    default:
        jsonResponse(['error' => 'Unknown endpoint'], 404);
}