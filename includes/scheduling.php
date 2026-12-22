<?php
// ============================================================
// BraidedbyAGB — Scheduling / availability (single source of truth)
// FILE: /includes/scheduling.php
//
// Availability used to be re-implemented in four places that had already
// drifted apart (the admin reschedule check ignored duration entirely). This
// is the ONE implementation they all now call, which is what lets capacity
// (more than one chair) be added in one place instead of four.
//
// CAPACITY MODEL: a slot is available while the peak number of concurrent
// bookings over the requested window stays BELOW the day's capacity. Capacity
// defaults to 1 everywhere, at which point "peak < 1" is identical to "any
// overlap makes the slot unavailable" — exactly the old behaviour. So shipping
// this with capacity pinned at 1 changes nothing; capacity > 1 is a later,
// separate, owner-approved step.
//
// Duration precedence (unchanged): bookings.duration_mins → variant → service
// → 60. Only 'pending'/'confirmed' bookings occupy the chair — 'completed',
// 'incomplete', 'cancelled', etc. never block a future slot.
//
// Loaded from the foot of includes/helpers.php, so every entry point that
// already requires helpers gets these with no extra require.
// ============================================================

if (!function_exists('getDB')) {
    require_once __DIR__ . '/../config/database.php';
    require_once __DIR__ . '/helpers.php';
}

/** Statuses that actually occupy the chair. */
// 'completed'/'incomplete' added 9 Dec 2026: an owner-made booking marked
// completed ahead of time must still take the time off the website.
const SCHEDULE_ACTIVE_STATUSES = ['pending', 'confirmed', 'completed', 'incomplete'];

/**
 * How many bookings may run concurrently on a given date (Phase C5).
 *
 * Capacity = the number of active stylists available that day. Each stylist can
 * LEAD one concurrent booking; an assistant on the SAME booking shares that one
 * slot (heavy job, two people, one client), so capacity tracks HEADCOUNT, not
 * assignments. With two stylists a 2pm slot already holding one booking can still
 * be booked once more — the owner assigns the second stylist and pays commission.
 * It expands automatically as stylists are added; no setting to maintain.
 *
 * A stylist with a FULL-DAY time-off (a stylist_time_off row with no start_time)
 * covering the date is removed from the count, so the salon can't be overbooked
 * on a short-staffed day. Floored at 1: per-stylist time-off alone can never
 * close the whole salon — real closures use the `availability` table (isDayBlocked).
 *
 * Falls back to the legacy booking_capacity_default setting only if the stylists
 * table is somehow unavailable, so scheduling never hard-fails.
 */
function slotCapacity(string $date): int {
    static $cache = [];
    if (isset($cache[$date])) return $cache[$date];

    // Multi-stylist mode off (the default): a single chair, one booking per slot.
    if (!multiStylistEnabled()) return $cache[$date] = 1;

    $db = getDB();
    try {
        $active = (int) $db->query("SELECT COUNT(*) FROM stylists WHERE is_active = 1")->fetchColumn();
        $off = $db->prepare("SELECT COUNT(DISTINCT st.id)
                             FROM stylists st
                             JOIN stylist_time_off t ON t.stylist_id = st.id
                             WHERE st.is_active = 1 AND t.start_time IS NULL
                               AND ? BETWEEN t.start_date AND t.end_date");
        $off->execute([$date]);
        $cap = $active - (int) $off->fetchColumn();
    } catch (Throwable $e) {
        $cap = (int) getSetting('booking_capacity_default', '1');
    }

    return $cache[$date] = ($cap > 0 ? $cap : 1);
}

/** The one duration precedence rule, as SQL. Requires aliases b, sv, s in scope. */
function bookingDurationExpr(): string {
    return "COALESCE(NULLIF(b.duration_mins,0), NULLIF(sv.duration_mins,0), NULLIF(s.duration_mins,0), 60)";
}

/**
 * SQL condition (on alias b) for bookings that hold their time. Owner rule,
 * 9 Dec 2026: a booking the owner made by hand only holds its time once its
 * deposit is paid; until then clients can still book that time. Admin checks
 * pass $includeUnpaidOwner = true so the owner is still warned about them.
 */
function holdsTimeSql(bool $includeUnpaidOwner): string {
    return $includeUnpaidOwner ? '' : ' AND NOT (b.admin_created = 1 AND b.deposit_paid = 0)';
}

/**
 * Active bookings on a date as ['start'=>unixTs, 'end'=>unixTs] windows.
 * Optionally excludes one booking id (for reschedule) and overrides the statuses.
 * Unpaid owner-made bookings are left out unless $includeUnpaidOwner (admin).
 */
function loadDayBookings(string $date, ?int $excludeBookingId = null, array $statuses = SCHEDULE_ACTIVE_STATUSES, bool $includeUnpaidOwner = false): array {
    $db  = getDB();
    $in  = "'" . implode("','", array_map(fn($s) => str_replace("'", "", $s), $statuses)) . "'";
    $dur = bookingDurationExpr();
    $hold = holdsTimeSql($includeUnpaidOwner);
    $sql = "SELECT b.booked_time, {$dur} AS dur
            FROM bookings b
            JOIN services s ON s.id = b.service_id
            LEFT JOIN service_variants sv ON sv.id = b.variant_id
            WHERE b.booked_date = ? AND b.status IN ({$in}){$hold}";
    $params = [$date];
    if ($excludeBookingId !== null) { $sql .= " AND b.id != ?"; $params[] = $excludeBookingId; }

    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    $out = [];
    $normal = normalDayMins();
    foreach ($stmt->fetchAll() as $row) {
        $bs = strtotime($date . ' ' . $row['booked_time']);
        $d  = (int) $row['dur'];
        // A one-day long appointment (longer than the normal day) has the whole day.
        $out[] = ['start' => $bs, 'end' => $bs + $d * 60, 'whole_day' => $d > $normal];
    }

    // Day 2 of a two-day appointment (owner-approved 23 Nov 2026): same start
    // time, duration_mins is the length of EACH day. Columns may not exist on a
    // database that hasn't run the migration yet, so this never hard-fails.
    try {
        $sql2 = "SELECT b.day2_time, {$dur} AS dur
                 FROM bookings b
                 JOIN services s ON s.id = b.service_id
                 LEFT JOIN service_variants sv ON sv.id = b.variant_id
                 WHERE b.day2_date = ? AND b.day2_time IS NOT NULL AND b.status IN ({$in}){$hold}";
        $p2 = [$date];
        if ($excludeBookingId !== null) { $sql2 .= " AND b.id != ?"; $p2[] = $excludeBookingId; }
        $st2 = $db->prepare($sql2);
        $st2->execute($p2);
        foreach ($st2->fetchAll() as $row) {
            $bs = strtotime($date . ' ' . $row['day2_time']);
            $out[] = ['start' => $bs, 'end' => $bs + ((int) $row['dur']) * 60, 'whole_day' => false];
        }
    } catch (Throwable $e) { /* pre-migration: no two-day bookings yet */ }
    return $out;
}

/** True when any booking in the list has the whole day (a one-day long appointment). */
function dayHasWholeDayBooking(array $bookings): bool {
    foreach ($bookings as $b) { if (!empty($b['whole_day'])) return true; }
    return false;
}

/** Whole day blocked (availability row with time_slot IS NULL). */
function isDayBlocked(string $date): bool {
    $s = getDB()->prepare("SELECT COUNT(*) FROM availability WHERE avail_date = ? AND is_blocked = 1 AND time_slot IS NULL");
    $s->execute([$date]);
    return (int) $s->fetchColumn() > 0;
}

/** A specific HH:MM slot blocked. */
function isSlotBlocked(string $date, string $time): bool {
    $s = getDB()->prepare("SELECT COUNT(*) FROM availability WHERE avail_date = ? AND is_blocked = 1 AND TIME_FORMAT(time_slot,'%H:%i') = ?");
    $s->execute([$date, substr($time, 0, 5)]);
    return (int) $s->fetchColumn() > 0;
}

/** All blocked specific-slot times for a day as 'HH:MM:SS' strings (loaded once). */
function loadBlockedSlots(string $date): array {
    $s = getDB()->prepare("SELECT time_slot FROM availability WHERE avail_date = ? AND is_blocked = 1 AND time_slot IS NOT NULL");
    $s->execute([$date]);
    return array_column($s->fetchAll(), 'time_slot');
}

/** Blocked time RANGES for a day (owner, 12 Dec 2026) as [['start'=>ts,'end'=>ts]].
 *  Rows with end_time set; single-time blocks (no end_time) are not ranges. */
function loadBlockRanges(string $date): array {
    try {
        $s = getDB()->prepare("SELECT time_slot, end_time FROM availability
                               WHERE avail_date = ? AND is_blocked = 1 AND time_slot IS NOT NULL AND end_time IS NOT NULL");
        $s->execute([$date]);
        $out = [];
        foreach ($s->fetchAll() as $r) {
            $a = strtotime($date . ' ' . $r['time_slot']); $b = strtotime($date . ' ' . $r['end_time']);
            if ($b > $a) $out[] = ['start' => $a, 'end' => $b];
        }
        return $out;
    } catch (Throwable $e) { return []; }   // before the end_time column exists
}

/** Does [startTs, startTs + durMins) overlap any blocked range? Touching edges is fine
 *  (an appointment may end exactly when the block starts, or start when it ends). */
function overlapsBlockRange(array $ranges, int $startTs, int $durMins): bool {
    $endTs = $startTs + $durMins * 60;
    foreach ($ranges as $r) { if ($startTs < $r['end'] && $r['start'] < $endTs) return true; }
    return false;
}

/**
 * Peak number of the given bookings that are concurrently in progress at any
 * instant of the window [startTs, startTs + durMins). Concurrency only changes
 * at a booking's start, so we test the window start plus every existing start
 * that falls inside the window — exact, not sampled.
 *
 * @param array $bookings rows of ['start'=>ts,'end'=>ts] (from loadDayBookings)
 *
 * Break between appointments (owner rule, 10 Dec 2026): every appointment is
 * followed by gapBetweenMins() of rest, so each existing booking and the new
 * window are both stretched by the gap before testing overlap. Two bookings
 * therefore need at least that gap between one finishing and the next starting.
 * The gap never pushes a booking past closing time (only overlap uses it).
 */
function peakConcurrency(array $bookings, int $startTs, int $durMins): int {
    $gap   = gapBetweenMins() * 60;
    $endTs = $startTs + $durMins * 60 + $gap;
    foreach ($bookings as &$bk) { $bk['end'] += $gap; }
    unset($bk);

    $instants = [$startTs];
    foreach ($bookings as $b) {
        if ($b['start'] > $startTs && $b['start'] < $endTs) $instants[] = $b['start'];
    }

    $peak = 0;
    foreach ($instants as $t) {
        $n = 0;
        foreach ($bookings as $b) {
            if ($b['start'] <= $t && $t < $b['end']) $n++;
        }
        if ($n > $peak) $peak = $n;
    }
    return $peak;
}

/**
 * Is [date time, +durMins) bookable? Honours full-day and specific-slot blocks,
 * then capacity: available while peak concurrent existing bookings stay below
 * the day's capacity. At capacity 1 this is exactly "no overlap".
 *
 * The optional 4th argument excludes a booking from the check (reschedule),
 * matching the old 3-argument signature for existing callers.
 */
function isSlotAvailable(string $date, string $time, int $newDurMins = 60, ?int $excludeBookingId = null, bool $includeUnpaidOwner = false): bool {
    if ($newDurMins < 1) $newDurMins = 60;
    if (isDayBlocked($date)) return false;
    if (isSlotBlocked($date, $time)) return false;

    $startTs  = strtotime($date . ' ' . $time);
    if (overlapsBlockRange(loadBlockRanges($date), $startTs, $newDurMins)) return false;
    $bookings = loadDayBookings($date, $excludeBookingId, SCHEDULE_ACTIVE_STATUSES, $includeUnpaidOwner);
    // Long appointments take the whole day: nothing else that day, either way round.
    if (dayHasWholeDayBooking($bookings)) return false;
    if (isLongDuration($newDurMins)) return count($bookings) === 0 && count(loadBlockedSlots($date)) === 0;
    return peakConcurrency($bookings, $startTs, $newDurMins) < slotCapacity($date);
}

/**
 * Whether a specific stylist has NO other booking overlapping this window.
 * A person is not a room: regardless of slotCapacity(), one stylist can only be
 * in one place at a time. Used as an ADVISORY warning in the assignment picker
 * (Phase C5) so the owner doesn't accidentally put the same stylist on two
 * concurrent bookings — it never blocks. Excludes the booking being assigned so
 * an existing assignment to it isn't counted as a clash, and voided assignments
 * don't count.
 */
function isStylistFree(string $date, string $time, int $durMins, int $stylistId, ?int $excludeBookingId = null): bool {
    if ($durMins < 1) $durMins = 60;
    $db  = getDB();
    $dur = bookingDurationExpr();
    $in  = "'" . implode("','", SCHEDULE_ACTIVE_STATUSES) . "'";
    $sql = "SELECT b.booked_time, {$dur} AS dur
            FROM booking_assignments ba
            JOIN bookings b ON b.id = ba.booking_id
            JOIN services s ON s.id = b.service_id
            LEFT JOIN service_variants sv ON sv.id = b.variant_id
            WHERE ba.stylist_id = ? AND b.booked_date = ? AND b.status IN ({$in})
              AND ba.earnings_status <> 'void'";
    $params = [$stylistId, $date];
    if ($excludeBookingId !== null) { $sql .= " AND b.id != ?"; $params[] = $excludeBookingId; }

    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    $startTs = strtotime($date . ' ' . $time);
    $endTs   = $startTs + $durMins * 60;
    foreach ($stmt->fetchAll() as $row) {
        $bs = strtotime($date . ' ' . $row['booked_time']);
        $be = $bs + ((int) $row['dur']) * 60;
        if ($bs < $endTs && $startTs < $be) return false;   // overlaps
    }
    return true;
}

// ── Bank holidays (owner rule, 11 Dec 2026): a fee added to the price of any
// appointment on a bank holiday in England & Wales. Worked out by rule (no
// outside lookup); one-off holidays (e.g. a royal event) go in the setting
// extra_bank_holidays as YYYY-MM-DD dates separated by commas.

/** England & Wales bank holidays for a year, as 'Y-m-d' => name. Christmas Day,
 *  Boxing Day and New Year's Day count on the day itself AND on the weekday
 *  substitute when they fall at a weekend. */
function ukBankHolidays(int $year): array {
    static $cache = [];
    if (isset($cache[$year])) return $cache[$year];
    $d = fn(int $m, int $day) => mktime(12, 0, 0, $m, $day, $year);
    $ymd = fn(int $ts) => date('Y-m-d', $ts);
    $out = [];
    // New Year's Day (+ Monday substitute)
    $ny = $d(1, 1); $out[$ymd($ny)] = "New Year's Day";
    $w = (int)date('N', $ny); if ($w >= 6) $out[$ymd($ny + (8 - $w) * 86400)] = "New Year's Day (substitute)";
    // Easter (anonymous Gregorian algorithm)
    $a = $year % 19; $b = intdiv($year, 100); $c = $year % 100; $dd = intdiv($b, 4); $e = $b % 4;
    $f = intdiv($b + 8, 25); $g = intdiv($b - $f + 1, 3); $h = (19 * $a + $b - $dd - $g + 15) % 30;
    $i = intdiv($c, 4); $k = $c % 4; $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7; $m = intdiv($a + 11 * $h + 22 * $l, 451);
    $em = intdiv($h + $l - 7 * $m + 114, 31); $ed = (($h + $l - 7 * $m + 114) % 31) + 1;
    $easter = $d($em, $ed);
    $out[$ymd($easter - 2 * 86400)] = 'Good Friday';
    $out[$ymd($easter + 86400)]     = 'Easter Monday';
    // First Monday of May, last Monday of May, last Monday of August
    $firstMon = function (int $m) use ($d) { $t = $d($m, 1); return $t + ((8 - (int)date('N', $t)) % 7) * 86400; };
    $lastMon  = function (int $m) use ($d, $year) { $t = mktime(12, 0, 0, $m + 1, 0, $year); return $t - (((int)date('N', $t) - 1) * 86400); };
    $out[$ymd($firstMon(5))] = 'Early May bank holiday';
    $out[$ymd($lastMon(5))]  = 'Spring bank holiday';
    $out[$ymd($lastMon(8))]  = 'Summer bank holiday';
    // Christmas Day and Boxing Day (+ substitutes)
    $xm = $d(12, 25); $bx = $d(12, 26);
    $out[$ymd($xm)] = 'Christmas Day'; $out[$ymd($bx)] = 'Boxing Day';
    $wx = (int)date('N', $xm);
    if ($wx === 5) $out[$ymd($d(12, 28))] = 'Boxing Day (substitute)';                       // Boxing Day on Saturday
    if ($wx === 6) { $out[$ymd($d(12, 27))] = 'Christmas Day (substitute)'; $out[$ymd($d(12, 28))] = 'Boxing Day (substitute)'; }
    if ($wx === 7) $out[$ymd($d(12, 27))] = 'Christmas Day (substitute)';                    // Boxing Day is the Monday
    // One-off extras from settings
    foreach (explode(',', (string) getSetting('extra_bank_holidays', '')) as $x) {
        $x = trim($x);
        if (preg_match('/^' . $year . '-\d{2}-\d{2}$/', $x)) $out[$x] = 'Bank holiday';
    }
    ksort($out);
    return $cache[$year] = $out;
}

/** True when the date (Y-m-d) is a bank holiday in England & Wales. */
function isBankHoliday(string $date): bool {
    $y = (int) substr($date, 0, 4);
    return $y > 2000 && isset(ukBankHolidays($y)[substr($date, 0, 10)]);
}

/** The bank holiday fee in £ (setting bank_holiday_fee, default 30). */
function bankHolidayFee(): float {
    return max(0.0, (float) getSetting('bank_holiday_fee', '30'));
}

/**
 * After a reschedule (owner, 22 Dec 2026): if the appointment now falls on a
 * bank holiday (either day of a two-day one) and had no bank holiday fee, the
 * fee is added to the price and to the balance due on the day. Moved off a bank
 * holiday: the fee comes off again (balance never below 0). Returns the change
 * in £ (+fee, -fee or 0). Guarded on the old value so it can't apply twice.
 */
function applyBankHolidayFeeAfterMove(PDO $db, int $bookingId): float {
    $q = $db->prepare("SELECT booked_date, day2_date, bank_holiday_fee FROM bookings WHERE id = ?");
    $q->execute([$bookingId]);
    $b = $q->fetch();
    if (!$b) return 0.0;
    $old  = round((float)$b['bank_holiday_fee'], 2);
    $isBh = isBankHoliday((string)$b['booked_date']) || (!empty($b['day2_date']) && isBankHoliday((string)$b['day2_date']));
    $new  = $isBh ? ($old > 0 ? $old : round(bankHolidayFee(), 2)) : 0.0;
    $diff = round($new - $old, 2);
    if ($diff == 0.0) return 0.0;
    $u = $db->prepare("UPDATE bookings SET bank_holiday_fee = ?, total_price = total_price + ?,
                              remaining_balance = GREATEST(0, remaining_balance + ?)
                        WHERE id = ? AND bank_holiday_fee = ?");
    $u->execute([$new, $diff, $diff, $bookingId, $old]);
    return $u->rowCount() > 0 ? $diff : 0.0;
}

/** Minutes of rest required between one appointment finishing and the next starting (setting gap_between_mins, default 60). */
function gapBetweenMins(): int {
    $v = (int) getSetting('gap_between_mins', '60');
    return max(0, min(240, $v));
}

/**
 * Opening hours: the ONE source for every time grid (website slots, admin new
 * booking, admin calendar blocks, the app). Settings `day_start_time` /
 * `day_end_time` (HH:MM; the end is when the last appointment must finish).
 * Returns ['start' => 'HH:MM', 'end' => 'HH:MM'], falling back to 09:30–21:00
 * when a setting is missing or malformed. (Was 19:00; owner moved it to 9pm on 9 Dec 2026.)
 */
const DAY_START_DEFAULT = '09:30';
const DAY_END_DEFAULT   = '21:00';   // appointments must finish by 9pm (owner, 9 Dec 2026)
function businessHours(?string $date = null): array {
    $norm = function (string $v, string $def): string {
        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) ? $v : $def;
    };
    $start = $norm(trim((string) getSetting('day_start_time', DAY_START_DEFAULT)), DAY_START_DEFAULT);
    $end   = $norm(trim((string) getSetting('day_end_time',   DAY_END_DEFAULT)),   DAY_END_DEFAULT);
    if (strcmp($end, $start) <= 0) { $start = DAY_START_DEFAULT; $end = DAY_END_DEFAULT; }
    // Earlier start on chosen weekdays (owner, 10 Dec 2026: 8am every day except
    // Monday and Tuesday). Only applies when the date is known; never later
    // than the normal start.
    if ($date !== null && ($early = earlyStartFor($date)) !== null && strcmp($early, $start) < 0) {
        $start = $early;
    }
    return ['start' => $start, 'end' => $end];
}

/** Settings `early_start_days`: ISO weekdays (1 = Mon … 7 = Sun) that open early. Default Wed–Sun. */
const EARLY_START_DEFAULT      = '08:00';
const EARLY_START_DAYS_DEFAULT = '3,4,5,6,7';
function earlyStartDays(): array {
    $raw  = (string) getSetting('early_start_days', EARLY_START_DAYS_DEFAULT);
    $days = array_values(array_unique(array_filter(array_map('intval', explode(',', $raw)), fn($d) => $d >= 1 && $d <= 7)));
    sort($days);
    return $days;
}

/** The early first-appointment time for $date ('Y-m-d'), or null when that weekday uses the normal start. */
function earlyStartFor(string $date): ?string {
    $ts = strtotime($date);
    if ($ts === false || !in_array((int) date('N', $ts), earlyStartDays(), true)) return null;
    $t = trim((string) getSetting('early_start_time', EARLY_START_DEFAULT));
    return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t) ? $t : null;
}

/** The earliest opening across the week (for time pickers before a date is chosen). */
function earliestOpening(): string {
    $h = businessHours();
    if (earlyStartDays()) {
        $t = trim((string) getSetting('early_start_time', EARLY_START_DEFAULT));
        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t) && strcmp($t, $h['start']) < 0) return $t;
    }
    return $h['start'];
}

/** Does an appointment at $time ('HH:MM[:SS]') lasting $durMins fit inside opening hours? */
function withinBusinessHours(string $time, int $durMins, ?string $date = null): bool {
    $h = isLongDuration($durMins) ? longDayWindow() : businessHours($date);
    $t = strtotime('2000-01-01 ' . $time);
    if ($t === false) return false;
    return $t >= strtotime('2000-01-01 ' . $h['start'])
        && $t + max(1, $durMins) * 60 <= strtotime('2000-01-01 ' . $h['end']);
}

/** Length of the normal day in minutes (opening to closing). */
function normalDayMins(): int {
    $h = businessHours();
    return (int) ((strtotime('2000-01-01 ' . $h['end']) - strtotime('2000-01-01 ' . $h['start'])) / 60);
}

/** A "long appointment": longer than the normal day (e.g. 12–15 hour styles). */
function isLongDuration(int $durMins): bool {
    return $durMins > normalDayMins();
}

/**
 * Hours for a ONE-DAY long appointment (owner-approved 23 Nov 2026): earliest
 * start / latest finish from Settings `long_day_start` / `long_day_end`
 * (defaults 07:00 / 22:00), never narrower than the normal day.
 */
function longDayWindow(): array {
    $norm = function (string $v, string $def): string {
        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) ? $v : $def;
    };
    $h     = businessHours();
    $start = $norm(trim((string) getSetting('long_day_start', '07:00')), '07:00');
    $end   = $norm(trim((string) getSetting('long_day_end',   '22:00')), '22:00');
    if (strcmp($start, $h['start']) > 0) $start = $h['start'];
    if (strcmp($end,   $h['end'])   < 0) $end   = $h['end'];
    return ['start' => $start, 'end' => $end];
}

/** Two-day option: each day is half the time (rounded up), same start both days. */
function twoDayPartMins(int $totalMins): int {
    return (int) ceil(max(1, $totalMins) / 2);
}

/** Extra charge for spreading a long style over two days (Settings `two_day_fee`, default £30). */
function twoDayFee(): float {
    return max(0.0, round((float) getSetting('two_day_fee', '30'), 2));
}

/** The reason a time is refused for being outside opening hours (shown in admin + app). */
function outsideHoursMessage(?string $date = null): string {
    $h = businessHours($date);
    return 'That appointment would start before opening (' . date('g:i A', strtotime($h['start'])) . ') or finish after closing ('
         . date('g:i A', strtotime($h['end'])) . '). Pick an earlier time, or change the hours in Settings.';
}

/** Start times ('HH:MM') from opening to the last start that still fits a step before closing. */
function dayTimeGrid(int $stepMins = 30, bool $includeLongDay = false): array {
    $h = $includeLongDay ? longDayWindow() : businessHours();
    if (!$includeLongDay) $h['start'] = earliestOpening();   // date not known yet: offer the earliest; saving checks the day
    $out = [];
    for ($t = strtotime('2000-01-01 ' . $h['start']); $t < strtotime('2000-01-01 ' . $h['end']); $t += $stepMins * 60) {
        $out[] = date('H:i', $t);
    }
    return $out;
}

/**
 * The bookable-slots grid for a day — replaces the inline copy in the public
 * `slots` API endpoint, producing the identical array of
 * ['time'=>'HH:MM:SS', 'label'=>'g:i A', 'available'=>bool].
 *
 * $opts: day_start / day_end (default: businessHours()), step_mins (30),
 *        buffer_hours (int|null → falls back to the booking_buffer_hours setting).
 */
function availableSlotsForDay(string $date, int $newDurMins, array $opts = []): array {
    if ($newDurMins < 1) $newDurMins = 60;
    $isLong   = isLongDuration($newDurMins);
    $hours    = $isLong ? longDayWindow() : businessHours($date);
    $dayStart = strtotime($date . ' ' . ($opts['day_start'] ?? $hours['start']) . ':00');
    $dayEnd   = strtotime($date . ' ' . ($opts['day_end']   ?? $hours['end'])   . ':00');
    $step     = (int) ($opts['step_mins'] ?? 30) * 60;
    $newSecs  = $newDurMins * 60;
    $capacity = slotCapacity($date);

    $bufferHours = array_key_exists('buffer_hours', $opts) && $opts['buffer_hours'] !== null
        ? (int) $opts['buffer_hours']
        : (int) getSetting('booking_buffer_hours', '0');
    $cutoffTime = time() + $bufferHours * 3600;
    $isToday    = ($date === date('Y-m-d'));

    $dayBlocked   = isDayBlocked($date);
    $blockedSlots = loadBlockedSlots($date);   // loaded once, matching the old endpoint
    $blockRanges  = loadBlockRanges($date);
    $bookings     = loadDayBookings($date);
    // Whole-day rules: a day with a long appointment takes nothing else, and a
    // long appointment needs an empty day (no bookings, no blocked times).
    if (dayHasWholeDayBooking($bookings) || ($isLong && (count($bookings) > 0 || count($blockedSlots) > 0))) {
        $dayBlocked = true;
    }

    $slots = [];
    for ($t = $dayStart; $t < $dayEnd; $t += $step) {
        $ts    = date('H:i:s', $t);
        $label = date('g:i A', $t);

        // Must finish by day end.
        if ($t + $newSecs > $dayEnd) { $slots[] = ['time' => $ts, 'label' => $label, 'available' => false]; continue; }
        // Past / too-soon (today only).
        if ($isToday && $t < $cutoffTime) { $slots[] = ['time' => $ts, 'label' => $label, 'available' => false]; continue; }
        // Blocks.
        if ($dayBlocked || in_array($ts, $blockedSlots, true) || overlapsBlockRange($blockRanges, $t, $newDurMins)) { $slots[] = ['time' => $ts, 'label' => $label, 'available' => false]; continue; }
        // Capacity / overlap.
        $available = peakConcurrency($bookings, $t, $newDurMins) < $capacity;
        $slots[] = ['time' => $ts, 'label' => $label, 'available' => $available];
    }
    return $slots;
}

/**
 * Start times for a TWO-DAY long appointment: day 1 = $date, day 2 = the next
 * day, same start, each day twoDayPartMins($totalMins) long, within normal
 * hours. A time is available only when it is free on BOTH days.
 * Returns the same shape as availableSlotsForDay() plus 'day2' => 'Y-m-d'.
 */
function availableTwoDaySlots(string $date, int $totalMins, array $opts = []): array {
    $part  = twoDayPartMins($totalMins);
    $next  = date('Y-m-d', strtotime($date . ' +1 day'));
    $day1  = availableSlotsForDay($date, $part, $opts);
    $day2  = [];
    foreach (availableSlotsForDay($next, $part, $opts) as $sl) $day2[$sl['time']] = $sl['available'];
    foreach ($day1 as &$sl) {
        $sl['available'] = $sl['available'] && !empty($day2[$sl['time']]);
        $sl['day2']      = $next;
    }
    unset($sl);
    return $day1;
}

/**
 * Admin/app reschedule check for one day of a booking (excluding the booking
 * itself): overlap/capacity plus the long-appointment whole-day rules.
 * Returns null when the time is free, else a short reason.
 */
function rescheduleClash(string $date, string $time, int $durMins, int $excludeBookingId): ?string {
    $others = loadDayBookings($date, $excludeBookingId, SCHEDULE_ACTIVE_STATUSES, true);
    if (dayHasWholeDayBooking($others)) return 'That day already has a long (whole-day) appointment.';
    if (isLongDuration($durMins) && count($others) > 0) return 'A long appointment needs the whole day, and that day already has a booking.';
    if (peakConcurrency($others, strtotime($date . ' ' . $time), $durMins) >= slotCapacity($date)) return 'That time overlaps another booking.';
    if (overlapsBlockRange(loadBlockRanges($date), strtotime($date . ' ' . $time), $durMins)) return 'That time overlaps a blocked time in your calendar.';
    return null;
}

/**
 * For the pay link of an owner-made booking: has someone else taken its time
 * while it was unpaid (it held nothing until paid)? Returns null when the time
 * is still free, else a short reason. Never blocks on a lookup error.
 */
function unpaidOwnerBookingClash(int $bookingId): ?string {
    try {
        $st = getDB()->prepare("SELECT b.booked_date, b.booked_time, b.day2_date, b.day2_time, " . bookingDurationExpr() . " AS dur
            FROM bookings b JOIN services s ON s.id = b.service_id
            LEFT JOIN service_variants sv ON sv.id = b.variant_id WHERE b.id = ?");
        $st->execute([$bookingId]);
        $r = $st->fetch();
        if (!$r) return null;
        $days = [[$r['booked_date'], $r['booked_time']]];
        if (!empty($r['day2_date']) && !empty($r['day2_time'])) $days[] = [$r['day2_date'], $r['day2_time']];
        foreach ($days as [$d, $t]) {
            $others = loadDayBookings($d, $bookingId);
            if (dayHasWholeDayBooking($others)
                || peakConcurrency($others, strtotime($d . ' ' . $t), (int)$r['dur']) >= slotCapacity($d)) {
                return 'Sorry, this appointment time has since been booked by someone else.';
            }
        }
    } catch (Throwable $e) {
        error_log('unpaidOwnerBookingClash: ' . $e->getMessage());
    }
    return null;
}
