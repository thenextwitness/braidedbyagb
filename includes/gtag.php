<?php /* Google tag — GA4 (G-TT318QC078), used for Analytics + Ads */ ?>
<?php require_once __DIR__ . '/visits.php'; visitLog(); /* own visitor count for the admin dashboard */ ?>
<?php require_once __DIR__ . '/meta-pixel.php'; /* Meta Pixel base (renders only if configured) */ ?>
<!-- Google tag (gtag.js) -->
<script async src="https://www.googletagmanager.com/gtag/js?id=G-TT318QC078"></script>
<script>
  window.dataLayer = window.dataLayer || [];
  function gtag(){dataLayer.push(arguments);}
  gtag('js', new Date());
  gtag('config', 'G-TT318QC078');
</script>
