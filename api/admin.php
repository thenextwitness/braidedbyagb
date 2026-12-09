<?php
// ============================================================
// BraidedbyAGB — Protected Admin REST API
// FILE: /api/admin.php
// Used by the Android admin app (Kotlin + Retrofit2)
// Auth: Authorization: Bearer <JWT>
// ============================================================
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

// ── Token helpers (DB-backed, no external library) ────────
define('TOKEN_TTL', 30 * 86400); // 30 days

function issueToken(int $adminId): string {
    $db    = getDB();
    $token = bin2hex(random_bytes(32)); // 64-char hex
    $exp   = date('Y-m-d H:i:s', time() + TOKEN_TTL);
    // Ensure admin_tokens table exists (safe no-op if already created)
    $db->exec("CREATE TABLE IF NOT EXISTS admin_tokens (
        id         INT AUTO_INCREMENT PRIMARY KEY,
        admin_id   INT NOT NULL,
        token      VARCHAR(64) NOT NULL UNIQUE,
        expires_at DATETIME NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )");
    // Clean up expired tokens for this admin
    $db->prepare("DELETE FROM admin_tokens WHERE admin_id=? AND expires_at < NOW()")->execute([$adminId]);
    $db->prepare("INSERT INTO admin_tokens (admin_id, token, expires_at) VALUES (?,?,?)")->execute([$adminId, $token, $exp]);
    return $token;
}

function requireAuth(): int {
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+(.+)$/i', $header, $m)) {
        http_response_code(401);
        echo json_encode(['error' => 'Unauthorised']);
        exit;
    }
    $token = trim($m[1]);
    $db    = getDB();
    $stmt  = $db->prepare("SELECT admin_id FROM admin_tokens WHERE token=? AND expires_at > NOW() LIMIT 1");
    $stmt->execute([$token]);
    $row = $stmt->fetch();
    if (!$row) {
        http_response_code(401);
        echo json_encode(['error' => 'Invalid or expired token']);
        exit;
    }
    return (int)$row['admin_id'];
}

// ── Global error handler ──────────────────────────────────
set_exception_handler(function(Throwable $e) {
    error_log('Admin API fatal: ' . $e->getMessage());
    if (!headers_sent()) header('Content-Type: application/json');
    http_response_code(500);
    echo json_encode(['error' => 'Server error']);
    exit;
});

$endpoint = sanitize($_GET['endpoint'] ?? '');
$id       = (int)($_GET['id']       ?? 0);
$action   = sanitize($_GET['action'] ?? '');
$method   = $_SERVER['REQUEST_METHOD'];
$body     = json_decode(file_get_contents('php://input'), true) ?? [];

switch ($endpoint) {

    // ── AUTH ─────────────────────────────────────────────────
    // POST /api/admin/auth  { "email": "...", "password": "..." }
    case 'auth':
        if ($method !== 'POST') { http_response_code(405); echo json_encode(['error' => 'Method not allowed']); exit; }
        $email    = sanitize($body['email']    ?? '');
        $password = $body['password'] ?? '';
        if (!$email || !$password) { http_response_code(400); echo json_encode(['error' => 'Missing credentials']); exit; }
        $db   = getDB();
        $stmt = $db->prepare("SELECT id, email, password_hash, login_attempts, locked_until FROM admin_users WHERE email=? LIMIT 1");
        $stmt->execute([$email]);
        $admin = $stmt->fetch();
        if (!$admin) { http_response_code(401); echo json_encode(['error' => 'Invalid credentials']); exit; }
        // Lockout check
        if ($admin['locked_until'] && strtotime($admin['locked_until']) > time()) {
            http_response_code(429); echo json_encode(['error' => 'Account locked. Try again later.']); exit;
        }
        if (!password_verify($password, $admin['password_hash'])) {
            $attempts = (int)$admin['login_attempts'] + 1;
            $lock     = $attempts >= 5 ? date('Y-m-d H:i:s', time() + 900) : null;
            $db->prepare("UPDATE admin_users SET login_attempts=?, locked_until=? WHERE id=?")->execute([$attempts, $lock, $admin['id']]);
            http_response_code(401); echo json_encode(['error' => 'Invalid credentials']); exit;
        }
        $db->prepare("UPDATE admin_users SET login_attempts=0, locked_until=NULL, last_login=NOW() WHERE id=?")->execute([$admin['id']]);
        echo json_encode(['token' => issueToken((int)$admin['id']), 'expires_in' => TOKEN_TTL]);
        exit;

    // ── DASHBOARD ────────────────────────────────────────────
    // GET /api/admin/dashboard
    case 'dashboard':
        requireAuth();
        $db = getDB();
        $pending   = (int)$db->query("SELECT COUNT(*) FROM bookings WHERE status='pending'")->fetchColumn();
        $today     = date('Y-m-d');
        $todayBks  = $db->prepare(
            "SELECT b.id, b.booking_ref, b.booked_date, b.booked_time, b.status,
                    b.total_price, b.deposit_amount, b.deposit_paid,
                    b.payment_method, b.receipt_url,
                    c.name  AS c_name,  c.email AS c_email, c.phone AS c_phone,
                    s.name  AS s_name,  sv.variant_name
             FROM bookings b
             JOIN customers c       ON c.id  = b.customer_id
             JOIN services  s       ON s.id  = b.service_id
             LEFT JOIN service_variants sv ON sv.id = b.variant_id
             WHERE b.booked_date = ? AND b.status != 'cancelled'
             ORDER BY b.booked_time"
        );
        $todayBks->execute([$today]);
        $todayBookings = $todayBks->fetchAll();
        $weekStart = date('Y-m-d', strtotime('monday this week'));
        $weekEnd   = date('Y-m-d', strtotime('sunday this week'));
        $stmt = $db->prepare("SELECT COALESCE(SUM(total_price),0) FROM bookings WHERE booked_date BETWEEN ? AND ? AND status='completed'");
        $stmt->execute([$weekStart, $weekEnd]);
        $weekRev = (float)$stmt->fetchColumn();
        $upcoming = $db->prepare("SELECT COUNT(*) FROM bookings WHERE booked_date > ? AND status='confirmed'");
        $upcoming->execute([$today]);
        echo json_encode([
            'pending_count'    => $pending,
            'today_bookings'   => $todayBookings,
            'week_revenue'     => $weekRev,
            'upcoming_count'   => (int)$upcoming->fetchColumn(),
        ]);
        exit;

    // ── BOOKINGS ─────────────────────────────────────────────
    // GET  /api/admin/bookings[?status=&q=&page=]
    // GET  /api/admin/bookings/{id}
    // POST /api/admin/bookings/{id}/status  { "status": "confirmed" }
    // POST /api/admin/bookings/{id}/deposit
    case 'bookings':
        requireAuth();
        $db = getDB();

        if ($method === 'GET' && !$id) {
            // List
            $status = sanitize($_GET['status'] ?? '');
            $q      = sanitize($_GET['q']      ?? '');
            $page   = max(1, (int)($_GET['page'] ?? 1));
            $per    = 20;
            $offset = ($page - 1) * $per;
            $where  = ['1=1']; $params = [];
            if ($status && in_array($status, ['pending','confirmed','completed','cancelled','no_show','late_cancelled'])) {
                $where[] = 'b.status=?'; $params[] = $status;
            }
            if ($q) {
                $where[] = '(c.name LIKE ? OR c.email LIKE ? OR b.booking_ref LIKE ?)';
                $like = '%' . $q . '%'; $params = array_merge($params, [$like, $like, $like]);
            }
            $wc    = implode(' AND ', $where);
            $cstmt = $db->prepare("SELECT COUNT(*) FROM bookings b JOIN customers c ON c.id=b.customer_id WHERE $wc");
            $cstmt->execute($params);
            $total = (int)$cstmt->fetchColumn();
            $stmt  = $db->prepare("SELECT b.*, c.name as c_name, c.email as c_email, c.phone as c_phone,
                                          s.name as s_name, sv.variant_name
                                   FROM bookings b
                                   JOIN customers c ON c.id=b.customer_id
                                   JOIN services  s ON s.id=b.service_id
                                   LEFT JOIN service_variants sv ON sv.id=b.variant_id
                                   WHERE $wc ORDER BY b.booked_date DESC, b.booked_time DESC
                                   LIMIT $per OFFSET $offset");
            $stmt->execute($params);
            echo json_encode(['bookings' => $stmt->fetchAll(), 'total' => $total, 'page' => $page, 'per_page' => $per]);
            exit;
        }

        if ($method === 'GET' && $id) {
            // Detail — include custom_style_name so mobile app can display it
            $stmt = $db->prepare("SELECT b.*, c.name as c_name, c.email as c_email, c.phone as c_phone,
                                         s.name as s_name, s.duration_mins as service_duration_mins, sv.variant_name,
                                         COALESCE(b.custom_style_name, '') as custom_style_name,
                                         COALESCE(b.custom_style_desc,  '') as custom_style_desc
                                  FROM bookings b JOIN customers c ON c.id=b.customer_id JOIN services s ON s.id=b.service_id
                                  LEFT JOIN service_variants sv ON sv.id=b.variant_id WHERE b.id=?");
            $stmt->execute([$id]);
            $bk = $stmt->fetch();
            if (!$bk) { http_response_code(404); echo json_encode(['error' => 'Not found']); exit; }
            $astmt = $db->prepare("SELECT ba.*, sa.name FROM booking_addons ba JOIN service_addons sa ON sa.id=ba.addon_id WHERE ba.booking_id=?");
            $astmt->execute([$id]); $bk['addons'] = $astmt->fetchAll();
            $pstmt = $db->prepare("SELECT * FROM payments WHERE booking_id=? ORDER BY created_at DESC");
            $pstmt->execute([$id]); $bk['payments'] = $pstmt->fetchAll();
            // Rebook follow-up (same rules as the web page: rebookPlan()).
            if ($bk['status'] === 'completed') {
                $bk['rebook'] = rebookPlan($db, (int)$id);
                $bk['rebook']['book_again_url'] = rebookUrl($db, (int)$id, true) ?: rtrim(SITE_URL, '/') . '/booking';
            }
            echo json_encode($bk);
            exit;
        }

        if ($method === 'POST' && $id && $action === 'status') {
            $newStatus = sanitize($body['status'] ?? '');
            if (!in_array($newStatus, ['pending','confirmed','completed','cancelled','no_show','late_cancelled','incomplete'])) {
                http_response_code(400); echo json_encode(['error' => 'Invalid status']); exit;
            }
            $db->prepare("UPDATE bookings SET status=? WHERE id=?")->execute([$newStatus, $id]);

            // Money + loyalty side-effects (recognise/reverse revenue, forfeit
            // deposit, award/reverse loyalty) run through the one canonical hook
            // so this path and the web admin path can never drift apart again.
            try { onBookingStatusChanged($db, (int)$id, $newStatus); }
            catch (Throwable $e) { error_log('onBookingStatusChanged (api status): '.$e->getMessage()); }

            // ── CONFIRMED: send approval email ────────────────────────
            if ($newStatus === 'confirmed') {
                try {
                    require_once __DIR__ . '/../includes/mailer.php';
                    $bk = $db->query("SELECT b.*, s.name as s_name, c.name as c_name, c.email as c_email FROM bookings b JOIN services s ON s.id=b.service_id JOIN customers c ON c.id=b.customer_id WHERE b.id=$id")->fetch();
                    if ($bk) emailBookingApproved($bk, ['name' => $bk['c_name'], 'email' => $bk['c_email']], ['name' => $bk['s_name']]);
                } catch (Throwable $e) { error_log('confirm email: ' . $e->getMessage()); }
            }

            // ── CANCELLED / NO-SHOW: auto-archive + notify client ────
            if (in_array($newStatus, ['cancelled', 'no_show', 'late_cancelled'])) {
                try { $db->prepare("UPDATE bookings SET is_archived=1 WHERE id=?")->execute([$id]); } catch (Throwable $e) {}
                // Notify the client that their booking was cancelled (only for explicit cancel — not no_show)
                if ($newStatus === 'cancelled' || $newStatus === 'late_cancelled') {
                    try {
                        require_once __DIR__ . '/../includes/mailer.php';
                        $bk = $db->query("SELECT b.*, s.name as s_name, c.name as c_name, c.email as c_email FROM bookings b JOIN services s ON s.id=b.service_id JOIN customers c ON c.id=b.customer_id WHERE b.id=$id")->fetch();
                        if ($bk && !empty($bk['c_email'])) {
                            $reason = $newStatus === 'late_cancelled'
                                ? 'Cancelled within 48 hours of the appointment — deposit forfeited per our cancellation policy.'
                                : '';
                            emailBookingRejected(
                                $bk,
                                ['name' => $bk['c_name'], 'email' => $bk['c_email']],
                                ['name' => $bk['s_name']],
                                $reason
                            );
                        }
                    } catch (Throwable $e) { error_log('Cancel email: ' . $e->getMessage()); }
                }
            }

            echo json_encode(['success' => true]);
            exit;
        }

        if ($method === 'POST' && $id && $action === 'reschedule') {
            $newDate    = sanitize($body['date'] ?? '');
            $newTime    = sanitize($body['time'] ?? '');
            $newDurMins = isset($body['duration_mins']) ? max(1, (int)$body['duration_mins']) : null;
            if (!$newDate || !$newTime || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $newDate) || !preg_match('/^\d{2}:\d{2}/', $newTime)) {
                http_response_code(400); echo json_encode(['error' => 'Invalid date or time']); exit;
            }
            $newTime = substr($newTime, 0, 5) . ':00'; // normalise to HH:MM:SS
            // Duration-aware clash check (overlap-only, excludes this booking),
            // via the consolidated scheduling primitives. This booking's duration
            // prefers the admin override, then its stored/variant/service value.
            $newStart = strtotime($newDate . ' ' . $newTime);
            $thisBk = $db->prepare(
                "SELECT COALESCE(NULLIF(?,0), NULLIF(b.duration_mins,0), NULLIF(sv.duration_mins,0), NULLIF(s.duration_mins,0), 60) AS dur
                 FROM bookings b JOIN services s ON s.id=b.service_id LEFT JOIN service_variants sv ON sv.id=b.variant_id
                 WHERE b.id=?"
            );
            $thisBk->execute([$newDurMins, $id]);
            $thisDur = (int)($thisBk->fetchColumn() ?: 60);

            if (!withinBusinessHours($newTime, $thisDur)) {
                http_response_code(409); echo json_encode(['error' => outsideHoursMessage()]); exit;
            }
            // Two-day appointment: day 2 moves with it (next day, same start) and must be free too.
            $hasDay2 = $db->prepare("SELECT day2_date FROM bookings WHERE id=?");
            $hasDay2->execute([$id]);
            $newDay2 = $hasDay2->fetchColumn() ? date('Y-m-d', strtotime($newDate . ' +1 day')) : null;
            foreach (array_filter([$newDate, $newDay2]) as $chkDate) {
                if ($why = rescheduleClash($chkDate, $newTime, $thisDur, (int)$id)) {
                    http_response_code(409);
                    echo json_encode(['error' => $why . ' (' . $chkDate . ') Choose another time.']);
                    exit;
                }
            }
            if ($newDurMins !== null) {
                $db->prepare("UPDATE bookings SET booked_date=?, booked_time=?, duration_mins=?, day2_date=?, day2_time=? WHERE id=?")
                   ->execute([$newDate, $newTime, $newDurMins, $newDay2, $newDay2 ? $newTime : null, $id]);
            } else {
                $db->prepare("UPDATE bookings SET booked_date=?, booked_time=?, day2_date=?, day2_time=? WHERE id=?")
                   ->execute([$newDate, $newTime, $newDay2, $newDay2 ? $newTime : null, $id]);
            }
            try {
                require_once __DIR__ . '/../includes/mailer.php';
                $bk = $db->query("SELECT b.*, s.name as s_name, c.name as c_name, c.email as c_email FROM bookings b JOIN services s ON s.id=b.service_id JOIN customers c ON c.id=b.customer_id WHERE b.id=$id")->fetch();
                if ($bk) emailBookingRescheduled($bk, ['name' => $bk['c_name'], 'email' => $bk['c_email']], ['name' => $bk['s_name']]);
            } catch (Throwable $e) { error_log('Admin API reschedule email: ' . $e->getMessage()); }
            echo json_encode(['success' => true]); exit;
        }

        if ($method === 'POST' && $id && $action === 'set_duration') {
            $mins = isset($body['duration_mins']) ? (int)$body['duration_mins'] : 0;
            if ($mins < 1) { http_response_code(400); echo json_encode(['error' => 'duration_mins must be at least 1']); exit; }
            $db->prepare("UPDATE bookings SET duration_mins=? WHERE id=?")->execute([$mins, $id]);
            // Return the computed end time for the UI to display
            $bk = $db->prepare("SELECT booked_date, booked_time FROM bookings WHERE id=?");
            $bk->execute([$id]); $bk = $bk->fetch();
            $endTime = $bk ? date('H:i', strtotime($bk['booked_date'] . ' ' . $bk['booked_time']) + $mins * 60) : null;
            echo json_encode(['success' => true, 'duration_mins' => $mins, 'end_time' => $endTime]); exit;
        }

        if ($method === 'DELETE' && $id) {
            // Only allow deleting cancelled/archived bookings with no successful payments
            $bkRow = $db->prepare("SELECT status, is_archived FROM bookings WHERE id=?");
            $bkRow->execute([$id]); $bkRow = $bkRow->fetch();
            if (!$bkRow || (!in_array($bkRow['status'], ['cancelled','rejected']) && !$bkRow['is_archived'])) {
                http_response_code(400); echo json_encode(['error' => 'Only cancelled bookings can be deleted']); exit;
            }
            $paidStmt = $db->prepare("SELECT COUNT(*) FROM payments WHERE booking_id=? AND status='succeeded'");
            $paidStmt->execute([$id]);
            if ((int)$paidStmt->fetchColumn() > 0) {
                http_response_code(400); echo json_encode(['error' => 'Cannot delete: booking has a payment record']); exit;
            }
            $db->prepare("DELETE FROM booking_addons WHERE booking_id=?")->execute([$id]);
            $db->prepare("DELETE FROM payments WHERE booking_id=?")->execute([$id]);
            $db->prepare("DELETE FROM bookings WHERE id=?")->execute([$id]);
            echo json_encode(['success' => true]); exit;
        }

        if ($method === 'POST' && $id && $action === 'deposit') {
            $db->prepare("UPDATE bookings SET deposit_paid=1 WHERE id=?")->execute([$id]);
            $db->prepare("UPDATE payments SET status='succeeded', confirmed_by='admin', confirmed_at=NOW() WHERE booking_id=? AND type='deposit'")->execute([$id]);
            $db->prepare("UPDATE bookings SET status='confirmed' WHERE id=? AND status='pending'")->execute([$id]);
            // Record the confirmed deposit as a held liability (CR 2000). Idempotent.
            try { journalBookingDeposit($db, (int)$id); }
            catch (Throwable $e) { error_log('Admin API deposit journal: ' . $e->getMessage()); }
            try {
                require_once __DIR__ . '/../includes/mailer.php';
                $bk = $db->query("SELECT b.*, s.name as s_name, c.name as c_name, c.email as c_email FROM bookings b JOIN services s ON s.id=b.service_id JOIN customers c ON c.id=b.customer_id WHERE b.id=$id")->fetch();
                if ($bk) emailBookingApproved($bk, ['name' => $bk['c_name'], 'email' => $bk['c_email']], ['name' => $bk['s_name']]);
            } catch (Throwable $e) { error_log('Admin API deposit email: ' . $e->getMessage()); }
            echo json_encode(['success' => true]);
            exit;
        }

        // ── Update admin notes ────────────────────────────────
        // ── Rebook follow-up: body {mode: auto|custom|off, rebook_on?: Y-m-d} ──
        if ($method === 'POST' && $id && $action === 'rebook') {
            $why = setRebookPlan($db, (int)$id, (string)($body['mode'] ?? ''), $body['rebook_on'] ?? null);
            if ($why) { http_response_code(400); echo json_encode(['success' => false, 'error' => $why]); exit; }
            echo json_encode(['success' => true, 'rebook' => rebookPlan($db, (int)$id)]); exit;
        }

        if ($method === 'POST' && $id && $action === 'notes') {
            $notes = trim($body['notes'] ?? '');
            $db->prepare("UPDATE bookings SET admin_notes=? WHERE id=?")->execute([$notes ?: null, $id]);
            echo json_encode(['success' => true]); exit;
        }

        // ── Regenerate payment link ───────────────────────────
        if ($method === 'POST' && $id && $action === 'payment_link') {
            $bkRow = $db->prepare("SELECT deposit_paid FROM bookings WHERE id=?");
            $bkRow->execute([$id]); $bkRow = $bkRow->fetch();
            if (!$bkRow || $bkRow['deposit_paid']) {
                http_response_code(400); echo json_encode(['error' => 'Deposit already paid — cannot generate link']); exit;
            }
            $newToken = bin2hex(random_bytes(32));
            $db->prepare("UPDATE bookings SET payment_token=? WHERE id=?")->execute([$newToken, $id]);
            echo json_encode(['success' => true, 'payment_link' => SITE_URL . '/pay?token=' . $newToken, 'token' => $newToken]); exit;
        }

        // ── Revoke payment link ───────────────────────────────
        if ($method === 'DELETE' && $id && $action === 'payment_link') {
            $db->prepare("UPDATE bookings SET payment_token=NULL WHERE id=?")->execute([$id]);
            echo json_encode(['success' => true]); exit;
        }

        // ── Stripe Terminal: create PaymentIntent ─────────────
        if ($method === 'POST' && $id && $action === 'terminal_payment') {
            if (!defined('STRIPE_SECRET_KEY') || !STRIPE_SECRET_KEY) {
                http_response_code(500); echo json_encode(['error' => 'Stripe not configured']); exit;
            }
            $type = sanitize($body['type'] ?? 'balance'); // deposit | balance | full
            $bkStmt = $db->prepare("SELECT * FROM bookings WHERE id=?");
            $bkStmt->execute([$id]); $bk = $bkStmt->fetch();
            if (!$bk) { http_response_code(404); echo json_encode(['error' => 'Booking not found']); exit; }

            $total   = (float)$bk['total_price'];
            $deposit = (float)$bk['deposit_amount'];
            $balance = round($total - $deposit, 2);
            $amount  = match($type) {
                'deposit' => $deposit,
                'full'    => $total,
                default   => $balance,
            };
            if ($amount <= 0) { http_response_code(400); echo json_encode(['error' => 'Nothing to collect']); exit; }

            $pence = (int)round($amount * 100);
            $ch = curl_init('https://api.stripe.com/v1/payment_intents');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => http_build_query([
                    'amount'                   => $pence,
                    'currency'                 => 'gbp',
                    'payment_method_types[]'   => 'card_present',
                    'capture_method'           => 'automatic',
                    'metadata[booking_id]'     => $id,
                    'metadata[booking_ref]'    => $bk['booking_ref'] ?? '',
                    'metadata[payment_type]'   => $type,
                ]),
                CURLOPT_USERPWD        => STRIPE_SECRET_KEY . ':',
                CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
            ]);
            $resp   = curl_exec($ch);
            $code   = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $pi = json_decode($resp, true);
            if ($code === 200 && isset($pi['client_secret'])) {
                echo json_encode(['client_secret' => $pi['client_secret'], 'payment_intent_id' => $pi['id'], 'amount_pence' => $pence, 'amount_gbp' => $amount, 'type' => $type]);
            } else {
                http_response_code(500); echo json_encode(['error' => $pi['error']['message'] ?? 'Failed to create payment']);
            }
            exit;
        }

        // ── Stripe Terminal: confirm payment after card tap ────
        if ($method === 'POST' && $id && $action === 'terminal_confirm') {
            if (!defined('STRIPE_SECRET_KEY') || !STRIPE_SECRET_KEY) {
                http_response_code(500); echo json_encode(['error' => 'Stripe not configured']); exit;
            }
            $piId        = sanitize($body['payment_intent_id'] ?? '');
            $type        = sanitize($body['type']             ?? 'balance');
            $amountPence = (int)($body['amount_pence']        ?? 0);
            if (!$piId) { http_response_code(400); echo json_encode(['error' => 'Payment intent ID required']); exit; }

            // Verify with Stripe that payment succeeded
            $ch = curl_init("https://api.stripe.com/v1/payment_intents/$piId");
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_USERPWD => STRIPE_SECRET_KEY . ':']);
            $resp = curl_exec($ch); curl_close($ch);
            $pi = json_decode($resp, true);
            if (!isset($pi['status']) || $pi['status'] !== 'succeeded') {
                http_response_code(400); echo json_encode(['error' => 'Payment not confirmed by Stripe (status: '.($pi['status'] ?? 'unknown').')']); exit;
            }

            // The amount is Stripe's, not the app's; the same payment is never recorded twice.
            $amountGbp = round(((int)($pi['amount_received'] ?? $pi['amount'] ?? $amountPence)) / 100, 2);
            $dup = $db->prepare("SELECT COUNT(*) FROM payments WHERE stripe_id = ?");
            $dup->execute([$piId]);
            if ((int)$dup->fetchColumn() > 0) { echo json_encode(['success' => true, 'already_recorded' => true]); exit; }

            // Record payment
            $db->prepare("INSERT INTO payments (booking_id, type, amount, currency, method, status, stripe_id, confirmed_by, confirmed_at)
                          VALUES (?,?,?,'GBP','stripe_terminal','succeeded',?,?,NOW())")
               ->execute([$id, $type, $amountGbp, $piId, 'stripe_terminal']);

            // Update booking state. Money + loyalty run through the canonical
            // hook (onBookingStatusChanged / journalBookingDeposit) so the
            // Terminal path uses the same self-healing ledger as every other
            // path — payment_method='stripe' makes the balance land in the
            // Stripe account (1000). (Edge: a bank-transfer deposit followed by
            // a Terminal balance would classify that balance under the deposit's
            // method; revenue recognition is unaffected.)
            if (in_array($type, ['deposit', 'full'])) {
                $db->prepare("UPDATE bookings SET deposit_paid=1, payment_method='stripe' WHERE id=?")->execute([$id]);
                $db->prepare("UPDATE bookings SET status='confirmed' WHERE id=? AND status='pending'")->execute([$id]);
                if ($type === 'deposit') {
                    try { journalBookingDeposit($db, (int)$id); }
                    catch (Throwable $e) { error_log('terminal deposit journal: '.$e->getMessage()); }
                }
            }
            if (in_array($type, ['balance', 'full'])) {
                $db->prepare("UPDATE bookings SET status='completed' WHERE id=?")->execute([$id]);
                try { onBookingStatusChanged($db, (int)$id, 'completed'); }
                catch (Throwable $e) { error_log('terminal completion hook: '.$e->getMessage()); }
            }
            echo json_encode(['success' => true]); exit;
        }

        // ── Create booking ────────────────────────────────────
        if ($method === 'POST' && !$id && !$action) {
            require_once __DIR__ . '/../includes/helpers.php';
            $customerMode = sanitize($body['customer_mode'] ?? 'existing');
            $customerId   = (int)($body['customer_id'] ?? 0);

            if ($customerMode === 'new') {
                $newName  = sanitize($body['new_name']  ?? '');
                $newEmail = sanitize($body['new_email'] ?? '');
                $newPhone = sanitize($body['new_phone'] ?? '');
                if (!$newName || !$newEmail) {
                    http_response_code(400); echo json_encode(['error' => 'Name and email required for new client']); exit;
                }
                // Find or create by email. NULL optin: creating a booking on a
                // client's behalf must never change their email preference.
                $customerId = findOrCreateCustomer($db, $newName, $newEmail, $newPhone);
            }
            if (!$customerId) { http_response_code(400); echo json_encode(['error' => 'Customer required']); exit; }

            $isCustomStyle   = !empty($body['is_custom_style']);
            $customStyleName = trim($body['custom_style_name'] ?? '');
            $customStyleDesc = trim($body['custom_style_desc'] ?? '');
            $serviceId       = (int)($body['service_id']  ?? 0);
            $variantId       = (int)($body['variant_id']  ?? 0) ?: null;
            $addonIds        = array_map('intval', (array)($body['addon_ids'] ?? []));
            $bookedDate      = sanitize($body['booked_date'] ?? '');
            $bookedTime      = sanitize($body['booked_time'] ?? '');
            $status          = sanitize($body['status'] ?? 'pending');
            $payMethod       = sanitize($body['payment_method'] ?? 'bank_transfer');
            $payAllowed      = sanitize($body['payment_method_allowed'] ?? 'both');
            $depositPaid     = !empty($body['deposit_paid']) ? 1 : 0;
            $clientNotes     = trim($body['client_notes'] ?? '');
            $adminNotes      = trim($body['admin_notes']  ?? '');
            $manualPrice     = (isset($body['manual_price']) && is_numeric($body['manual_price'])) ? (float)$body['manual_price'] : null;

            // ── Custom Style: resolve or auto-create the sentinel service row ──
            if ($isCustomStyle) {
                if (!$customStyleName) {
                    http_response_code(400); echo json_encode(['error' => 'Style name is required for a custom style booking']); exit;
                }
                $csRow = $db->query("SELECT id FROM services WHERE name='Custom Style' LIMIT 1")->fetch();
                if ($csRow) {
                    $serviceId = (int)$csRow['id'];
                } else {
                    $db->prepare("INSERT INTO services (name, slug, description, price_from, duration_mins, is_active, display_order) VALUES ('Custom Style','custom-style','Admin-created custom style booking',0,60,0,9999)")
                       ->execute([]);
                    $serviceId = (int)$db->lastInsertId();
                }
                $variantId = null;
                $addonIds  = [];
            }

            if (!$serviceId || !$bookedDate || !$bookedTime) {
                http_response_code(400); echo json_encode(['error' => 'Service, date and time are required']); exit;
            }

            // Calculate price
            if ($manualPrice !== null) {
                $totalPrice = $manualPrice;
            } elseif ($variantId) {
                $vStmt = $db->prepare("SELECT price FROM service_variants WHERE id=?");
                $vStmt->execute([$variantId]);
                $totalPrice = (float)($vStmt->fetchColumn() ?: 0);
            } else {
                $sStmt = $db->prepare("SELECT price_from FROM services WHERE id=?");
                $sStmt->execute([$serviceId]);
                $totalPrice = (float)($sStmt->fetchColumn() ?: 0);
            }

            $addonRows = [];
            if (!empty($addonIds)) {
                $ph = implode(',', array_fill(0, count($addonIds), '?'));
                $aStmt = $db->prepare("SELECT id, price FROM service_addons WHERE id IN ($ph)");
                $aStmt->execute($addonIds); $addonRows = $aStmt->fetchAll();
                foreach ($addonRows as $ar) { $totalPrice += (float)$ar['price']; }
            }

            $depositPct    = (int)getSetting('deposit_percent', '30');
            $depositAmount = round($totalPrice * $depositPct / 100, 2);
            $remaining     = round($totalPrice - $depositAmount, 2);
            $bookingRef    = generateBookingRef();
            $payToken      = $depositPaid ? null : bin2hex(random_bytes(32));

            // Normalise time to HH:MM:SS
            if (strlen($bookedTime) === 5) $bookedTime .= ':00';

            // Must start and finish within opening hours (same rule as the website).
            $hoursDur = $db->prepare("SELECT COALESCE(NULLIF(sv.duration_mins,0), NULLIF(s.duration_mins,0), 60)
                                      FROM services s LEFT JOIN service_variants sv ON sv.id = ? WHERE s.id = ?");
            $hoursDur->execute([$variantId ?: null, $serviceId]);
            if (!withinBusinessHours($bookedTime, (int)($hoursDur->fetchColumn() ?: 60))) {
                http_response_code(409); echo json_encode(['error' => outsideHoursMessage()]); exit;
            }

            // Prepend custom style name to admin notes so it surfaces in all booking views
            $adminNotesStored = $adminNotes ?: null;
            if ($isCustomStyle && $customStyleName) {
                $prefix = "CUSTOM STYLE: {$customStyleName}" . ($customStyleDesc ? " — {$customStyleDesc}" : '');
                $adminNotesStored = $prefix . ($adminNotes ? "\n\n" . $adminNotes : '');
            }

            $db->prepare("INSERT INTO bookings
                (booking_ref, customer_id, service_id, variant_id, booked_date, booked_time,
                 status, payment_method, deposit_amount, deposit_paid, total_price,
                 remaining_balance, client_notes, admin_notes, policy_accepted,
                 payment_token, payment_method_allowed, custom_style_name, custom_style_desc, admin_created)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,?,?,?,?,1)")
               ->execute([$bookingRef, $customerId, $serviceId, $variantId, $bookedDate, $bookedTime,
                          $status, $payMethod, $depositAmount, $depositPaid, $totalPrice,
                          $remaining, $clientNotes ?: null, $adminNotesStored, $payToken, $payAllowed,
                          $isCustomStyle ? $customStyleName : null,
                          $isCustomStyle ? ($customStyleDesc ?: null) : null]);
            $bookingId = (int)$db->lastInsertId();

            if (!empty($addonRows)) {
                $addonStmt = $db->prepare("INSERT INTO booking_addons (booking_id, addon_id, price_charged) VALUES (?,?,?)");
                foreach ($addonRows as $ar) { $addonStmt->execute([$bookingId, $ar['id'], $ar['price']]); }
            }

            if ($depositPaid) {
                $db->prepare("INSERT INTO payments (booking_id, amount, currency, type, method, status, confirmed_by, confirmed_at) VALUES (?,?,'GBP','deposit',?,'succeeded','admin',NOW())")->execute([$bookingId, $depositAmount, $payMethod]);
            }

            // Always email the client when admin creates a booking
            try {
                require_once __DIR__ . '/../includes/mailer.php';
                $freshBk  = $db->query("SELECT b.*, s.name as s_name, sv.variant_name FROM bookings b JOIN services s ON s.id=b.service_id LEFT JOIN service_variants sv ON sv.id=b.variant_id WHERE b.id=$bookingId")->fetch();
                $customer = $db->query("SELECT name, email FROM customers WHERE id=$customerId")->fetch();
                // For custom style, show the style name in emails rather than "Custom Style"
                $displaySvcName = ($isCustomStyle && $customStyleName) ? $customStyleName : ($freshBk['s_name'] ?? 'Custom Style');
                if ($freshBk && $customer && !empty($customer['email'])) {
                    if ($status === 'confirmed' && $depositPaid) {
                        emailBookingApproved($freshBk, $customer, ['name' => $displaySvcName]);
                    } else {
                        $pLink = $payToken ? (SITE_URL . '/pay?token=' . $payToken) : null;
                        emailBookingCreatedByAdmin($freshBk, $customer, ['name' => $displaySvcName], $pLink);
                    }
                }
            } catch (Throwable $e) { error_log('Admin API new booking email: ' . $e->getMessage()); }

            echo json_encode([
                'success'      => true,
                'id'           => $bookingId,
                'booking_ref'  => $bookingRef,
                'payment_link' => $payToken ? (SITE_URL . '/pay?token=' . $payToken) : null,
            ]);
            exit;
        }

        http_response_code(405); echo json_encode(['error' => 'Method not allowed']); exit;

    // ── CALENDAR ─────────────────────────────────────────────
    // GET    /api/admin/calendar[?year=&month=]
    // POST   /api/admin/calendar/block  { "date", "time_slot"?, "reason"? }
    // DELETE /api/admin/calendar/block  { "date", "time_slot"? }
    case 'calendar':
        requireAuth();
        $db = getDB();
        if ($method === 'GET') {
            $year  = (int)($_GET['year']  ?? date('Y'));
            $month = (int)($_GET['month'] ?? date('n'));
            // Bookings this month — include duration so the calendar can show the
            // true occupancy window (start → end), and group/guest info for families.
            // Defensive try-catch: duration_mins / guest_name / cart_group_ref may
            // not be migrated yet on the live DB.
            try {
                $stmt = $db->prepare("SELECT b.id, b.booked_date, b.booked_time, b.status,
                                             b.guest_name, b.cart_group_ref,
                                             COALESCE(NULLIF(b.duration_mins,0), NULLIF(sv.duration_mins,0), NULLIF(s.duration_mins,0), 60) AS duration_mins,
                                             c.name as c_name, s.name as s_name
                                      FROM bookings b
                                      JOIN customers c ON c.id=b.customer_id
                                      JOIN services s ON s.id=b.service_id
                                      LEFT JOIN service_variants sv ON sv.id=b.variant_id
                                      WHERE YEAR(b.booked_date)=? AND MONTH(b.booked_date)=? AND b.status != 'cancelled'
                                      ORDER BY b.booked_time");
                $stmt->execute([$year, $month]); $bookings = $stmt->fetchAll();
            } catch (Throwable $e) {
                $stmt = $db->prepare("SELECT b.id, b.booked_date, b.booked_time, b.status, c.name as c_name, s.name as s_name,
                                             COALESCE(NULLIF(sv.duration_mins,0), NULLIF(s.duration_mins,0), 60) AS duration_mins
                                      FROM bookings b
                                      JOIN customers c ON c.id=b.customer_id
                                      JOIN services s ON s.id=b.service_id
                                      LEFT JOIN service_variants sv ON sv.id=b.variant_id
                                      WHERE YEAR(b.booked_date)=? AND MONTH(b.booked_date)=? AND b.status != 'cancelled'
                                      ORDER BY b.booked_time");
                $stmt->execute([$year, $month]); $bookings = $stmt->fetchAll();
            }
            // Add a computed end_time (HH:MM) for each booking for the calendar UI
            foreach ($bookings as &$bk) {
                $dur = (int)($bk['duration_mins'] ?? 60);
                $bk['end_time'] = date('H:i', strtotime($bk['booked_date'] . ' ' . $bk['booked_time']) + $dur * 60);
            }
            unset($bk);
            // Blocked (full-day and slots)
            $bstmt = $db->prepare("SELECT avail_date, time_slot, block_reason FROM availability WHERE YEAR(avail_date)=? AND MONTH(avail_date)=? AND is_blocked=1");
            $bstmt->execute([$year, $month]); $blocks = $bstmt->fetchAll();
            echo json_encode(['bookings' => $bookings, 'blocks' => $blocks]);
            exit;
        }

        if ($action === 'block') {
            $date      = sanitize($body['date']      ?? '');
            $rawSlot   = sanitize($body['time_slot'] ?? 'all');
            $reason    = sanitize($body['reason']    ?? '');
            if (!$date || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                http_response_code(400); echo json_encode(['error' => 'Invalid date']); exit;
            }
            $timeSlot = ($rawSlot === '' || $rawSlot === 'all') ? null
                        : (preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $rawSlot) ? $rawSlot : null);
            if ($method === 'POST') {
                if ($timeSlot === null) {
                    $db->prepare("INSERT INTO availability (avail_date, time_slot, is_blocked, block_reason) VALUES (?,NULL,1,?) ON DUPLICATE KEY UPDATE is_blocked=1, block_reason=VALUES(block_reason)")->execute([$date, $reason]);
                } else {
                    $db->prepare("INSERT INTO availability (avail_date, time_slot, is_blocked, block_reason) VALUES (?,?,1,?) ON DUPLICATE KEY UPDATE is_blocked=1, block_reason=VALUES(block_reason)")->execute([$date, $timeSlot, $reason]);
                }
                echo json_encode(['success' => true]); exit;
            }
            if ($method === 'DELETE') {
                if ($timeSlot === null) {
                    $db->prepare("DELETE FROM availability WHERE avail_date=? AND time_slot IS NULL")->execute([$date]);
                } else {
                    $db->prepare("DELETE FROM availability WHERE avail_date=? AND time_slot=?")->execute([$date, $timeSlot]);
                }
                echo json_encode(['success' => true]); exit;
            }
        }

        http_response_code(405); echo json_encode(['error' => 'Method not allowed']); exit;

    // ── CUSTOMERS ────────────────────────────────────────────
    // GET /api/admin/customers[?q=&page=]
    // GET /api/admin/customers/{id}
    case 'customers':
        requireAuth();
        $db = getDB();
        if ($method === 'GET' && !$id) {
            $q      = sanitize($_GET['q'] ?? '');
            $page   = max(1, (int)($_GET['page'] ?? 1));
            $per    = 30; $offset = ($page - 1) * $per;
            $where  = ['1=1']; $params = [];
            if ($q) {
                $where[] = '(name LIKE ? OR email LIKE ? OR phone LIKE ?)';
                $like = '%' . $q . '%'; $params = [$like, $like, $like];
            }
            $wc = implode(' AND ', $where);
            $cstmt = $db->prepare("SELECT COUNT(*) FROM customers WHERE $wc");
            $cstmt->execute($params);
            $total = (int)$cstmt->fetchColumn();
            $stmt  = $db->prepare("SELECT id, name, email, phone, loyalty_points, tags, is_blocked, created_at FROM customers WHERE $wc ORDER BY name LIMIT $per OFFSET $offset");
            $stmt->execute($params);
            echo json_encode(['customers' => $stmt->fetchAll(), 'total' => $total]);
            exit;
        }
        if ($method === 'GET' && $id) {
            $cstmt = $db->prepare("SELECT * FROM customers WHERE id=?");
            $cstmt->execute([$id]);
            $customer = $cstmt->fetch();
            if (!$customer) { http_response_code(404); echo json_encode(['error' => 'Not found']); exit; }
            // Bookings
            $bstmt = $db->prepare("SELECT b.id, b.booking_ref, b.booked_date, b.booked_time, b.status, b.total_price, s.name as s_name, sv.variant_name FROM bookings b JOIN services s ON s.id=b.service_id LEFT JOIN service_variants sv ON sv.id=b.variant_id WHERE b.customer_id=? ORDER BY b.booked_date DESC LIMIT 20");
            $bstmt->execute([$id]); $customer['bookings'] = $bstmt->fetchAll();
            // Admin notes
            $nstmt = $db->prepare("SELECT * FROM customer_notes WHERE customer_id=? ORDER BY created_at DESC LIMIT 20");
            $nstmt->execute([$id]); $customer['notes'] = $nstmt->fetchAll();
            // Loyalty history
            $lstmt = $db->prepare("SELECT * FROM loyalty_transactions WHERE customer_id=? ORDER BY created_at DESC LIMIT 15");
            $lstmt->execute([$id]); $customer['loyalty_history'] = $lstmt->fetchAll();
            // LTV
            $ltvStmt = $db->prepare("SELECT COALESCE(SUM(total_price),0) FROM bookings WHERE customer_id=? AND status='completed'");
            $ltvStmt->execute([$id]); $customer['ltv'] = (float)$ltvStmt->fetchColumn();
            $customer['completed_count'] = count(array_filter($customer['bookings'], fn($b) => $b['status'] === 'completed'));
            echo json_encode($customer);
            exit;
        }

        // POST actions: note | loyalty | block | tags
        if ($method === 'POST' && $id) {
            require_once __DIR__ . '/../includes/helpers.php';

            if ($action === 'note') {
                $note = trim($body['note'] ?? '');
                if (!$note) { http_response_code(400); echo json_encode(['error' => 'Note required']); exit; }
                $db->prepare("INSERT INTO customer_notes (customer_id, note) VALUES (?,?)")->execute([$id, $note]);
                echo json_encode(['success' => true]); exit;
            }

            if ($action === 'loyalty') {
                $delta = (int)($body['points']      ?? 0);
                $desc  = trim($body['description']  ?? '') ?: ($delta > 0 ? 'Manual addition' : 'Manual removal');
                $type  = $delta > 0 ? 'manual_add' : 'manual_remove';
                if ($delta === 0) { http_response_code(400); echo json_encode(['error' => 'Points cannot be zero']); exit; }
                adjustLoyaltyPoints($id, $delta, $type, $desc);
                $pstmt = $db->prepare("SELECT loyalty_points FROM customers WHERE id=?");
                $pstmt->execute([$id]); $pts = (int)$pstmt->fetchColumn();
                echo json_encode(['success' => true, 'loyalty_points' => $pts]); exit;
            }

            if ($action === 'block') {
                $block  = (bool)($body['is_blocked']   ?? false);
                $reason = trim($body['block_reason']   ?? '');
                if ($block) {
                    $db->prepare("UPDATE customers SET is_blocked=1, block_reason=?, blocked_at=NOW() WHERE id=?")->execute([$reason ?: null, $id]);
                } else {
                    $db->prepare("UPDATE customers SET is_blocked=0, block_reason=NULL, blocked_at=NULL WHERE id=?")->execute([$id]);
                }
                echo json_encode(['success' => true]); exit;
            }

            if ($action === 'tags') {
                $allowed  = ['VIP', 'Regular', 'New Client', 'At Risk'];
                $selected = array_filter((array)($body['tags'] ?? []), fn($t) => in_array($t, $allowed));
                $db->prepare("UPDATE customers SET tags=? WHERE id=?")->execute([implode(',', $selected) ?: null, $id]);
                echo json_encode(['success' => true]); exit;
            }
        }

        // ── DELETE customer ───────────────────────────────────
        // Blocked if customer has any pending or confirmed bookings.
        // All completed/cancelled booking history, notes, loyalty records,
        // orders, and payments are permanently removed.
        if ($method === 'DELETE' && $id) {
            // Guard: refuse deletion if active bookings exist
            $activeStmt = $db->prepare("SELECT COUNT(*) FROM bookings WHERE customer_id=? AND status IN ('pending','confirmed')");
            $activeStmt->execute([$id]);
            if ((int)$activeStmt->fetchColumn() > 0) {
                http_response_code(409);
                echo json_encode(['error' => 'Cannot delete: client has pending or confirmed bookings. Cancel them first.']);
                exit;
            }

            // Verify customer exists
            $existStmt = $db->prepare("SELECT id FROM customers WHERE id=?");
            $existStmt->execute([$id]);
            if (!$existStmt->fetch()) {
                http_response_code(404); echo json_encode(['error' => 'Customer not found']); exit;
            }

            $db->beginTransaction();
            try {
                // 1. Booking-linked records
                $bookingIds = $db->prepare("SELECT id FROM bookings WHERE customer_id=?");
                $bookingIds->execute([$id]);
                foreach ($bookingIds->fetchAll(PDO::FETCH_COLUMN) as $bid) {
                    $db->prepare("DELETE FROM booking_addons WHERE booking_id=?")->execute([$bid]);
                    $db->prepare("DELETE FROM payments WHERE booking_id=?")->execute([$bid]);
                }
                $db->prepare("DELETE FROM bookings WHERE customer_id=?")->execute([$id]);

                // 2. Order-linked records
                $orderIds = $db->prepare("SELECT id FROM orders WHERE customer_id=?");
                $orderIds->execute([$id]);
                foreach ($orderIds->fetchAll(PDO::FETCH_COLUMN) as $oid) {
                    $db->prepare("DELETE FROM order_items WHERE order_id=?")->execute([$oid]);
                }
                $db->prepare("DELETE FROM orders WHERE customer_id=?")->execute([$id]);

                // 3. Customer-linked records
                $db->prepare("DELETE FROM loyalty_transactions WHERE customer_id=?")->execute([$id]);
                $db->prepare("DELETE FROM customer_notes WHERE customer_id=?")->execute([$id]);

                // 4. Customer row
                $db->prepare("DELETE FROM customers WHERE id=?")->execute([$id]);

                $db->commit();
                echo json_encode(['success' => true]);
            } catch (Throwable $e) {
                $db->rollBack();
                error_log('Customer delete error: ' . $e->getMessage());
                http_response_code(500);
                echo json_encode(['error' => 'Failed to delete customer. Please try again.']);
            }
            exit;
        }

        http_response_code(405); echo json_encode(['error' => 'Method not allowed']); exit;

    // ── ORDERS ───────────────────────────────────────────────
    // GET  /api/admin/orders[?status=&page=]
    // GET  /api/admin/orders/{id}
    // POST /api/admin/orders/{id}/status  { "status": "dispatched" }
    case 'orders':
        requireAuth();
        $db = getDB();
        if ($method === 'GET' && !$id) {
            $status = sanitize($_GET['status'] ?? '');
            $page   = max(1, (int)($_GET['page'] ?? 1));
            $per    = 20; $offset = ($page - 1) * $per;
            $where  = ['1=1']; $params = [];
            if ($status) { $where[] = 'o.status=?'; $params[] = $status; }
            $wc = implode(' AND ', $where);
            $cstmt = $db->prepare("SELECT COUNT(*) FROM orders o WHERE $wc");
            $cstmt->execute($params); $total = (int)$cstmt->fetchColumn();
            $stmt  = $db->prepare("SELECT o.*, c.name as c_name, c.email as c_email FROM orders o JOIN customers c ON c.id=o.customer_id WHERE $wc ORDER BY o.created_at DESC LIMIT $per OFFSET $offset");
            $stmt->execute($params);
            echo json_encode(['orders' => $stmt->fetchAll(), 'total' => $total]);
            exit;
        }
        if ($method === 'GET' && $id) {
            $ostmt = $db->prepare("SELECT o.*, c.name as c_name, c.email as c_email FROM orders o JOIN customers c ON c.id=o.customer_id WHERE o.id=?");
            $ostmt->execute([$id]); $order = $ostmt->fetch();
            if (!$order) { http_response_code(404); echo json_encode(['error' => 'Not found']); exit; }
            $istmt = $db->prepare("SELECT oi.*, p.name FROM order_items oi JOIN products p ON p.id=oi.product_id WHERE oi.order_id=?");
            $istmt->execute([$id]); $order['items'] = $istmt->fetchAll();
            echo json_encode($order); exit;
        }
        if ($method === 'POST' && $id && $action === 'status') {
            $newStatus = sanitize($body['status'] ?? '');
            $allowed   = ['pending','processing','dispatched','delivered','cancelled','refunded'];
            if (!in_array($newStatus, $allowed)) { http_response_code(400); echo json_encode(['error' => 'Invalid status']); exit; }
            $db->prepare("UPDATE orders SET status=? WHERE id=?")->execute([$newStatus, $id]);
            syncOrderExtras($db, (int)$id);   // books + stock follow the status
            if ($newStatus === 'dispatched') {
                // Optional tracking number from mobile app
                $trackingNumber = trim(sanitize($body['tracking_number'] ?? ''));
                if ($trackingNumber !== '') {
                    try {
                        $db->prepare("UPDATE orders SET tracking_number=?, dispatched_at=NOW() WHERE id=?")->execute([$trackingNumber, $id]);
                    } catch (Throwable $e) { error_log('Admin API set tracking: ' . $e->getMessage()); }
                }
                try {
                    require_once __DIR__ . '/../includes/mailer.php';
                    $o = $db->query("SELECT o.*, c.name as c_name, c.email as c_email FROM orders o JOIN customers c ON c.id=o.customer_id WHERE o.id=$id")->fetch();
                    if ($o) emailOrderDispatched($o, ['name' => $o['c_name'], 'email' => $o['c_email']], $trackingNumber);
                } catch (Throwable $e) { error_log('Admin API dispatch email: ' . $e->getMessage()); }
            }
            echo json_encode(['success' => true]); exit;
        }
        http_response_code(405); echo json_encode(['error' => 'Method not allowed']); exit;

    // ── SETTINGS ─────────────────────────────────────────────
    // GET  /api/admin/settings
    // POST /api/admin/settings  { "key": "...", "value": "..." }
    case 'settings':
        requireAuth();
        $db = getDB();
        if ($method === 'GET') {
            $stmt = $db->query("SELECT setting_key, setting_value FROM settings ORDER BY setting_key");
            $rows = $stmt->fetchAll();
            $out  = [];
            // Exclude sensitive values from the mobile API
            $sensitive = ['smtp_pass', 'stripe_secret_key', 'db_pass'];
            foreach ($rows as $r) {
                if (!in_array(strtolower($r['setting_key']), $sensitive)) {
                    $out[$r['setting_key']] = $r['setting_value'];
                }
            }
            echo json_encode($out); exit;
        }
        if ($method === 'POST') {
            $key   = sanitize($body['key']   ?? '');
            $value = sanitize($body['value'] ?? '');
            // Block updating sensitive keys from the mobile app
            $blocked = ['smtp_pass', 'stripe_secret_key', 'db_pass'];
            if (!$key || in_array(strtolower($key), $blocked)) {
                http_response_code(400); echo json_encode(['error' => 'Invalid or restricted key']); exit;
            }
            $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)")->execute([$key, $value]);
            echo json_encode(['success' => true]); exit;
        }
        http_response_code(405); echo json_encode(['error' => 'Method not allowed']); exit;

    // ── ACCOUNTING ───────────────────────────────────────────
    // GET  /api/admin/accounting           → today + month summary
    // POST /api/admin/accounting/expense   → log expense
    // POST /api/admin/accounting/draw      → log owner draw
    case 'accounting':
        requireAuth();
        $db = getDB();
        require_once __DIR__ . '/../includes/helpers.php';

        if ($method === 'GET') {
            // Same ledger figures as the web Accounting page (financeProfitAndLoss),
            // so shop sales, travel fees, courses and refunds are included.
            $today = financeProfitAndLoss($db, date('Y-m-d'), date('Y-m-d'));
            $month = financeProfitAndLoss($db, date('Y-m-01'), date('Y-m-t'));
            $recent = $db->query("SELECT * FROM expenses WHERE COALESCE(is_void,0) = 0 ORDER BY expense_date DESC, created_at DESC LIMIT 10")->fetchAll();
            $draws  = $db->query("SELECT * FROM owner_draws ORDER BY draw_date DESC, created_at DESC LIMIT 5")->fetchAll();

            echo json_encode([
                'today_takings'       => $today['total_income'],
                'month_revenue'       => $month['total_income'],
                'month_expenses'      => $month['total_expenses'],
                'month_draws'         => $month['draws'],
                'month_profit'        => round($month['profit'] - $month['draws'], 2),   // after paying yourself (as before)
                'profit_before_draws' => $month['profit'],
                'income_by_type'      => $month['income'],
                'recent_expenses'     => $recent,
                'recent_draws'        => $draws,
            ]);
            exit;
        }

        if ($method === 'POST' && $action === 'expense') {
            $amount   = round((float)($body['amount'] ?? 0), 2);
            $desc     = trim(strip_tags((string)($body['description'] ?? '')));
            $category = trim(strip_tags((string)($body['category'] ?? ''))) ?: 'Other';
            $date     = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($body['date'] ?? '')) ? $body['date'] : date('Y-m-d');
            $notes    = trim(strip_tags((string)($body['notes'] ?? '')));
            if ($amount <= 0 || !$desc) { http_response_code(400); echo json_encode(['error' => 'Amount and description required']); exit; }
            $expId = logExpense($db, $date, $desc, $amount, $category, 'bank', $notes);
            echo json_encode(['success' => true, 'id' => $expId]); exit;
        }

        if ($method === 'POST' && $action === 'draw') {
            $amount = (float)($body['amount'] ?? 0);
            $date   = trim($body['date']      ?? date('Y-m-d'));
            $notes  = trim($body['notes']     ?? '');
            if ($amount <= 0) { http_response_code(400); echo json_encode(['error' => 'Amount required']); exit; }
            $db->prepare("INSERT INTO owner_draws (draw_date, amount, notes) VALUES (?,?,?)")->execute([$date, $amount, $notes]);
            $drawId = (int)$db->lastInsertId();
            journalOwnerDraw($drawId, $amount, $date);
            echo json_encode(['success' => true, 'id' => $drawId]); exit;
        }

        http_response_code(405); echo json_encode(['error' => 'Method not allowed']); exit;

    // ── STYLISTS (Phase E) ────────────────────────────────────
    // GET  /api/admin/stylists
    // POST /api/admin/stylists                     { name,email,... }  create
    // POST /api/admin/stylists/{id}/update         { ... }
    // POST /api/admin/stylists/{id}/toggle
    case 'stylists':
        requireAuth();
        require_once __DIR__ . '/../includes/helpers.php';
        $db = getDB();

        if ($method === 'GET' && !$id) {
            $rows = $db->query("SELECT id, name, email, phone, stylist_type, default_commission_pct,
                                       default_hourly_rate, is_active, is_owner, portal_enabled
                                FROM stylists ORDER BY is_owner DESC, is_active DESC, name")->fetchAll();
            echo json_encode(['stylists' => $rows]); exit;
        }
        if ($method === 'POST' && !$id && !$action) {
            $name  = trim($body['name'] ?? '');
            $email = strtolower(trim($body['email'] ?? ''));
            $type  = in_array($body['stylist_type'] ?? '', ['braider','barber','both'], true) ? $body['stylist_type'] : 'braider';
            $pct   = max(0.0, min(100.0, round((float)($body['default_commission_pct'] ?? 0), 2)));
            $rate  = max(0.0, round((float)($body['default_hourly_rate'] ?? 0), 2));
            $portal = !empty($body['portal_enabled']) ? 1 : 0;
            if ($name === '' || !validateEmail($email)) { http_response_code(400); echo json_encode(['error' => 'Name and valid email required']); exit; }
            $dupe = $db->prepare("SELECT id FROM stylists WHERE email=?"); $dupe->execute([$email]);
            if ($dupe->fetch()) { http_response_code(409); echo json_encode(['error' => 'A stylist with that email exists']); exit; }
            $db->prepare("INSERT INTO stylists (name,email,phone,stylist_type,default_commission_pct,default_hourly_rate,portal_enabled,is_active)
                          VALUES (?,?,?,?,?,?,?,1)")
               ->execute([$name,$email,trim($body['phone'] ?? ''),$type,$pct,$rate,$portal]);
            echo json_encode(['success' => true, 'id' => (int)$db->lastInsertId()]); exit;
        }
        if ($method === 'POST' && $id && $action === 'update') {
            $st = $db->prepare("SELECT is_owner FROM stylists WHERE id=?"); $st->execute([$id]);
            $cur = $st->fetch();
            if (!$cur) { http_response_code(404); echo json_encode(['error' => 'Not found']); exit; }
            $isOwner = (int)$cur['is_owner'] === 1;
            $name  = trim($body['name'] ?? '');
            $email = strtolower(trim($body['email'] ?? ''));
            $type  = in_array($body['stylist_type'] ?? '', ['braider','barber','both'], true) ? $body['stylist_type'] : 'braider';
            $pct   = max(0.0, min(100.0, round((float)($body['default_commission_pct'] ?? 0), 2)));
            $rate  = max(0.0, round((float)($body['default_hourly_rate'] ?? 0), 2));
            $active = $isOwner ? 1 : (!empty($body['is_active']) ? 1 : 0);
            $portal = $isOwner ? 0 : (!empty($body['portal_enabled']) ? 1 : 0);
            if ($name === '' || !validateEmail($email)) { http_response_code(400); echo json_encode(['error' => 'Name and valid email required']); exit; }
            $dupe = $db->prepare("SELECT id FROM stylists WHERE email=? AND id<>?"); $dupe->execute([$email, $id]);
            if ($dupe->fetch()) { http_response_code(409); echo json_encode(['error' => 'Another stylist uses that email']); exit; }
            $db->prepare("UPDATE stylists SET name=?,email=?,phone=?,stylist_type=?,default_commission_pct=?,default_hourly_rate=?,is_active=?,portal_enabled=? WHERE id=?")
               ->execute([$name,$email,trim($body['phone'] ?? ''),$type,$pct,$rate,$active,$portal,$id]);
            echo json_encode(['success' => true]); exit;
        }
        if ($method === 'POST' && $id && $action === 'toggle') {
            $st = $db->prepare("SELECT is_owner, is_active FROM stylists WHERE id=?"); $st->execute([$id]);
            $cur = $st->fetch();
            if (!$cur) { http_response_code(404); echo json_encode(['error' => 'Not found']); exit; }
            if ((int)$cur['is_owner'] === 1) { http_response_code(400); echo json_encode(['error' => 'The owner cannot be deactivated']); exit; }
            $new = (int)$cur['is_active'] === 1 ? 0 : 1;
            $db->prepare("UPDATE stylists SET is_active=? WHERE id=?")->execute([$new, $id]);
            echo json_encode(['success' => true, 'is_active' => $new]); exit;
        }
        http_response_code(405); echo json_encode(['error' => 'Method not allowed']); exit;

    // ── ASSIGNMENTS (Phase E) ─────────────────────────────────
    // GET    /api/admin/assignments?booking_id=X   → booking + assignments + stylist picker
    // POST   /api/admin/assignments?booking_id=X   { stylist_id, ... }  assign
    // POST   /api/admin/assignments/{id}/update    { ... }
    // DELETE /api/admin/assignments/{id}
    case 'assignments':
        requireAuth();
        require_once __DIR__ . '/../includes/helpers.php';   // pulls bookings.php (recalcBookingAssignments)
        $db = getDB();

        if ($method === 'GET') {
            $bid = (int)($_GET['booking_id'] ?? 0);
            if (!$bid) { http_response_code(400); echo json_encode(['error' => 'booking_id required']); exit; }
            $bk = $db->prepare("SELECT id, booking_ref, booked_date, booked_time, total_price, status, service_id FROM bookings WHERE id=?");
            $bk->execute([$bid]); $booking = $bk->fetch();
            if (!$booking) { http_response_code(404); echo json_encode(['error' => 'Booking not found']); exit; }
            $as = $db->prepare("SELECT ba.*, s.name AS stylist_name, s.is_owner
                                FROM booking_assignments ba JOIN stylists s ON s.id=ba.stylist_id
                                WHERE ba.booking_id=? ORDER BY FIELD(ba.assign_role,'lead','assist'), s.name");
            $as->execute([$bid]);
            $stylists = $db->query("SELECT id, name, default_commission_pct, default_hourly_rate, is_owner
                                    FROM stylists WHERE is_active=1 ORDER BY is_owner DESC, name")->fetchAll();
            echo json_encode(['booking' => $booking, 'assignments' => $as->fetchAll(), 'stylists' => $stylists,
                              'enabled' => multiStylistEnabled()]); exit;
        }
        if ($method === 'POST' && !$id) {
            $bid = (int)($_GET['booking_id'] ?? ($body['booking_id'] ?? 0));
            $sid = (int)($body['stylist_id'] ?? 0);
            if (!$bid || !$sid) { http_response_code(400); echo json_encode(['error' => 'booking_id and stylist_id required']); exit; }
            $role  = in_array($body['assign_role'] ?? '', ['lead','assist'], true) ? $body['assign_role'] : 'lead';
            $model = in_array($body['pay_model'] ?? '', ['commission','hourly','none'], true) ? $body['pay_model'] : 'commission';
            $pct   = ($body['commission_pct'] ?? '') === '' ? null : max(0.0, min(100.0, round((float)$body['commission_pct'], 2)));
            $rate  = ($body['hourly_rate']    ?? '') === '' ? null : max(0.0, round((float)$body['hourly_rate'], 2));
            $hp    = ($body['hours_planned']  ?? '') === '' ? null : max(0.0, round((float)$body['hours_planned'], 2));
            try {
                $db->prepare("INSERT INTO booking_assignments (booking_id,stylist_id,assign_role,pay_model,commission_pct,hourly_rate,hours_planned,notes,assigned_by)
                              VALUES (?,?,?,?,?,?,?,?,?)")
                   ->execute([$bid,$sid,$role,$model,$pct,$rate,$hp,trim($body['notes'] ?? ''),requireAuth()]);
            } catch (PDOException $e) {
                http_response_code(409); echo json_encode(['error' => 'That stylist already has that role on this booking']); exit;
            }
            recalcBookingAssignments($db, $bid);
            echo json_encode(['success' => true, 'id' => (int)$db->lastInsertId()]); exit;
        }
        if ($method === 'POST' && $id && $action === 'update') {
            $row = $db->prepare("SELECT booking_id, payout_id FROM booking_assignments WHERE id=?"); $row->execute([$id]);
            $cur = $row->fetch();
            if (!$cur) { http_response_code(404); echo json_encode(['error' => 'Not found']); exit; }
            if ($cur['payout_id'] !== null) { http_response_code(423); echo json_encode(['error' => 'Locked to a payout']); exit; }
            $role  = in_array($body['assign_role'] ?? '', ['lead','assist'], true) ? $body['assign_role'] : 'lead';
            $model = in_array($body['pay_model'] ?? '', ['commission','hourly','none'], true) ? $body['pay_model'] : 'commission';
            $pct   = ($body['commission_pct'] ?? '') === '' ? null : max(0.0, min(100.0, round((float)$body['commission_pct'], 2)));
            $rate  = ($body['hourly_rate']    ?? '') === '' ? null : max(0.0, round((float)$body['hourly_rate'], 2));
            $hp    = ($body['hours_planned']  ?? '') === '' ? null : max(0.0, round((float)$body['hours_planned'], 2));
            $hw    = ($body['hours_worked']   ?? '') === '' ? null : max(0.0, round((float)$body['hours_worked'], 2));
            $db->prepare("UPDATE booking_assignments SET assign_role=?,pay_model=?,commission_pct=?,hourly_rate=?,hours_planned=?,hours_worked=?,notes=? WHERE id=?")
               ->execute([$role,$model,$pct,$rate,$hp,$hw,trim($body['notes'] ?? ''),$id]);
            recalcBookingAssignments($db, (int)$cur['booking_id']);
            echo json_encode(['success' => true]); exit;
        }
        if ($method === 'DELETE' && $id) {
            $row = $db->prepare("SELECT booking_id, payout_id FROM booking_assignments WHERE id=?"); $row->execute([$id]);
            $cur = $row->fetch();
            if (!$cur) { http_response_code(404); echo json_encode(['error' => 'Not found']); exit; }
            if ($cur['payout_id'] !== null) { http_response_code(423); echo json_encode(['error' => 'Locked to a payout']); exit; }
            $db->prepare("DELETE FROM booking_assignments WHERE id=?")->execute([$id]);
            recalcBookingAssignments($db, (int)$cur['booking_id']);
            echo json_encode(['success' => true]); exit;
        }
        http_response_code(405); echo json_encode(['error' => 'Method not allowed']); exit;

    // ── PAYOUTS (Phase E) ─────────────────────────────────────
    // GET  /api/admin/payouts                → owed-per-stylist + history
    // POST /api/admin/payouts                { stylist_id, method, ... }
    // POST /api/admin/payouts/{id}/void
    case 'payouts':
        requireAuth();
        require_once __DIR__ . '/../includes/helpers.php';
        require_once __DIR__ . '/../includes/payouts.php';
        $db = getDB();

        if ($method === 'GET') {
            $stylists = $db->query("SELECT id, name, is_owner FROM stylists WHERE is_active=1 ORDER BY is_owner DESC, name")->fetchAll();
            $owed = [];
            foreach ($stylists as $s) {
                $o = stylistOwed($db, (int)$s['id']);
                if ($o['total'] > 0.005) $owed[] = array_merge(['stylist_id' => (int)$s['id'], 'name' => $s['name']], $o);
            }
            $history = $db->query("SELECT p.*, s.name AS stylist_name
                                   FROM stylist_payouts p JOIN stylists s ON s.id=p.stylist_id
                                   ORDER BY p.payout_date DESC, p.id DESC LIMIT 50")->fetchAll();
            echo json_encode(['owed' => $owed, 'history' => $history]); exit;
        }
        if ($method === 'POST' && !$id) {
            $sid = (int)($body['stylist_id'] ?? 0);
            if (!$sid) { http_response_code(400); echo json_encode(['error' => 'stylist_id required']); exit; }
            $res = createStylistPayout($db, $sid, [
                'method'       => $body['method'] ?? 'bank_transfer',
                'reference'    => trim($body['reference'] ?? ''),
                'adjustment'   => (float)($body['adjustment'] ?? 0),
                'notes'        => trim($body['notes'] ?? ''),
                'payout_date'  => preg_match('/^\d{4}-\d{2}-\d{2}$/', $body['payout_date'] ?? '') ? $body['payout_date'] : date('Y-m-d'),
                'period_start' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $body['period_start'] ?? '') ? $body['period_start'] : null,
                'period_end'   => preg_match('/^\d{4}-\d{2}-\d{2}$/', $body['period_end'] ?? '') ? $body['period_end'] : null,
                'created_by'   => requireAuth(),
            ]);
            if ($res['ok']) { echo json_encode(['success' => true, 'payout_id' => $res['payout_id'], 'amount' => $res['amount']]); exit; }
            http_response_code(400); echo json_encode(['error' => $res['error'] ?? 'Could not record payout']); exit;
        }
        if ($method === 'POST' && $id && $action === 'void') {
            $res = voidStylistPayout($db, $id);
            if ($res['ok']) { echo json_encode(['success' => true]); exit; }
            http_response_code(400); echo json_encode(['error' => $res['error'] ?? 'Could not void payout']); exit;
        }
        http_response_code(405); echo json_encode(['error' => 'Method not allowed']); exit;

    // ── GALLERY (Phase E4) ────────────────────────────────────
    // GET    /api/admin/gallery                → images + active services
    // POST   /api/admin/gallery (multipart)    → upload image (file + fields)
    // POST   /api/admin/gallery/{id}/update    { caption, service_id, is_active, display_order }
    // DELETE /api/admin/gallery/{id}
    case 'gallery':
        requireAuth();
        require_once __DIR__ . '/../includes/helpers.php';
        $db = getDB();

        if ($method === 'GET') {
            $images = $db->query("SELECT g.*, s.name AS service_name
                                  FROM gallery_images g LEFT JOIN services s ON s.id=g.service_id
                                  ORDER BY g.is_active DESC, g.display_order ASC, g.id DESC")->fetchAll();
            $services = $db->query("SELECT id, name FROM services WHERE is_active=1 ORDER BY name")->fetchAll();
            echo json_encode(['images' => $images, 'services' => $services]); exit;
        }
        if ($method === 'POST' && !$id) {
            // Multipart upload: fields arrive in $_POST, the file in $_FILES.
            if (empty($_FILES['image']['name']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) {
                http_response_code(400); echo json_encode(['error' => 'No image uploaded']); exit;
            }
            $url = uploadImage($_FILES['image'], 'gallery');
            if (!$url) { http_response_code(400); echo json_encode(['error' => 'Upload failed (JPG/PNG/WebP, max 5MB)']); exit; }
            $serviceId = ($_POST['service_id'] ?? '') === '' ? null : (int)$_POST['service_id'];
            $caption   = trim($_POST['caption'] ?? '');
            $max = (int)$db->query("SELECT COALESCE(MAX(display_order),0) FROM gallery_images")->fetchColumn();
            $db->prepare("INSERT INTO gallery_images (service_id,image_url,caption,display_order,is_active) VALUES (?,?,?,?,1)")
               ->execute([$serviceId, $url, $caption, $max + 1]);
            echo json_encode(['success' => true, 'id' => (int)$db->lastInsertId(), 'image_url' => $url]); exit;
        }
        if ($method === 'POST' && $id && $action === 'update') {
            $serviceId = ($body['service_id'] ?? '') === '' || ($body['service_id'] ?? null) === null ? null : (int)$body['service_id'];
            $caption   = trim($body['caption'] ?? '');
            $active    = !empty($body['is_active']) ? 1 : 0;
            $order     = (int)($body['display_order'] ?? 0);
            $db->prepare("UPDATE gallery_images SET service_id=?, caption=?, is_active=?, display_order=? WHERE id=?")
               ->execute([$serviceId, $caption, $active, $order, $id]);
            echo json_encode(['success' => true]); exit;
        }
        if ($method === 'DELETE' && $id) {
            $db->prepare("DELETE FROM gallery_images WHERE id=?")->execute([$id]);
            echo json_encode(['success' => true]); exit;
        }
        http_response_code(405); echo json_encode(['error' => 'Method not allowed']); exit;

    // ── SERVICES ─────────────────────────────────────────────
    case 'services':
        requireAuth();
        $db     = getDB();
        $action = $_GET['action'] ?? '';

        // ── GET — list ALL services with variants + per-service addons ────
        if ($method === 'GET' && $action === '') {
            $services  = $db->query("SELECT id, name, description, price_from, duration_mins, category, is_active, display_order, image_url, prep_notes, is_new, rebook_weeks FROM services ORDER BY display_order ASC, id ASC")->fetchAll();
            $variants  = $db->query("SELECT id, service_id, variant_name, price, duration_mins FROM service_variants ORDER BY display_order ASC")->fetchAll();
            // Per-service add-ons only (retired global rows have service_id = NULL and are excluded).
            $allAddons = $db->query("SELECT id, service_id, name, price, is_active FROM service_addons WHERE service_id IS NOT NULL AND is_active = 1 ORDER BY id ASC")->fetchAll();
            $varsBySvc = []; foreach ($variants  as $v) { $varsBySvc[$v['service_id']][] = $v; }
            $addBySvc  = []; foreach ($allAddons as $a) { $addBySvc[$a['service_id']][] = $a; }
            foreach ($services as &$s) {
                $s['variants'] = $varsBySvc[$s['id']] ?? [];
                $s['addons']   = $addBySvc[$s['id']] ?? [];
            }
            unset($s);
            echo json_encode(['services' => $services]); exit;
        }

        // ── POST — create service ─────────────────────────────
        if ($method === 'POST' && $action === '') {
            $body     = json_decode(file_get_contents('php://input'), true) ?? [];
            $name     = trim($body['name']         ?? '');
            $desc     = trim($body['description']  ?? '');
            $price    = (float)($body['price_from']    ?? 0);
            $dur      = (int)($body['duration_mins']   ?? 60);
            $cat      = trim($body['category']     ?? '');
            if (!$name) { http_response_code(400); echo json_encode(['error' => 'Name required']); exit; }
            // Auto-generate unique slug
            $slug = uniqueServiceSlug($db, $name);
            $db->prepare("INSERT INTO services (name, slug, description, price_from, duration_mins, category, is_active) VALUES (?,?,?,?,?,?,1)")
               ->execute([$name, $slug, $desc ?: null, $price, $dur, $cat ?: null]);
            $id = (int)$db->lastInsertId();
            echo json_encode(['success' => true, 'id' => $id]); exit;
        }

        // ── POST action=update — edit service ─────────────────
        if ($method === 'POST' && $action === 'update') {
            $id   = (int)($_GET['id'] ?? 0);
            $body = json_decode(file_get_contents('php://input'), true) ?? [];
            if (!$id) { http_response_code(400); echo json_encode(['error' => 'ID required']); exit; }
            $chk = $db->prepare("SELECT COUNT(*) FROM services WHERE id=?"); $chk->execute([$id]);
            if (!(int)$chk->fetchColumn()) { http_response_code(404); echo json_encode(['error' => 'This service no longer exists.']); exit; }
            $name = trim($body['name'] ?? '');
            if ($name === '') { http_response_code(400); echo json_encode(['error' => 'Name required']); exit; }
            $set  = ['name=?', 'description=?', 'price_from=?', 'duration_mins=?', 'category=?'];
            $vals = [
                $name,
                trim($body['description']   ?? '') ?: null,
                (float)($body['price_from']   ?? 0),
                (int)($body['duration_mins']  ?? 60),
                trim($body['category']      ?? '') ?: null,
            ];
            // Optional fields: only changed when the app sends them, so an older
            // app version can never blank them out.
            if (array_key_exists('prep_notes', $body)) { $set[] = 'prep_notes=?'; $vals[] = trim((string)$body['prep_notes']) ?: null; }
            if (array_key_exists('is_new', $body))     { $set[] = 'is_new=?';     $vals[] = !empty($body['is_new']) ? 1 : 0; }
            if (array_key_exists('rebook_weeks', $body)) {
                $set[] = 'rebook_weeks=?';
                $vals[] = $body['rebook_weeks'] === null || $body['rebook_weeks'] === '' ? null : max(0, min(52, (int)$body['rebook_weeks']));
            }
            $vals[] = $id;
            $db->prepare("UPDATE services SET " . implode(', ', $set) . " WHERE id=?")->execute($vals);
            echo json_encode(['success' => true]); exit;
        }

        // ── POST action=upload_image — set the service photo (multipart "image") ──
        if ($method === 'POST' && $action === 'upload_image') {
            $id = (int)($_GET['id'] ?? 0);
            $chk = $db->prepare("SELECT COUNT(*) FROM services WHERE id=?"); $chk->execute([$id]);
            if (!$id || !(int)$chk->fetchColumn()) { http_response_code(404); echo json_encode(['error' => 'This service no longer exists.']); exit; }
            if (empty($_FILES['image']['name']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) {
                http_response_code(400); echo json_encode(['error' => 'No image uploaded']); exit;
            }
            $url = uploadImage($_FILES['image'], 'services');
            if (!$url) { http_response_code(400); echo json_encode(['error' => 'Upload failed (JPG/PNG/WebP, max 5MB)']); exit; }
            $db->prepare("UPDATE services SET image_url=? WHERE id=?")->execute([$url, $id]);
            echo json_encode(['success' => true, 'image_url' => $url]); exit;
        }

        // ── POST action=toggle — toggle active ────────────────
        if ($method === 'POST' && $action === 'toggle') {
            $id = (int)($_GET['id'] ?? 0);
            if (!$id) { http_response_code(400); echo json_encode(['error' => 'ID required']); exit; }
            $db->prepare("UPDATE services SET is_active = 1 - is_active WHERE id=?")->execute([$id]);
            $active = (int)$db->query("SELECT is_active FROM services WHERE id=$id")->fetchColumn();
            echo json_encode(['success' => true, 'is_active' => $active]); exit;
        }

        // ── POST action=delete — permanently delete a HIDDEN service ──
        // Same rules as the web admin (deleteServicePermanently): hidden first, no bookings.
        if ($method === 'POST' && $action === 'delete') {
            $id = (int)($_GET['id'] ?? 0);
            if (!$id) { http_response_code(400); echo json_encode(['error' => 'ID required']); exit; }
            if ($why = deleteServicePermanently($db, $id)) { http_response_code(409); echo json_encode(['success' => false, 'error' => $why]); exit; }
            echo json_encode(['success' => true]); exit;
        }

        // ── POST action=add_variant ───────────────────────────
        if ($method === 'POST' && $action === 'add_variant') {
            $id   = (int)($_GET['id'] ?? 0);
            $body = json_decode(file_get_contents('php://input'), true) ?? [];
            $name = trim($body['variant_name'] ?? '');
            $price = (float)($body['price'] ?? 0);
            $dur   = isset($body['duration_mins']) ? (int)$body['duration_mins'] : null;
            if (!$id || !$name) { http_response_code(400); echo json_encode(['error' => 'Missing fields']); exit; }
            $db->prepare("INSERT INTO service_variants (service_id, variant_name, price, duration_mins) VALUES (?,?,?,?)")
               ->execute([$id, $name, $price, $dur]);
            echo json_encode(['success' => true, 'id' => (int)$db->lastInsertId()]); exit;
        }

        // ── DELETE action=del_variant ─────────────────────────
        if ($method === 'DELETE' && $action === 'del_variant') {
            $vid = (int)($_GET['variant_id'] ?? 0);
            if (!$vid) { http_response_code(400); echo json_encode(['error' => 'variant_id required']); exit; }
            $db->prepare("DELETE FROM service_variants WHERE id=?")->execute([$vid]);
            echo json_encode(['success' => true]); exit;
        }

        // ── POST action=add_addon ─────────────────────────────
        // Add-ons are per-service: each belongs to one service and has its own price.
        if ($method === 'POST' && $action === 'add_addon') {
            $body      = json_decode(file_get_contents('php://input'), true) ?? [];
            $serviceId = (int)($body['service_id'] ?? 0);
            $name      = trim($body['name']  ?? '');
            $price     = (float)($body['price'] ?? 0);
            if (!$serviceId) { http_response_code(400); echo json_encode(['error' => 'service_id required']); exit; }
            if (!$name)      { http_response_code(400); echo json_encode(['error' => 'Name required']); exit; }
            $db->prepare("INSERT INTO service_addons (service_id, name, price, is_active, is_global) VALUES (?,?,?,1,0)")
               ->execute([$serviceId, $name, $price]);
            echo json_encode(['success' => true, 'id' => (int)$db->lastInsertId()]); exit;
        }

        // ── POST action=update_addon ──────────────────────────
        // Edit an add-on's name/price in place (no delete-and-recreate).
        if ($method === 'POST' && $action === 'update_addon') {
            $body  = json_decode(file_get_contents('php://input'), true) ?? [];
            $aid   = (int)($body['addon_id'] ?? 0);
            $name  = trim($body['name']  ?? '');
            $price = (float)($body['price'] ?? 0);
            if (!$aid)  { http_response_code(400); echo json_encode(['error' => 'addon_id required']); exit; }
            if (!$name) { http_response_code(400); echo json_encode(['error' => 'Name required']); exit; }
            $db->prepare("UPDATE service_addons SET name=?, price=? WHERE id=?")->execute([$name, $price, $aid]);
            echo json_encode(['success' => true]); exit;
        }

        // ── DELETE action=del_addon ───────────────────────────
        if ($method === 'DELETE' && $action === 'del_addon') {
            $aid = (int)($_GET['addon_id'] ?? 0);
            if (!$aid) { http_response_code(400); echo json_encode(['error' => 'addon_id required']); exit; }
            try {
                $db->prepare("DELETE FROM service_addons WHERE id=?")->execute([$aid]);
            } catch (PDOException $e) {
                // Referenced by past bookings (booking_addons FK) — soft-delete instead.
                $db->prepare("UPDATE service_addons SET is_active=0 WHERE id=?")->execute([$aid]);
            }
            echo json_encode(['success' => true]); exit;
        }

        http_response_code(405); echo json_encode(['error' => 'Method not allowed']); exit;

    // ── STRIPE TERMINAL CONNECTION TOKEN ─────────────────────
    case 'terminal_connection_token':
        requireAuth();
        if ($method !== 'POST') { http_response_code(405); echo json_encode(['error' => 'Method not allowed']); exit; }
        if (!defined('STRIPE_SECRET_KEY') || !STRIPE_SECRET_KEY) {
            http_response_code(500); echo json_encode(['error' => 'Stripe not configured']); exit;
        }
        $ch = curl_init('https://api.stripe.com/v1/terminal/connection_tokens');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => '',
            CURLOPT_USERPWD        => STRIPE_SECRET_KEY . ':',
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
        ]);
        $resp = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        $data = json_decode($resp, true);
        if ($code === 200 && isset($data['secret'])) {
            $locationId = getSetting('stripe_terminal_location', '');
            echo json_encode(['secret' => $data['secret'], 'location_id' => $locationId]);
        } else {
            http_response_code(500); echo json_encode(['error' => $data['error']['message'] ?? 'Failed to get connection token']);
        }
        exit;

    // ── MAINTENANCE ──────────────────────────────────────────
    // POST endpoint=maintenance { "action": "run_all" }
    // Applies outstanding data fixes to all historical records.
    // ── REVIEWS ──────────────────────────────────────────────
    // GET  endpoint=reviews[&status=pending]
    // POST endpoint=reviews&action=approve&id=X
    // POST endpoint=reviews&action=reject&id=X
    case 'reviews':
        requireAuth();
        $db = getDB();
        if ($method === 'GET') {
            $status = sanitize($_GET['status'] ?? '');
            $where  = ['1=1']; $params = [];
            if ($status && in_array($status, ['pending','approved','rejected'])) {
                $where[] = 'r.status=?'; $params[] = $status;
            }
            $wc   = implode(' AND ', $where);
            $total = (int)$db->prepare("SELECT COUNT(*) FROM reviews r WHERE $wc")->execute($params) && 0; // placeholder
            $cntStmt = $db->prepare("SELECT COUNT(*) FROM reviews r WHERE $wc");
            $cntStmt->execute($params); $total = (int)$cntStmt->fetchColumn();
            $stmt = $db->prepare("
                SELECT r.id, r.rating, r.review_text, r.status, r.submitted_at,
                       c.name as c_name,
                       s.name as s_name,
                       p.name as p_name
                FROM reviews r
                JOIN customers c ON c.id=r.customer_id
                LEFT JOIN services s ON s.id=r.service_id
                LEFT JOIN products p ON p.id=r.product_id
                WHERE $wc
                ORDER BY r.submitted_at DESC
                LIMIT 50
            ");
            $stmt->execute($params);
            echo json_encode(['reviews' => $stmt->fetchAll(), 'total' => $total]); exit;
        }
        if ($method === 'POST' && $id) {
            if ($action === 'approve') {
                $db->prepare("UPDATE reviews SET status='approved', approved_at=NOW() WHERE id=?")->execute([$id]);
                echo json_encode(['success' => true]); exit;
            }
            if ($action === 'reject') {
                $db->prepare("UPDATE reviews SET status='rejected' WHERE id=?")->execute([$id]);
                echo json_encode(['success' => true]); exit;
            }
        }
        http_response_code(405); echo json_encode(['error' => 'Method not allowed']); exit;

    // ── CUSTOM REQUESTS ───────────────────────────────────────
    // GET  endpoint=custom_requests[&status=new]
    // POST endpoint=custom_requests&action=mark_viewed&id=X
    // POST endpoint=custom_requests&action=reply&id=X  { reply, status }
    case 'custom_requests':
        requireAuth();
        $db = getDB();
        if ($method === 'GET') {
            $status = sanitize($_GET['status'] ?? '');
            $where  = ['1=1']; $params = [];
            if ($status && in_array($status, ['new','viewed','replied','accepted','declined'])) {
                $where[] = 'status=?'; $params[] = $status;
            }
            $wc = implode(' AND ', $where);
            $cntStmt = $db->prepare("SELECT COUNT(*) FROM custom_requests WHERE $wc");
            $cntStmt->execute($params); $total = (int)$cntStmt->fetchColumn();
            $stmt = $db->prepare("
                SELECT id, ref, name, email, phone, style_desc, hair_length,
                       preferred_date, budget_range, status, admin_reply, replied_at, created_at
                FROM custom_requests
                WHERE $wc
                ORDER BY FIELD(status,'new','viewed','replied','accepted','declined'), created_at DESC
                LIMIT 60
            ");
            $stmt->execute($params);
            echo json_encode(['requests' => $stmt->fetchAll(), 'total' => $total]); exit;
        }
        if ($method === 'POST' && $id) {
            if ($action === 'mark_viewed') {
                $db->prepare("UPDATE custom_requests SET status='viewed' WHERE id=? AND status='new'")->execute([$id]);
                echo json_encode(['success' => true]); exit;
            }
            if ($action === 'reply') {
                $reply      = trim($body['reply']  ?? '');
                $newStatus  = sanitize($body['status'] ?? 'replied');
                if (!in_array($newStatus, ['replied','accepted','declined'])) $newStatus = 'replied';
                if (!$reply) { http_response_code(400); echo json_encode(['error' => 'Reply text required']); exit; }
                $db->prepare("UPDATE custom_requests SET admin_reply=?, status=?, replied_at=NOW() WHERE id=?")->execute([$reply, $newStatus, $id]);
                // Send email reply to client
                try {
                    $req = $db->query("SELECT * FROM custom_requests WHERE id=$id")->fetch();
                    if ($req && !empty($req['email'])) {
                        require_once __DIR__ . '/../includes/mailer.php';
                        emailCustomRequestReply($req, $reply, $newStatus);
                    }
                } catch (Throwable $e) { error_log('custom_request reply email: '.$e->getMessage()); }
                echo json_encode(['success' => true]); exit;
            }
        }
        http_response_code(405); echo json_encode(['error' => 'Method not allowed']); exit;

    // ── DISCOUNTS ─────────────────────────────────────────────
    // GET  endpoint=discounts
    // POST endpoint=discounts&action=create  { code, type, value, uses_limit?, expiry_date? }
    // POST endpoint=discounts&action=toggle&id=X
    case 'discounts':
        requireAuth();
        $db = getDB();
        if ($method === 'GET') {
            $rows = $db->query("SELECT id, code, type, value, uses_limit, uses_count, expiry_date, is_active, created_at FROM discount_codes ORDER BY created_at DESC LIMIT 100")->fetchAll();
            echo json_encode(['discounts' => $rows]); exit;
        }
        if ($method === 'POST' && $action === 'create') {
            $code    = strtoupper(trim(sanitize($body['code'] ?? '')));
            $type    = in_array($body['type'] ?? '', ['percent','fixed']) ? $body['type'] : 'percent';
            $value   = (float)($body['value'] ?? 0);
            $limit   = isset($body['uses_limit']) && (int)$body['uses_limit'] > 0 ? (int)$body['uses_limit'] : null;
            $expiry  = isset($body['expiry_date']) && $body['expiry_date'] ? sanitize($body['expiry_date']) : null;
            if (!$code || $value <= 0) { http_response_code(400); echo json_encode(['error' => 'Code and value are required']); exit; }
            // Check uniqueness
            $exists = $db->prepare("SELECT id FROM discount_codes WHERE code=?");
            $exists->execute([$code]);
            if ($exists->fetch()) { http_response_code(409); echo json_encode(['error' => 'Code already exists']); exit; }
            $db->prepare("INSERT INTO discount_codes (code, type, value, uses_limit, expiry_date, is_active) VALUES (?,?,?,?,?,1)")->execute([$code, $type, $value, $limit, $expiry]);
            echo json_encode(['success' => true, 'id' => (int)$db->lastInsertId()]); exit;
        }
        if ($method === 'POST' && $action === 'toggle' && $id) {
            $db->prepare("UPDATE discount_codes SET is_active = 1 - is_active WHERE id=?")->execute([$id]);
            $row = $db->prepare("SELECT is_active FROM discount_codes WHERE id=?");
            $row->execute([$id]); $isActive = (int)($row->fetchColumn() ?? 0);
            echo json_encode(['success' => true, 'is_active' => $isActive]); exit;
        }
        http_response_code(405); echo json_encode(['error' => 'Method not allowed']); exit;

    case 'maintenance':
        requireAuth();
        if ($method !== 'POST') { http_response_code(405); echo json_encode(['error' => 'Method not allowed']); exit; }
        $db  = getDB();
        $act = sanitize($body['action'] ?? '');

        if ($act === 'run_all') {
            // 1. Auto-INCOMPLETE past bookings the owner never marked (Phase R).
            //    Revenue is recognised only on completion; anything left 48h
            //    after its appointment is 'incomplete' (not fulfilled). Mirrors
            //    cron/scheduler.php §8 — done per-row so deposits forfeit and
            //    loyalty reverses through the one canonical hook.
            $cutoff = date('Y-m-d H:i:s', strtotime('-48 hours'));
            $stmt = $db->prepare("
                SELECT id FROM bookings
                WHERE status IN ('confirmed', 'pending')
                  AND TIMESTAMP(booked_date, booked_time) < ?
            ");
            $stmt->execute([$cutoff]);
            $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
            $upd = $db->prepare("UPDATE bookings SET status = 'incomplete' WHERE id = ?");
            foreach ($ids as $bid) {
                $upd->execute([$bid]);
                onBookingStatusChanged($db, (int)$bid, 'incomplete');
            }
            $incompleteCount = count($ids);

            // NOTE: add-ons are per-service. Maintenance must NOT touch service_addons —
            // a previous version globalised them here on every run, which broke
            // per-service pricing. Left intentionally as a no-op for add-ons.

            echo json_encode([
                'success'          => true,
                'completed'        => 0,               // nothing is auto-completed any more
                'incompleted'      => $incompleteCount,
                'addons_converted' => 0
            ]);
        } else {
            http_response_code(400);
            echo json_encode(['error' => 'Unknown maintenance action']);
        }
        exit;

    default:
        http_response_code(404);
        echo json_encode(['error' => 'Unknown endpoint']);
        exit;
}
