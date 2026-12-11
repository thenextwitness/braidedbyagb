<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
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
  <title>About — BraidedbyAGB · African Hair Braiding Specialist</title>
  <meta name="description" content="The story behind BraidedbyAGB — a passionate African hair braiding specialist in Farnborough, UK.">
  <link rel="canonical" href="https://braidedbyagb.co.uk/about">
  <meta property="og:type" content="website">
  <meta property="og:url" content="https://braidedbyagb.co.uk/about">
  <meta property="og:title" content="About — BraidedbyAGB · African Hair Braiding Specialist">
  <meta property="og:description" content="The story behind BraidedbyAGB — a passionate African hair braiding specialist in Farnborough, UK.">
  <meta property="og:image" content="https://braidedbyagb.co.uk/assets/images/founder-glory.jpg">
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

  <section class="page-hero" style="padding:115px 0 95px">
    <div class="page-hero-bg" style="background:linear-gradient(145deg,#3D0028 0%,#5E0A45 55%,#7A0050 100%)"></div>
    <div class="container">
      <div class="page-hero-content" data-animate="fadeUp">
        <p class="section-label" style="justify-content:center;color:var(--color-gold)"><span>Our Story</span></p>
        <h1 class="page-hero-title">About BraidedbyAGB</h1>
        <p class="page-hero-subtitle">Authentic artistry rooted in culture. Premium results rooted in passion.</p>
      </div>
    </div>
  </section>

  <!-- Founder Story -->
  <section style="background:var(--color-white)">
    <div class="container">
      <div class="about-story-grid">
        <div data-animate="fadeLeft">
          <!-- Same photo + arch frame as the homepage (owner-approved 11 Dec 2026) -->
          <style>
            .about-arch{position:relative;width:min(340px,80vw);margin:0 auto 14px}
            .about-arch img{position:relative;display:block;width:100%;aspect-ratio:640/794;object-fit:cover;object-position:50% 0;border-radius:170px 170px 16px 16px;box-shadow:0 18px 44px rgba(122,0,80,.18)}
          </style>
          <div class="about-arch">
            <img src="/assets/images/founder-glory.jpg" alt="Glory, founder and lead stylist of BraidedbyAGB" width="640" height="794">
          </div>
        </div>
        <div class="about-story-text" data-animate="fadeRight">
          <p class="section-label"><span>The Founder</span></p>
          <h2 class="section-title">Glory — The Passion Behind Every Braid</h2>
          <p>
            Welcome to BraidedbyAGB — where every appointment is more than just a hair service. It's a celebration of culture, identity, and self-expression rooted in the rich tradition of African hair braiding.
          </p>
          <p>
            Based in Farnborough, Hampshire, I built BraidedbyAGB from a deep love for the craft. Having grown up surrounded by the beauty and artistry of African braiding traditions, I wanted to bring that same excellence — combined with modern technique and genuine care — to every client who sits in my chair.
          </p>
          <p>
            My studio is a private, welcoming space where you will always feel seen, heard and valued. Whether it's your first braid appointment or your fiftieth, I bring the same level of precision and passion to every single style.
          </p>
          <p>
            BraidedbyAGB is not just a business — it's a promise. A promise of flawless, long-lasting styles that honour your hair and reflect who you are.
          </p>
          <a href="/booking" class="btn btn-primary btn-lg" style="margin-top:var(--space-4)">Book Your Appointment</a>
        </div>
      </div>
    </div>
  </section>

  <!-- Brand Values -->
  <section class="section" style="background:var(--color-bg-light)">
    <div class="container">
      <style>
        .values-box{max-width:720px;margin:0 auto;background:linear-gradient(145deg,#3D0028 0%,#5E0A45 55%,#7A0050 100%);border-radius:var(--border-radius-xl);padding:var(--space-10) var(--space-8);color:#fff;text-align:center;box-shadow:0 14px 34px rgba(122,0,80,.18)}
        .values-box .vb-label{font-family:var(--font-primary);font-size:.72rem;font-weight:700;letter-spacing:.22em;text-transform:uppercase;color:rgba(255,255,255,.8);margin:0 0 var(--space-2)}
        .values-box .vb-title{font-family:var(--font-accent);font-style:italic;font-weight:600;font-size:2.2rem;line-height:1.1;color:var(--color-gold);margin:0 0 var(--space-6)}
        .values-box .vb-list{list-style:none;margin:0;padding:0;display:grid;grid-template-columns:1fr 1fr;gap:var(--space-5) var(--space-6)}
        .values-box .vb-list li{margin:0}
        .values-box .vb-name{display:block;font-family:var(--font-accent);font-style:italic;font-weight:600;font-size:1.45rem;line-height:1.2;color:var(--color-gold)}
        .values-box .vb-text{display:block;font-size:var(--text-sm);line-height:1.5;color:rgba(255,255,255,.82);margin-top:2px}
        @media (max-width:600px){.values-box{padding:var(--space-8) var(--space-5)}.values-box .vb-list{gap:var(--space-5) var(--space-4)}}
      </style>
      <div class="values-box" data-animate="fadeUp">
        <p class="vb-label">What we stand for</p>
        <h2 class="vb-title">"Our Values"</h2>
        <ul class="vb-list">
          <li><span class="vb-name">Authentic</span><span class="vb-text">Rooted in African braiding tradition.</span></li>
          <li><span class="vb-name">Specialist</span><span class="vb-text">Braiding is all we do, and we do it well.</span></li>
          <li><span class="vb-name">Premium</span><span class="vb-text">Quality products, healthy hair first.</span></li>
          <li><span class="vb-name">Welcoming</span><span class="vb-text">A warm, safe space for every client.</span></li>
        </ul>
      </div>
    </div>
  </section>

  <!-- Why choose us -->
  <section class="section" style="background:var(--color-white)">
    <div class="container">
      <div style="max-width:720px;margin:0 auto">
        <div class="about-story-text" data-animate="fadeLeft">
          <p class="section-label"><span>Why Choose BraidedbyAGB</span></p>
          <h2 class="section-title">Flawless Artistry,<br>Every Time</h2>
          <p>Choosing where to get your hair braided is a personal decision — and we don't take that trust lightly. Here's what sets BraidedbyAGB apart:</p>
          <div style="display:flex;flex-direction:column;gap:var(--space-4);margin:var(--space-6) 0">
            <?php
            $reasons = [
              ['icon'=>'🎯', 'title'=>'Specialist Focus', 'text'=>'100% dedicated to African hair braiding — no distractions, just excellence.'],
              ['icon'=>'🏠', 'title'=>'Private Studio', 'text'=>'A relaxed, one-on-one experience in a comfortable private home studio setting.'],
              ['icon'=>'⏱', 'title'=>'Respect for Your Time', 'text'=>'We run on schedule. Your appointment starts on time, every time.'],
              ['icon'=>'📱', 'title'=>'Easy Booking', 'text'=>'Book online in minutes. Pay your deposit securely. Receive reminders automatically.'],
              ['icon'=>'💅', 'title'=>'Quality Products', 'text'=>'We only use premium hair products and extensions.'],
            ];
            foreach ($reasons as $r):
            ?>
            <div style="display:flex;gap:var(--space-4);align-items:flex-start">
              <span style="font-size:1.5rem;flex-shrink:0"><?= $r['icon'] ?></span>
              <div>
                <h5 style="font-weight:700;color:var(--color-deep-purple);margin-bottom:3px"><?= $r['title'] ?></h5>
                <p style="font-size:var(--text-sm);color:var(--color-text-muted);line-height:1.5;margin:0"><?= $r['text'] ?></p>
              </div>
            </div>
            <?php endforeach; ?>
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
