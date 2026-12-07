<?php
// ============================================================
// BraidedbyAGB — WhatsApp booking assistant: WhatsApp side
// FILE: /includes/whatsapp.php
// Approved design: docs/mockups/2026-12-whatsapp-agent.png + -details.png.
//
// - Talks to the WhatsApp Business Platform (Cloud API) over curl, like the
//   rest of the site talks to Stripe and Resend (no SDK, nothing in vendor/).
// - Keeps the conversation log (wa_conversations / wa_messages) shown in
//   Admin → WhatsApp.
// - Makes the assistant's bookings: a normal PENDING booking with a payment
//   link (the same /pay page and Stripe flow as an admin deposit link), held
//   for wapp_hold_minutes(). The slot is held because pending bookings occupy
//   the chair (SCHEDULE_ACTIVE_STATUSES).
// The AI side (Claude) is includes/wa-assistant.php.
//
// Function prefix: wapp* (the wa* names belong to the business-number helpers
// in helpers.php).
// ============================================================
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/scheduling.php';

// ── Settings (Admin → Settings → WhatsApp assistant) ──────────
function wappSetting(string $key, string $default = ''): string {
    try { return trim(getSetting($key, $default)); } catch (Throwable $e) { return $default; }
}
/** Connected to WhatsApp: the number id + access token are saved. */
function wappConfigured(): bool {
    return wappSetting('wa_phone_number_id') !== '' && wappSetting('wa_access_token') !== '';
}
/** The assistant answers clients (switched on, connected, Claude key saved). */
function wappAssistantOn(): bool {
    return wappSetting('wa_assistant_enabled', '0') === '1' && wappConfigured()
        && wappSetting('anthropic_api_key') !== '';
}
function wappHoldMinutes(): int {
    $m = (int) wappSetting('wa_hold_minutes', '30');
    return $m >= 10 && $m <= 240 ? $m : 30;
}
/** Test mode: when numbers are listed, the assistant answers ONLY those. */
function wappTestNumbers(): array {
    $raw = wappSetting('wa_test_numbers');
    if ($raw === '') return [];
    $out = [];
    foreach (preg_split('/[\s,;]+/', $raw) as $n) {
        $n = wappNormaliseWaId($n);
        if ($n !== '') $out[] = $n;
    }
    return $out;
}
/**
 * Practice chats (Admin → WhatsApp → Practice chat): the owner plays the
 * client in the admin, so the assistant can be tried before (and without)
 * the WhatsApp connection. Nothing is sent to WhatsApp for these.
 */
function wappIsPractice(string $waId): bool {
    return strncmp($waId, 'test', 4) === 0;
}
function wappAnswersNumber(string $waId): bool {
    $test = wappTestNumbers();
    return !$test || in_array($waId, $test, true);
}

// ── Phone numbers ──────────────────────────────────────────
/** Any UK/intl form → WhatsApp id (digits, country code, no +): 447312017135 */
function wappNormaliseWaId(string $raw): string {
    $d = preg_replace('/\D/', '', $raw);
    if ($d === '') return '';
    if (strncmp($d, '00', 2) === 0) $d = substr($d, 2);
    if ($d[0] === '0') $d = '44' . substr($d, 1);
    return $d;
}
/** WhatsApp id → how phones are written on client records: 07312 017135 (UK) or +<intl> */
function wappDisplayPhone(string $waId): string {
    if (strncmp($waId, '44', 2) === 0 && strlen($waId) === 12) {
        $l = '0' . substr($waId, 2);
        return substr($l, 0, 5) . ' ' . substr($l, 5);
    }
    return '+' . $waId;
}
/** Last 4 digits only, for screens a client might see: 07••• ••••88 */
function wappMaskPhone(string $waId): string {
    $l = strncmp($waId, '44', 2) === 0 ? '0' . substr($waId, 2) : '+' . $waId;
    return substr($l, 0, 2) . '••• ••••' . substr($l, -2);
}
/** to•••@hotmail.com */
function wappMaskEmail(string $email): string {
    $at = strpos($email, '@');
    if ($at === false) return '•••';
    return substr($email, 0, min(2, $at)) . '•••' . substr($email, $at);
}

// ── WhatsApp Cloud API ─────────────────────────────────────
function wappGraphUrl(string $path): string {
    $v = wappSetting('wa_graph_version', 'v23.0');
    if (!preg_match('/^v\d+\.\d+$/', $v)) $v = 'v23.0';
    return 'https://graph.facebook.com/' . $v . '/' . ltrim($path, '/');
}

/** POST JSON to the Graph API. Returns [httpCode, decodedBody|null, error]. */
function wappGraphPost(string $path, array $body): array {
    $ch = curl_init(wappGraphUrl($path));
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . wappSetting('wa_access_token'),
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
    $resp = curl_exec($ch);
    $err  = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $json = is_string($resp) ? json_decode($resp, true) : null;
    if ($code < 200 || $code >= 300) {
        $msg = $json['error']['message'] ?? ($err ?: ('HTTP ' . $code));
        error_log('WhatsApp API ' . $path . ' failed: ' . $msg);
        return [$code, $json, $msg];
    }
    return [$code, $json, ''];
}

/**
 * Send a text message to a client and log it. WhatsApp caps a message at 4096
 * characters; longer text is split on paragraph breaks.
 * Returns '' on success, else the error.
 */
function wappSendText(PDO $db, int $convId, string $waId, string $text, string $author = 'assistant'): string {
    $text = trim($text);
    if ($text === '') return '';
    if (wappIsPractice($waId)) {   // practice chat: shown in the admin only
        wappLogMessage($db, $convId, 'out', $author, 'text', $text, null, 'practice', 1);
        return '';
    }
    if (!wappConfigured()) return 'WhatsApp is not connected yet.';
    $parts = [];
    while (mb_strlen($text) > 4000) {
        $cut = mb_strrpos(mb_substr($text, 0, 4000), "\n\n");
        if ($cut === false || $cut < 1000) $cut = 4000;
        $parts[] = mb_substr($text, 0, $cut);
        $text    = ltrim(mb_substr($text, $cut));
    }
    $parts[] = $text;
    $lastErr = '';
    foreach ($parts as $p) {
        [$code, $json, $err] = wappGraphPost(wappSetting('wa_phone_number_id') . '/messages', [
            'messaging_product' => 'whatsapp',
            'recipient_type'    => 'individual',
            'to'                => $waId,
            'type'              => 'text',
            'text'              => ['preview_url' => true, 'body' => $p],
        ]);
        $wamid = $json['messages'][0]['id'] ?? null;
        wappLogMessage($db, $convId, 'out', $author, 'text', $p, $wamid, $err ? 'failed' : 'sent', 1);
        if ($err) $lastErr = $err;
    }
    return $lastErr;
}

/** Blue ticks: tell WhatsApp we've read the client's message. Best effort. */
function wappMarkRead(string $wamid): void {
    if (!wappConfigured() || $wamid === '') return;
    wappGraphPost(wappSetting('wa_phone_number_id') . '/messages', [
        'messaging_product' => 'whatsapp',
        'status'            => 'read',
        'message_id'        => $wamid,
    ]);
}

/** Meta signs every webhook with the app secret (X-Hub-Signature-256). */
function wappVerifySignature(string $rawBody, string $header): bool {
    $secret = wappSetting('wa_app_secret');
    if ($secret === '' || strncmp($header, 'sha256=', 7) !== 0) return false;
    return hash_equals(hash_hmac('sha256', $rawBody, $secret), substr($header, 7));
}

// ── Conversations + log ───────────────────────────────────
function wappConversation(PDO $db, string $waId, ?string $profileName = null): array {
    $db->prepare("INSERT INTO wa_conversations (wa_id, profile_name) VALUES (?, ?)
                  ON DUPLICATE KEY UPDATE profile_name = COALESCE(VALUES(profile_name), profile_name)")
       ->execute([$waId, $profileName !== null && $profileName !== '' ? mb_substr($profileName, 0, 120) : null]);
    $s = $db->prepare("SELECT * FROM wa_conversations WHERE wa_id = ?");
    $s->execute([$waId]);
    $conv = $s->fetch();
    if ($conv && !$conv['customer_id']) {
        $c = wappFindClientByPhone($db, $waId);
        if ($c) {
            $db->prepare("UPDATE wa_conversations SET customer_id = ? WHERE id = ?")->execute([$c['id'], $conv['id']]);
            $conv['customer_id'] = $c['id'];
        }
    }
    return $conv;
}

function wappLogMessage(PDO $db, int $convId, string $direction, string $author, string $type, ?string $body,
                        ?string $wamid = null, ?string $status = null, int $processed = 0): int {
    try {
        $db->prepare("INSERT INTO wa_messages (conversation_id, direction, author, msg_type, body, wa_message_id, status, processed)
                      VALUES (?,?,?,?,?,?,?,?)")
           ->execute([$convId, $direction, $author, $type, $body, $wamid, $status, $processed]);
    } catch (PDOException $e) {
        if ((int) ($e->errorInfo[1] ?? 0) === 1062) return 0;   // WhatsApp re-sent a message we already have
        throw $e;
    }
    $id = (int) $db->lastInsertId();
    $preview = mb_substr(($author === 'client' ? '' : ($author === 'owner' ? 'You: ' : 'Assistant: ')) . trim((string) $body), 0, 250);
    $db->prepare("UPDATE wa_conversations SET last_message_at = NOW(), last_preview = ?" .
                 ($direction === 'in' ? ", last_client_message_at = NOW(), unread = unread + 1" : '') .
                 " WHERE id = ?")->execute([$preview, $convId]);
    return $id;
}

/** WhatsApp only allows free-text replies within 24 hours of the client's last message. */
function wappWindowOpen(array $conv): bool {
    if (wappIsPractice((string) ($conv['wa_id'] ?? ''))) return true;
    return !empty($conv['last_client_message_at']) && strtotime($conv['last_client_message_at']) > time() - 24 * 3600 + 60;
}

/** Flag a chat for the owner (once per episode): email + phone alert. */
function wappNeedsOwner(PDO $db, int $convId, string $reason): void {
    $s = $db->prepare("SELECT * FROM wa_conversations WHERE id = ?");
    $s->execute([$convId]);
    $conv = $s->fetch();
    if (!$conv) return;
    $reason = mb_substr(trim($reason) ?: 'Needs your reply', 0, 250);
    $db->prepare("UPDATE wa_conversations SET needs_owner = 1, needs_reason = ? WHERE id = ?")->execute([$reason, $convId]);
    if ((int) $conv['needs_owner'] === 1) return;   // already alerted
    $who  = $conv['profile_name'] ?: wappDisplayPhone($conv['wa_id']);
    $link = rtrim(ADMIN_URL, '/') . '/whatsapp.php?c=' . $convId;
    try {
        if (is_readable(__DIR__ . '/fcm.php')) {
            require_once __DIR__ . '/fcm.php';
            if (function_exists('fcm_send')) fcm_send('WhatsApp: ' . $who . ' needs you', $reason, ['type' => 'whatsapp', 'conversation_id' => $convId]);
        }
    } catch (Throwable $e) { error_log('wappNeedsOwner push: ' . $e->getMessage()); }
    try {
        require_once __DIR__ . '/mailer.php';
        $mail = createMailer();
        $mail->addAddress(SITE_EMAIL, SITE_NAME . ' Admin');
        $mail->Subject = 'WhatsApp: ' . $who . ' needs you';
        $mail->Body = emailWrapper("
            <h2>A WhatsApp chat needs you</h2>
            <p><strong>" . htmlspecialchars($who) . "</strong> (" . htmlspecialchars(wappDisplayPhone($conv['wa_id'])) . ")</p>
            <div class='detail-box'><p style='margin:0'>" . htmlspecialchars($reason) . "</p></div>
            <p>The assistant has told them the team will reply and has gone quiet in this chat until you hand it back.</p>
            <p><a href='{$link}' style='background:#800080;color:#fff;padding:12px 24px;text-decoration:none;border-radius:6px;display:inline-block'>Open the chat</a></p>
        ");
        $mail->send();
    } catch (Throwable $e) { error_log('wappNeedsOwner email: ' . $e->getMessage()); }
}

// ── Clients ────────────────────────────────────────────────
/** Client record whose phone matches this WhatsApp number (last 10 digits), newest booking first. */
function wappFindClientByPhone(PDO $db, string $waId): ?array {
    $last10 = substr(preg_replace('/\D/', '', $waId), -10);
    if (strlen($last10) < 10) return null;
    $s = $db->prepare("
        SELECT c.id, c.name, c.email, c.phone,
               (SELECT MAX(b.created_at) FROM bookings b WHERE b.customer_id = c.id) AS last_booked
        FROM customers c
        WHERE c.phone IS NOT NULL AND c.phone <> ''
          AND RIGHT(REGEXP_REPLACE(c.phone, '[^0-9]', ''), 10) = ?
        ORDER BY last_booked IS NULL, last_booked DESC, c.id DESC
        LIMIT 1");
    $s->execute([$last10]);
    return $s->fetch() ?: null;
}

// ── Services, prices, times (all read live) ───────────────
function wappServiceDuration(PDO $db, int $serviceId, ?int $variantId): int {
    $q = $db->prepare("SELECT COALESCE(NULLIF(sv.duration_mins,0), NULLIF(s.duration_mins,0), 60)
                       FROM services s LEFT JOIN service_variants sv ON sv.id = ? AND sv.service_id = s.id
                       WHERE s.id = ?");
    $q->execute([$variantId, $serviceId]);
    return (int) ($q->fetchColumn() ?: 60);
}

function wappHoursLabel(int $mins): string {
    $h = $mins / 60;
    return ($h == floor($h) ? (int) $h : rtrim(rtrim(number_format($h, 1), '0'), '.')) . ($h == 1 ? ' hour' : ' hours');
}

// ── Bookings the assistant makes ──────────────────────────
/**
 * Create a PENDING booking held for wappHoldMinutes(), with a payment link.
 * Same checks as the website checkout (live price, opening hours, free slot,
 * blocked client). Returns ['ok'=>true, ...] or ['ok'=>false, 'error'=>...].
 */
function wappCreateHold(PDO $db, array $conv, array $in): array {
    $serviceId = (int) ($in['service_id'] ?? 0);
    $variantId = !empty($in['variant_id']) ? (int) $in['variant_id'] : null;
    $addonIds  = array_values(array_unique(array_filter(array_map('intval', (array) ($in['addon_ids'] ?? [])))));
    $date      = (string) ($in['date'] ?? '');
    $time      = (string) ($in['time'] ?? '');
    $name      = trim(strip_tags((string) ($in['full_name'] ?? '')));
    $email     = strtolower(trim((string) ($in['email'] ?? '')));
    $notes     = mb_substr(trim(strip_tags((string) ($in['notes'] ?? ''))), 0, 500);

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) return ['ok' => false, 'error' => 'Date must be YYYY-MM-DD.'];
    if (preg_match('/^\d{1,2}:\d{2}$/', $time)) $time .= ':00';
    if (!preg_match('/^\d{2}:\d{2}:\d{2}$/', $time)) return ['ok' => false, 'error' => 'Time must be HH:MM (24-hour), as given by find_free_times.'];
    if (strtotime($date . ' ' . $time) < time()) return ['ok' => false, 'error' => 'That time has already passed.'];

    // Who: a saved client (email left empty) or the name + email the client gave.
    $saved = $conv['customer_id'] ? wappCustomer($db, (int) $conv['customer_id']) : null;
    if ($email === '') {
        if (!$saved || empty($saved['email'])) return ['ok' => false, 'error' => 'No email on file for this number: ask the client for their email address.'];
        $email = strtolower($saved['email']);
        if ($name === '') $name = (string) $saved['name'];
    }
    if (!validateEmail($email)) return ['ok' => false, 'error' => 'That email address does not look valid: ask the client to check it.'];
    if (mb_strlen($name) < 2) return ['ok' => false, 'error' => 'Ask the client for their full name.'];

    $price = serverBookingItemPrice($db, ['service_id' => $serviceId, 'variant_id' => $variantId, 'addons' => $addonIds]);
    if ($price === null) return ['ok' => false, 'error' => 'That service, option or add-on combination is not valid. Check get_service_details.'];
    $dur = wappServiceDuration($db, $serviceId, $variantId);

    if (!withinBusinessHours($time, $dur)) return ['ok' => false, 'error' => 'That start time does not fit inside opening hours. Offer a time from find_free_times.'];

    $total   = (float) $price['total'];
    $deposit = (float) $price['deposit'];
    $token   = bin2hex(random_bytes(32));
    $holdMin = wappHoldMinutes();

    $db->beginTransaction();
    try {
        if (!isSlotAvailable($date, $time, $dur)) {
            $db->rollBack();
            return ['ok' => false, 'error' => 'That time is no longer free. Call find_free_times again and offer other times.'];
        }
        $customerId = findOrCreateCustomer($db, mb_substr($name, 0, 120), $email,
                                           wappIsPractice($conv['wa_id']) ? '' : wappDisplayPhone($conv['wa_id']), null);
        if (!$customerId) { $db->rollBack(); return ['ok' => false, 'error' => 'Could not save the client record.']; }
        if (isCustomerBlocked($db, $customerId)) {
            $db->rollBack();
            return ['ok' => false, 'error' => 'BLOCKED: this client cannot book online. Do not explain why; hand the chat to the owner.'];
        }
        $ref = generateBookingRef();
        $db->prepare("
            INSERT INTO bookings
                (booking_ref, customer_id, service_id, variant_id, booked_date, booked_time,
                 status, payment_method, deposit_amount, deposit_paid, total_price, remaining_balance,
                 client_notes, admin_notes, policy_accepted, payment_token, payment_method_allowed)
            VALUES (?,?,?,?,?,?, 'pending','stripe', ?,0,?,?, ?,?,0,?,'both')
        ")->execute([
            $ref, $customerId, $serviceId, $variantId, $date, $time,
            $deposit, $total, round($total - $deposit, 2),
            $notes !== '' ? $notes : null,
            'Booked by the WhatsApp assistant. Waiting for the client to pay the deposit.',
            $token,
        ]);
        $bookingId = (int) $db->lastInsertId();
        $insAddon  = $db->prepare("INSERT INTO booking_addons (booking_id, addon_id, price_charged) SELECT ?, id, price FROM service_addons WHERE id = ?");
        foreach ($addonIds as $a) $insAddon->execute([$bookingId, $a]);
        $db->prepare("INSERT INTO payments (booking_id, amount, currency, type, method, status) VALUES (?,?,'GBP','deposit','stripe','pending')")
           ->execute([$bookingId, $deposit]);
        $db->prepare("INSERT INTO wa_holds (booking_id, conversation_id, status, expires_at) VALUES (?,?,'held', NOW() + INTERVAL {$holdMin} MINUTE)")
           ->execute([$bookingId, (int) $conv['id']]);
        $db->prepare("UPDATE wa_conversations SET customer_id = ? WHERE id = ?")->execute([$customerId, (int) $conv['id']]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('wappCreateHold: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'The booking could not be saved (system error). Hand the chat to the owner.'];
    }

    return [
        'ok'              => true,
        'booking_ref'     => $ref,
        'payment_link'    => rtrim(SITE_URL, '/') . '/pay?token=' . $token,
        'held_for_minutes'=> $holdMin,
        'held_until'      => date('H:i', time() + $holdMin * 60),
        'total'           => formatPrice($total),
        'deposit_now'     => formatPrice($deposit),
        'balance_on_day'  => formatPrice($total - $deposit),
        'date'            => date('l j F Y', strtotime($date)),
        'time'            => date('g:ia', strtotime($time)),
        'confirmation_email_to' => wappMaskEmail($email),
    ];
}

function wappCustomer(PDO $db, int $id): ?array {
    $s = $db->prepare("SELECT id, name, email, phone FROM customers WHERE id = ?");
    $s->execute([$id]);
    return $s->fetch() ?: null;
}

/** The hold for a booking (or null when it wasn't made on WhatsApp). */
function wappHoldForBooking(PDO $db, int $bookingId): ?array {
    try {
        $s = $db->prepare("SELECT * FROM wa_holds WHERE booking_id = ?");
        $s->execute([$bookingId]);
        return $s->fetch() ?: null;
    } catch (Throwable $e) {
        return null;   // table not created yet
    }
}

/** A held booking whose time ran out (and payment wasn't started) is no longer payable. */
function wappHoldExpired(array $hold): bool {
    return $hold['status'] === 'expired' || $hold['status'] === 'cancelled'
        || ($hold['status'] === 'held' && strtotime($hold['expires_at']) < time());
}

/** Cancel one held booking (assistant tool or expiry). Only unpaid, pending bookings. */
function wappReleaseHold(PDO $db, int $bookingId, string $newStatus, string $note): bool {
    $db->beginTransaction();
    try {
        $s = $db->prepare("SELECT b.id FROM bookings b JOIN wa_holds h ON h.booking_id = b.id
                           WHERE b.id = ? AND b.deposit_paid = 0 AND b.status = 'pending'
                             AND b.payment_method = 'stripe' AND h.status = 'held' FOR UPDATE");
        $s->execute([$bookingId]);
        if (!$s->fetch()) { $db->rollBack(); return false; }
        $db->prepare("UPDATE bookings SET status = 'rejected', payment_token = NULL, admin_notes = ? WHERE id = ?")
           ->execute([$note, $bookingId]);
        $db->prepare("UPDATE wa_holds SET status = ? WHERE booking_id = ?")->execute([$newStatus, $bookingId]);
        $db->commit();
        return true;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('wappReleaseHold: ' . $e->getMessage());
        return false;
    }
}

/**
 * Release holds whose time ran out without payment starting, and tell the
 * client on WhatsApp. Called from the scheduler and on each webhook.
 */
function wappExpireHolds(PDO $db): int {
    try {
        $rows = $db->query("SELECT h.booking_id, h.conversation_id, b.booked_date, b.booked_time, c.wa_id
                            FROM wa_holds h
                            JOIN bookings b ON b.id = h.booking_id
                            JOIN wa_conversations c ON c.id = h.conversation_id
                            WHERE h.status = 'held' AND h.expires_at < NOW()
                              AND b.deposit_paid = 0 AND b.payment_method = 'stripe'
                            LIMIT 20")->fetchAll();
    } catch (Throwable $e) {
        return 0;   // tables not created yet
    }
    $n = 0;
    foreach ($rows as $r) {
        if (!wappReleaseHold($db, (int) $r['booking_id'], 'expired', 'WhatsApp assistant hold expired: the deposit was not paid in time.')) continue;
        $n++;
        $when = date('D j M', strtotime($r['booked_date'])) . ' at ' . date('g:ia', strtotime($r['booked_time']));
        $msg  = "The time we were holding for you ({$when}) has now been released, as the deposit wasn't paid in time. "
              . "If you'd still like to book, just message me here and I'll check what's free 💜";
        $cs = $db->prepare("SELECT * FROM wa_conversations WHERE id = ?");
        $cs->execute([(int) $r['conversation_id']]);
        $full = $cs->fetch();
        if ($full && wappWindowOpen($full) && $full['mode'] === 'assistant') {
            wappSendText($db, (int) $full['id'], $full['wa_id'], $msg, 'system');
        }
    }
    return $n;
}

/**
 * Called by Stripe finalisation after a deposit link is paid. When the booking
 * was made on WhatsApp: mark the hold paid and thank the client in the chat.
 * Never throws (money is already captured).
 */
function wappBookingPaid(PDO $db, int $bookingId): void {
    try {
        $hold = wappHoldForBooking($db, $bookingId);
        if (!$hold) return;
        $db->prepare("UPDATE wa_holds SET status = 'paid' WHERE booking_id = ?")->execute([$bookingId]);
        $db->prepare("UPDATE bookings SET admin_notes = 'Booked by the WhatsApp assistant. Deposit paid.' WHERE id = ?")->execute([$bookingId]);
        $s = $db->prepare("SELECT b.booking_ref, b.booked_date, b.booked_time, c.id AS conv_id, c.wa_id, c.mode, c.last_client_message_at
                           FROM bookings b JOIN wa_conversations c ON c.id = ? WHERE b.id = ?");
        $s->execute([(int) $hold['conversation_id'], $bookingId]);
        $r = $s->fetch();
        if (!$r || !wappConfigured() || !wappWindowOpen($r)) return;
        $when = date('l j F', strtotime($r['booked_date'])) . ' at ' . date('g:ia', strtotime($r['booked_time']));
        wappSendText($db, (int) $r['conv_id'], $r['wa_id'],
            "✅ Deposit received, you're booked for {$when}! Your booking reference is *{$r['booking_ref']}* and your confirmation is on its way by email. See you soon 💜",
            'system');
    } catch (Throwable $e) {
        error_log('wappBookingPaid (non-fatal): ' . $e->getMessage());
    }
}

/**
 * "Confirm & pay" (deposit page) for a booking the assistant made: the client
 * checks their name + email, may opt in to offers, and MUST tick the policies.
 * Saves the details on the client record (moving the booking to the right
 * client if they changed the email) and records the policy agreement.
 * Returns '' when fine, else a message for the client.
 */
function wappApplyPayDetails(PDO $db, int $bookingId, array $in): string {
    $name  = trim(strip_tags((string) ($in['wa_name'] ?? '')));
    $email = strtolower(trim((string) ($in['wa_email'] ?? '')));
    if (mb_strlen($name) < 2)   return 'Please enter your full name.';
    if (!validateEmail($email)) return 'Please enter a valid email address.';
    if (empty($in['wa_policy']) || $in['wa_policy'] === '0' || $in['wa_policy'] === 'false') return 'Please tick to agree to our policies before paying.';
    $optin = (!empty($in['wa_optin']) && $in['wa_optin'] !== '0' && $in['wa_optin'] !== 'false') ? 1 : 0;

    $s = $db->prepare("SELECT b.customer_id, c.phone, h.conversation_id FROM bookings b
                       JOIN customers c ON c.id = b.customer_id
                       JOIN wa_holds h ON h.booking_id = b.id WHERE b.id = ?");
    $s->execute([$bookingId]);
    $row = $s->fetch();
    if (!$row) return 'This booking could not be found. Please message us on WhatsApp.';
    $cid = findOrCreateCustomer($db, mb_substr($name, 0, 120), $email, (string) $row['phone'], $optin);
    if (!$cid) return 'We could not save your details. Please try again.';
    if (isCustomerBlocked($db, $cid)) return 'We are unable to accept this booking online. Please message us on WhatsApp.';
    $db->prepare("UPDATE bookings SET customer_id = ?, policy_accepted = 1 WHERE id = ?")->execute([$cid, $bookingId]);
    $db->prepare("UPDATE wa_conversations SET customer_id = ? WHERE id = ?")->execute([$cid, (int) $row['conversation_id']]);
    return '';
}
