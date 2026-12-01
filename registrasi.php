<?php
require_once __DIR__ . '/config/koneksi.php';

// Customer yang sudah login tidak perlu mendaftar ulang; admin boleh membuat akun customer.
if (is_logged_in() && !is_admin()) {
    header('Location: ' . (is_admin() ? 'admin/dashboard.php' : 'dashboard.php'));
    exit;
}

$product_redirect = preg_match('/^detail\.php\?id=[1-9][0-9]*$/', $_GET['redirect'] ?? $_POST['redirect'] ?? '')
  ? ($_GET['redirect'] ?? $_POST['redirect'])
  : '';

$error = '';
$old = ['name' => '', 'email' => '', 'phone' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name     = trim($_POST['name'] ?? '');
    $email    = trim($_POST['email'] ?? '');
    $phone    = trim($_POST['phone'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirm  = $_POST['confirm'] ?? '';

    $old = ['name' => $name, 'email' => $email, 'phone' => $phone];

    // Validasi
    if ($name === '' || $email === '' || $phone === '' || $password === '' || $confirm === '') {
        $error = 'Semua field wajib diisi.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Format email tidak valid.';
    } elseif (!preg_match('/^[0-9+\-\s]{8,20}$/', $phone)) {
        $error = 'Nomor HP tidak valid.';
    } elseif (strlen($password) < 6) {
        $error = 'Password minimal 6 karakter.';
    } elseif ($password !== $confirm) {
        $error = 'Konfirmasi password tidak cocok.';
    } else {
        // Cek email sudah dipakai atau belum
        $cek = $pdo->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
        $cek->execute([$email]);

        if ($cek->fetch()) {
            $error = 'Email sudah terdaftar. Silakan login.';
        } else {
            // Hash password & simpan
            $hash = password_hash($password, PASSWORD_BCRYPT);

            $ins = $pdo->prepare("
                INSERT INTO users (name, email, password, phone, role)
                VALUES (?, ?, ?, ?, 'customer')
            ");
            $ins->execute([$name, $email, $hash, $phone]);
            $_SESSION['user_id'] = (int) $pdo->lastInsertId();
            $_SESSION['name'] = $name;
            $_SESSION['email'] = $email;
            $_SESSION['role'] = 'customer';

            header('Location: ' . ($product_redirect ?: 'dashboard.php'));
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Daftar - BGBH</title>

<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Playfair+Display:wght@600;700;800&display=swap" rel="stylesheet">

<style>
*{margin:0;padding:0;box-sizing:border-box}

body{
  font-family:"DM Sans",sans-serif;
  min-height:100vh;
  color:#fff;
  background:#100405;
  overflow:hidden;
}

.page{
  min-height:100vh;
  display:flex;
  align-items:center;
  justify-content:center;
  position:relative;
  padding:30px;
  overflow:hidden;
}

.page:before,
.page:after{
  content:"";
  position:absolute;
  border-radius:50%;
  filter:blur(10px);
  pointer-events:none;
}

.page:before{
  width:500px;
  height:500px;
  background:radial-gradient(circle,rgba(214,63,57,.18),transparent 68%);
  top:-250px;
  right:-150px;
}

.page:after{
  width:450px;
  height:450px;
  background:radial-gradient(circle,rgba(151,35,35,.16),transparent 68%);
  bottom:-250px;
  left:-150px;
}

.back{
  position:fixed;
  top:25px;
  left:28px;
  z-index:10;
  padding:10px 17px;
  border:1px solid rgba(255,255,255,.12);
  border-radius:50px;
  color:#eee;
  background:rgba(255,255,255,.04);
  backdrop-filter:blur(15px);
  text-decoration:none;
  font-size:12px;
  transition:.3s;
}

.back:hover{
  background:rgba(214,63,57,.12);
  border-color:rgba(214,63,57,.4);
  transform:translateX(-3px);
}

.card{
  width:min(850px,100%);
  display:grid;
  grid-template-columns:38% 62%;
  position:relative;
  z-index:2;
  overflow:hidden;
  border:1px solid rgba(255,255,255,.1);
  border-radius:28px;
  background:rgba(28,8,10,.86);
  backdrop-filter:blur(25px);
  box-shadow:
    0 30px 100px rgba(0,0,0,.7),
    0 0 50px rgba(205,54,48,.05);
  animation:show .8s ease;
}

@keyframes show{
  from{opacity:0;transform:translateY(30px) scale(.97)}
  to{opacity:1;transform:none}
}

.info{
  padding:45px 35px;
  display:flex;
  flex-direction:column;
  justify-content:space-between;
  background:
    linear-gradient(145deg,rgba(183,43,40,.18),rgba(40,8,10,.15));
  border-right:1px solid rgba(255,255,255,.07);
}

.brand{
  font:800 28px "Playfair Display",serif;
  letter-spacing:5px;
  color:#e1534c;
}

.info h1{
  margin-top:40px;
  font:700 42px "Playfair Display",serif;
  line-height:1.08;
}

.info h1 span{
  color:#df4d47;
}

.info p{
  margin-top:16px;
  color:#a99595;
  font-size:12px;
  line-height:1.8;
}

.line{
  width:45px;
  height:2px;
  margin-top:25px;
  background:#d94b45;
}

.info small{
  color:#6f5d5d;
  font-size:10px;
}

.form{
  padding:45px 48px;
}

.form-title{
  margin-bottom:27px;
}

.form-title h2{
  font:700 30px "Playfair Display",serif;
}

.form-title p{
  margin-top:6px;
  color:#917d7d;
  font-size:11px;
}

.fields{
  display:grid;
  grid-template-columns:1fr 1fr;
  gap:17px;
}

.field label{
  display:block;
  margin-bottom:7px;
  color:#d8c2c2;
  font-size:11px;
  font-weight:600;
}

.field input{
  width:100%;
  padding:13px 14px;
  border:1px solid rgba(255,255,255,.1);
  border-radius:10px;
  outline:none;
  color:#fff;
  background:rgba(255,255,255,.035);
  font:12px "DM Sans";
  transition:.3s;
}

.field input::placeholder{
  color:#6d5a5a;
}

.field input:focus{
  border-color:#d94b45;
  background:rgba(217,75,69,.05);
  box-shadow:0 0 0 3px rgba(217,75,69,.06);
}

.full{
  grid-column:1/-1;
}

.password{
  position:relative;
}

.password input{
  padding-right:42px;
}

.eye{
  position:absolute;
  right:13px;
  top:50%;
  transform:translateY(-50%);
  cursor:pointer;
  opacity:.5;
}

.eye:hover{opacity:1}

.eye svg{
  width:18px;
  height:18px;
  fill:none;
  stroke:#fff;
  stroke-width:1.7;
}

.btn{
  width:100%;
  margin-top:22px;
  padding:14px;
  border:0;
  border-radius:11px;
  color:#fff;
  background:linear-gradient(135deg,#e0524b,#9e2928);
  font:700 12px "DM Sans";
  cursor:pointer;
  transition:.3s;
  box-shadow:0 10px 25px rgba(177,44,40,.15);
}

.btn:hover{
  transform:translateY(-2px);
  box-shadow:0 13px 30px rgba(217,75,69,.3);
}

.btn:active{
  transform:scale(.98);
}

.login{
  margin-top:20px;
  text-align:center;
  color:#817070;
  font-size:11px;
}

.login a{
  color:#e15851;
  text-decoration:none;
  font-weight:600;
}

/* Alert error */
.alert{
  display:flex;
  align-items:center;
  gap:10px;
  padding:11px 14px;
  margin-bottom:16px;
  border-radius:10px;
  font-size:12px;
  line-height:1.5;
  animation:show .4s ease;
}
.alert-error{
  border:1px solid rgba(217,75,69,.4);
  background:rgba(217,75,69,.1);
  color:#ffb3b0;
}
.alert-error:before{content:"⚠";font-size:15px}

/* Notification (legacy - tidak dipakai lagi karena redirect) */
.notif{
  position:fixed;
  top:25px;
  right:25px;
  z-index:50;
  width:300px;
  padding:15px 17px;
  display:flex;
  align-items:center;
  gap:12px;
  border:1px solid rgba(81,203,132,.25);
  border-radius:13px;
  background:rgba(20,35,27,.95);
  backdrop-filter:blur(15px);
  box-shadow:0 15px 40px rgba(0,0,0,.4);
  transform:translateX(130%);
  transition:.5s ease;
}

.notif.show{transform:translateX(0)}

.check{
  width:30px;
  height:30px;
  display:grid;
  place-items:center;
  border-radius:50%;
  background:#2d9c5b;
  font-size:15px;
}

.notif strong{
  display:block;
  font-size:12px;
  color:#fff;
}

.notif span{
  display:block;
  margin-top:3px;
  color:#a5b8aa;
  font-size:10px;
}

@media(max-width:720px){
  body{overflow:auto}

  .page{padding:80px 16px 30px}

  .card{grid-template-columns:1fr;border-radius:22px}

  .info{
    padding:30px;
    border-right:0;
    border-bottom:1px solid rgba(255,255,255,.07);
  }

  .info h1{margin-top:20px;font-size:31px}

  .info p{margin-top:10px}

  .info small{display:none}

  .form{padding:30px 25px}

  .fields{grid-template-columns:1fr}

  .full{grid-column:auto}

  .back{top:18px;left:18px}

  .notif{
    top:18px;right:18px;left:18px;width:auto;
  }
}
</style>
</head>

<body>

<a href="index.php" class="back">← Kembali</a>

<div class="page">

  <div class="card">

    <div class="info">
      <div>
        <div class="brand">BGBH</div>

        <h1>
          Create your<br>
          <span>account.</span>
        </h1>

        <p>
          Bergabung bersama BGBH dan nikmati
          pengalaman kuliner yang lebih mudah,
          nyaman, dan menyenangkan.
        </p>

        <div class="line"></div>
      </div>

      <small></small>
    </div>

    <div class="form">

      <div class="form-title">
        <h2>Buat Akun</h2>
        <p>Lengkapi data berikut untuk membuat akun baru.</p>
      </div>

      <?php if ($error): ?>
        <div class="alert alert-error"><?= e($error) ?></div>
      <?php endif; ?>

      <form id="registerForm" method="post" action="registrasi.php">
        <?php if ($product_redirect): ?>
          <input type="hidden" name="redirect" value="<?= e($product_redirect) ?>">
        <?php endif; ?>

        <div class="fields">

          <div class="field">
            <label>Nama Lengkap</label>
            <input type="text" id="name" name="name"
                   placeholder="Nama lengkap"
                   value="<?= e($old['name']) ?>" required>
          </div>

          <div class="field">
            <label>Email</label>
            <input type="email" id="email" name="email"
                   placeholder="nama@email.com"
                   value="<?= e($old['email']) ?>" required>
          </div>

          <div class="field">
            <label>Nomor HP</label>
            <input type="tel" id="phone" name="phone"
                   placeholder="08xxxxxxxxxx"
                   value="<?= e($old['phone']) ?>" required>
          </div>

          <div class="field">
            <label>Password</label>

            <div class="password">
              <input type="password" id="password" name="password"
                     placeholder="Minimal 6 karakter" required>

              <span class="eye"
                    onclick="togglePassword('password')">

                <svg id="eye1" viewBox="0 0 24 24">
                  <path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12Z"/>
                  <circle cx="12" cy="12" r="3"/>
                </svg>

              </span>
            </div>
          </div>

          <div class="field full">
            <label>Konfirmasi Password</label>

            <div class="password">
              <input type="password" id="confirm" name="confirm"
                     placeholder="Ulangi password" required>

              <span class="eye"
                    onclick="togglePassword('confirm')">

                <svg id="eye2" viewBox="0 0 24 24">
                  <path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12Z"/>
                  <circle cx="12" cy="12" r="3"/>
                </svg>

              </span>
            </div>
          </div>

        </div>

        <button class="btn" type="submit">
          Daftar Sekarang
        </button>

      </form>

      <div class="login">
        Sudah punya akun?
        <a href="login.php">Masuk di sini</a>
      </div>

    </div>

  </div>

</div>

<script>
function togglePassword(id){
  const input=document.getElementById(id);
  input.type=input.type==="password"?"text":"password";
}

// Validasi client-side (cepat, sebelum kirim ke server)
document.getElementById("registerForm").addEventListener("submit",function(e){

  const password=document.getElementById("password").value;
  const confirm=document.getElementById("confirm").value;

  if(password.length<6){
    e.preventDefault();
    alert("Password minimal 6 karakter.");
    return;
  }

  if(password!==confirm){
    e.preventDefault();
    alert("Konfirmasi password tidak cocok.");
    return;
  }

});
</script>

</body>
</html>