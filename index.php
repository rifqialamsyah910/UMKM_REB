<?php
require_once __DIR__ . '/config/koneksi.php';

$store_name      = setting($pdo, 'store_name', 'Bebek Goreng Bumbu Hitam Madura');
$store_address   = setting($pdo, 'store_address', 'Gg. Empang Batu No.165, Sukamaju, Cilodong, Depok, Jawa Barat');
$store_hours     = setting($pdo, 'store_hours', 'Senin - Minggu, 7:00 - 23:59');
$store_instagram = setting($pdo, 'store_instagram', '@bebekrumahan09');
$store_ig_url    = setting($pdo, 'store_instagram_url', '#');

$produk_galeri = $pdo->query("
    SELECT p.id, p.name, p.image
    FROM products p
    LEFT JOIN categories c ON c.id = p.category_id
    WHERE p.is_active = 1 AND p.image IS NOT NULL AND p.image <> ''
      AND (c.slug IS NULL OR (c.slug <> 'tambahan-extra-topping' AND LOWER(c.name) NOT IN ('tambahan', 'tambahan / extra topping')))
    ORDER BY p.created_at DESC
    LIMIT 6
")->fetchAll();

$menu_produk = $pdo->query("
  SELECT p.id, p.name, p.description, p.price, p.image
  FROM products p
  LEFT JOIN categories c ON c.id = p.category_id
  WHERE p.is_active = 1
    AND (c.slug IS NULL OR (c.slug <> 'tambahan-extra-topping' AND LOWER(c.name) NOT IN ('tambahan', 'tambahan / extra topping')))
  ORDER BY p.sort_order ASC, p.created_at DESC, p.id DESC
")->fetchAll();

$testimoni = $pdo->query("
  SELECT name, rating, message, created_at
  FROM reviews
  WHERE is_approved = 1
  ORDER BY created_at DESC
  LIMIT 6
")->fetchAll();

$home_url = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/index.php')) . '/index.php';
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>BGBH - Bebek Goreng Bumbu Hitam Madura</title>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Playfair+Display:wght@600;700;800&display=swap" rel="stylesheet">

<style>
*{margin:0;padding:0;box-sizing:border-box}
html{scroll-behavior:smooth}
body{font-family:"DM Sans",sans-serif;background:#f8f1e7;color:#351b18;overflow-x:hidden;animation:page .8s ease}
@keyframes page{from{opacity:0;transform:translateX(35px)}to{opacity:1;transform:none}}

#loader{position:fixed;inset:0;z-index:9999;display:flex;flex-direction:column;align-items:center;justify-content:center;background:radial-gradient(circle,#642820,#351512 55%,#190908);transition:.7s}
#loader.hide{opacity:0;visibility:hidden}
.loader-logo{font:800 58px "Playfair Display";letter-spacing:6px;color:#e8b76a;animation:pulse 1.5s infinite alternate}
.loader-line{width:190px;height:3px;margin-top:20px;background:#ffffff26;overflow:hidden;border-radius:10px}
.loader-line:after{content:"";display:block;width:50%;height:100%;background:#e8b76a;animation:load 1.2s infinite}
.loader-text{margin-top:14px;color:#e7d7c7;font-size:13px;letter-spacing:1px}
@keyframes pulse{to{transform:scale(1.06);opacity:1}}
@keyframes load{from{transform:translateX(-120%)}to{transform:translateX(320%)}}

header{position:fixed;top:0;left:0;width:100%;z-index:1000;background:#351b18f2;backdrop-filter:blur(14px);box-shadow:0 5px 25px #0002;transition:.3s}
header.scrolled{background:#2d1613fa;box-shadow:0 8px 30px #0004}
.container{min-height:78px;display:flex;align-items:center;justify-content:space-between;padding:0 32px}
.logo{font:800 30px "Playfair Display";letter-spacing:4px;color:#e8b76a}
.nav-toggle{display:none}
nav{margin-left:auto}
nav ul{display:flex;align-items:center;justify-content:flex-end;gap:24px;list-style:none}
nav a{position:relative;display:inline-block;color:#f8eee2;text-decoration:none;font-size:13px;font-weight:600;padding:10px 0;transition:.3s}
nav a:hover,nav a.active{color:#e8b76a}
nav a:after{content:"";position:absolute;left:50%;bottom:1px;width:0;height:2px;background:#e8b76a;transform:translateX(-50%);transition:.3s}
nav a:hover:after,nav a.active:after{width:100%}
.login-btn{padding:9px 19px!important;margin-left:4px;border:1px solid #e8b76a;border-radius:8px;color:#e8b76a!important}
.login-btn:after{display:none}
.login-btn:hover{color:#351b18!important;background:#e8b76a;box-shadow:0 0 10px #e8b76a80,0 0 25px #e8b76a40;transform:translateY(-2px)}

.hero{min-height:650px;background-position:center;background-size:cover;background-repeat:no-repeat;position:relative}
.hero:after{content:"";position:absolute;left:0;right:0;bottom:0;height:130px;background:linear-gradient(transparent,#f8f1e7)}

.galeri-section{padding:30px 0 80px;overflow:hidden;text-align:center}
.galeri-section h2{font:600 42px "Playfair Display";color:#4b241e;margin-bottom:30px}
.galeri-container{display:flex;width:max-content;gap:22px;animation:gallery 28s linear infinite}
.galeri-container:hover{animation-play-state:paused}
@keyframes gallery{to{transform:translateX(-50%)}}
.galeri-item{width:270px;height:190px;flex-shrink:0;border-radius:18px;overflow:hidden;background:#fffaf4;box-shadow:0 12px 28px #4823191f;transition:.35s}
.galeri-item:hover{transform:translateY(-8px) scale(1.03);box-shadow:0 20px 35px #48231933}
.galeri-item img{width:100%;height:100%;object-fit:cover;display:block;transition:.5s}
.galeri-item:hover img{transform:scale(1.08)}

.highlight-section{padding:70px 6%}
.highlight-container{max-width:1150px;margin:auto;display:grid;grid-template-columns:repeat(3,1fr);gap:24px}
.highlight-box{position:relative;padding:38px 28px 35px;text-align:center;background:#fffaf4;border-radius:20px;border:1px solid #7038261a;box-shadow:0 12px 30px #48231914;transition:.35s}
.highlight-box:before{content:"";position:absolute;top:0;left:35px;right:35px;height:2px;background:linear-gradient(90deg,transparent,#e8b76a,transparent)}
.highlight-box:hover{transform:translateY(-8px);box-shadow:0 20px 38px #48231924}
.highlight-icon{width:66px;height:66px;margin:0 auto 20px;display:flex;align-items:center;justify-content:center;border-radius:18px;color:#9c5132;background:linear-gradient(145deg,#fff6e8,#f3dfc3);border:1px solid #9c513224;box-shadow:0 8px 20px #48231914;transition:.35s}
.highlight-icon svg{width:32px;height:32px}
.highlight-box:hover .highlight-icon{color:#b36b35;transform:translateY(-4px) scale(1.07);box-shadow:0 12px 28px #9c513229}
.highlight-box h3{font:600 21px "Playfair Display";color:#4b241e;margin-bottom:10px}
.highlight-box p{color:#806b60;font-size:14px;line-height:1.7}

.about-section{padding:80px 6%;scroll-margin-top:90px;background:#fffaf4;text-align:center}
.about-content{max-width:850px;margin:auto}
.about-content h2{font:600 42px "Playfair Display";color:#4b241e;margin-bottom:18px}
.about-content p{color:#806b60;font-size:16px;line-height:1.8}

.menu-section,.testimonials-section{padding:64px 6%;scroll-margin-top:90px}
.section-heading{max-width:760px;margin:0 auto 34px;text-align:center}
.section-heading h2{font:600 42px "Playfair Display";color:#4b241e;margin-bottom:12px}
.section-heading p{color:#806b60;font-size:15px;line-height:1.7}
.menu-grid,.testimonial-grid{max-width:1200px;margin:auto;display:grid;gap:16px}
.menu-grid{grid-template-columns:repeat(5,minmax(0,1fr))}
.testimonial-grid{grid-template-columns:repeat(3,minmax(0,1fr))}
.menu-card,.testimonial-card{overflow:hidden;background:#fffaf4;border:1px solid #7038261a;border-radius:14px;box-shadow:0 10px 26px #48231912}
.menu-card{display:block;color:inherit;text-decoration:none;cursor:pointer;transition:transform .2s,box-shadow .2s}
.menu-card:hover,.menu-card:focus-visible{transform:translateY(-3px);box-shadow:0 14px 28px #48231924}
.menu-card img,.menu-image-placeholder{display:block;width:100%;aspect-ratio:1/1;object-fit:cover;background:#f0e3d2}
.menu-image-placeholder{display:grid;place-items:center;color:#806b60;font-size:14px}
.menu-card-content{padding:12px}
.menu-card h3{font:600 15px "DM Sans";color:#4b241e;margin-bottom:5px;line-height:1.35;display:-webkit-box;-webkit-box-orient:vertical;-webkit-line-clamp:2;line-clamp:2;overflow:hidden;min-height:40px}
.menu-card p{height:32px;color:#806b60;font-size:11px;line-height:1.45;margin-bottom:8px;display:-webkit-box;-webkit-box-orient:vertical;-webkit-line-clamp:2;line-clamp:2;overflow:hidden}
.menu-price{color:#9c5132;font-weight:700;font-size:14px}
.testimonial-card{padding:24px}
.testimonial-stars{color:#bd792d;letter-spacing:2px;margin-bottom:12px}
.testimonial-card blockquote{color:#59453c;font-size:14px;line-height:1.7;margin-bottom:16px}
.testimonial-card strong{color:#4b241e;font-size:14px}
.empty-section{max-width:760px;margin:auto;padding:26px;text-align:center;color:#806b60;background:#fffaf4;border:1px dashed #9c513255;border-radius:12px}
.maps-section{padding:72px 6%;scroll-margin-top:90px;text-align:center;background:#eee3d1}
.maps-content{max-width:780px;margin:auto}
.maps-content h2{font:600 42px "Playfair Display";color:#4b241e;margin-bottom:12px}
.maps-content p{color:#59453c;font-size:15px;line-height:1.7;margin-bottom:22px}
.maps-link{display:inline-block;padding:12px 22px;border-radius:8px;background:#54221c;color:#fff7ee;text-decoration:none;font-weight:700;transition:.2s}
.maps-link:hover{background:#351512;transform:translateY(-2px)}

.cta{padding:100px 6%;background:linear-gradient(135deg,#54221c,#351512);text-align:center;position:relative;overflow:hidden}
.cta:before{content:"";position:absolute;width:350px;height:350px;border-radius:50%;background:#e8b76a14;top:-180px;left:-100px}
.cta-content{position:relative;max-width:800px;margin:auto}
.cta h2{font:600 clamp(30px,4vw,46px)/1.25 "Playfair Display";color:#fff7ee;margin-bottom:18px}
.cta p{color:#e4d3c4;font-size:15px;line-height:1.8;margin-bottom:30px}
.btn-cta-primary{display:inline-block;padding:13px 26px;border-radius:9px;background:#e8b76a;color:#351b18;font-weight:700;text-decoration:none;transition:.3s}
.btn-cta-primary:hover{transform:translateY(-3px);box-shadow:0 10px 25px #0004}

footer{background:#351b18;color:#f5e7d6;padding:60px 6% 25px}
.footer-container{max-width:1200px;margin:auto;display:grid;grid-template-columns:repeat(3,1fr);gap:40px}
.footer-item h3{font:600 19px "Playfair Display";color:#e8b76a;margin-bottom:13px}
.footer-item p{color:#d8c6b7;font-size:14px;line-height:1.7}
.instagram-link{display:flex;align-items:center;gap:10px;color:#d8c6b7;text-decoration:none;transition:.3s}
.instagram-link:hover{color:#e8b76a}
.instagram-link img{width:24px;height:24px;filter:brightness(0) invert(1)}
.footer-bottom{margin-top:45px;padding-top:22px;border-top:1px solid #ffffff1a;text-align:center;color:#aa9588;font-size:13px}

@media(max-width:1050px){
.container{padding:0 25px}nav ul{gap:15px}nav a{font-size:11px}.menu-grid{grid-template-columns:repeat(4,minmax(0,1fr))}
}
@media(max-width:800px){
.container{min-height:70px;padding:0 18px}.logo{font-size:25px}nav ul{gap:9px}nav a{font-size:9px}.login-btn{padding:7px 11px!important}.hero{min-height:550px}.highlight-container,.footer-container,.testimonial-grid{grid-template-columns:1fr}.menu-grid{grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}.menu-section{padding:48px 4%}.menu-card-content{padding:10px}.menu-card h3{font-size:13px;min-height:36px}.menu-card p{font-size:10px;height:29px}.menu-price{font-size:12px}
}
@media(max-width:500px){
.container{padding:0 12px}.logo{font-size:21px;letter-spacing:2px}nav ul{gap:5px}nav a{font-size:7px}.login-btn{padding:6px 8px!important}.hero{min-height:500px}.galeri-section h2{font-size:32px}.galeri-item{width:230px;height:160px}.highlight-icon{width:60px;height:60px}.menu-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.menu-section{padding:40px 12px}.menu-card{border-radius:10px}.menu-card img,.menu-image-placeholder{aspect-ratio:1/1}.menu-card-content{padding:9px}.menu-card h3{font-size:12px;min-height:32px}.menu-card p{font-size:10px;height:28px;margin-bottom:6px}.menu-price{font-size:12px}
}
@media(max-width:700px){
.container{position:relative;min-height:68px;padding:0 16px}
.logo{font-size:23px;letter-spacing:2px}
.nav-toggle{display:flex;width:44px;height:44px;flex-direction:column;align-items:center;justify-content:center;gap:5px;border:1px solid #e8b76a80;border-radius:9px;background:transparent;cursor:pointer}
.nav-toggle span{display:block;width:19px;height:2px;border-radius:2px;background:#e8b76a}
nav{display:none;position:absolute;top:100%;left:0;right:0;margin:0;padding:8px 14px 14px;background:#351b18fa;box-shadow:0 12px 22px #0004}
nav.open{display:block}
nav ul{display:flex;flex-direction:column;align-items:stretch;gap:2px}
nav li{width:100%}
nav a{display:block;width:100%;padding:11px 12px;font-size:14px}
nav a:after{display:none}
.login-btn{margin:4px 0 0!important;padding:10px 12px!important;text-align:center}
.hero{min-height:clamp(420px,72vh,620px);background-position:60% center}
.highlight-section{padding:42px 16px}
.about-section,.menu-section,.testimonials-section,.maps-section,.cta,footer{padding-left:16px;padding-right:16px}
.about-section,.menu-section,.testimonials-section,.maps-section{scroll-margin-top:78px}
.about-content h2,.section-heading h2,.maps-content h2{font-size:34px}
.about-content p,.maps-content p{font-size:14px}
.menu-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}
.menu-card h3{font-size:13px;min-height:36px}
.menu-card p{font-size:11px;height:32px}
.menu-price{font-size:13px}
.cta{padding-top:64px;padding-bottom:64px}
.footer-container{gap:24px}
}
</style>
</head>

<body>

<div id="loader">
  <div class="loader-logo">BGBH</div>
  <div class="loader-line"></div>
  <div class="loader-text">Menyiapkan halaman...</div>
</div>

<header id="navbar">
  <div class="container">
    <div class="logo">BGBH</div>
    <button class="nav-toggle" id="navToggle" type="button" aria-label="Buka menu" aria-controls="primary-nav" aria-expanded="false">
      <span></span><span></span><span></span>
    </button>
    <nav id="primary-nav">
      <ul>
        <li><a href="<?= e($home_url) ?>" class="active">Beranda</a></li>
        <li><a href="#tentang">Tentang</a></li>
        <li><a href="#menu">Menu</a></li>
        <li><a href="#testimoni">Testimoni</a></li>
        <li><a href="#maps">Maps</a></li>
        <li><a href="login.php" class="login-btn">Login</a></li>
      </ul>
    </nav>
  </div>
</header>

<section class="hero" style="background-image:linear-gradient(#26110e38,#26110e7a),url('gam/Banner BGBH.jpeg')"></section>

<section class="galeri-section">
  <h2>Galeri Foto</h2>
  <div class="galeri-container">

    <div class="galeri-item"><img src="gam/Paket hemat nasi bebek goreng dan es teh manis.jpeg"></div>
    <div class="galeri-item"><img src="gam/Ayam goreng.jpeg"></div>
    <div class="galeri-item"><img src="gam/Bebek goreng.jpeg"></div>
    <div class="galeri-item"><img src="gam/Paket hemat nasi ayam goreng dan es jeruk.jpeg"></div>
    <div class="galeri-item"><img src="gam/Es Telerrrr.jpeg"></div>

    <div class="galeri-item"><img src="gam/Paket hemat nasi bebek goreng dan es teh manis.jpeg"></div>
    <div class="galeri-item"><img src="gam/Ayam goreng.jpeg"></div>
    <div class="galeri-item"><img src="gam/Bebek goreng.jpeg"></div>
    <div class="galeri-item"><img src="gam/Paket hemat nasi ayam goreng dan es jeruk.jpeg"></div>
    <div class="galeri-item"><img src="gam/Es Telerrrr.jpeg"></div>

  </div>
</section>

<section class="highlight-section">
  <div class="highlight-container">

    <div class="highlight-box">
      <div class="highlight-icon">
        <svg viewBox="0 0 24 24" fill="none">
          <path d="M12 3S6.5 8.2 6.5 13.2C6.5 17.1 8.9 20 12 20s5.5-2.9 5.5-6.8C17.5 8.2 12 3 12 3Z" stroke="currentColor" stroke-width="1.7"/>
          <path d="M12 20c-1.6-1.6-2.2-3.3-1.8-5.2" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/>
        </svg>
      </div>
      <h3>Rasa Autentik</h3>
      <p>Bumbu hitam khas Madura yang tidak ada di tempat lain.</p>
    </div>

    <div class="highlight-box">
      <div class="highlight-icon">
        <svg viewBox="0 0 24 24" fill="none">
          <path d="M20 4C13.5 4 7.2 5.1 5 9.7c-1.5 3.1.1 6.6 3.3 7.6C12.9 18.7 17.8 15.7 20 4Z" stroke="currentColor" stroke-width="1.7"/>
          <path d="M4 21c3.5-4.2 7.4-7.2 13.2-11.3" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/>
        </svg>
      </div>
      <h3>Bahan Segar</h3>
      <p>Dipilih langsung dari bahan lokal terbaik setiap hari.</p>
    </div>

    <div class="highlight-box">
      <div class="highlight-icon">
        <svg viewBox="0 0 24 24" fill="none">
          <rect x="3" y="6" width="18" height="12" rx="2" stroke="currentColor" stroke-width="1.7"/>
          <path d="M3 10h18" stroke="currentColor" stroke-width="1.7"/>
          <circle cx="17" cy="14" r="1.5" fill="currentColor"/>
        </svg>
      </div>
      <h3>Harga Terjangkau</h3>
      <p>Nikmati bebek premium dengan harga ramah kantong.</p>
    </div>

  </div>
</section>

<section class="about-section" id="tentang">
  <div class="about-content">
    <h2>Tentang Kami</h2>
    <p>Bebek Goreng Bumbu Hitam Madura adalah tempat makan yang menyajikan bebek goreng dengan bumbu hitam khas Madura. Bebek dimasak dengan rempah-rempah seperti bawang dan cabai, membuat rasanya gurih dan pedas. Selain bebek goreng, ada juga sambal, lalapan, dan nasi putih. Ciri khas bumbu hitam Madura adalah rasanya yang pedas, gurih, dan sedikit manis. Sehingga makanan ini cocok untuk di makan bersama keluarga atau teman.</p>
  </div>
</section>

<section class="menu-section" id="menu">
  <div class="section-heading">
    <h2>Menu Kami</h2>
    <p>Pilihan menu yang tersedia hari ini.</p>
  </div>
  <?php if (empty($menu_produk)): ?>
    <div class="empty-section">Belum ada menu yang tersedia.</div>
  <?php else: ?>
    <div class="menu-grid">
      <?php foreach ($menu_produk as $produk): ?>
        <?php
          $gambar_menu = null;
          if (!empty($produk['image'])) {
              if (is_file(__DIR__ . '/uploads/products/' . $produk['image'])) {
                  $gambar_menu = 'uploads/products/' . $produk['image'];
              } elseif (is_file(__DIR__ . '/gam/' . $produk['image'])) {
                  $gambar_menu = 'gam/' . $produk['image'];
              }
          }
        ?>
        <a class="menu-card" href="detail.php?id=<?= (int) $produk['id'] ?>" aria-label="Lihat detail dan pesan <?= e($produk['name']) ?>">
          <?php if ($gambar_menu): ?>
            <img src="<?= e($gambar_menu) ?>" alt="<?= e($produk['name']) ?>">
          <?php else: ?>
            <div class="menu-image-placeholder">Foto menu belum tersedia</div>
          <?php endif; ?>
          <div class="menu-card-content">
            <h3><?= e($produk['name']) ?></h3>
            <p><?= e($produk['description'] ?: 'Menu khas BGBH.') ?></p>
            <div class="menu-price"><?= e(rupiah($produk['price'])) ?></div>
          </div>
        </a>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

<section class="testimonials-section" id="testimoni">
  <div class="section-heading">
    <h2>Testimoni Pelanggan</h2>
    <p>Ulasan pelanggan yang sudah disetujui.</p>
  </div>
  <?php if (empty($testimoni)): ?>
    <div class="empty-section">Belum ada testimoni yang ditampilkan.</div>
  <?php else: ?>
    <div class="testimonial-grid">
      <?php foreach ($testimoni as $ulasan): ?>
        <article class="testimonial-card">
          <div class="testimonial-stars" aria-label="Rating <?= (int) $ulasan['rating'] ?> dari 5">
            <?= str_repeat('★', (int) $ulasan['rating']) ?><?= str_repeat('☆', 5 - (int) $ulasan['rating']) ?>
          </div>
          <blockquote><?= nl2br(e($ulasan['message'])) ?></blockquote>
          <strong><?= e($ulasan['name']) ?></strong>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

<section class="maps-section" id="maps">
  <div class="maps-content">
    <h2>Lokasi Kami</h2>
    <p><?= e($store_address) ?></p>
    <a class="maps-link" href="https://maps.app.goo.gl/y3RX9ofA8d9cRcvX7" target="_blank" rel="noopener noreferrer">Buka di Google Maps</a>
  </div>
</section>

<section class="cta">
  <div class="cta-content">
    <h2>Kenal Lebih Dekat Dengan Bumbu Hitam Kebanggaan Kami</h2>
    <p>Di balik cita rasa yang menggugah selera, ada perjalanan panjang, tradisi keluarga, dan rahasia bumbu hitam yang terus dilestarikan. Yuk ketahui kisah lengkapnya Tentang Kami!</p>
    <a href="#tentang" class="btn-cta-primary">Lihat Tentang Kami</a>
  </div>
</section>

<footer>
  <div class="footer-container">

    <div class="footer-item">
      <h3>Bebek Goreng Madura</h3>
      <p><?= e($store_address) ?></p>
    </div>

    <div class="footer-item">
      <h3>Jam Buka</h3>
      <p>Senin - Minggu<br>7:00 - 23:59</p>
    </div>

    <div class="footer-item">
      <h3>Ikuti Kami</h3>
      <a href="https://www.instagram.com/bebekrumahan09" target="_blank" class="instagram-link">
        <img src="https://cdn-icons-png.flaticon.com/512/2111/2111463.png">
        <span>@bebekrumahan09</span>
      </a>
    </div>

  </div>

  <p class="footer-bottom">© 2025 Bebek Goreng Bumbu Hitam Madura.</p>
</footer>

<script>
window.addEventListener("load",()=>{
  setTimeout(()=>document.getElementById("loader").classList.add("hide"),900);
});

window.addEventListener("scroll",()=>{
  document.getElementById("navbar").classList.toggle("scrolled",scrollY>30);
});

const navToggle=document.getElementById("navToggle");
const primaryNav=document.getElementById("primary-nav");
navToggle.addEventListener("click",()=>{
  const isOpen=primaryNav.classList.toggle("open");
  navToggle.setAttribute("aria-expanded",String(isOpen));
  navToggle.setAttribute("aria-label",isOpen?"Tutup menu":"Buka menu");
});
primaryNav.querySelectorAll("a").forEach(link=>link.addEventListener("click",()=>{
  primaryNav.classList.remove("open");
  navToggle.setAttribute("aria-expanded","false");
  navToggle.setAttribute("aria-label","Buka menu");
}));

document.querySelectorAll("a").forEach(a=>{
  const h=a.getAttribute("href");
  if(!h||h.startsWith("#")||h.startsWith("http")||h.startsWith("mailto:")||h.startsWith("tel:")||a.target=="_blank")return;

  a.addEventListener("click",e=>{
    e.preventDefault();
    document.body.style.transition=".35s";
    document.body.style.opacity="0";
    document.body.style.transform="translateX(-45px)";
    setTimeout(()=>location.href=h,350);
  });
});
</script>

</body>
</html>