<?php
require_once __DIR__ . '/config/koneksi.php';

if (!is_logged_in()) { header('Location: login.php'); exit; }
if (is_admin()) { header('Location: admin/dashboard.php'); exit; }
ensure_addon_tables($pdo);

$user_id = (int) $_SESSION['user_id'];
$msg_error = '';

// =========================================================
// KONFIGURASI METODE PEMBAYARAN
// =========================================================
$payment_options = [
    // BANK
    'bca' => [
        'label' => 'BCA',
        'group' => 'bank',
        'account' => '1234567890',
        'holder' => 'BGBH Madura',
    ],
    'bri' => [
        'label' => 'BRI',
        'group' => 'bank',
        'account' => '0987654321',
        'holder' => 'BGBH Madura',
    ],
    'mandiri' => [
        'label' => 'Mandiri',
        'group' => 'bank',
        'account' => '1122334455',
        'holder' => 'BGBH Madura',
    ],
    'bni' => [
        'label' => 'BNI',
        'group' => 'bank',
        'account' => '5544332211',
        'holder' => 'BGBH Madura',
    ],
    // QRIS
    'qris' => [
        'label' => 'QRIS',
        'group' => 'qris',
        'image' => 'gam/qris-bgbh.jpeg',
    ],
    // E-WALLET
    'ovo' => [
        'label' => 'OVO',
        'group' => 'ewallet',
        'account' => '081234567890',
        'holder' => 'BGBH',
    ],
    'dana' => [
        'label' => 'DANA',
        'group' => 'ewallet',
        'account' => '081234567890',
        'holder' => 'BGBH',
    ],
    'gopay' => [
        'label' => 'GoPay',
        'group' => 'ewallet',
        'account' => '081234567890',
        'holder' => 'BGBH',
    ],
    'shopeepay' => [
        'label' => 'ShopeePay',
        'group' => 'ewallet',
        'account' => '081234567890',
        'holder' => 'BGBH',
    ],
];

$delivery_partners = [
    'gosend' => ['label' => 'GoSend', 'network' => 'Gojek', 'mark' => 'G', 'class' => 'gojek'],
    'grabexpress' => ['label' => 'GrabExpress', 'network' => 'Grab', 'mark' => 'Grab', 'class' => 'grab'],
    'shopee_xpress' => ['label' => 'SPX Express', 'network' => 'Shopee', 'mark' => 'S', 'class' => 'shopee'],
];

// =========================================================
// CEK FLASH SUKSES
// =========================================================
$show_success = false;
$success_data = null;

if (!empty($_SESSION['flash_order_success'])) {
    $show_success = true;
    $success_data = $_SESSION['flash_order_success'];
    unset($_SESSION['flash_order_success']);
}

// =========================================================
// PROSES SUBMIT ORDER
// =========================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'place_order') {
    $shipping_name    = trim($_POST['shipping_name'] ?? '');
    $phone            = trim($_POST['phone'] ?? '');
    $delivery_method  = $_POST['delivery_method'] ?? 'delivery';
    $delivery_partner = $_POST['delivery_partner'] ?? '';
    $payment_method   = $_POST['payment_method'] ?? 'cod';
    $payment_detail   = $_POST['payment_detail'] ?? null;
    $shipping_address = trim($_POST['shipping_address'] ?? '');
    $notes            = trim($_POST['notes'] ?? '');

    // Validasi
    if (!in_array($delivery_method, ['delivery', 'pickup'], true)) {
        $msg_error = 'Metode pengiriman tidak valid.';
    } elseif ($delivery_method === 'delivery' && (!is_string($delivery_partner) || !isset($delivery_partners[$delivery_partner]))) {
        $msg_error = 'Pilih mitra pengiriman terlebih dahulu.';
    } elseif ($shipping_name === '' || $phone === '') {
        $msg_error = 'Nama dan nomor HP wajib diisi.';
    } elseif ($delivery_method === 'delivery' && $shipping_address === '') {
        $msg_error = 'Alamat pengiriman wajib diisi untuk metode kirim.';
    } elseif ($payment_method === 'transfer' && empty($payment_detail)) {
        $msg_error = 'Pilih metode transfer terlebih dahulu (Bank / QRIS / E-Wallet).';
    } elseif ($payment_method === 'transfer' && !isset($payment_options[$payment_detail])) {
        $msg_error = 'Metode pembayaran tidak valid.';
    } else {
        if ($payment_method === 'cod') $payment_detail = null;
        if ($delivery_method === 'pickup') $delivery_partner = null;

        $stmt = $pdo->prepare("
            SELECT c.id AS cart_id, c.quantity,
                   p.id AS product_id, p.name, p.price, p.stock
            FROM cart c
            JOIN products p ON p.id = c.product_id
            WHERE c.user_id = ?
        ");
        $stmt->execute([$user_id]);
        $cart_items = $stmt->fetchAll();

        $cart_addons_map = [];
        if (!empty($cart_items)) {
            $cart_ids = array_column($cart_items, 'cart_id');
            $placeholders = implode(',', array_fill(0, count($cart_ids), '?'));
            $addon_stmt = $pdo->prepare("SELECT ca.cart_id, ca.addon_product_id, ca.quantity AS addon_quantity, p.name, p.price, p.stock, p.is_active FROM cart_addons ca JOIN products p ON p.id = ca.addon_product_id WHERE ca.cart_id IN ($placeholders)");
            $addon_stmt->execute($cart_ids);
            foreach ($addon_stmt->fetchAll() as $addon) {
                $cart_addons_map[$addon['cart_id']][] = $addon;
            }
        }

        if (empty($cart_items)) {
            $msg_error = 'Keranjang Anda kosong.';
        } else {
            $stok_ok = true;
            foreach ($cart_items as $it) {
                if ($it['quantity'] > $it['stock']) {
                    $stok_ok = false;
                    $msg_error = 'Stok produk "' . $it['name'] . '" tidak cukup. Tersedia: ' . $it['stock'] . ' pcs.';
                    break;
                }
                foreach ($cart_addons_map[$it['cart_id']] ?? [] as $addon) {
                    $addon_required = (int) $addon['addon_quantity'] * (int) $it['quantity'];
                    if (!(int) $addon['is_active'] || $addon_required > (int) $addon['stock']) {
                        $stok_ok = false;
                        $msg_error = 'Stok tambahan "' . $addon['name'] . '" tidak cukup atau sudah tidak tersedia.';
                        break 2;
                    }
                }
            }

            if ($stok_ok) {
                $subtotal = 0;
                foreach ($cart_items as $it) {
                    $subtotal += $it['price'] * $it['quantity'];
                    foreach ($cart_addons_map[$it['cart_id']] ?? [] as $addon) {
                        $subtotal += (float) $addon['price'] * (int) $addon['addon_quantity'] * (int) $it['quantity'];
                    }
                }

                $shipping_cost = 0;
                if ($delivery_method === 'delivery') {
                    $shipping_cost = (float) setting($pdo, 'shipping_cost_default', '10000');
                }

                $total_amount = $subtotal + $shipping_cost;
                $order_code = 'ORD-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -5));
                $pickup_pin = $delivery_method === 'pickup' ? (string) random_int(100000, 999999) : null;

                $pdo->beginTransaction();
                try {
                    $pdo->prepare("
                        INSERT INTO orders 
                        (order_code, user_id, subtotal, shipping_cost, total_amount,
                         payment_method, payment_detail, payment_status, delivery_method,
                         delivery_partner, shipping_address, phone, notes, status, pickup_pin)
                        VALUES (?, ?, ?, ?, ?, ?, ?, 'unpaid', ?, ?, ?, ?, ?, 'pending', ?)
                    ")->execute([
                        $order_code, $user_id, $subtotal, $shipping_cost, $total_amount,
                        $payment_method, $payment_detail, $delivery_method, $delivery_partner,
                        $shipping_address, $phone, $notes ?: null, $pickup_pin
                    ]);

                    $order_id = (int) $pdo->lastInsertId();

                    foreach ($cart_items as $it) {
                        $item_subtotal = $it['price'] * $it['quantity'];

                        foreach ($cart_addons_map[$it['cart_id']] ?? [] as $addon) {
                            $item_subtotal += (float) $addon['price'] * (int) $addon['addon_quantity'] * (int) $it['quantity'];
                        }

                        $pdo->prepare("
                            INSERT INTO order_items
                            (order_id, product_id, product_name, price, quantity, subtotal)
                            VALUES (?, ?, ?, ?, ?, ?)
                        ")->execute([
                            $order_id, $it['product_id'], $it['name'],
                            $it['price'], $it['quantity'], $item_subtotal
                        ]);
                        $order_item_id = (int) $pdo->lastInsertId();

                        foreach ($cart_addons_map[$it['cart_id']] ?? [] as $addon) {
                            $addon_order_quantity = (int) $addon['addon_quantity'] * (int) $it['quantity'];
                            $pdo->prepare("INSERT INTO order_item_addons (order_item_id, addon_product_id, addon_name, unit_price, quantity) VALUES (?, ?, ?, ?, ?)")
                                ->execute([$order_item_id, $addon['addon_product_id'], $addon['name'], $addon['price'], $addon_order_quantity]);

                            $pdo->prepare("UPDATE products SET stock = stock - ? WHERE id = ?")
                                ->execute([$addon_order_quantity, $addon['addon_product_id']]);
                            $addon_stock_stmt = $pdo->prepare("SELECT stock FROM products WHERE id = ?");
                            $addon_stock_stmt->execute([$addon['addon_product_id']]);
                            $addon_stock_after = (int) $addon_stock_stmt->fetchColumn();
                            $pdo->prepare("INSERT INTO stock_history (product_id, change_type, quantity, stock_after, reference, notes) VALUES (?, 'out', ?, ?, ?, ?)")
                                ->execute([$addon['addon_product_id'], $addon_order_quantity, $addon_stock_after, $order_code, 'Tambahan pesanan baru']);
                        }

                        $pdo->prepare("UPDATE products SET stock = stock - ? WHERE id = ?")
                            ->execute([$it['quantity'], $it['product_id']]);

                        $new_stock_stmt = $pdo->prepare("SELECT stock FROM products WHERE id = ?");
                        $new_stock_stmt->execute([$it['product_id']]);
                        $stock_after = (int) $new_stock_stmt->fetchColumn();

                        $pdo->prepare("
                            INSERT INTO stock_history
                            (product_id, change_type, quantity, stock_after, reference, notes)
                            VALUES (?, 'out', ?, ?, ?, 'Pesanan baru')
                        ")->execute([
                            $it['product_id'], $it['quantity'], $stock_after, $order_code
                        ]);
                    }

                    $pdo->prepare("
                        INSERT INTO notifications (type, reference_id, message)
                        VALUES ('new_order', ?, ?)
                    ")->execute([
                        $order_id,
                        'Pesanan baru ' . $order_code . ' dari ' . $_SESSION['name']
                    ]);

                    $pdo->prepare("DELETE FROM cart WHERE user_id = ?")->execute([$user_id]);

                    $pdo->commit();

                    $_SESSION['flash_order_success'] = [
                        'order_code' => $order_code,
                        'order_id'   => $order_id,
                        'total'      => $total_amount,
                        'payment_method' => $payment_method,
                        'payment_detail' => $payment_detail,
                        'delivery_method' => $delivery_method,
                        'delivery_partner' => $delivery_partner,
                        'pickup_pin' => $pickup_pin,
                    ];
                    header('Location: checkout.php');
                    exit;

                } catch (Exception $e) {
                    $pdo->rollBack();
                    $msg_error = 'Gagal membuat pesanan: ' . $e->getMessage();
                }
            }
        }
    }
}

// =========================================================
// HELPER GAMBAR
// =========================================================
function find_product_image($filename) {
    if (empty($filename)) return null;
    if (file_exists(__DIR__ . '/uploads/products/' . $filename)) return 'uploads/products/' . $filename;
    if (file_exists(__DIR__ . '/gam/' . $filename)) return 'gam/' . $filename;
    return null;
}

// =========================================================
// AMBIL DATA
// =========================================================
$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$user_id]);
$user = $stmt->fetch();
$user_name = $user['name'];
$user_role = 'Pelanggan';
$user_avatar = $user['image'] ?? null;

$cart_total = cart_count($pdo);

$stmt = $pdo->prepare("SELECT COUNT(*) FROM orders WHERE user_id = ? AND status NOT IN ('completed','cancelled')");
$stmt->execute([$user_id]);
$notif_total = (int) $stmt->fetchColumn();

$stmt = $pdo->prepare("SELECT id, order_code, status, delivery_method, created_at FROM orders WHERE user_id = ? AND status NOT IN ('completed','cancelled') ORDER BY created_at DESC LIMIT 5");
$stmt->execute([$user_id]);
$notif_items = $stmt->fetchAll();

$cart_items = [];
$subtotal = 0;
$total_items = 0;
$shipping_default = (float) setting($pdo, 'shipping_cost_default', '10000');

if (!$show_success) {
    $stmt = $pdo->prepare("
        SELECT c.id AS cart_id, c.quantity,
               p.id AS product_id, p.name, p.price, p.image, p.stock,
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
        $addon_stmt = $pdo->prepare("SELECT ca.cart_id, ca.quantity AS addon_quantity, p.name, p.price FROM cart_addons ca JOIN products p ON p.id = ca.addon_product_id WHERE ca.cart_id IN ($placeholders) ORDER BY p.name ASC");
        $addon_stmt->execute($cart_ids);
        foreach ($addon_stmt->fetchAll() as $addon) {
            $cart_addons_map[$addon['cart_id']][] = $addon;
        }
    }

    if (empty($cart_items)) {
        $_SESSION['flash_cart'] = 'Keranjang Anda kosong.';
        header('Location: cart.php');
        exit;
    }

    foreach ($cart_items as $it) {
        $subtotal += $it['price'] * $it['quantity'];
        foreach ($cart_addons_map[$it['cart_id']] ?? [] as $addon) {
            $subtotal += (float) $addon['price'] * (int) $addon['addon_quantity'] * (int) $it['quantity'];
        }
        $total_items += $it['quantity'];
    }
}

// Label metode pembayaran untuk halaman sukses
$success_payment_label = '';
if ($show_success && $success_data['payment_method'] === 'transfer' && !empty($success_data['payment_detail'])) {
    $pd = $payment_options[$success_data['payment_detail']] ?? null;
    if ($pd) {
        $grp = $pd['group'] === 'bank' ? 'Transfer ' : ($pd['group'] === 'qris' ? '' : 'E-Wallet ');
        $success_payment_label = $grp . $pd['label'];
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= $show_success ? 'Pesanan Berhasil' : 'Checkout' ?> - BGBH</title>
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
.alert-error{border:1px solid rgba(227,77,61,.3);background:#fdeeec;color:#8a2920}
.alert-error svg{stroke:#8a2920;width:20px;height:20px}

/* SUKSES */
.success-wrap{width:min(1400px,calc(100% - 55px));margin:auto;padding:60px 0}
.success-card{background:#fff;border-radius:22px;border:1px solid var(--border);padding:50px 40px;max-width:580px;margin:0 auto;text-align:center;box-shadow:0 20px 60px rgba(0,0,0,.08)}
.success-icon{width:90px;height:90px;margin:0 auto 24px;background:var(--green-light);border-radius:50%;display:grid;place-items:center;color:var(--green);animation:pop .5s ease}
@keyframes pop{0%{transform:scale(0)}60%{transform:scale(1.15)}100%{transform:scale(1)}}
.success-icon svg{width:45px;height:45px;stroke-width:2.5}
.success-card h1{font-family:var(--serif);color:var(--green);font-size:28px;margin-bottom:10px}
.success-desc{color:var(--muted);font-size:14.5px;line-height:1.7;margin-bottom:26px}
.info-box{background:#fafcf9;border:1px dashed var(--border);border-radius:14px;padding:20px;margin-bottom:26px;text-align:left}
.info-row{display:flex;justify-content:space-between;align-items:center;padding:8px 0;font-size:13.5px;border-bottom:1px solid #f0f3ef}
.info-row:last-child{border-bottom:none;padding-bottom:0}
.info-row:first-child{padding-top:0}
.info-row span:first-child{color:var(--muted)}
.info-row strong{color:var(--text);font-weight:700;text-align:right}
.info-row .code{font-family:monospace;background:var(--green-light);color:var(--green);padding:3px 9px;border-radius:6px;font-size:13px;font-weight:700;letter-spacing:.5px}
.info-row .total{font-family:var(--serif);font-size:20px;color:var(--green)}
.success-actions{display:flex;flex-direction:column;gap:10px}
.success-actions .btn{display:inline-flex;align-items:center;justify-content:center;gap:9px;padding:14px 24px;border-radius:11px;font-size:14px;font-weight:700;transition:.25s;border:none;cursor:pointer;font-family:inherit;text-decoration:none;width:100%}
.btn-primary{background:var(--green);color:#fff}
.btn-primary:hover{background:var(--green-dark);transform:translateY(-2px);box-shadow:0 10px 25px rgba(33,75,59,.25)}
.btn-outline{background:#fff;color:var(--green);border:1.5px solid var(--green)}
.btn-outline:hover{background:var(--green-light)}
.transfer-note{background:#fff9e8;border-left:3px solid var(--gold);border-radius:8px;padding:14px 16px;margin-bottom:22px;text-align:left;font-size:12.5px;color:#7a5c1c;line-height:1.7}
.transfer-note .info-line{margin-top:8px;font-size:13.5px;color:#5a4115}
.transfer-note .info-line strong{font-family:monospace;font-size:14.5px;color:#3a2a08;letter-spacing:.5px}
.qris-image{max-width:220px;display:block;margin:12px auto 4px;border-radius:10px;border:1px solid var(--border)}

/* CHECKOUT PAGE */
.page{width:min(1400px,calc(100% - 55px));margin:auto;padding:35px 0 70px}
.page-header{margin-bottom:26px}
.page-header h1{font-family:var(--serif);color:var(--green);font-size:30px}
.page-header p{color:var(--muted);font-size:14px;margin-top:5px}

.checkout-layout{display:grid;grid-template-columns:1fr 400px;gap:26px;align-items:start}

.card{background:#fff;border:1px solid var(--border);border-radius:15px;margin-bottom:20px;overflow:hidden}
.card-head{padding:18px 22px;border-bottom:1px solid var(--border);background:#fafcf9}
.card-head h3{font-family:var(--serif);font-size:17px;color:var(--green);display:flex;align-items:center;gap:9px}
.card-head .num{width:24px;height:24px;background:var(--green);color:#fff;border-radius:50%;display:grid;place-items:center;font-size:12px;font-family:var(--sans);font-weight:700}
.card-body{padding:20px 22px}

.form-grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}
.form-field{display:flex;flex-direction:column}
.form-field.full{grid-column:1/-1}
.form-field label{font-size:12.5px;font-weight:600;color:var(--text);margin-bottom:7px}
.form-field input,.form-field textarea{width:100%;padding:11px 14px;border:1px solid var(--border);border-radius:10px;outline:none;font-size:13.5px;background:#fdfdfc;transition:.2s;font-family:inherit}
.form-field input:focus,.form-field textarea:focus{border-color:var(--green);background:#fff;box-shadow:0 0 0 3px rgba(33,75,59,.08)}
.form-field textarea{resize:vertical;min-height:70px}

.option-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px}
.option-card{position:relative;border:1.5px solid var(--border);border-radius:12px;padding:16px;cursor:pointer;transition:.2s;background:#fdfdfc}
.option-card:hover{border-color:var(--green);background:var(--green-light)}
.option-card input{position:absolute;opacity:0;pointer-events:none}
.option-card.selected{border-color:var(--green);background:var(--green-light);box-shadow:0 0 0 3px rgba(33,75,59,.08)}
.option-card .title{font-weight:700;font-size:13.5px;color:var(--text);display:flex;align-items:center;gap:8px;margin-bottom:4px}
.option-card .desc{font-size:11.5px;color:var(--muted);line-height:1.5}
.option-card .title svg{width:16px;height:16px;stroke:var(--green)}
.partner-wrap{margin-top:18px}
.partner-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px}
.partner-choice{position:relative;display:flex;align-items:center;gap:11px;padding:12px;border:1.5px solid var(--border);border-radius:11px;background:#fdfdfc;cursor:pointer}
.partner-choice input{position:absolute;opacity:0;pointer-events:none}
.partner-choice.selected{border-color:var(--green);background:var(--green-light);box-shadow:0 0 0 2px rgba(33,75,59,.08)}
.partner-mark{width:38px;height:38px;display:grid;place-items:center;flex:0 0 38px;border-radius:11px;color:#fff;font-size:16px;font-weight:800}
.partner-mark.gojek{background:#00aa5b;border-radius:50%}
.partner-mark.grab{background:#00a94f;font-size:11px}
.partner-mark.shopee{background:#ee4d2d}
.partner-choice strong,.partner-choice small{display:block}
.partner-choice strong{font-size:12.5px;color:var(--text)}
.partner-choice small{font-size:10.5px;color:var(--muted)}
.demo-note{margin-top:10px;padding:9px 11px;border-radius:8px;background:#fff8e8;color:#805b14;font-size:11px;line-height:1.5}

/* SUB METODE TRANSFER */
.sub-wrap{margin-top:20px;padding-top:20px;border-top:1px dashed var(--border);display:none}
.sub-wrap.show{display:block}
.sub-title{font-size:13px;font-weight:700;color:var(--text);margin-bottom:14px;display:flex;align-items:center;gap:8px}
.sub-title svg{width:16px;height:16px;stroke:var(--green)}

.sub-group{margin-bottom:16px}
.sub-group:last-of-type{margin-bottom:0}
.sub-group-label{font-size:11.5px;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:.6px;margin-bottom:8px}
.sub-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(130px,1fr));gap:9px}
.sub-opt{position:relative;border:1.5px solid var(--border);border-radius:9px;padding:11px 14px;cursor:pointer;transition:.2s;background:#fdfdfc;font-size:13px;font-weight:600;color:var(--text);text-align:center;display:flex;align-items:center;justify-content:center;gap:7px}
.sub-opt:hover{border-color:var(--green);background:var(--green-light)}
.sub-opt input{position:absolute;opacity:0;pointer-events:none}
.sub-opt.selected{border-color:var(--green);background:var(--green-light);color:var(--green);box-shadow:0 0 0 2px rgba(33,75,59,.08)}
.sub-opt svg{width:14px;height:14px;stroke:currentColor}

.pay-info{margin-top:16px;padding:16px 18px;background:#f0f7f2;border:1px solid #cfe3d6;border-radius:12px;display:none}
.pay-info.show{display:block;animation:slideIn .35s ease}
@keyframes slideIn{from{opacity:0;transform:translateY(-8px)}to{opacity:1;transform:none}}
.pay-info-title{font-size:12.5px;font-weight:700;color:var(--green);margin-bottom:10px;text-transform:uppercase;letter-spacing:.6px;display:flex;align-items:center;gap:7px}
.pay-info-title svg{width:15px;height:15px;stroke:currentColor}
.pay-info-row{display:flex;justify-content:space-between;align-items:center;padding:6px 0;font-size:13px;border-bottom:1px solid rgba(33,75,59,.1)}
.pay-info-row:last-child{border-bottom:none;padding-bottom:0}
.pay-info-row span:first-child{color:#4a6b58}
.pay-info-row span:last-child{font-weight:700;color:var(--green);font-family:monospace;letter-spacing:.5px;font-size:14px}
.pay-info .qris-img{max-width:200px;display:block;margin:12px auto 0;border-radius:10px;border:1px solid #cfe3d6}
.pay-info-note{margin-top:12px;padding-top:12px;border-top:1px dashed #cfe3d6;font-size:11.5px;color:#4a6b58;line-height:1.6}

/* SUMMARY */
.summary{background:#fff;border:1px solid var(--border);border-radius:15px;padding:24px;position:sticky;top:100px}
.summary h3{font-family:var(--serif);font-size:19px;color:var(--green);margin-bottom:16px}
.summary-items{max-height:240px;overflow-y:auto;margin-bottom:14px;padding-right:4px}
.summary-item{display:flex;gap:12px;padding:10px 0;border-bottom:1px dashed #eef1ec}
.summary-item:last-child{border-bottom:none}
.summary-item-img{width:48px;height:48px;border-radius:9px;background:#edf1ed;overflow:hidden;flex-shrink:0;border:1px solid var(--border)}
.summary-item-img img{width:100%;height:100%;object-fit:cover}
.summary-item-info{flex:1;min-width:0}
.summary-item-name{font-size:13px;font-weight:600;color:var(--text);line-height:1.3;margin-bottom:3px}
.summary-item-detail{font-size:11.5px;color:var(--muted)}
.summary-item-addon{font-size:11px;color:var(--muted);margin-top:3px}
.summary-item-sub{font-size:13px;font-weight:700;color:var(--green);white-space:nowrap;align-self:center}

.summary-row{display:flex;justify-content:space-between;align-items:center;font-size:13.5px;padding:9px 0;color:var(--muted)}
.summary-row span:last-child{color:var(--text);font-weight:600}
.summary-row.total-row{border-top:2px dashed var(--border);margin-top:8px;padding-top:16px;font-size:14px}
.summary-row.total-row span:last-child{font-family:var(--serif);font-size:22px;font-weight:700;color:var(--green)}

.btn{width:100%;min-height:52px;padding:0 20px;display:inline-flex;align-items:center;justify-content:center;gap:9px;border-radius:11px;font-size:14.5px;font-weight:700;transition:.25s;border:none;cursor:pointer;font-family:inherit;margin-top:16px}
.btn-place{background:var(--green);color:#fff}
.btn-place:hover{background:var(--green-dark);transform:translateY(-2px);box-shadow:0 10px 25px rgba(33,75,59,.25)}
.btn-place:disabled{background:#c9d1c9;cursor:not-allowed;transform:none;box-shadow:none}
.btn-back{background:#fff;color:var(--green);border:1.5px solid var(--green);margin-top:10px;min-height:46px;font-size:13.5px}
.btn-back:hover{background:var(--green-light)}

.security-note{display:flex;align-items:flex-start;gap:9px;margin-top:14px;padding:12px 14px;background:#f0f7f2;border-radius:10px;font-size:11.5px;color:#3a6653;line-height:1.6}
.security-note svg{width:16px;height:16px;stroke:#3a6653;flex-shrink:0;margin-top:2px}

@media(max-width:980px){
    .checkout-layout{grid-template-columns:1fr}
    .summary{position:static}
}
@media(max-width:700px){
    .header-inner,.page,.alert,.success-wrap{width:calc(100% - 25px)}
    .header{height:70px}
    .brand{gap:7px;max-width:55%;font-size:12px;white-space:normal;line-height:1.15}
    .brand-logo{width:38px;height:38px;flex-basis:38px}
    .brand-name{white-space:normal;display:-webkit-box;-webkit-box-orient:vertical;-webkit-line-clamp:2;line-clamp:2}
    .profile-text,.arrow{display:none}
    .avatar{width:39px;height:39px;font-size:16px}
    .page-header h1{font-size:24px}
    .form-grid,.option-grid{grid-template-columns:1fr}
    .card-body,.card-head{padding:16px 18px}
    .summary{padding:18px}
    .success-card{padding:36px 24px}
    .success-card h1{font-size:22px}
    .sub-grid{grid-template-columns:1fr 1fr}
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

<?php if ($msg_error): ?>
<div class="alert alert-error">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
    <span><?= e($msg_error) ?></span>
</div>
<?php endif; ?>


<?php if ($show_success): ?>
<!-- ============================================================ -->
<!-- HALAMAN SUKSES                                                -->
<!-- ============================================================ -->
<section class="success-wrap">
    <div class="success-card">
        <div class="success-icon">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round">
                <polyline points="20 6 9 17 4 12"></polyline>
            </svg>
        </div>
        <h1>Pesanan Berhasil Dibuat!</h1>
        <p class="success-desc">Terima kasih, <strong><?= e($user_name) ?></strong>. Pesanan Anda sudah kami terima dan akan segera diproses oleh admin.</p>

        <div class="info-box">
            <div class="info-row">
                <span>Kode Pesanan</span>
                <strong class="code"><?= e($success_data['order_code']) ?></strong>
            </div>
            <div class="info-row">
                <span>Metode Bayar</span>
                <strong>
                    <?php if ($success_data['payment_method'] === 'cod'): ?>
                        Bayar di Tempat (COD)
                    <?php else: ?>
                        <?= e($success_payment_label) ?>
                    <?php endif; ?>
                </strong>
            </div>
            <div class="info-row">
                <span>Total Bayar</span>
                <strong class="total"><?= rupiah($success_data['total']) ?></strong>
            </div>
            <?php if (($success_data['delivery_method'] ?? '') === 'delivery' && !empty($success_data['delivery_partner'])): ?>
                <div class="info-row">
                    <span>Mitra Kurir</span>
                    <strong><?= e(delivery_partner_label($success_data['delivery_partner'])) ?></strong>
                </div>
            <?php endif; ?>
            <?php if (($success_data['delivery_method'] ?? '') === 'pickup' && !empty($success_data['pickup_pin'])): ?>
                <div class="info-row">
                    <span>PIN Pengambilan</span>
                    <strong class="code"><?= e($success_data['pickup_pin']) ?></strong>
                </div>
            <?php endif; ?>
        </div>

        <?php if (($success_data['delivery_method'] ?? '') === 'pickup' && !empty($success_data['pickup_pin'])): ?>
            <div class="transfer-note" style="text-align:left;margin-bottom:20px">
                Simpan PIN ini dan tunjukkan kepada admin saat mengambil pesanan. Pesanan hanya diserahkan setelah PIN cocok.
            </div>
        <?php endif; ?>

        <?php if ($success_data['payment_method'] === 'transfer'): ?>
            <?php
                $pd = $payment_options[$success_data['payment_detail']] ?? null;
            ?>
            <?php if ($pd && $pd['group'] === 'bank'): ?>
                <div class="transfer-note">
                    <strong>💳 Instruksi Transfer Bank <?= e($pd['label']) ?>:</strong>
                    <div class="info-line">No. Rekening: <strong><?= e($pd['account']) ?></strong></div>
                    <div class="info-line">Atas Nama: <strong><?= e($pd['holder']) ?></strong></div>
                    <div style="margin-top:10px">Kirim bukti transfer ke admin via WhatsApp/Instagram. Pesanan diproses setelah pembayaran dikonfirmasi.</div>
                </div>
            <?php elseif ($pd && $pd['group'] === 'qris'): ?>
                <div class="transfer-note">
                    <strong>📱 Bayar dengan QRIS:</strong>
                    <div style="margin-top:8px">Scan QR di bawah ini menggunakan aplikasi bank atau e-wallet Anda.</div>
                    <?php if (file_exists(__DIR__ . '/' . $pd['image'])): ?>
                        <img class="qris-image" src="<?= e($pd['image']) ?>?v=<?= time() ?>" alt="QRIS">
                    <?php else: ?>
                        <div style="padding:20px;text-align:center;color:#8a2920;font-size:12px;background:#fdeeec;border-radius:8px;margin-top:10px">
                            Gambar QRIS belum di-upload. Hubungi admin.
                        </div>
                    <?php endif; ?>
                    <div style="margin-top:10px">Setelah bayar, screenshot bukti & kirim ke admin.</div>
                </div>
            <?php elseif ($pd && $pd['group'] === 'ewallet'): ?>
                <div class="transfer-note">
                    <strong>📲 Instruksi Bayar via <?= e($pd['label']) ?>:</strong>
                    <div class="info-line">Nomor Tujuan: <strong><?= e($pd['account']) ?></strong></div>
                    <div class="info-line">Atas Nama: <strong><?= e($pd['holder']) ?></strong></div>
                    <div style="margin-top:10px">Kirim bukti transfer ke admin via WhatsApp/Instagram.</div>
                </div>
            <?php endif; ?>
        <?php endif; ?>

        <div class="success-actions">
            <a href="dashboard.php?tab=pesanan" class="btn btn-primary">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:18px;height:18px">
                    <path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"></path>
                    <path d="M3 6h18"></path>
                    <path d="M16 10a4 4 0 0 1-8 0"></path>
                </svg>
                Lihat Pesanan Saya
            </a>
            <a href="dashboard.php?tab=katalog" class="btn btn-outline">Lanjut Belanja</a>
        </div>
    </div>
</section>

<?php else: ?>
<!-- ============================================================ -->
<!-- HALAMAN CHECKOUT                                              -->
<!-- ============================================================ -->
<section class="page">
    <div class="page-header">
        <h1>Checkout</h1>
        <p>Lengkapi informasi pengiriman dan pilih metode pembayaran.</p>
    </div>

    <form method="post" id="checkoutForm">
        <input type="hidden" name="action" value="place_order">

        <div class="checkout-layout">

            <div>
                <!-- 1. INFO PEMBELI -->
                <div class="card">
                    <div class="card-head">
                        <h3><span class="num">1</span> Informasi Pembeli</h3>
                    </div>
                    <div class="card-body">
                        <div class="form-grid">
                            <div class="form-field">
                                <label>Nama Penerima *</label>
                                <input type="text" name="shipping_name" value="<?= e($user['name']) ?>" required>
                            </div>
                            <div class="form-field">
                                <label>Nomor HP *</label>
                                <input type="tel" name="phone" value="<?= e($user['phone'] ?? '') ?>" placeholder="08xxxxxxxxxx" required>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- 2. METODE PENGIRIMAN -->
                <div class="card">
                    <div class="card-head">
                        <h3><span class="num">2</span> Metode Pengiriman</h3>
                    </div>
                    <div class="card-body">
                        <div class="option-grid">
                            <label class="option-card selected" data-delivery>
                                <input type="radio" name="delivery_method" value="delivery" checked>
                                <div class="title">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                        <rect x="1" y="3" width="15" height="13"></rect>
                                        <polygon points="16 8 20 8 23 11 23 16 16 16 16 8"></polygon>
                                        <circle cx="5.5" cy="18.5" r="2.5"></circle>
                                        <circle cx="18.5" cy="18.5" r="2.5"></circle>
                                    </svg>
                                    Dikirim
                                </div>
                                <div class="desc">Pesanan diantar ke alamat Anda. Ongkir <?= rupiah($shipping_default) ?>.</div>
                            </label>

                            <label class="option-card" data-delivery>
                                <input type="radio" name="delivery_method" value="pickup">
                                <div class="title">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"></path>
                                        <polyline points="9 22 9 12 15 12 15 22"></polyline>
                                    </svg>
                                    Ambil Sendiri
                                </div>
                                <div class="desc">Ambil di toko. Tanpa ongkir.</div>
                            </label>
                        </div>

                        <div id="addressWrap" style="margin-top:16px">
                            <div class="form-field full">
                                <label>Alamat Pengiriman *</label>
                                <textarea name="shipping_address" placeholder="Nama jalan, nomor rumah, RT/RW, kelurahan, kecamatan, kota..."><?= e($user['address'] ?? '') ?></textarea>
                            </div>
                        </div>

                        <div id="deliveryPartnerWrap" class="partner-wrap">
                            <div class="sub-group-label">Pilih mitra kurir</div>
                            <div class="partner-grid">
                                <?php foreach ($delivery_partners as $key => $partner): ?>
                                    <label class="partner-choice <?= $key === 'gosend' ? 'selected' : '' ?>" data-delivery-partner>
                                        <input type="radio" name="delivery_partner" value="<?= e($key) ?>" <?= $key === 'gosend' ? 'checked required' : '' ?>>
                                        <span class="partner-mark <?= e($partner['class']) ?>" aria-hidden="true"><?= e($partner['mark']) ?></span>
                                        <span><strong><?= e($partner['label']) ?></strong><small><?= e($partner['network']) ?></small></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                            <div class="demo-note">Pilihan mitra dan tracking ini masih simulasi. Ongkir memakai tarif tetap; belum terhubung ke aplikasi kurir.</div>
                        </div>
                    </div>
                </div>

                <!-- 3. METODE PEMBAYARAN -->
                <div class="card">
                    <div class="card-head">
                        <h3><span class="num">3</span> Metode Pembayaran</h3>
                    </div>
                    <div class="card-body">

                        <!-- METODE UTAMA -->
                        <div class="option-grid">
                            <label class="option-card selected" data-payment-main>
                                <input type="radio" name="payment_method" value="cod" checked>
                                <div class="title">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                        <rect x="2" y="6" width="20" height="12" rx="2"></rect>
                                        <circle cx="12" cy="12" r="2"></circle>
                                    </svg>
                                    Bayar di Tempat (COD)
                                </div>
                                <div class="desc">Bayar saat pesanan diterima.</div>
                            </label>

                            <label class="option-card" data-payment-main>
                                <input type="radio" name="payment_method" value="transfer">
                                <div class="title">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                        <rect x="2" y="5" width="20" height="14" rx="2"></rect>
                                        <line x1="2" y1="10" x2="22" y2="10"></line>
                                    </svg>
                                    Transfer
                                </div>
                                <div class="desc">Transfer bank, QRIS, atau e-wallet.</div>
                            </label>
                        </div>

                        <!-- SUB METODE TRANSFER -->
                        <div class="sub-wrap" id="transferSubWrap">
                            <div class="sub-title">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                    <circle cx="12" cy="12" r="10"></circle>
                                    <line x1="12" y1="16" x2="12" y2="12"></line>
                                    <line x1="12" y1="8" x2="12.01" y2="8"></line>
                                </svg>
                                Pilih Metode Transfer
                            </div>

                            <!-- BANK -->
                            <div class="sub-group">
                                <div class="sub-group-label">Transfer Bank</div>
                                <div class="sub-grid">
                                    <?php foreach ($payment_options as $key => $opt): ?>
                                        <?php if ($opt['group'] === 'bank'): ?>
                                            <label class="sub-opt" data-detail="<?= e($key) ?>">
                                                <input type="radio" name="payment_detail" value="<?= e($key) ?>">
                                                <?= e($opt['label']) ?>
                                            </label>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </div>
                            </div>

                            <!-- QRIS -->
                            <div class="sub-group">
                                <div class="sub-group-label">QRIS</div>
                                <div class="sub-grid">
                                    <?php foreach ($payment_options as $key => $opt): ?>
                                        <?php if ($opt['group'] === 'qris'): ?>
                                            <label class="sub-opt" data-detail="<?= e($key) ?>">
                                                <input type="radio" name="payment_detail" value="<?= e($key) ?>">
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7"></rect><rect x="14" y="3" width="7" height="7"></rect><rect x="3" y="14" width="7" height="7"></rect><line x1="14" y1="14" x2="21" y2="14"></line><line x1="14" y1="21" x2="21" y2="21"></line><line x1="17.5" y1="17.5" x2="17.5" y2="17.5"></line></svg>
                                                <?= e($opt['label']) ?>
                                            </label>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </div>
                            </div>

                            <!-- E-WALLET -->
                            <div class="sub-group">
                                <div class="sub-group-label">E-Wallet</div>
                                <div class="sub-grid">
                                    <?php foreach ($payment_options as $key => $opt): ?>
                                        <?php if ($opt['group'] === 'ewallet'): ?>
                                            <label class="sub-opt" data-detail="<?= e($key) ?>">
                                                <input type="radio" name="payment_detail" value="<?= e($key) ?>">
                                                <?= e($opt['label']) ?>
                                            </label>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </div>
                            </div>

                            <!-- INFO PEMBAYARAN -->
                            <?php foreach ($payment_options as $key => $opt): ?>
                                <?php if ($opt['group'] === 'bank'): ?>
                                    <div class="pay-info" data-info="<?= e($key) ?>">
                                        <div class="pay-info-title">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="5" width="20" height="14" rx="2"></rect><line x1="2" y1="10" x2="22" y2="10"></line></svg>
                                            Instruksi Transfer Bank <?= e($opt['label']) ?>
                                        </div>
                                        <div class="pay-info-row">
                                            <span>Nomor Rekening</span>
                                            <span><?= e($opt['account']) ?></span>
                                        </div>
                                        <div class="pay-info-row">
                                            <span>Atas Nama</span>
                                            <span><?= e($opt['holder']) ?></span>
                                        </div>
                                        <div class="pay-info-note">
                                            Transfer sesuai total pembayaran ke rekening di atas, lalu kirim bukti transfer ke admin.
                                        </div>
                                    </div>

                                <?php elseif ($opt['group'] === 'qris'): ?>
                                    <div class="pay-info" data-info="<?= e($key) ?>">
                                        <div class="pay-info-title">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7"></rect><rect x="14" y="3" width="7" height="7"></rect><rect x="3" y="14" width="7" height="7"></rect></svg>
                                            Scan QRIS untuk Bayar
                                        </div>
                                        <?php if (file_exists(__DIR__ . '/' . $opt['image'])): ?>
                                            <img class="qris-img" src="<?= e($opt['image']) ?>?v=<?= time() ?>" alt="QRIS">
                                        <?php else: ?>
                                            <div style="padding:24px;text-align:center;color:#8a2920;font-size:12px;background:#fdeeec;border-radius:8px">
                                                Gambar QRIS belum di-upload.<br>
                                                Taruh file di: <code><?= e($opt['image']) ?></code>
                                            </div>
                                        <?php endif; ?>
                                        <div class="pay-info-note">
                                            Scan QR di atas pakai aplikasi bank/e-wallet Anda, lalu screenshot bukti & kirim ke admin.
                                        </div>
                                    </div>

                                <?php elseif ($opt['group'] === 'ewallet'): ?>
                                    <div class="pay-info" data-info="<?= e($key) ?>">
                                        <div class="pay-info-title">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="5" y="2" width="14" height="20" rx="2"></rect><line x1="12" y1="18" x2="12.01" y2="18"></line></svg>
                                            Bayar via <?= e($opt['label']) ?>
                                        </div>
                                        <div class="pay-info-row">
                                            <span>Nomor Tujuan</span>
                                            <span><?= e($opt['account']) ?></span>
                                        </div>
                                        <div class="pay-info-row">
                                            <span>Atas Nama</span>
                                            <span><?= e($opt['holder']) ?></span>
                                        </div>
                                        <div class="pay-info-note">
                                            Kirim ke nomor di atas via aplikasi <?= e($opt['label']) ?>, lalu screenshot bukti & kirim ke admin.
                                        </div>
                                    </div>
                                <?php endif; ?>
                            <?php endforeach; ?>

                        </div>
                    </div>
                </div>

                <!-- 4. CATATAN -->
                <div class="card">
                    <div class="card-head">
                        <h3><span class="num">4</span> Catatan (Opsional)</h3>
                    </div>
                    <div class="card-body">
                        <div class="form-field">
                            <textarea name="notes" placeholder="Contoh: Jangan pakai sambal, tambah nasi, dll."></textarea>
                        </div>
                    </div>
                </div>
            </div>

            <!-- SUMMARY -->
            <div class="summary">
                <h3>Ringkasan Pesanan</h3>

                <div class="summary-items">
                    <?php foreach ($cart_items as $it): ?>
                        <?php
                            $img = find_product_image($it['image']);
                            if (!$img) $img = 'https://via.placeholder.com/60x60/edf1ed/214b3b?text=?';
                            $line_total = (float) $it['price'] * (int) $it['quantity'];
                            foreach ($cart_addons_map[$it['cart_id']] ?? [] as $addon) {
                                $line_total += (float) $addon['price'] * (int) $addon['addon_quantity'] * (int) $it['quantity'];
                            }
                        ?>
                        <div class="summary-item">
                            <div class="summary-item-img"><img src="<?= e($img) ?>" alt=""></div>
                            <div class="summary-item-info">
                                <div class="summary-item-name"><?= e($it['name']) ?></div>
                                <div class="summary-item-detail"><?= (int)$it['quantity'] ?> × <?= rupiah($it['price']) ?></div>
                                <?php foreach ($cart_addons_map[$it['cart_id']] ?? [] as $addon): ?>
                                    <div class="summary-item-addon">+ <?= e($addon['name']) ?> × <?= (int) $addon['addon_quantity'] * (int) $it['quantity'] ?> · <?= rupiah((float) $addon['price'] * (int) $addon['addon_quantity'] * (int) $it['quantity']) ?></div>
                                <?php endforeach; ?>
                            </div>
                            <div class="summary-item-sub"><?= rupiah($line_total) ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="summary-row">
                    <span>Subtotal (<?= $total_items ?> item)</span>
                    <span><?= rupiah($subtotal) ?></span>
                </div>

                <div class="summary-row">
                    <span>Ongkos Kirim</span>
                    <span id="shippingDisplay"><?= rupiah($shipping_default) ?></span>
                </div>

                <div class="summary-row total-row">
                    <span>Total Bayar</span>
                    <span id="totalDisplay"><?= rupiah($subtotal + $shipping_default) ?></span>
                </div>

                <button type="submit" class="btn btn-place" id="btnPlace">
                    <svg class="svg-icon" viewBox="0 0 24 24" style="width:18px;height:18px">
                        <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                        <polyline points="22 4 12 14.01 9 11.01"></polyline>
                    </svg>
                    Buat Pesanan
                </button>

                <a href="cart.php" class="btn btn-back">
                    ← Kembali ke Keranjang
                </a>

                <div class="security-note">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path>
                    </svg>
                    <span>Data Anda aman. Pesanan akan diproses setelah dikonfirmasi admin.</span>
                </div>
            </div>

        </div>
    </form>
</section>

<script>
const SUBTOTAL = <?= (float)$subtotal ?>;
const SHIPPING_COST = <?= (float)$shipping_default ?>;

function formatRupiah(n) {
    return 'Rp ' + Math.round(n).toLocaleString('id-ID');
}

/* ============ METODE PENGIRIMAN ============ */
document.querySelectorAll('[data-delivery]').forEach(card => {
    card.addEventListener('click', function() {
        document.querySelectorAll('[data-delivery]').forEach(c => c.classList.remove('selected'));
        this.classList.add('selected');
        this.querySelector('input').checked = true;

        const method = this.querySelector('input').value;
        const addressWrap = document.getElementById('addressWrap');
        const addressTextarea = addressWrap.querySelector('textarea');
        const partnerWrap = document.getElementById('deliveryPartnerWrap');
        const partnerInputs = partnerWrap.querySelectorAll('input[name="delivery_partner"]');

        if (method === 'pickup') {
            addressWrap.style.display = 'none';
            addressTextarea.removeAttribute('required');
            partnerWrap.style.display = 'none';
            partnerInputs.forEach(input => {
                input.required = false;
                input.disabled = true;
            });
            document.getElementById('shippingDisplay').textContent = 'Rp 0';
            document.getElementById('totalDisplay').textContent = formatRupiah(SUBTOTAL);
        } else {
            addressWrap.style.display = '';
            addressTextarea.setAttribute('required', 'required');
            partnerWrap.style.display = '';
            partnerInputs.forEach(input => {
                input.disabled = false;
            });
            const selectedPartner = partnerWrap.querySelector('input[name="delivery_partner"]:checked');
            if (selectedPartner) selectedPartner.required = true;
            document.getElementById('shippingDisplay').textContent = formatRupiah(SHIPPING_COST);
            document.getElementById('totalDisplay').textContent = formatRupiah(SUBTOTAL + SHIPPING_COST);
        }
    });
});

document.querySelectorAll('[data-delivery-partner]').forEach(card => {
    card.addEventListener('click', function() {
        document.querySelectorAll('[data-delivery-partner]').forEach(option => option.classList.remove('selected'));
        this.classList.add('selected');
        this.querySelector('input').checked = true;
    });
});

const initialDeliveryMethod = document.querySelector('input[name="delivery_method"]:checked').value;
if (initialDeliveryMethod === 'pickup') {
    document.querySelector('input[name="delivery_method"][value="pickup"]').closest('[data-delivery]').click();
}

/* ============ METODE PEMBAYARAN UTAMA ============ */
document.querySelectorAll('[data-payment-main]').forEach(card => {
    card.addEventListener('click', function() {
        document.querySelectorAll('[data-payment-main]').forEach(c => c.classList.remove('selected'));
        this.classList.add('selected');
        this.querySelector('input').checked = true;

        const method = this.querySelector('input').value;
        const subWrap = document.getElementById('transferSubWrap');

        if (method === 'transfer') {
            subWrap.classList.add('show');
        } else {
            subWrap.classList.remove('show');
            // Reset sub-option kalau pindah ke COD
            document.querySelectorAll('.sub-opt').forEach(s => s.classList.remove('selected'));
            document.querySelectorAll('input[name="payment_detail"]').forEach(r => r.checked = false);
            document.querySelectorAll('.pay-info').forEach(p => p.classList.remove('show'));
        }
    });
});

/* ============ SUB METODE TRANSFER ============ */
document.querySelectorAll('.sub-opt').forEach(opt => {
    opt.addEventListener('click', function() {
        document.querySelectorAll('.sub-opt').forEach(o => o.classList.remove('selected'));
        this.classList.add('selected');
        this.querySelector('input').checked = true;

        const key = this.dataset.detail;
        document.querySelectorAll('.pay-info').forEach(p => p.classList.remove('show'));
        const target = document.querySelector(`.pay-info[data-info="${key}"]`);
        if (target) target.classList.add('show');
    });
});

/* ============ SUBMIT ============ */
document.getElementById('checkoutForm').addEventListener('submit', function(e) {
    const deliveryMethod = document.querySelector('input[name="delivery_method"]:checked').value;
    if (deliveryMethod === 'delivery' && !document.querySelector('input[name="delivery_partner"]:checked')) {
        e.preventDefault();
        alert('Pilih mitra kurir terlebih dahulu.');
        return;
    }

    const paymentMethod = document.querySelector('input[name="payment_method"]:checked').value;
    if (paymentMethod === 'transfer') {
        const detail = document.querySelector('input[name="payment_detail"]:checked');
        if (!detail) {
            e.preventDefault();
            alert('Pilih metode transfer terlebih dahulu (Bank, QRIS, atau E-Wallet).');
            return;
        }
    }

    if (!confirm('Buat pesanan sekarang? Pastikan data sudah benar.')) {
        e.preventDefault();
        return;
    }

    const btn = document.getElementById('btnPlace');
    btn.disabled = true;
    btn.innerHTML = '<svg class="svg-icon" viewBox="0 0 24 24" style="width:18px;height:18px;animation:spin 1s linear infinite"><circle cx="12" cy="12" r="10" stroke-opacity=".25"></circle><path d="M12 2a10 10 0 0 1 10 10" stroke-linecap="round"></path></svg> Memproses...';
});

const styleSpin = document.createElement('style');
styleSpin.textContent = '@keyframes spin{to{transform:rotate(360deg)}}';
document.head.appendChild(styleSpin);
</script>
<?php endif; ?>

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
</script>

</body>
</html>