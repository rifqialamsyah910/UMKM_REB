<?php
require_once __DIR__ . '/config/koneksi.php';

// Auto-redirect DIHAPUS — klik Login selalu tampilkan form
$error = '';
$email_input = '';
$product_redirect = preg_match('/^detail\.php\?id=[1-9][0-9]*$/', $_GET['redirect'] ?? '') ? $_GET['redirect'] : '';

$flash_success = $_SESSION['flash_success'] ?? '';
unset($_SESSION['flash_success']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email_input = trim($_POST['email'] ?? '');
    $password    = $_POST['password'] ?? '';

    if ($email_input === '' || $password === '') {
        $error = 'Email dan password wajib diisi.';
    } else {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ? AND is_active = 1 LIMIT 1");
        $stmt->execute([$email_input]);
        $user = $stmt->fetch();

        if ($user && password_verify($password, $user['password'])) {
            $_SESSION['user_id'] = $user['id'];
            $_SESSION['name']    = $user['name'];
            $_SESSION['email']   = $user['email'];
            $_SESSION['role']    = $user['role'];

            if ($user['role'] === 'admin') {
                header('Location: admin/dashboard.php');
            } elseif (preg_match('/^detail\.php\?id=[1-9][0-9]*$/', $_POST['redirect'] ?? '')) {
              header('Location: ' . $_POST['redirect']);
            } else {
                header('Location: dashboard.php');
            }
            exit;
        } else {
            $error = 'Email atau password salah.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Login - BGBH</title>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Playfair+Display:wght@600;700;800&display=swap" rel="stylesheet">

<style>
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:"DM Sans",sans-serif;min-height:100vh;overflow:hidden;color:#f8eee2;background:#180607}
.bg-video{position:fixed;inset:0;width:100%;height:100%;object-fit:cover;z-index:-4}
body:before{content:"";position:fixed;inset:0;z-index:-3;background:linear-gradient(90deg,rgba(24,6,7,.78),rgba(24,6,7,.52),rgba(24,6,7,.78))}
body:after{content:"";position:fixed;inset:0;z-index:-2;background:radial-gradient(circle,transparent 0%,rgba(0,0,0,.25) 60%,rgba(0,0,0,.65) 100%)}

.back-btn{position:fixed;top:28px;left:32px;z-index:20;display:flex;align-items:center;gap:10px;padding:10px 17px;border:1px solid rgba(255,255,255,.14);border-radius:50px;color:#f8eee2;background:rgba(20,6,7,.48);backdrop-filter:blur(12px);text-decoration:none;font-size:13px;font-weight:600;transition:.35s}
.back-btn:hover{border-color:rgba(217,75,69,.55);background:rgba(217,75,69,.12);transform:translateX(-3px)}
.back-icon{font-size:18px;transition:.35s}.back-btn:hover .back-icon{transform:translateX(-4px)}

#loader{position:fixed;inset:0;z-index:9999;display:flex;justify-content:center;align-items:center;background:#180607;transition:.7s}
#loader.hide{opacity:0;visibility:hidden}
.loader-box{position:relative;width:130px;height:130px;display:flex;align-items:center;justify-content:center}
.loader-circle{position:absolute;width:115px;height:115px;border:2px solid rgba(217,75,69,.15);border-top-color:#d94b45;border-right-color:#d94b45;border-radius:50%;animation:spin 1.1s linear infinite;box-shadow:0 0 25px rgba(217,75,69,.08)}
.loader-circle:before{content:"";position:absolute;inset:7px;border:1px solid rgba(217,75,69,.12);border-bottom-color:#d94b45;border-radius:50%;animation:spin2 1.8s linear infinite}
.loader-logo{position:relative;z-index:2;font:800 27px "Playfair Display",serif;letter-spacing:4px;color:#d94b45;text-shadow:0 0 20px rgba(217,75,69,.25);animation:pulse 1.5s ease-in-out infinite}
.loader-text{position:absolute;top:142px;width:100%;text-align:center;color:#9e8989;font-size:9px;letter-spacing:4px;animation:fade 1.5s infinite}
@keyframes spin{to{transform:rotate(360deg)}}@keyframes spin2{to{transform:rotate(-360deg)}}@keyframes pulse{50%{transform:scale(1.05);opacity:1}}@keyframes fade{50%{opacity:1}0%,100%{opacity:.35}}

.login-wrap{min-height:100vh;display:flex;align-items:center;justify-content:center;padding:40px 30px}
.login-card{width:min(800px,100%);display:grid;grid-template-columns:40% 60%;overflow:hidden;border:1px solid rgba(255,255,255,.12);border-radius:23px;background:rgba(24,7,8,.70);backdrop-filter:blur(22px);box-shadow:0 25px 70px rgba(0,0,0,.65);animation:show .8s ease}
@keyframes show{from{opacity:0;transform:translateY(25px) scale(.97)}to{opacity:1;transform:none}}

.brand{position:relative;min-height:460px;overflow:hidden;background:#180607}
.brand:after{content:"";position:absolute;inset:0;background:linear-gradient(180deg,rgba(24,6,7,.03),rgba(24,6,7,.15),rgba(24,6,7,.68))}
.brand img{width:100%;height:100%;object-fit:cover;display:block;transition:1.2s}
.login-card:hover .brand img{transform:scale(1.04)}
.brand-content{position:absolute;left:27px;right:27px;bottom:27px;z-index:2}
.brand-small{margin-bottom:6px;font-size:9px;font-weight:600;letter-spacing:4px;color:#e05a54}
.brand-title{font:27px/1.1 "Playfair Display",serif;color:#fff}
.brand-description{margin-top:9px;max-width:250px;font-size:11px;line-height:1.65;color:#ddcaca}

.form{padding:45px 48px;background:linear-gradient(135deg,rgba(45,12,14,.56),rgba(20,6,7,.45))}
.form h2{font:700 39px "Playfair Display",serif;color:#fff4f4}
.form-sub{margin:8px 0 29px;color:#bda9a9;font-size:12px;line-height:1.6}
.field{margin-bottom:17px}
.field label{display:block;margin-bottom:7px;color:#dfc8c8;font-size:11px;font-weight:600}
.pass{position:relative}
.field input{width:100%;padding:13px 44px 13px 15px;border:1px solid rgba(217,75,69,.24);border-radius:10px;outline:none;color:#fff;background:rgba(255,255,255,.045);font:12px "DM Sans";transition:.3s}
.field input::placeholder{color:#806d6d}
.field input:focus{border-color:#d94b45;background:rgba(217,75,69,.055);box-shadow:0 0 0 3px rgba(217,75,69,.08),0 0 18px rgba(217,75,69,.12)}

.eye{position:absolute;right:13px;top:50%;width:20px;height:20px;transform:translateY(-50%);cursor:pointer;opacity:.55;transition:.3s}
.eye:hover{opacity:1}
.eye img{width:100%;height:100%;display:block}

.form-row{display:flex;justify-content:space-between;align-items:center;margin:4px 0 22px;font-size:10px;color:#a99595}
.remember{display:flex;align-items:center;gap:7px;cursor:pointer}.remember input{width:13px;height:13px;accent-color:#d94b45}
.form-row a,.form-foot a{color:#e05a54;text-decoration:none;transition:.3s}.form-row a:hover,.form-foot a:hover{color:#ff817a}

.btn{position:relative;width:100%;padding:13px;border:0;border-radius:10px;background:linear-gradient(135deg,#d94b45,#a92f2f);color:#fff;font:700 12px "DM Sans";cursor:pointer;transition:.35s;overflow:hidden}
.btn:hover{transform:translateY(-2px);box-shadow:0 10px 25px rgba(217,75,69,.28)}
.form-foot{margin-top:22px;text-align:center;color:#9e8989;font-size:11px}.form-foot a{font-weight:600}

.alert{display:flex;align-items:center;gap:10px;padding:11px 14px;margin-bottom:16px;border-radius:10px;font-size:12px;line-height:1.5;animation:show .4s ease}
.alert-error{border:1px solid rgba(217,75,69,.4);background:rgba(217,75,69,.1);color:#ffb3b0}
.alert-error:before{content:"⚠";font-size:15px}

@media(max-width:750px){
body{overflow:auto}.back-btn{top:18px;left:18px;padding:9px 14px}
.login-wrap{padding:80px 18px 30px}.login-card{width:100%;grid-template-columns:1fr}
.brand{min-height:280px}.brand-content{left:23px;right:23px;bottom:23px}
.brand-title{font-size:25px}.form{padding:35px 24px}.form h2{font-size:34px}
}
@media(max-width:420px){
.brand{min-height:250px}.form{padding:30px 20px}.form h2{font-size:31px}
}

.login-notif{position:fixed;top:25px;right:25px;z-index:100;display:flex;align-items:center;gap:12px;padding:14px 18px;min-width:290px;border:1px solid rgba(81,203,132,.3);border-radius:13px;background:rgba(20,35,27,.96);backdrop-filter:blur(15px);box-shadow:0 15px 40px rgba(0,0,0,.4);transform:translateX(130%);transition:.5s ease}
.login-notif.show{transform:translateX(0)}
.login-notif>span{width:30px;height:30px;display:grid;place-items:center;border-radius:50%;background:#2d9c5b;color:#fff}
.login-notif b{display:block;color:#fff;font-size:12px}
.login-notif small{display:block;margin-top:3px;color:#a5b8aa;font-size:10px}
</style>
</head>

<body>

<div id="loader">
  <div class="loader-box">
    <div class="loader-circle"></div>
    <div class="loader-logo">BGBH</div>
    <div class="loader-text">MEMUAT...</div>
  </div>
</div>

<video class="bg-video" autoplay muted loop playsinline>
  <source src="ve.mp4" type="video/mp4">
</video>

<a href="index.php" class="back-btn">
  <span class="back-icon">←</span>
  <span>Kembali</span>
</a>

<main class="login-wrap">
  <div class="login-card">

    <section class="brand">
      <img src="gam/bk.jpeg" alt="BGBH">

      <div class="brand-content">
        <div class="brand-small">BGBH</div>
        <div class="brand-title">Selamat Datang</div>
        <p class="brand-description">
          Nikmati pengalaman kuliner yang hangat, sederhana, dan penuh rasa.
        </p>
      </div>
    </section>

    <section class="form">
      <h2>Masuk</h2>
      <p class="form-sub">Lanjutkan perjalanan rasa bersama kami.</p>

      <?php if ($product_redirect && is_admin()): ?>
        <div class="alert" style="margin:0 0 16px;padding:12px 14px;border-radius:10px;background:#fff5dd;color:#75521a;font-size:12.5px;line-height:1.5">
          Anda sedang masuk sebagai admin. Gunakan akun customer untuk melanjutkan pemesanan; setelah login Anda akan kembali ke produk ini.
        </div>
      <?php endif; ?>

      <?php if ($error): ?>
        <div class="alert alert-error"><?= e($error) ?></div>
      <?php endif; ?>

      <form action="login.php" method="post">
        <?php if ($product_redirect): ?>
          <input type="hidden" name="redirect" value="<?= e($product_redirect) ?>">
        <?php endif; ?>

        <div class="field">
          <label for="email">Email</label>
          <input type="email" id="email" name="email" placeholder="Masukkan email"
                 value="<?= e($email_input) ?>" required autofocus>
        </div>

        <div class="field">
          <label for="password">Password</label>

          <div class="pass">
            <input type="password" id="password" name="password" placeholder="Masukkan password" required>

            <span class="eye" onclick="togglePassword()">
              <img id="eyeIcon" alt="Lihat password"
              src="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23bda9a9' stroke-width='1.8'%3E%3Cpath d='M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12Z'/%3E%3Ccircle cx='12' cy='12' r='3'/%3E%3C/svg%3E">
            </span>
          </div>
        </div>

        <div class="form-row">
          <label class="remember">
            <input type="checkbox" name="remember">
            <span>Ingat saya</span>
          </label>

          <a href="#">Lupa password?</a>
        </div>

        <button class="btn" type="submit">Masuk</button>

      </form>

      <p class="form-foot">
        Belum punya akun?
        <a href="registrasi.php<?= $product_redirect ? '?redirect=' . rawurlencode($product_redirect) : '' ?>">Daftar sekarang</a>
      </p>
    </section>

  </div>
</main>

<script>
window.addEventListener("load",()=>{
  setTimeout(()=>document.getElementById("loader").classList.add("hide"),1100);
});

function togglePassword(){
  const p=document.getElementById("password");
  const i=document.getElementById("eyeIcon");

  p.type=p.type==="password"?"text":"password";

  i.src=p.type==="text"
    ?"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23d94b45' stroke-width='1.8'%3E%3Cpath d='M3 3l18 18'/%3E%3Cpath d='M10.6 10.6a2 2 0 0 0 2.8 2.8'/%3E%3Cpath d='M9.9 5.2A10.7 10.7 0 0 1 12 5c6.5 0 10 7 10 7a18.2 18.2 0 0 1-3.1 3.9M6.2 6.2C3.4 8 2 12 2 12s3.5 7 10 7a10.6 10.6 0 0 0 3.1-.5'/%3E%3C/svg%3E"
    :"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23bda9a9' stroke-width='1.8'%3E%3Cpath d='M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12Z'/%3E%3Ccircle cx='12' cy='12' r='3'/%3E%3C/svg%3E";
}
</script>

<?php if ($flash_success): ?>
<div id="loginNotif" class="login-notif show">
  <span>✓</span>
  <div>
    <b>Pendaftaran Berhasil</b>
    <small><?= e($flash_success) ?></small>
  </div>
</div>
<script>
setTimeout(()=>{
  document.getElementById("loginNotif").classList.remove("show");
},5000);
</script>
<?php endif; ?>

</body>
</html>