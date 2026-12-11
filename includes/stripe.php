<?php
// ============================================================
// BraidedbyAGB — Stripe helpers + idempotent payment finalization
// FILE: /includes/stripe.php
//
// Central home for all Stripe API access and the ONE authoritative
// place that flips a pending booking/order to paid. Both the customer
// return page and the Stripe webhook call finalizeStripePayment(),
// which is fully idempotent (safe to run twice — only the first call
// that performs the state transition sends emails / adjusts stock).
//
// Assumes config/database.php + includes/helpers.php are already loaded.
// ============================================================

if (!function_exists('getDB')) {
    require_once __DIR__ . '/../config/database.php';
    require_once __DIR__ . '/helpers.php';
}

// ── Config helpers ──────────────────────────────────────────
function stripeConfigured(): bool {
    return defined('STRIPE_SECRET_KEY') && STRIPE_SECRET_KEY !== '';
}

// ── Low-level Stripe REST call (curl, no SDK) ───────────────
// Returns [int $httpCode, array $decodedBody]. Throws on connection failure.
function stripeRequest(string $method, string $path, array $params = [], array $extraHeaders = []): array {
    if (!stripeConfigured()) {
        throw new RuntimeException('Stripe is not configured.');
    }
    $ch      = curl_init();
    $headers = array_merge(['Stripe-Version: 2024-06-20'], $extraHeaders);
    $opts    = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD        => STRIPE_SECRET_KEY . ':',
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => 30,
    ];
    if (strtoupper($method) === 'POST') {
        $opts[CURLOPT_URL]        = 'https://api.stripe.com' . $path;
        $opts[CURLOPT_POST]       = true;
        $opts[CURLOPT_POSTFIELDS] = http_build_query($params);
    } else {
        $qs = $params ? ('?' . http_build_query($params)) : '';
        $opts[CURLOPT_URL] = 'https://api.stripe.com' . $path . $qs;
    }
    curl_setopt_array($ch, $opts);
    $resp = curl_exec($ch);
    $err  = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($err !== '') {
        throw new RuntimeException('Stripe connection error: ' . $err);
    }
    $body = json_decode((string) $resp, true);
    if (!is_array($body)) $body = [];
    return [$code, $body];
}

// ── Create a PaymentIntent with automatic payment methods ───
// automatic_payment_methods surfaces every method enabled in the Stripe
// dashboard (card, Klarna, Clearpay, PayPal, …) with no per-brand code.
// $metadata links the intent back to our DB record for finalization.
function stripeCreatePaymentIntent(int $amountPence, string $currency, array $metadata = [], ?string $idempotencyKey = null, ?array $paymentMethodTypes = null): array {
    $params = [
        'amount'   => $amountPence,
        'currency' => strtolower($currency),
    ];
    // Explicit list (e.g. "Spread the full price": klarna / afterpay_clearpay /
    // paypal) must match the Payment Element's paymentMethodTypes; otherwise
    // every method enabled in the Stripe dashboard.
    if ($paymentMethodTypes) {
        foreach (array_values($paymentMethodTypes) as $i => $t) $params["payment_method_types[$i]"] = (string) $t;
    } else {
        $params['automatic_payment_methods[enabled]'] = 'true';
    }
    foreach ($metadata as $k => $v) {
        $params["metadata[$k]"] = (string) $v;
    }
    $extra = [];
    if ($idempotencyKey !== null && $idempotencyKey !== '') {
        $extra[] = 'Idempotency-Key: ' . $idempotencyKey;
    }
    [$code, $intent] = stripeRequest('POST', '/v1/payment_intents', $params, $extra);
    if ($code >= 400 || !empty($intent['error'])) {
        $msg = $intent['error']['message'] ?? 'Unknown Stripe error';
        error_log('Stripe create PI error: ' . $msg);
        throw new RuntimeException($msg);
    }
    return $intent;
}

// ── Retrieve a PaymentIntent (to verify status server-side) ─
function stripeRetrievePaymentIntent(string $piId): array {
    [$code, $intent] = stripeRequest('GET', '/v1/payment_intents/' . urlencode($piId));
    if ($code >= 400 || !empty($intent['error'])) {
        $msg = $intent['error']['message'] ?? 'Unknown Stripe error';
        error_log('Stripe retrieve PI error: ' . $msg);
        throw new RuntimeException($msg);
    }
    return $intent;
}

// ── Verify a webhook signature (no SDK) ─────────────────────
// Implements Stripe's scheme: signed_payload = "{t}.{raw body}",
// HMAC-SHA256 with the endpoint secret, constant-time compared to any v1.
function stripeVerifyWebhook(string $payload, string $sigHeader, string $secret, int $tolerance = 300): array {
    if ($secret === '') {
        throw new RuntimeException('Webhook secret not configured');
    }
    $parts = [];
    foreach (explode(',', $sigHeader) as $kv) {
        $pair = explode('=', trim($kv), 2);
        if (count($pair) === 2) $parts[$pair[0]][] = $pair[1];
    }
    $t    = $parts['t'][0]  ?? null;
    $sigs = $parts['v1']    ?? [];
    if ($t === null || !$sigs) {
        throw new RuntimeException('Invalid Stripe-Signature header');
    }
    $expected = hash_hmac('sha256', $t . '.' . $payload, $secret);
    $match    = false;
    foreach ($sigs as $sig) {
        if (hash_equals($expected, $sig)) { $match = true; break; }
    }
    if (!$match) {
        throw new RuntimeException('Signature verification failed');
    }
    if ($tolerance > 0 && abs(time() - (int) $t) > $tolerance) {
        throw new RuntimeException('Timestamp outside tolerance');
    }
    $event = json_decode($payload, true);
    if (!is_array($event)) {
        throw new RuntimeException('Invalid webhook JSON payload');
    }
    return $event;
}

// ============================================================
//  FINALIZATION — the single source of truth for "mark paid"
// ============================================================

// Route a succeeded PaymentIntent to the correct finalizer using its
// metadata['kind']. Idempotent. $confirmedBy is 'stripe_webhook' or 'return_page'.
function finalizeStripePayment(PDO $db, array $intent, string $confirmedBy): array {
    $piId   = (string) ($intent['id'] ?? '');
    $status = (string) ($intent['status'] ?? '');
    $meta   = $intent['metadata'] ?? [];
    $kind   = (string) ($meta['kind'] ?? '');

    if ($status !== 'succeeded') {
        // Some redirect methods settle asynchronously ('processing'); nothing
        // to do yet — the webhook will fire again on success.
        return ['finalized' => false, 'status' => $status, 'kind' => $kind];
    }
    switch ($kind) {
        case 'cart':        return finalizeCartPayment($db, $piId, $meta, $confirmedBy);
        case 'pay-booking': return finalizePayBookingPayment($db, $piId, $meta, $confirmedBy);
        case 'order':       return finalizeOrderPayment($db, $piId, $meta, $confirmedBy);
        case 'course':      return finalizeCoursePayment($db, $piId, $meta, $confirmedBy);
        case 'extensions':  return finalizeExtensionsPayment($db, $piId, $meta, $confirmedBy, (int)($intent['amount_received'] ?? $intent['amount'] ?? 0));
        default:
            error_log("finalizeStripePayment: unknown/empty kind for PI {$piId}");
            return ['finalized' => false, 'reason' => 'unknown_kind', 'kind' => $kind];
    }
}

// ── Booking cart (booking.php) ──────────────────────────────
function finalizeCartPayment(PDO $db, string $piId, array $meta, string $confirmedBy): array {
    $groupRef = (string) ($meta['group_ref'] ?? '');
    if ($groupRef === '') return ['finalized' => false, 'reason' => 'no_group_ref'];

    $transitioned = false;
    $customerId   = 0;
    $db->beginTransaction();
    try {
        $stmt = $db->prepare("SELECT id, customer_id, deposit_paid FROM bookings WHERE cart_group_ref = ? FOR UPDATE");
        $stmt->execute([$groupRef]);
        $rows = $stmt->fetchAll();
        if (!$rows) { $db->rollBack(); return ['finalized' => false, 'reason' => 'not_found']; }

        $customerId = (int) $rows[0]['customer_id'];
        $unpaid     = array_filter($rows, fn($r) => !$r['deposit_paid']);

        if ($unpaid) {
            $transitioned = true;
            // Pay-in-3 (Klarna/Clearpay) charged the FULL price: record each booking
            // as paid in full (deposit_amount = total, nothing due on the day).
            if (($meta['pay_mode'] ?? '') === 'full') {
                $db->prepare("UPDATE bookings SET deposit_amount = total_price, remaining_balance = 0 WHERE cart_group_ref = ?")
                   ->execute([$groupRef]);
                $db->prepare("UPDATE payments p JOIN bookings b ON b.id = p.booking_id
                              SET p.amount = b.total_price WHERE p.stripe_id = ? AND p.type = 'deposit'")
                   ->execute([$piId]);
            }
            $db->prepare("UPDATE bookings SET deposit_paid = 1 WHERE cart_group_ref = ?")->execute([$groupRef]);
            $db->prepare("
                UPDATE payments SET status = 'succeeded', confirmed_by = ?, confirmed_at = NOW()
                WHERE stripe_id = ? AND type = 'deposit'
            ")->execute([$confirmedBy, $piId]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('finalizeCartPayment error: ' . $e->getMessage());
        throw $e;
    }


    $refs = [];
    if ($transitioned) {
        // Emails — non-fatal; money is already captured and rows are committed.
        try {
            require_once __DIR__ . '/mailer.php';
            $payerStmt = $db->prepare("SELECT name, email, phone FROM customers WHERE id = ?");
            $payerStmt->execute([$customerId]);
            $payer = $payerStmt->fetch() ?: [];

            $eStmt = $db->prepare("
                SELECT b.*, s.name AS service_name, sv.variant_name
                FROM bookings b
                JOIN services s ON s.id = b.service_id
                LEFT JOIN service_variants sv ON sv.id = b.variant_id
                WHERE b.cart_group_ref = ?
                ORDER BY b.booked_date ASC, b.booked_time ASC
            ");
            $eStmt->execute([$groupRef]);
            $items = $eStmt->fetchAll();
            $refs  = array_column($items, 'booking_ref');
            if ($payer && $items) {
                emailCartConfirmation($payer, $items, $groupRef, 'stripe');
                emailAdminNewCartBooking($payer, $items, $groupRef);
            }
        } catch (Throwable $e) {
            error_log('finalizeCartPayment email error (non-fatal): ' . $e->getMessage());
        }
    } else {
        $r = $db->prepare("SELECT booking_ref FROM bookings WHERE cart_group_ref = ? ORDER BY booked_date, booked_time");
        $r->execute([$groupRef]);
        $refs = array_column($r->fetchAll(), 'booking_ref');
    }
    return ['finalized' => true, 'already' => !$transitioned, 'group_ref' => $groupRef, 'refs' => $refs];
}

// ── Extensions link (pay.php?ext=…, owner-approved 11 Dec 2026) ──
// Marks the extension cost paid on the booking. Refuses (logs) if the amount
// Stripe took is not the price the owner set, so a changed price can't be
// settled by an old payment.
function finalizeExtensionsPayment(PDO $db, string $piId, array $meta, string $confirmedBy, int $pencePaid): array {
    $bookingId = (int) ($meta['booking_id'] ?? 0);
    if ($bookingId <= 0) return ['finalized' => false, 'reason' => 'no_booking_id'];
    $transitioned = false;
    $db->beginTransaction();
    try {
        $st = $db->prepare("SELECT b.*, c.name AS c_name, c.email AS c_email, s.name AS s_name
                            FROM bookings b JOIN customers c ON c.id = b.customer_id JOIN services s ON s.id = b.service_id
                            WHERE b.id = ? FOR UPDATE");
        $st->execute([$bookingId]);
        $bk = $st->fetch();
        if (!$bk) { $db->rollBack(); return ['finalized' => false, 'reason' => 'not_found']; }
        if (!$bk['ext_paid']) {
            if ($pencePaid !== (int) round((float)$bk['ext_price'] * 100)) {
                $db->rollBack();
                error_log("finalizeExtensionsPayment: amount mismatch on booking {$bookingId} (PI {$piId}: {$pencePaid}p, price {$bk['ext_price']})");
                return ['finalized' => false, 'reason' => 'amount_mismatch'];
            }
            $db->prepare("UPDATE bookings SET ext_paid = 1, ext_paid_at = NOW(), ext_paid_method = 'stripe', ext_stripe_id = ? WHERE id = ?")
               ->execute([$piId, $bookingId]);
            $transitioned = true;
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('finalizeExtensionsPayment error: ' . $e->getMessage());
        throw $e;
    }
    if ($transitioned) {
        try {
            require_once __DIR__ . '/mailer.php';
            emailExtensionsPaid($bk, 'card');
        } catch (Throwable $e) { error_log('finalizeExtensionsPayment email (non-fatal): ' . $e->getMessage()); }
    }
    return ['finalized' => true, 'already' => !$transitioned, 'booking_id' => $bookingId];
}

// ── Pay-a-deposit link (pay.php) ────────────────────────────
function finalizePayBookingPayment(PDO $db, string $piId, array $meta, string $confirmedBy): array {
    $bookingId = (int) ($meta['booking_id'] ?? 0);
    if ($bookingId <= 0) return ['finalized' => false, 'reason' => 'no_booking_id'];

    $transitioned = false;
    $bk = null;
    $db->beginTransaction();
    try {
        $stmt = $db->prepare("
            SELECT b.*, c.name AS c_name, c.email AS c_email, s.name AS s_name
            FROM bookings b
            JOIN customers c ON c.id = b.customer_id
            JOIN services  s ON s.id = b.service_id
            WHERE b.id = ? FOR UPDATE
        ");
        $stmt->execute([$bookingId]);
        $bk = $stmt->fetch();
        if (!$bk) { $db->rollBack(); return ['finalized' => false, 'reason' => 'not_found']; }

        if (!$bk['deposit_paid']) {
            $transitioned = true;
            // "Spread the full price" from the pay link: the whole price was paid,
            // so it is recorded as paid in full (nothing due on the day).
            if (($meta['pay_mode'] ?? '') === 'full') {
                $db->prepare("UPDATE bookings SET deposit_amount = deposit_amount + remaining_balance, remaining_balance = 0 WHERE id = ?")
                   ->execute([$bookingId]);
                $db->prepare("UPDATE payments p JOIN bookings b ON b.id = p.booking_id SET p.amount = b.deposit_amount
                              WHERE p.booking_id = ? AND p.type = 'deposit'")->execute([$bookingId]);
                $re = $db->prepare("SELECT deposit_amount FROM bookings WHERE id = ?");
                $re->execute([$bookingId]);
                $bk['deposit_amount'] = $re->fetchColumn();
            }
            $db->prepare("
                UPDATE bookings
                SET deposit_paid   = 1,
                    payment_token  = NULL,
                    payment_method = 'stripe',
                    status         = IF(status = 'pending', 'confirmed', status)
                WHERE id = ?
            ")->execute([$bookingId]);

            $hasPay = (int) $db->query("SELECT COUNT(*) FROM payments WHERE booking_id={$bookingId} AND type='deposit'")->fetchColumn();
            if ($hasPay) {
                $db->prepare("
                    UPDATE payments
                    SET stripe_id = ?, status = 'succeeded', method = 'stripe',
                        confirmed_by = ?, confirmed_at = NOW()
                    WHERE booking_id = ? AND type = 'deposit'
                ")->execute([$piId, $confirmedBy, $bookingId]);
            } else {
                $db->prepare("
                    INSERT INTO payments (booking_id, stripe_id, amount, currency, type, method, status, confirmed_by, confirmed_at)
                    VALUES (?,?,?, 'GBP', 'deposit', 'stripe', 'succeeded', ?, NOW())
                ")->execute([$bookingId, $piId, $bk['deposit_amount'], $confirmedBy]);
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('finalizePayBookingPayment error: ' . $e->getMessage());
        throw $e;
    }


    if ($transitioned) {
        try {
            require_once __DIR__ . '/mailer.php';
            $fresh    = $db->query("SELECT b.*, s.name AS s_name FROM bookings b JOIN services s ON s.id=b.service_id WHERE b.id={$bookingId}")->fetch();
            $customer = ['name' => $bk['c_name'], 'email' => $bk['c_email']];
            $service  = ['name' => $bk['s_name']];
            emailPaymentReceipt($fresh, $customer, $service, $piId);
            emailAdminNewBooking($fresh, $customer, $service);
        } catch (Throwable $e) {
            error_log('finalizePayBookingPayment email error (non-fatal): ' . $e->getMessage());
        }
    }
    return ['finalized' => true, 'already' => !$transitioned, 'ref' => $bk['booking_ref']];
}

// ── Course enrolment (Phase D3) ─────────────────────────────
// metadata: kind=course, payment_id (the pending course_payments row),
// enrolment_id. Marks the payment succeeded, activates the enrolment, posts the
// fee to 4030 and refreshes payment status. Idempotent (FOR UPDATE + guard).
function finalizeCoursePayment(PDO $db, string $piId, array $meta, string $confirmedBy): array {
    $paymentId = (int) ($meta['payment_id'] ?? 0);
    if ($paymentId <= 0) return ['finalized' => false, 'reason' => 'no_payment_id'];
    require_once __DIR__ . '/courses.php';

    $transitioned = false; $enrolmentId = 0;
    $db->beginTransaction();
    try {
        $stmt = $db->prepare("SELECT * FROM course_payments WHERE id = ? FOR UPDATE");
        $stmt->execute([$paymentId]);
        $pay = $stmt->fetch();
        if (!$pay) { $db->rollBack(); return ['finalized' => false, 'reason' => 'not_found']; }
        $enrolmentId = (int) $pay['enrolment_id'];

        if (($pay['status'] ?? '') !== 'succeeded') {
            $transitioned = true;
            $db->prepare("UPDATE course_payments SET status='succeeded', stripe_payment_intent=? WHERE id=?")
               ->execute([$piId, $paymentId]);
            $db->prepare("UPDATE course_enrolments SET status='active' WHERE id=? AND status IN ('pending','waitlisted')")
               ->execute([$enrolmentId]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('finalizeCoursePayment error: ' . $e->getMessage());
        throw $e;
    }

    if ($transitioned) {
        // Derive payment_status (idempotent). Non-fatal.
        try { refreshEnrolmentPayment($db, $enrolmentId); }
        catch (Throwable $e) { error_log('finalizeCoursePayment post-commit: ' . $e->getMessage()); }
    }
    return ['finalized' => true, 'already' => !$transitioned, 'enrolment_id' => $enrolmentId];
}

// ── Shop order (checkout.php) ───────────────────────────────
function finalizeOrderPayment(PDO $db, string $piId, array $meta, string $confirmedBy): array {
    $orderId = (int) ($meta['order_id'] ?? 0);
    if ($orderId <= 0) return ['finalized' => false, 'reason' => 'no_order_id'];

    $transitioned = false;
    $order = null;
    $db->beginTransaction();
    try {
        $stmt = $db->prepare("SELECT * FROM orders WHERE id = ? FOR UPDATE");
        $stmt->execute([$orderId]);
        $order = $stmt->fetch();
        if (!$order) { $db->rollBack(); return ['finalized' => false, 'reason' => 'not_found']; }

        if (($order['payment_status'] ?? '') !== 'paid') {
            $transitioned = true;
            $db->prepare("UPDATE orders SET payment_status = 'paid', stripe_payment_id = ? WHERE id = ?")
               ->execute([$piId, $orderId]);

            // Decrement stock + increment discount usage — done here (not at order
            // creation) so abandoned Stripe checkouts never consume stock/uses.
            // Decrement by the specific variant (see decrementProductStock).
            $items = $db->prepare("SELECT product_id, variant_id, quantity FROM order_items WHERE order_id = ?");
            $items->execute([$orderId]);
            foreach ($items->fetchAll() as $it) {
                decrementProductStock($db, (int) $it['product_id'], $it['variant_id'] !== null ? (int) $it['variant_id'] : null, (int) $it['quantity']);
            }
            // Remembered so cancelling the order puts the stock back (syncOrderStock).
            // Never allowed to fail the payment step.
            try { $db->prepare("UPDATE orders SET stock_deducted = 1 WHERE id = ?")->execute([$orderId]); }
            catch (Throwable $e) { error_log('finalizeOrderPayment stock flag: ' . $e->getMessage()); }
            if (!empty($order['discount_code_id'])) {
                $db->prepare("UPDATE discount_codes SET uses_count = uses_count + 1 WHERE id = ?")
                   ->execute([(int) $order['discount_code_id']]);
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('finalizeOrderPayment error: ' . $e->getMessage());
        throw $e;
    }

    if ($transitioned) {
        // Shop sale onto the books (DR Stripe / CR 4010 + 4012). Idempotent, non-fatal.
        syncOrderExtras($db, $orderId);
        try {
            require_once __DIR__ . '/mailer.php';
            $cust = $db->prepare("SELECT name, email FROM customers WHERE id = ?");
            $cust->execute([(int) $order['customer_id']]);
            $customer = $cust->fetch() ?: ['name' => '', 'email' => ''];

            $eItems = $db->prepare("
                SELECT p.name AS name, oi.quantity, oi.price_charged
                FROM order_items oi
                JOIN products p ON p.id = oi.product_id
                WHERE oi.order_id = ?
            ");
            $eItems->execute([$orderId]);
            $items = $eItems->fetchAll();

            $fresh = $db->query("SELECT * FROM orders WHERE id={$orderId}")->fetch();
            if ($customer['email']) emailOrderConfirmation($fresh, $customer, $items);
            emailAdminNewOrder($fresh, $customer, $items);
        } catch (Throwable $e) {
            error_log('finalizeOrderPayment email error (non-fatal): ' . $e->getMessage());
        }
    }
    return ['finalized' => true, 'already' => !$transitioned, 'ref' => $order['order_ref']];
}
