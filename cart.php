<?php
require_once __DIR__ . '/config/koneksi.php';

if (!is_logged_in()) { header('Location: login.php'); exit; }
if (is_admin()) { header('Location: admin/dashboard.php'); exit; }
ensure_addon_tables($pdo);

$user_id = (int) $_SESSION['user_id'];
$msg_success = '';
$msg_error   = '';

// =========================================================
// HANDLE POST
// =========================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // ---------- Update Quantity ----------
    if ($action === 'update_qty') {
        $cart_id = (int) ($_POST['cart_id'] ?? 0);
        $qty     = (int) ($_POST['quantity'] ?? 1);

        if ($qty < 1) $qty = 1;

        // Cek stok
        $stmt = $pdo->prepare("
            SELECT c.id, p.stock, p.name
            FROM cart c
            JOIN products p ON p.id = c.product_id
            WHERE c.id = ? AND c.user_id = ?
            LIMIT 1
        ");
        $stmt->execute([$cart_id, $user_id]);
        $item = $stmt->fetch();

        if (!$item) {
            $msg_error = 'Item tidak ditemukan.';
        } elseif ($qty > $item['stock']) {
            $msg_error = 'Jumlah melebihi stok tersedia (' . $item['stock'] . ' pcs).';
        } else {
            $addon_stock_stmt = $pdo->prepare("SELECT p.name, p.stock, ca.quantity FROM cart_addons ca JOIN products p ON p.id = ca.addon_product_id WHERE ca.cart_id = ?");
            $addon_stock_stmt->execute([$cart_id]);
            foreach ($addon_stock_stmt->fetchAll() as $addon) {
                if ((int) $addon['stock'] < $qty * (int) $addon['quantity']) {
                    $msg_error = 'Stok tambahan "' . $addon['name'] . '" tidak cukup untuk jumlah tersebut.';
                    break;
                }
            }

            if ($msg_error === '') {
                $pdo->prepare("UPDATE cart SET quantity = ? WHERE id = ? AND user_id = ?")
                    ->execute([$qty, $cart_id, $user_id]);
                $_SESSION['flash_cart'] = 'Jumlah berhasil diperbarui.';
            } else {
                $_SESSION['flash_cart'] = $msg_error;
            }
        }
        header('Location: cart.php');
        exit;
    }

    // ---------- Hapus Item ----------
    if ($action === 'remove_item') {
        $cart_id = (int) ($_POST['cart_id'] ?? 0);
        $pdo->prepare("DELETE FROM cart WHERE id = ? AND user_id = ?")->execute([$cart_id, $user_id]);
        $_SESSION['flash_cart'] = 'Item dihapus dari keranjang.';
        header('Location: cart.php');
        exit;
    }

    // ---------- Kosongkan Keranjang ----------
    if ($action === 'clear_cart') {
        $pdo->prepare("DELETE FROM cart WHERE user_id = ?")->execute([$user_id]);
        $_SESSION['flash_cart'] = 'Keranjang dikosongkan.';
        header('Location: cart.php');
        exit;
    }
}

// Flash
if (!empty($_SESSION['flash_cart'])) {
    $msg_success = $_SESSION['flash_cart'];
    unset($_SESSION['flash_cart']);
}

// =========================================================
// AMBIL DATA CART
// =========================================================
$stmt = $pdo->prepare("
    SELECT c.id AS cart_id, c.quantity,
           p.id AS product_id, p.name, p.price, p.image, p.stock, p.is_active,
           cat.name AS category_name
    FROM cart c
    JOIN products p ON p.id = c.product_id
    LEFT JOIN categories cat ON cat.id = p.category_id
    WHERE c.user_id = ?
    ORDER BY c.created_at DESC
");
$stmt->execute([$user_id]);
$cart_items = $stmt->fetchAll();

$cart_addons_map = [];
if (!empty($cart_items)) {
    $cart_ids = array_column($cart_items, 'cart_id');
    $placeholders = implode(',', array_fill(0, count($cart_ids), '?'));
    $addon_stmt = $pdo->prepare("SELECT ca.cart_id, ca.quantity AS addon_quantity, p.id, p.name, p.price, p.stock FROM cart_addons ca JOIN products p ON p.id = ca.addon_product_id WHERE ca.cart_id IN ($placeholders) ORDER BY p.name ASC");
    $addon_stmt->execute($cart_ids);
    foreach ($addon_stmt->fetchAll() as $addon) {
        $cart_addons_map[$addon['cart_id']][] = $addon;
    }
}

// Helper gambar
function find_product_image($filename) {
    if (empty($filename)) return null;
    if (file_exists(__DIR__ . '/uploads/products/' . $filename)) return 'uploads/products/' . $filename;
    if (file_exists(__DIR__ . '/gam/' . $filename)) return 'gam/' . $filename;
    return null;
}

// Hitung subtotal
$subtotal = 0;
$total_items = 0;
foreach ($cart_items as $it) {
    $addon_unit_total = 0;
    foreach ($cart_addons_map[$it['cart_id']] ?? [] as $addon) {
        $addon_unit_total += (float) $addon['price'] * (int) $addon['addon_quantity'];
    }
    $subtotal += ((float) $it['price'] + $addon_unit_total) * (int) $it['quantity'];
    $total_items += $it['quantity'];
}

// Ongkir (default dari settings)
$shipping_cost = (float) setting($pdo, 'shipping_cost_default', '10000');
$total_amount = $subtotal; // Tanpa ongkir dulu — ongkir dipilih di checkout

$cart_total = cart_count($pdo);

// Notif
$stmt = $pdo->prepare("SELECT COUNT(*) FROM orders WHERE user_id = ? AND status NOT IN ('completed','cancelled')");
$stmt->execute([$user_id]);
$notif_total = (int) $stmt->fetchColumn();

$stmt = $pdo->prepare("SELECT id, order_code, status, delivery_method, created_at FROM orders WHERE user_id = ? AND status NOT IN ('completed','cancelled') ORDER BY created_at DESC LIMIT 5");
$stmt->execute([$user_id]);
$notif_items = $stmt->fetchAll();

// User
$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$user_id]);
$user = $stmt->fetch();
$user_name = $user['name'];
$user_role = 'Pelanggan';
$user_avatar = $user['image'] ?? null;
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Keranjang Belanja - BGBH</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Playfair+Display:wght@500;600;700&display=swap" rel="stylesheet">
<style>
:root{--green:#b81414;--green-dark:#8f1010;--green-light:#fff1f1;--cream:#f7f5ef;--white:#fff;--text:#222821;--muted:#747b75;--border:#e3e7e2;--red:#b81414;--gold:#d7a53d;--serif:"Playfair Display",Georgia,serif;--sans:"DM Sans",Arial,sans-serif}
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:var(--sans);background:var(--cream);color:var(--text);line-height:1.5}
button,input,select,textarea{font-family:inherit}
a{text-decoration:none;color:inherit}
.svg-icon{width:18px;height:18px;flex-shrink:0;stroke:currentColor;fill:none;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round;display:inline-block;vertical-align:middle}

/* HEADER */
.header{width:100%;height:82px;background:var(--green);color:#fff;display:flex;align-items:center;position:sticky;top:0;z-index:1000;box-shadow:0 4px 20px rgba(0,0,0,.12)}
.header-inner{width:min(1450px,calc(100% - 55px));margin:auto;display:flex;align-items:center}
.brand{display:flex;align-items:center;gap:10px;min-width:0;max-width:calc(100% - 280px);font-family:var(--serif);font-size:22px;font-weight:700;color:#fff;letter-spacing:0;white-space:nowrap}
.brand-logo{width:48px;height:48px;flex:0 0 48px;object-fit:cover;border-radius:50%;border:2px solid rgba(255,255,255,.85);filter:grayscale(1) contrast(3) invert(1);background:#111}
.brand-name{min-width:0;overflow:hidden;text-overflow:ellipsis}
.brand:hover{opacity:.8}
.header-right{margin-left:auto;display:flex;align-items:center;gap:8px}
.icon-button{width:45px;height:45px;border:none;background:transparent;color:#fff;border-radius:50%;display:flex;align-items:center;justify-content:center;cursor:pointer;position:relative;transition:.25s}
.icon-button:hover{background:rgba(255,255,255,.12);transform:translateY(-2px)}
.icon-button svg{width:23px;height:23px}
.badge{position:absolute;top:1px;right:0;min-width:18px;height:18px;padding:0 5px;background:var(--red);color:#fff;border-radius:50px;display:flex;align-items:center;justify-content:center;font-size:10px;font-weight:700;border:2px solid var(--green)}

.profile{position:relative;margin-left:8px}
.profile-button{border:none;background:transparent;color:#fff;display:flex;align-items:center;gap:11px;padding:6px 10px;border-radius:12px;cursor:pointer;transition:.25s}
.profile-button:hover{background:rgba(255,255,255,.1)}
.avatar{width:44px;height:44px;border-radius:50%;background:#d8ded9;display:flex;align-items:center;justify-content:center;color:var(--green);font-size:20px;font-weight:700;border:2px solid rgba(255,255,255,.75);overflow:hidden}
.avatar img{width:100%;height:100%;object-fit:cover;display:block}
.profile-text{display:flex;flex-direction:column;align-items:flex-start;line-height:1.2}
.profile-name{font-size:14px;font-weight:700}
.profile-role{font-size:12px;color:#d6dfd9;margin-top:3px}
.arrow{margin-left:5px;font-size:16px;transition:.25s;display:flex;align-items:center}
.profile:hover .arrow{transform:rotate(180deg)}
.profile-dropdown{position:absolute;top:calc(100% + 14px);right:0;width:250px;background:#fff;color:var(--text);border-radius:15px;padding:8px;box-shadow:0 20px 45px rgba(0,0,0,.17);opacity:0;visibility:hidden;transform:translateY(-8px);transition:.25s;z-index:50}
.profile:hover .profile-dropdown{opacity:1;visibility:visible;transform:translateY(0)}
.profile-dropdown::before{content:"";position:absolute;top:-6px;right:30px;width:13px;height:13px;background:#fff;transform:rotate(45deg)}
.dropdown-user{padding:14px;border-bottom:1px solid #eee;margin-bottom:5px}
.dropdown-user strong{display:block;font-size:14px}
.dropdown-user span{display:block;color:#888;font-size:12px;margin-top:3px}
.dropdown-item{display:flex;align-items:center;gap:12px;padding:12px 13px;border-radius:9px;font-size:14px;color:#333;transition:.2s}
.dropdown-item:hover{background:var(--green-light);color:var(--green);transform:translateX(3px)}
.dropdown-item .svg-icon{color:#889288}
.dropdown-item:hover .svg-icon{color:var(--green)}
.dropdown-line{height:1px;background:#eee;margin:5px 8px}
.logout{color:#c7473d}
.logout:hover{background:#fff0ee;color:#c7473d}
.logout .svg-icon{color:#c7473d}

.notification{position:relative}
.notification-panel{position:absolute;top:calc(100% + 14px);right:-15px;width:320px;background:#fff;border-radius:15px;overflow:hidden;box-shadow:0 20px 45px rgba(0,0,0,.17);opacity:0;visibility:hidden;transform:translateY(-8px);transition:.25s;z-index:50}
.notification.open .notification-panel{opacity:1;visibility:visible;transform:translateY(0)}
.notification-header{padding:16px 18px;font-weight:700;border-bottom:1px solid #eee;color:#222}
.notification-content{padding:15px;color:#555;font-size:13px}
.notif-item{display:block;padding:11px 13px;border-radius:9px;margin-bottom:5px;background:#f8f9f7;border-left:3px solid var(--green);color:inherit;text-decoration:none}
.notif-item strong{display:block;font-size:13px;color:#222}
.notif-item small{display:block;margin-top:3px;color:#888;font-size:11px}
.notif-empty{padding:25px 15px;text-align:center;color:#888;font-size:13px}

.alert{width:min(1400px,calc(100% - 55px));margin:16px auto 0;display:flex;align-items:center;gap:12px;padding:14px 18px;border-radius:12px;font-size:13.5px}
.alert svg{width:20px;height:20px;flex-shrink:0;stroke-width:2}
.alert-success{border:1px solid rgba(33,75,59,.25);background:#e8f3ec;color:#1a4a35}
.alert-success svg{stroke:#1a4a35}
.alert-error{border:1px solid rgba(227,77,61,.3);background:#fdeeec;color:#8a2920}
.alert-error svg{stroke:#8a2920}

/* PAGE */
.page{width:min(1400px,calc(100% - 55px));margin:auto;padding:35px 0 70px}
.page-header{margin-bottom:26px}
.page-header h1{font-family:var(--serif);color:var(--green);font-size:30px}
.page-header p{color:var(--muted);font-size:14px;margin-top:5px}

.cart-layout{display:grid;grid-template-columns:1fr 380px;gap:26px;align-items:start}

/* CART LIST */
.cart-list{background:#fff;border:1px solid var(--border);border-radius:15px;overflow:hidden}
.cart-list-head{padding:18px 22px;border-bottom:1px solid var(--border);display:flex;justify-content:space-between;align-items:center;background:#fafcf9;flex-wrap:wrap;gap:10px}
.cart-list-head h3{font-family:var(--serif);font-size:17px;color:var(--green)}
.cart-list-head .count{font-size:13px;color:var(--muted)}
.btn-clear{padding:7px 14px;background:#fff;color:#c7473d;border:1px solid #f4c7c1;border-radius:8px;font-size:12px;font-weight:600;cursor:pointer;transition:.2s;font-family:inherit}
.btn-clear:hover{background:#fdeeec}

.cart-item{padding:20px 22px;border-bottom:1px solid #f4f6f3;display:grid;grid-template-columns:90px 1fr auto;gap:18px;align-items:center}
.cart-item:last-child{border-bottom:none}

.cart-item-img{width:90px;height:90px;border-radius:12px;background:#edf1ed;overflow:hidden;flex-shrink:0;border:1px solid var(--border)}
.cart-item-img img{width:100%;height:100%;object-fit:cover;display:block}

.cart-item-info{min-width:0}
.cart-item-cat{font-size:11px;color:#789082;text-transform:uppercase;font-weight:700;letter-spacing:.6px;margin-bottom:4px}
.cart-item-name{font-family:var(--serif);font-size:17px;color:var(--text);margin-bottom:6px;line-height:1.3}
.cart-item-name a:hover{color:var(--green);text-decoration:underline}
.cart-item-price{font-size:13.5px;color:var(--green);font-weight:700}
.cart-item-extra{font-size:12px;color:var(--muted);margin-top:5px;line-height:1.5}
.cart-item-stock{font-size:11.5px;color:var(--muted);margin-top:4px}

.cart-item-actions{display:flex;flex-direction:column;align-items:flex-end;gap:12px}
.cart-item-subtotal{font-family:var(--serif);font-size:18px;font-weight:700;color:var(--green);white-space:nowrap}

.qty-control{display:flex;align-items:center;border:1px solid var(--border);border-radius:9px;overflow:hidden;background:#fff}
.qty-btn{width:34px;height:36px;border:none;background:transparent;font-size:17px;font-weight:700;color:var(--green);cursor:pointer;transition:.2s;display:grid;place-items:center}
.qty-btn:hover{background:var(--green-light)}
.qty-btn:disabled{color:#ccc;cursor:not-allowed}
.qty-input{width:48px;height:36px;text-align:center;border:none;outline:none;font-size:13.5px;font-weight:700;color:var(--text);background:transparent}

.btn-remove{background:none;border:none;color:#c7473d;font-size:12px;font-weight:600;cursor:pointer;padding:4px 0;display:inline-flex;align-items:center;gap:5px;transition:.2s;font-family:inherit}
.btn-remove:hover{text-decoration:underline}
.btn-remove svg{width:13px;height:13px}

/* EMPTY */
.empty-cart{background:#fff;border:1px solid var(--border);border-radius:15px;padding:70px 25px;text-align:center}
.empty-icon{width:80px;height:80px;margin:0 auto 18px;background:var(--green-light);border-radius:50%;display:grid;place-items:center;color:var(--green)}
.empty-icon svg{width:38px;height:38px}
.empty-cart h3{font-family:var(--serif);font-size:22px;color:var(--green);margin-bottom:8px}
.empty-cart p{color:var(--muted);font-size:13.5px;margin-bottom:22px}

/* SUMMARY */
.summary{background:#fff;border:1px solid var(--border);border-radius:15px;padding:24px;position:sticky;top:100px}
.summary h3{font-family:var(--serif);font-size:19px;color:var(--green);margin-bottom:18px}
.summary-row{display:flex;justify-content:space-between;align-items:center;font-size:13.5px;padding:9px 0;color:var(--muted)}
.summary-row span:last-child{color:var(--text);font-weight:600}
.summary-row.total-row{border-top:2px dashed var(--border);margin-top:8px;padding-top:16px;font-size:14px}
.summary-row.total-row span:last-child{font-family:var(--serif);font-size:22px;font-weight:700;color:var(--green)}
.summary-note{margin-top:14px;padding:12px 14px;background:#fff9e8;border-left:3px solid var(--gold);border-radius:8px;font-size:11.5px;color:#7a5c1c;line-height:1.6}

.btn{min-height:50px;padding:0 20px;display:inline-flex;align-items:center;justify-content:center;gap:9px;border-radius:11px;font-size:14px;font-weight:700;transition:.25s;border:none;cursor:pointer;font-family:inherit;text-align:center}
.btn-checkout{width:100%;margin-top:18px;background:var(--green);color:#fff}
.btn-checkout:hover{background:var(--green-dark);transform:translateY(-2px);box-shadow:0 10px 25px rgba(33,75,59,.25)}
.btn-continue{width:100%;margin-top:10px;background:#fff;color:var(--green);border:1.5px solid var(--green)}
.btn-continue:hover{background:var(--green-light)}

/* RESPONSIVE */
@media(max-width:980px){
    .cart-layout{grid-template-columns:1fr}
    .summary{position:static}
}
@media(max-width:700px){
    .header-inner,.page,.alert{width:calc(100% - 25px)}
    .header{height:70px}
    .brand{gap:7px;max-width:55%;font-size:12px;white-space:normal;line-height:1.15}
    .brand-logo{width:38px;height:38px;flex-basis:38px}
    .brand-name{white-space:normal;display:-webkit-box;-webkit-box-orient:vertical;-webkit-line-clamp:2;line-clamp:2}
    .profile-text,.arrow{display:none}
    .avatar{width:39px;height:39px;font-size:16px}
    .page-header h1{font-size:24px}
    .cart-item{grid-template-columns:70px 1fr;gap:14px;padding:16px}
    .cart-item-img{width:70px;height:70px}
    .cart-item-actions{grid-column:1/-1;flex-direction:row;justify-content:space-between;align-items:center;width:100%}
    .cart-item-name{font-size:15px}
    .cart-item-subtotal{font-size:16px}
}
@media(max-width:480px){
    .cart-item-img{width:60px;height:60px}
    .cart-item{grid-template-columns:60px 1fr}
}
</style>
</head>
<body>

<header class="header">
    <div class="header-inner">
        <a href="dashboard.php" class="brand">
            <img class="brand-logo" src="gam/logo%20bgbh.jpeg" alt="">
            <span class="brand-name">BEBEK GORENG HITAM MADURA</span>
        </a>

        <div class="header-right">
            <a href="cart.php" class="icon-button" title="Keranjang">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="9" cy="20" r="1"></circle><circle cx="19" cy="20" r="1"></circle>
                    <path d="M3 4h2l2.5 11h11L21 7H6"></path>
                </svg>
                <?php if ($cart_total > 0): ?><span class="badge"><?= $cart_total ?></span><?php endif; ?>
            </a>

            <div class="notification">
                <button class="icon-button notification-button" title="Notifikasi">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"></path>
                        <path d="M10 21h4"></path>
                    </svg>
                    <?php if ($notif_total > 0): ?><span class="badge"><?= $notif_total ?></span><?php endif; ?>
                </button>
                <div class="notification-panel">
                    <div class="notification-header">Notifikasi</div>
                    <?php if (empty($notif_items)): ?>
                        <div class="notif-empty">Belum ada notifikasi baru.</div>
                    <?php else: ?>
                        <div class="notification-content">
                            <?php foreach ($notif_items as $n): ?>
                                <a class="notif-item" href="dashboard.php?tab=pesanan&amp;order_id=<?= (int) $n['id'] ?>#order-<?= (int) $n['id'] ?>">
                                    <strong>Pesanan <?= e($n['order_code']) ?></strong>
                                    <small>Status: <?= e(order_status_label($n['status'], $n['delivery_method'])) ?></small>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="profile">
                <button class="profile-button">
                    <div class="avatar">
                        <?php if ($user_avatar && file_exists(__DIR__ . '/uploads/avatars/' . $user_avatar)): ?>
                            <img src="uploads/avatars/<?= e($user_avatar) ?>?v=<?= time() ?>" alt="<?= e($user_name) ?>">
                        <?php else: ?>
                            <?= e(strtoupper(substr($user_name, 0, 1))) ?>
                        <?php endif; ?>
                    </div>
                    <div class="profile-text">
                        <span class="profile-name"><?= e($user_name) ?></span>
                        <span class="profile-role"><?= e($user_role) ?></span>
                    </div>
                    <span class="arrow">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:14px;height:14px">
                            <path d="m6 9 6 6 6-6"></path>
                        </svg>
                    </span>
                </button>
                <div class="profile-dropdown">
                    <div class="dropdown-user">
                        <strong><?= e($user_name) ?></strong>
                        <span><?= e($user_role) ?></span>
                    </div>
                    <a href="dashboard.php?tab=profil" class="dropdown-item">
                        <svg class="svg-icon" viewBox="0 0 24 24"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle></svg>
                        <span>Profil Saya</span>
                    </a>
                    <a href="dashboard.php?tab=pesanan" class="dropdown-item">
                        <svg class="svg-icon" viewBox="0 0 24 24"><path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"></path><path d="M3 6h18"></path><path d="M16 10a4 4 0 0 1-8 0"></path></svg>
                        <span>Pesanan Saya</span>
                    </a>
                    <a href="dashboard.php?tab=ulasan" class="dropdown-item">
                        <svg class="svg-icon" viewBox="0 0 24 24"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"></polygon></svg>
                        <span>Ulasan Saya</span>
                    </a>
                    <div class="dropdown-line"></div>
                    <a href="logout.php" class="dropdown-item logout">
                        <svg class="svg-icon" viewBox="0 0 24 24"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path><polyline points="16 17 21 12 16 7"></polyline><line x1="21" y1="12" x2="9" y2="12"></line></svg>
                        <span>Logout</span>
                    </a>
                </div>
            </div>
        </div>
    </div>
</header>

<?php if ($msg_success): ?>
<div class="alert alert-success">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg>
    <span><?= e($msg_success) ?></span>
</div>
<?php endif; ?>

<?php if ($msg_error): ?>
<div class="alert alert-error">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
    <span><?= e($msg_error) ?></span>
</div>
<?php endif; ?>

<section class="page">
    <div class="page-header">
        <h1>Keranjang Belanja</h1>
        <p>Periksa kembali produk yang ingin Anda beli.</p>
    </div>

    <?php if (empty($cart_items)): ?>
        <div class="empty-cart">
            <div class="empty-icon">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="9" cy="20" r="1"></circle><circle cx="19" cy="20" r="1"></circle>
                    <path d="M3 4h2l2.5 11h11L21 7H6"></path>
                </svg>
            </div>
            <h3>Keranjang Anda Kosong</h3>
            <p>Belum ada produk di keranjang. Yuk mulai belanja!</p>
            <a href="dashboard.php?tab=katalog" class="btn btn-continue" style="display:inline-flex;width:auto;padding:0 26px">Lihat Katalog Produk</a>
        </div>
    <?php else: ?>

        <div class="cart-layout">
            <!-- CART LIST -->
            <div class="cart-list">
                <div class="cart-list-head">
                    <h3>Produk di Keranjang</h3>
                    <div style="display:flex;align-items:center;gap:14px">
                        <span class="count"><?= $total_items ?> item · <?= count($cart_items) ?> produk</span>
                        <form method="post" onsubmit="return confirm('Kosongkan keranjang?')" style="margin:0">
                            <input type="hidden" name="action" value="clear_cart">
                            <button type="submit" class="btn-clear">Kosongkan</button>
                        </form>
                    </div>
                </div>

                <?php foreach ($cart_items as $it): ?>
                    <?php
                        $img = find_product_image($it['image']);
                        if (!$img) $img = 'https://via.placeholder.com/120x120/edf1ed/214b3b?text=?';
                        $addon_unit_total = 0;
                        foreach ($cart_addons_map[$it['cart_id']] ?? [] as $addon) {
                            $addon_unit_total += (float) $addon['price'] * (int) $addon['addon_quantity'];
                        }
                        $sub = ((float) $it['price'] + $addon_unit_total) * (int) $it['quantity'];
                        $stock_warning = $it['quantity'] >= $it['stock'];
                    ?>
                    <div class="cart-item">
                        <div class="cart-item-img">
                            <img src="<?= e($img) ?>" alt="<?= e($it['name']) ?>">
                        </div>

                        <div class="cart-item-info">
                            <div class="cart-item-cat"><?= e($it['category_name'] ?? 'Umum') ?></div>
                            <div class="cart-item-name">
                                <a href="detail.php?id=<?= (int)$it['product_id'] ?>"><?= e($it['name']) ?></a>
                            </div>
                            <div class="cart-item-price"><?= rupiah($it['price']) ?></div>
                            <?php foreach ($cart_addons_map[$it['cart_id']] ?? [] as $addon): ?>
                                <div class="cart-item-extra">
                                    + <?= e($addon['name']) ?><?= (int) $addon['addon_quantity'] > 1 ? ' × ' . (int) $addon['addon_quantity'] : '' ?> per porsi · <?= rupiah($addon['price']) ?>
                                </div>
                            <?php endforeach; ?>
                            <div class="cart-item-stock">
                                <?php if ($stock_warning): ?>
                                    <span style="color:#c73c2f">Stok maksimal: <?= (int)$it['stock'] ?> pcs</span>
                                <?php else: ?>
                                    Stok tersedia: <?= (int)$it['stock'] ?> pcs
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="cart-item-actions">
                            <div class="cart-item-subtotal"><?= rupiah($sub) ?></div>

                            <form method="post" style="margin:0">
                                <input type="hidden" name="action" value="update_qty">
                                <input type="hidden" name="cart_id" value="<?= (int)$it['cart_id'] ?>">
                                <div class="qty-control">
                                    <button type="button" class="qty-btn" onclick="changeCartQty(this, -1)" <?= $it['quantity'] <= 1 ? 'disabled' : '' ?>>−</button>
                                    <input type="number" class="qty-input" name="quantity"
                                           value="<?= (int)$it['quantity'] ?>" min="1" max="<?= (int)$it['stock'] ?>" readonly>
                                    <button type="button" class="qty-btn" onclick="changeCartQty(this, 1)" <?= $it['quantity'] >= $it['stock'] ? 'disabled' : '' ?>>+</button>
                                </div>
                            </form>

                            <form method="post" onsubmit="return confirm('Hapus produk ini dari keranjang?')" style="margin:0">
                                <input type="hidden" name="action" value="remove_item">
                                <input type="hidden" name="cart_id" value="<?= (int)$it['cart_id'] ?>">
                                <button type="submit" class="btn-remove">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <polyline points="3 6 5 6 21 6"></polyline>
                                        <path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path>
                                    </svg>
                                    Hapus
                                </button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <!-- SUMMARY -->
            <div class="summary">
                <h3>Ringkasan Pesanan</h3>

                <div class="summary-row">
                    <span>Subtotal (<?= $total_items ?> item)</span>
                    <span><?= rupiah($subtotal) ?></span>
                </div>

                <div class="summary-row">
                    <span>Ongkos Kirim</span>
                    <span style="color:var(--muted);font-weight:500">Dihitung di checkout</span>
                </div>

                <div class="summary-row total-row">
                    <span>Total Sementara</span>
                    <span><?= rupiah($subtotal) ?></span>
                </div>

                <div class="summary-note">
                    Ongkos kirim dan metode pembayaran akan dipilih pada halaman checkout.
                </div>

                <a href="checkout.php" class="btn btn-checkout">
                    <svg class="svg-icon svg-icon-sm" viewBox="0 0 24 24" style="width:16px;height:16px">
                        <path d="M13 2 3 14h9l-1 8 10-12h-9l1-8z"></path>
                    </svg>
                    Lanjut ke Checkout
                </a>

                <a href="dashboard.php?tab=katalog" class="btn btn-continue">
                    Lanjut Belanja
                </a>
            </div>
        </div>

    <?php endif; ?>
</section>

<script>
const notification = document.querySelector(".notification");
const notificationButton = document.querySelector(".notification-button");
if (notificationButton) {
    notificationButton.addEventListener("click", function(e) {
        e.stopPropagation();
        notification.classList.toggle("open");
    });
    document.addEventListener("click", function() {
        notification.classList.remove("open");
    });
}

function changeCartQty(btn, delta) {
    const form = btn.closest('form');
    const input = form.querySelector('.qty-input');
    const min = parseInt(input.min);
    const max = parseInt(input.max);
    let val = parseInt(input.value) || 1;

    val += delta;
    if (val < min) val = min;
    if (val > max) val = max;

    input.value = val;
    form.submit();
}
</script>

</body>
</html>