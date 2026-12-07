<?php
// ============================================================
// BraidedbyAGB — WhatsApp webhook (WhatsApp Business Platform / Cloud API)
// FILE: /api/whatsapp.php   URL for Meta: https://braidedbyagb.co.uk/api/whatsapp.php
//
// GET  : Meta's one-time check when the webhook is set up (hub.verify_token
//        must match Settings → WhatsApp assistant → Verify token).
// POST : incoming messages, delivery statuses, and (when the number also
//        stays in the WhatsApp Business app) copies of messages the owner
//        sends from the app. Every POST must carry a valid X-Hub-Signature-256.
//        We answer 200 at once, then do the work (Meta retries slow webhooks).
// ============================================================
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/wa-assistant.php';

header('X-Content-Type-Options: nosniff');

// ── Verification handshake ────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $mode      = (string) ($_GET['hub_mode'] ?? '');
    $token     = (string) ($_GET['hub_verify_token'] ?? '');
    $challenge = (string) ($_GET['hub_challenge'] ?? '');
    $expected  = wappSetting('wa_verify_token');
    if ($mode === 'subscribe' && $expected !== '' && hash_equals($expected, $token) && preg_match('/^[A-Za-z0-9_-]{1,200}$/', $challenge)) {
        header('Content-Type: text/plain');
        echo $challenge;
        exit;
    }
    http_response_code(403);
    echo 'Forbidden';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }

$raw = file_get_contents('php://input');
if (!wappVerifySignature((string) $raw, (string) ($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? ''))) {
    error_log('WhatsApp webhook: bad or missing signature');
    http_response_code(401);
    echo 'Bad signature';
    exit;
}

// Answer Meta now; carry on working after the connection closes.
http_response_code(200);
header('Content-Type: text/plain');
echo 'OK';
ignore_user_abort(true);
set_time_limit(600);
if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();

$payload = json_decode((string) $raw, true);
if (!is_array($payload)) exit;

$db       = getDB();
$toAnswer = [];
$ourNumberId = wappSetting('wa_phone_number_id');

foreach ((array) ($payload['entry'] ?? []) as $entry) {
    foreach ((array) ($entry['changes'] ?? []) as $change) {
        $field = (string) ($change['field'] ?? '');
        $value = (array) ($change['value'] ?? []);
        $numberId = (string) ($value['metadata']['phone_number_id'] ?? '');
        if ($ourNumberId !== '' && $numberId !== '' && $numberId !== $ourNumberId) continue;   // another number on the same app

        try {
            if ($field === 'messages') {
                // Delivery / read receipts for what we sent.
                foreach ((array) ($value['statuses'] ?? []) as $st) {
                    if (!empty($st['id']) && !empty($st['status'])) {
                        $db->prepare("UPDATE wa_messages SET status = ? WHERE wa_message_id = ? AND direction = 'out'")
                           ->execute([mb_substr((string) $st['status'], 0, 20), (string) $st['id']]);
                    }
                }
                $names = [];
                foreach ((array) ($value['contacts'] ?? []) as $ct) {
                    if (!empty($ct['wa_id'])) $names[(string) $ct['wa_id']] = (string) ($ct['profile']['name'] ?? '');
                }
                foreach ((array) ($value['messages'] ?? []) as $m) {
                    $waId = wappNormaliseWaId((string) ($m['from'] ?? ''));
                    if ($waId === '') continue;
                    $conv = wappConversation($db, $waId, $names[$waId] ?? null);
                    [$type, $body] = wappDescribeIncoming($m);
                    if ($type === 'skip') continue;
                    $id = wappLogMessage($db, (int) $conv['id'], 'in', 'client', $type, $body, (string) ($m['id'] ?? '') ?: null);
                    if (!$id) continue;   // duplicate delivery
                    if (!empty($m['id']) && wappAssistantOn() && $conv['mode'] === 'assistant' && wappAnswersNumber($waId)) wappMarkRead((string) $m['id']);
                    $toAnswer[(int) $conv['id']] = true;
                }
            } elseif ($field === 'smb_message_echoes') {
                // The owner replied from the WhatsApp Business app on the phone:
                // log it, and the assistant steps back in that chat.
                foreach ((array) ($value['message_echoes'] ?? []) as $m) {
                    $waId = wappNormaliseWaId((string) ($m['to'] ?? ''));
                    if ($waId === '') continue;
                    $conv = wappConversation($db, $waId);
                    [$type, $body] = wappDescribeIncoming($m);
                    if ($type === 'skip') continue;
                    $id = wappLogMessage($db, (int) $conv['id'], 'out', 'owner', $type, $body, (string) ($m['id'] ?? '') ?: null, 'sent', 1);
                    if ($id) {
                        $db->prepare("UPDATE wa_conversations SET mode = 'owner', unread = 0 WHERE id = ?")->execute([(int) $conv['id']]);
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('WhatsApp webhook: ' . $e->getMessage());
        }
    }
}

try { wappExpireHolds($db); } catch (Throwable $e) { error_log('WhatsApp webhook expire: ' . $e->getMessage()); }

foreach (array_keys($toAnswer) as $convId) {
    try { wappProcessConversation($db, $convId); }
    catch (Throwable $e) { error_log('WhatsApp assistant: ' . $e->getMessage()); }
}
exit;

/** [type, text for the log + assistant] for one WhatsApp message. */
function wappDescribeIncoming(array $m): array {
    $type = (string) ($m['type'] ?? '');
    switch ($type) {
        case 'text':        return ['text', mb_substr((string) ($m['text']['body'] ?? ''), 0, 4000)];
        case 'image':       return ['image', '[sent a photo]' . (!empty($m['image']['caption']) ? ' ' . $m['image']['caption'] : '')];
        case 'video':       return ['video', '[sent a video]' . (!empty($m['video']['caption']) ? ' ' . $m['video']['caption'] : '')];
        case 'audio':       return ['audio', '[sent a voice note]'];
        case 'document':    return ['document', '[sent a document]' . (!empty($m['document']['filename']) ? ' ' . $m['document']['filename'] : '')];
        case 'sticker':     return ['sticker', '[sent a sticker]'];
        case 'location':    return ['location', '[shared a location]'];
        case 'contacts':    return ['contacts', '[shared a contact]'];
        case 'button':      return ['text', (string) ($m['button']['text'] ?? '')];
        case 'interactive': return ['text', (string) ($m['interactive']['button_reply']['title'] ?? $m['interactive']['list_reply']['title'] ?? '[tapped a button]')];
        case 'reaction':    return ['skip', ''];
        case 'unsupported': return ['other', '[sent a message type WhatsApp could not pass on]'];
    }
    return ['other', '[sent a ' . ($type ?: 'message') . ']'];
}
