<?php
// ============================================================
// BraidedbyAGB — Website visitors (owner-approved 9 Dec 2026,
// docs/mockups/2026-12-visitors-card.png)
// FILE: /includes/visits.php
//
// Our own simple counting, shown on the admin dashboard. One row per public
// page view, keyed by a DAILY hash of IP + browser (the raw IP is never
// stored, and the hash cannot be linked across days). No extra cookies:
// the source of a booking comes from the existing PHP session.
// Robots and the owner's own browsing (logged-in admin) are not counted.
// Never breaks a page: every failure is swallowed.
// ============================================================

const VISIT_SOURCE_LABELS = [
    'instagram'   => 'Instagram',
    'google'      => 'Google',
    'google_ad'   => 'Google ad',
    'facebook_ad' => 'Facebook ad',
    'facebook'    => 'Facebook',
    'tiktok'      => 'TikTok',
    'direct'      => 'Typed in / other',
];

function visitIsBot(string $ua): bool {
    return $ua === '' || (bool) preg_match(
        '/bot|crawl|spider|slurp|preview|externalhit|externalagent|whatsapp|curl|wget|python|httpclient|headless|lighthouse|pingdom|uptime|monitor|scanner|java\/|go-http|okhttp|axios|node-fetch|semrush|ahrefs|petal|bytespider/i',
        $ua);
}

/** Where this page view came from: a VISIT_SOURCE_LABELS key, or 'internal'. */
function visitClassify(array $get, string $referer, string $ownHost): string {
    $src  = strtolower(trim((string) ($get['utm_source'] ?? '')));
    $med  = strtolower(trim((string) ($get['utm_medium'] ?? '')));
    $paid = in_array($med, ['paid', 'cpc', 'ppc', 'paid_social', 'paidsocial', 'ads', 'ad'], true);
    if ($src !== '') {
        if (preg_match('/^(fb|facebook|meta)/', $src)) return $paid ? 'facebook_ad' : 'facebook';
        if (preg_match('/^(ig|instagram)/', $src))     return $paid ? 'facebook_ad' : 'instagram';
        if (str_starts_with($src, 'google'))            return $paid ? 'google_ad' : 'google';
        if (str_contains($src, 'tiktok'))               return 'tiktok';
    }
    if (!empty($get['gclid']) || !empty($get['gbraid']) || !empty($get['wbraid'])) return 'google_ad';

    $host = strtolower((string) parse_url($referer, PHP_URL_HOST));
    if ($host === '') return 'direct';
    $ownHost = strtolower(preg_replace('/^www\./', '', $ownHost));
    $bare    = preg_replace('/^www\./', '', $host);
    if ($ownHost !== '' && $bare === $ownHost) return 'internal';
    if (str_contains($host, 'instagram.'))                                        return 'instagram';
    if (preg_match('/(^|\.)(facebook\.com|fb\.com|fb\.me|messenger\.com)$/', $host)) return 'facebook';
    if (preg_match('/(^|\.)google\./', $host))                                     return 'google';
    if (str_contains($host, 'tiktok.'))                                            return 'tiktok';
    return 'direct';
}

function visitSalt(PDO $db): string {
    $s = getSetting('visit_salt', '');
    if ($s === '') {
        $s = bin2hex(random_bytes(16));
        $db->prepare("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('visit_salt', ?)")->execute([$s]);
        $s = getSetting('visit_salt', $s);
    }
    return $s;
}

/** Record this public page view. Called once from includes/gtag.php. */
function visitLog(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') return;
        if (!empty($_SESSION['admin_id'])) return;                 // the owner's own browsing
        $ua = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 400);
        if (visitIsBot($ua)) return;

        $db   = getDB();
        $ip   = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $hash = substr(hash('sha256', visitSalt($db) . '|' . date('Y-m-d') . '|' . $ip . '|' . $ua), 0, 16);
        $path = strtolower(rtrim((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH), '/'));
        $path = substr($path === '' ? '/' : $path, 0, 190);
        $src  = visitClassify($_GET, (string) ($_SERVER['HTTP_REFERER'] ?? ''), (string) ($_SERVER['HTTP_HOST'] ?? ''));

        if ($src === 'internal' || $src === 'direct') {
            // Same person moving around (or coming back) today keeps the source they first came from.
            $st = $db->prepare("SELECT source FROM site_visits WHERE visitor_hash = ? AND visited_on = CURDATE() ORDER BY id LIMIT 1");
            $st->execute([$hash]);
            $prev = $st->fetchColumn();
            $src  = ($prev !== false) ? (string) $prev : 'direct';
        }
        // For crediting a booking to its source (last real source seen in this session).
        if ($src !== 'direct' || empty($_SESSION['visit_src'])) $_SESSION['visit_src'] = $src;

        $db->prepare("INSERT INTO site_visits (visited_on, visited_at, visitor_hash, path, source) VALUES (CURDATE(), NOW(), ?, ?, ?)")
           ->execute([$hash, $path, $src]);

        if (mt_rand(1, 500) === 1) {
            $db->exec("DELETE FROM site_visits WHERE visited_on < DATE_SUB(CURDATE(), INTERVAL 400 DAY)");
        }
    } catch (Throwable $e) {
        // Counting must never affect the page.
    }
}

/** Store where the client came from on bookings they just made (public booking API). */
function visitTagBookings(PDO $db, array $bookingIds): void {
    try {
        $src = (string) ($_SESSION['visit_src'] ?? 'direct');
        if (!isset(VISIT_SOURCE_LABELS[$src])) $src = 'direct';
        $st = $db->prepare("UPDATE bookings SET visit_source = ? WHERE id = ?");
        foreach ($bookingIds as $id) $st->execute([$src, (int) $id]);
    } catch (Throwable $e) {
        error_log('visitTagBookings: ' . $e->getMessage());
    }
}

function visitPageLabel(string $path): string {
    $map = ['/' => 'Home', '/booking' => 'Booking page', '/services' => 'Services', '/gallery' => 'Gallery',
            '/shop' => 'Shop', '/academy' => 'Academy', '/about' => 'About', '/contact' => 'Contact',
            '/policies' => 'Policies', '/custom-request' => 'Custom request', '/cart' => 'Cart', '/checkout' => 'Checkout'];
    if (isset($map[$path])) return $map[$path];
    if (str_starts_with($path, '/service')) return 'A service page';
    if (str_starts_with($path, '/product')) return 'A product page';
    if (str_starts_with($path, '/course'))  return 'A course page';
    return $path;
}

/**
 * Figures for the dashboard card. $days = 1 (today), 7 or 30.
 * "Visitors" = people per day, added up over the period.
 */
function visitStats(PDO $db, int $days): array {
    $days = in_array($days, [1, 7, 30], true) ? $days : 7;
    $from     = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
    $prevFrom = date('Y-m-d', strtotime('-' . (2 * $days - 1) . ' days'));
    $people   = "COUNT(DISTINCT visitor_hash, visited_on)";

    $q = $db->prepare("SELECT {$people} FROM site_visits WHERE visited_on >= ?");
    $q->execute([$from]);
    $visitors = (int) $q->fetchColumn();

    $q = $db->prepare("SELECT {$people} FROM site_visits WHERE visited_on >= ? AND visited_on < ?");
    $q->execute([$prevFrom, $from]);
    $prev = (int) $q->fetchColumn();

    $q = $db->prepare("SELECT {$people} FROM site_visits WHERE visited_on >= ? AND path = '/booking'");
    $q->execute([$from]);
    $bookingViewers = (int) $q->fetchColumn();

    // Each person-day counts once, under the source of their first page view that day.
    $q = $db->prepare("SELECT v.source, COUNT(*) n FROM site_visits v
                       JOIN (SELECT MIN(id) id FROM site_visits WHERE visited_on >= ? GROUP BY visitor_hash, visited_on) f ON f.id = v.id
                       GROUP BY v.source");
    $q->execute([$from]);
    $sources = [];
    foreach ($q->fetchAll() as $r) {
        $k = isset(VISIT_SOURCE_LABELS[$r['source']]) ? $r['source'] : 'direct';
        $sources[$k] = ($sources[$k] ?? 0) + (int) $r['n'];
    }

    // Paid bookings clients made themselves ON THE WEBSITE in the period. Only the
    // online checkout sets cart_group_ref, so bookings the owner entered (admin or
    // app, including older ones made before admin_created existed) are never counted.
    // One checkout = one booking (several appointments in one checkout count once).
    // Counted from the day visitor counting started, so it matches the visitor
    // figures beside it (owner, 12 Dec 2026: the 30-day figure looked far too high).
    $countFrom = $from;
    $first = $db->query("SELECT MIN(visited_on) FROM site_visits")->fetchColumn();
    if ($first && $first > $countFrom) $countFrom = $first;
    $q = $db->prepare("SELECT COALESCE(MIN(visit_source), '') src, 1 n FROM bookings
                       WHERE deposit_paid = 1 AND admin_created = 0 AND cart_group_ref IS NOT NULL
                         AND status NOT IN ('cancelled','rejected') AND created_at >= ?
                       GROUP BY cart_group_ref");
    $q->execute([$countFrom . ' 00:00:00']);
    $booked = 0; $bookedBy = [];
    foreach ($q->fetchAll() as $r) {
        $booked += (int) $r['n'];
        if ($r['src'] !== '') $bookedBy[$r['src']] = ($bookedBy[$r['src']] ?? 0) + (int) $r['n'];
    }

    $q = $db->prepare("SELECT path, {$people} n FROM site_visits
                       WHERE visited_on >= ? AND path NOT LIKE '/booking/%' AND path NOT LIKE '/pay%'
                       GROUP BY path ORDER BY n DESC LIMIT 3");
    $q->execute([$from]);
    $pages = $q->fetchAll();

    arsort($sources);
    return compact('days', 'visitors', 'prev', 'bookingViewers', 'sources', 'booked', 'bookedBy', 'pages');
}
