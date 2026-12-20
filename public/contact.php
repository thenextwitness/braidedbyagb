<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';

// Contact form removed (owner, 20 Dec 2026): spam. Clients use WhatsApp.
// Any POST to /contact (old bookmarks, bots) is ignored and sends nothing.
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <link rel="icon" type="image/png" href="/favicon-96x96.png" sizes="96x96">
  <link rel="icon" type="image/svg+xml" href="/favicon.svg">
  <link rel="shortcut icon" href="/favicon.ico">
  <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png">
  <link rel="manifest" href="/site.webmanifest">
  <title>Contact — BraidedbyAGB · Farnborough</title>
  <meta name="description" content="Contact BraidedbyAGB in Farnborough, UK. Book an appointment, ask a question or get in touch via WhatsApp, phone or email.">
  <link rel="canonical" href="https://braidedbyagb.co.uk/contact">
  <meta property="og:type" content="website">
  <meta property="og:url" content="https://braidedbyagb.co.uk/contact">
  <meta property="og:title" content="Contact — BraidedbyAGB">
  <meta property="og:description" content="Contact BraidedbyAGB in Farnborough, UK. Book an appointment, ask a question or get in touch via WhatsApp, phone or email.">
  <meta property="og:image" content="https://braidedbyagb.co.uk/assets/images/braidedbyagblogo.png">
  <meta name="twitter:card" content="summary_large_image">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;600;700;800;900&family=Lato:ital,wght@0,300;0,400;0,700;1,300&family=Cormorant+Garamond:ital,wght@1,600&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="/assets/css/brand.css">
<?php include __DIR__ . '/../includes/brand-styles.php'; ?>
  <link rel="stylesheet" href="/assets/css/global.css">
  <link rel="stylesheet" href="/assets/css/pages.css">
<?php include __DIR__ . '/../includes/gtag.php'; ?>
</head>
<body>
<?php include __DIR__ . '/../includes/nav.php'; ?>
<main class="page-content">

  <section class="page-hero" style="padding:50px 0 95px">
    <div class="page-hero-bg"></div>
    <div class="container">
      <div class="page-hero-content" data-animate="fadeUp">
        <p class="section-label" style="justify-content:center;color:var(--color-gold)"><span>Get in Touch</span></p>
        <h1 class="page-hero-title">Contact Us</h1>
        <p class="page-hero-subtitle">We'd love to hear from you. Reach out via WhatsApp, call, or send us a message.</p>
      </div>
    </div>
  </section>

  <section style="background:var(--color-white)">
    <div class="container">
      <div class="contact-grid">

        <!-- Contact info -->
        <div data-animate="fadeLeft">
          <h2 class="section-title" style="margin-bottom:var(--space-8)">We're Here for You</h2>

          <div class="contact-info-item">
            <div class="contact-info-icon">📞</div>
            <div>
              <p class="contact-info-title">Phone / WhatsApp</p>
              <p class="contact-info-value">
                <a href="tel:<?= waNumberLocal() ?>"><?= waNumberDisplay() ?></a><br>
                <a href="<?= waUrl() ?>">Chat on WhatsApp</a>
              </p>
            </div>
          </div>

          <div class="contact-info-item">
            <div class="contact-info-icon">✉️</div>
            <div>
              <p class="contact-info-title">Email</p>
              <p class="contact-info-value">
                <?= protectedEmailLink() ?>
              </p>
            </div>
          </div>

          <div class="contact-info-item">
            <div class="contact-info-icon">📍</div>
            <div>
              <p class="contact-info-title">Location</p>
              <p class="contact-info-value"><?= nl2br(htmlspecialchars(salonAddress())) ?><br>
                <a href="https://www.google.com/maps/search/?api=1&query=<?= urlencode(salonAddress()) ?>" target="_blank" rel="noopener" style="color:var(--color-primary)">View on map →</a></p>
            </div>
          </div>

          <div class="contact-info-item">
            <div class="contact-info-icon">🕐</div>
            <div>
              <p class="contact-info-title">Availability</p>
              <p class="contact-info-value">By appointment only.<br>Book online to see available slots.</p>
            </div>
          </div>

          <!-- Social links -->
          <div style="margin-top:var(--space-8)">
            <p class="section-label"><span>Follow Us</span></p>
            <div style="display:flex;gap:var(--space-3);margin-top:var(--space-4)">
              <a href="https://instagram.com/BraidedbyAGB" target="_blank" rel="noopener" class="btn btn-outline-primary btn-sm">Instagram</a>
              <a href="#" target="_blank" rel="noopener" class="btn btn-outline-primary btn-sm" id="contact-tiktok">TikTok</a>
              <a href="#" target="_blank" rel="noopener" class="btn btn-outline-primary btn-sm" id="contact-facebook">Facebook</a>
            </div>
          </div>

        </div>

        <!-- WhatsApp (replaces the email form, owner 20 Dec 2026) -->
        <div data-animate="fadeRight">
          <div style="background:var(--color-bg-light);border:1px solid var(--color-border);border-radius:var(--border-radius-lg);padding:var(--space-8);text-align:center">
            <p style="font-size:3rem;margin-bottom:var(--space-3)">💬</p>
            <h3 style="color:var(--color-deep-purple);margin-bottom:var(--space-3)">Message us on WhatsApp</h3>
            <p style="color:var(--color-text-muted);line-height:1.6;margin-bottom:var(--space-6)">For questions, booking enquiries or if you're running late, WhatsApp is the fastest way to reach us.</p>
            <a href="<?= waUrl() ?>?text=Hi%2C%20I%27d%20like%20to%20enquire%20about%20BraidedbyAGB"
               class="btn btn-primary w-full btn-lg" target="_blank" rel="noopener" style="justify-content:center">
              Open WhatsApp Chat
            </a>
            <p style="font-size:var(--text-sm);color:var(--color-text-muted);margin-top:var(--space-4)">Ready to book? <a href="/booking" style="color:var(--color-primary)">See available times →</a></p>
          </div>
        </div>

      </div>
    </div>
  </section>


</main>
<?php include __DIR__ . '/../includes/footer.php'; ?>
<script src="/assets/js/main.js"></script>
</body>
</html>
