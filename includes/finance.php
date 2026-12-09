<?php
// ============================================================
// BraidedbyAGB — Shop stock + products bought with bookings
// FILE: /includes/finance.php  (loaded at the foot of helpers.php)
//
// Stock comes off when an order is live and goes back if it is cancelled or
// refunded; products bought with a booking follow that booking (paid + stock
// out while it's live, cancelled + stock back if it falls through).
// Self-healing: every path can call these, and the scheduler's sweep (job 14)
// fixes anything a path missed.
//
// (The accounting ledger, expenses, refunds log and reports that used to live
// here were removed at the owner's request, 9 Dec 2026.)
// ============================================================

const FINANCE_DEAD_BOOKING = ['cancelled', 'rejected', 'late_cancelled', 'no_show'];

/** Which variant row holds stock for an item: its own, else the product's only variant, else none. */
function stockVariantFor(PDO $db, int $productId, ?int $variantId): ?int {
    if ($variantId) return $variantId;
    $q = $db->prepare("SELECT id FROM product_variants WHERE product_id = ? LIMIT 2");
    $q->execute([$productId]);
    $ids = $q->fetchAll(PDO::FETCH_COLUMN);
    return count($ids) === 1 ? (int)$ids[0] : null;   // several colours/sizes: can't tell which
}

function adjustOrderStock(PDO $db, int $orderId, int $sign): void {
    $items = $db->prepare("SELECT product_id, variant_id, quantity FROM order_items WHERE order_id = ?");
    $items->execute([$orderId]);
    foreach ($items->fetchAll() as $it) {
        $vid = stockVariantFor($db, (int)$it['product_id'], $it['variant_id'] !== null ? (int)$it['variant_id'] : null);
        if (!$vid || (int)$it['quantity'] < 1) continue;
        if ($sign < 0) $db->prepare("UPDATE product_variants SET stock_qty = GREATEST(0, stock_qty - ?) WHERE id = ?")->execute([(int)$it['quantity'], $vid]);
        else           $db->prepare("UPDATE product_variants SET stock_qty = stock_qty + ? WHERE id = ?")->execute([(int)$it['quantity'], $vid]);
    }
}

/** Shop order: cancelled/refunded with stock taken → put it back. Idempotent via orders.stock_deducted. */
function syncOrderStock(PDO $db, int $orderId): void {
    $q = $db->prepare("SELECT status, stock_deducted, from_pipeline FROM orders WHERE id = ?");
    $q->execute([$orderId]);
    $o = $q->fetch();
    if (!$o || (int)$o['from_pipeline'] === 1) return;   // pipeline orders follow their booking
    $dead = in_array($o['status'], ['cancelled', 'refunded'], true);
    if ($dead && (int)$o['stock_deducted'] === 1) {
        adjustOrderStock($db, $orderId, +1);
        // 3 = "we put it back": lets a reinstated order take it again (0 = never taken).
        $db->prepare("UPDATE orders SET stock_deducted = 3 WHERE id = ?")->execute([$orderId]);
    } elseif (!$dead && (int)$o['stock_deducted'] === 3) {
        adjustOrderStock($db, $orderId, -1);
        $db->prepare("UPDATE orders SET stock_deducted = 1 WHERE id = ?")->execute([$orderId]);
    }
}

/** Products bought with a booking follow it: paid + stock out while it's live; cancelled + stock back if it falls through. */
function syncPipelineOrders(PDO $db, int $bookingId): void {
    $b = $db->prepare("SELECT status, deposit_paid FROM bookings WHERE id = ?");
    $b->execute([$bookingId]);
    $bk = $b->fetch();
    if (!$bk) return;
    $dead = in_array($bk['status'], FINANCE_DEAD_BOOKING, true);
    $live = !$dead && ((int)$bk['deposit_paid'] === 1 || $bk['status'] === 'completed');
    $os = $db->prepare("SELECT id, status, payment_status, stock_deducted FROM orders WHERE booking_id = ? AND from_pipeline = 1");
    $os->execute([$bookingId]);
    foreach ($os->fetchAll() as $o) {
        $oid = (int)$o['id'];
        if ($dead && $o['status'] !== 'cancelled') $db->prepare("UPDATE orders SET status = 'cancelled' WHERE id = ?")->execute([$oid]);
        if ($live && $o['status'] === 'cancelled') $db->prepare("UPDATE orders SET status = 'pending' WHERE id = ?")->execute([$oid]);   // booking reinstated
        if ($live && ($o['payment_status'] ?? '') !== 'paid') $db->prepare("UPDATE orders SET payment_status = 'paid' WHERE id = ?")->execute([$oid]);
        // stock_deducted 2 = from before stock tracking existed: never touch its stock.
        if ((int)$o['stock_deducted'] === 2) continue;
        if ($live && (int)$o['stock_deducted'] === 0) {
            adjustOrderStock($db, $oid, -1);
            $db->prepare("UPDATE orders SET stock_deducted = 1 WHERE id = ?")->execute([$oid]);
        } elseif (!$live && (int)$o['stock_deducted'] === 1) {
            adjustOrderStock($db, $oid, +1);
            $db->prepare("UPDATE orders SET stock_deducted = 0 WHERE id = ?")->execute([$oid]);
        }
    }
}

/** Products bought with a booking (called from onBookingStatusChanged + finalizers). */
function syncBookingExtras(PDO $db, int $bookingId): void {
    try { syncPipelineOrders($db, $bookingId); } catch (Throwable $e) { error_log("syncPipelineOrders($bookingId): " . $e->getMessage()); }
}

/** Stock for one shop order (called when its status or payment changes). */
function syncOrderExtras(PDO $db, int $orderId): void {
    try { syncOrderStock($db, $orderId); } catch (Throwable $e) { error_log("syncOrderStock($orderId): " . $e->getMessage()); }
}

/** Scheduler job 14: bring stock in line for every order and booking with products. Returns counts. */
function financeSweep(PDO $db): array {
    $n = ['orders' => 0, 'bookings' => 0];
    foreach ($db->query("SELECT id FROM orders WHERE from_pipeline = 0 AND (payment_status = 'paid' OR status IN ('cancelled','refunded'))")->fetchAll(PDO::FETCH_COLUMN) as $oid) {
        syncOrderExtras($db, (int)$oid); $n['orders']++;
    }
    foreach ($db->query("SELECT DISTINCT b.id FROM bookings b JOIN orders o ON o.booking_id = b.id AND o.from_pipeline = 1")->fetchAll(PDO::FETCH_COLUMN) as $bid) {
        syncBookingExtras($db, (int)$bid); $n['bookings']++;
    }
    return $n;
}
