<?php
// ============================================================
// BraidedbyAGB — Admin: WhatsApp inbox (booking assistant)
// FILE: /admin/whatsapp.php   (?c=<conversation id>, ?f=needs)
// Approved design: docs/mockups/2026-12-whatsapp-agent.png (panel 2).
// Every chat on the business WhatsApp, what the assistant said, the bookings
// it made, and a "Take over" / "Hand back" switch per chat.
// Logic: includes/whatsapp.php + includes/wa-assistant.php.
// ============================================================
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/wa-assistant.php';
requireAdmin();
$db = getDB();

$tablesReady = true;
try { $db->query("SELECT 1 FROM wa_conversations LIMIT 1"); } catch (Throwable $e) { $tablesReady = false; }

// ── Actions ────────────────────────────────────────────────
if ($tablesReady && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $cid    = (int) ($_POST['c'] ?? 0);
    $action = (string) ($_POST['action'] ?? '');
    $back   = '/admin/whatsapp.php?c=' . $cid;
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) { header('Location: ' . $back . '&msg=' . urlencode('Security check failed, please try again.')); exit; }

    // ── Practice chat: you play the client; nothing goes to WhatsApp ──
    if ($action === 'practice_start') {
        $pc = wappConversation($db, 'test' . (int) ($_SESSION['admin_id'] ?? 0), 'Practice chat (you)');
        $db->prepare("UPDATE wa_conversations SET mode = 'assistant', last_message_at = COALESCE(last_message_at, NOW()) WHERE id = ?")->execute([(int) $pc['id']]);
        header('Location: /admin/whatsapp.php?c=' . (int) $pc['id']);
        exit;
    }
    if ($action === 'practice_reset' || $action === 'practice_send') {
        $pc = wappReloadConv($db, $cid);
        if (!$pc || !wappIsPractice($pc['wa_id'])) { header('Location: /admin/whatsapp.php'); exit; }
        if ($action === 'practice_reset') {
            // Practice data only. Any time still held by a practice booking is released.
            foreach ($db->query("SELECT booking_id FROM wa_holds WHERE conversation_id = " . (int) $cid . " AND status = 'held'")->fetchAll(PDO::FETCH_COLUMN) as $bid) {
                wappReleaseHold($db, (int) $bid, 'cancelled', 'Practice chat booking released.');
            }
            $db->prepare("DELETE FROM wa_messages WHERE conversation_id = ?")->execute([$cid]);
            $db->prepare("DELETE FROM wa_ai_turns WHERE conversation_id = ?")->execute([$cid]);
            $db->prepare("UPDATE wa_conversations SET mode = 'assistant', needs_owner = 0, needs_reason = NULL, unread = 0, customer_id = NULL,
                          ai_session = 0, ai_system = NULL, ai_last_msg_id = 0, ai_last_run_at = NULL, last_preview = NULL, last_message_at = NOW() WHERE id = ?")
               ->execute([$cid]);
            header('Location: ' . $back . '&msg=' . urlencode('Practice chat cleared. Start again as a new client.'));
            exit;
        }
        $text = trim(str_replace("\r", '', (string) ($_POST['body'] ?? '')));
        if ($text !== '') {
            wappLogMessage($db, $cid, 'in', 'client', 'text', mb_substr($text, 0, 4000));
            if (wappSetting('anthropic_api_key') === '') {
                header('Location: ' . $back . '&msg=' . urlencode('Save the Claude API key in Settings → WhatsApp assistant first.'));
                exit;
            }
            if ($pc['mode'] !== 'assistant') {
                header('Location: ' . $back . '&msg=' . urlencode('The assistant handed this practice chat to you. Press "Hand back to assistant" (or Start again) to carry on.'));
                exit;
            }
            set_time_limit(600);
            try { wappProcessConversation($db, $cid); }
            catch (Throwable $e) { error_log('WhatsApp practice: ' . $e->getMessage()); }
        }
        header('Location: ' . $back);
        exit;
    }

    $conv = wappReloadConv($db, $cid);
    if (!$conv) { header('Location: /admin/whatsapp.php'); exit; }
    $runAssistant = false;
    $msg = '';
    if ($action === 'take_over') {
        $db->prepare("UPDATE wa_conversations SET mode = 'owner' WHERE id = ?")->execute([$cid]);
        $msg = 'You have taken over this chat. The assistant will stay quiet here until you hand it back.';
    } elseif ($action === 'hand_back') {
        $db->prepare("UPDATE wa_conversations SET mode = 'assistant', needs_owner = 0, needs_reason = NULL WHERE id = ?")->execute([$cid]);
        $msg = 'Handed back to the assistant.';
        $runAssistant = true;
    } elseif ($action === 'done') {
        $db->prepare("UPDATE wa_conversations SET needs_owner = 0, needs_reason = NULL WHERE id = ?")->execute([$cid]);
        $msg = 'Marked as dealt with.';
    } elseif ($action === 'reply') {
        $text = trim(str_replace("\r", '', (string) ($_POST['body'] ?? '')));
        if ($text === '') {
            $msg = 'Write a message first.';
        } elseif (!wappWindowOpen($conv)) {
            $msg = 'WhatsApp only allows a reply within 24 hours of the client\'s last message. Message them from your WhatsApp Business app instead.';
        } else {
            $err = wappSendText($db, $cid, $conv['wa_id'], $text, 'owner');
            // The team is now talking: the assistant steps back in this chat.
            $db->prepare("UPDATE wa_conversations SET mode = 'owner', needs_owner = 0, needs_reason = NULL WHERE id = ?")->execute([$cid]);
            $msg = $err === '' ? 'Sent. The assistant is paused in this chat until you hand it back.' : 'Could not send: ' . $err;
        }
    }
    header('Location: ' . $back . '&msg=' . urlencode($msg));
    if ($runAssistant) {
        // Let the page load, then answer anything the client is still waiting on.
        ignore_user_abort(true);
        set_time_limit(600);
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        try { wappProcessConversation($db, $cid); } catch (Throwable $e) { error_log('WhatsApp hand back: ' . $e->getMessage()); }
    }
    exit;
}

$pageTitle = 'WhatsApp';
require_once __DIR__ . '/includes/layout.php';

$filter = ($_GET['f'] ?? '') === 'needs' ? 'needs' : 'all';
$selId  = (int) ($_GET['c'] ?? 0);
$flash  = trim((string) ($_GET['msg'] ?? ''));

/** Pill for a chat in the list. */
function wappChatPill(array $c): array {
    if ((int) $c['needs_owner'] === 1) return ['Needs you', 'p-needs'];
    if (($c['hold_status'] ?? '') === 'paid') return ['Booked · deposit paid', 'p-booked'];
    if (in_array($c['hold_status'] ?? '', ['held', 'paying'], true)) return ['Waiting for deposit', 'p-wait'];
    if ($c['mode'] === 'owner') return ['You\'re chatting', 'p-owner'];
    return ['Assistant chatting', 'p-bot'];
}

$convs = [];
$sel   = null;
if ($tablesReady) {
    $convs = $db->query("
        SELECT c.*, cu.name AS client_name,
               (SELECT h.status FROM wa_holds h WHERE h.conversation_id = c.id ORDER BY h.id DESC LIMIT 1) AS hold_status
        FROM wa_conversations c
        LEFT JOIN customers cu ON cu.id = c.customer_id
        WHERE c.last_message_at IS NOT NULL " . ($filter === 'needs' ? "AND c.needs_owner = 1 " : '') . "
        ORDER BY c.needs_owner DESC, c.last_message_at DESC
        LIMIT 100")->fetchAll();
    if (!$selId && $convs) $selId = (int) $convs[0]['id'];
    if ($selId) {
        $s = $db->prepare("SELECT c.*, cu.name AS client_name, cu.email AS client_email FROM wa_conversations c
                           LEFT JOIN customers cu ON cu.id = c.customer_id WHERE c.id = ?");
        $s->execute([$selId]);
        $sel = $s->fetch() ?: null;
    }
    if ($sel) {
        $db->prepare("UPDATE wa_conversations SET unread = 0 WHERE id = ?")->execute([$selId]);
        $m = $db->prepare("SELECT * FROM (SELECT * FROM wa_messages WHERE conversation_id = ? ORDER BY id DESC LIMIT 150) x ORDER BY id");
        $m->execute([$selId]);
        $messages = $m->fetchAll();
        $h = $db->prepare("SELECT h.status AS hold_status, h.expires_at, b.id, b.booking_ref, b.booked_date, b.booked_time, b.total_price,
                                  b.deposit_amount, b.deposit_paid, b.status, s.name AS service_name, sv.variant_name,
                                  (SELECT GROUP_CONCAT(sa.name SEPARATOR ' + ') FROM booking_addons ba JOIN service_addons sa ON sa.id = ba.addon_id WHERE ba.booking_id = b.id) AS addons
                           FROM wa_holds h JOIN bookings b ON b.id = h.booking_id
                           JOIN services s ON s.id = b.service_id LEFT JOIN service_variants sv ON sv.id = b.variant_id
                           WHERE h.conversation_id = ? ORDER BY h.id DESC LIMIT 5");
        $h->execute([$selId]);
        $holds = $h->fetchAll();
    }
}

$on       = wappAssistantOn();
$testNums = wappTestNumbers();
?>
<style>
  .wa-banner { border-radius:10px; padding:10px 14px; margin-bottom:14px; font-size:0.85rem; line-height:1.5 }
  .wa-banner.warn { background:#fffbea; border:1px solid #f0e2a8 }
  .wa-banner.info { background:#F9EEF9; border:1px solid #ecd3ee }
  .wa-inbox { display:flex; background:#fff; border:1px solid #e5dff0; border-radius:12px; overflow:hidden; min-height:520px }
  .wa-list { width:290px; flex:none; border-right:1px solid #eee; overflow-y:auto; max-height:75vh }
  .wa-tabs { display:flex; gap:6px; padding:10px 12px; border-bottom:1px solid #eee }
  .wa-tabs a { font-size:0.78rem; font-weight:700; padding:4px 10px; border-radius:20px; text-decoration:none; color:#4B0082; background:#f3f0f8 }
  .wa-tabs a.on { background:#800080; color:#fff }
  .wa-it { display:block; padding:10px 12px; border-bottom:1px solid #f1eef5; text-decoration:none; color:inherit; font-size:0.8rem }
  .wa-it b { display:block; font-size:0.85rem; color:#1A0014 }
  .wa-it.on { background:#F9EEF9 }
  .wa-it .pv { color:#6b5c78; display:block; white-space:nowrap; overflow:hidden; text-overflow:ellipsis }
  .wa-unread { float:right; background:#CC1A8A; color:#fff; border-radius:10px; font-size:0.7rem; padding:0 6px; font-weight:700 }
  .pill { display:inline-block; border-radius:20px; padding:1px 8px; font-size:0.7rem; font-weight:700; margin-top:3px }
  .p-booked { background:#e8f6ee; color:#1d7a46 } .p-needs { background:#fff3d6; color:#8a6100 } .p-wait { background:#e8f0fb; color:#1f4f8a }
  .p-bot { background:#F9EEF9; color:#800080 } .p-owner { background:#efe9f7; color:#4B0082 }
  .wa-conv { flex:1; display:flex; flex-direction:column; min-width:0 }
  .wa-head { display:flex; justify-content:space-between; align-items:center; gap:10px; padding:12px 16px; border-bottom:1px solid #eee; flex-wrap:wrap }
  .wa-head h3 { margin:0; font-family:Montserrat,sans-serif; color:#4B0082; font-size:1rem }
  .wa-head small { color:#6b5c78 }
  .wa-btn { border:1px solid #800080; background:#fff; color:#800080; border-radius:8px; padding:6px 12px; font-weight:700; font-size:0.8rem; cursor:pointer }
  .wa-btn.solid { background:#800080; color:#fff }
  .wa-msgs { flex:1; overflow-y:auto; max-height:52vh; padding:14px 16px; background:#efeae2; display:flex; flex-direction:column; gap:6px }
  .wa-m { max-width:78%; padding:7px 10px 4px; border-radius:9px; font-size:0.85rem; line-height:1.45; word-wrap:break-word; box-shadow:0 1px 0 rgba(0,0,0,.06) }
  .wa-m .bd { white-space:pre-wrap }
  .wa-m.in { align-self:flex-start; background:#fff }
  .wa-m.out { align-self:flex-end; background:#d9fdd3 }
  .wa-m.owner { background:#e7dcf5 }
  .wa-m .who { display:block; font-size:0.68rem; font-weight:700; color:#800080; margin-bottom:2px }
  .wa-m .t { display:block; text-align:right; font-size:0.66rem; color:#6b7a80 }
  .wa-cards { padding:10px 16px; display:flex; flex-direction:column; gap:8px; border-top:1px solid #eee }
  .wa-bk { background:#F9EEF9; border-radius:10px; padding:9px 12px; font-size:0.82rem; line-height:1.55 }
  .wa-bk b { color:#4B0082 }
  .wa-needs { background:#fffbea; border:1px solid #f0e2a8; border-radius:10px; padding:9px 12px; font-size:0.82rem }
  .wa-reply { border-top:1px solid #eee; padding:10px 16px; display:flex; gap:8px; align-items:flex-end }
  .wa-reply textarea { flex:1; min-height:44px; max-height:160px; border:1px solid #d9d0e6; border-radius:10px; padding:8px 10px; font:inherit; font-size:0.85rem }
  .wa-empty { padding:40px; text-align:center; color:#6b5c78; font-size:0.9rem }
  @media (max-width: 800px) {
    .wa-inbox { flex-direction:column } .wa-list { width:auto; max-height:240px; border-right:none; border-bottom:1px solid #eee }
  }
</style>

<?php if (!$tablesReady): ?>
  <div class="wa-banner warn">The WhatsApp tables are being set up. Refresh this page in a minute.</div>
<?php else: ?>

  <?php if ($flash !== ''): ?><div class="wa-banner info"><?= htmlspecialchars($flash) ?></div><?php endif; ?>
  <?php if (!wappConfigured()): ?>
    <div class="wa-banner warn"><strong>WhatsApp isn't connected yet.</strong> Once your Meta business verification is done, I'll connect your number in <a href="/admin/settings#whatsapp-assistant">Settings → WhatsApp assistant</a>. Until then, chats won't appear here.</div>
  <?php elseif (!$on): ?>
    <div class="wa-banner warn"><strong>The assistant is switched off.</strong> Chats are saved here, but nobody is answered automatically. Switch it on in <a href="/admin/settings#whatsapp-assistant">Settings → WhatsApp assistant</a>.</div>
  <?php elseif ($testNums): ?>
    <div class="wa-banner info"><strong>Test mode:</strong> the assistant only answers <?= count($testNums) ?> test number<?= count($testNums) === 1 ? '' : 's' ?>. Everyone else is saved here for you to answer as normal.</div>
  <?php endif; ?>

  <form method="POST" style="margin:0 0 12px;display:flex;gap:10px;align-items:center;flex-wrap:wrap">
    <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
    <button class="wa-btn" name="action" value="practice_start">🧪 Practice chat</button>
    <small style="color:#6b5c78">Chat with the assistant as if you were a client. Nothing is sent on WhatsApp, but a booking it makes is real and holds the time until you clear the chat or the hold runs out.</small>
  </form>

  <div class="wa-inbox">
    <div class="wa-list">
      <div class="wa-tabs">
        <a href="/admin/whatsapp.php" class="<?= $filter === 'all' ? 'on' : '' ?>">All chats</a>
        <a href="/admin/whatsapp.php?f=needs" class="<?= $filter === 'needs' ? 'on' : '' ?>">Needs you</a>
      </div>
      <?php if (!$convs): ?>
        <div class="wa-empty" style="padding:24px 12px"><?= $filter === 'needs' ? 'Nothing needs you right now 💜' : 'No WhatsApp chats yet.' ?></div>
      <?php endif; ?>
      <?php foreach ($convs as $c):
        [$pl, $pc] = wappChatPill($c);
        $nm = $c['client_name'] ?: ($c['profile_name'] ?: wappDisplayPhone($c['wa_id'])); ?>
        <a class="wa-it <?= (int) $c['id'] === $selId ? 'on' : '' ?>" href="/admin/whatsapp.php?c=<?= (int) $c['id'] ?><?= $filter === 'needs' ? '&f=needs' : '' ?>">
          <?php if ((int) $c['unread'] > 0 && (int) $c['id'] !== $selId): ?><span class="wa-unread"><?= (int) $c['unread'] ?></span><?php endif; ?>
          <b><?= htmlspecialchars($nm) ?></b>
          <span class="pv"><?= htmlspecialchars((string) $c['last_preview']) ?></span>
          <span class="pill <?= $pc ?>"><?= $pl ?></span>
          <span style="float:right;color:#9a8aa6;font-size:0.7rem;margin-top:4px"><?= $c['last_message_at'] ? date('j M, H:i', strtotime($c['last_message_at'])) : '' ?></span>
        </a>
      <?php endforeach; ?>
    </div>

    <div class="wa-conv">
    <?php if (!$sel): ?>
      <div class="wa-empty">Choose a chat on the left.</div>
    <?php else:
      $nm = $sel['client_name'] ?: ($sel['profile_name'] ?: wappDisplayPhone($sel['wa_id'])); ?>
      <div class="wa-head">
        <div>
          <h3><?= htmlspecialchars($nm) ?></h3>
          <small><?= htmlspecialchars(wappDisplayPhone($sel['wa_id'])) ?>
            <?php if ($sel['profile_name'] && $sel['client_name']): ?> · WhatsApp name "<?= htmlspecialchars($sel['profile_name']) ?>"<?php endif; ?>
            <?php if ($sel['customer_id']): ?> · <a href="/admin/customers/<?= (int) $sel['customer_id'] ?>">Client record</a><?php endif; ?>
          </small>
        </div>
        <form method="POST" style="display:flex;gap:6px;flex-wrap:wrap">
          <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
          <input type="hidden" name="c" value="<?= (int) $sel['id'] ?>">
          <?php if ((int) $sel['needs_owner'] === 1): ?>
            <button class="wa-btn" name="action" value="done">✓ Dealt with</button>
          <?php endif; ?>
          <?php if ($sel['mode'] === 'assistant'): ?>
            <button class="wa-btn" name="action" value="take_over">✋ Take over chat</button>
          <?php else: ?>
            <button class="wa-btn solid" name="action" value="hand_back">🤖 Hand back to assistant</button>
          <?php endif; ?>
        </form>
      </div>

      <div class="wa-msgs" id="wa-msgs">
        <?php foreach ($messages as $m):
          $cls = $m['direction'] === 'in' ? 'in' : ('out' . ($m['author'] === 'owner' ? ' owner' : ''));
          $who = ['client' => '', 'assistant' => 'Assistant', 'owner' => 'You', 'system' => 'Automatic'][$m['author']] ?? ''; ?>
          <div class="wa-m <?= $cls ?>"><?php if ($who): ?><span class="who"><?= $who ?></span><?php endif; ?><span class="bd"><?= htmlspecialchars(trim((string) $m['body'])) ?></span>
            <span class="t"><?= date('j M H:i', strtotime($m['created_at'])) ?><?= $m['direction'] === 'out' && $m['status'] ? ' · ' . htmlspecialchars($m['status']) : '' ?></span>
          </div>
        <?php endforeach; ?>
      </div>

      <?php if ((int) $sel['needs_owner'] === 1 || $holds): ?>
      <div class="wa-cards">
        <?php if ((int) $sel['needs_owner'] === 1): ?>
          <div class="wa-needs">🔔 <b>Needs you:</b> <?= htmlspecialchars((string) $sel['needs_reason']) ?></div>
        <?php endif; ?>
        <?php foreach ($holds as $b):
          $state = $b['deposit_paid'] ? '<b style="color:#1d7a46">deposit ' . formatPrice((float) $b['deposit_amount']) . ' paid</b>'
                 : (in_array($b['hold_status'], ['expired', 'cancelled'], true) || in_array($b['status'], ['rejected', 'cancelled'], true)
                    ? 'released (not paid)' : 'waiting for deposit ' . formatPrice((float) $b['deposit_amount'])
                      . ($b['hold_status'] === 'held' ? ' · held until ' . date('H:i', strtotime($b['expires_at'])) : ' · paying now')); ?>
          <div class="wa-bk">📅 <b>Booking made by the assistant</b> · <a href="/admin/bookings/<?= (int) $b['id'] ?>"><?= htmlspecialchars($b['booking_ref']) ?></a><br>
            <?= htmlspecialchars($b['service_name'] . ($b['variant_name'] ? ' · ' . $b['variant_name'] : '') . ($b['addons'] ? ' + ' . $b['addons'] : '')) ?><br>
            <?= date('D j M', strtotime($b['booked_date'])) ?>, <?= date('g:ia', strtotime($b['booked_time'])) ?> · <b><?= formatPrice((float) $b['total_price']) ?></b> · <?= $state ?>
          </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

      <?php if (wappIsPractice($sel['wa_id'])): ?>
        <form method="POST" class="wa-reply" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='Assistant is typing…'">
          <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
          <input type="hidden" name="c" value="<?= (int) $sel['id'] ?>">
          <input type="hidden" name="action" value="practice_send">
          <textarea name="body" id="wa-body" placeholder="Type as if you were a client, e.g. &quot;how much is knotless braids?&quot;"></textarea>
          <button class="wa-btn solid">Send</button>
        </form>
        <form method="POST" style="padding:0 16px 12px">
          <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
          <input type="hidden" name="c" value="<?= (int) $sel['id'] ?>">
          <button class="wa-btn" name="action" value="practice_reset" onclick="return confirm('Clear this practice chat and start again?')">↺ Start again</button>
        </form>
      <?php elseif (wappWindowOpen($sel)): ?>
        <form method="POST" class="wa-reply">
          <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
          <input type="hidden" name="c" value="<?= (int) $sel['id'] ?>">
          <input type="hidden" name="action" value="reply">
          <textarea name="body" id="wa-body" placeholder="Reply as BraidedbyAGB… (the assistant pauses in this chat when you reply)"></textarea>
          <button class="wa-btn solid">Send</button>
        </form>
      <?php else: ?>
        <div class="wa-cards"><div class="wa-bk" style="background:#f3f0f8">WhatsApp only allows replies within 24 hours of the client's last message. To message them now, use your WhatsApp Business app.</div></div>
      <?php endif; ?>
    <?php endif; ?>
    </div>
  </div>

  <script>
    (function () {
      var box = document.getElementById('wa-msgs');
      if (box) box.scrollTop = box.scrollHeight;
      // Refresh every 20 seconds for new messages, unless you're typing.
      setInterval(function () {
        var t = document.getElementById('wa-body');
        if (t && t.value.trim() !== '') return;
        if (document.hidden) return;
        var u = new URL(location.href); u.searchParams.delete('msg'); location.replace(u.toString());
      }, 20000);
    })();
  </script>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/layout-end.php'; ?>
