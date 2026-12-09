<?php
// ============================================================
// BraidedbyAGB — Training academy helpers (enrolment + payment)
// FILE: /includes/courses.php
//
// Shared logic for course seats and keeping an enrolment's payment_status
// derived from what has actually been paid. Used by admin/enrolments.php
// (manual/waived) and the Stripe finalizer (online payment). Assumes config + helpers.
// ============================================================

if (!function_exists('getSetting')) {
    require_once __DIR__ . '/../config/database.php';
    require_once __DIR__ . '/helpers.php';
}

/** Seats left in a cohort (never negative). Non-withdrawn enrolments occupy a seat. */
function cohortSeatsLeft(PDO $db, int $cohortId): int {
    $c = $db->prepare("SELECT seats FROM course_cohorts WHERE id=?");
    $c->execute([$cohortId]);
    $seats = (int)($c->fetchColumn() ?: 0);
    $t = $db->prepare("SELECT COUNT(*) FROM course_enrolments WHERE cohort_id=? AND status<>'withdrawn'");
    $t->execute([$cohortId]);
    return max(0, $seats - (int)$t->fetchColumn());
}

/**
 * Recompute an enrolment's amount_paid + payment_status from its succeeded
 * payments. Called after any payment is recorded (manual or Stripe).
 */
function refreshEnrolmentPayment(PDO $db, int $enrolmentId): void {
    $e = $db->prepare("SELECT amount_due, payment_status FROM course_enrolments WHERE id=?");
    $e->execute([$enrolmentId]);
    $enr = $e->fetch();
    if (!$enr) return;
    // 'waived' is a deliberate admin state — don't let a £0 recompute flip it.
    if ($enr['payment_status'] === 'waived') return;

    $s = $db->prepare("SELECT COALESCE(SUM(amount),0) FROM course_payments WHERE enrolment_id=? AND status='succeeded'");
    $s->execute([$enrolmentId]);
    $paid = round((float)$s->fetchColumn(), 2);
    $due  = round((float)$enr['amount_due'], 2);

    $status = 'unpaid';
    if ($paid > 0.005 && $due > 0.005 && $paid + 0.005 < $due) $status = 'deposit_paid';
    elseif ($paid > 0.005 && ($due <= 0.005 || $paid + 0.005 >= $due)) $status = 'paid';

    $db->prepare("UPDATE course_enrolments SET amount_paid=?, payment_status=? WHERE id=?")
       ->execute([$paid, $status, $enrolmentId]);
}
