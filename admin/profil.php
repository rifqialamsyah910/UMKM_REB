<?php
require_once __DIR__ . '/../config/koneksi.php';

if (!is_logged_in()) { header('Location: ../login.php'); exit; }
if (!is_admin()) { header('Location: ../dashboard.php'); exit; }

$user_id = (int) $_SESSION['user_id'];
$msg_success = '';
$msg_error   = '';

// =========================================================
// HANDLE POST
// =========================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // ---------- Update Profil ----------
    if ($action === 'update_profile') {
        $name  = trim($_POST['name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $phone = trim($_POST['phone'] ?? '');

        if ($name === '' || $email === '') {
            $msg_error = 'Nama dan email wajib diisi.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $msg_error = 'Format email tidak valid.';
        } else {
            $cek = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id <> ? LIMIT 1");
            $cek->execute([$email, $user_id]);
            if ($cek->fetch()) {
                $msg_error = 'Email sudah dipakai user lain.';
            } else {
                $pdo->prepare("UPDATE users SET name=?, email=?, phone=? WHERE id=?")
                    ->execute([$name, $email, $phone, $user_id]);
                $_SESSION['name'] = $name;
                $_SESSION['email'] = $email;
                $msg_success = 'Profil berhasil diperbarui.';
            }
        }
    }

    // ---------- Ganti Password ----------
    elseif ($action === 'change_password') {
        $old  = $_POST['old_password'] ?? '';
        $new  = $_POST['new_password'] ?? '';
        $conf = $_POST['confirm_password'] ?? '';
        $stmt = $pdo->prepare("SELECT password FROM users WHERE id = ?");
        $stmt->execute([$user_id]);
        $hash = $stmt->fetchColumn();

        if (!password_verify($old, $hash)) {
            $msg_error = 'Password lama salah.';
        } elseif (strlen($new) < 6) {
            $msg_error = 'Password baru minimal 6 karakter.';
        } elseif ($new !== $conf) {
            $msg_error = 'Konfirmasi password tidak cocok.';
        } else {
            $pdo->prepare("UPDATE users SET password = ? WHERE id = ?")
                ->execute([password_hash($new, PASSWORD_BCRYPT), $user_id]);
            $msg_success = 'Password berhasil diganti.';
        }
    }

    // ---------- Upload Foto Profil ----------
    elseif ($action === 'upload_avatar') {
        if (!empty($_FILES['avatar']['name'])) {
            $file = $_FILES['avatar'];
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            $allowed = ['jpg','jpeg','png','webp','gif'];

            if (!in_array($ext, $allowed)) {
                $msg_error = 'Format foto harus JPG, PNG, WEBP, atau GIF.';
            } elseif ($file['error'] !== UPLOAD_ERR_OK) {
                $msg_error = 'Upload gagal, coba lagi.';
            } else {
                $dir = __DIR__ . '/../uploads/avatars';
                if (!is_dir($dir)) @mkdir($dir, 0755, true);
                $new_name = 'a' . $user_id . '_' . time() . '.' . $ext;
                $target = $dir . '/' . $new_name;

                if (move_uploaded_file($file['tmp_name'], $target)) {
                    $stmt = $pdo->prepare("SELECT image FROM users WHERE id = ?");
                    $stmt->execute([$user_id]);
                    $old_img = $stmt->fetchColumn();
                    if ($old_img && file_exists($dir . '/' . $old_img)) @unlink($dir . '/' . $old_img);
                    $pdo->prepare("UPDATE users SET image = ? WHERE id = ?")->execute([$new_name, $user_id]);
                    $msg_success = 'Foto profil berhasil diperbarui.';
                } else {
                    $msg_error = 'Gagal menyimpan foto. Cek permission folder uploads/avatars/.';
                }
            }
        }
    }

    // ---------- Hapus Foto Profil ----------
    elseif ($action === 'delete_avatar') {
        $stmt = $pdo->prepare("SELECT image FROM users WHERE id = ?");
        $stmt->execute([$user_id]);
        $old_img = $stmt->fetchColumn();
        if ($old_img) {
            $path = __DIR__ . '/../uploads/avatars/' . $old_img;
            if (file_exists($path)) @unlink($path);
        }
        $pdo->prepare("UPDATE users SET image = NULL WHERE id = ?")->execute([$user_id]);
        $msg_success = 'Foto profil dihapus.';
    }
}

// Ambil data user
$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$user_id]);
$user = $stmt->fetch();
$user_avatar = $user['image'] ?? null;

// Extra head & script untuk layout
$extra_head = '<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.6.1/cropper.min.css">';
$extra_script = '<script src="https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.6.1/cropper.min.js"></script>';

$page_title   = 'Profil Saya';
$current_page = 'profil';

ob_start();
?>

<style>
.profile-layout{display:grid;grid-template-columns:340px 1fr;gap:22px;align-items:start}

.avatar-box{text-align:center;padding:30px 26px}
.avatar-large{width:150px;height:150px;border-radius:50%;background:linear-gradient(135deg,#d8ded9,#bcc7bd);display:flex;align-items:center;justify-content:center;color:var(--green);font-size:60px;font-weight:700;margin:0 auto 18px;overflow:hidden;border:4px solid #fff;box-shadow:0 10px 30px rgba(0,0,0,.1)}
.avatar-large img{width:100%;height:100%;object-fit:cover;display:block}

.avatar-actions{display:flex;flex-direction:column;gap:9px;max-width:230px;margin:0 auto}
.avatar-actions label,
.avatar-actions button{width:100%;padding:11px;border-radius:10px;font-size:13px;font-weight:600;cursor:pointer;border:none;transition:.25s;display:flex;align-items:center;justify-content:center;gap:8px;font-family:inherit}
.avatar-actions label{background:var(--green);color:#fff}
.avatar-actions label:hover{background:var(--green-dark)}
.avatar-actions button{background:#fff;color:var(--red);border:1px solid #f4c7c1}
.avatar-actions button:hover{background:#fdeeec}
.avatar-actions input[type="file"]{display:none}

.info-list{margin-top:22px;padding-top:22px;border-top:1px dashed var(--border)}
.info-item{display:flex;justify-content:space-between;align-items:center;padding:10px 0;font-size:13px;border-bottom:1px solid #f4f6f3}
.info-item:last-child{border-bottom:none}
.info-item span:first-child{color:var(--muted)}
.info-item span:last-child{font-weight:600;color:var(--text)}
.badge-role{display:inline-block;padding:4px 10px;background:var(--green-light);color:var(--green);border-radius:20px;font-size:11px;font-weight:700}

.form-card{padding:26px}
.form-card h3{font-family:var(--serif);font-size:19px;color:var(--green);margin-bottom:5px}
.form-card .card-sub{font-size:13px;color:var(--muted);margin-bottom:20px}
.form-field{margin-bottom:14px}
.form-field label{display:block;font-size:12.5px;font-weight:600;margin-bottom:7px}
.form-field input{width:100%;padding:12px 14px;border:1px solid var(--border);border-radius:10px;outline:none;font-size:13.5px;background:#fdfdfc;transition:.2s;font-family:inherit}
.form-field input:focus{border-color:var(--green);background:#fff;box-shadow:0 0 0 3px rgba(33,75,59,.08)}

.btn-green{display:inline-flex;align-items:center;gap:8px;padding:12px 22px;background:var(--green);color:#fff;border:none;border-radius:10px;font-size:13.5px;font-weight:600;cursor:pointer;font-family:inherit;transition:.2s}
.btn-green:hover{background:var(--green-dark);transform:translateY(-1px)}

.modal-overlay{position:fixed;inset:0;background:rgba(15,25,20,.6);backdrop-filter:blur(4px);z-index:2000;display:none;align-items:center;justify-content:center;padding:20px}
.modal-overlay.open{display:flex}
.modal{background:#fff;border-radius:18px;width:min(520px,100%);max-height:90vh;overflow-y:auto;padding:28px;box-shadow:0 30px 80px rgba(0,0,0,.35);position:relative}
.modal h3{font-family:var(--serif);color:var(--green);font-size:22px;margin-bottom:6px}
.modal .modal-sub{color:var(--muted);font-size:13px;margin-bottom:22px}
.modal-close{position:absolute;top:14px;right:14px;width:34px;height:34px;border-radius:50%;border:none;background:#f4f6f3;cursor:pointer;display:grid;place-items:center;color:#666;transition:.2s}
.modal-close:hover{background:#e8ece6;color:var(--text)}
.modal-close svg{width:18px;height:18px}
.crop-tools{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px;justify-content:center}
.crop-btn{display:inline-flex;align-items:center;gap:6px;padding:9px 14px;background:#fff;border:1px solid var(--border);border-radius:8px;font-size:12.5px;font-weight:600;color:var(--green);cursor:pointer;transition:.2s;font-family:inherit}
.crop-btn:hover{background:var(--green-light);border-color:var(--green)}
.modal-actions{display:flex;gap:10px}
.modal-actions button{flex:1;padding:12px;border-radius:10px;font-size:13.5px;font-weight:600;cursor:pointer;border:none;font-family:inherit;display:flex;align-items:center;justify-content:center;gap:8px;transition:.2s}
.btn-cancel{background:#fff;color:#666;border:1px solid var(--border)!important}
.btn-cancel:hover{background:#f4f6f3}
.btn-save{background:var(--green);color:#fff}
.btn-save:hover{background:var(--green-dark)}

@media(max-width:820px){
  .profile-layout{grid-template-columns:1fr}
  .avatar-large{width:120px;height:120px;font-size:48px}
}
</style>

<div class="page-header">
    <h2>Profil Administrator</h2>
    <p>Kelola foto profil dan informasi akun administrator Anda.</p>
</div>

<?php if ($msg_success || $msg_error): ?>
    <div style="margin-bottom:18px">
        <?php if ($msg_success): ?>
            <div class="alert-auto" style="display:flex;align-items:center;gap:12px;padding:14px 18px;border-radius:12px;background:#e8f3ec;border:1px solid rgba(33,75,59,.25);color:#1a4a35;font-size:13.5px">
                <svg class="svg-icon" viewBox="0 0 24 24" style="stroke:#1a4a35">
                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                    <polyline points="22 4 12 14.01 9 11.01"></polyline>
                </svg>
                <?= e($msg_success) ?>
            </div>
        <?php endif; ?>
        <?php if ($msg_error): ?>
            <div class="alert-auto" style="display:flex;align-items:center;gap:12px;padding:14px 18px;border-radius:12px;background:#fdeeec;border:1px solid rgba(227,77,61,.3);color:#8a2920;font-size:13.5px">
                <svg class="svg-icon" viewBox="0 0 24 24" style="stroke:#8a2920">
                    <circle cx="12" cy="12" r="10"></circle>
                    <line x1="12" y1="8" x2="12" y2="12"></line>
                    <line x1="12" y1="16" x2="12.01" y2="16"></line>
                </svg>
                <?= e($msg_error) ?>
            </div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<div class="profile-layout">

    <!-- ====== KARTU FOTO ====== -->
    <div class="card avatar-box">
        <div class="avatar-large" id="avatarPreview">
            <?php if ($user_avatar && file_exists(__DIR__ . '/../uploads/avatars/' . $user_avatar)): ?>
                <img id="avatarImg" src="../uploads/avatars/<?= e($user_avatar) ?>?v=<?= time() ?>" alt="Foto Profil">
            <?php else: ?>
                <span id="avatarInitial"><?= e(strtoupper(substr($user['name'], 0, 1))) ?></span>
            <?php endif; ?>
        </div>

        <div class="avatar-actions">
            <label for="avatarInput">
                <svg class="svg-icon svg-icon-sm" viewBox="0 0 24 24">
                    <path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"></path>
                    <circle cx="12" cy="13" r="4"></circle>
                </svg>
                Unggah &amp; Edit Foto
            </label>
            <input type="file" id="avatarInput" accept="image/*">

            <?php if ($user_avatar): ?>
                <form method="post" onsubmit="return confirm('Hapus foto profil?')" style="width:100%;margin:0">
                    <input type="hidden" name="action" value="delete_avatar">
                    <button type="submit">
                        <svg class="svg-icon svg-icon-sm" viewBox="0 0 24 24">
                            <polyline points="3 6 5 6 21 6"></polyline>
                            <path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path>
                        </svg>
                        Hapus Foto
                    </button>
                </form>
            <?php endif; ?>
        </div>

        <div class="info-list">
            <div class="info-item">
                <span>Status</span>
                <span class="badge-role">Administrator</span>
            </div>
            <div class="info-item">
                <span>Bergabung</span>
                <span><?= date('d M Y', strtotime($user['created_at'])) ?></span>
            </div>
        </div>
    </div>

    <!-- ====== KARTU FORM ====== -->
    <div>

        <!-- Form Data Pribadi -->
        <div class="card form-card" style="margin-bottom:22px">
            <h3>Data Pribadi</h3>
            <p class="card-sub">Perbarui nama, email, dan nomor HP Anda.</p>

            <form method="post">
                <input type="hidden" name="action" value="update_profile">

                <div class="form-field">
                    <label>Nama Lengkap</label>
                    <input type="text" name="name" value="<?= e($user['name']) ?>" required>
                </div>

                <div class="form-field">
                    <label>Email</label>
                    <input type="email" name="email" value="<?= e($user['email']) ?>" required>
                </div>

                <div class="form-field">
                    <label>Nomor HP</label>
                    <input type="tel" name="phone" value="<?= e($user['phone'] ?? '') ?>" placeholder="08xxxxxxxxxx">
                </div>

                <button type="submit" class="btn-green">
                    <svg class="svg-icon svg-icon-sm" viewBox="0 0 24 24">
                        <path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"></path>
                        <polyline points="17 21 17 13 7 13 7 21"></polyline>
                        <polyline points="7 3 7 8 15 8"></polyline>
                    </svg>
                    Simpan Perubahan
                </button>
            </form>
        </div>

        <!-- Form Ganti Password -->
        <div class="card form-card">
            <h3>Ganti Password</h3>
            <p class="card-sub">Gunakan kombinasi yang kuat dan mudah diingat.</p>

            <form method="post">
                <input type="hidden" name="action" value="change_password">

                <div class="form-field">
                    <label>Password Lama</label>
                    <input type="password" name="old_password" required>
                </div>

                <div class="form-field">
                    <label>Password Baru</label>
                    <input type="password" name="new_password" required minlength="6">
                </div>

                <div class="form-field">
                    <label>Konfirmasi Password Baru</label>
                    <input type="password" name="confirm_password" required minlength="6">
                </div>

                <button type="submit" class="btn-green">
                    <svg class="svg-icon svg-icon-sm" viewBox="0 0 24 24">
                        <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                        <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                    </svg>
                    Ganti Password
                </button>
            </form>
        </div>

    </div>

</div>


<!-- ====== MODAL CROP FOTO ====== -->
<div class="modal-overlay" id="cropModal">
    <div class="modal">
        <button class="modal-close" onclick="closeCropModal()">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <line x1="18" y1="6" x2="6" y2="18"></line>
                <line x1="6" y1="6" x2="18" y2="18"></line>
            </svg>
        </button>
        <h3>Edit Foto Profil</h3>
        <p class="modal-sub">Atur posisi, zoom, atau rotasi foto sebelum disimpan.</p>

        <div style="background:#f0f3ef;border-radius:12px;overflow:hidden;margin-bottom:18px;max-height:380px">
            <img id="cropImage" style="max-width:100%;display:block" alt="Crop">
        </div>

        <div class="crop-tools">
            <button type="button" class="crop-btn" onclick="rotateCrop(-90)">
                <svg class="svg-icon svg-icon-sm" viewBox="0 0 24 24">
                    <polyline points="1 4 1 10 7 10"></polyline>
                    <path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"></path>
                </svg>
                Rotasi Kiri
            </button>
            <button type="button" class="crop-btn" onclick="rotateCrop(90)">
                <svg class="svg-icon svg-icon-sm" viewBox="0 0 24 24">
                    <polyline points="23 4 23 10 17 10"></polyline>
                    <path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"></path>
                </svg>
                Rotasi Kanan
            </button>
            <button type="button" class="crop-btn" onclick="flipCrop('h')">
                <svg class="svg-icon svg-icon-sm" viewBox="0 0 24 24">
                    <polyline points="12 3 12 21"></polyline>
                    <polyline points="8 8 4 12 8 16"></polyline>
                    <polyline points="16 8 20 12 16 16"></polyline>
                </svg>
                Flip H
            </button>
            <button type="button" class="crop-btn" onclick="flipCrop('v')">
                <svg class="svg-icon svg-icon-sm" viewBox="0 0 24 24">
                    <polyline points="3 12 21 12"></polyline>
                    <polyline points="8 8 12 4 16 8"></polyline>
                    <polyline points="8 16 12 20 16 16"></polyline>
                </svg>
                Flip V
            </button>
            <button type="button" class="crop-btn" onclick="resetCrop()">
                <svg class="svg-icon svg-icon-sm" viewBox="0 0 24 24">
                    <path d="M3 12a9 9 0 1 0 3-6.7L3 8"></path>
                    <polyline points="3 3 3 8 8 8"></polyline>
                </svg>
                Reset
            </button>
        </div>

        <div class="modal-actions">
            <button type="button" class="btn-cancel" onclick="closeCropModal()">Batal</button>
            <button type="button" class="btn-save" onclick="saveCrop()">
                <svg class="svg-icon svg-icon-sm" viewBox="0 0 24 24">
                    <polyline points="20 6 9 17 4 12"></polyline>
                </svg>
                Simpan Foto
            </button>
        </div>
    </div>
</div>

<form method="post" id="uploadForm" enctype="multipart/form-data" style="display:none">
    <input type="hidden" name="action" value="upload_avatar">
    <input type="file" name="avatar" id="avatarFileHidden">
</form>

<?php
$page_content = ob_get_clean();

// JavaScript Cropper
$extra_script .= <<<'HTML'
<script>
let cropper = null;
const avatarInput = document.getElementById("avatarInput");
const cropModal = document.getElementById("cropModal");
const cropImage = document.getElementById("cropImage");

if (avatarInput) {
    avatarInput.addEventListener("change", function(e) {
        const file = e.target.files[0];
        if (!file) return;

        if (!file.type.startsWith("image/")) {
            alert("File harus berupa gambar.");
            return;
        }

        // GIF: skip cropper, upload langsung
        if (file.type === "image/gif") {
            if (!confirm("File GIF akan diunggah langsung tanpa crop. GIF akan tetap bergerak. Lanjutkan?")) {
                avatarInput.value = "";
                return;
            }

            const preview = document.getElementById("avatarPreview");
            const blobUrl = URL.createObjectURL(file);
            preview.innerHTML = '<img src="' + blobUrl + '" alt="Preview">';

            const hiddenInput = document.getElementById("avatarFileHidden");
            const dataTransfer = new DataTransfer();
            dataTransfer.items.add(file);
            hiddenInput.files = dataTransfer.files;

            document.getElementById("uploadForm").submit();
            return;
        }

        const reader = new FileReader();
        reader.onload = function(ev) {
            cropImage.src = ev.target.result;
            cropModal.classList.add("open");

            setTimeout(function() {
                if (cropper) cropper.destroy();
                cropper = new Cropper(cropImage, {
                    aspectRatio: 1,
                    viewMode: 1,
                    autoCropArea: 0.9,
                    movable: true,
                    zoomable: true,
                    rotatable: true,
                    scalable: true,
                    background: false
                });
            }, 200);
        };
        reader.readAsDataURL(file);
    });
}

function rotateCrop(deg) { if (cropper) cropper.rotate(deg); }
function flipCrop(dir) {
    if (!cropper) return;
    const data = cropper.getData();
    if (dir === 'h') cropper.scaleX(-data.scaleX || -1);
    if (dir === 'v') cropper.scaleY(-data.scaleY || -1);
}
function resetCrop() { if (cropper) cropper.reset(); }

function closeCropModal() {
    cropModal.classList.remove("open");
    if (cropper) { cropper.destroy(); cropper = null; }
    if (avatarInput) avatarInput.value = "";
}

function saveCrop() {
    if (!cropper) return;

    const canvas = cropper.getCroppedCanvas({
        width: 500,
        height: 500,
        imageSmoothingQuality: 'high'
    });

    canvas.toBlob(function(blob) {
        const file = new File([blob], "avatar.jpg", { type: "image/jpeg", quality: 0.9 });
        const hiddenInput = document.getElementById("avatarFileHidden");
        const dataTransfer = new DataTransfer();
        dataTransfer.items.add(file);
        hiddenInput.files = dataTransfer.files;

        const preview = document.getElementById("avatarPreview");
        preview.innerHTML = '<img src="' + URL.createObjectURL(blob) + '" alt="Preview">';

        closeCropModal();
        document.getElementById("uploadForm").submit();
    }, "image/jpeg", 0.9);
}
</script>
HTML;

require_once __DIR__ . '/_layout.php';
?>