<?php
require_once __DIR__ . '/../config/koneksi.php';

if (!is_logged_in()) { header('Location: ../login.php'); exit; }
if (!is_admin()) { header('Location: ../dashboard.php'); exit; }

$admin_name   = $_SESSION['name'];
$current_page = $current_page ?? 'dashboard';
$page_title   = $page_title ?? 'Dashboard Admin';
$page_content = $page_content ?? '';
$extra_head   = $extra_head ?? '';
$extra_script = $extra_script ?? '';

// Ambil foto profil admin
$admin_data = $pdo->prepare("SELECT image FROM users WHERE id = ?");
$admin_data->execute([$_SESSION['user_id']]);
$admin_avatar = $admin_data->fetchColumn() ?: null;

// Notifikasi
$notif_unread = (int) $pdo->query("SELECT COUNT(*) FROM notifications WHERE is_read = 0")->fetchColumn();
$notif_recent = $pdo->query("
    SELECT id, type, message, is_read, created_at
    FROM notifications
    ORDER BY created_at DESC LIMIT 5
")->fetchAll();
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= e($page_title) ?> - Admin BGBH</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Playfair+Display:wght@500;600;700&display=swap" rel="stylesheet">
<style>
:root{
  --green:#214b3b;--green-dark:#173a2d;--green-light:#eaf1ec;
  --cream:#f4f6f3;--white:#fff;--text:#1f2620;--muted:#7a8479;
  --border:#e5eae4;--red:#e34d3d;--gold:#d7a53d;
  --sidebar-w:260px;
  --serif:"Playfair Display",Georgia,serif;--sans:"DM Sans",Arial,sans-serif;
}
*{margin:0;padding:0;box-sizing:border-box}
html,body{height:100%}
body{font-family:var(--sans);background:var(--cream);color:var(--text);line-height:1.5;overflow-x:hidden}
button,input,select,textarea{font-family:inherit}
a{text-decoration:none;color:inherit}
.svg-icon{width:18px;height:18px;flex-shrink:0;stroke:currentColor;fill:none;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round;display:inline-block;vertical-align:middle}
.svg-icon-sm{width:15px;height:15px}

.sidebar{position:fixed;top:0;left:0;width:var(--sidebar-w);height:100vh;background:var(--green-dark);color:#dfe8e1;z-index:100;display:flex;flex-direction:column;transition:transform .3s ease;overflow-y:auto}
.sidebar::-webkit-scrollbar{width:6px}
.sidebar::-webkit-scrollbar-thumb{background:#2d5a47;border-radius:3px}
.sb-brand{padding:24px 22px;border-bottom:1px solid rgba(255,255,255,.08)}
.sb-brand h1{font-family:var(--serif);font-size:20px;color:#fff;letter-spacing:-.3px}
.sb-brand span{display:block;font-size:11px;color:#9fb3a5;margin-top:3px;letter-spacing:1.5px;text-transform:uppercase}
.sb-menu{padding:16px 12px;flex:1}
.sb-menu-label{padding:14px 12px 8px;font-size:10.5px;color:#6e8779;text-transform:uppercase;letter-spacing:1.3px;font-weight:700}
.sb-item{display:flex;align-items:center;gap:12px;padding:11px 13px;border-radius:9px;font-size:13.5px;font-weight:500;color:#c5d2c9;margin-bottom:2px;transition:.2s;position:relative}
.sb-item:hover{background:rgba(255,255,255,.06);color:#fff}
.sb-item.active{background:var(--green);color:#fff;box-shadow:0 4px 12px rgba(0,0,0,.15)}
.sb-item.active::before{content:"";position:absolute;left:-12px;top:50%;transform:translateY(-50%);width:4px;height:22px;background:#d7a53d;border-radius:0 4px 4px 0}
.sb-item .svg-icon{width:19px;height:19px;color:#8fa79a}
.sb-item.active .svg-icon,.sb-item:hover .svg-icon{color:#fff}
.sb-badge{margin-left:auto;padding:2px 8px;background:var(--red);color:#fff;font-size:10.5px;font-weight:700;border-radius:10px}
.sb-item.active .sb-badge{background:#fff;color:var(--green)}
.sb-footer{padding:16px 12px;border-top:1px solid rgba(255,255,255,.08);font-size:11.5px;color:#6e8779}

.main{margin-left:var(--sidebar-w);min-height:100vh;transition:margin .3s ease}

.topbar{background:#fff;padding:0 32px;height:72px;display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid var(--border);position:sticky;top:0;z-index:50;box-shadow:0 2px 8px rgba(0,0,0,.02)}
.tb-left{display:flex;align-items:center;gap:14px}
.tb-toggle{display:none;width:40px;height:40px;border:none;background:var(--green-light);color:var(--green);border-radius:10px;cursor:pointer;place-items:center}
.tb-title{font-family:var(--serif);font-size:20px;color:var(--green)}
.tb-title small{display:block;font-family:var(--sans);font-size:11.5px;color:var(--muted);font-weight:500;margin-top:2px;letter-spacing:.3px}
.tb-right{display:flex;align-items:center;gap:12px}
.tb-icon{width:42px;height:42px;border:none;background:#f7f9f6;color:#5a6b5e;border-radius:50%;display:grid;place-items:center;cursor:pointer;position:relative;transition:.2s}
.tb-icon:hover{background:var(--green-light);color:var(--green)}
.tb-icon svg{width:20px;height:20px}
.tb-badge{position:absolute;top:2px;right:2px;min-width:17px;height:17px;padding:0 5px;background:var(--red);color:#fff;font-size:10px;font-weight:700;border-radius:10px;display:grid;place-items:center;border:2px solid #fff}
.tb-profile{display:flex;align-items:center;gap:10px;padding:5px 12px 5px 5px;border:none;background:#f7f9f6;border-radius:30px;cursor:pointer;transition:.2s;position:relative}
.tb-profile:hover{background:var(--green-light)}
.tb-avatar{width:38px;height:38px;border-radius:50%;background:var(--green);color:#fff;display:grid;place-items:center;font-weight:700;font-size:14px;overflow:hidden;flex-shrink:0}
.tb-profile-info{text-align:left;line-height:1.2}
.tb-profile-info strong{display:block;font-size:13px;color:var(--text)}
.tb-profile-info span{display:block;font-size:11px;color:var(--muted)}
.tb-arrow{color:var(--muted);display:flex;align-items:center}

.dropdown{position:relative}
.dropdown-panel{position:absolute;top:calc(100% + 10px);right:0;min-width:300px;background:#fff;border-radius:14px;box-shadow:0 20px 45px rgba(0,0,0,.15);padding:8px;opacity:0;visibility:hidden;transform:translateY(-6px);transition:.2s;z-index:200;border:1px solid var(--border)}
.dropdown.open .dropdown-panel{opacity:1;visibility:visible;transform:translateY(0)}
.dd-header{padding:13px 14px;border-bottom:1px solid #f0f3ef;margin-bottom:5px;font-weight:700;font-size:13.5px;color:var(--text);display:flex;justify-content:space-between;align-items:center}
.dd-header a{font-size:11.5px;color:var(--green);font-weight:600}
.dd-item{display:flex;align-items:center;gap:12px;padding:11px 13px;border-radius:8px;font-size:13px;color:#445;transition:.2s}
.dd-item:hover{background:var(--green-light);color:var(--green)}
.dd-empty{padding:22px 15px;text-align:center;color:var(--muted);font-size:13px}
.notif-item-dd{padding:12px 14px;border-radius:9px;margin-bottom:3px;background:#fafcf9;border-left:3px solid var(--green);transition:.2s;cursor:pointer}
.notif-item-dd:hover{background:var(--green-light)}
.notif-item-dd.unread{border-left-color:var(--gold);background:#fff9e8}
.notif-item-dd strong{display:block;font-size:12.5px;color:var(--text);font-weight:600;line-height:1.4}
.notif-item-dd small{display:block;margin-top:3px;color:var(--muted);font-size:11px}

.content{padding:28px 32px 60px}
.page-header{margin-bottom:22px}
.page-header h2{font-family:var(--serif);font-size:26px;color:var(--green)}
.page-header p{font-size:13.5px;color:var(--muted);margin-top:4px}

.stat-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:18px;margin-bottom:26px}
.stat-card{background:#fff;border-radius:15px;padding:20px;border:1px solid var(--border);transition:.25s}
.stat-card:hover{transform:translateY(-3px);box-shadow:0 12px 30px rgba(0,0,0,.06)}
.sc-head{display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:14px}
.sc-icon{width:44px;height:44px;border-radius:12px;display:grid;place-items:center;color:#fff}
.sc-icon.green{background:linear-gradient(135deg,#2c6650,#1a4636)}
.sc-icon.gold{background:linear-gradient(135deg,#e2b757,#c08d24)}
.sc-icon.blue{background:linear-gradient(135deg,#4a7eb8,#2a5d95)}
.sc-icon.red{background:linear-gradient(135deg,#e5544a,#b0322a)}
.sc-icon svg{width:22px;height:22px}
.sc-label{font-size:12px;color:var(--muted);font-weight:500;text-transform:uppercase;letter-spacing:.5px}
.sc-value{font-family:var(--serif);font-size:28px;font-weight:700;color:var(--green);line-height:1.1}
.sc-sub{font-size:11.5px;color:var(--muted);margin-top:5px}

.grid-2{display:grid;grid-template-columns:1.5fr 1fr;gap:22px}
@media(max-width:1100px){.grid-2{grid-template-columns:1fr}}

.card{background:#fff;border-radius:15px;border:1px solid var(--border);overflow:hidden}
.card-head{padding:18px 22px;border-bottom:1px solid var(--border);display:flex;justify-content:space-between;align-items:center;background:#fafcf9}
.card-head h3{font-family:var(--serif);font-size:17px;color:var(--green)}
.card-head a{font-size:12.5px;color:var(--green);font-weight:600;display:flex;align-items:center;gap:5px;transition:.2s}
.card-head a:hover{text-decoration:underline}
.card-body{padding:8px 12px}

.mini-order{display:flex;justify-content:space-between;align-items:center;padding:14px 12px;border-bottom:1px solid #f4f6f3;transition:.2s;border-radius:8px}
.mini-order:last-child{border-bottom:none}
.mini-order:hover{background:#fafcf9}
.mo-left{display:flex;align-items:center;gap:14px;flex:1;min-width:0}
.mo-icon{width:40px;height:40px;border-radius:10px;background:var(--green-light);color:var(--green);display:grid;place-items:center;flex-shrink:0}
.mo-icon svg{width:19px;height:19px}
.mo-info{flex:1;min-width:0}
.mo-code{font-weight:700;font-size:13px;color:var(--text);font-family:var(--serif)}
.mo-name{font-size:12px;color:var(--muted);margin-top:3px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.mo-right{text-align:right;flex-shrink:0}
.mo-amount{font-weight:700;color:var(--green);font-size:13.5px}
.mo-badge{display:inline-block;padding:3px 10px;border-radius:12px;font-size:10.5px;font-weight:700;text-transform:uppercase;margin-top:4px}
.status-pending{background:#fef3c7;color:#92400e}
.status-confirmed{background:#dbeafe;color:#1e40af}
.status-processing{background:#e9d5ff;color:#6b21a8}
.status-shipped{background:#cffafe;color:#155e75}
.status-completed{background:#d1fae5;color:#065f46}
.status-cancelled{background:#fee2e2;color:#991b1b}

.stock-item{display:flex;justify-content:space-between;align-items:center;padding:13px 12px;border-bottom:1px solid #f4f6f3}
.stock-item:last-child{border-bottom:none}
.si-name{font-size:13px;font-weight:600;color:var(--text)}
.si-cat{font-size:11px;color:var(--muted);margin-top:2px}
.stock-qty{padding:4px 11px;border-radius:12px;font-size:11.5px;font-weight:700}
.stock-qty.low{background:#fee2e2;color:#991b1b}
.stock-qty.medium{background:#fef3c7;color:#92400e}
.stock-qty.ok{background:#d1fae5;color:#065f46}

.empty{padding:32px 20px;text-align:center;color:var(--muted);font-size:13.5px}

@media(max-width:900px){
  .sidebar{transform:translateX(-100%)}
  .sidebar.open{transform:translateX(0)}
  .main{margin-left:0}
  .tb-toggle{display:grid}
  .topbar{padding:0 18px}
  .content{padding:22px 18px 60px}
  .stat-grid{grid-template-columns:repeat(2,1fr);gap:12px}
  .tb-profile-info{display:none}
  .tb-profile{padding:4px}
}
@media(max-width:520px){
  .stat-grid{grid-template-columns:1fr}
  .tb-title{font-size:16px}
  .tb-title small{font-size:10.5px}
  .sc-value{font-size:24px}
}
.sb-overlay{position:fixed;inset:0;background:rgba(0,0,0,.4);z-index:99;opacity:0;visibility:hidden;transition:.3s}
.sb-overlay.show{opacity:1;visibility:visible}
</style>
<?= $extra_head ?>
</head>
<body>

<div class="sb-overlay" id="sbOverlay" onclick="toggleSidebar()"></div>

<aside class="sidebar" id="sidebar">
    <div class="sb-brand">
        <h1>BGBH Admin</h1>
        <span>Panel Manajemen</span>
    </div>

    <nav class="sb-menu">
        <div class="sb-menu-label">Utama</div>

        <a href="dashboard.php" class="sb-item <?= $current_page === 'dashboard' ? 'active' : '' ?>">
            <svg class="svg-icon" viewBox="0 0 24 24">
                <path d="m3 9 9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"></path>
                <polyline points="9 22 9 12 15 12 15 22"></polyline>
            </svg>
            Dashboard
        </a>

        <a href="produk.php" class="sb-item <?= $current_page === 'produk' ? 'active' : '' ?>">
            <svg class="svg-icon" viewBox="0 0 24 24">
                <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"></path>
                <polyline points="3.27 6.96 12 12.01 20.73 6.96"></polyline>
                <line x1="12" y1="22.08" x2="12" y2="12"></line>
            </svg>
            Produk
        </a>

        <a href="pesanan.php" class="sb-item <?= $current_page === 'pesanan' ? 'active' : '' ?>">
            <svg class="svg-icon" viewBox="0 0 24 24">
                <path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"></path>
                <path d="M3 6h18"></path>
                <path d="M16 10a4 4 0 0 1-8 0"></path>
            </svg>
            Pesanan
        </a>

        <div class="sb-menu-label">ERP</div>

        <a href="stok.php" class="sb-item <?= $current_page === 'stok' ? 'active' : '' ?>">
            <svg class="svg-icon" viewBox="0 0 24 24">
                <polygon points="12 2 2 7 12 12 22 7 12 2"></polygon>
                <polyline points="2 17 12 22 22 17"></polyline>
                <polyline points="2 12 12 17 22 12"></polyline>
            </svg>
            Stok &amp; Inventaris
        </a>

        <a href="rab.php" class="sb-item <?= $current_page === 'rab' ? 'active' : '' ?>">
            <svg class="svg-icon" viewBox="0 0 24 24">
                <path d="M8 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-3"></path>
                <path d="M16 3h5v5"></path>
                <path d="m10 14 11-11"></path>
                <path d="M8 10h2"></path>
                <path d="M8 14h2"></path>
                <path d="M8 18h8"></path>
            </svg>
            RAB &amp; Anggaran
        </a>

        <a href="keuangan.php" class="sb-item <?= $current_page === 'keuangan' ? 'active' : '' ?>">
            <svg class="svg-icon" viewBox="0 0 24 24">
                <line x1="12" y1="1" x2="12" y2="23"></line>
                <path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"></path>
            </svg>
            Keuangan
        </a>

        <div class="sb-menu-label">Lainnya</div>

        <a href="notifikasi.php" class="sb-item <?= $current_page === 'notifikasi' ? 'active' : '' ?>">
            <svg class="svg-icon" viewBox="0 0 24 24">
                <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
                <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
            </svg>
            Notifikasi
            <?php if ($notif_unread > 0): ?>
                <span class="sb-badge"><?= $notif_unread ?></span>
            <?php endif; ?>
        </a>

        <a href="../index.php" target="_blank" class="sb-item">
            <svg class="svg-icon" viewBox="0 0 24 24">
                <path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"></path>
                <polyline points="15 3 21 3 21 9"></polyline>
                <line x1="10" y1="14" x2="21" y2="3"></line>
            </svg>
            Lihat Website
        </a>
    </nav>

    <div class="sb-footer">© <?= date('Y') ?> BGBH · v1.0</div>
</aside>

<div class="main">

    <header class="topbar">
        <div class="tb-left">
            <button class="tb-toggle" onclick="toggleSidebar()">
                <svg class="svg-icon" viewBox="0 0 24 24">
                    <line x1="3" y1="6" x2="21" y2="6"></line>
                    <line x1="3" y1="12" x2="21" y2="12"></line>
                    <line x1="3" y1="18" x2="21" y2="18"></line>
                </svg>
            </button>
            <div class="tb-title">
                <?= e($page_title) ?>
                <small>Selamat datang kembali, <?= e($admin_name) ?></small>
            </div>
        </div>

        <div class="tb-right">

            <div class="dropdown" id="notifDropdown">
                <button class="tb-icon" onclick="toggleDropdown('notifDropdown')">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
                        <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
                    </svg>
                    <?php if ($notif_unread > 0): ?>
                        <span class="tb-badge"><?= $notif_unread > 99 ? '99+' : $notif_unread ?></span>
                    <?php endif; ?>
                </button>

                <div class="dropdown-panel">
                    <div class="dd-header">
                        <span>Notifikasi</span>
                        <a href="notifikasi.php">Lihat Semua</a>
                    </div>
                    <?php if (empty($notif_recent)): ?>
                        <div class="dd-empty">Belum ada notifikasi.</div>
                    <?php else: ?>
                        <?php foreach ($notif_recent as $nr): ?>
                            <a href="notifikasi.php" class="notif-item-dd <?= !$nr['is_read'] ? 'unread' : '' ?>">
                                <strong><?= e($nr['message']) ?></strong>
                                <small><?= date('d M Y, H:i', strtotime($nr['created_at'])) ?></small>
                            </a>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

            <div class="dropdown" id="profileDropdown">
                <button class="tb-profile" onclick="toggleDropdown('profileDropdown')">
                    <div class="tb-avatar">
                        <?php if ($admin_avatar && file_exists(__DIR__ . '/../uploads/avatars/' . $admin_avatar)): ?>
                            <img src="../uploads/avatars/<?= e($admin_avatar) ?>?v=<?= time() ?>" alt="<?= e($admin_name) ?>" style="width:100%;height:100%;object-fit:cover;border-radius:50%;display:block">
                        <?php else: ?>
                            <?= e(strtoupper(substr($admin_name, 0, 1))) ?>
                        <?php endif; ?>
                    </div>
                    <div class="tb-profile-info">
                        <strong><?= e($admin_name) ?></strong>
                        <span>Administrator</span>
                    </div>
                    <span class="tb-arrow">
                        <svg class="svg-icon svg-icon-sm" viewBox="0 0 24 24">
                            <path d="m6 9 6 6 6-6"></path>
                        </svg>
                    </span>
                </button>

                <div class="dropdown-panel" style="min-width:220px">
                    <div class="dd-header">
                        <span><?= e($admin_name) ?></span>
                    </div>

                    <a href="profil.php" class="dd-item">
                        <svg class="svg-icon" viewBox="0 0 24 24">
                            <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
                            <circle cx="12" cy="7" r="4"></circle>
                        </svg>
                        Profil Saya
                    </a>

                    <a href="../logout.php" class="dd-item" style="color:#c7473d">
                        <svg class="svg-icon" viewBox="0 0 24 24">
                            <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path>
                            <polyline points="16 17 21 12 16 7"></polyline>
                            <line x1="21" y1="12" x2="9" y2="12"></line>
                        </svg>
                        Logout
                    </a>
                </div>
            </div>

        </div>
    </header>

    <div class="content">
        <?= $page_content ?>
    </div>
</div>

<script>
function toggleSidebar() {
    document.getElementById('sidebar').classList.toggle('open');
    document.getElementById('sbOverlay').classList.toggle('show');
}
function toggleDropdown(id) {
    const el = document.getElementById(id);
    const wasOpen = el.classList.contains('open');
    document.querySelectorAll('.dropdown').forEach(d => d.classList.remove('open'));
    if (!wasOpen) el.classList.add('open');
}
document.addEventListener('click', function(e) {
    if (!e.target.closest('.dropdown')) {
        document.querySelectorAll('.dropdown').forEach(d => d.classList.remove('open'));
    }
});
document.querySelectorAll('.alert-auto').forEach(el => {
    setTimeout(() => {
        el.style.transition = '.4s ease';
        el.style.opacity = '0';
        el.style.transform = 'translateY(-8px)';
        setTimeout(() => el.remove(), 400);
    }, 5000);
});
</script>
<?= $extra_script ?>
</body>
</html>