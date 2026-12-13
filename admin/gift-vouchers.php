<?php
// ============================================================
// BraidedbyAGB — Admin: Gift vouchers (owner-approved 13 Dec 2026)
// FILE: /admin/gift-vouchers.php   (URL: /admin/gift-vouchers.php)
// See every voucher and what is left on it; issue one for a voucher sold on
// WhatsApp / bank transfer / cash; change a balance (e.g. give money back
// after a cancelled booking); stop a voucher; resend its email.
// ============================================================
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/vouchers.php';
requireAdmin();
$db = getDB();
$pageTitle = 'Gift Vouchers';

$msg = ''; $err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    try {
        if (!verifyCsrf($_POST['csrf_token'] ?? '')) throw new RuntimeException('Security check failed. Please refresh and try again.');

        if ($action === 'issue') {
            $amount = round((float)($_POST['amount'] ?? 0), 2);
            $buyer  = mb_substr(trim(sanitize($_POST['buyer_name'] ?? '')), 0, 120);
            $bEmail = strtolower(trim((string)($_POST['buyer_email'] ?? '')));
            $recip  = mb_substr(trim(sanitize($_POST['recipient_name'] ?? '')), 0, 120);
            $rEmail = strtolower(trim((string)($_POST['recipient_email'] ?? '')));
            $msgTxt = mb_substr(trim(sanitize($_POST['message'] ?? '')), 0, 300);
            $email  = !empty($_POST['send_email']);
            if ($amount < 1 || $amount > 2000) throw new RuntimeException('Please enter an amount between £1 and £2,000.');
            if ($buyer === '' || !validateEmail($bEmail)) throw new RuntimeException("Please enter the buyer's name and email.");
            if ($recip === '') $recip = $buyer;
            if ($rEmail !== '' && !validateEmail($rEmail)) throw new RuntimeException("The recipient's email doesn't look right.");
            $code = voucherNewCode($db);
            $db->prepare("INSERT INTO gift_vouchers (code, amount, balance, status, buyer_name, buyer_email, recipient_name, recipient_email, message, send_to, source, paid_at, expires_at)
                          VALUES (?,?,?,'active',?,?,?,?,?,?,'admin',NOW(),DATE_ADD(CURDATE(), INTERVAL " . VOUCHER_VALID_MONTHS . " MONTH))")
               ->execute([$code, $amount, $amount, $buyer, $bEmail, $recip, $rEmail ?: null, $msgTxt ?: null, $rEmail ? 'recipient' : 'buyer']);
            $vid = (int)$db->lastInsertId();
            if ($email) { try { voucherSendEmails($db, $vid); } catch (Throwable $e) { error_log('admin voucher email: ' . $e->getMessage()); } }
            $msg = "Voucher {$code} for £" . number_format($amount, 2) . ' created' . ($email ? ' and emailed.' : '.');

        } elseif ($action === 'balance') {
            $vid = (int)($_POST['voucher_id'] ?? 0);
            $new = round((float)($_POST['new_balance'] ?? -1), 2);
            $why = mb_substr(trim(sanitize($_POST['note'] ?? '')), 0, 200) ?: 'Changed by owner';
            if ($new < 0 || $new > 2000) throw new RuntimeException('Please enter a balance between £0 and £2,000.');
            $db->beginTransaction();
            $s = $db->prepare("SELECT balance, status FROM gift_vouchers WHERE id = ? FOR UPDATE");
            $s->execute([$vid]);
            $row = $s->fetch();
            if (!$row) { $db->rollBack(); throw new RuntimeException('Voucher not found.'); }
            $diff = round((float)$row['balance'] - $new, 2);   // positive = money taken off
            $db->prepare("UPDATE gift_vouchers SET balance = ? WHERE id = ?")->execute([$new, $vid]);
            $db->prepare("INSERT INTO gift_voucher_uses (voucher_id, amount, note) VALUES (?,?,?)")->execute([$vid, $diff, $why]);
            $db->commit();
            $msg = 'Balance updated to £' . number_format($new, 2) . '.';

        } elseif ($action === 'void' || $action === 'restore') {
            $vid = (int)($_POST['voucher_id'] ?? 0);
            $db->prepare("UPDATE gift_vouchers SET status = ? WHERE id = ? AND status IN ('active','void')")
               ->execute([$action === 'void' ? 'void' : 'active', $vid]);
            $msg = $action === 'void' ? 'Voucher stopped. It can no longer be used.' : 'Voucher can be used again.';

        } elseif ($action === 'resend') {
            $vid = (int)($_POST['voucher_id'] ?? 0);
            voucherSendEmails($db, $vid);
            $msg = 'Voucher email sent again.';
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        $err = $e->getMessage();
    }
}

$q = trim((string)($_GET['q'] ?? ''));
$where = "status <> 'pending'"; $params = [];
if ($q !== '') {
    $where .= " AND (code LIKE ? OR buyer_name LIKE ? OR recipient_name LIKE ? OR buyer_email LIKE ?)";
    $like = '%' . $q . '%'; $params = [$like, $like, $like, $like];
}
$st = $db->prepare("SELECT * FROM gift_vouchers WHERE {$where} ORDER BY created_at DESC LIMIT 300");
$st->execute($params);
$vouchers = $st->fetchAll();
$uses = [];
if ($vouchers) {
    $ids = implode(',', array_map('intval', array_column($vouchers, 'id')));
    foreach ($db->query("SELECT * FROM gift_voucher_uses WHERE voucher_id IN ({$ids}) ORDER BY created_at DESC")->fetchAll() as $u) $uses[$u['voucher_id']][] = $u;
}
$tot = $db->query("SELECT COUNT(*) n, COALESCE(SUM(amount),0) sold, COALESCE(SUM(CASE WHEN status='active' AND (expires_at IS NULL OR expires_at >= CURDATE()) THEN balance ELSE 0 END),0) owed FROM gift_vouchers WHERE status <> 'pending'")->fetch();

require_once __DIR__ . '/includes/layout.php';
$csrf = csrfToken();
?>
<style>
.gv-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;margin-bottom:16px}
.gv-stat{background:#fff;border:1px solid var(--admin-border);border-radius:var(--admin-radius-lg);padding:14px}
.gv-stat b{display:block;font-family:'Montserrat',sans-serif;font-size:1.3rem;color:var(--admin-primary-dark)}
.gv-row{background:#fff;border:1px solid var(--admin-border);border-radius:var(--admin-radius-lg);padding:14px;margin-bottom:10px}
.gv-top{display:flex;flex-wrap:wrap;justify-content:space-between;gap:8px;align-items:baseline}
.gv-code{font-family:'Montserrat',sans-serif;font-weight:800;letter-spacing:.08em;color:var(--admin-primary-dark)}
.gv-act{display:flex;flex-wrap:wrap;gap:8px;margin-top:10px;align-items:center}
.gv-act input{max-width:110px}
</style>

<?php if ($msg): ?><div class="alert-success">✓ <?= htmlspecialchars($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div style="background:#fee2e2;color:#991b1b;padding:10px 14px;border-radius:8px;margin-bottom:12px"><?= htmlspecialchars($err) ?></div><?php endif; ?>

<div class="gv-grid">
  <div class="gv-stat">Vouchers<b><?= (int)$tot['n'] ?></b></div>
  <div class="gv-stat">Total sold<b><?= formatPrice($tot['sold']) ?></b></div>
  <div class="gv-stat">Still to be used<b><?= formatPrice($tot['owed']) ?></b></div>
</div>
<p style="font-size:0.82rem;color:var(--admin-muted);margin:-6px 0 14px">Clients buy vouchers at <a href="<?= SITE_URL ?>/gift/" target="_blank">braidedbyagb.co.uk/gift</a>. Share that link in your posts.</p>

<details style="margin-bottom:16px" <?= $err && ($_POST['action'] ?? '') === 'issue' ? 'open' : '' ?>>
  <summary class="btn-admin btn-admin-primary" style="cursor:pointer;list-style:none;display:inline-flex">＋ Create a voucher (sold on WhatsApp, bank transfer or cash)</summary>
  <form method="POST" class="gv-row" style="margin-top:10px">
    <input type="hidden" name="action" value="issue"><input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px">
      <div><label class="admin-label">Amount (£)</label><input class="admin-input" type="number" name="amount" min="1" max="2000" step="1" required placeholder="e.g. 100"></div>
      <div><label class="admin-label">Buyer's name</label><input class="admin-input" name="buyer_name" required></div>
      <div><label class="admin-label">Buyer's email</label><input class="admin-input" type="email" name="buyer_email" required></div>
      <div><label class="admin-label">Who it's for</label><input class="admin-input" name="recipient_name" placeholder="Leave empty if it's for the buyer"></div>
      <div><label class="admin-label">Their email (optional)</label><input class="admin-input" type="email" name="recipient_email" placeholder="Only if it should go to them"></div>
      <div><label class="admin-label">Message (optional)</label><input class="admin-input" name="message" maxlength="300"></div>
    </div>
    <label style="display:flex;gap:8px;align-items:center;font-size:0.85rem;margin-top:10px"><input type="checkbox" name="send_email" value="1" checked> Email the voucher now</label>
    <p style="font-size:0.78rem;color:var(--admin-muted);margin:6px 0 10px">Only create it once you've received the money. Valid for 12 months.</p>
    <button class="btn-admin btn-admin-primary" type="submit">Create voucher</button>
  </form>
</details>

<form method="GET" style="display:flex;gap:8px;margin-bottom:12px">
  <input class="admin-input" name="q" value="<?= htmlspecialchars($q) ?>" placeholder="Search code or name" style="max-width:280px">
  <button class="btn-admin btn-admin-outline" type="submit">Search</button>
</form>

<?php if (!$vouchers): ?>
  <div class="gv-row" style="text-align:center;color:var(--admin-muted)">No gift vouchers yet.</div>
<?php endif; ?>
<?php foreach ($vouchers as $v):
  $expired = $v['expires_at'] && $v['expires_at'] < date('Y-m-d');
  $label = $v['status'] === 'void' ? ['Stopped', '#991b1b'] : ($expired ? ['Expired', '#6b7280'] : ((float)$v['balance'] <= 0 ? ['Used up', '#6b7280'] : ['Active', '#15803d']));
?>
  <div class="gv-row">
    <div class="gv-top">
      <span><span class="gv-code"><?= htmlspecialchars($v['code']) ?></span>
        <span style="font-size:0.75rem;font-weight:700;color:<?= $label[1] ?>;margin-left:6px"><?= $label[0] ?></span>
        <?= $v['source'] === 'admin' ? '<span style="font-size:0.72rem;color:var(--admin-muted)"> · created by you</span>' : '' ?></span>
      <span style="font-family:'Montserrat',sans-serif;font-weight:800"><?= formatPrice($v['balance']) ?> <span style="font-weight:400;color:var(--admin-muted);font-size:0.8rem">left of <?= formatPrice($v['amount']) ?></span></span>
    </div>
    <div style="font-size:0.85rem;margin-top:4px">
      For <strong><?= htmlspecialchars($v['recipient_name'] ?: $v['buyer_name']) ?></strong> · from <?= htmlspecialchars($v['buyer_name']) ?> (<?= htmlspecialchars($v['buyer_email']) ?>)
      <span style="color:var(--admin-muted)"> · bought <?= date('j M Y', strtotime($v['paid_at'] ?: $v['created_at'])) ?><?= $v['expires_at'] ? ' · valid until ' . date('j M Y', strtotime($v['expires_at'])) : '' ?></span>
    </div>
    <?php if (!empty($uses[$v['id']])): ?>
    <details style="margin-top:6px;font-size:0.8rem"><summary style="cursor:pointer;color:var(--admin-muted)">History (<?= count($uses[$v['id']]) ?>)</summary>
      <?php foreach ($uses[$v['id']] as $u): ?>
        <div style="padding:3px 0"><?= date('j M Y', strtotime($u['created_at'])) ?> · <?= (float)$u['amount'] >= 0 ? '−' . formatPrice($u['amount']) : '+' . formatPrice(-(float)$u['amount']) ?>
          · <?= htmlspecialchars($u['note'] ?? '') ?><?= $u['cart_group_ref'] ? ' (' . htmlspecialchars($u['cart_group_ref']) . ')' : '' ?></div>
      <?php endforeach; ?>
    </details>
    <?php endif; ?>
    <div class="gv-act">
      <form method="POST" style="display:flex;gap:6px;align-items:center">
        <input type="hidden" name="action" value="balance"><input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="voucher_id" value="<?= (int)$v['id'] ?>">
        <input class="admin-input" type="number" name="new_balance" step="0.01" min="0" value="<?= htmlspecialchars(number_format((float)$v['balance'], 2, '.', '')) ?>" aria-label="New balance">
        <input class="admin-input" name="note" placeholder="Why (e.g. booking cancelled)" style="max-width:200px">
        <button class="btn-admin btn-admin-outline btn-admin-sm" type="submit">Set balance</button>
      </form>
      <form method="POST"><input type="hidden" name="action" value="resend"><input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="voucher_id" value="<?= (int)$v['id'] ?>">
        <button class="btn-admin btn-admin-outline btn-admin-sm" type="submit">Resend email</button></form>
      <form method="POST"><input type="hidden" name="action" value="<?= $v['status'] === 'void' ? 'restore' : 'void' ?>"><input type="hidden" name="csrf_token" value="<?= $csrf ?>"><input type="hidden" name="voucher_id" value="<?= (int)$v['id'] ?>">
        <button class="btn-admin btn-admin-outline btn-admin-sm" type="submit" <?= $v['status'] === 'void' ? '' : 'onclick="return confirm(\'Stop this voucher? It will no longer work.\')" style="color:var(--admin-danger)"' ?>><?= $v['status'] === 'void' ? 'Allow again' : 'Stop voucher' ?></button></form>
    </div>
  </div>
<?php endforeach; ?>

<?php require_once __DIR__ . '/includes/layout-end.php'; ?>
