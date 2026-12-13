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
    <a href="/" class="sp-logo header-logo" aria-label="BraidedbyAGB Home">
      <div class="logo-icon">
        <!-- Stylized woman with orbital ring — SVG representation of brand logo -->
        <svg viewBox="0 0 48 48" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
          <ellipse cx="24" cy="24" rx="22" ry="10" stroke="#D4AF37" stroke-width="1.5" fill="none" transform="rotate(-20 24 24)" opacity="0.9"/>
          <circle cx="24" cy="13" r="6" fill="#800080"/>
          <path d="M16 22 Q14 34 18 38 Q24 42 30 38 Q34 34 32 22" fill="#800080"/>
          <path d="M20 38 Q18 44 16 46" stroke="#800080" stroke-width="3" stroke-linecap="round"/>
          <path d="M28 38 Q28 43 26 46" stroke="#800080" stroke-width="2.5" stroke-linecap="round"/>
          <path d="M26 46 Q28 47 32 46" stroke="#800080" stroke-width="2" stroke-linecap="round"/>
          <circle cx="6" cy="28" r="2" fill="#D4AF37" opacity="0.7"/>
        </svg>
      </div>
      <div class="logo-text">
        <span class="logo-brand">BraidedbyAGB</span>
        <span class="logo-tagline">African Hair Braiding Specialist</span>
      </div>
    </a>
    <nav class="sp-nav-links" id="spNavLinks">
      <a href="/about">About</a>
      <a href="/booking">Services</a>
      <a href="/gallery">Gallery</a>
      <a href="/gift/">Gift Vouchers</a>
      <a href="#testimonials">Reviews</a>
      <a href="/policies">Policy</a>
      <a href="/contact">Contact</a>
    </nav>
    <a href="/booking" class="btn btn-gold sp-book-btn">Book Now</a>
    <button class="sp-hamburger" id="spHamburger" aria-label="Menu">
      <span></span><span></span><span></span>
    </button>
  </div>
  <div class="sp-mobile-menu" id="spMobileMenu">
    <a href="/about">About</a>
    <a href="/booking">Services</a>
    <a href="/gallery">Gallery</a>
    <a href="/gift/">🎁 Gift Vouchers</a>
    <a href="#testimonials">Reviews</a>
    <a href="/policies">Policy</a>
    <a href="/contact">Contact</a>
    <a href="/booking" class="btn btn-gold" style="margin-top:8px;width:100%;justify-content:center;">Book Now</a>
  </div>
</header>

<main>

<!-- HERO -->
<section class="sp-hero">
  <div class="sp-hero-bg">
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
      <a href="/gift/">🎁 Gift vouchers ›</a>
      <a href="/policies">Booking policy ›</a>
      <a href="#" data-agb-install>📲 Install our app</a>
    </div>
  </div>
  <!-- Owner's own work (chosen 12 Dec 2026, docs/mockups/2026-12-hero-photo-v3.png) -->
  <div class="sp-hero-work">
    <div class="sp-hero-grid">
      <img src="/assets/images/hero/french-braids.jpg" alt="French braids with buns" width="640" height="800">
      <img src="/assets/images/hero/twists.jpg" alt="Twists" width="640" height="800">
      <img src="/assets/images/hero/french-curls.jpg" alt="Long French curls" width="640" height="800">
      <img src="/assets/images/hero/locs.jpg" alt="Locs" width="640" height="800">
    </div>
    <p>Real clients · braided at the studio</p>
  </div>
</section>

<!-- GIFT VOUCHERS banner (owner-approved 13 Dec 2026, docs/mockups/2026-12-home-gift-band.png; owner's wording).
     The message follows the season by itself (voucherOccasion in includes/vouchers.php). -->
<?php require_once __DIR__ . '/../includes/vouchers.php'; $gvOcc = voucherOccasion(); ?>
<section class="sp-gift" style="padding:28px 16px;background:#fff">
  <a href="/gift/" style="display:flex;align-items:center;gap:16px;max-width:760px;margin:0 auto;text-decoration:none;border-radius:18px;padding:22px 20px;background:linear-gradient(145deg,#7A0050 0%,#A8146E 55%,#CC1A8A 100%);color:#fff;position:relative;box-shadow:0 10px 26px rgba(122,0,80,.22)">
    <span style="position:absolute;inset:7px;border:1px solid rgba(240,192,48,.55);border-radius:13px;pointer-events:none"></span>
    <span style="font-size:2.6rem;line-height:1;flex:0 0 auto" aria-hidden="true">🎁</span>
    <span style="flex:1;min-width:0">
      <span style="display:block;font-family:'Cormorant Garamond',serif;font-style:italic;font-weight:600;font-size:1.55rem;color:#F0C030;line-height:1.1"><?= htmlspecialchars($gvOcc['title']) ?></span>
      <span style="display:block;font-family:Lato,sans-serif;font-size:.95rem;line-height:1.45;margin-top:6px;color:#fff"><?= htmlspecialchars($gvOcc['body']) ?></span>
      <span style="display:block;font-family:Lato,sans-serif;font-size:.85rem;line-height:1.45;margin-top:6px;color:#fff;opacity:.92"><strong>From £20</strong> · Delivered straight to their inbox.</span>
      <span style="display:block;font-family:Lato,sans-serif;font-size:.75rem;line-height:1.4;margin-top:4px;color:#F0C030"><?= htmlspecialchars(VOUCHER_OCCASIONS) ?></span>
      <span style="display:inline-block;margin-top:12px;background:#F0C030;color:#2A0020;font-family:Montserrat,sans-serif;font-weight:800;font-size:.75rem;letter-spacing:.08em;border-radius:8px;padding:9px 14px">BUY A GIFT VOUCHER ›</span>
    </span>
  </a>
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

<!-- FIND OUT MORE (owner-approved 12 Dec 2026, docs/mockups/2026-12-homepage-short.png):
     studio deleted; contact + policy summary live on /contact and /policies. -->
<section class="sp-section sp-quick">
  <div class="sp-container">
    <p class="sp-label dark">Find out more</p>
    <div class="sp-qgrid">
      <a href="/about"><i>💜</i><span>About<small>My story</small></span></a>
      <a href="/gallery"><i>📸</i><span>Gallery<small>Styles I've done</small></span></a>
      <a href="/contact"><i>💬</i><span>Contact<small>WhatsApp, call, email</small></span></a>
      <a href="/policies"><i>📋</i><span>Policy<small>Deposits &amp; late fees</small></span></a>
    </div>
    <a href="/booking" class="btn btn-gold btn-lg sp-quick-book">Book Appointment</a>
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
<script>
const ham=document.getElementById('spHamburger'),menu=document.getElementById('spMobileMenu');
if(ham&&menu){ham.addEventListener('click',()=>{ham.classList.toggle('open');menu.classList.toggle('open');});menu.querySelectorAll('a').forEach(a=>a.addEventListener('click',()=>{ham.classList.remove('open');menu.classList.remove('open');}));}
document.querySelectorAll('a[href^="#"]').forEach(a=>{a.addEventListener('click',e=>{const t=document.querySelector(a.getAttribute('href'));if(t){e.preventDefault();t.scrollIntoView({behavior:'smooth',block:'start'});}});});
</script>
</body>
</html>