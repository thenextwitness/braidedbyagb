<?php
// ============================================================
// BraidedbyAGB — Cron Scheduler
// FILE: /cron/scheduler.php
//
// SETUP IN CPANEL:
//   Cron Jobs → Every 30 minutes:
//   php /home/jussxvwc/braidedbyagb.co.uk/cron/scheduler.php >> /home/jussxvwc/braidedbyagb.co.uk/cron/cron.log 2>&1
// ============================================================

// Safety: only run from CLI or with a secret key
if (php_sapi_name() !== 'cli') {
    $secret = $_GET['secret'] ?? '';
    $expected = 'agb-cron-' . date('Ymd'); // Changes daily
    if ($secret !== $expected) {
        http_response_code(403);
        exit('Forbidden');
    }
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/mailer.php';

$db  = getDB();
$now = new DateTime('now', new DateTimeZone('Europe/London'));
$log = [];

function cronLog(string $msg): void {
    global $log;
    $ts    = date('[Y-m-d H:i:s]');
    $log[] = "$ts $msg";
    echo "$ts $msg\n";
}

cronLog('Cron started');

// ─────────────────────────────────────────────────────────
// 1. SEND 24-HOUR REMINDERS  (only fires between 08:00–11:00 UK time)
//    This ensures clients get a "see you tomorrow" email in the morning,
//    not in the middle of the night.
// ─────────────────────────────────────────────────────────
try {
    $hour24 = (int)$now->format('H');
    if ($hour24 >= 8 && $hour24 < 11) {
    $tomorrow = (clone $now)->modify('+1 day')->format('Y-m-d');
    $stmt = $db->prepare("
        SELECT b.*, c.name as c_name, c.email as c_email, s.name as s_name,
               COALESCE(NULLIF(b.custom_style_name,''), s.name) AS display_name
        FROM bookings b
        JOIN customers c ON c.id = b.customer_id
        JOIN services  s ON s.id = b.service_id
        WHERE b.booked_date = ?
          AND b.status = 'confirmed'
          AND b.reminder_24_sent = 0
    ");
    $stmt->execute([$tomorrow]);
    foreach ($stmt->fetchAll() as $b) {
        $customer = ['name' => $b['c_name'], 'email' => $b['c_email']];
        $service  = ['name' => $b['display_name'] ?? $b['s_name']];
        if (emailReminder24hr($b, $customer, $service)) {
            $db->prepare("UPDATE bookings SET reminder_24_sent = 1 WHERE id = ?")->execute([$b['id']]);
            cronLog("[24hr] Reminder → {$b['c_email']} ({$b['booking_ref']})");
        }
    }
    // Day 2 of a two-day appointment (long styles): its own "see you tomorrow".
    try {
        $d2 = $db->prepare("
            SELECT b.*, c.name as c_name, c.email as c_email, s.name as s_name,
                   COALESCE(NULLIF(b.custom_style_name,''), s.name) AS display_name
            FROM bookings b
            JOIN customers c ON c.id = b.customer_id
            JOIN services  s ON s.id = b.service_id
            WHERE b.day2_date = ? AND b.status = 'confirmed' AND b.reminder_day2_sent = 0
        ");
        $d2->execute([$tomorrow]);
        foreach ($d2->fetchAll() as $b) {
            $b2 = $b;
            $b2['booked_date'] = $b['day2_date'];
            $b2['booked_time'] = $b['day2_time'];
            $b2['day2_date']   = null;
            $b2['_is_day2']    = 1;
            if (emailReminder24hr($b2, ['name' => $b['c_name'], 'email' => $b['c_email']], ['name' => $b['display_name'] ?? $b['s_name']])) {
                $db->prepare("UPDATE bookings SET reminder_day2_sent = 1 WHERE id = ?")->execute([$b['id']]);
                cronLog("[24hr] Day-2 reminder → {$b['c_email']} ({$b['booking_ref']})");
            }
        }
    } catch (Throwable $e) { cronLog('[ERROR] day-2 reminders: ' . $e->getMessage()); }
    } // end hour window check
} catch (Exception $e) {
    cronLog('[ERROR] 24hr reminders: ' . $e->getMessage());
}

// ─────────────────────────────────────────────────────────
// 2. SEND 2-HOUR REMINDERS
// ─────────────────────────────────────────────────────────
try {
    $today       = $now->format('Y-m-d');
    $twoAhead    = (clone $now)->modify('+2 hours');
    $windowStart = $twoAhead->format('H:i:00');
    $windowEnd   = (clone $twoAhead)->modify('+30 minutes')->format('H:i:00');

    $stmt = $db->prepare("
        SELECT b.*, c.name as c_name, c.email as c_email, s.name as s_name,
               COALESCE(NULLIF(b.custom_style_name,''), s.name) AS display_name
        FROM bookings b
        JOIN customers c ON c.id = b.customer_id
        JOIN services  s ON s.id = b.service_id
        WHERE b.booked_date = ?
          AND b.booked_time BETWEEN ? AND ?
          AND b.status = 'confirmed'
          AND b.reminder_2_sent = 0
    ");
    $stmt->execute([$today, $windowStart, $windowEnd]);
    foreach ($stmt->fetchAll() as $b) {
        $customer = ['name' => $b['c_name'], 'email' => $b['c_email']];
        $service  = ['name' => $b['display_name'] ?? $b['s_name']];
        if (emailReminder2hr($b, $customer, $service)) {
            $db->prepare("UPDATE bookings SET reminder_2_sent = 1 WHERE id = ?")->execute([$b['id']]);
            cronLog("[2hr] Reminder → {$b['c_email']} ({$b['booking_ref']})");
        }
    }
} catch (Exception $e) {
    cronLog('[ERROR] 2hr reminders: ' . $e->getMessage());
}

// ─────────────────────────────────────────────────────────
// 3. POST-APPOINTMENT REVIEW REQUESTS  (daytime only, 09:00–20:00 UK)
//    review_delay_hours after the appointment is marked completed (default:
//    next day). Website + Google buttons, never a discount. The link is saved
//    only once the email has gone, so a failed send never leaves duplicates.
//    Owner rule (23 Nov 2026, docs/mockups/2026-11-review-once.png): ONE
//    review email per visit, never a reminder. Several services on the same day
//    = one email; regular clients are asked at most once every 3 months
//    (review_once_per_3m, default on). Skipped bookings get review_request_sent = 2.
// ─────────────────────────────────────────────────────────
try {
    $hrNow = (int)$now->format('H');
    if ($hrNow >= 9 && $hrNow < 20 && getSetting('review_requests_enabled', '1') === '1') {
        $reviewDelay = max(1, min(336, (int)getSetting('review_delay_hours', '24')));
        $cutoff      = (clone $now)->modify("-{$reviewDelay} hours")->format('Y-m-d H:i:s');
        $stmt = $db->prepare("
            SELECT b.*, c.name as c_name, c.email as c_email, s.name as s_name
            FROM bookings b
            JOIN customers c ON c.id = b.customer_id
            JOIN services  s ON s.id = b.service_id
            WHERE b.status = 'completed'
              AND b.review_request_sent = 0
              AND b.updated_at <= ?
              AND c.email IS NOT NULL AND c.email <> ''
              AND COALESCE(c.is_blocked, 0) = 0
            LIMIT 30
        ");
        $stmt->execute([$cutoff]);
        $limit3m = getSetting('review_once_per_3m', '1') === '1';
        $asked = $db->prepare("
            SELECT COUNT(*) FROM review_requests rr
            LEFT JOIN bookings b2 ON b2.id = rr.booking_id
            WHERE rr.customer_id = ? AND rr.review_type = 'service'
              AND (b2.booked_date = ? OR (? = 1 AND rr.sent_at >= DATE_SUB(NOW(), INTERVAL 3 MONTH)))
        ");
        $skip = $db->prepare("UPDATE bookings SET review_request_sent = 2 WHERE id = ? AND review_request_sent = 0");
        foreach ($stmt->fetchAll() as $b) {
            $asked->execute([$b['customer_id'], $b['booked_date'], $limit3m ? 1 : 0]);
            if ((int)$asked->fetchColumn() > 0) {   // same visit, or asked in the last 3 months
                $skip->execute([$b['id']]);
                cronLog("[review] Skipped {$b['booking_ref']}: already asked (same visit / last 3 months)");
                continue;
            }
            $token    = generateToken(64);
            $customer = ['name' => $b['c_name'], 'email' => $b['c_email']];
            $service  = ['name' => $b['s_name']];
            if (emailReviewRequest($b, $customer, $service, $token)) {
                $expiresAt = (clone $now)->modify('+7 days')->format('Y-m-d H:i:s');
                $db->prepare("
                    INSERT INTO review_requests (customer_id, booking_id, review_type, token, sent_at, expires_at)
                    VALUES (?, ?, 'service', ?, NOW(), ?)
                ")->execute([$b['customer_id'], $b['id'], $token, $expiresAt]);
                $db->prepare("UPDATE bookings SET review_request_sent = 1 WHERE id = ?")->execute([$b['id']]);
                cronLog("[review] Request → {$b['c_email']} ({$b['booking_ref']})");
            }
        }

    }
} catch (Throwable $e) {
    cronLog('[ERROR] Review requests: ' . $e->getMessage());
}

// ─────────────────────────────────────────────────────────
// 4. POST-DELIVERY PRODUCT REVIEW REQUESTS
// ─────────────────────────────────────────────────────────
try {
    $productDelay  = (int)getSetting('product_review_delay_days', '2');
    $productCutoff = (clone $now)->modify("-{$productDelay} days")->format('Y-m-d H:i:s');

    $stmt = $db->prepare("
        SELECT o.*, c.name as c_name, c.email as c_email
        FROM orders o
        JOIN customers c ON c.id = o.customer_id
        WHERE o.status IN ('delivered','collected')
          AND o.review_request_sent = 0
          AND o.updated_at <= ?
    ");
    $stmt->execute([$productCutoff]);
    foreach ($stmt->fetchAll() as $o) {
        $token     = generateToken(64);
        $expiresAt = (clone $now)->modify('+7 days')->format('Y-m-d H:i:s');
        $db->prepare("
            INSERT INTO review_requests (customer_id, order_id, review_type, token, sent_at, expires_at)
            VALUES (?, ?, 'product', ?, NOW(), ?)
        ")->execute([$o['customer_id'], $o['id'], $token, $expiresAt]);

        $firstProduct = $db->prepare("SELECT p.name FROM order_items oi JOIN products p ON p.id=oi.product_id WHERE oi.order_id=? LIMIT 1");
        $firstProduct->execute([$o['id']]);
        $productName = $firstProduct->fetchColumn() ?: 'your recent order';

        $customer    = ['name' => $o['c_name'], 'email' => $o['c_email']];
        $fakeBooking = ['booking_ref' => $o['order_ref']];
        $fakeService = ['name' => $productName];
        if (emailReviewRequest($fakeBooking, $customer, $fakeService, $token)) {
            $db->prepare("UPDATE orders SET review_request_sent = 1 WHERE id = ?")->execute([$o['id']]);
            cronLog("[product-review] Request → {$o['c_email']} ({$o['order_ref']})");
        }
    }
} catch (Exception $e) {
    cronLog('[ERROR] Product review requests: ' . $e->getMessage());
}

// ─────────────────────────────────────────────────────────
// 5. AUTO-CANCEL UNPAID BANK TRANSFERS
// ─────────────────────────────────────────────────────────
try {
    $holdHours  = (int)getSetting('bank_transfer_hold_hours', '24');
    $holdCutoff = (clone $now)->modify("-{$holdHours} hours")->format('Y-m-d H:i:s');

    $stmt = $db->prepare("
        SELECT b.*, c.email as c_email, c.name as c_name, s.name as s_name
        FROM bookings b
        JOIN customers c ON c.id = b.customer_id
        JOIN services  s ON s.id = b.service_id
        WHERE b.payment_method = 'bank_transfer'
          AND b.deposit_paid = 0
          AND b.status = 'pending'
          AND b.admin_created = 0   -- owner-made bookings are never auto-cancelled
          AND b.created_at <= ?
    ");
    $stmt->execute([$holdCutoff]);
    foreach ($stmt->fetchAll() as $b) {
        $db->prepare("UPDATE bookings SET status='rejected', admin_notes='Auto-cancelled: bank transfer not received within {$holdHours} hours.' WHERE id=?")
           ->execute([$b['id']]);
        $customer = ['name' => $b['c_name'], 'email' => $b['c_email']];
        $service  = ['name' => $b['s_name']];
        emailBookingRejected($b, $customer, $service, "Payment was not received within {$holdHours} hours. Please rebook and complete payment promptly.");
        cronLog("[auto-cancel] {$b['booking_ref']} — unpaid bank transfer");
    }
} catch (Exception $e) {
    cronLog('[ERROR] Auto-cancel: ' . $e->getMessage());
}

// ─────────────────────────────────────────────────────────
// 5b. AUTO-CANCEL ABANDONED STRIPE CHECKOUTS
// A card/Klarna/Clearpay/PayPal booking is written as pending (deposit_paid=0)
// BEFORE the customer is sent to pay, so the slot is held during the redirect.
// If they never complete (closed tab, cancelled at Klarna/PayPal), the booking
// would otherwise hold the slot forever. These methods settle within minutes,
// so anything still unpaid after a short window is abandoned — free the slot.
// A genuinely paid booking has deposit_paid=1 (set by the webhook), so it is
// never touched here. No customer email — they did not complete a booking.
// ─────────────────────────────────────────────────────────
try {
    $stripeHoldHours = (int)getSetting('stripe_pending_hold_hours', '2');
    if ($stripeHoldHours < 1) $stripeHoldHours = 2;
    $stripeCutoff = (clone $now)->modify("-{$stripeHoldHours} hours")->format('Y-m-d H:i:s');

    $stmt = $db->prepare("
        SELECT id, booking_ref
        FROM bookings
        WHERE payment_method = 'stripe'
          AND deposit_paid = 0
          AND status = 'pending'
          AND admin_created = 0   -- owner-made bookings are never auto-cancelled
          AND created_at <= ?
    ");
    $stmt->execute([$stripeCutoff]);
    foreach ($stmt->fetchAll() as $b) {
        $db->prepare("UPDATE bookings SET status='rejected', admin_notes='Auto-cancelled: card/BNPL payment not completed.' WHERE id=?")
           ->execute([$b['id']]);
        cronLog("[auto-cancel] {$b['booking_ref']} — abandoned Stripe checkout");
    }
} catch (Exception $e) {
    cronLog('[ERROR] Auto-cancel (stripe): ' . $e->getMessage());
}

// ─────────────────────────────────────────────────────────
// 5c. WHATSAPP ASSISTANT HOLDS (owner-approved 7 Dec 2026)
// A time the assistant held for a client who never started paying is
// released when the hold runs out, and the client is told on WhatsApp.
// (Holds are also released whenever a WhatsApp message arrives.)
// ─────────────────────────────────────────────────────────
try {
    require_once __DIR__ . '/../includes/whatsapp.php';
    $released = wappExpireHolds($db);
    if ($released) cronLog("[whatsapp] released {$released} unpaid hold(s)");
} catch (Throwable $e) {
    cronLog('[ERROR] WhatsApp holds: ' . $e->getMessage());
}

// ─────────────────────────────────────────────────────────
// 6. LOW STOCK ALERTS (max once per 3 days per variant)
// ─────────────────────────────────────────────────────────
try {
    $stmt = $db->prepare("
        SELECT p.name as product_name, pv.colour, pv.size,
               pv.stock_qty, pv.low_stock_alert, pv.id as variant_id
        FROM product_variants pv
        JOIN products p ON p.id = pv.product_id
        WHERE pv.stock_qty <= pv.low_stock_alert
          AND p.is_active = 1
          AND (pv.low_stock_alerted_at IS NULL
               OR pv.low_stock_alerted_at < DATE_SUB(NOW(), INTERVAL 3 DAY))
    ");
    $stmt->execute();
    $lowStock = $stmt->fetchAll();

    if (!empty($lowStock)) {
        $rows = '';
        $ids  = [];
        foreach ($lowStock as $item) {
            $variant = trim(($item['colour'] ?? '') . ' ' . ($item['size'] ?? ''));
            $rows   .= "<tr><td>{$item['product_name']}</td><td>{$variant}</td>"
                     . "<td style='color:#8B0000;font-weight:700'>{$item['stock_qty']} remaining</td></tr>";
            $ids[]   = (int)$item['variant_id'];
        }
        $adminUrl = ADMIN_URL;
        $content  = "<h2>Low Stock Alert ⚠️</h2>"
                  . "<p>The following products are running low:</p>"
                  . "<div class='detail-box'><table style='width:100%'>"
                  . "<tr style='font-weight:700'><td>Product</td><td>Variant</td><td>Stock</td></tr>"
                  . $rows . "</table></div>"
                  . "<p style='text-align:center'><a href='{$adminUrl}/products' class='cta-btn'>Update Stock Levels</a></p>";
        $mail = createMailer();
        $mail->addAddress(SITE_EMAIL);
        $mail->Subject = '⚠️ Low Stock Alert — BraidedbyAGB';
        $mail->Body    = emailWrapper($content);
        $mail->send();

        // Mark alerted
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $db->prepare("UPDATE product_variants SET low_stock_alerted_at = NOW() WHERE id IN ($placeholders)")
           ->execute($ids);
        cronLog('[low-stock] Alert sent for ' . count($lowStock) . ' variant(s)');
    }
} catch (Exception $e) {
    cronLog('[ERROR] Low stock alerts: ' . $e->getMessage());
}

// ─────────────────────────────────────────────────────────
// 7A. ADMIN MORNING DAILY BRIEF (07:30 – 08:00 UK time)
// ─────────────────────────────────────────────────────────
try {
    if (getSetting('admin_notify_morning', '1') === '1') {
        $hour = (int)$now->format('H');
        $min  = (int)$now->format('i');
        $today = $now->format('Y-m-d');

        if ($hour === 7 && $min >= 30) {
            $lastSent = getSetting('admin_morning_brief_last_sent', '');
            if ($lastSent !== $today) {
                $stmt = $db->prepare("
                    SELECT b.id, b.booking_ref, IF(b.day2_date <=> ?, b.day2_time, b.booked_time) AS booked_time, b.deposit_paid,
                           b.remaining_balance, b.client_notes,
                           c.name as c_name, c.phone as c_phone, c.email as c_email,
                           CONCAT(s.name, IF(b.day2_date <=> ?, ' (day 2 of 2)', IF(b.day2_date IS NOT NULL, ' (day 1 of 2)', ''))) as s_name
                    FROM bookings b
                    JOIN customers c ON c.id = b.customer_id
                    JOIN services  s ON s.id = b.service_id
                    WHERE (b.booked_date = ? OR b.day2_date = ?) AND b.status = 'confirmed'
                    ORDER BY booked_time ASC
                ");
                $stmt->execute([$today, $today, $today, $today]);
                $todayBookings = $stmt->fetchAll();

                if (emailAdminDailyBrief($todayBookings, $today)) {
                    setSetting('admin_morning_brief_last_sent', $today);
                    cronLog('[admin-brief] Morning brief sent — ' . count($todayBookings) . ' appointment(s)');
                }
            }
        }
    }
} catch (Exception $e) {
    cronLog('[ERROR] Admin morning brief: ' . $e->getMessage());
}

// ─────────────────────────────────────────────────────────
// 7B. ADMIN EVENING TOMORROW PREVIEW (20:00 – 20:30 UK time)
// ─────────────────────────────────────────────────────────
try {
    if (getSetting('admin_notify_evening', '1') === '1') {
        $hour = (int)$now->format('H');
        $min  = (int)$now->format('i');
        $today    = $now->format('Y-m-d');
        $tomorrow = (clone $now)->modify('+1 day')->format('Y-m-d');

        if ($hour === 20 && $min < 30) {
            $lastSent = getSetting('admin_evening_preview_last_sent', '');
            if ($lastSent !== $today) {
                $stmt = $db->prepare("
                    SELECT b.id, b.booking_ref, IF(b.day2_date <=> ?, b.day2_time, b.booked_time) AS booked_time, b.deposit_paid,
                           b.remaining_balance, b.client_notes, b.variant_id,
                           c.name as c_name, c.phone as c_phone, c.email as c_email,
                           CONCAT(s.name, IF(b.day2_date <=> ?, ' (day 2 of 2)', IF(b.day2_date IS NOT NULL, ' (day 1 of 2)', ''))) as s_name, sv.variant_name,
                           GROUP_CONCAT(sa.name ORDER BY sa.id SEPARATOR ', ') as addon_names
                    FROM bookings b
                    JOIN customers c ON c.id = b.customer_id
                    JOIN services  s ON s.id = b.service_id
                    LEFT JOIN service_variants sv ON sv.id = b.variant_id
                    LEFT JOIN booking_addons ba ON ba.booking_id = b.id
                    LEFT JOIN service_addons sa ON sa.id = ba.addon_id
                    WHERE (b.booked_date = ? OR b.day2_date = ?) AND b.status = 'confirmed'
                    GROUP BY b.id
                    ORDER BY booked_time ASC
                ");
                $stmt->execute([$tomorrow, $tomorrow, $tomorrow, $tomorrow]);
                $tomorrowBookings = $stmt->fetchAll();

                if (emailAdminEveningPreview($tomorrowBookings, $tomorrow)) {
                    setSetting('admin_evening_preview_last_sent', $today);
                    cronLog('[admin-preview] Evening preview sent — ' . count($tomorrowBookings) . ' appointment(s) tomorrow');
                }
            }
        }
    }
} catch (Exception $e) {
    cronLog('[ERROR] Admin evening preview: ' . $e->getMessage());
}

// ─────────────────────────────────────────────────────────
// 7C. ADMIN 30-MINUTE PRE-APPOINTMENT ALERT (every cron run)
// ─────────────────────────────────────────────────────────
try {
    if (getSetting('admin_notify_30min', '1') === '1') {
        $today       = $now->format('Y-m-d');
        $in30        = (clone $now)->modify('+30 minutes');
        $in60        = (clone $now)->modify('+60 minutes');
        $windowStart = $in30->format('H:i:00');
        $windowEnd   = $in60->format('H:i:00');

        $stmt = $db->prepare("
            SELECT b.id, b.booking_ref, b.booked_time, b.deposit_paid,
                   b.remaining_balance, b.client_notes, b.variant_id,
                   c.name as c_name, c.phone as c_phone, c.email as c_email,
                   s.name as s_name, sv.variant_name
            FROM bookings b
            JOIN customers c ON c.id = b.customer_id
            JOIN services  s ON s.id = b.service_id
            LEFT JOIN service_variants sv ON sv.id = b.variant_id
            WHERE b.booked_date = ?
              AND b.booked_time BETWEEN ? AND ?
              AND b.status = 'confirmed'
              AND b.admin_reminder_30_sent = 0
        ");
        $stmt->execute([$today, $windowStart, $windowEnd]);
        foreach ($stmt->fetchAll() as $b) {
            if (emailAdminPreAppointment($b)) {
                $db->prepare("UPDATE bookings SET admin_reminder_30_sent = 1 WHERE id = ?")->execute([$b['id']]);
                cronLog("[admin-30min] Pre-appointment alert → {$b['c_name']} at {$b['booked_time']} ({$b['booking_ref']})");
            }
        }
    }
} catch (Exception $e) {
    cronLog('[ERROR] Admin 30-min alert: ' . $e->getMessage());
}

// ─────────────────────────────────────────────────────────
// 8. AUTO-INCOMPLETE PAST BOOKINGS  (Phase R)
//    A booking is income ONLY once the owner marks it completed. Anything
//    still pending/confirmed 48h after its appointment is auto-marked
//    'incomplete' — it was not fulfilled, so no revenue and no loyalty. Any
//    paid deposit is forfeited to income (owner's decision). Fully reversible:
//    if the owner later marks it completed, revenue and loyalty are restored.
//    The 48h grace far exceeds any appointment length, so measuring from the
//    start time rather than the end is immaterial and never marks one early.
// ─────────────────────────────────────────────────────────
try {
    $cutoff = (clone $now)->modify('-48 hours')->format('Y-m-d H:i:s');

    $stmt = $db->prepare("
        SELECT b.id, b.booking_ref
        FROM bookings b
        WHERE b.status IN ('confirmed', 'pending')
          AND TIMESTAMP(b.booked_date, b.booked_time) < ?
    ");
    $stmt->execute([$cutoff]);
    $toIncomplete = $stmt->fetchAll();

    foreach ($toIncomplete as $b) {
        $db->prepare("UPDATE bookings SET status = 'incomplete' WHERE id = ?")
           ->execute([$b['id']]);
        // Forfeit any paid deposit to income; reverse loyalty if somehow present.
        onBookingStatusChanged($db, (int)$b['id'], 'incomplete');
        cronLog("[auto-incomplete] {$b['booking_ref']} marked incomplete (never completed)");
    }

    if (!empty($toIncomplete)) {
        cronLog('[auto-incomplete] ' . count($toIncomplete) . ' booking(s) marked incomplete');
    }
} catch (Exception $e) {
    cronLog('[ERROR] Auto-incomplete: ' . $e->getMessage());
}

// ─────────────────────────────────────────────────────────
// 10. REBOOK REMINDERS  (daytime only, 10:00–19:00 UK)
//     On the follow-up date the owner picked when completing the appointment
//     (bookings.rebook_on), else some weeks after it (services.rebook_weeks,
//     else the default in Settings; 0 = never; bookings.rebook_off = skip),
//     email a one-tap "Book again" link —
//     unless they've already booked again or turned emails off. Only bookings
//     that came DUE in the last 7 days are considered, so the first run never
//     emails a client's whole history. One email per client per run.
// ─────────────────────────────────────────────────────────
try {
    $hrNow = (int)$now->format('H');
    if ($hrNow >= 10 && $hrNow < 19 && getSetting('rebook_reminders_enabled', '1') === '1') {
        $defWeeks  = max(0, min(52, (int)getSetting('rebook_default_weeks', '6')));
        $weeksExpr = "COALESCE(s.rebook_weeks, {$defWeeks})";   // trusted int, inlined
        $today     = $now->format('Y-m-d');
        $since     = (clone $now)->modify('-7 days')->format('Y-m-d');
        $stmt = $db->prepare("
            SELECT b.id, b.customer_id, b.booked_date, s.name AS s_name,
                   c.name AS c_name, c.email AS c_email
            FROM bookings b
            JOIN services  s ON s.id = b.service_id
            JOIN customers c ON c.id = b.customer_id
            WHERE b.status = 'completed'
              AND b.rebook_reminder_sent_at IS NULL
              AND COALESCE(b.rebook_off, 0) = 0
              AND (b.rebook_on IS NOT NULL OR {$weeksExpr} > 0)
              -- the owner's chosen date wins (rebookPlan()); else service/default weeks
              AND COALESCE(b.rebook_on, DATE_ADD(b.booked_date, INTERVAL {$weeksExpr} WEEK)) BETWEEN ? AND ?
              AND c.email_optin = 1
              AND COALESCE(c.is_blocked, 0) = 0
              AND NOT EXISTS (
                  SELECT 1 FROM bookings nb
                  WHERE nb.customer_id = b.customer_id AND nb.id <> b.id
                    AND nb.booked_date > b.booked_date
                    AND nb.status IN ('pending','confirmed','completed')
              )
            ORDER BY b.customer_id, b.booked_date DESC
        ");
        $stmt->execute([$since, $today]);
        $byCustomer = [];
        foreach ($stmt->fetchAll() as $r) $byCustomer[(int)$r['customer_id']][] = $r;
        $markSent = $db->prepare("UPDATE bookings SET rebook_reminder_sent_at = NOW() WHERE id = ?");
        foreach ($byCustomer as $rows) {
            $b   = $rows[0];   // their most recent due appointment
            $url = rebookUrl($db, (int)$b['id'], true) ?: (rtrim(SITE_URL, '/') . '/booking');
            if (emailRebookReminder(['name' => $b['c_name'], 'email' => $b['c_email']], $b['s_name'], $b['booked_date'], $url)) {
                foreach ($rows as $r) $markSent->execute([(int)$r['id']]);
                cronLog("[rebook] Reminder → {$b['c_email']} (booking #{$b['id']})");
            }
        }
    }
} catch (Throwable $e) {
    cronLog('[ERROR] Rebook reminders: ' . $e->getMessage());
}

// ─────────────────────────────────────────────────────────
// 11. THANK-YOU MESSAGE  (daytime only, 10:00–19:00 UK)
//     "Thank you for coming in" with aftercare tips + social pages, some
//     hours after a completed appointment (aftercare_delay_hours, default 2).
//     Only appointments from the last 7 days, so switching this on never
//     emails old clients. A service message, so it doesn't need email_optin.
// ─────────────────────────────────────────────────────────
try {
    $hrNow = (int)$now->format('H');
    if ($hrNow >= 10 && $hrNow < 19 && getSetting('aftercare_enabled', '1') === '1') {
        $delay  = max(1, min(336, (int)getSetting('aftercare_delay_hours', '2')));
        $dueBy  = (clone $now)->modify("-{$delay} hours")->format('Y-m-d H:i:s');
        $oldest = (clone $now)->modify('-7 days')->format('Y-m-d H:i:s');
        $stmt = $db->prepare("
            SELECT b.id, b.booking_ref, b.customer_id, s.name AS s_name, s.category AS s_category, s.aftercare AS s_aftercare,
                   c.name AS c_name, c.email AS c_email
            FROM bookings b
            JOIN services  s ON s.id = b.service_id
            JOIN customers c ON c.id = b.customer_id
            WHERE b.status = 'completed'
              AND b.aftercare_sent_at IS NULL
              -- appointment in the last 7 days, marked completed at least N hours ago
              AND TIMESTAMP(b.booked_date, b.booked_time) >= ?
              AND b.updated_at <= ?
              AND c.email IS NOT NULL AND c.email <> ''
              AND COALESCE(c.is_blocked, 0) = 0
            LIMIT 30
        ");
        $stmt->execute([$oldest, $dueBy]);
        $mark = $db->prepare("UPDATE bookings SET aftercare_sent_at = NOW() WHERE id = ?");
        foreach ($stmt->fetchAll() as $b) {
            if (emailAftercare(['name' => $b['c_name'], 'email' => $b['c_email']], $b['s_name'], (int)$b['customer_id'],
                               (string)($b['s_category'] ?? ''), $b['s_aftercare'] ?? null)) {
                $mark->execute([(int)$b['id']]);
                cronLog("[aftercare] → {$b['c_email']} ({$b['booking_ref']})");
            }
        }
    }
} catch (Throwable $e) {
    cronLog('[ERROR] Aftercare: ' . $e->getMessage());
}

// ─────────────────────────────────────────────────────────
// 12. WIN-BACK: "WE MISS YOU"  (daytime only, 10:00–19:00 UK)
//     Clients whose last completed appointment was winback_after_days ago
//     (default 60) with nothing booked since get a friendly email, repeated
//     every winback_repeat_days (default 60; 0 = once per lapse) until
//     winback_stop_months without a visit (default 12; 0 = never stop).
//     Owner-approved: docs/mockups/2026-11-winback-repeat.png. Skips clients
//     who turned emails off, blocked clients, anyone sent a rebook reminder in
//     the last 21 days or a batch message in the last 14. At most 15 per run.
// ─────────────────────────────────────────────────────────
try {
    $hrNow = (int)$now->format('H');
    if ($hrNow >= 10 && $hrNow < 19 && getSetting('winback_enabled', '1') === '1') {
        $after  = max(14, min(365, (int)getSetting('winback_after_days', '60')));
        $repeat = max(0, min(365, (int)getSetting('winback_repeat_days', '60')));
        $stop   = max(0, min(60, (int)getSetting('winback_stop_months', '12')));
        // Trusted ints, inlined.
        $stopSql   = $stop > 0 ? "AND last_visit >= DATE_SUB(CURDATE(), INTERVAL {$stop} MONTH)" : '';
        $repeatSql = $repeat > 0 ? "OR c.winback_sent_at <= DATE_SUB(NOW(), INTERVAL {$repeat} DAY)" : '';
        $stmt = $db->prepare("
            SELECT c.id, c.name, c.email, MAX(b.booked_date) AS last_visit
            FROM customers c
            JOIN bookings b ON b.customer_id = c.id AND b.status = 'completed'
            WHERE c.email IS NOT NULL AND c.email <> ''
              AND c.email_optin = 1
              AND COALESCE(c.is_blocked, 0) = 0
              AND NOT EXISTS (SELECT 1 FROM bookings f WHERE f.customer_id = c.id AND f.status IN ('pending','confirmed'))
              AND NOT EXISTS (SELECT 1 FROM bookings r WHERE r.customer_id = c.id
                              AND r.rebook_reminder_sent_at > DATE_SUB(NOW(), INTERVAL 21 DAY))
              AND NOT EXISTS (SELECT 1 FROM message_batch_recipients m WHERE m.customer_id = c.id
                              AND m.status IN ('sent','opened') AND m.sent_at > DATE_SUB(NOW(), INTERVAL 14 DAY))
            GROUP BY c.id, c.name, c.email, c.winback_sent_at
            HAVING last_visit <= DATE_SUB(CURDATE(), INTERVAL {$after} DAY)
               {$stopSql}
               AND (c.winback_sent_at IS NULL OR c.winback_sent_at < last_visit {$repeatSql})
            ORDER BY last_visit DESC
            LIMIT 15
        ");
        $stmt->execute();
        $mark = $db->prepare("UPDATE customers SET winback_sent_at = NOW() WHERE id = ?");
        foreach ($stmt->fetchAll() as $c) {
            if (emailWinBack(['name' => $c['name'], 'email' => $c['email']], $c['last_visit'], (int)$c['id'])) {
                $mark->execute([(int)$c['id']]);
                cronLog("[winback] → {$c['email']} (last visit {$c['last_visit']})");
            }
        }
    }
} catch (Throwable $e) {
    cronLog('[ERROR] Win-back: ' . $e->getMessage());
}

// ─────────────────────────────────────────────────────────
// 13. REFERRAL SWEEP — earn / void / return "bring your bestie" rewards from
//     booking statuses. Catches status changes made by paths that don't call
//     onBookingStatusChanged (e.g. the auto-reject jobs above). Idempotent.
// ─────────────────────────────────────────────────────────
try {
    syncReferrals($db);
} catch (Throwable $e) {
    cronLog('[ERROR] Referral sweep: ' . $e->getMessage());
}

// ─────────────────────────────────────────────────────────
// 14. FINANCE SWEEP — shop sales, travel fees, products bought with bookings
//     and stock brought in line with order/booking states (self-healing; the
//     first run also back-fills history), then repeating monthly expenses.
// ─────────────────────────────────────────────────────────
try {
    $fin = financeSweep($db);
    if ($fin['recurring'] > 0) cronLog("[finance] {$fin['recurring']} repeating expense(s) posted");
} catch (Throwable $e) {
    cronLog('[ERROR] Finance sweep: ' . $e->getMessage());
}

// ─────────────────────────────────────────────────────────
// 15. BATCH MESSAGES — finish any email batch the owner started and then
//     left the page (the page normally sends them itself, with a progress bar).
// ─────────────────────────────────────────────────────────
try {
    $n = sendPendingBatches($db);
    if ($n > 0) cronLog("[batch] {$n} batch email(s) sent");
} catch (Throwable $e) {
    cronLog('[ERROR] Batch messages: ' . $e->getMessage());
}

// ─────────────────────────────────────────────────────────
// 9. PORTAL AUTH CLEANUP  (Phase A)
//    Purge expired login codes and remember-me tokens.
// ─────────────────────────────────────────────────────────
try {
    require_once __DIR__ . '/../includes/portal-auth.php';
    portalAuthCleanup($db);
} catch (Throwable $e) {
    cronLog('[ERROR] Portal auth cleanup: ' . $e->getMessage());
}

cronLog('Cron completed');
