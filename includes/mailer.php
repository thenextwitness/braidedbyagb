<?php
// ============================================================
// BraidedbyAGB — Email System (Resend HTTP API)
// FILE: /includes/mailer.php
//
// Transport is Resend (https://resend.com) over curl — no SMTP, no PHPMailer.
// All existing email functions are unchanged: they still call createMailer(),
// which now returns a lightweight shim exposing the same PHPMailer-style
// interface (addAddress / Subject / Body / AltBody / addAttachment / send).
// On send() the shim forwards everything to sendMail() → Resend.
// ============================================================

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/helpers.php';

/**
 * Low-level transport: send one email via the Resend API.
 *
 * @param string|array $to    A recipient string ("a@b.com" or "Name <a@b.com>")
 *                            or an array of such strings.
 * @param array        $attachments  [['filename'=>..., 'content'=>base64...], ...]
 * @return bool  true on success (HTTP 200/201 with an id), false otherwise (non-fatal).
 */
/**
 * Where hidden copies of client emails go ('' = copies switched off).
 * Settings → Follow-ups: client_copy_enabled (default on) and client_copy_email
 * (blank = SITE_EMAIL, the inbox that already gets booking alerts).
 */
function businessCopyAddress(): string {
    if (getSetting('client_copy_enabled', '1') !== '1') return '';
    $a = trim(html_entity_decode(getSetting('client_copy_email', ''), ENT_QUOTES, 'UTF-8'));
    if ($a === '' || !filter_var($a, FILTER_VALIDATE_EMAIL)) $a = defined('SITE_EMAIL') ? trim((string)SITE_EMAIL) : '';
    return filter_var($a, FILTER_VALIDATE_EMAIL) ? $a : '';
}

function sendMail($to, string $subject, string $html, string $altText = '', array $attachments = [], array $opts = []): bool {
    if (!defined('RESEND_API_KEY') || RESEND_API_KEY === '' || strpos(RESEND_API_KEY, 'xxxx') !== false) {
        error_log('sendMail: RESEND_API_KEY is not configured — email not sent.');
        return false;
    }

    $recipients = is_array($to) ? array_values(array_filter($to)) : [(string)$to];
    if (empty($recipients)) { error_log('sendMail: no recipient.'); return false; }

    // Live business WhatsApp number (Settings) — every email uses {{WA_*}} placeholders.
    $subject = waApplyTokens($subject);
    $html    = waApplyTokens($html);
    $altText = waApplyTokens($altText);

    // Always include a plain-text alternative. A multipart (HTML + text) email
    // scores noticeably better with spam filters than HTML-only. If the caller
    // didn't supply one, derive it from the HTML.
    if ($altText === '') {
        $altText = trim(preg_replace('/\n{3,}/', "\n\n",
            html_entity_decode(strip_tags(preg_replace('/<(br|\/p|\/div|\/tr|\/h[1-6])>/i', "\n", $html)), ENT_QUOTES, 'UTF-8')
        ));
    }

    $payload = [
        'from'     => MAIL_FROM_NAME . ' <' . MAIL_FROM . '>',
        'to'       => $recipients,
        'subject'  => $subject,
        'html'     => $html,
        'text'     => $altText,
        'reply_to' => MAIL_REPLY_TO,
        // Helps inbox placement (Gmail/Yahoo bulk-sender guidance) and gives a
        // one-click unsubscribe; points at the contact page + mailto.
        'headers'  => [
            'List-Unsubscribe' => '<' . SITE_URL . '/contact>, <mailto:' . MAIL_FROM . '?subject=unsubscribe>',
        ],
    ];
    if (!empty($attachments)) $payload['attachments'] = $attachments;
    // Hidden copy (Bcc) of client emails to the business inbox — owner request,
    // docs/mockups/2026-11-copy-business-inbox.png. Skipped for sign-in emails
    // ($opts['no_copy']) and for emails already addressed to the business.
    if (empty($opts['no_copy']) && ($copyTo = businessCopyAddress()) !== '') {
        $isBusiness = false;
        $biz = array_filter([strtolower($copyTo), defined('SITE_EMAIL') ? strtolower((string)SITE_EMAIL) : '']);
        foreach ($recipients as $r) {
            $addr = strtolower(trim(preg_match('/<([^>]+)>/', $r, $m) ? $m[1] : $r));
            if (in_array($addr, $biz, true)) { $isBusiness = true; break; }
        }
        if (!$isBusiness) $payload['bcc'] = [$copyTo];
    }

    $ch = curl_init('https://api.resend.com/emails');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . RESEND_API_KEY,
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_TIMEOUT        => 20,
    ]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($err) { error_log('sendMail curl error: ' . $err); return false; }
    if ($code === 200 || $code === 201) {
        $data = json_decode($resp, true);
        if (!empty($data['id'])) return true;
        error_log('sendMail: unexpected Resend response: ' . $resp);
        return false;
    }
    error_log("sendMail: Resend returned HTTP {$code}: " . $resp);
    return false;
}

/**
 * PHPMailer-compatible shim so all existing email functions keep working
 * unchanged. Collects recipients/subject/body/attachments, then on send()
 * forwards to sendMail() (Resend).
 */
class MailShim {
    public string $Subject = '';
    public string $Body    = '';
    public string $AltBody = '';
    /** true = no hidden business copy (sign-in codes, password notices). */
    public bool $noCopy = false;
    private array $recipients  = [];
    private array $attachments = [];

    public function addAddress(string $email, string $name = ''): void {
        if ($email === '') return;
        $this->recipients[] = $name !== '' ? "{$name} <{$email}>" : $email;
    }
    /** Mirrors PHPMailer::addAttachment($path, $name) — reads + base64-encodes the file. */
    public function addAttachment(string $path, string $name = ''): void {
        if (is_readable($path)) {
            $this->attachments[] = [
                'filename' => $name !== '' ? $name : basename($path),
                'content'  => base64_encode((string)file_get_contents($path)),
            ];
        }
    }
    public function send(): bool {
        if (empty($this->recipients)) return false;
        return sendMail($this->recipients, $this->Subject, $this->Body, $this->AltBody, $this->attachments, ['no_copy' => $this->noCopy]);
    }
}

/** Extra table row for a two-day appointment (day 2 = next day, same start), or ''. */
function day2Row(array $b): string {
    if (empty($b['day2_date']) || empty($b['day2_time'])) return '';
    return '<tr><td>Day 2:</td><td><strong>' . formatDate($b['day2_date']) . ', ' . formatTime($b['day2_time'])
         . '</strong> <span style="color:#7A4A70">(two-day appointment)</span></td></tr>';
}

// ── Base mailer factory (now returns the Resend-backed shim) ──
function createMailer(): MailShim {
    return new MailShim();
}

/**
 * Styled "Where to find us" address box for post-payment confirmation emails.
 * Returns '' when no business_address has been set, so it's safe to inject
 * unconditionally. The exact address is only included in PAID/confirmed emails.
 */
function appointmentLocationBlock(): string {
    $addr = salonAddress();
    if ($addr === '') return '';
    $addrHtml = nl2br(htmlspecialchars($addr, ENT_QUOTES, 'UTF-8'));
    return <<<HTML
<div class="detail-box">
  <p style="margin:0 0 8px;font-weight:700;font-size:14px;color:#4B0082;text-transform:uppercase;letter-spacing:0.05em">📍 Where to find us</p>
  <p style="margin:0;font-size:15px;line-height:1.6">{$addrHtml}</p>
</div>
HTML;
}

// ── Email wrapper template ────────────────────────────────
/**
 * A small "your account is ready" call-to-action for client-facing booking
 * emails. Every booker already has a passwordless account (keyed by their
 * email); this is how they find out it exists and can sign in with an emailed
 * code — no forced sign-up, surfaced at the natural moment.
 */
/**
 * Customer-facing "balance due" text. A booking with nothing left to pay (e.g.
 * paid in full via Klarna/Clearpay pay-in-3) says so plainly instead of a
 * confusing "£0.00 (payable on the day)".
 */
function balanceDueText(float $balance, string $suffix = ''): string {
    if ($balance <= 0.005) return 'Nothing to pay — paid in full ✓';
    return formatPrice($balance) . ($suffix !== '' ? " ({$suffix})" : '');
}

function accountCtaHtml(): string {
    $url = SITE_URL . '/login';
    return <<<HTML
<div style="background:#F9EEF9;border:1px solid #E8D8EE;border-radius:10px;padding:18px 20px;margin:24px 0;">
  <p style="margin:0 0 6px;font-weight:700;color:#7A0050;">Your BraidedbyAGB account is ready ✨</p>
  <p style="margin:0 0 14px;font-size:14px;color:#6B5575;line-height:1.6;">
    Sign in anytime with this email address — no password needed — to view your bookings, track payments and check out faster next time.
  </p>
  <a href="{$url}" style="display:inline-block;background:#CC1A8A;color:#fff;text-decoration:none;font-weight:700;padding:11px 22px;border-radius:8px;font-size:14px;">Sign in to my account</a>
</div>
HTML;
}

function emailWrapper(string $content, string $preheader = ''): string {
    $siteUrl  = SITE_URL;
    $siteName = SITE_NAME;
    $phone    = waNumberDisplay();
    $year     = date('Y');
    $logoUrl  = SITE_URL . '/assets/images/braidedbyagblogo.png';

    // Branding pulled from settings so it stays in sync with the rest of the site
    $tagline      = htmlspecialchars(getSetting('site_tagline', 'African Hair Braiding Specialist'), ENT_QUOTES, 'UTF-8');
    $addressTown  = htmlspecialchars(getSetting('site_address', 'Farnborough, Hampshire, UK'), ENT_QUOTES, 'UTF-8');
    $instaUrl     = trim(getSetting('instagram_url', ''));
    $instaHandle  = htmlspecialchars(getSetting('instagram_handle', '@BraidedbyAGB'), ENT_QUOTES, 'UTF-8');
    $waNumber     = waNumberIntl();

    // Hidden preheader — the preview line shown by inbox clients before opening.
    // If none is supplied, derive a contextual one from the email's own opening
    // copy (first ~120 chars of the body text) so every email gets a meaningful
    // preview line without each function having to specify it.
    if ($preheader === '') {
        $plain = trim(preg_replace('/\s+/', ' ', strip_tags($content)));
        $preheader = function_exists('mb_substr') ? mb_substr($plain, 0, 120) : substr($plain, 0, 120);
    }
    $preheaderHtml = $preheader !== ''
        ? '<div style="display:none;max-height:0;overflow:hidden;opacity:0;mso-hide:all;">'
          . htmlspecialchars($preheader, ENT_QUOTES, 'UTF-8')
          . str_repeat('&#8199;&#65279;', 30) . '</div>'
        : '';

    // Social row (Instagram) — only shown when a URL is configured
    $socialHtml = $instaUrl !== ''
        ? '<p style="margin:10px 0 4px;"><a href="' . htmlspecialchars($instaUrl, ENT_QUOTES, 'UTF-8')
          . '" style="color:#ffffff;text-decoration:none;">📷 Follow us on Instagram ' . $instaHandle . '</a></p>'
        : '';

    return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>{$siteName}</title>
<style>
  body { margin:0; padding:0; background:#F9EEF9; font-family:'Lato',Arial,sans-serif; color:#1A0014; }
  .wrapper { max-width:600px; margin:0 auto; background:#ffffff; }
  .header  { background:linear-gradient(135deg,#4B0082,#800080); padding:30px 40px 26px; text-align:center; }
  .logo-badge { display:inline-block; background:#ffffff; border-radius:16px; padding:12px 20px; }
  .logo-badge img { display:block; width:160px; max-width:62vw; height:auto; border:0; }
  .header p  { color:#D4AF37; font-size:12px; letter-spacing:2px; text-transform:uppercase; margin:16px 0 0; }
  .body    { padding:40px; }
  .body h2 { color:#4B0082; font-size:22px; font-weight:700; margin:0 0 16px; }
  .body p  { font-size:16px; line-height:1.7; color:#1A0014; margin:0 0 14px; }
  .detail-box { background:#F9EEF9; border-left:4px solid #800080; padding:20px 24px; margin:24px 0; border-radius:4px; }
  .detail-box table { width:100%; border-collapse:collapse; }
  .detail-box td { padding:6px 0; font-size:15px; }
  .detail-box td:first-child { font-weight:700; color:#4B0082; width:160px; }
  .cta-btn { display:inline-block; background:#800080; color:#ffffff !important; font-weight:700; font-size:14px; letter-spacing:1px; text-transform:uppercase; padding:14px 32px; text-decoration:none; margin:8px 0; border-radius:6px; }
  .cta-btn:hover { background:#660066; }
  .policy-box { background:#FFF3E0; border:1px solid #F5C584; padding:16px 20px; border-radius:4px; font-size:14px; color:#7A4500; margin:20px 0; }
  .gold-text { color:#D4AF37; font-weight:700; }
  .footer  { background:#4B0082; padding:28px 40px; text-align:center; }
  .footer p { color:#D4AF37; font-size:13px; margin:4px 0; }
  .footer a { color:#ffffff; text-decoration:none; }
  .divider { height:1px; background:#E8D8EE; margin:24px 0; }
</style>
</head>
<body>
{$preheaderHtml}
<div class="wrapper">
  <div class="header" style="background:linear-gradient(135deg,#4B0082,#800080);padding:30px 40px 26px;text-align:center;">
    <span class="logo-badge" style="display:inline-block;background:#ffffff;border-radius:16px;padding:12px 20px;">
      <img src="{$logoUrl}" alt="{$siteName} — Beauty Salon" width="160"
           style="display:block;width:160px;max-width:62vw;height:auto;border:0;outline:none;text-decoration:none;">
    </span>
    <p style="color:#D4AF37;font-size:12px;letter-spacing:2px;text-transform:uppercase;margin:16px 0 0;">{$tagline}</p>
  </div>
  <div class="body">
    {$content}
  </div>
  <div class="footer">
    <p><strong style="color:#ffffff;letter-spacing:1px;">BOOK YOUR APPOINTMENT</strong></p>
    <p><a href="https://wa.me/{$waNumber}">💬 WhatsApp {$phone}</a></p>
    {$socialHtml}
    <p>{$addressTown}</p>
    <p style="margin-top:12px;font-size:11px;color:#C9A8E0;">
      © {$year} {$siteName}. All rights reserved.<br>
      <a href="{$siteUrl}/policies" style="color:#C9A8E0;">Policies</a> &nbsp;·&nbsp;
      <a href="{$siteUrl}/contact" style="color:#C9A8E0;">Contact</a> &nbsp;·&nbsp;
      <a href="{$siteUrl}/booking" style="color:#C9A8E0;">Book Online</a>
    </p>
  </div>
</div>
</body>
</html>
HTML;
}

// ── 1. Booking Request Received ───────────────────────────
function emailBookingReceived(array $booking, array $customer, array $service): bool {
    try {
        $mail = createMailer();
        $mail->addAddress($customer['email'], $customer['name']);
        $mail->Subject = 'Booking Request Received — BraidedbyAGB';
        $ref  = sanitize($booking['booking_ref']);
        $name = sanitize($customer['name']);
        $svc  = sanitize($service['name']);
        $date = formatDate($booking['booked_date']);
        $time = formatTime($booking['booked_time']);
        $d2      = day2Row($booking);
        $content = <<<HTML
<h2>We've received your booking request! 💜</h2>
<p>Hi {$name}, thank you for choosing BraidedbyAGB. Your booking request is now being reviewed and we'll confirm it shortly.</p>
<div class="detail-box">
  <table>
    <tr><td>Reference:</td><td><strong>{$ref}</strong></td></tr>
    <tr><td>Service:</td><td>{$svc}</td></tr>
    <tr><td>Date:</td><td>{$date}</td></tr>
    <tr><td>Time:</td><td>{$time}</td></tr>{$d2}
  </table>
</div>
<div class="policy-box">
  ⏰ <strong>Late Arrival Reminder:</strong> Please arrive on time. <strong>20+ mins late: £20 fee.</strong> 30+ mins late: may be cancelled or rescheduled (deposit paid again). If you're running late, please WhatsApp us immediately on {{WA_DISPLAY}}.
</div>
<p>We'll send you a confirmation email as soon as your booking is approved. If you have any questions, please don't hesitate to reach out.</p>
<p style="text-align:center;margin-top:28px;">
  <a href="{{WA_URL}}" class="cta-btn">WhatsApp Us</a>
</p>
HTML;
        $mail->Body = emailWrapper($content . accountCtaHtml());
        return $mail->send();
    } catch (Exception $e) {
        error_log('Email error (bookingReceived): ' . $e->getMessage());
        return false;
    }
}

// ── 2. Booking Approved ───────────────────────────────────
function emailBookingApproved(array $booking, array $customer, array $service, array $addons = []): bool {
    try {
        $mail = createMailer();
        $mail->addAddress($customer['email'], $customer['name']);
        $mail->Subject = 'Appointment Confirmed ✓ — BraidedbyAGB';
        $ref     = sanitize($booking['booking_ref']);
        $name    = sanitize($customer['name']);
        $svc     = sanitize($service['name']);
        $date    = formatDate($booking['booked_date']);
        $time    = formatTime($booking['booked_time']);
        $d2      = day2Row($booking);
        $deposit = formatPrice((float)$booking['deposit_amount']);
        $balance = formatPrice((float)$booking['remaining_balance']);
        $balanceTxt = balanceDueText((float)$booking['remaining_balance'], 'payable on the day');
        $total   = formatPrice((float)$booking['total_price']);
        $addonHtml = '';
        foreach ($addons as $a) {
            $addonHtml .= '<tr><td>Add-on:</td><td>' . sanitize($a['name']) . ' (+' . formatPrice((float)$a['price_charged']) . ')</td></tr>';
        }
        $locationBlock = appointmentLocationBlock();
        $content = <<<HTML
<h2>Your appointment is confirmed! ✨</h2>
<p>Hi {$name}, we're so excited to see you! Here are your confirmed appointment details:</p>
<div class="detail-box">
  <table>
    <tr><td>Reference:</td><td><strong>{$ref}</strong></td></tr>
    <tr><td>Service:</td><td>{$svc}</td></tr>
    {$addonHtml}
    <tr><td>Date:</td><td><strong>{$date}</strong></td></tr>
    <tr><td>Time:</td><td><strong>{$time}</strong></td></tr>{$d2}
    <tr><td>Total Price:</td><td>{$total}</td></tr>
    <tr><td>Deposit Paid:</td><td class="gold-text">{$deposit} ✓</td></tr>
    <tr><td>Balance Due:</td><td>{$balanceTxt}</td></tr>
  </table>
</div>
{$locationBlock}
<div class="policy-box">
  ⏰ <strong>Late Arrival Policy:</strong> Please arrive on time. <strong>20+ mins late: £20 fee.</strong> 30+ mins late: may be cancelled or rescheduled (deposit paid again). Running late? WhatsApp us straight away on {{WA_DISPLAY}}.<br><br>
  ❌ <strong>Cancellation Policy:</strong> Deposits are never refunded. With <strong>48+ hours' notice</strong> your deposit can move to a new appointment within 30 days; within 48 hours it is lost.
</div>
<p>We'll send you a reminder the day before and on the morning of your appointment. See you soon! 💕</p>
HTML;
        $mail->Body = emailWrapper($content);
        return $mail->send();
    } catch (Exception $e) {
        error_log('Email error (bookingApproved): ' . $e->getMessage());
        return false;
    }
}

// ── 3. Booking Rejected ───────────────────────────────────
function emailBookingRejected(array $booking, array $customer, array $service, string $reason = ''): bool {
    try {
        $mail = createMailer();
        $mail->addAddress($customer['email'], $customer['name']);
        $mail->Subject = 'Regarding Your Booking Request — BraidedbyAGB';
        $name   = sanitize($customer['name']);
        $svc    = sanitize($service['name']);
        $date   = formatDate($booking['booked_date']);
        $reason = $reason ? '<p><em>Reason: ' . sanitize($reason) . '</em></p>' : '';
        $siteUrl= SITE_URL;
        $content = <<<HTML
<h2>Booking Update</h2>
<p>Hi {$name}, unfortunately we're unable to confirm your booking for <strong>{$svc}</strong> on <strong>{$date}</strong> at this time.</p>
{$reason}
<p>We're sorry for any inconvenience. We'd love to find a time that works — please reach out to us directly and we'll do our best to accommodate you.</p>
<p style="text-align:center;margin-top:28px;">
  <a href="{$siteUrl}/booking" class="cta-btn">Book Again</a>
  &nbsp;&nbsp;
  <a href="{{WA_URL}}" class="cta-btn" style="background:#25D366;">WhatsApp Us</a>
</p>
HTML;
        $mail->Body = emailWrapper($content);
        return $mail->send();
    } catch (Exception $e) {
        error_log('Email error (bookingRejected): ' . $e->getMessage());
        return false;
    }
}

// ── 4. Booking Rescheduled ────────────────────────────────
function emailBookingRescheduled(array $booking, array $customer, array $service): bool {
    try {
        $mail = createMailer();
        $mail->addAddress($customer['email'], $customer['name']);
        $mail->Subject = 'Your Appointment Has Been Rescheduled — BraidedbyAGB';
        $name = sanitize($customer['name']);
        $svc  = sanitize($service['name']);
        $date = formatDate($booking['booked_date']);
        $time = formatTime($booking['booked_time']);
        $d2      = day2Row($booking);
        $ref  = sanitize($booking['booking_ref']);
        $content = <<<HTML
<h2>Your appointment has been rescheduled 📅</h2>
<p>Hi {$name}, your appointment has been updated. Here are your new details:</p>
<div class="detail-box">
  <table>
    <tr><td>Reference:</td><td>{$ref}</td></tr>
    <tr><td>Service:</td><td>{$svc}</td></tr>
    <tr><td>New Date:</td><td><strong>{$date}</strong></td></tr>
    <tr><td>New Time:</td><td><strong>{$time}</strong></td></tr>{$d2}
  </table>
</div>
<div class="policy-box">
  ⏰ Please remember to arrive on time. <strong>20+ mins late: £20 fee.</strong> 30+ mins late: may be cancelled or rescheduled (deposit paid again). If you have any concerns about the new date, please WhatsApp us on {{WA_DISPLAY}}.
</div>
HTML;
        $mail->Body = emailWrapper($content);
        return $mail->send();
    } catch (Exception $e) {
        error_log('Email error (rescheduled): ' . $e->getMessage());
        return false;
    }
}

// ── 5. 24-Hour Reminder ───────────────────────────────────
function emailReminder24hr(array $booking, array $customer, array $service): bool {
    try {
        $mail = createMailer();
        $mail->addAddress($customer['email'], $customer['name']);
        $mail->Subject = 'Reminder: Your Appointment is Tomorrow — BraidedbyAGB';
        $name    = sanitize($customer['name']);
        $svc     = sanitize($service['name']);
        $date    = formatDate($booking['booked_date']);
        $time    = formatTime($booking['booked_time']);
        $d2      = day2Row($booking);
        $balance = formatPrice((float)$booking['remaining_balance']);
        $balanceTxt = balanceDueText((float)$booking['remaining_balance'], 'cash or bank transfer on the day');
        // Day 2 of a two-day appointment (scheduler passes the day-2 date/time + this flag).
        $dayNote = !empty($booking['_is_day2'])
            ? '<p><strong>This is day 2 of your two-day appointment</strong>, same start time as day 1.</p>' : '';
        $content = <<<HTML
<h2>See you tomorrow! 💕</h2>
<p>Hi {$name}, just a friendly reminder that your appointment is <strong>tomorrow</strong>.</p>{$dayNote}
<div class="detail-box">
  <table>
    <tr><td>Service:</td><td><strong>{$svc}</strong></td></tr>
    <tr><td>Date:</td><td><strong>{$date}</strong></td></tr>
    <tr><td>Time:</td><td><strong>{$time}</strong></td></tr>{$d2}
    <tr><td>Balance Due:</td><td>{$balanceTxt}</td></tr>
  </table>
</div>
<div class="policy-box">
  ⏰ <strong>Late Arrival Reminder:</strong> Please arrive on time. <strong>20+ mins late: £20 fee.</strong> 30+ mins late: may be cancelled or rescheduled (deposit paid again). If you're running late, please WhatsApp us straight away on <a href="{{WA_URL}}">{{WA_DISPLAY}}</a>.<br><br>
  ❌ <strong>Cancellation:</strong> Deposits are never refunded. With <strong>48+ hours' notice</strong> your deposit can move to a new appointment within 30 days; within 48 hours it is lost.
</div>
<p>We can't wait to create your perfect look! 🌟</p>
HTML;
        $mail->Body = emailWrapper($content);
        return $mail->send();
    } catch (Exception $e) {
        error_log('Email error (24hr reminder): ' . $e->getMessage());
        return false;
    }
}

// ── Rebook reminder ("time for a refresh") ────────────────
// Sent by the cron some weeks after a completed appointment (per-service
// interval). Only to clients who allow emails (customers.email_optin).
function emailRebookReminder(array $customer, string $serviceName, string $lastDate, string $bookUrl): bool {
    try {
        $mail = createMailer();
        $mail->addAddress($customer['email'], $customer['name']);
        $first   = sanitize(trim(explode(' ', (string)$customer['name'])[0]) ?: 'there');
        $mail->Subject = "Time for a refresh, {$first}? — BraidedbyAGB";
        $svc     = sanitize($serviceName);
        $when    = formatDate($lastDate);
        $url     = htmlspecialchars($bookUrl, ENT_QUOTES, 'UTF-8');
        $profile = htmlspecialchars(SITE_URL . '/account/profile', ENT_QUOTES, 'UTF-8');
        $content = <<<HTML
<h2>Ready for your next appointment? 💕</h2>
<p>Hi {$first}, it's been a little while since your <strong>{$svc}</strong> on {$when}. Book your next one in one tap — we've saved your choices.</p>
<p style="text-align:center;margin:28px 0">
  <a href="{$url}" class="cta-btn" style="background:#7A0050;color:#fff;padding:14px 28px;border-radius:8px;text-decoration:none;font-weight:700">Book again</a>
</p>
<p>Prefer to chat first? WhatsApp us on <a href="{{WA_URL}}">{{WA_DISPLAY}}</a>.</p>
<p style="font-size:12px;color:#8A7595">Don't want these reminders? <a href="{$profile}">Turn off emails in your account</a>.</p>
HTML;
        $mail->Body = emailWrapper($content);
        return $mail->send();
    } catch (Exception $e) {
        error_log('Email error (rebook reminder): ' . $e->getMessage());
        return false;
    }
}

// ── Thank-you message (cron job 11) ───────────────────────
// Sent a couple of hours after a completed appointment: thanks, WhatsApp, and
// "Please follow our social media pages". (Aftercare tips removed by the owner, 9 Dec 2026.)
// Replaced the old 48-hour aftercare email (same setting keys + sent marker).
function emailAftercare(array $customer, string $serviceName, int $customerId = 0, string $category = '', ?string $serviceAftercare = null): bool {
    try {
        $mail = createMailer();
        $mail->addAddress($customer['email'], $customer['name']);
        $first = sanitize(trim(explode(' ', (string)$customer['name'])[0]) ?: 'there');
        $svc   = sanitize($serviceName);
        $mail->Subject = "Thank you for coming in, {$first} 💜";
        $social = '';
        foreach (socialLinks() as $l) {
            $social .= '<a href="' . htmlspecialchars($l['url'], ENT_QUOTES, 'UTF-8') . '" class="cta-btn" style="background:' . $l['colour']
                     . ';padding:9px 14px;font-size:11px;margin:3px">' . $l['icon'] . ' ' . $l['label'] . '</a>';
        }
        $socialBlock = $social === '' ? '' : <<<HTML
<div style="background:#F9EEF9;border-radius:10px;padding:16px 18px;margin:20px 0 14px;text-align:center">
  <p style="margin:0 0 4px;font-weight:700;color:#4B0082;font-size:15px">Please follow our social media pages 💕</p>
  <p style="margin:0 0 12px;font-size:13px;color:#6B5575">New styles, client transformations and open dates, first.</p>
  {$social}
</div>
HTML;
        $content = <<<HTML
<h2>Thank you for coming in, {$first}! 💜</h2>
<p>It was a joy doing your <strong>{$svc}</strong>. Thank you for trusting BraidedbyAGB with your hair.</p>
<p style="text-align:center;margin:22px 0 6px"><a href="{{WA_URL}}" class="cta-btn" style="background:#25D366">💬 WhatsApp me</a></p>
{$socialBlock}
<p style="font-size:13px;color:#6B5575;text-align:center">Love, AGB 💕</p>
HTML;
        $mail->Body = emailWrapper($content);
        return $mail->send();
    } catch (Exception $e) {
        error_log('Email error (thank-you): ' . $e->getMessage());
        return false;
    }
}

// ── Win-back "we miss you" (cron job 12) ──────────────────
function emailWinBack(array $customer, string $lastVisit, int $customerId): bool {
    try {
        $mail = createMailer();
        $mail->addAddress($customer['email'], $customer['name']);
        $first   = sanitize(trim(explode(' ', (string)$customer['name'])[0]) ?: 'there');
        $mail->Subject = "We miss you, {$first}! 💕 — BraidedbyAGB";
        $when    = formatDate($lastVisit);
        $book    = htmlspecialchars(rtrim(SITE_URL, '/') . '/booking', ENT_QUOTES, 'UTF-8');
        $profile = htmlspecialchars(unsubscribeUrl(getDB(), $customerId), ENT_QUOTES, 'UTF-8');   // one click, no sign-in
        $content = <<<HTML
<h2>It's been a while! 💕</h2>
<p>Hi {$first}, we haven't seen you since {$when} and we'd love to have you back in the chair. Whether it's your usual style or something new, there are times available now.</p>
<p style="text-align:center;margin:28px 0">
  <a href="{$book}" class="cta-btn" style="background:#7A0050;color:#fff;padding:14px 28px;border-radius:8px;text-decoration:none;font-weight:700">See available times</a>
</p>
<p>Want to chat about a new look first? WhatsApp us on <a href="{{WA_URL}}">{{WA_DISPLAY}}</a>.</p>
<p style="font-size:12px;color:#8A7595">Don't want emails like this? <a href="{$profile}">Unsubscribe</a> in one click.</p>
HTML;
        $mail->Body = emailWrapper($content);
        return $mail->send();
    } catch (Exception $e) {
        error_log('Email error (win-back): ' . $e->getMessage());
        return false;
    }
}

// ── 6. 2-Hour Reminder ────────────────────────────────────
function emailReminder2hr(array $booking, array $customer, array $service): bool {
    try {
        $mail = createMailer();
        $mail->addAddress($customer['email'], $customer['name']);
        $mail->Subject = 'Today\'s the Day! Your Appointment is in 2 Hours — BraidedbyAGB';
        $name = sanitize($customer['name']);
        $svc  = sanitize($service['name']);
        $time = formatTime($booking['booked_time']);
        $d2      = day2Row($booking);
        $content = <<<HTML
<h2>Your appointment is in 2 hours! ✨</h2>
<p>Hi {$name}, this is your final reminder! Your <strong>{$svc}</strong> appointment is at <strong>{$time}</strong> today.</p>
<div class="policy-box">
  ⏰ <strong>Important:</strong> Please arrive on time. <strong>20+ mins late: £20 fee.</strong> 30+ mins late: may be cancelled or rescheduled (deposit paid again). Running late? Please WhatsApp us immediately on <a href="{{WA_URL}}">{{WA_DISPLAY}}</a> so we can do our best to accommodate you.
</div>
<p>See you very soon — get ready to love your new look! 💜</p>
<p style="text-align:center;margin-top:24px;">
  <a href="{{WA_URL}}" class="cta-btn" style="background:#25D366;">I'm on my way!</a>
</p>
HTML;
        $mail->Body = emailWrapper($content);
        return $mail->send();
    } catch (Exception $e) {
        error_log('Email error (2hr reminder): ' . $e->getMessage());
        return false;
    }
}

// ── 7. Post-Appointment Review Request ────────────────────
function emailReviewRequest(array $booking, array $customer, array $service, string $token, bool $isReminder = false): bool {
    try {
        $mail = createMailer();
        $mail->addAddress($customer['email'], $customer['name']);
        $first = sanitize(trim(explode(' ', (string)$customer['name'])[0]) ?: 'there');
        $svc   = sanitize($service['name']);
        $link  = htmlspecialchars(SITE_URL . '/review?token=' . urlencode($token), ENT_QUOTES, 'UTF-8');
        $mail->Subject = $isReminder ? "A quick favour, {$first}? ⭐" : "How are you loving your braids, {$first}? ⭐";
        // No discount for reviews (owner's rule; Google forbids rewarding reviews).
        $google = googleReviewUrl();
        $googleHtml = $google === '' ? '' :
            '<p style="text-align:center;margin:6px 0 4px"><a href="' . htmlspecialchars($google, ENT_QUOTES, 'UTF-8')
            . '" class="cta-btn" style="background:#ffffff;color:#1A0014 !important;border:2px solid #4B0082">Review us on Google</a></p>'
            . '<p style="font-size:13px;color:#6B5575;text-align:center;margin-top:8px">Google reviews take 30 seconds and help people nearby find BraidedbyAGB.</p>';
        $intro = $isReminder
            ? "<p>Hi {$first}, just a gentle reminder: if you have a minute, a short review of your <strong>{$svc}</strong> would mean so much to us.</p>"
            : "<p>Hi {$first}, I hope you're loving your <strong>{$svc}</strong>! A quick review helps other clients find us and means the world to a small business like mine.</p>";
        $content = <<<HTML
<h2>Would you leave us a review? ⭐</h2>
{$intro}
<p style="text-align:center;margin:22px 0 10px"><a href="{$link}" class="cta-btn">⭐ Review on our website</a></p>
{$googleHtml}
<p style="font-size:12px;color:#9B8BA5;margin-top:16px">Your website review link is personal to you and lasts 7 days. Any questions? WhatsApp us on {{WA_DISPLAY}}.</p>
HTML;
        $mail->Body = emailWrapper($content);
        return $mail->send();
    } catch (Exception $e) {
        error_log('Email error (reviewRequest): ' . $e->getMessage());
        return false;
    }
}

// ── 8. Order Confirmation ─────────────────────────────────
function emailOrderConfirmation(array $order, array $customer, array $items): bool {
    try {
        $mail = createMailer();
        $mail->addAddress($customer['email'], $customer['name']);
        $mail->Subject = 'Order Confirmed — BraidedbyAGB';
        $name  = sanitize($customer['name']);
        $ref   = sanitize($order['order_ref']);
        $total = formatPrice((float)$order['total']);
        $delivery = $order['delivery_type'] === 'local_pickup'
            ? 'Local Pickup (Farnborough)'
            : 'UK Standard Delivery';
        $itemsHtml = '';
        foreach ($items as $item) {
            $pName    = sanitize($item['name']);
            $colour   = isset($item['colour']) ? ' — ' . sanitize($item['colour']) : '';
            $qty      = (int)$item['quantity'];
            $price    = formatPrice((float)$item['price_charged']);
            $itemsHtml .= "<tr><td>{$pName}{$colour} × {$qty}</td><td style='text-align:right'>{$price}</td></tr>";
        }
        $content = <<<HTML
<h2>Thank you for your order! 🛍️</h2>
<p>Hi {$name}, your order has been received and is being prepared.</p>
<div class="detail-box">
  <table>
    <tr><td>Order Reference:</td><td><strong>{$ref}</strong></td></tr>
    <tr><td>Delivery:</td><td>{$delivery}</td></tr>
    <tr><td>Total:</td><td><strong>{$total}</strong></td></tr>
  </table>
  <div class="divider"></div>
  <table style="width:100%">
    {$itemsHtml}
  </table>
</div>
<p>We'll send you another email as soon as your order is on its way. If you have any questions, WhatsApp us on {{WA_DISPLAY}}.</p>
HTML;
        $mail->Body = emailWrapper($content);
        return $mail->send();
    } catch (Exception $e) {
        error_log('Email error (orderConfirmation): ' . $e->getMessage());
        return false;
    }
}

// ── 8b. Admin Alert: New Shop Order ───────────────────────
// Mirrors emailAdminNewBooking but for shop orders (previously orders had no
// admin alert). $items may use either order_items keys (name/quantity/price_charged)
// or the checkout cart keys (name/quantity/price) — handled defensively.
function emailAdminNewOrder(array $order, array $customer, array $items): bool {
    try {
        $mail = createMailer();
        $mail->addAddress(SITE_EMAIL, SITE_NAME . ' Admin');
        $mail->Subject = '🛍️ New Shop Order — ' . ($order['order_ref'] ?? '');
        $name   = sanitize($customer['name'] ?? '');
        $email  = sanitize($customer['email'] ?? '');
        $ref    = sanitize($order['order_ref'] ?? '');
        $total  = formatPrice((float)($order['total'] ?? 0));
        $method = ucfirst(str_replace('_', ' ', (string)($order['payment_method'] ?? '')));
        $payStatus = ($order['payment_status'] ?? '') === 'paid' ? 'Paid ✓' : 'Pending';
        $delivery = ($order['delivery_type'] ?? '') === 'local_pickup' ? 'Local Pickup' : 'Delivery';
        $itemsHtml = '';
        foreach ($items as $item) {
            $pName = sanitize($item['name'] ?? ('Product #' . ($item['productId'] ?? $item['product_id'] ?? '')));
            $qty   = (int)($item['quantity'] ?? 1);
            $price = formatPrice((float)($item['price_charged'] ?? $item['price'] ?? 0));
            $itemsHtml .= "<tr><td>{$pName} × {$qty}</td><td style='text-align:right'>{$price}</td></tr>";
        }
        $adminUrl = ADMIN_URL;
        $content = <<<HTML
<h2>New Shop Order Received 🛍️</h2>
<div class="detail-box">
  <table>
    <tr><td>Order Ref:</td><td><strong>{$ref}</strong></td></tr>
    <tr><td>Customer:</td><td>{$name}</td></tr>
    <tr><td>Email:</td><td>{$email}</td></tr>
    <tr><td>Fulfilment:</td><td>{$delivery}</td></tr>
    <tr><td>Payment:</td><td>{$method} — {$payStatus}</td></tr>
    <tr><td>Total:</td><td><strong>{$total}</strong></td></tr>
  </table>
  <div class="divider"></div>
  <table style="width:100%">{$itemsHtml}</table>
</div>
<p style="text-align:center;margin-top:20px;">
  <a href="{$adminUrl}/orders" class="cta-btn">Review in Admin Portal</a>
</p>
HTML;
        $mail->Body = emailWrapper($content);
        return $mail->send();
    } catch (Exception $e) {
        error_log('Email error (adminNewOrder): ' . $e->getMessage());
        return false;
    }
}

// ── 9. Order Dispatched ───────────────────────────────────
function emailOrderDispatched(array $order, array $customer, string $trackingNumber = ''): bool {
    try {
        $mail = createMailer();
        $mail->addAddress($customer['email'], $customer['name']);
        $mail->Subject = 'Your Order is on its Way! 📦 — BraidedbyAGB';
        $name = sanitize($customer['name']);
        $ref  = sanitize($order['order_ref']);

        // Build tracking block if a tracking number was provided.
        // Falls back to order.tracking_number column if the parameter is blank.
        $tracking = trim($trackingNumber);
        if ($tracking === '' && !empty($order['tracking_number'])) {
            $tracking = trim((string)$order['tracking_number']);
        }
        $trackingBlock = '';
        if ($tracking !== '') {
            $safeTrack = sanitize($tracking);
            $trackingBlock = <<<HTML
<div class="detail-box">
  <table>
    <tr><td>Order Reference:</td><td><strong>{$ref}</strong></td></tr>
    <tr><td>Tracking Number:</td><td><strong style="font-family:monospace">{$safeTrack}</strong></td></tr>
  </table>
  <p style="margin:12px 0 0;font-size:13px;color:#6B5575;">Use the tracking number above with your delivery provider to follow your order's progress.</p>
</div>
HTML;
        }

        $content = <<<HTML
<h2>Your order is on its way! 📦</h2>
<p>Hi {$name}, great news — your BraidedbyAGB order <strong>{$ref}</strong> has been dispatched!</p>
{$trackingBlock}
<p>Please allow 2–5 working days for UK standard delivery. If you have any questions, WhatsApp us on {{WA_DISPLAY}}.</p>
<p>Enjoy your hair products, and don't forget to tag us in your finished looks on Instagram — <strong>@BraidedbyAGB</strong> 💜</p>
HTML;
        $mail->Body = emailWrapper($content);
        return $mail->send();
    } catch (Exception $e) {
        error_log('Email error (orderDispatched): ' . $e->getMessage());
        return false;
    }
}

// ── 10. Admin New Booking Alert ───────────────────────────
// (kept in position 10 — new admin notification functions added below at 11–13)
function emailAdminNewBooking(array $booking, array $customer, array $service): bool {
    try {
        $mail = createMailer();
        $mail->addAddress(SITE_EMAIL, SITE_NAME . ' Admin');
        $mail->Subject = '🔔 New Booking Request — ' . $booking['booking_ref'];
        $name   = sanitize($customer['name']);
        $email  = sanitize($customer['email']);
        $phone  = sanitize($customer['phone'] ?? 'Not provided');
        $svc    = sanitize($service['name']);
        $date   = formatDate($booking['booked_date']);
        $time   = formatTime($booking['booked_time']);
        $d2      = day2Row($booking);
        $method = ucfirst(str_replace('_', ' ', $booking['payment_method']));
        $deposit= formatPrice((float)$booking['deposit_amount']);
        $adminUrl = ADMIN_URL;
        $targetLine = monthlyTargetEmailLine(substr((string)($booking['booked_date'] ?? ''), 0, 7) ?: null);
        $content = <<<HTML
<h2>New Booking Request Received</h2>
<div class="detail-box">
  <table>
    <tr><td>Client:</td><td>{$name}</td></tr>
    <tr><td>Email:</td><td>{$email}</td></tr>
    <tr><td>Phone:</td><td>{$phone}</td></tr>
    <tr><td>Service:</td><td><strong>{$svc}</strong></td></tr>
    <tr><td>Date:</td><td><strong>{$date}</strong></td></tr>
    <tr><td>Time:</td><td><strong>{$time}</strong></td></tr>{$d2}
    <tr><td>Payment:</td><td>{$method}</td></tr>
    <tr><td>Deposit:</td><td>{$deposit}</td></tr>
  </table>
</div>
{$targetLine}
<p style="text-align:center;margin-top:20px;">
  <a href="{$adminUrl}/bookings" class="cta-btn">Review in Admin Portal</a>
</p>
HTML;
        $mail->Body = emailWrapper($content);
        return $mail->send();
    } catch (Exception $e) {
        error_log('Email error (adminNewBooking): ' . $e->getMessage());
        return false;
    }
}

// ── 11. Admin Morning Daily Brief ────────────────────────
// Sent at 7:30 AM — lists ALL confirmed bookings for today.
// $bookings = array of booking rows (with c_name, c_phone, s_name columns)
function emailAdminDailyBrief(PDO $db, string $date): bool {
    // "Your day" — the owner's 7:30 morning email (approved mockup
    // docs/mockups/2026-12-your-day-email.png). Five sections, each built from
    // its own query inside its own try/catch: if one part fails, the rest of
    // the email still goes out. Empty sections are left out.
    try {
        $adminUrl  = ADMIN_URL;
        $e         = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        $money     = fn($n) => '£' . (floor((float)$n) == (float)$n ? number_format((float)$n, 0) : number_format((float)$n, 2));
        $dayStart  = $date . ' 00:00:00';
        $sinceTs   = date('Y-m-d H:i:s', strtotime($date . ' 07:30:00 -1 day'));
        $h3 = fn($t) => "<div style='font-family:Montserrat,Arial,sans-serif;font-size:15px;font-weight:700;color:#ffffff;background:#800080;margin:22px 0 0;padding:9px 12px;border-radius:6px 6px 0 0'>{$t}</div>";
        $boxOpen  = "<div style='border:1px solid #E8D8EE;border-top:none;border-radius:0 0 6px 6px;padding:2px 12px 6px'>";
        $line = fn($l, $r, $rStyle = 'color:#4B0082') => "<table role='presentation' style='width:100%;border-collapse:collapse;border-bottom:1px solid #f0e6f4'><tr><td style='padding:9px 0;font-size:14px'>{$l}</td><td style='padding:9px 0;font-size:14px;text-align:right;font-weight:700;white-space:nowrap;{$rStyle}'>{$r}</td></tr></table>";

        // ── 1. Today's appointments ────────────────────────────
        $bookings = [];
        try {
            $st = $db->prepare("
                SELECT b.id, IF(b.day2_date <=> ?, b.day2_time, b.booked_time) AS booked_time,
                       b.deposit_paid, b.payment_method, b.total_price, b.remaining_balance,
                       c.name AS c_name, c.phone AS c_phone,
                       CONCAT(s.name, IF(b.day2_date <=> ?, ' · day 2 of 2', IF(b.day2_date IS NOT NULL, ' · day 1 of 2', ''))) AS s_name,
                       sv.variant_name
                FROM bookings b
                JOIN customers c ON c.id = b.customer_id
                JOIN services  s ON s.id = b.service_id
                LEFT JOIN service_variants sv ON sv.id = b.variant_id
                WHERE (b.booked_date = ? OR b.day2_date = ?) AND b.status = 'confirmed'
                ORDER BY booked_time ASC");
            $st->execute([$date, $date, $date, $date]);
            $bookings = $st->fetchAll();
        } catch (Throwable $x) { error_log('Your day (appointments): ' . $x->getMessage()); }

        $count = count($bookings);
        $toCollect = 0.0;
        $apptRows = '';
        foreach ($bookings as $b) {
            // Balance still to take on the day: the remaining balance once the
            // deposit is in, otherwise the full price.
            $bal = $b['deposit_paid'] ? (float)$b['remaining_balance'] : (float)$b['total_price'];
            $toCollect += $bal;
            $raw = preg_replace('/\D/', '', (string)($b['c_phone'] ?? ''));
            if (strlen($raw) === 11 && str_starts_with($raw, '0')) $raw = '44' . substr($raw, 1);
            $pill = $b['deposit_paid']
                ? "<span style='background:#d1fae5;color:#065f46;padding:2px 7px;border-radius:10px;font-size:11px;font-weight:700;white-space:nowrap'>DEPOSIT PAID</span>"
                : ($b['payment_method'] === 'bank_transfer'
                    ? "<span style='background:#fef3c7;color:#92400e;padding:2px 7px;border-radius:10px;font-size:11px;font-weight:700;white-space:nowrap'>BANK TRANSFER DUE</span>"
                    : "<span style='background:#fef3c7;color:#92400e;padding:2px 7px;border-radius:10px;font-size:11px;font-weight:700;white-space:nowrap'>NO DEPOSIT YET</span>");
            $svc = $e($b['s_name']) . ($b['variant_name'] ? ' · ' . $e($b['variant_name']) : '');
            $balHtml = $bal > 0 ? "<div style='margin-top:3px;font-size:13px;color:#7A4500;font-weight:700'>Balance to collect: " . $money($bal) . "</div>" : "<div style='margin-top:3px;font-size:13px;color:#065f46;font-weight:700'>Fully paid</div>";
            $wa = $raw ? "<a href='https://wa.me/{$raw}' style='background:#25D366;color:#fff;padding:4px 10px;border-radius:4px;text-decoration:none;font-size:12px;font-weight:700'>💬 WhatsApp</a> " : '';
            $apptRows .= "
            <table role='presentation' style='width:100%;border-collapse:collapse;border-bottom:1px solid #f0e6f4'><tr>
              <td style='padding:10px 8px 10px 0;width:68px;white-space:nowrap;vertical-align:top;font-weight:800;color:#4B0082;font-size:14px'>" . $e(formatTime($b['booked_time'])) . "</td>
              <td style='padding:10px 0;vertical-align:top;font-size:14px'><strong>" . $e($b['c_name']) . "</strong><br><span style='color:#6B5575;font-size:13px'>{$svc}</span>{$balHtml}
                <div style='margin-top:6px'>{$wa}<a href='{$adminUrl}/bookings/{$b['id']}' style='background:#800080;color:#fff;padding:4px 10px;border-radius:4px;text-decoration:none;font-size:12px;font-weight:700'>View</a></div></td>
              <td style='padding:10px 0;vertical-align:top;text-align:right'>{$pill}</td>
            </tr></table>";
        }

        // ── 2. Needs you today ─────────────────────────────────
        $todo = []; // [count, label, link, sub]
        $q = function (string $sql, array $p = []) use ($db) {
            try { $s = $db->prepare($sql); $s->execute($p); return $s; }
            catch (Throwable $x) { error_log('Your day query: ' . $x->getMessage()); return null; }
        };
        if ($s = $q("SELECT name, style_desc, created_at FROM custom_requests WHERE status IN ('new','viewed') ORDER BY created_at ASC")) {
            $reqs = $s->fetchAll();
            if ($reqs) {
                $o = $reqs[0];
                $days = max(0, (int)floor((strtotime($date) - strtotime(substr($o['created_at'], 0, 10))) / 86400));
                $ago = $days === 0 ? 'sent today' : ($days === 1 ? 'sent yesterday' : "sent {$days} days ago");
                $desc = mb_strimwidth(trim((string)$o['style_desc']), 0, 40, '…');
                $todo[] = [count($reqs), count($reqs) === 1 ? 'Custom request waiting for a quote' : 'Custom requests waiting for a quote',
                           "{$adminUrl}/custom-requests", (count($reqs) > 1 ? 'Oldest: ' : '') . $e($o['name']) . ' · ' . $e($desc) . ' · ' . $ago];
            }
        }
        if ($s = $q("SELECT id, (SELECT name FROM customers WHERE id = b.customer_id) AS c_name, booked_date FROM bookings b
                     WHERE ext_requested = 1 AND ext_price IS NULL AND status IN ('pending','confirmed') AND booked_date >= ? ORDER BY booked_date ASC", [$date])) {
            $ex = $s->fetchAll();
            if ($ex) {
                $o = $ex[0];
                $todo[] = [count($ex), count($ex) === 1 ? 'Extensions request to price' : 'Extensions requests to price',
                           "{$adminUrl}/bookings/{$o['id']}", (count($ex) > 1 ? 'Soonest: ' : '') . $e((string)$o['c_name']) . ' · appointment ' . date('D j M', strtotime($o['booked_date']))];
            }
        }
        if ($s = $q("SELECT COUNT(*) FROM reviews WHERE status = 'pending'")) {
            $n = (int)$s->fetchColumn();
            if ($n) $todo[] = [$n, $n === 1 ? 'Review waiting for approval' : 'Reviews waiting for approval', "{$adminUrl}/reviews", ''];
        }
        if ($s = $q("SELECT COUNT(*) FROM bookings WHERE payment_method = 'bank_transfer' AND deposit_paid = 0 AND status = 'pending'")) {
            $n = (int)$s->fetchColumn();
            if ($n) $todo[] = [$n, $n === 1 ? 'Bank transfer not yet received' : 'Bank transfers not yet received', "{$adminUrl}/bookings", ''];
        }
        if ($s = $q("SELECT COUNT(*) FROM orders WHERE status IN ('pending','processing') AND payment_status = 'paid'")) {
            $n = (int)$s->fetchColumn();
            if ($n) $todo[] = [$n, $n === 1 ? 'Shop order to post or get ready' : 'Shop orders to post or get ready', "{$adminUrl}/orders", ''];
        }
        $needsYou = array_sum(array_column($todo, 0));
        $todoRows = '';
        foreach ($todo as [$n, $label, $link, $sub]) {
            $todoRows .= "<table role='presentation' style='width:100%;border-collapse:collapse;border-bottom:1px solid #f0e6f4'><tr>
              <td style='padding:9px 0;font-size:14px'><span style='display:inline-block;background:#800080;color:#fff;font-weight:800;border-radius:12px;min-width:22px;text-align:center;padding:1px 6px;font-size:12px;margin-right:6px'>{$n}</span>{$label}"
              . ($sub ? "<div style='color:#6B5575;font-size:12px;padding:3px 0 0 34px'>{$sub}</div>" : '') . "</td>
              <td style='padding:9px 0;text-align:right;white-space:nowrap;vertical-align:top'><a href='{$link}' style='color:#800080;font-weight:700;font-size:13px;text-decoration:none'>Open ›</a></td></tr></table>";
        }

        // ── 3. Since yesterday morning ─────────────────────────
        $since = [];
        if ($s = $q("SELECT COUNT(*) FROM bookings WHERE created_at >= ? AND created_at < ? AND status NOT IN ('rejected')", [$sinceTs, $date . ' 07:30:00'])) {
            $since[] = ['New bookings', (string)(int)$s->fetchColumn()];
        }
        if ($s = $q("SELECT COALESCE(SUM(amount),0) FROM payments WHERE booking_id IS NOT NULL AND type = 'deposit' AND status = 'succeeded'
                     AND COALESCE(confirmed_at, created_at) >= ? AND COALESCE(confirmed_at, created_at) < ?", [$sinceTs, $date . ' 07:30:00'])) {
            $since[] = ['Deposits paid', $money($s->fetchColumn())];
        }
        if ($s = $q("SELECT COUNT(*), COALESCE(SUM(total),0) FROM orders WHERE created_at >= ? AND created_at < ? AND payment_status = 'paid'", [$sinceTs, $date . ' 07:30:00'])) {
            [$n, $sum] = $s->fetch(PDO::FETCH_NUM);
            $since[] = ['Shop orders', (int)$n ? (int)$n . ' · ' . $money($sum) : '0'];
        }
        if ($s = $q("SELECT COUNT(*) FROM bookings WHERE status IN ('cancelled','late_cancelled') AND updated_at >= ? AND updated_at < ?", [$sinceTs, $date . ' 07:30:00'])) {
            $since[] = ['Cancellations', (string)(int)$s->fetchColumn()];
        }
        $sinceRows = '';
        $anySince = false;
        foreach ($since as [$l, $r]) { $sinceRows .= $line($l, $r); if (!in_array($r, ['0', '£0'], true)) $anySince = true; }
        if (!$anySince) $sinceRows = ''; // nothing happened: leave the section out

        // ── 4. Week ahead (today + 6 days) ─────────────────────
        $week = [];
        for ($i = 0; $i < 7; $i++) $week[date('Y-m-d', strtotime("$date +$i day"))] = 0;
        $weekEnd = date('Y-m-d', strtotime("$date +6 day"));
        if ($s = $q("SELECT d, COUNT(*) FROM (
                        SELECT booked_date AS d FROM bookings WHERE status = 'confirmed' AND booked_date BETWEEN ? AND ?
                        UNION ALL
                        SELECT day2_date AS d FROM bookings WHERE status = 'confirmed' AND day2_date BETWEEN ? AND ?
                     ) x GROUP BY d", [$date, $weekEnd, $date, $weekEnd])) {
            foreach ($s->fetchAll(PDO::FETCH_NUM) as [$d, $n]) if (isset($week[$d])) $week[$d] = (int)$n;
        }
        $max = max(1, max($week));
        $rowL = $rowB = $rowN = ''; $free = [];
        foreach ($week as $d => $n) {
            $lbl = date('D', strtotime($d));
            if ($n === 0) $free[] = $lbl;
            $h = $n ? max(6, (int)round(46 * $n / $max)) : 3;
            $bg = $n ? '#800080' : '#eadcf0';
            $rowL .= "<td style='text-align:center;font-size:11px;color:#6b5c78;font-weight:700;padding:0 2px 4px'>{$lbl}</td>";
            $rowB .= "<td style='height:46px;vertical-align:bottom;padding:0 4px'><div style='height:{$h}px;line-height:{$h}px;font-size:1px;background:{$bg};border-radius:4px 4px 0 0'>&nbsp;</div></td>";
            $rowN .= "<td style='text-align:center;font-size:14px;font-weight:800;color:#4B0082;padding-top:3px'>{$n}</td>";
        }
        $cells = "<tr>{$rowL}</tr><tr>{$rowB}</tr><tr>{$rowN}</tr>";
        $freeLine = $free
            ? "<div style='font-size:13px;color:#065f46;font-weight:700;padding:6px 0 8px'>Free days: " . implode(', ', $free) . ". A good time to post on Instagram.</div>"
            : "<div style='font-size:13px;color:#065f46;font-weight:700;padding:6px 0 8px'>Every day this week has bookings. 🎉</div>";

        // ── 5. Low stock ───────────────────────────────────────
        $lowRows = '';
        if (shopEnabled() && $s = $q("SELECT p.name, pv.colour, pv.size, pv.stock_qty FROM product_variants pv JOIN products p ON p.id = pv.product_id
                     WHERE pv.stock_qty <= pv.low_stock_alert AND p.is_active = 1 ORDER BY pv.stock_qty ASC, p.name LIMIT 12")) {
            foreach ($s->fetchAll() as $r) {
                $v = trim(($r['colour'] ?? '') . ' ' . ($r['size'] ?? ''));
                $lowRows .= $line($e($r['name']) . ($v !== '' ? ' · ' . $e($v) : ''), (int)$r['stock_qty'] <= 0 ? 'Sold out' : (int)$r['stock_qty'] . ' left', 'color:#b42318');
            }
        }

        // ── Assemble ───────────────────────────────────────────
        $dayName   = date('l', strtotime($date));
        $dateLabel = date('l j F Y', strtotime($date));
        $tile = fn($big, $small, $col = '#4B0082') => "<td style='width:33%;padding:0 3px'><div style='background:#F9EEF9;border-radius:8px;padding:10px 4px;text-align:center'><div style='font-size:22px;font-weight:800;color:{$col};font-family:Montserrat,Arial,sans-serif'>{$big}</div><div style='font-size:12px;color:#6b5c78'>{$small}</div></div></td>";

        $html  = "<h2 style='margin-bottom:4px'>Good morning! Here's your {$dayName}</h2><p style='margin:0 0 14px;color:#4a3a55'>{$dateLabel}</p>";
        $html .= "<table role='presentation' style='width:100%;border-collapse:collapse;margin-bottom:6px'><tr>"
               . $tile($count, $count === 1 ? 'appointment today' : 'appointments today')
               . $tile($money($toCollect), 'balance to collect', '#B8941F')
               . $tile($needsYou, $needsYou === 1 ? 'thing needs you' : 'things need you') . "</tr></table>";

        $html .= $h3("1 · Today's appointments") . $boxOpen
               . ($apptRows ?: "<p style='text-align:center;padding:14px 0;margin:0;color:#4B0082'>No appointments booked for today. Enjoy your day! 🌸</p>") . "</div>";
        if ($todoRows)  $html .= $h3('2 · Needs you today') . $boxOpen . $todoRows . "</div>";
        if ($sinceRows) $html .= $h3('3 · Since yesterday morning') . $boxOpen . $sinceRows . "</div>";
        $html .= $h3('4 · Week ahead') . $boxOpen . "<table role='presentation' style='width:100%;border-collapse:collapse;margin-top:8px;table-layout:fixed'>{$cells}</table>{$freeLine}</div>";
        if ($lowRows)   $html .= $h3('5 · Low stock') . $boxOpen . $lowRows . "</div>";
        $html .= "<p style='text-align:center;margin-top:22px'><a href='{$adminUrl}' class='cta-btn'>Open admin panel</a></p>";

        $mail = createMailer();
        $mail->addAddress(SITE_EMAIL, SITE_NAME . ' Admin');
        $mail->Subject = "☀️ Your day: {$count} appointment" . ($count !== 1 ? 's' : '')
                       . ($needsYou ? " · {$needsYou} thing" . ($needsYou !== 1 ? 's' : '') . ' need' . ($needsYou === 1 ? 's' : '') . ' you' : '')
                       . ' · ' . date('D j M', strtotime($date));
        $mail->Body = emailWrapper($html);
        return $mail->send();
    } catch (Throwable $e) {
        error_log('Email error (adminDailyBrief): ' . $e->getMessage());
        return false;
    }
}

// ── 12. Admin Evening Tomorrow Preview ────────────────────
// Sent at 8:00 PM — lists ALL confirmed bookings for tomorrow.
function emailAdminEveningPreview(array $bookings, string $date): bool {
    try {
        $mail = createMailer();
        $mail->addAddress(SITE_EMAIL, SITE_NAME . ' Admin');
        $count     = count($bookings);
        $dateLabel = date('l, j F Y', strtotime($date));
        $mail->Subject = "🌙 Tomorrow's Preview — {$count} appointment" . ($count !== 1 ? 's' : '') . " — {$dateLabel}";

        $adminUrl = ADMIN_URL;

        if (empty($bookings)) {
            $bodyHtml = '<p style="text-align:center;font-size:1.1em;padding:24px 0;color:#4B0082;">No appointments booked for tomorrow. A quiet day ahead! 🌸</p>';
        } else {
            $rows = '';
            foreach ($bookings as $b) {
                $time    = formatTime($b['booked_time']);
                $client  = htmlspecialchars($b['c_name']);
                $service = htmlspecialchars($b['s_name']);
                $variant = $b['variant_name'] ? ' — ' . htmlspecialchars($b['variant_name']) : '';
                $addons  = $b['addon_names'] ? '<br><span style="color:#6B5575;font-size:12px">+ ' . htmlspecialchars($b['addon_names']) . '</span>' : '';
                $phone   = htmlspecialchars($b['c_phone'] ?? '');
                $rawPhone = preg_replace('/\D/', '', $phone);
                if (strlen($rawPhone) === 11 && str_starts_with($rawPhone, '0')) {
                    $rawPhone = '44' . substr($rawPhone, 1);
                }
                $depositBadge = $b['deposit_paid']
                    ? '<span style="background:#d1fae5;color:#065f46;padding:2px 8px;border-radius:10px;font-size:11px;font-weight:700;">PAID</span>'
                    : '<span style="background:#fef3c7;color:#92400e;padding:2px 8px;border-radius:10px;font-size:11px;font-weight:700;">UNPAID ⚠️</span>';
                $rows .= "
                <tr style='border-bottom:1px solid #E8D8EE'>
                  <td style='padding:10px 8px;font-weight:700;color:#4B0082;white-space:nowrap'>{$time}</td>
                  <td style='padding:10px 8px'>
                    <strong>{$client}</strong><br>
                    <span style='color:#6B5575;font-size:13px'>{$service}{$variant}</span>
                    {$addons}
                  </td>
                  <td style='padding:10px 8px'>{$depositBadge}</td>
                </tr>";
            }
            $bodyHtml = "
            <table style='width:100%;border-collapse:collapse'>
              <tr style='background:#f3e8ff'>
                <th style='padding:8px;text-align:left;font-size:12px;color:#4B0082'>Time</th>
                <th style='padding:8px;text-align:left;font-size:12px;color:#4B0082'>Client &amp; Service</th>
                <th style='padding:8px;text-align:left;font-size:12px;color:#4B0082'>Deposit</th>
              </tr>
              {$rows}
            </table>";
        }

        $content = <<<HTML
<h2>🌙 Tomorrow's Schedule — {$dateLabel}</h2>
<p>You have <strong>{$count} appointment{$count_s}</strong> booked for tomorrow. Here's what to prepare for:</p>
<div class="detail-box" style="padding:0;overflow:hidden">
  {$bodyHtml}
</div>
<p style="text-align:center;margin-top:20px">
  <a href="{$adminUrl}/bookings" class="cta-btn">Open Admin Panel</a>
</p>
HTML;
        $content = str_replace('{$count_s}', $count !== 1 ? 's' : '', $content);

        $mail->Body = emailWrapper($content);
        return $mail->send();
    } catch (Exception $e) {
        error_log('Email error (adminEveningPreview): ' . $e->getMessage());
        return false;
    }
}

// ── 13. Admin 30-Minute Pre-Appointment Alert ─────────────
// Sent 30 minutes before each individual appointment.
// $booking must include c_name, c_phone, c_email, s_name, booked_time, id, booking_ref
function emailAdminPreAppointment(array $booking): bool {
    try {
        $mail = createMailer();
        $mail->addAddress(SITE_EMAIL, SITE_NAME . ' Admin');
        $client  = htmlspecialchars($booking['c_name']);
        $service = htmlspecialchars($booking['s_name']);
        $time    = formatTime($booking['booked_time']);
        $d2      = day2Row($booking);
        $mail->Subject = "⏰ 30-min reminder: {$client} at {$time}";

        $phone   = $booking['c_phone'] ?? '';
        $rawPhone = preg_replace('/\D/', '', $phone);
        if (strlen($rawPhone) === 11 && str_starts_with($rawPhone, '0')) {
            $rawPhone = '44' . substr($rawPhone, 1);
        }
        $waLink   = $rawPhone ? "https://wa.me/{$rawPhone}?text=" . urlencode("Hi {$booking['c_name']}, we're looking forward to seeing you at {$time}!") : '#';
        $adminUrl = ADMIN_URL;
        $detailLink = "{$adminUrl}/bookings/{$booking['id']}";
        $notes    = $booking['client_notes'] ? htmlspecialchars($booking['client_notes']) : '<em style="color:#9B8BA5">None</em>';
        $balance  = formatPrice((float)$booking['remaining_balance']);
        $variant  = !empty($booking['variant_name']) ? ' — ' . htmlspecialchars($booking['variant_name']) : '';

        $content = <<<HTML
<h2>⏰ {$client} arrives in 30 minutes</h2>
<div class="detail-box">
  <table>
    <tr><td>Client:</td><td><strong>{$client}</strong></td></tr>
    <tr><td>Phone:</td><td><a href="tel:{$phone}">{$phone}</a></td></tr>
    <tr><td>Service:</td><td>{$service}{$variant}</td></tr>
    <tr><td>Time:</td><td><strong>{$time}</strong></td></tr>{$d2}
    <tr><td>Balance due:</td><td><strong>{$balance}</strong></td></tr>
    <tr><td>Client notes:</td><td>{$notes}</td></tr>
  </table>
</div>
<p style="text-align:center;margin-top:20px">
  <a href="{$waLink}" class="cta-btn" style="background:#25D366">💬 Message Client</a>
  &nbsp;
  <a href="{$detailLink}" class="cta-btn">View Booking</a>
</p>
HTML;
        $mail->Body = emailWrapper($content);
        return $mail->send();
    } catch (Exception $e) {
        error_log('Email error (adminPreAppointment): ' . $e->getMessage());
        return false;
    }
}

// ── 11. Admin New Review Alert ────────────────────────────
function emailAdminNewReview(array $review, array $customer): bool {
    try {
        $mail = createMailer();
        $mail->addAddress(SITE_EMAIL, SITE_NAME . ' Admin');
        $mail->Subject = '⭐ New Review Pending Approval — BraidedbyAGB';
        $name   = sanitize($customer['name']);
        $rating = (int)$review['rating'];
        $stars  = str_repeat('★', $rating) . str_repeat('☆', 5 - $rating);
        $text   = sanitize($review['review_text']);
        $adminUrl = ADMIN_URL;
        $content = <<<HTML
<h2>New Review Awaiting Your Approval</h2>
<div class="detail-box">
  <p><strong>From:</strong> {$name}</p>
  <p><strong>Rating:</strong> <span class="gold-text">{$stars} ({$rating}/5)</span></p>
  <p><strong>Review:</strong><br><em>"{$text}"</em></p>
</div>
<p style="text-align:center;margin-top:20px;">
  <a href="{$adminUrl}/reviews" class="cta-btn">Approve or Reject</a>
</p>
HTML;
        $mail->Body = emailWrapper($content);
        return $mail->send();
    } catch (Exception $e) {
        error_log('Email error (adminNewReview): ' . $e->getMessage());
        return false;
    }
}

// ── 12. Customer: Custom Request Received ────────────────
function emailCustomRequestReceived(array $req): bool {
    try {
        $mail = createMailer();
        $mail->addAddress($req['email'], $req['name']);
        $mail->Subject = 'Custom Style Request Received — BraidedbyAGB';
        $name    = sanitize($req['name']);
        $ref     = sanitize($req['ref']);
        $siteUrl = SITE_URL;
        $content = <<<HTML
<h2>We've got your request! ✨</h2>
<p>Hi {$name}, thank you for reaching out to BraidedbyAGB. We've received your custom style request and we'll be in touch within <strong>24 hours</strong> with a personalised quote.</p>
<div class="detail-box">
  <table>
    <tr><td>Reference:</td><td><strong>{$ref}</strong></td></tr>
    <tr><td>Status:</td><td>Under review</td></tr>
  </table>
</div>
<p>In the meantime, if you'd like to chat or share any more inspiration, feel free to WhatsApp us directly — we'd love to hear from you.</p>
<p>We'll get back to you very soon! 💜</p>
<p style="text-align:center;margin-top:28px;">
  <a href="{{WA_URL}}" class="cta-btn" style="background:#25D366;">💬 WhatsApp Us</a>
  &nbsp;&nbsp;
  <a href="{$siteUrl}/booking" class="cta-btn">Browse Standard Services</a>
</p>
HTML;
        $mail->Body = emailWrapper($content);
        return $mail->send();
    } catch (Exception $e) {
        error_log('Email error (customRequestReceived): ' . $e->getMessage());
        return false;
    }
}

// ── 13. Admin: New Custom Request Alert ──────────────────
function emailAdminNewCustomRequest(array $req): bool {
    try {
        $mail = createMailer();
        $mail->addAddress(SITE_EMAIL, SITE_NAME . ' Admin');
        $mail->Subject = '✨ New Custom Style Request — ' . $req['ref'];
        $name      = sanitize($req['name']);
        $email     = sanitize($req['email']);
        $phone     = $req['phone'] ? sanitize($req['phone']) : 'Not provided';
        $ref       = sanitize($req['ref']);
        $styleDesc = sanitize($req['style_desc']);
        $budget    = $req['budget_range'] ? sanitize($req['budget_range']) : '—';
        $prefDate  = $req['preferred_date'] ? date('j F Y', strtotime($req['preferred_date'])) : '—';
        $adminUrl  = ADMIN_URL;
        $content = <<<HTML
<h2>New Custom Style Request</h2>
<p>A new custom request has just come in — review it and send a reply in the admin portal.</p>
<div class="detail-box">
  <table>
    <tr><td>Reference:</td><td><strong>{$ref}</strong></td></tr>
    <tr><td>Name:</td><td>{$name}</td></tr>
    <tr><td>Email:</td><td>{$email}</td></tr>
    <tr><td>Phone:</td><td>{$phone}</td></tr>
    <tr><td>Budget:</td><td>{$budget}</td></tr>
    <tr><td>Preferred Date:</td><td>{$prefDate}</td></tr>
    <tr><td colspan="2" style="padding-top:10px;font-weight:700;color:#4B0082">Style Description:</td></tr>
    <tr><td colspan="2" style="padding-top:4px">{$styleDesc}</td></tr>
  </table>
</div>
<p style="text-align:center;margin-top:20px;">
  <a href="{$adminUrl}/custom-requests" class="cta-btn">View &amp; Reply in Admin</a>
</p>
HTML;
        $mail->Body = emailWrapper($content);
        return $mail->send();
    } catch (Exception $e) {
        error_log('Email error (adminNewCustomRequest): ' . $e->getMessage());
        return false;
    }
}

// ── 14. Customer: Admin Reply to Custom Request ───────────
function emailCustomRequestReply(array $req, string $reply, string $status): bool {
    try {
        $mail = createMailer();
        $mail->addAddress($req['email'], $req['name']);

        $subjectMap = [
            'accepted' => '🎉 Your Custom Request Has Been Accepted — BraidedbyAGB',
            'declined' => 'Regarding Your Custom Request — BraidedbyAGB',
            'replied'  => 'Reply to Your Custom Style Request — BraidedbyAGB',
        ];
        $mail->Subject = $subjectMap[$status] ?? $subjectMap['replied'];

        $name    = sanitize($req['name']);
        $ref     = sanitize($req['ref']);
        $reply   = sanitize($reply);
        $siteUrl = SITE_URL;

        $intro = match($status) {
            'accepted' => "<h2>Great news — your request has been accepted! 🎉</h2>
                          <p>Hi {$name}, we're excited to let you know that we can create your custom style! Here's our response:</p>",
            'declined' => "<h2>Regarding your custom style request</h2>
                          <p>Hi {$name}, thank you for your interest in BraidedbyAGB. We've reviewed your custom request and wanted to get back to you personally:</p>",
            default    => "<h2>We've reviewed your request 💜</h2>
                          <p>Hi {$name}, thank you for your patience! Here is our reply to your custom style request:</p>",
        };

        $bookingCta = $status === 'accepted'
            ? "<p style=\"text-align:center;margin-top:28px;\">
                 <a href=\"{$siteUrl}/booking\" class=\"cta-btn\">Book Your Appointment →</a>
                 &nbsp;&nbsp;
                 <a href=\"{{WA_URL}}\" class=\"cta-btn\" style=\"background:#25D366;\">💬 WhatsApp Us</a>
               </p>"
            : "<p style=\"text-align:center;margin-top:28px;\">
                 <a href=\"{{WA_URL}}\" class=\"cta-btn\" style=\"background:#25D366;\">💬 WhatsApp Us</a>
                 &nbsp;&nbsp;
                 <a href=\"{$siteUrl}/booking\" class=\"cta-btn\">Browse Our Services</a>
               </p>";

        $content = <<<HTML
{$intro}
<div class="detail-box">
  <p style="margin:0 0 6px"><strong>Your request reference:</strong> {$ref}</p>
  <div class="divider"></div>
  <p style="margin:0;line-height:1.75;white-space:pre-line">{$reply}</p>
</div>
<p>If you have any questions or would like to discuss further, please don't hesitate to WhatsApp us or reply to this email.</p>
{$bookingCta}
HTML;
        $mail->Body = emailWrapper($content);
        return $mail->send();
    } catch (Exception $e) {
        error_log('Email error (customRequestReply): ' . $e->getMessage());
        return false;
    }
}

// ── 15a. Payment Receipt (Stripe via /pay link or direct booking) ────
// Called after a Stripe card payment is confirmed server-side.
// Sends a clear receipt with Stripe transaction reference + appointment summary.
function emailPaymentReceipt(array $booking, array $customer, array $service, string $stripeId = ''): bool {
    try {
        $mail = createMailer();
        $mail->addAddress($customer['email'], $customer['name']);
        $mail->Subject = 'Payment Received ✓ — BraidedbyAGB';

        $name    = sanitize($customer['name']);
        $svc     = sanitize($service['name']);
        $ref     = sanitize($booking['booking_ref']);
        $date    = formatDate($booking['booked_date']);
        $time    = formatTime($booking['booked_time']);
        $d2      = day2Row($booking);
        $deposit = formatPrice((float)$booking['deposit_amount']);
        $balance = formatPrice((float)$booking['remaining_balance']);
        $balanceTxt = balanceDueText((float)$booking['remaining_balance']);
        $total   = formatPrice((float)$booking['total_price']);
        $paidOn  = date('j F Y \a\t g:i A');
        $txRef   = $stripeId ? sanitize($stripeId) : 'N/A';
        $locationBlock = appointmentLocationBlock();

        $content = <<<HTML
<h2>Payment received — thank you! 💜</h2>
<p>Hi {$name}, we've received your deposit payment. Your appointment is confirmed and we can't wait to see you!</p>

<div class="detail-box">
  <p style="margin:0 0 12px;font-weight:700;font-size:14px;color:#4B0082;text-transform:uppercase;letter-spacing:0.05em">Payment Receipt</p>
  <table>
    <tr><td>Amount Paid:</td><td class="gold-text" style="font-size:18px;font-weight:800">{$deposit}</td></tr>
    <tr><td>Date Paid:</td><td>{$paidOn}</td></tr>
    <tr><td>Payment Method:</td><td>Card (Stripe)</td></tr>
    <tr><td>Transaction Ref:</td><td style="font-family:monospace;font-size:13px;color:#6B5575">{$txRef}</td></tr>
    <tr><td>Booking Ref:</td><td><strong>{$ref}</strong></td></tr>
  </table>
</div>

<div class="detail-box">
  <p style="margin:0 0 12px;font-weight:700;font-size:14px;color:#4B0082;text-transform:uppercase;letter-spacing:0.05em">Your Appointment</p>
  <table>
    <tr><td>Service:</td><td><strong>{$svc}</strong></td></tr>
    <tr><td>Date:</td><td><strong>{$date}</strong></td></tr>
    <tr><td>Time:</td><td><strong>{$time}</strong></td></tr>{$d2}
    <tr><td>Total Price:</td><td>{$total}</td></tr>
    <tr><td>Deposit Paid:</td><td class="gold-text">{$deposit} ✓</td></tr>
    <tr><td>Balance Due on Day:</td><td>{$balanceTxt}</td></tr>
  </table>
</div>

{$locationBlock}

<div class="policy-box">
  ⏰ <strong>Late Arrival Policy:</strong> Please arrive on time. <strong>20+ mins late: £20 fee.</strong> 30+ mins late: may be cancelled or rescheduled (deposit paid again). Running late? WhatsApp us straight away on {{WA_DISPLAY}}.<br><br>
  ❌ <strong>Cancellation Policy:</strong> Deposits are never refunded. With <strong>48+ hours' notice</strong> your deposit can move to a new appointment within 30 days; within 48 hours it is lost.
</div>

<p>We'll send you a reminder the day before and 2 hours before your appointment. See you soon! 💕</p>
<p style="text-align:center;margin-top:28px;">
  <a href="{{WA_URL}}" class="cta-btn" style="background:#25D366;">💬 WhatsApp Us</a>
</p>
HTML;
        $mail->Body    = emailWrapper($content . accountCtaHtml());
        $mail->AltBody = "Payment received: {$deposit} for {$svc} on {$date} at {$time}. Booking ref: {$ref}. Transaction: {$txRef}.";
        return $mail->send();
    } catch (Exception $e) {
        error_log('Email error (paymentReceipt): ' . $e->getMessage());
        return false;
    }
}

// ── 15b. Bank Transfer Confirmation to Client ─────────────
// Called when a client submits the "I've sent the transfer" form on /pay.
// Sends them the bank details so they have a reference, and sets expectations.
function emailBankTransferConfirm(array $booking, array $customer): bool {
    try {
        $mail = createMailer();
        $mail->addAddress($customer['email'], $customer['name']);
        $mail->Subject = 'Bank Transfer Details — BraidedbyAGB';

        $name    = sanitize($customer['name']);
        $ref     = sanitize($booking['booking_ref']);
        $svc     = sanitize($booking['s_name'] ?? '');
        $date    = formatDate($booking['booked_date']);
        $time    = formatTime($booking['booked_time']);
        $d2      = day2Row($booking);
        $deposit = formatPrice((float)$booking['deposit_amount']);

        // Read the current bank details from settings
        $bankName = getSetting('bank_account_name',  'BraidedbyAGB');
        $bankSort = getSetting('bank_sort_code',      '');
        $bankAcc  = getSetting('bank_account_number', '');

        $bankAccRow = $bankAcc
            ? "<tr><td>Account No:</td><td><strong style='font-family:monospace'>{$bankAcc}</strong></td></tr>"
            : '';
        $bankSortRow = $bankSort
            ? "<tr><td>Sort Code:</td><td><strong style='font-family:monospace'>{$bankSort}</strong></td></tr>"
            : '';

        // Pre-encode for WhatsApp URL (PHP short-echo tags do not work inside a heredoc)
        $waRef = rawurlencode("Hi, I have sent my deposit transfer for booking {$ref}");

        $content = <<<HTML
<h2>Bank transfer details 🏦</h2>
<p>Hi {$name}, thank you! We've noted that you're sending your deposit by bank transfer. Here are the payment details — please transfer as soon as possible to hold your appointment.</p>

<div class="detail-box">
  <p style="margin:0 0 12px;font-weight:700;font-size:14px;color:#4B0082;text-transform:uppercase;letter-spacing:0.05em">Transfer To</p>
  <table>
    <tr><td>Account Name:</td><td><strong>{$bankName}</strong></td></tr>
    {$bankSortRow}
    {$bankAccRow}
    <tr><td>Amount:</td><td class="gold-text" style="font-size:18px;font-weight:800">{$deposit}</td></tr>
    <tr><td>Reference:</td><td><strong style='font-family:monospace'>{$ref}</strong></td></tr>
  </table>
  <p style="margin:12px 0 0;font-size:13px;color:#6B5575;">⚠️ Please use your booking reference <strong>{$ref}</strong> as the payment reference so we can match your transfer.</p>
</div>

<div class="detail-box">
  <p style="margin:0 0 12px;font-weight:700;font-size:14px;color:#4B0082;text-transform:uppercase;letter-spacing:0.05em">Your Appointment (held)</p>
  <table>
    <tr><td>Service:</td><td><strong>{$svc}</strong></td></tr>
    <tr><td>Date:</td><td><strong>{$date}</strong></td></tr>
    <tr><td>Time:</td><td><strong>{$time}</strong></td></tr>{$d2}
    <tr><td>Deposit Due:</td><td>{$deposit}</td></tr>
  </table>
</div>

<div class="policy-box">
  ⏰ <strong>Important:</strong> Your appointment is being held while we await payment. If we don't receive your transfer within <strong>24 hours</strong>, your slot may be released. Once we confirm receipt, you'll get a booking confirmation email.
</div>

<p>Once you've sent the transfer, feel free to let us know via WhatsApp — it helps us confirm faster!</p>
<p style="text-align:center;margin-top:28px;">
  <a href="{{WA_URL}}?text={$waRef}" class="cta-btn" style="background:#25D366;">💬 Let Us Know via WhatsApp</a>
</p>
HTML;
        $mail->Body    = emailWrapper($content);
        $mail->AltBody = "Bank transfer details for booking {$ref}: Account name {$bankName}, Sort code {$bankSort}, Account no {$bankAcc}. Transfer {$deposit} using reference {$ref}.";
        return $mail->send();
    } catch (Exception $e) {
        error_log('Email error (bankTransferConfirm): ' . $e->getMessage());
        return false;
    }
}

// ── 15c. Multi-Appointment (Cart) Confirmation to Client ──────────────
// Sent after a family/group checkout creates several bookings at once.
// $payer:  ['name'=>, 'email'=>]
// $items:  array of rows, each with keys: booking_ref, guest_name (nullable),
//          service_name, variant_name (nullable), booked_date, booked_time,
//          total_price, deposit_amount, remaining_balance
// $groupRef: shared cart_group_ref
// $paymentMethod: 'stripe' | 'bank_transfer'
function emailCartConfirmation(array $payer, array $items, string $groupRef, string $paymentMethod = 'stripe'): bool {
    try {
        $mail = createMailer();
        $mail->addAddress($payer['email'], $payer['name']);

        $count = count($items);
        $mail->Subject = $count > 1
            ? "Your {$count} Appointments Are Booked ✓ — BraidedbyAGB"
            : 'Your Appointment Is Booked ✓ — BraidedbyAGB';

        $name   = sanitize($payer['name']);
        $countS = $count !== 1 ? 's' : '';
        $isAre  = $count !== 1 ? 'are' : 'is';

        $totalPrice   = 0.0;
        $totalDeposit = 0.0;
        $totalBalance = 0.0;
        $cards        = '';

        foreach ($items as $i => $it) {
            $totalPrice   += (float)$it['total_price'];
            $totalDeposit += (float)$it['deposit_amount'];
            $totalBalance += (float)$it['remaining_balance'];

            $ref     = sanitize($it['booking_ref']);
            $svc     = sanitize($it['service_name']);
            $variant = !empty($it['variant_name']) ? ' — ' . sanitize($it['variant_name']) : '';
            $date    = formatDate($it['booked_date']);
            $time    = formatTime($it['booked_time']);
            $d2      = day2Row($it);
            $deposit = formatPrice((float)$it['deposit_amount']);
            $total   = formatPrice((float)$it['total_price']);
            $balance = formatPrice((float)$it['remaining_balance']);
            // Pay-in-3 (Klarna/Clearpay) bookings are paid in full up front.
            $itPaidFull = $paymentMethod !== 'bank_transfer' && (float)$it['remaining_balance'] <= 0.005;
            $paidLbl    = ($itPaidFull && (float)$it['deposit_amount'] >= (float)$it['total_price'] - 0.005) ? 'Paid in Full:' : 'Deposit Paid:';
            $balanceTxt = $itPaidFull ? 'Nothing to pay on the day' : "{$balance} (on the day)";
            // Who the appointment is for — falls back to the payer when not set
            $who     = !empty($it['guest_name']) ? sanitize($it['guest_name']) : $name;
            $num     = $i + 1;

            $cards .= <<<HTML
<div class="detail-box">
  <p style="margin:0 0 12px;font-weight:700;font-size:14px;color:#4B0082;text-transform:uppercase;letter-spacing:0.05em">Appointment {$num} — {$who}</p>
  <table>
    <tr><td>Reference:</td><td><strong>{$ref}</strong></td></tr>
    <tr><td>Service:</td><td><strong>{$svc}{$variant}</strong></td></tr>
    <tr><td>Date:</td><td><strong>{$date}</strong></td></tr>
    <tr><td>Time:</td><td><strong>{$time}</strong></td></tr>{$d2}
    <tr><td>Total Price:</td><td>{$total}</td></tr>
    <tr><td>{$paidLbl}</td><td class="gold-text">{$deposit} ✓</td></tr>
    <tr><td>Balance Due:</td><td>{$balanceTxt}</td></tr>
  </table>
</div>
HTML;
        }

        $grpPrice   = formatPrice($totalPrice);
        $grpDeposit = formatPrice($totalDeposit);
        $grpBalance = formatPrice($totalBalance);

        $grpPaidFull = $paymentMethod !== 'bank_transfer' && $totalBalance <= 0.005;
        $payLabel = $paymentMethod === 'bank_transfer'
            ? 'Deposit total to transfer'
            : ($grpPaidFull ? 'Total paid in full' : 'Deposit total paid');
        if ($grpPaidFull) $grpBalance = 'Nothing to pay on the day';

        $summaryBox = <<<HTML
<div class="detail-box" style="border-left-color:#D4AF37">
  <p style="margin:0 0 12px;font-weight:700;font-size:14px;color:#4B0082;text-transform:uppercase;letter-spacing:0.05em">Combined Summary ({$count} appointment{$countS})</p>
  <table>
    <tr><td>Reference:</td><td><strong>{$groupRef}</strong></td></tr>
    <tr><td>Total Price:</td><td>{$grpPrice}</td></tr>
    <tr><td>{$payLabel}:</td><td class="gold-text" style="font-size:18px;font-weight:800">{$grpDeposit}</td></tr>
    <tr><td>Balance on Days:</td><td>{$grpBalance}</td></tr>
  </table>
</div>
HTML;

        $bankNote = '';
        if ($paymentMethod === 'bank_transfer') {
            $bankNote = <<<HTML
<div class="policy-box">
  🏦 <strong>Bank transfer:</strong> Your appointment{$countS} {$isAre} held while we await your deposit transfer of <strong>{$grpDeposit}</strong>. Please use reference <strong>{$groupRef}</strong> when transferring. Slots may be released if payment isn't received within 24 hours.
</div>
HTML;
        }

        // Home service (mobile) — whole-booking choice; read from the first item.
        $isHome    = (($items[0]['service_location'] ?? 'salon') === 'home');
        $travelFee = array_sum(array_map(fn($it) => (float)($it['travel_fee'] ?? 0), $items));
        $homeBlock = '';
        if ($isHome) {
            $areaLabel = ucwords(str_replace('_', ' / ', (string)($items[0]['travel_area'] ?? '')));
            $addrHtml  = nl2br(htmlspecialchars((string)($items[0]['service_address'] ?? ''), ENT_QUOTES, 'UTF-8'));
            $feeStr    = formatPrice($travelFee);
            $feeNote   = $paymentMethod === 'bank_transfer' ? '(included in your transfer)' : '✓ paid';
            $homeBlock = <<<HTML
<div class="detail-box">
  <p style="margin:0 0 8px;font-weight:700;font-size:14px;color:#4B0082;text-transform:uppercase;letter-spacing:0.05em">🚗 Home service</p>
  <table>
    <tr><td>Area:</td><td><strong>{$areaLabel}</strong></td></tr>
    <tr><td>Your address:</td><td>{$addrHtml}</td></tr>
    <tr><td>Travel fee:</td><td class="gold-text">{$feeStr} {$feeNote}</td></tr>
  </table>
  <p style="margin:8px 0 0;font-size:13px;color:#6B5575">We'll come to you at the address above — please have a comfortable, well-lit space ready.</p>
</div>
HTML;
        }

        // Salon "where to find us" — only for salon bookings (home visits come to you).
        $locationBlock = ($isHome || $paymentMethod === 'bank_transfer') ? '' : appointmentLocationBlock();

        $content = <<<HTML
<h2>You're all booked in! 💜</h2>
<p>Hi {$name}, thank you for booking with BraidedbyAGB. Here {$isAre} your {$count} confirmed appointment{$countS}:</p>
{$summaryBox}
{$homeBlock}
{$cards}
{$bankNote}
{$locationBlock}
<div class="policy-box">
  ⏰ <strong>Late Arrival Policy:</strong> Please arrive on time for each appointment. <strong>20+ mins late: £20 fee.</strong> 30+ mins late: may be cancelled or rescheduled (deposit paid again). Running late? WhatsApp us straight away on {{WA_DISPLAY}}.<br><br>
  ❌ <strong>Cancellation Policy:</strong> Deposits are never refunded. With <strong>48+ hours' notice</strong> your deposit can move to a new appointment within 30 days; within 48 hours it is lost.
</div>
<p>We'll send reminders the day before and 2 hours before each appointment. See you soon! 💕</p>
<p style="text-align:center;margin-top:28px;">
  <a href="{{WA_URL}}" class="cta-btn" style="background:#25D366;">💬 WhatsApp Us</a>
</p>
HTML;

        $mail->Body    = emailWrapper($content . accountCtaHtml());
        $mail->AltBody = "Your {$count} appointment(s) are booked. Reference {$groupRef}. Total deposit {$grpDeposit}, balance {$grpBalance} due on the day(s).";
        return $mail->send();
    } catch (Exception $e) {
        error_log('Email error (cartConfirmation): ' . $e->getMessage());
        return false;
    }
}

// ── 15d. Admin Alert: New Multi-Appointment (Cart) Booking ────────────
function emailAdminNewCartBooking(array $payer, array $items, string $groupRef): bool {
    try {
        $mail = createMailer();
        $mail->addAddress(SITE_EMAIL, SITE_NAME . ' Admin');
        $count = count($items);
        $name  = sanitize($payer['name']);
        // "Group booking" only when 2+ different people are booked together
        // (owner, 11 Dec 2026); one person is just a booking, however many appointments.
        $people = [];
        foreach ($items as $it) $people[strtolower(trim((string)($it['guest_name'] ?? '')) ?: '__payer')] = 1;
        $isGroup = count($people) >= 2;
        $firstSvc = (string)($items[0]['service_name'] ?? '');
        $mail->Subject = $isGroup
            ? "🔔 New Group Booking ({$count} people) — {$payer['name']}"
            : ($count > 1 ? "🔔 New Booking ({$count} appointments) — {$payer['name']}" : "🔔 New Booking — {$firstSvc} — {$payer['name']}");
        $heading  = $isGroup ? 'New Group Booking Received' : 'New Booking Received';
        $refLabel = $count > 1 ? 'Booked together:' : 'Reference:';
        $email = sanitize($payer['email']);
        $phone = sanitize($payer['phone'] ?? 'Not provided');
        $adminUrl = ADMIN_URL;
        $targetLine = monthlyTargetEmailLine(substr((string)($items[0]['booked_date'] ?? ''), 0, 7) ?: null);

        $rows = '';
        foreach ($items as $it) {
            $ref     = sanitize($it['booking_ref']);
            $svc     = sanitize($it['service_name']);
            $variant = !empty($it['variant_name']) ? ' — ' . sanitize($it['variant_name']) : '';
            $date    = formatDate($it['booked_date']);
            $time    = formatTime($it['booked_time']);
            $d2      = day2Row($it);
            $who     = !empty($it['guest_name']) ? sanitize($it['guest_name']) : $name;
            $mc      = $it['media_consent'] ?? 'none';
            $mcTag   = $mc === 'hair_face' ? "<span style='color:#1d9e75'>📸 photos OK — hair &amp; face</span>"
                     : ($mc === 'hair' ? "<span style='color:#1d9e75'>📸 photos OK — hair only</span>"
                     : "<span style='color:#c0392b'>🚫 no photos/videos</span>");
            $rows .= "<tr><td style='padding:6px 0'><strong>{$time}</strong> · {$date}" . ($d2 !== '' ? "<br><span style='font-size:12px;color:#7A0050'>Day 2: " . formatDate($it['day2_date']) . ', ' . formatTime($it['day2_time']) . '</span>' : '') . "</td><td style='padding:6px 0'>{$who}<br><span style='color:#6B5575;font-size:13px'>{$svc}{$variant} · {$ref}</span><br><span style='font-size:12px'>{$mcTag}</span></td></tr>";
        }

        // Home service (mobile) — read from the first item; travel fee is on the first row.
        $isHome    = (($items[0]['service_location'] ?? 'salon') === 'home');
        $homeBlock = '';
        if ($isHome) {
            $areaLabel = ucwords(str_replace('_', ' / ', (string)($items[0]['travel_area'] ?? '')));
            $addrHtml  = nl2br(htmlspecialchars((string)($items[0]['service_address'] ?? ''), ENT_QUOTES, 'UTF-8'));
            $feeStr    = formatPrice(array_sum(array_map(fn($it) => (float)($it['travel_fee'] ?? 0), $items)));
            $homeBlock = <<<HTML
<div class="detail-box" style="border-left-color:#8e2de2">
  <p style="margin:0 0 8px;font-weight:700;font-size:14px;color:#8e2de2;text-transform:uppercase;letter-spacing:0.05em">🚗 Home service — travel to client</p>
  <table>
    <tr><td>Area:</td><td><strong>{$areaLabel}</strong></td></tr>
    <tr><td>Address:</td><td><strong>{$addrHtml}</strong></td></tr>
    <tr><td>Travel fee:</td><td>{$feeStr}</td></tr>
  </table>
</div>
HTML;
        }

        $content = <<<HTML
<h2>{$heading}</h2>
{$homeBlock}
<div class="detail-box">
  <table>
    <tr><td>Payer:</td><td>{$name}</td></tr>
    <tr><td>Email:</td><td>{$email}</td></tr>
    <tr><td>Phone:</td><td>{$phone}</td></tr>
    <tr><td>{$refLabel}</td><td><strong>{$groupRef}</strong></td></tr>
  </table>
  <div class="divider"></div>
  <table style="width:100%">{$rows}</table>
</div>
{$targetLine}
<p style="text-align:center;margin-top:20px;">
  <a href="{$adminUrl}/bookings" class="cta-btn">Review in Admin Portal</a>
</p>
HTML;
        $mail->Body = emailWrapper($content);
        return $mail->send();
    } catch (Exception $e) {
        error_log('Email error (adminNewCartBooking): ' . $e->getMessage());
        return false;
    }
}

// ── 15. Customer: Admin-Created Booking Confirmation + Payment Link ──
function emailBookingCreatedByAdmin(array $booking, array $customer, array $service, ?string $paymentLink = null): bool {
    try {
        $mail = createMailer();
        $mail->addAddress($customer['email'], $customer['name']);
        $mail->Subject = '📅 Booking Confirmation — ' . $service['name'];

        $date    = date('l j F Y', strtotime($booking['booked_date']));
        $time    = substr($booking['booked_time'], 0, 5);
        $total   = '£' . number_format((float)$booking['total_price'],   2);
        $deposit = '£' . number_format((float)$booking['deposit_amount'], 2);
        $balance = '£' . number_format((float)$booking['remaining_balance'], 2);

        // Payment-link block (shown when booking is pending/unpaid)
        $payBlock = '';
        if ($paymentLink) {
            $safeLink = htmlspecialchars($paymentLink, ENT_QUOTES, 'UTF-8');
            // The same link can spread the full price (owner-approved 23 Nov 2026), unless bank transfer only.
            $fullAmt    = '£' . number_format((float)$booking['deposit_amount'] + (float)$booking['remaining_balance'], 2);
            $spreadLine = (($booking['payment_method_allowed'] ?? 'both') !== 'bank_transfer')
                ? "<p style=\"margin:14px 0 0;font-size:13px;color:#2A0020;\">Prefer to spread the cost? The same link lets you pay the full <strong>{$fullAmt}</strong> in interest-free instalments with Klarna, Clearpay or PayPal.</p>"
                : '';
            $payBlock = <<<HTML
<div style="background:#fff3f9;border:2px solid #CC1A8A;border-radius:10px;padding:20px;margin:24px 0;text-align:center;">
  <p style="margin:0 0 8px;font-size:15px;font-weight:700;color:#2A0020;">💳 Deposit Payment Required</p>
  <p style="margin:0 0 18px;font-size:13px;color:#7A4A70;">
    A deposit of <strong>{$deposit}</strong> is required to secure your appointment.<br>
    Please pay at your earliest convenience.
  </p>
  <a href="{$safeLink}"
     style="background:#CC1A8A;color:#fff;padding:13px 30px;border-radius:8px;
            text-decoration:none;font-weight:700;font-size:14px;display:inline-block;">
    Pay Deposit Now →
  </a>
  {$spreadLine}
  <p style="margin:14px 0 0;font-size:11px;color:#7A4A70;">
    Or copy this link:<br>
    <a href="{$safeLink}" style="color:#CC1A8A;word-break:break-all;">{$safeLink}</a>
  </p>
</div>
HTML;
        }

        $variantLine = !empty($booking['variant_name'])
            ? '<tr><td style="padding:7px 0;color:#7A4A70;width:45%">Option</td><td style="padding:7px 0;font-weight:600">' . htmlspecialchars($booking['variant_name']) . '</td></tr>'
            : '';

        $content = <<<HTML
<p style="font-size:16px;color:#2A0020;">Hi {$customer['name']},</p>
<p>Your appointment has been booked. Here are the details:</p>
<table style="width:100%;border-collapse:collapse;margin:16px 0;font-size:14px;">
  <tr><td style="padding:7px 0;color:#7A4A70;width:45%">Service</td>
      <td style="padding:7px 0;font-weight:600">{$service['name']}</td></tr>
  {$variantLine}
  <tr><td style="padding:7px 0;color:#7A4A70">Date</td>
      <td style="padding:7px 0;font-weight:600">{$date}</td></tr>
  <tr><td style="padding:7px 0;color:#7A4A70">Time</td>
      <td style="padding:7px 0;font-weight:600">{$time}</td></tr>
  <tr><td style="padding:7px 0;color:#7A4A70">Total Price</td>
      <td style="padding:7px 0;font-weight:600">{$total}</td></tr>
  <tr><td style="padding:7px 0;color:#7A4A70">Deposit Due</td>
      <td style="padding:7px 0;font-weight:600">{$deposit}</td></tr>
  <tr><td style="padding:7px 0;color:#7A4A70">Balance on Day</td>
      <td style="padding:7px 0;font-weight:600">{$balance}</td></tr>
</table>
{$payBlock}
<p style="font-size:13px;color:#7A4A70;">
  If you have any questions, feel free to WhatsApp us or reply to this email.
</p>
HTML;
        $mail->Body    = emailWrapper($content . accountCtaHtml(), 'Booking Confirmation');
        $mail->AltBody = "Hi {$customer['name']},\n\nYour booking for {$service['name']} on $date at $time has been confirmed.\nTotal: $total | Deposit: $deposit | Balance on day: $balance"
                       . ($paymentLink ? "\n\nPay your deposit here: $paymentLink" : '');
        return $mail->send();
    } catch (Exception $e) {
        error_log('Email error (bookingCreatedByAdmin): ' . $e->getMessage());
        return false;
    }
}

// ── Portal: emailed login code ────────────────────────────
// The 6-digit code must appear ONLY in the body — never the subject or the
// preheader — so it isn't exposed in a notification preview.
function emailPortalLoginCode(string $email, string $name, string $code): bool {
    try {
        $mail = createMailer();
        $mail->noCopy = true;   // sign-in/security email: never copied to the business inbox
        $mail->addAddress($email, $name ?: '');
        $mail->Subject = 'Your BraidedbyAGB sign-in code';
        $greeting = $name ? 'Hi ' . sanitize($name) . ',' : 'Hi,';
        $digits   = htmlspecialchars($code);
        $content  = <<<HTML
<h2>Your sign-in code</h2>
<p>{$greeting}</p>
<p>Use this code to sign in to your BraidedbyAGB account. It expires in 10 minutes and can be used once.</p>
<div style="text-align:center;margin:28px 0;">
  <div style="display:inline-block;background:#F9EEF9;border:2px solid #CC1A8A;border-radius:10px;
              padding:18px 34px;font-size:32px;font-weight:800;letter-spacing:10px;color:#7A0050;">
    {$digits}
  </div>
</div>
<p style="font-size:13px;color:#7A4A70;">If you didn't try to sign in, you can ignore this email — nobody can access your account without this code.</p>
HTML;
        $mail->Body    = emailWrapper($content, 'Your sign-in code');
        $mail->AltBody = "{$greeting}\n\nYour BraidedbyAGB sign-in code is: {$code}\nIt expires in 10 minutes and can be used once.\n\nIf you didn't try to sign in, you can ignore this email.";
        return $mail->send();
    } catch (Exception $e) {
        error_log('Email error (portalLoginCode): ' . $e->getMessage());
        return false;
    }
}

// ── Portal: sign-in attempt for an address with no account ────
// Sent instead of a code when someone enters an unknown email, so the sign-in
// screen can show an identical response either way (no account enumeration).
function emailPortalNoAccount(string $email): bool {
    try {
        $mail = createMailer();
        $mail->noCopy = true;   // sign-in/security email: never copied to the business inbox
        $mail->addAddress($email);
        $mail->Subject = 'About your BraidedbyAGB sign-in';
        $bookUrl = SITE_URL . '/booking';
        $content = <<<HTML
<h2>No account yet</h2>
<p>Someone (hopefully you) tried to sign in to a BraidedbyAGB account with this email address, but we don't have one on file for it yet.</p>
<p>Your account is created automatically the first time you book with us — there's nothing to set up in advance.</p>
<p style="text-align:center;margin-top:28px;">
  <a href="{$bookUrl}" class="cta-btn">Book an appointment</a>
</p>
<p style="font-size:13px;color:#9B8BA5;margin-top:20px;">If you didn't try to sign in, you can safely ignore this email.</p>
HTML;
        $mail->Body = emailWrapper($content, 'About your sign-in');
        return $mail->send();
    } catch (Exception $e) {
        error_log('Email error (portalNoAccount): ' . $e->getMessage());
        return false;
    }
}

// ── Portal: password was set/changed (security alert) ─────
function emailPortalPasswordChanged(string $email, string $name): bool {
    try {
        $mail = createMailer();
        $mail->noCopy = true;   // sign-in/security email: never copied to the business inbox
        $mail->addAddress($email, $name ?: '');
        $mail->Subject = 'Your BraidedbyAGB password was changed';
        $greeting = $name ? 'Hi ' . sanitize($name) . ',' : 'Hi,';
        $content  = <<<HTML
<h2>Password changed</h2>
<p>{$greeting}</p>
<p>The password on your BraidedbyAGB account was just set or changed. If this was you, no action is needed.</p>
<p style="font-size:13px;color:#7A4A70;">If this <strong>wasn't</strong> you, please WhatsApp us on {{WA_DISPLAY}} straight away — and remember you can always sign in with a one-time emailed code instead of a password.</p>
HTML;
        $mail->Body = emailWrapper($content, 'Password changed');
        return $mail->send();
    } catch (Exception $e) {
        error_log('Email error (portalPasswordChanged): ' . $e->getMessage());
        return false;
    }
}
// ── Extensions (owner-approved 11 Dec 2026) ───────────────
// The owner priced the client's extension request: send them the pay link.
// $bk needs booking_ref, booked_date, booked_time, ext_price, ext_colours,
// ext_token, c_name, c_email, s_name.
function emailExtensionsQuote(array $bk): bool {
    $first  = htmlspecialchars(trim(explode(' ', (string)$bk['c_name'])[0]) ?: 'there');
    $link   = rtrim(SITE_URL, '/') . '/pay?ext=' . rawurlencode((string)$bk['ext_token']);
    $price  = formatPrice((float)$bk['ext_price']);
    $when   = formatDate($bk['booked_date'], 'l j F') . ', ' . formatTime($bk['booked_time']);
    $col    = !empty($bk['ext_colours']) ? "<tr><td>Colours</td><td>" . htmlspecialchars($bk['ext_colours']) . "</td></tr>" : '';
    $html = emailWrapper("
        <h2>Your extensions, {$first} 💜</h2>
        <p>Thank you for asking me to provide your extensions for your <strong>" . htmlspecialchars($bk['s_name']) . "</strong> on <strong>{$when}</strong>.</p>
        <div class='detail-box'><table>
          {$col}
          <tr><td>Extensions</td><td><strong>{$price}</strong></td></tr>
          <tr><td>Booking</td><td>" . htmlspecialchars($bk['booking_ref']) . "</td></tr>
        </table></div>
        <p>Please pay this <strong>in full before your appointment</strong> so I can get your hair ready:</p>
        <p style='text-align:center'><a href='{$link}' style='background:#CC1A8A;color:#fff;padding:14px 28px;text-decoration:none;border-radius:8px;display:inline-block;font-weight:700'>Pay {$price}</a></p>
        <p style='font-size:13px;color:#6B5575'>This is separate from your deposit. Questions? WhatsApp me on {{WA_DISPLAY}}.</p>",
        "Your extensions: {$price} to pay before your appointment");
    return sendMail($bk['c_email'], 'Your extensions: ' . $price . ' to pay before your appointment', $html);
}

// Extensions paid: a receipt to the client and a note to the owner.
function emailExtensionsPaid(array $bk, string $how = 'card'): void {
    $price = formatPrice((float)$bk['ext_price']);
    $when  = formatDate($bk['booked_date'], 'D j M') . ', ' . formatTime($bk['booked_time']);
    $first = htmlspecialchars(trim(explode(' ', (string)$bk['c_name'])[0]) ?: 'there');
    try {
        sendMail($bk['c_email'], 'Extensions paid: thank you!', emailWrapper("
            <h2>Thank you, {$first}!</h2>
            <p>I've received <strong>{$price}</strong> for your extensions" . (!empty($bk['ext_colours']) ? ' (' . htmlspecialchars($bk['ext_colours']) . ')' : '') . ".</p>
            <p>See you on <strong>{$when}</strong>. Booking " . htmlspecialchars($bk['booking_ref']) . ".</p>", "Extensions paid: {$price}"));
    } catch (Throwable $e) { error_log('emailExtensionsPaid client: ' . $e->getMessage()); }
    try {
        sendMail(SITE_EMAIL, 'Extensions paid (' . $how . '): ' . $price . ' · ' . $bk['c_name'], emailWrapper("
            <h2>Extensions paid</h2>
            <p><strong>" . htmlspecialchars($bk['c_name']) . "</strong> paid <strong>{$price}</strong> by {$how} for their extensions
            (" . htmlspecialchars((string)($bk['ext_colours'] ?? '')) . ") for {$when}.</p>
            <p><a href='" . ADMIN_URL . "/bookings/{$bk['id']}' style='background:#7A0050;color:#fff;padding:12px 24px;text-decoration:none;border-radius:6px;display:inline-block'>View booking</a></p>"));
    } catch (Throwable $e) { error_log('emailExtensionsPaid owner: ' . $e->getMessage()); }
}
