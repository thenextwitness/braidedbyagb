# WhatsApp booking agent — BUILT 7 Dec 2026 (approved mockups: docs/mockups/2026-12-whatsapp-agent.png + -details.png)

**Owner decision (4 Nov 2026):** go straight to the WhatsApp agent (option B), skipping
the manual "log a WhatsApp booking" tool (option A). **Do not build until the owner says start.**

## Problem
Most clients book in WhatsApp DMs. Those bookings never reach the website, so the
admin, accounts and reminders don't know about them, and the website can sell the same slot.

## What the agent does
- Answers on the business WhatsApp (07312017135) 24/7 from live data: services,
  prices, options, prep notes, location, policies.
- Offers real free times (same scheduling code as the website), so no double-booking.
- Creates the booking in the database as **pending** and sends the Stripe deposit
  link; payment confirms it through the existing webhook.
- Owner approves with one tap (admin, app); can take over any chat at any time.
- Hands to the owner: custom styles, complaints, anything it is unsure of.
- Tells clients they are talking to an assistant.

## Needs (owner)
- Meta Business verification + WhatsApp Business Platform (Cloud API) access.
- Confirm whether 07312017135 can use "coexistence" (stay in the WhatsApp Business
  app while connected to the API); otherwise a second number.
- Accept running costs (confirm current Meta pricing at setup; AI cost ~pennies/chat).

## Build outline (when started)
1. Webhook endpoint on the website for incoming WhatsApp messages (signature-checked).
2. Conversation store + owner takeover flag; admin/app inbox view.
3. Agent (Claude API) with tools: list services, check free slots, create pending
   booking, create payment link, hand off to owner.
4. Phone notifications to the owner (also fixes the "no push alerts" audit item).
5. Test on test chats before going live; then staged rollout.

## Owner requirement (7 Dec 2026)
Website prices are STARTING prices (base = shoulder length). Before quoting, the agent must
ask the questions that change the price (option/size, hair length when the service has length
add-ons, wash/blow-dry, other add-ons) and quote an itemised total; deposit (30%) from the total.
Owner-editable plain-English "Assistant rules" setting. Clean duplicate add-ons first
(Island twists bum-length x2, kids box braids Curly ends x2).

## As built (7 Dec 2026)
- `api/whatsapp.php` webhook (GET verify token, POST signed with the app secret; answers 200 then works).
  Meta webhook URL: https://braidedbyagb.co.uk/api/whatsapp.php — subscribe to `messages`
  (and `smb_message_echoes` if the number uses coexistence with the WhatsApp Business app).
- `includes/whatsapp.php`: Cloud API calls, conversation log, holds (pending booking + /pay link,
  30 min, `wa_holds`), expiry (`wappExpireHolds`, scheduler job 5c + every webhook), paid hook
  (`wappBookingPaid`, called from `finalizePayBookingPayment`).
- `includes/wa-assistant.php`: Claude (claude-haiku-5-5 — owner chose the low-cost model 7 Dec 2026, curl, no SDK — the site deploys no vendor/),
  tools list_services / get_service_details / quote_price / find_free_times / get_client_on_file /
  create_booking_hold / cancel_hold / hand_off_to_owner. History stored verbatim in `wa_ai_turns`
  and replayed append-only (preserved-thinking check). Rule changes appended as a system message.
- `/pay?token=` shows "Check your details" + required policy tick for WhatsApp bookings
  (`wappApplyPayDetails`, also enforced in `api/pay-booking-intent`).
- `admin/whatsapp.php` inbox (Take over / Hand back / Dealt with / reply within 24h) + Practice chat.
- Settings → WhatsApp assistant: on/off, rules, test numbers (test mode), hold minutes, connection keys
  (stored in the settings table, never in git).
- Settings keys: wa_assistant_enabled, wa_assistant_rules, wa_test_numbers, wa_hold_minutes,
  wa_phone_number_id, wa_graph_version, wa_access_token, wa_app_secret, wa_verify_token, anthropic_api_key.

## Still to do (owner)
1. Meta Business verification; 2. connect the number (check coexistence); 3. Claude API key
(console.anthropic.com) saved in Settings; 4. practice chats, then test numbers, then go live.
Privacy policy needs a line about the assistant (AI provider + Meta) before going live — wording proposed to owner.
