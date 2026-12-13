<?php
// ============================================================
// BraidedbyAGB — Gift vouchers (owner-approved 13 Dec 2026,
// docs/mockups/2026-12-gift-voucher.png)
// FILE: /includes/vouchers.php
//
// Money rules:
//  - A voucher is only 'active' once paid (Stripe finalize, amount checked) or
//    issued by the owner in admin. Amount and balance always come from the DB.
//  - At the booking pay step a voucher covers the amount due now (deposit +
//    travel) first, then comes off the balance on the day.
//  - The balance is only taken when the booking is actually paid: at once when
//    the voucher covers everything due now, otherwise in finalizeCartPayment
//    after Stripe confirms the card payment. An abandoned checkout takes nothing.
// Assumes config/database.php + includes/helpers.php are loaded.
// ============================================================

const VOUCHER_MIN = 20;
const VOUCHER_MAX = 500;
const VOUCHER_PRESETS = [50, 100, 150];
const VOUCHER_VALID_MONTHS = 12;

/**
 * The gift-voucher message for today (owner, 13 Dec 2026: vouchers all year for
 * birthdays, Mother's Day, Valentine's Day, graduations and Christmas). Changes by
 * itself through the year. Returns ['title' => ..., 'body' => ...].
 */
function voucherOccasion(?string $today = null): array {
    $t = $today ?? date('Y-m-d');
    $y = (int)substr($t, 0, 4); $md = substr($t, 5);
    // Mothering Sunday (UK) = 3 weeks before Easter Sunday; Easter = Good Friday + 2 days.
    $mothers = null;
    foreach (ukBankHolidays($y) as $d => $name) if ($name === 'Good Friday') $mothers = date('Y-m-d', strtotime($d . ' +2 days -21 days'));
    $body = 'Treat someone special to their next hairstyle with a BraidedbyAGB gift voucher.';
    if ($md >= '01-20' && $md <= '02-14')
        return ['title' => "Give the gift of beautiful braids this Valentine's Day!", 'body' => 'Treat your special someone to their next hairstyle with a BraidedbyAGB gift voucher.'];
    if ($mothers && $t > $y . '-02-14' && $t >= date('Y-m-d', strtotime($mothers . ' -24 days')) && $t <= $mothers)
        return ['title' => "Give the gift of beautiful braids this Mother's Day!", 'body' => 'Treat Mum to her next hairstyle with a BraidedbyAGB gift voucher.'];
    if ($md >= '06-01' && $md <= '07-31')
        return ['title' => 'Celebrate their graduation with beautiful braids!', 'body' => 'Treat the graduate to a fresh new hairstyle with a BraidedbyAGB gift voucher.'];
    if ($md >= '11-15' && $md <= '12-25')
        return ['title' => 'Give the gift of beautiful braids this Christmas!', 'body' => $body];
    return ['title' => 'Give the gift of beautiful braids!', 'body' => 'Perfect for birthdays and special days. ' . $body];
}

/** The occasions vouchers are made for, for small print under the message. */
const VOUCHER_OCCASIONS = "Birthdays · Mother's Day · Valentine's Day · Graduations · Christmas";

/** A new unique code like AGB-7KQ4-M2XP (no 0/O/1/I to avoid misreading). */
function voucherNewCode(PDO $db): string {
    $alpha = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    for ($try = 0; $try < 20; $try++) {
        $c = 'AGB-';
        for ($i = 0; $i < 8; $i++) { $c .= $alpha[random_int(0, strlen($alpha) - 1)]; if ($i === 3) $c .= '-'; }
        $s = $db->prepare("SELECT COUNT(*) FROM gift_vouchers WHERE code = ?");
        $s->execute([$c]);
        if ((int)$s->fetchColumn() === 0) return $c;
    }
    throw new RuntimeException('Could not create a voucher code');
}

/** Tidy what a client typed: upper case, no spaces, dashes put back. */
function voucherNormaliseCode(string $raw): string {
    $c = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $raw));
    if (strlen($c) === 11 && str_starts_with($c, 'AGB')) return 'AGB-' . substr($c, 3, 4) . '-' . substr($c, 7, 4);
    return $c;
}

/** The voucher row if it can be spent today (active, not expired, money left), else null. */
function voucherUsable(PDO $db, string $code, bool $forUpdate = false): ?array {
    $code = voucherNormaliseCode($code);
    if ($code === '') return null;
    $s = $db->prepare("SELECT * FROM gift_vouchers WHERE code = ? AND status = 'active'
                       AND balance > 0 AND (expires_at IS NULL OR expires_at >= CURDATE())" . ($forUpdate ? ' FOR UPDATE' : ''));
    $s->execute([$code]);
    return $s->fetch() ?: null;
}

/**
 * How a voucher splits over a checkout. $dueNow = deposit(s) + travel.
 * Returns ['now' => covers now, 'later' => off the balance on the day, 'charge' => card amount].
 * Stripe can't take under 30p, so a tiny remainder is left as a 30p card payment.
 */
function voucherSplit(float $balance, float $dueNow, float $balanceOnDay): array {
    $now = min($balance, $dueNow);
    $charge = round($dueNow - $now, 2);
    if ($charge > 0 && $charge < 0.30) { $now = max(0, round($dueNow - 0.30, 2)); $charge = round($dueNow - $now, 2); }
    $later = max(0, min(round($balance - $now, 2), $balanceOnDay));
    return ['now' => round($now, 2), 'later' => round($later, 2), 'charge' => $charge];
}

/**
 * Take a checkout's voucher money from the balance (once). Call inside the
 * caller's transaction. Uses what the bookings recorded (voucher_now/later);
 * if the balance is short (spent twice at the same moment) it takes what is
 * left and returns the shortfall so the owner can collect it.
 */
function voucherApplyToGroup(PDO $db, string $groupRef): float {
    $s = $db->prepare("SELECT id, voucher_id, voucher_now, voucher_later, remaining_balance FROM bookings
                       WHERE cart_group_ref = ? AND voucher_id IS NOT NULL AND voucher_applied = 0 FOR UPDATE");
    $s->execute([$groupRef]);
    $rows = $s->fetchAll();
    if (!$rows) return 0.0;
    $vid  = (int)$rows[0]['voucher_id'];
    $want = 0.0;
    foreach ($rows as $r) $want += (float)$r['voucher_now'] + (float)$r['voucher_later'];
    $want = round($want, 2);

    $v = $db->prepare("SELECT balance FROM gift_vouchers WHERE id = ? FOR UPDATE");
    $v->execute([$vid]);
    $bal  = (float)$v->fetchColumn();
    $take = round(min($bal, $want), 2);
    $short = round($want - $take, 2);

    $db->prepare("UPDATE gift_vouchers SET balance = balance - ? WHERE id = ?")->execute([$take, $vid]);
    $db->prepare("INSERT INTO gift_voucher_uses (voucher_id, cart_group_ref, amount, note) VALUES (?,?,?,?)")
       ->execute([$vid, $groupRef, $take, $short > 0 ? "Short by £{$short}: collect on the day" : 'Booking']);
    if ($short > 0) {
        // Put the shortfall back on the last booking's balance so the owner collects it.
        $last = end($rows);
        $db->prepare("UPDATE bookings SET remaining_balance = remaining_balance + ? WHERE id = ?")->execute([$short, $last['id']]);
        error_log("voucherApplyToGroup: voucher {$vid} short by {$short} on {$groupRef}");
    }
    $db->prepare("UPDATE bookings SET voucher_applied = 1 WHERE cart_group_ref = ? AND voucher_id IS NOT NULL")->execute([$groupRef]);
    $db->prepare("UPDATE payments p JOIN bookings b ON b.id = p.booking_id
                  SET p.status = 'succeeded', p.confirmed_by = 'voucher', p.confirmed_at = NOW()
                  WHERE b.cart_group_ref = ? AND p.method = 'voucher'")->execute([$groupRef]);
    return $short;
}

/** Make a paid voucher active (once). Returns true if this call activated it. */
function voucherActivate(PDO $db, int $voucherId, ?string $stripeId): bool {
    $u = $db->prepare("UPDATE gift_vouchers SET status = 'active', balance = amount, paid_at = NOW(), stripe_id = COALESCE(?, stripe_id),
                       expires_at = DATE_ADD(CURDATE(), INTERVAL " . VOUCHER_VALID_MONTHS . " MONTH)
                       WHERE id = ? AND status = 'pending'");
    $u->execute([$stripeId, $voucherId]);
    return $u->rowCount() === 1;
}

/** The voucher card as email HTML. */
function voucherCardHtml(array $v): string {
    $amt  = '£' . number_format((float)$v['amount'], 0);
    $to   = htmlspecialchars((string)($v['recipient_name'] ?: 'you'), ENT_QUOTES, 'UTF-8');
    $from = htmlspecialchars((string)$v['buyer_name'], ENT_QUOTES, 'UTF-8');
    $msg  = trim((string)$v['message']) !== '' ? '<p style="margin:6px 0 0;font-style:italic;color:#fff">&ldquo;' . htmlspecialchars($v['message'], ENT_QUOTES, 'UTF-8') . '&rdquo;</p>' : '';
    $exp  = $v['expires_at'] ? date('j F Y', strtotime($v['expires_at'])) : '';
    $code = htmlspecialchars($v['code'], ENT_QUOTES, 'UTF-8');
    $site = SITE_URL;
    return <<<HTML
<div style="background:linear-gradient(145deg,#7A0050 0%,#A8146E 55%,#CC1A8A 100%);background-color:#A8146E;border-radius:16px;padding:26px 22px;color:#fff;margin:16px 0;text-align:left">
  <div style="font-family:Montserrat,Arial,sans-serif;font-weight:900;font-size:17px;color:#fff">BraidedbyAGB</div>
  <div style="font-size:9px;letter-spacing:2px;color:#F0C030;font-weight:700">AFRICAN HAIR BRAIDING SPECIALIST</div>
  <div style="font-family:Georgia,serif;font-style:italic;font-size:30px;color:#F0C030;margin-top:16px">Gift Voucher</div>
  <div style="font-family:Montserrat,Arial,sans-serif;font-weight:900;font-size:46px;color:#fff;line-height:1.1">{$amt}</div>
  <p style="margin:8px 0 0;color:#fff">For <strong>{$to}</strong></p>{$msg}
  <p style="margin:4px 0 0;color:#fff">From {$from}</p>
  <div style="display:inline-block;margin-top:14px;background:#fff;color:#7A0050;font-family:Montserrat,Arial,sans-serif;font-weight:900;letter-spacing:3px;font-size:17px;border-radius:6px;padding:8px 14px">{$code}</div>
  <p style="margin:10px 0 0;font-size:12px;color:#fff;opacity:.9">Valid until {$exp} &middot; Book at <a href="{$site}/booking" style="color:#F0C030">braidedbyagb.co.uk/booking</a></p>
</div>
HTML;
}

/** Email the voucher (to the buyer, and to the recipient if chosen) and tell the owner. */
function voucherSendEmails(PDO $db, int $voucherId): void {
    require_once __DIR__ . '/mailer.php';
    $s = $db->prepare("SELECT * FROM gift_vouchers WHERE id = ?");
    $s->execute([$voucherId]);
    $v = $s->fetch();
    if (!$v) return;
    $card   = voucherCardHtml($v);
    $buyerF = htmlspecialchars(trim(explode(' ', (string)$v['buyer_name'])[0]) ?: 'there', ENT_QUOTES, 'UTF-8');
    $recip  = htmlspecialchars((string)($v['recipient_name'] ?: ''), ENT_QUOTES, 'UTF-8');
    $how    = '<p style="font-size:14px">To use it: choose a style at <a href="' . SITE_URL . '/booking">braidedbyagb.co.uk/booking</a>, then enter the code on the payment step. It pays the deposit first, and anything left comes off the balance on the day.</p>
               <p style="font-size:12px;color:#7A4A70">Valid for 12 months. Can be given to anyone. Not exchangeable for cash. <a href="' . SITE_URL . '/policies#gift-vouchers">Full voucher terms</a>.</p>';

    if ($v['send_to'] === 'recipient' && !empty($v['recipient_email'])) {
        $intro = '<h2>A gift for you 💜</h2><p><strong>' . htmlspecialchars($v['buyer_name'], ENT_QUOTES, 'UTF-8') . '</strong> has sent you a BraidedbyAGB gift voucher.</p>';
        sendMail($v['recipient_email'], 'You have a BraidedbyAGB gift voucher 🎁', emailWrapper($intro . $card . $how, 'A gift voucher for braids'));
        $buyerBody = "<h2>Thank you, {$buyerF} 💜</h2><p>Your gift voucher has been emailed to <strong>{$recip}</strong> (" . htmlspecialchars($v['recipient_email'], ENT_QUOTES, 'UTF-8') . "). Here is a copy for you:</p>" . $card;
    } else {
        $buyerBody = "<h2>Thank you, {$buyerF} 💜</h2><p>Here is your gift voucher" . ($recip ? " for <strong>{$recip}</strong>" : '') . ". Forward this email, print it, or show it on your phone.</p>" . $card . $how;
    }
    sendMail($v['buyer_email'], 'Your BraidedbyAGB gift voucher 🎁', emailWrapper($buyerBody, 'Your gift voucher'));

    $admin = '<h2>🎁 Gift voucher ' . ($v['source'] === 'admin' ? 'issued' : 'sold') . '</h2>
      <p><strong>£' . number_format((float)$v['amount'], 2) . '</strong> from ' . htmlspecialchars($v['buyer_name'], ENT_QUOTES, 'UTF-8') . ' (' . htmlspecialchars($v['buyer_email'], ENT_QUOTES, 'UTF-8') . ')'
      . ($recip ? ' for ' . $recip : '') . '. Code <strong>' . htmlspecialchars($v['code'], ENT_QUOTES, 'UTF-8') . '</strong>.</p>
      <p><a href="' . ADMIN_URL . '/gift-vouchers.php" style="background:#7A0050;color:#fff;padding:12px 24px;text-decoration:none;border-radius:6px;display:inline-block">See all vouchers</a></p>';
    sendMail(SITE_EMAIL, 'Gift voucher ' . ($v['source'] === 'admin' ? 'issued' : 'sold') . ': £' . number_format((float)$v['amount'], 0), emailWrapper($admin));
}
