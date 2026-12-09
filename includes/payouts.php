<?php
// ============================================================
// BraidedbyAGB — Stylist payouts (settlement of earned wages)
// FILE: /includes/payouts.php
//
// A payout PAYS a stylist the assignments they have EARNED but not yet been
// paid for (Phase C3 marks assignments 'earned' when their booking completes).
// Creating a payout:
//   1. sums the stylist's earned + unpaid assignments (commission vs hourly),
//   2. writes a stylist_payouts row (commission_total + hourly_total +
//      adjustment = amount — the table's invariant),
//   3. LOCKS those assignments to the payout (payout_id set) so they can never
//      be edited or paid twice.
//
// Voiding reverses both (unlock assignments, delete the row) so an owner
// mistake is fully recoverable. (Accounting entries removed 9 Dec 2026.)
//
// Assumes config/database.php + includes/helpers.php.
// ============================================================

if (!function_exists('getSetting')) {
    require_once __DIR__ . '/../config/database.php';
    require_once __DIR__ . '/helpers.php';
}

/**
 * Create and record a payout for everything a stylist is currently owed.
 * $opts: adjustment, method, reference, notes, payout_date, period_start,
 * period_end, created_by. Atomic — all-or-nothing.
 *
 * @return array ['ok'=>bool, 'error'?=>string, 'payout_id'?=>int, 'amount'?=>float]
 */
function createStylistPayout(PDO $db, int $stylistId, array $opts = []): array {
    $st = $db->prepare("SELECT name FROM stylists WHERE id = ?");
    $st->execute([$stylistId]);
    $name = (string)($st->fetchColumn() ?: '');
    if ($name === '') return ['ok' => false, 'error' => 'Stylist not found.'];

    $adjustment = round((float)($opts['adjustment'] ?? 0), 2);
    $method    = in_array($opts['method'] ?? '', ['bank_transfer','cash','other'], true) ? $opts['method'] : 'bank_transfer';
    $date      = $opts['payout_date'] ?? date('Y-m-d');
    $ps        = $opts['period_start'] ?: null;
    $pe        = $opts['period_end']   ?: null;
    $reference = (string)($opts['reference'] ?? '');
    $notes     = (string)($opts['notes'] ?? '');
    $createdBy = (int)($opts['created_by'] ?? 0) ?: null;

    $db->beginTransaction();
    try {
        // Lock the exact rows we will settle for the duration of the transaction,
        // so a concurrent payout can't grab any between the read and the update.
        $sel = $db->prepare("SELECT id, pay_model, earnings_amount FROM booking_assignments
                             WHERE stylist_id = ? AND earnings_status = 'earned' AND payout_id IS NULL
                             FOR UPDATE");
        $sel->execute([$stylistId]);
        $rows = $sel->fetchAll();

        $commission = 0.0; $hourly = 0.0;
        foreach ($rows as $r) {
            if ($r['pay_model'] === 'hourly') $hourly     += (float)$r['earnings_amount'];
            else                              $commission += (float)$r['earnings_amount'];
        }
        $commission = round($commission, 2);
        $hourly     = round($hourly, 2);
        $amount     = round($commission + $hourly + $adjustment, 2);

        if (!$rows && abs($adjustment) < 0.005) { $db->rollBack(); return ['ok' => false, 'error' => 'Nothing to pay out.']; }
        if ($amount <= 0.005)                    { $db->rollBack(); return ['ok' => false, 'error' => 'Payout total must be greater than zero.']; }

        $ins = $db->prepare("INSERT INTO stylist_payouts
            (stylist_id, payout_date, period_start, period_end, commission_total, hourly_total, adjustment, amount, method, reference, notes, created_by)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?)");
        $ins->execute([$stylistId, $date, $ps, $pe, $commission, $hourly, $adjustment, $amount, $method, $reference, $notes, $createdBy]);
        $payoutId = (int)$db->lastInsertId();

        if ($rows) {
            $ids = implode(',', array_map(fn($r) => (int)$r['id'], $rows));
            $db->exec("UPDATE booking_assignments SET payout_id = $payoutId WHERE id IN ($ids)");
        }

        $db->commit();
        return ['ok' => true, 'payout_id' => $payoutId, 'amount' => $amount];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('createStylistPayout(' . $stylistId . '): ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Could not record the payout.'];
    }
}

/**
 * Void a payout: unlock its assignments back to owed, and remove the payout row.
 * Atomic. Returns ['ok'=>bool, 'error'?=>string].
 */
function voidStylistPayout(PDO $db, int $payoutId): array {
    $s = $db->prepare("SELECT * FROM stylist_payouts WHERE id = ?");
    $s->execute([$payoutId]);
    $p = $s->fetch();
    if (!$p) return ['ok' => false, 'error' => 'Payout not found.'];

    $db->beginTransaction();
    try {
        // Unlock the assignments — they are owed again.
        $db->prepare("UPDATE booking_assignments SET payout_id = NULL WHERE payout_id = ?")->execute([$payoutId]);
        // Remove the payout row.
        $db->prepare("DELETE FROM stylist_payouts WHERE id = ?")->execute([$payoutId]);

        $db->commit();
        return ['ok' => true];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('voidStylistPayout(' . $payoutId . '): ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Could not void the payout.'];
    }
}
