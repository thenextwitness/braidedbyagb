<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';
$db = getDB();
try { $services = $db->query("SELECT s.*, MIN(sv.price) as min_price FROM services s LEFT JOIN service_variants sv ON sv.service_id = s.id WHERE s.is_active = 1 GROUP BY s.id ORDER BY s.display_order ASC LIMIT 9")->fetchAll(); } catch(Exception $e) { $services = []; }
try { $reviews = $db->query("SELECT r.*, c.name as client_name, s.name as service_name FROM reviews r JOIN customers c ON c.id = r.customer_id LEFT JOIN services s ON s.id = r.service_id WHERE r.status = 'approved' ORDER BY r.is_featured DESC, r.approved_at DESC LIMIT 12")->fetchAll(); } catch(Exception $e) { $reviews = []; }
try { $rating = getAverageRating(); } catch(Exception $e) { $rating = ['average'=>0,'total'=>0]; }
$placeholderReviews = [
    ['name'=>'Adaeze O.','service'=>'Knotless Braids','rating'=>5,'text'=>'Absolutely incredible work! My knotless braids are so neat and natural-looking. I\'ve had so many compliments. Will definitely be coming back!'],
    ['name'=>'Fatima B.','service'=>'Box Braids','rating'=>5,'text'=>'Professional, warm and so talented. The atmosphere was lovely and my braids lasted over 2 months. 100% recommend BraidedbyAGB.'],
    ['name'=>'Sarah K.','service'=>'Cornrows','rating'=>5,'text'=>'Found BraidedbyAGB on Instagram and I\'m so glad I did. Punctual, professional and the results were flawless. Booking again next month!'],
    ['name'=>'Blessing A.','service'=>'Starter Locs','rating'=>5,'text'=>'Started my loc journey here and I couldn\'t be happier. So knowledgeable and patient. The aftercare advice alone was worth it!'],
];
$displayReviews = !empty($reviews) ? $reviews : $placeholderReviews;
$reviewsAreReal = !empty($reviews);
function getServiceStyle(string $slug): array {
    $map = ['knotless'=>['grad'=>'linear-gradient(145deg,#4B0082,#9400D3)','tag'=>'Most Popular'],'box'=>['grad'=>'linear-gradient(145deg,#3a0060,#7a0080)','tag'=>'Classic'],'feed'=>['grad'=>'linear-gradient(145deg,#2d0050,#6600aa)','tag'=>'Seamless'],'cornrow'=>['grad'=>'linear-gradient(145deg,#5c003c,#8B0060)','tag'=>'Neat'],'twist'=>['grad'=>'linear-gradient(145deg,#380060,#800080)','tag'=>'Elegant'],'loc'=>['grad'=>'linear-gradient(145deg,#1a0040,#4B0082)','tag'=>'Protective'],'starter'=>['grad'=>'linear-gradient(145deg,#1a0040,#4B0082)','tag'=>'Journey'],'faux'=>['grad'=>'linear-gradient(145deg,#2a0044,#660099)','tag'=>'Protective'],'kid'=>['grad'=>'linear-gradient(145deg,#660044,#aa0066)','tag'=>'Gentle'],'underwig'=>['grad'=>'linear-gradient(145deg,#3a0030,#700055)','tag'=>'Foundation']];
    foreach ($map as $k => $s) { if (stripos($slug,$k)!==false) return $s; }
    static $i=0; $f=[['grad'=>'linear-gradient(145deg,#4B0082,#800080)','tag'=>'Style'],['grad'=>'linear-gradient(145deg,#2d0050,#800080)','tag'=>'Style'],['grad'=>'linear-gradient(145deg,#500050,#9400D3)','tag'=>'Style']]; return $f[($i++)%3];
}
$formSent = false; $formError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['contact_submit'])) {
    if (!verifyCsrf($_POST['csrf_token'] ?? '')) {
        $formError = 'Security error. Please refresh and try again.';
    } elseif (!verifyRecaptcha($_POST['g-recaptcha-response'] ?? '')) {
        $formError = 'Please complete the reCAPTCHA verification.';
    } else {
        $name    = sanitize($_POST['contact_name']    ?? '');
        $email   = sanitizeEmail($_POST['contact_email'] ?? '');
        $phone   = sanitize($_POST['contact_phone']   ?? '');
        $message = sanitize($_POST['contact_message'] ?? '');
        if (!$name || !$email || !$message) {
            $formError = 'Please fill in your name, email and message.';
        } elseif (!validateEmail($email)) {
            $formError = 'Please enter a valid email address.';
        } elseif (isSalesPitch($name, $email, $message)) {
            error_log('Homepage enquiry filtered as sales pitch from ' . $email);
            $formSent = true;
        } else {
            try {
                require_once __DIR__ . '/../includes/mailer.php';
                $mail = createMailer();
                $mail->addAddress(SITE_EMAIL);
                $mail->Subject = 'Website Enquiry from ' . $name;
                $mail->Body = emailWrapper("
                    <h2>New Homepage Enquiry</h2>
                    <div class='detail-box'>
                      <table>
                        <tr><td>Name:</td><td>{$name}</td></tr>
                        <tr><td>Email:</td><td>{$email}</td></tr>
                        <tr><td>Phone:</td><td>" . ($phone ?: 'Not provided') . "</td></tr>
                        <tr><td>Message:</td><td>{$message}</td></tr>
                      </table>
                    </div>
                ");
                $mail->send();
                $formSent = true;
            } catch (Exception $e) {
                $formError = 'Message could not be sent. Please WhatsApp or call us directly on ' . waNumberDisplay() . '.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>BraidedbyAGB — African Hair Braiding Specialist · Farnborough, UK</title>
  <meta name="description" content="Professional African hair braiding specialist in Farnborough, Hampshire. Knotless braids, box braids, cornrows, starter locs and more. Book online today.">
 <link rel="icon" type="image/png" href="/favicon-96x96.png" sizes="96x96" />
<link rel="icon" type="image/svg+xml" href="/favicon.svg" />
<link rel="shortcut icon" href="/favicon.ico" />
<link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png" />
<link rel="manifest" href="/site.webmanifest" />
  <link rel="canonical" href="https://braidedbyagb.co.uk">
  <meta property="og:type" content="website">
  <meta property="og:url" content="https://braidedbyagb.co.uk">
  <meta property="og:title" content="BraidedbyAGB — African Hair Braiding Specialist · Farnborough, UK">
  <meta property="og:description" content="Professional African hair braiding specialist in Farnborough, Hampshire. Knotless braids, box braids, cornrows, starter locs and more. Book online today.">
  <meta property="og:image" content="https://braidedbyagb.co.uk/assets/images/braidedbyagblogo.png">
  <meta name="twitter:card" content="summary_large_image">
  <script type="application/ld+json">
  {
    "@context": "https://schema.org",
    "@type": "LocalBusiness",
    "name": "BraidedbyAGB",
    "description": "Professional African hair braiding specialist in Farnborough, Hampshire. Knotless braids, box braids, cornrows, starter locs and more.",
    "url": "https://braidedbyagb.co.uk",
    "telephone": "+<?= waNumberIntl() ?>",
    "image": "https://braidedbyagb.co.uk/assets/images/braidedbyagblogo.png",
    "priceRange": "££",
    "address": {
      "@type": "PostalAddress",
      "addressLocality": "Farnborough",
      "addressRegion": "Hampshire",
      "postalCode": "GU14",
      "addressCountry": "GB"
    },
    "geo": {
      "@type": "GeoCoordinates",
      "latitude": "51.2965",
      "longitude": "-0.7486"
    },
    "openingHoursSpecification": [
      <?php $ohDays = [1=>'Monday',2=>'Tuesday',3=>'Wednesday',4=>'Thursday',5=>'Friday',6=>'Saturday',7=>'Sunday']; $ohOut = [];
            foreach ($ohDays as $n => $dn) { $oh = businessHours(date('Y-m-d', strtotime('monday this week +' . ($n - 1) . ' day')));
              $ohOut[] = '{ "@type": "OpeningHoursSpecification", "dayOfWeek": "' . $dn . '", "opens": "' . htmlspecialchars($oh['start']) . '", "closes": "' . htmlspecialchars($oh['end']) . '" }'; }
            echo implode(",\n      ", $ohOut); ?>
    ],
    "sameAs": [
      "https://instagram.com/BraidedbyAGB",
      "<?= waUrl() ?>"
    ]
  }
  </script>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600;700;800;900&family=Lato:ital,wght@0,300;0,400;0,700;1,300;1,400&family=Cormorant+Garamond:ital,wght@0,600;1,400;1,600;1,700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="/assets/css/brand.css">
<?php include __DIR__ . '/../includes/brand-styles.php'; ?>
  <link rel="stylesheet" href="/assets/css/home.css?v=<?= @filemtime(__DIR__ . '/../assets/css/home.css') ?: 1 ?>">
<?php include __DIR__ . '/../includes/gtag.php'; ?>
</head>
<body>

<!-- NAV -->
<header class="sp-nav" id="site-header">
  <div class="sp-nav-inner">
    <a href="/" class="sp-logo"><img src="/assets/images/braidedbyagblogo.png" alt="BraidedbyAGB"></a>
    <nav class="sp-nav-links" id="spNavLinks">
      <a href="#about">About</a>
      <a href="/booking">Services</a>
      <a href="/gallery">Gallery</a>
      <a href="#testimonials">Testimonials</a>
      <a href="#policy">Policy</a>
      <a href="#contact">Contact</a>
    </nav>
    <a href="/booking" class="btn btn-gold sp-book-btn">Book Now</a>
    <button class="sp-hamburger" id="spHamburger" aria-label="Menu">
      <span></span><span></span><span></span>
    </button>
  </div>
  <div class="sp-mobile-menu" id="spMobileMenu">
    <a href="#about">About</a>
    <a href="/booking">Services</a>
    <a href="/gallery">Gallery</a>
    <a href="#testimonials">Testimonials</a>
    <a href="#policy">Policy</a>
    <a href="#contact">Contact</a>
    <a href="/booking" class="btn btn-gold" style="margin-top:8px;width:100%;justify-content:center;">Book Now</a>
  </div>
</header>

<main>

<!-- HERO -->
<section class="sp-hero">
  <div class="sp-hero-bg">
    <img src="/assets/images/homeimg.png" alt="" class="sp-hero-img" onerror="this.style.display='none'">
    <div class="sp-hero-overlay"></div>
  </div>
  <div class="sp-hero-content">
    <p class="sp-hero-eyebrow">Premium Hair Studio · Farnborough</p>
    <h1 class="sp-hero-title">Precision.<br>Artistry.<br><em>Confidence.</em></h1>
    <p class="sp-hero-body">Authentic African braiding and protective styles, one client at a time in a private studio.</p>
    <div class="sp-hero-btns">
      <a href="/booking" class="btn btn-gold btn-lg">Book Appointment</a>
    </div>
    <div class="sp-hero-links">
      <a href="#policy">Booking policy ›</a>
      <a href="#" data-agb-install>📲 Install our app</a>
    </div>
  </div>
  <div class="sp-hero-aside">
    <img src="/assets/images/homeimg.png" alt="BraidedbyAGB styles" onerror="this.parentElement.classList.add('no-img')">
  </div>
</section>

<!-- ABOUT (owner-approved 11 Dec 2026, docs/mockups/2026-12-homepage-declutter.png + founder-options.png) -->
<section class="sp-section sp-about" id="about">
  <div class="sp-container">
    <div class="sp-founder2">
      <div class="sp-founder2-head">
        <p class="sp-label dark">Meet your stylist</p>
        <h2 class="sp-title dark">The hands behind<br>BraidedbyAGB</h2>
      </div>
      <div class="sp-founder2-media">
        <div class="sp-founder2-photo"><img src="/assets/images/founder-glory.jpg" alt="Glory, founder and lead stylist of BraidedbyAGB" width="640" height="794" loading="lazy"></div>
        <div class="sp-founder2-quote">
          <q>Your hair is your crown. I'm just here to make sure it shines.</q>
          <div class="sp-founder2-who">Glory<span>Founder &amp; Lead Stylist</span></div>
        </div>
      </div>
      <div class="sp-founder2-body">
        <p>I started BraidedbyAGB from a love of African hair culture. Every appointment is one-to-one in my Farnborough studio: no rush, clean partings, healthy hair and a finish you'll love.</p>
        <div class="sp-chips"><span>Neat, detailed braids</span><span>One client at a time</span><span>Long-lasting styles</span></div>
        <p class="sp-founder2-more"><a href="/about" class="sp-textlink">Read my story ›</a></p>
      </div>
    </div>
  </div>
</section>

<!-- STUDIO (owner-approved photo of the salon; docs/mockups/2026-11-studio-section.png) -->
<section class="sp-section sp-studio" id="studio">
  <div class="sp-container">
    <div class="sp-studio-grid">
      <div class="sp-studio-body">
        <p class="sp-label dark">The Studio</p>
        <h2 class="sp-title dark">Your space for the day</h2>
        <p>Bright, calm and comfortable, with a proper styling chair made for longer styles.</p>
      </div>
      <figure class="sp-studio-photo">
        <img src="/assets/images/studio.jpg" alt="Inside the BraidedbyAGB studio in Farnborough: styling chair and mirrors" loading="lazy" width="1178" height="2048">
      </figure>
    </div>
  </div>
</section>

<!-- (Our Services section removed 23 Nov 2026 at the owner's request: services live on /booking with photos and details. docs/mockups/2026-11-remove-home-services.png) -->

<!-- TESTIMONIALS -->
<section class="sp-section sp-testimonials" id="testimonials">
  <div class="sp-container">
    <p class="sp-label dark">Reviews</p>
    <h2 class="sp-title dark">What clients say</h2>
    <div class="sp-reviews-carousel" data-reviews-carousel>
      <div class="sp-reviews-track" data-track>
        <?php foreach ($displayReviews as $r):
          $rName=$reviewsAreReal?$r['client_name']:$r['name'];
          $rText=$reviewsAreReal?$r['review_text']:$r['text'];
          $rSvc=$reviewsAreReal?($r['service_name']??''):$r['service'];
          $rStars=$reviewsAreReal?(int)$r['rating']:$r['rating'];
        ?>
        <div class="sp-review">
          <div class="sp-stars"><?php for($i=1;$i<=5;$i++): ?><span class="<?= $i<=$rStars?'on':'' ?>">★</span><?php endfor; ?></div>
          <blockquote>"<?= htmlspecialchars(html_entity_decode((string)$rText, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?>"</blockquote>
          <div class="sp-review-meta"><strong><?= htmlspecialchars(html_entity_decode((string)$rName, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?></strong><?php if($rSvc): ?><span><?= htmlspecialchars($rSvc) ?></span><?php endif; ?></div>
        </div>
        <?php endforeach; ?>
      </div>
      <div class="sp-carousel-nav" data-nav hidden>
        <button type="button" class="sp-carousel-btn" data-prev aria-label="Previous testimonials">&lsaquo;</button>
        <div class="sp-carousel-dots" data-dots></div>
        <button type="button" class="sp-carousel-btn" data-next aria-label="Next testimonials">&rsaquo;</button>
      </div>
    </div>
    <div style="text-align:center;margin-top:18px"><a href="/review" class="sp-textlink">Leave a review ★</a></div>
  </div>
</section>
<script>
(function(){
  var root = document.querySelector('[data-reviews-carousel]');
  if (!root) return;
  var track = root.querySelector('[data-track]');
  var nav   = root.querySelector('[data-nav]');
  var dotsC = root.querySelector('[data-dots]');
  var prev  = root.querySelector('[data-prev]');
  var next  = root.querySelector('[data-next]');
  var dots  = [];
  function pageW(){ return track.clientWidth || 1; }
  function pages(){ return Math.max(1, Math.round(track.scrollWidth / pageW())); }
  function page(){ return Math.round(track.scrollLeft / pageW()); }
  function refresh(){
    dots.forEach(function(d,i){ d.classList.toggle('on', i === page()); });
    prev.disabled = page() <= 0;
    next.disabled = page() >= pages() - 1;
  }
  function build(){
    if (track.scrollWidth <= track.clientWidth + 4){ nav.hidden = true; return; }
    nav.hidden = false;
    dotsC.innerHTML = ''; dots = [];
    for (var i = 0; i < pages(); i++){
      var b = document.createElement('button');
      b.type = 'button'; b.setAttribute('aria-label', 'Go to testimonials page ' + (i + 1));
      (function(idx){ b.addEventListener('click', function(){ track.scrollTo({ left: idx * pageW(), behavior: 'smooth' }); }); })(i);
      dotsC.appendChild(b); dots.push(b);
    }
    refresh();
  }
  prev.addEventListener('click', function(){ track.scrollBy({ left: -pageW(), behavior: 'smooth' }); });
  next.addEventListener('click', function(){ track.scrollBy({ left:  pageW(), behavior: 'smooth' }); });
  var st; track.addEventListener('scroll', function(){ clearTimeout(st); st = setTimeout(refresh, 60); });
  var rt; window.addEventListener('resize', function(){ clearTimeout(rt); rt = setTimeout(build, 150); });
  build();
})();
</script>

<!-- CONTACT -->
<section class="sp-section sp-contact" id="contact">
  <div class="sp-container">
    <p class="sp-label dark">Contact</p>
    <h2 class="sp-title dark">Got a question?</h2>
    <div class="sp-contact2">
      <div class="sp-contact-info">
        <div class="sp-cbtns">
          <a href="<?= waUrl() ?>" target="_blank" rel="noopener" class="sp-cb"><i>💬</i>WhatsApp</a>
          <a href="tel:<?= waNumberLocal() ?>" class="sp-cb"><i>📞</i>Call</a>
          <?php [$emU, $emD] = explode('@', 'hello@braidedbyagb.co.uk', 2); ?>
          <a href="/contact" class="sp-cb" id="spEmailBtn" data-u="<?= htmlspecialchars(strrev($emU)) ?>" data-d="<?= htmlspecialchars(strrev($emD)) ?>"><i>✉️</i>Email</a>
        </div>
        <p class="sp-addr">📍 <?= htmlspecialchars(salonAddress()) ?></p>
        <p class="sp-soc"><?php $socBits = [];
          foreach (socialLinks() as $sl) $socBits[] = '<a href="' . htmlspecialchars($sl['url']) . '" target="_blank" rel="noopener">' . htmlspecialchars($sl['label']) . '</a>';
          echo implode(' · ', $socBits); ?></p>
      </div>
      <details class="sp-form-toggle"<?= ($formSent || $formError) ? ' open' : '' ?>>
        <summary>✍️ Prefer to write? Send us a message</summary>
      <div class="sp-contact-form-wrap">
        <?php if ($formSent): ?>
          <div class="sp-form-success"><span>✓</span><h4>Message Sent!</h4><p>Thank you, we'll be in touch within 24 hours.</p></div>
        <?php else: ?>
          <?php if ($formError): ?><div class="sp-form-error"><?= htmlspecialchars($formError) ?></div><?php endif; ?>
          <form method="POST" class="sp-form">
            <input type="hidden" name="contact_submit" value="1">
            <div style="position:absolute;left:-9999px;top:auto;width:1px;height:1px;overflow:hidden" aria-hidden="true"><label>Leave this empty<input type="text" name="hp_site" value="" tabindex="-1" autocomplete="off"></label></div>
            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
            <div class="sp-field"><label>Full Name</label><input type="text" name="contact_name" placeholder="Your full name" required></div>
            <div class="sp-field"><label>Email</label><input type="email" name="contact_email" placeholder="your@email.com" required></div>
            <div class="sp-field"><label>Phone <span>(optional)</span></label><input type="tel" name="contact_phone" placeholder="07700 000000"></div>
            <div class="sp-field"><label>Message</label><textarea name="contact_message" rows="5" placeholder="How can we help you?" required></textarea></div>
            <div class="sp-field"><div class="g-recaptcha" data-sitekey="<?= RECAPTCHA_SITE_KEY ?>"></div></div>
            <button type="submit" class="btn btn-gold" style="width:100%;justify-content:center">Send Message</button>
          </form>
        <?php endif; ?>
      </div>
      </details>
    </div>
  </div>
</section>
<script>
(function(){var a=document.getElementById('spEmailBtn');if(!a)return;function r(s){return s.split('').reverse().join('')}
a.href='mai'+'lto:'+r(a.getAttribute('data-u')||'')+String.fromCharCode(64)+r(a.getAttribute('data-d')||'');})();
</script>

<!-- POLICY -->
<section class="sp-section sp-policy" id="policy">
  <div class="sp-container">
    <p class="sp-label">Before you book</p>
    <h2 class="sp-title">Booking policy in short</h2>
    <ul class="sp-policy-list">
      <li><span>📅</span><div><strong>Deposit</strong> secures your slot and is non-refundable. Book on the website (contact us if your style isn't listed).</div></li>
      <li><span>⏰</span><div><strong>48+ hours' notice</strong> moves your deposit to a new date within 30 days. Within 48 hours it is lost.</div></li>
      <li><span>🕐</span><div><strong>20+ mins late:</strong> £20 fee. 30+ mins: may be cancelled or rescheduled.</div></li>
      <li><span>💇</span><div><strong>Hair</strong> clean, detangled and fully dry.</div></li>
      <li><span>✨</span><div><strong>Prices are labour only.</strong> Extensions: request when you book and pay upfront.</div></li>
      <li><span>💳</span><div><strong>Balance on the day:</strong> cash or bank transfer only.</div></li>
    </ul>
    <div style="text-align:center;margin-top:32px"><a href="/policies" class="btn btn-outline">Read Full Policy</a></div>
  </div>
</section>

</main>

<!-- FOOTER -->
<footer class="sp-footer">
  <div class="sp-container">
    <div class="sp-footer-inner">
      <p>Copyright © <?= date('Y') ?> BraidedbyAGB. All rights reserved.</p>
      <div class="sp-footer-links">
        <a href="/policies">Privacy Policy</a>
        <a href="/policies#cancellation">Cancellation Policy</a>
        <a href="/policies#refund">Refund Policy</a>
      </div>
    </div>
  </div>
</footer>

<?php include __DIR__ . '/../includes/whatsapp-float.php'; ?>
<div class="toast" id="toast" role="alert" aria-live="polite"></div>

<script src="/assets/js/main.js"></script>
<script src="https://www.google.com/recaptcha/api.js" async defer></script>
<script>
const ham=document.getElementById('spHamburger'),menu=document.getElementById('spMobileMenu');
if(ham&&menu){ham.addEventListener('click',()=>{ham.classList.toggle('open');menu.classList.toggle('open');});menu.querySelectorAll('a').forEach(a=>a.addEventListener('click',()=>{ham.classList.remove('open');menu.classList.remove('open');}));}
document.querySelectorAll('a[href^="#"]').forEach(a=>{a.addEventListener('click',e=>{const t=document.querySelector(a.getAttribute('href'));if(t){e.preventDefault();t.scrollIntoView({behavior:'smooth',block:'start'});}});});
const spForm=document.querySelector('.sp-form');
if(spForm){spForm.addEventListener('submit',function(e){if(typeof grecaptcha==='undefined'||grecaptcha.getResponse().length===0){e.preventDefault();alert('Please tick the “I’m not a robot” box to continue.');}});}
</script>
</body>
</html>