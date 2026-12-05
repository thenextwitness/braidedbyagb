<?php
// ============================================================
// BraidedbyAGB — Core Helper Functions
// FILE: /includes/helpers.php
// ============================================================

// ── Session ──────────────────────────────────────────────
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// ── Security ──────────────────────────────────────────────
function sanitize(string $input): string {
    return htmlspecialchars(strip_tags(trim($input)), ENT_QUOTES, 'UTF-8');
}

function sanitizeEmail(string $email): string {
    return filter_var(trim($email), FILTER_SANITIZE_EMAIL);
}

function validateEmail(string $email): bool {
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

function verifyRecaptcha(string $token): bool {
    if (empty($token)) return false;
    $response = @file_get_contents('https://www.google.com/recaptcha/api/siteverify?' . http_build_query([
        'secret'   => RECAPTCHA_SECRET_KEY,
        'response' => $token,
        'remoteip' => $_SERVER['REMOTE_ADDR'] ?? '',
    ]));
    if (!$response) return false;
    $data = json_decode($response, true);
    if (empty($data['success'])) return false;
    // v3 returns a score (0.0–1.0); require 0.5+ to block bots
    if (isset($data['score'])) return $data['score'] >= 0.5;
    return true;
}

function generateToken(int $length = 64): string {
    return bin2hex(random_bytes($length / 2));
}

function generateBookingRef(): string {
    $year = date('Y');
    $db   = getDB();
    // Use MAX(id) not COUNT(*) to avoid collisions after deletions
    $stmt = $db->query("SELECT COALESCE(MAX(id),0) FROM bookings");
    $next = (int)$stmt->fetchColumn() + 1;
    // Add microsecond suffix to guarantee uniqueness under concurrency
    $suffix = substr(str_replace('.', '', microtime(true)), -3);
    return 'AGB' . $year . str_pad($next, 5, '0', STR_PAD_LEFT) . $suffix;
}

function generateOrderRef(): string {
    $db   = getDB();
    $stmt = $db->query("SELECT COUNT(*) FROM orders");
    $count = (int)$stmt->fetchColumn() + 1;
    return 'AGB-ORD-' . str_pad($count, 4, '0', STR_PAD_LEFT);
}

function csrfToken(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = generateToken(32);
    }
    return $_SESSION['csrf_token'];
}

function verifyCsrf(string $token): bool {
    return isset($_SESSION['csrf_token']) &&
           hash_equals($_SESSION['csrf_token'], $token);
}

// ── Formatting ────────────────────────────────────────────
function formatPrice(float $amount, string $currency = '£'): string {
    return $currency . number_format($amount, 2);
}

function formatDate(string $date, string $format = 'l, j F Y'): string {
    // Use createFromFormat so we never rely on strtotime's timezone-ambiguous
    // handling of bare ISO date strings.  MySQL DATE columns always return
    // 'YYYY-MM-DD'; DATETIME columns return 'YYYY-MM-DD HH:MM:SS' — handle both.
    $dt = DateTime::createFromFormat('Y-m-d H:i:s', $date)
       ?: DateTime::createFromFormat('Y-m-d', substr($date, 0, 10));
    return $dt ? $dt->format($format) : $date;
}

function formatTime(string $time): string {
    return date('g:i A', strtotime($time));
}

function formatDuration(int $minutes): string {
    if ($minutes <= 0) return '0m';
    $h = intdiv($minutes, 60);
    $m = $minutes % 60;
    if ($h === 0) return $m . 'm';
    if ($m === 0) return $h . 'h';
    return $h . 'h ' . $m . 'm';
}

/** Web address for a service name ("Boho braids" -> "boho-braids"), unique in services. */
function uniqueServiceSlug(PDO $db, string $name, int $exceptId = 0): string {
    $t = html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $t = str_replace(["\u{2019}", "\u{2018}", "'", '&'], ['', '', '', ' and '], $t);
    $base = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(trim($t))), '-') ?: 'service';
    $q = $db->prepare("SELECT COUNT(*) FROM services WHERE slug = ? AND id <> ?");
    $slug = $base; $n = 2;
    while (true) {
        $q->execute([$slug, $exceptId]);
        if (!(int)$q->fetchColumn()) return $slug;
        $slug = $base . '-' . $n++;
    }
}

/** Current address of a live service whose OLD address was $slug (service_slug_redirects), or null. */
function serviceSlugRedirect(PDO $db, string $slug): ?string {
    if ($slug === '') return null;
    try {
        $q = $db->prepare("SELECT s.slug FROM service_slug_redirects r JOIN services s ON s.id = r.service_id
                           WHERE r.old_slug = ? AND s.is_active = 1 LIMIT 1");
        $q->execute([$slug]);
        $to = $q->fetchColumn();
        return ($to !== false && $to !== $slug) ? (string)$to : null;
    } catch (Throwable $e) { return null; }   // table not created yet
}

/** SQL for a service's photo: its own, else the newest active Gallery photo tagged to it. */
function serviceImageSql(string $alias = 's'): string {
    return "COALESCE(NULLIF({$alias}.image_url, ''), (SELECT g.image_url FROM gallery_images g
             WHERE g.service_id = {$alias}.id AND g.is_active = 1 AND g.image_url <> ''
             ORDER BY g.display_order ASC, g.id DESC LIMIT 1))";
}

function slugify(string $text): string {
    $text = strtolower(trim($text));
    $text = preg_replace('/[^a-z0-9\s-]/', '', $text);
    $text = preg_replace('/[\s-]+/', '-', $text);
    return trim($text, '-');
}

// ── Response helpers ──────────────────────────────────────
function jsonResponse(array $data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

function redirect(string $url): void {
    header('Location: ' . $url);
    exit;
}

// ── Settings ──────────────────────────────────────────────
function getSetting(string $key, string $default = ''): string {
    static $cache = [];
    if (!isset($cache[$key])) {
        $db   = getDB();
        $stmt = $db->prepare("SELECT setting_value FROM settings WHERE setting_key = ?");
        $stmt->execute([$key]);
        $row  = $stmt->fetch();
        $cache[$key] = $row ? (string)$row['setting_value'] : $default;
    }
    return $cache[$key];
}

// ── Business WhatsApp / phone number ──────────────────────
// ONE source of truth: the `whatsapp_number` setting (Admin → Settings). Every
// page, link and email reads it through these helpers, so changing the number
// never needs a code change. Emails use {{WA_*}} placeholders, swapped in by
// sendMail() via waApplyTokens().
const WA_DEFAULT_NUMBER = '07312017135';

/** UK local form, digits only: 07312017135 */
function waNumberLocal(): string {
    // Never fail: if settings can't be read (DB down, offline page), use the default.
    try { $raw = preg_replace('/\D/', '', getSetting('whatsapp_number', WA_DEFAULT_NUMBER)); }
    catch (Throwable $e) { $raw = WA_DEFAULT_NUMBER; }
    if ($raw === '') $raw = WA_DEFAULT_NUMBER;
    if (strncmp($raw, '44', 2) === 0)      $raw = '0' . substr($raw, 2);
    elseif ($raw[0] !== '0')               $raw = '0' . $raw;
    return $raw;
}
/** International form for wa.me / tel: 447312017135 */
function waNumberIntl(): string   { return '44' . substr(waNumberLocal(), 1); }
/** Human form: 07312 017135 */
function waNumberDisplay(): string {
    $l = waNumberLocal();
    return strlen($l) === 11 ? substr($l, 0, 5) . ' ' . substr($l, 5) : $l;
}
/** https://wa.me/447312017135 (optionally with a prefilled message) */
function waUrl(string $text = ''): string {
    return 'https://wa.me/' . waNumberIntl() . ($text !== '' ? '?text=' . rawurlencode($text) : '');
}
/** Swap {{WA_URL}} / {{WA_INTL}} / {{WA_LOCAL}} / {{WA_DISPLAY}} for the live number. */
function waApplyTokens(string $s): string {
    if (strpos($s, '{{WA_') === false) return $s;
    return strtr($s, [
        '{{WA_URL}}'     => waUrl(),
        '{{WA_INTL}}'    => waNumberIntl(),
        '{{WA_LOCAL}}'   => waNumberLocal(),
        '{{WA_DISPLAY}}' => waNumberDisplay(),
    ]);
}

/**
 * Multi-stylist mode (Admin → Settings). OFF by default: one booking per time
 * slot, and the stylist team, assignments, payouts and stylist portal are
 * hidden everywhere. Data is kept; switching it on restores everything.
 */
function multiStylistEnabled(): bool {
    try { return getSetting('multi_stylist_enabled', '0') === '1'; }
    catch (Throwable $e) { return false; }
}

// ── Service categories ─────────────────────────────────────
// The ordered category list is ONE setting (service_categories, one per line),
// edited in Admin → Services. Booking + services pages group by it.
const SERVICE_CATEGORIES_DEFAULT = ['Locs', 'Braids', 'Cornrows', 'Twists', 'Extensions', 'Other'];

function serviceCategories(): array {
    try { $raw = getSetting('service_categories', ''); } catch (Throwable $e) { $raw = ''; }
    $list = array_values(array_unique(array_filter(array_map('trim', preg_split('/[
]+/', $raw)))));
    return $list ?: SERVICE_CATEGORIES_DEFAULT;
}

/**
 * Group service rows by category in the configured order. A blank category
 * files under "Other"; a category not in the list keeps its own name and goes
 * last. Empty categories are dropped. Returns [categoryName => [services...]].
 */
function groupServicesByCategory(array $services): array {
    $order = serviceCategories();
    $groups = array_fill_keys($order, []);
    foreach ($services as $svc) {
        $cat = trim((string)($svc['category'] ?? ''));
        if ($cat === '') $cat = 'Other';
        foreach ($order as $o) { if (strcasecmp($o, $cat) === 0) { $cat = $o; break; } }
        $groups[$cat][] = $svc;
    }
    return array_filter($groups);
}

// ── Permanently delete a service (web admin + app share this) ──
// Returns null on success, or the reason it was refused. Rules: the service must
// already be hidden (so a save can never delete a live service) and must have no
// bookings (their history needs it). Variants, add-ons, product links and
// availability rows go with it (ON DELETE CASCADE); gallery photos and reviews
// are kept, just unlinked.
function deleteServicePermanently(PDO $db, int $id): ?string {
    $q = $db->prepare("SELECT is_active FROM services WHERE id=?"); $q->execute([$id]);
    $isActive = $q->fetchColumn();
    if ($isActive === false)   return 'That service no longer exists.';
    if ((int)$isActive === 1)  return 'Hide the service first, then delete it permanently.';
    $q = $db->prepare("SELECT COUNT(*) FROM bookings WHERE service_id=?"); $q->execute([$id]);
    if ((int)$q->fetchColumn() > 0) return 'This service has bookings, so it is kept for their history. It stays hidden from the website.';
    try {
        $db->beginTransaction();
        $db->prepare("UPDATE reviews SET service_id=NULL WHERE service_id=?")->execute([$id]);
        $db->prepare("UPDATE gallery_images SET service_id=NULL WHERE service_id=?")->execute([$id]);
        $db->prepare("DELETE FROM service_variants WHERE service_id=?")->execute([$id]);
        $db->prepare("DELETE FROM services WHERE id=?")->execute([$id]);
        $db->commit();
    } catch (PDOException $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('deleteServicePermanently(' . $id . '): ' . $e->getMessage());
        return 'Not deleted: something else still uses this service. It stays hidden.';
    }
    return null;
}

// ── Server-side prices (anti-tampering) ───────────────────
// Checkout pages send their totals so the Stripe Payment Element can show the
// amount, but money is NEVER taken from what the browser claims: cart-intent and
// order-intent re-price every item here from the database and refuse requests
// whose numbers don't match.

/**
 * Authoritative price of ONE booking cart item. Mirrors the booking page:
 * base (the chosen option's price, else the service's "from" price) + that
 * service's active add-ons + its linked pipeline products. Deposit uses the
 * page's exact rounding (Math.round(total × pct/100 × 100) / 100).
 * Returns ['total','deposit','products' => [productId => price]] or null when the
 * item points at something not bookable (unknown/inactive service, option,
 * add-on or product) — i.e. a stale or tampered request.
 */
function serverBookingItemPrice(PDO $db, array $it): ?array {
    $sid = (int)($it['service_id'] ?? 0);
    $q = $db->prepare("SELECT price_from FROM services WHERE id = ? AND is_active = 1");
    $q->execute([$sid]);
    $svc = $q->fetch();
    if (!$svc) return null;
    $total = (float)$svc['price_from'];

    if (!empty($it['variant_id'])) {
        $q = $db->prepare("SELECT price FROM service_variants WHERE id = ? AND service_id = ?");
        $q->execute([(int)$it['variant_id'], $sid]);
        $v = $q->fetch();
        if (!$v) return null;
        $total = (float)$v['price'];
    }

    $addonIds = array_values(array_unique(array_filter(array_map('intval', (array)($it['addons'] ?? [])))));
    if ($addonIds) {
        $in = implode(',', array_fill(0, count($addonIds), '?'));
        $q = $db->prepare("SELECT price FROM service_addons WHERE is_active = 1 AND service_id = ? AND id IN ($in)");
        $q->execute(array_merge([$sid], $addonIds));
        $rows = $q->fetchAll(PDO::FETCH_COLUMN);
        if (count($rows) !== count($addonIds)) return null;   // an add-on that isn't this service's
        foreach ($rows as $p) $total += (float)$p;
    }

    $products = [];
    foreach ((array)($it['pipeline_products'] ?? []) as $p) {
        $pid = (int)(is_array($p) ? ($p['id'] ?? 0) : $p);
        if ($pid <= 0 || isset($products[$pid])) continue;
        $q = $db->prepare("SELECT p.price FROM service_product_links spl
                           JOIN products p ON p.id = spl.product_id
                           WHERE spl.service_id = ? AND spl.product_id = ? AND spl.is_active = 1 AND p.is_active = 1");
        $q->execute([$sid, $pid]);
        $price = $q->fetchColumn();
        if ($price === false) return null;                    // not offered with this service
        $products[$pid] = (float)$price;
        $total += (float)$price;
    }

    // Two days in a row for a long style: a fixed fee, part of the price (so it
    // is in the deposit too). Only valid for a style longer than the normal day.
    $twoDayFee = 0.0;
    if (!empty($it['two_day'])) {
        $q = $db->prepare("SELECT COALESCE(NULLIF(sv.duration_mins,0), NULLIF(s.duration_mins,0), 60)
                           FROM services s LEFT JOIN service_variants sv ON sv.id = ? AND sv.service_id = s.id WHERE s.id = ?");
        $q->execute([!empty($it['variant_id']) ? (int)$it['variant_id'] : null, $sid]);
        if (!isLongDuration((int)$q->fetchColumn())) return null;   // two days only for long styles
        $twoDayFee = twoDayFee();
        $total += $twoDayFee;
    }

    $pct     = (int)getSetting('deposit_percent', '30');
    $deposit = round($total * ($pct / 100) * 100) / 100;
    return ['total' => round($total, 2), 'deposit' => $deposit, 'products' => $products, 'two_day_fee' => $twoDayFee];
}

/** Shop unit price (products.price), or null if the product isn't on sale. */
function serverProductPrice(PDO $db, int $productId, ?int $variantId = null): ?float {
    $q = $db->prepare("SELECT price FROM products WHERE id = ? AND is_active = 1");
    $q->execute([$productId]);
    $price = $q->fetchColumn();
    if ($price === false) return null;
    if ($variantId) {
        $v = $db->prepare("SELECT 1 FROM product_variants WHERE id = ? AND product_id = ?");
        $v->execute([$variantId, $productId]);
        if (!$v->fetchColumn()) return null;                  // colour doesn't belong to it
    }
    return (float)$price;
}

// ── Rebooking ──────────────────────────────────────────────
/**
 * "Book again" link for a past booking: opens /booking/{service} with the same
 * variant and add-ons already chosen. Returns '' if the service is no longer
 * offered. $absolute = full URL (for emails).
 */
function rebookUrl(PDO $db, int $bookingId, bool $absolute = false): string {
    $q = $db->prepare("SELECT b.variant_id, s.slug FROM bookings b JOIN services s ON s.id = b.service_id
                       WHERE b.id = ? AND s.is_active = 1");
    $q->execute([$bookingId]);
    $row = $q->fetch();
    if (!$row || $row['slug'] === '') return '';
    $a = $db->prepare("SELECT ba.addon_id FROM booking_addons ba JOIN service_addons sa ON sa.id = ba.addon_id
                       WHERE ba.booking_id = ? AND sa.is_active = 1");
    $a->execute([$bookingId]);
    $addons = array_map('intval', $a->fetchAll(PDO::FETCH_COLUMN));
    $params = [];
    if (!empty($row['variant_id'])) $params['variant'] = (int)$row['variant_id'];
    if ($addons)                    $params['addons']  = implode(',', $addons);
    $path = '/booking/' . rawurlencode($row['slug']) . ($params ? '?' . http_build_query($params) : '');
    return $absolute ? rtrim(SITE_URL, '/') . $path : $path;
}

/**
 * WhatsApp link to a CLIENT's number with a ready-typed message. Accepts
 * 07…, +44 7…, 44 7…, with spaces or dashes. Returns '' if there's no usable number.
 */
function waClientLink(?string $phone, string $text = ''): string {
    $d = preg_replace('/\D+/', '', (string)$phone);
    if ($d === '') return '';
    if (str_starts_with($d, '00')) $d = substr($d, 2);
    if (str_starts_with($d, '0'))  $d = '44' . substr($d, 1);
    elseif (!str_starts_with($d, '44') && strlen($d) === 10) $d = '44' . $d;   // 7xxxxxxxxx
    return 'https://wa.me/' . $d . ($text !== '' ? '?text=' . rawurlencode($text) : '');
}

/** The business's Google review link (Settings → Follow-ups), or '' if not set / not a web link. */
function googleReviewUrl(): string {
    $u = trim((string)getSetting('google_review_url', ''));
    return preg_match('#^https://#i', $u) ? $u : '';
}

/** Social pages that are set in Settings → Social: [['label','url','colour','icon'], …] in a fixed order. */
function socialLinks(): array {
    $out = [];
    foreach ([['Instagram', 'instagram_url', '#800080', '📷'], ['TikTok', 'tiktok_url', '#1A0014', '🎵'], ['Facebook', 'facebook_url', '#4B0082', '📘']] as [$label, $key, $colour, $icon]) {
        $u = trim((string)getSetting($key, $key === 'instagram_url' ? 'https://instagram.com/BraidedbyAGB' : ''));
        if (preg_match('#^https?://#i', $u)) $out[] = ['label' => $label, 'url' => $u, 'colour' => $colour, 'icon' => $icon];
    }
    return $out;
}

// ── Follow-ups ─────────────────────────────────────────────
// Default aftercare tips; the owner can replace them in Settings → Follow-ups (one per line).
const AFTERCARE_TIPS_DEFAULT = "Sleep with a satin bonnet or scarf, or on a satin pillowcase, to keep your braids neat.\n"
    . "Keep your scalp moisturised with a light oil or braid spray, focusing on the parting.\n"
    . "Avoid heavy products that build up; a gentle cleanse every 1–2 weeks is plenty.\n"
    . "Don't pull or retie too tightly: if anything feels sore or itchy, message us.\n"
    . "Most styles last 4–8 weeks. Leaving them in much longer can strain your hair.";

// ── Aftercare tips by style (owner-approved 24 Nov 2026,
//    docs/mockups/2026-11-aftercare-by-style.png) ─────────────
// The thank-you email only gives the tips for the style the client had:
// the service's own tips (services.aftercare) if set, else its category's
// (Settings → Follow-ups, setting aftercare_tips_by_category = JSON
// {category: "tip\ntip"}). An empty box means no tips section.
const AFTERCARE_DEFAULTS = [
    'braids' => "Sleep in a satin bonnet or scarf, or on a satin pillowcase, to keep your braids neat and frizz-free.\n"
              . "Keep your scalp moisturised with a light oil or braid spray, focusing on the partings.\n"
              . "Cleanse your scalp every 1–2 weeks with diluted shampoo, then let your braids dry fully.\n"
              . "Avoid tight high buns or ponytails for the first few days.\n"
              . "Take them out within 6–8 weeks to protect your edges and natural hair.",
    'locs'   => "Cover your locs with a satin bonnet or durag at night to keep lint out and your retwist neat.\n"
              . "Use light, water-based products. Heavy creams and wax build up inside locs.\n"
              . "Wash every 1–2 weeks with a residue-free shampoo, and dry your locs completely.\n"
              . "Try not to twist your roots between visits, as it can thin them.\n"
              . "Book your next retwist in 4–6 weeks.",
    'twists' => "Sleep in a satin bonnet or scarf to keep your twists neat and frizz-free.\n"
              . "Lightly moisturise your twists with a leave-in or light oil a few times a week.\n"
              . "Cleanse your scalp gently every 1–2 weeks, and let your twists dry fully.\n"
              . "If an end starts to unravel, twist it back gently rather than pulling.\n"
              . "Take them out within 4–6 weeks to protect your natural hair.",
    'cornrows' => "Wear a satin scarf or durag at night to keep your cornrows neat.\n"
              . "Use a light oil on your scalp and avoid heavy gels that build up.\n"
              . "Keep them as dry as you can, and dry them fully after washing.\n"
              . "Take them out within 2–4 weeks to protect your edges and natural hair.",
    'wash'   => "Sleep on satin, or in a satin bonnet, to keep the moisture in.\n"
              . "Keep heat styling to a minimum, and use a heat protectant when you do.\n"
              . "Moisturise your hair every few days with a water-based leave-in.\n"
              . "Book a wash or treatment every 2–4 weeks to keep your hair healthy.",
];
/** Which care group a category or service name belongs to ('' = none). */
function aftercareGroup(string $text): string {
    $t = mb_strtolower(str_replace(['’', '‘'], "'", $text));
    if (str_contains($t, 'loc'))     return 'locs';
    if (str_contains($t, 'twist'))   return 'twists';
    if (str_contains($t, 'cornrow')) return 'cornrows';
    if (str_contains($t, "men's braid") || str_contains($t, 'mens braid')) return 'cornrows';
    if (str_contains($t, 'braid'))   return 'braids';
    if (str_contains($t, 'wash') || str_contains($t, 'treatment')) return 'wash';
    return '';
}

/** Tips per category, in category order: [category => text]. Saved boxes win, even when empty. */
function aftercareCategoryTips(): array {
    $saved = json_decode((string)getSetting('aftercare_tips_by_category', ''), true);
    if (!is_array($saved)) $saved = [];
    $out = [];
    foreach (serviceCategories() as $cat) {
        $out[$cat] = array_key_exists($cat, $saved) ? (string)$saved[$cat] : (AFTERCARE_DEFAULTS[aftercareGroup($cat)] ?? '');
    }
    foreach ($saved as $cat => $txt) if (!array_key_exists($cat, $out)) $out[$cat] = (string)$txt;
    return $out;
}

/**
 * The aftercare for one service: ['noun' => 'braids'|'locs'|…|'hair', 'tips' => [lines]].
 * $service needs name, category and aftercare.
 */
function aftercareTipsFor(array $service): array {
    $own = trim((string)($service['aftercare'] ?? ''));
    $cat = trim((string)($service['category'] ?? '')) ?: 'Other';
    if ($own !== '') {
        $text = $own;
    } else {
        $all  = aftercareCategoryTips();
        $text = $all[$cat] ?? (AFTERCARE_DEFAULTS[aftercareGroup($cat)] ?? '');
    }
    $tips = array_values(array_filter(array_map('trim', preg_split('/\R/', html_entity_decode($text, ENT_QUOTES, 'UTF-8')))));
    $group = aftercareGroup((string)($service['name'] ?? '')) ?: aftercareGroup($cat);
    $noun  = ['braids' => 'braids', 'locs' => 'locs', 'twists' => 'twists', 'cornrows' => 'cornrows'][$group] ?? 'hair';
    return ['noun' => $noun, 'tips' => $tips];
}


/**
 * The rebook follow-up for one booking — the ONE place the rule lives (admin
 * page, app API and the rebook-reminder cron all agree through it).
 * Returns:
 *   'mode'    'custom' (owner picked a date) | 'auto' | 'off' (owner turned it off) | 'never' (service/default = 0)
 *   'date'    Y-m-d the reminder is due, or null
 *   'weeks'   the automatic interval in weeks (service's, else the default)
 *   'source'  'service' | 'default' — where the automatic interval came from
 *   'suggested' Y-m-d of the automatic date (null if weeks = 0)
 *   'sent_at' when the reminder went out, or null
 */
function rebookPlan(PDO $db, int $bookingId): ?array {
    $q = $db->prepare("SELECT b.booked_date, b.rebook_on, b.rebook_off, b.rebook_reminder_sent_at, s.rebook_weeks
                       FROM bookings b JOIN services s ON s.id = b.service_id WHERE b.id = ?");
    $q->execute([$bookingId]);
    $r = $q->fetch();
    if (!$r) return null;
    $def    = max(0, min(52, (int)getSetting('rebook_default_weeks', '6')));
    $source = ($r['rebook_weeks'] === null || $r['rebook_weeks'] === '') ? 'default' : 'service';
    $weeks  = $source === 'service' ? max(0, min(52, (int)$r['rebook_weeks'])) : $def;
    $suggested = $weeks > 0 ? date('Y-m-d', strtotime($r['booked_date'] . " +{$weeks} weeks")) : null;
    if ((int)($r['rebook_off'] ?? 0) === 1) { $mode = 'off';    $date = null; }
    elseif (!empty($r['rebook_on']))        { $mode = 'custom'; $date = $r['rebook_on']; }
    elseif ($weeks > 0)                     { $mode = 'auto';   $date = $suggested; }
    else                                    { $mode = 'never';  $date = null; }
    return ['mode' => $mode, 'date' => $date, 'weeks' => $weeks, 'source' => $source,
            'suggested' => $suggested, 'sent_at' => $r['rebook_reminder_sent_at'] ?: null];
}

/**
 * Save the owner's choice for a booking's rebook follow-up.
 * $mode: 'auto' (use the suggestion), 'custom' (with $date Y-m-d, today or later), 'off'.
 * Returns null on success or the reason it was refused.
 */
function setRebookPlan(PDO $db, int $bookingId, string $mode, ?string $date = null): ?string {
    if ($mode === 'custom') {
        if (!$date || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) return 'Pick a valid date.';
        if ($date < date('Y-m-d')) return 'The follow-up date must be today or later.';
        if ($date > date('Y-m-d', strtotime('+1 year'))) return 'Pick a date within the next year.';
        $db->prepare("UPDATE bookings SET rebook_on = ?, rebook_off = 0, rebook_reminder_sent_at = NULL WHERE id = ?")->execute([$date, $bookingId]);
    } elseif ($mode === 'auto') {
        $db->prepare("UPDATE bookings SET rebook_on = NULL, rebook_off = 0 WHERE id = ?")->execute([$bookingId]);
    } elseif ($mode === 'off') {
        $db->prepare("UPDATE bookings SET rebook_on = NULL, rebook_off = 1 WHERE id = ?")->execute([$bookingId]);
    } else {
        return 'Unknown choice.';
    }
    return null;
}

function setSetting(string $key, string $value): void {
    $db   = getDB();
    $stmt = $db->prepare("
        INSERT INTO settings (setting_key, setting_value)
        VALUES (?, ?)
        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
    ");
    $stmt->execute([$key, $value]);
}

// ── Booking helpers ───────────────────────────────────────
function calculateDeposit(float $total): float {
    $pct = (float)getSetting('deposit_percent', '30');
    return round($total * ($pct / 100), 2);
}

function calculateRemainingBalance(float $total, float $deposit): float {
    return round($total - $deposit, 2);
}

/**
 * salonAddress — the public salon address, shown across the site.
 * Editable via the `business_address` setting; falls back to the studio address.
 */
/**
 * The business email as a link that spam bots can't harvest (owner-approved
 * 25 Nov 2026, docs/mockups/2026-11-email-protect.png). The page only holds
 * the two halves reversed; a tiny script (printed once) rebuilds the real
 * mailto: link in the visitor's browser, so people see and click the address
 * exactly as before. Without JavaScript it reads "Email us" and links to /contact.
 */
function protectedEmailLink(string $email = 'hello@braidedbyagb.co.uk'): string {
    static $scriptDone = false;
    [$u, $d] = array_pad(explode('@', $email, 2), 2, '');
    $html = '<a href="/contact" class="js-em" data-u="' . htmlspecialchars(strrev($u), ENT_QUOTES, 'UTF-8')
          . '" data-d="' . htmlspecialchars(strrev($d), ENT_QUOTES, 'UTF-8') . '">Email us</a>';
    if (!$scriptDone) {
        $scriptDone = true;
        $html .= '<script>(function(){function r(s){return s.split("").reverse().join("")}'
               . 'function go(){document.querySelectorAll("a.js-em").forEach(function(a){'
               . 'var e=r(a.getAttribute("data-u")||"")+String.fromCharCode(64)+r(a.getAttribute("data-d")||"");'
               . 'a.href="mai"+"lto:"+e;a.textContent=e;a.classList.remove("js-em")})}'
               . 'if(document.readyState==="loading")document.addEventListener("DOMContentLoaded",go);else go()})();</script>';
    }
    return $html;
}

// ── Monthly money target (owner-approved 5 Dec 2026,
//    docs/mockups/2026-12-monthly-targets.png) ─────────────────
// Setting monthly_target_YYYY-MM holds a month's target; monthly_target_default
// is the last one set, used for months that have none ('' = no target).

/** The target (£) for a month ('Y-m'), or null when there is none. */
function monthlyTarget(string $ym): ?float {
    $v = getSetting('monthly_target_' . $ym, '__none__');
    if ($v === '__none__') $v = getSetting('monthly_target_default', '');
    $v = trim((string)$v);
    return ($v !== '' && is_numeric($v) && (float)$v > 0) ? round((float)$v, 2) : null;
}

/** Save the target for a month (and as the default for later months). null/0 = none. */
function setMonthlyTarget(string $ym, ?float $amount): void {
    $v = ($amount !== null && $amount > 0) ? (string)round($amount, 2) : '';
    setSetting('monthly_target_' . $ym, $v);
    setSetting('monthly_target_default', $v);
}

/**
 * Progress towards a month's target. Counts the full price of PAID bookings
 * (deposit paid, or completed) for appointments in that month; cancelled,
 * rejected, no-show, late-cancelled and incomplete bookings don't count.
 * Returns null when the month has no target.
 */
function monthlyTargetProgress(PDO $db, ?string $ym = null): ?array {
    $ym     = $ym ?: date('Y-m');
    $target = monthlyTarget($ym);
    if ($target === null) return null;
    $start = $ym . '-01';
    $end   = date('Y-m-t', strtotime($start));
    $q = $db->prepare("
        SELECT COALESCE(SUM(total_price),0) AS booked,
               COALESCE(SUM(CASE WHEN status = 'completed' THEN total_price ELSE 0 END),0) AS earned
        FROM bookings
        WHERE booked_date BETWEEN ? AND ?
          AND status NOT IN ('cancelled','rejected','no_show','late_cancelled','incomplete')
          AND (deposit_paid = 1 OR status = 'completed')");
    $q->execute([$start, $end]);
    $r = $q->fetch(PDO::FETCH_ASSOC) ?: ['booked' => 0, 'earned' => 0];
    $booked = round((float)$r['booked'], 2);
    $earned = round((float)$r['earned'], 2);
    $toGo   = max(0, round($target - $booked, 2));
    $today  = date('Y-m-d');
    if ($today < $start)    $daysLeft = (int)date('t', strtotime($start));
    elseif ($today > $end)  $daysLeft = 0;
    else                    $daysLeft = (int)((strtotime($end) - strtotime($today)) / 86400) + 1;
    $weeks  = max(1, $daysLeft / 7);
    return [
        'ym'        => $ym,
        'month'     => date('F', strtotime($start)),
        'target'    => $target,
        'booked'    => $booked,
        'earned'    => $earned,
        'to_come'   => max(0, round($booked - $earned, 2)),
        'to_go'     => $toGo,
        'pct'       => $target > 0 ? min(100, (int)floor($booked / $target * 100)) : 0,
        'days_left' => $daysLeft,
        'per_week'  => $daysLeft > 0 ? round($toGo / $weeks, 0) : 0,
        'hit'       => $booked >= $target,
    ];
}

/** One line for the admin's new-booking emails ('' when no target). */
function monthlyTargetEmailLine(?string $ym = null): string {
    try {
        $p = monthlyTargetProgress(getDB(), $ym);
    } catch (Throwable $e) { return ''; }
    if (!$p) return '';
    $m = htmlspecialchars($p['month'], ENT_QUOTES, 'UTF-8');
    if ($p['hit']) {
        return '<div style="background:linear-gradient(135deg,#4B0082,#800080);color:#fff;border-radius:10px;padding:12px 14px;margin:16px 0;text-align:center;font-size:14px">'
             . '🎉 <strong style="color:#D4AF37">Target hit!</strong> ' . formatPrice($p['booked']) . ' booked for ' . $m . '. Everything after this is extra.</div>';
    }
    return '<div style="border-left:4px solid #D4AF37;background:#F9EEF9;border-radius:6px;padding:10px 14px;margin:16px 0;font-size:14px">'
         . '🎯 <strong>' . formatPrice($p['to_go']) . ' to go</strong> for ' . $m . ' (' . formatPrice($p['booked']) . ' of ' . formatPrice($p['target']) . ').</div>';
}

function salonAddress(): string {
    $a = trim(getSetting('business_address', ''));
    return $a !== '' ? $a : 'Unit 4, Selnews Business Centre, Peabody Road, Farnborough, GU14 6GX';
}

/**
 * decrementProductStock — reduce stock for a purchased line item.
 *
 * Stock lives only on product_variants.stock_qty, so it must be decremented by
 * the specific variant id. Passing a variant id targets exactly that variant.
 * When no variant is recorded (variant_id NULL) we fall back to the product,
 * which is only unambiguous for single-variant products — a customer always
 * picks a variant for a multi-variant product, so NULL never occurs there.
 *
 * @param int      $productId Product id (fallback target when $variantId is null)
 * @param int|null $variantId Chosen variant id, or null
 * @param int      $qty       Quantity purchased
 */
function decrementProductStock(PDO $db, int $productId, ?int $variantId, int $qty): void {
    if ($qty < 1) return;
    if ($variantId) {
        $db->prepare("UPDATE product_variants SET stock_qty = GREATEST(0, stock_qty - ?) WHERE id = ?")
           ->execute([$qty, $variantId]);
    } elseif ($only = stockVariantFor($db, $productId, null)) {
        // No colour/size chosen: only safe when the product has exactly one variant
        // (it used to take the quantity off EVERY variant of the product).
        $db->prepare("UPDATE product_variants SET stock_qty = GREATEST(0, stock_qty - ?) WHERE id = ?")
           ->execute([$qty, $only]);
    }
}

/**
 * isSlotAvailable — duration-aware overlap check.
 *
 * Returns false if:
 *  - The date is fully blocked in availability
 *  - The specific time_slot is blocked in availability
 *  - Any existing booking's window overlaps [date+time, date+time+newDurMins)
 *
 * @param string $date        'Y-m-d'
 * @param string $time        'H:i' or 'H:i:s'
 * @param int    $newDurMins  Duration of the NEW booking (defaults to 60 if 0)
 */
// isSlotAvailable() now lives in includes/scheduling.php (the single source of
// truth for availability), which is required at the foot of this file. It keeps
// the same signature plus an optional 4th arg to exclude a booking (reschedule).

// ── Pipeline helpers ──────────────────────────────────────
function getLinkedProducts(int $serviceId): array {
    $db   = getDB();
    $stmt = $db->prepare("
        SELECT p.*, spl.display_label, spl.display_order,
               pv.colour, pv.stock_qty, pv.id as variant_id
        FROM service_product_links spl
        JOIN products p ON p.id = spl.product_id
        LEFT JOIN product_variants pv ON pv.product_id = p.id
        WHERE spl.service_id = ?
          AND spl.is_active = 1
          AND p.is_active = 1
        ORDER BY spl.display_order ASC
    ");
    $stmt->execute([$serviceId]);
    return $stmt->fetchAll();
}

// ── Review helpers ────────────────────────────────────────
function getAverageRating(?int $serviceId = null, ?int $productId = null): array {
    $db   = getDB();
    $where = "status = 'approved'";
    $params = [];
    if ($serviceId)  { $where .= " AND service_id = ?"; $params[] = $serviceId; }
    if ($productId)  { $where .= " AND product_id = ?"; $params[] = $productId; }
    $stmt = $db->prepare("
        SELECT AVG(rating) as avg, COUNT(*) as total
        FROM reviews WHERE $where
    ");
    $stmt->execute($params);
    $row = $stmt->fetch();
    return [
        'average' => round((float)($row['avg'] ?? 0), 1),
        'total'   => (int)($row['total'] ?? 0),
    ];
}

function renderStars(float $rating, bool $showNumber = true): string {
    $html = '<span class="star-rating" aria-label="' . $rating . ' out of 5 stars">';
    for ($i = 1; $i <= 5; $i++) {
        $class = $i <= round($rating) ? 'star' : 'star empty';
        $html .= '<span class="' . $class . '">★</span>';
    }
    $html .= '</span>';
    if ($showNumber) {
        $html .= ' <span class="rating-number">' . number_format($rating, 1) . '</span>';
    }
    return $html;
}

// ── Loyalty helpers ───────────────────────────────────────

/**
 * Adjust a customer's loyalty points and log the transaction.
 * $delta: positive = add, negative = remove.
 */
function adjustLoyaltyPoints(int $customerId, int $delta, string $type, string $description, ?int $bookingId = null): void {
    $db = getDB();
    // Update balance (floor at 0)
    $db->prepare("
        UPDATE customers
        SET loyalty_points = GREATEST(0, loyalty_points + ?)
        WHERE id = ?
    ")->execute([$delta, $customerId]);
    // Log transaction
    $db->prepare("
        INSERT INTO loyalty_transactions (customer_id, booking_id, type, points, description)
        VALUES (?, ?, ?, ?, ?)
    ")->execute([$customerId, $bookingId, $type, $delta, $description]);
}

/**
 * Award loyalty points when a booking is marked completed.
 * Rate: 1 point per £1 (configurable via loyalty_earn_rate setting).
 */
function awardLoyaltyPoints(int $bookingId): void {
    if (!getSetting('loyalty_enabled', '1')) return;

    $db   = getDB();
    $stmt = $db->prepare("SELECT customer_id, total_price FROM bookings WHERE id=?");
    $stmt->execute([$bookingId]);
    $bk = $stmt->fetch();
    if (!$bk) return;

    $rate   = max(1, (int)getSetting('loyalty_earn_rate', '1'));
    $points = (int)floor((float)$bk['total_price'] * $rate);
    if ($points <= 0) return;

    adjustLoyaltyPoints(
        (int)$bk['customer_id'],
        $points,
        'earn',
        'Booking completed',
        $bookingId
    );
}

// ── Customer identity ─────────────────────────────────────

/**
 * Find an existing customer by email, or create one, and return the id.
 *
 * This is the ONE place a customer row is created or refreshed from a public
 * or admin form. It replaces eight near-identical copies that each carried
 * the same bugs:
 *
 *  1. lastInsertId() is NOT reset by the UPDATE branch of ON DUPLICATE KEY
 *     UPDATE, so for a returning customer it returned whatever the previous
 *     INSERT on that connection returned. Inside the cart transaction — which
 *     inserts bookings and payments on the same connection — that could attach
 *     a booking to the WRONG client. `id = LAST_INSERT_ID(id)` makes the update
 *     branch publish the existing row's id, so the value is always correct.
 *
 *  2. `email_optin = VALUES(email_optin)` silently re-subscribed anyone who had
 *     opted out, every single time they booked. Opt-out is now sticky: LEAST()
 *     lets a customer opt OUT here but never back IN. Re-subscribing must be a
 *     deliberate act on the account profile, not a side effect of booking.
 *
 *  3. `name`/`phone` were overwritten unconditionally, so a form that omitted
 *     the phone erased a good stored number. Empty values are now ignored.
 *
 * Returns 0 only when no usable email was supplied.
 */
function findOrCreateCustomer(PDO $db, string $name, string $email, ?string $phone = null, ?int $optin = null): int {
    $email = strtolower(trim($email));
    if ($email === '') return 0;

    $name  = trim($name);
    $phone = $phone !== null ? trim($phone) : '';

    // Email offers consent: 1 = allowed, 0 = turned off, NULL = never asked.
    // $optin NULL (admin/app/review creating a client) never changes it and a
    // new client starts as "not asked" — it used to default to 1 (allowed),
    // marking clients as agreeing to offers they were never asked about.
    // A client's own choice when booking: a "not asked" client takes it; an
    // existing choice can only go DOWN (opt-out is sticky; opting back in is a
    // deliberate act in their account or a recorded agreement in the admin).
    // email_optin_changed_at is assigned BEFORE email_optin so it compares
    // against the old value.
    $db->prepare("
        INSERT INTO customers (name, email, phone, email_optin, email_optin_changed_at, email_optin_source)
        VALUES (?, ?, ?, ?, IF(? IS NULL, NULL, NOW()), IF(? IS NULL, NULL, 'booking'))
        ON DUPLICATE KEY UPDATE
            id          = LAST_INSERT_ID(id),
            name        = IF(VALUES(name)  <> '', VALUES(name),  name),
            phone       = IF(VALUES(phone) <> '', VALUES(phone), phone),
            email_optin_changed_at = IF(VALUES(email_optin) IS NOT NULL
                                        AND (email_optin IS NULL OR VALUES(email_optin) < email_optin), NOW(), email_optin_changed_at),
            email_optin_source     = IF(VALUES(email_optin) IS NOT NULL
                                        AND (email_optin IS NULL OR VALUES(email_optin) < email_optin), 'booking', email_optin_source),
            email_optin = CASE WHEN VALUES(email_optin) IS NULL THEN email_optin
                               WHEN email_optin IS NULL THEN VALUES(email_optin)
                               ELSE LEAST(email_optin, VALUES(email_optin)) END
    ")->execute([$name, $email, ($phone !== '' ? $phone : null), $optin, $optin, $optin]);

    return (int)$db->lastInsertId();
}

/** True if this customer has been blocked from booking. */
function isCustomerBlocked(PDO $db, int $customerId): bool {
    if ($customerId <= 0) return false;
    $s = $db->prepare("SELECT is_blocked FROM customers WHERE id=?");
    $s->execute([$customerId]);
    return (bool)$s->fetchColumn();
}

// ── Accounting helpers ────────────────────────────────────

/**
 * Create a journal entry with one or more debit/credit lines.
 * $lines: [['account_code' => '5100', 'debit' => 50.00, 'credit' => 0, 'memo' => ''], ...]
 *
 * Every account code is resolved BEFORE anything is written. An unknown code
 * used to be skipped silently (`continue`), which wrote a header plus the
 * remaining lines — that is exactly how every cash-completed booking came to
 * post an entry missing its debit leg, against the un-seeded code '1010'. A
 * silently dropped line is worse than a loud failure, so an unknown code now
 * throws and nothing is written.
 *
 * @throws RuntimeException if any account_code does not exist.
 */
function createJournalEntry(string $date, string $description, string $source, ?int $sourceId, array $lines, string $reference = ''): int {
    $db = getDB();

    // Resolve first — write only once every line is known to be postable.
    $acctStmt = $db->prepare("SELECT id FROM accounts WHERE code=? LIMIT 1");
    $resolved = [];
    foreach ($lines as $line) {
        $code = (string)($line['account_code'] ?? '');
        $acctStmt->execute([$code]);
        $accountId = (int)($acctStmt->fetchColumn() ?: 0);
        if (!$accountId) {
            throw new RuntimeException(
                "createJournalEntry: unknown account code '{$code}' — entry refused ({$description})"
            );
        }
        $resolved[] = [
            $accountId,
            round((float)($line['debit']  ?? 0), 2),
            round((float)($line['credit'] ?? 0), 2),
            $line['memo'] ?? '',
        ];
    }

    // Refuse an unbalanced entry outright. Double-entry only holds if debits
    // equal credits; a mismatch means a caller built the lines wrong, and a
    // silently unbalanced ledger is far worse than a loud failure. (The old
    // booking-completion journals that debited the un-seeded '1010' were exactly
    // this: they dropped a leg and left the books out by the deposit amount.)
    $totalDebit = $totalCredit = 0.0;
    foreach ($resolved as [$aid, $debit, $credit]) { $totalDebit += $debit; $totalCredit += $credit; }
    if (abs($totalDebit - $totalCredit) > 0.005) {
        throw new RuntimeException(sprintf(
            'createJournalEntry: unbalanced entry (DR %.2f ≠ CR %.2f) — refused (%s)',
            $totalDebit, $totalCredit, $description
        ));
    }

    $db->prepare("
        INSERT INTO journal_entries (entry_date, description, reference, source, source_id)
        VALUES (?, ?, ?, ?, ?)
    ")->execute([$date, $description, $reference, $source, $sourceId]);
    $entryId = (int)$db->lastInsertId();

    $lineStmt = $db->prepare("
        INSERT INTO journal_entry_lines (journal_entry_id, account_id, debit, credit, memo)
        VALUES (?, ?, ?, ?, ?)
    ");
    foreach ($resolved as [$accountId, $debit, $credit, $memo]) {
        $lineStmt->execute([$entryId, $accountId, $debit, $credit, $memo]);
    }
    return $entryId;
}

/**
 * Create the journal entry for a logged expense.
 * DR 5100 Business Expenses / CR the account it was paid from (default 1020 Bank).
 */
function journalExpense(int $expenseId, float $amount, string $date, string $description, string $paidFromCode = '1020'): void {
    createJournalEntry($date, $description, 'expense', $expenseId, [
        ['account_code' => '5100',        'debit' => $amount, 'credit' => 0,       'memo' => $description],
        ['account_code' => $paidFromCode, 'debit' => 0,       'credit' => $amount, 'memo' => 'Paid from ' . $paidFromCode],
    ]);
}

/**
 * Create the journal entry for an owner draw.
 * DR 5200 Owner's Draw / CR 1020 Bank Account
 */
function journalOwnerDraw(int $drawId, float $amount, string $date): void {
    createJournalEntry($date, "Owner's draw", 'owner_draw', $drawId, [
        ['account_code' => '5200', 'debit' => $amount, 'credit' => 0,       'memo' => "Owner's draw"],
        ['account_code' => '1020', 'debit' => 0,       'credit' => $amount, 'memo' => 'Cash/Bank'],
    ]);
}

// ── Admin session helpers live in includes/auth.php ───────
// requireAdmin() and isAdmin() are defined there to avoid
// redeclaration when auth.php is included on admin pages.

// ── Image helper ──────────────────────────────────────────
// The file's real content decides what it is: the browser/app's declared type
// and file name are never trusted (a script labelled "image/jpeg" used to be
// saved with its own .php extension). The extension is always set here from
// the detected image type, so an upload can never become runnable code.
function uploadImage(array $file, string $folder): string|false {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) return false;
    if (!is_uploaded_file($file['tmp_name'] ?? '')) return false;
    if ($file['size'] > 5 * 1024 * 1024) return false;  // 5MB limit

    $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    $info  = @getimagesize($file['tmp_name']);
    if (!$info || !isset($types[$info[2]])) return false;

    $folder   = preg_replace('/[^a-z0-9_-]/', '', strtolower($folder));
    $filename = generateToken(16) . '.' . $types[$info[2]];
    $root     = __DIR__ . '/../uploads/';
    $dir      = $root . $folder . '/';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    // Belt and braces: nothing under /uploads may run as a script.
    if (!is_file($root . '.htaccess')) {
        @file_put_contents($root . '.htaccess', "# Written by uploadImage(): uploads are data, never code.\n"
            . "<FilesMatch \"\\.(php[0-9]?|phtml|phar|pl|py|cgi|sh)$\">\n  Require all denied\n</FilesMatch>\n");
    }

    $dest = $dir . $filename;
    if (move_uploaded_file($file['tmp_name'], $dest)) {
        return '/uploads/' . $folder . '/' . $filename;
    }
    return false;
}

// ── Scheduling / availability (single source of truth) ────
// Defines isSlotAvailable() (+ the capacity-aware slot helpers). Loaded here so
// every entry point that already requires helpers.php gets it with no extra
// require. Placed after helpers' own functions (getSetting etc.) are defined.
require_once __DIR__ . '/scheduling.php';

// ── Booking lifecycle (status → money + loyalty) ──────────
// Loaded here, at the foot of helpers, so every entry point that already
// requires helpers.php gets onBookingStatusChanged()/journalBookingDeposit()
// with no extra require and no risk of a page missing one. Placed last so all
// the helpers it depends on (createJournalEntry, loyalty) are already defined.
require_once __DIR__ . '/bookings.php';

// ── "AGB bring your bestie" referrals (rewards follow booking statuses) ──
require_once __DIR__ . '/referrals.php';

// ── Finance: shop/travel/product ledger syncs, refunds, expenses, reports ──
require_once __DIR__ . '/finance.php';

// ── Batch messages to clients (email + WhatsApp queue) ──
require_once __DIR__ . '/messaging.php';

// ── Deleting a client / removing their personal details ──
require_once __DIR__ . '/clients.php';
