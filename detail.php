<?php
require_once __DIR__ . '/config/koneksi.php';

$product_id = (int) ($_GET['id'] ?? 0);
if (!is_logged_in()) {
    $return_url = $product_id > 0 ? '?redirect=' . rawurlencode('detail.php?id=' . $product_id) : '';
    header('Location: login.php' . $return_url);
    exit;
}
if (is_admin()) {
    $return_url = $product_id > 0 ? '?redirect=' . rawurlencode('detail.php?id=' . $product_id) : '';
    header('Location: login.php' . $return_url);
    exit;
}

$user_id = (int) $_SESSION['user_id'];
$msg_success = '';
$msg_error   = '';
ensure_addon_tables($pdo);

if ($product_id <= 0) { header('Location: dashboard.php'); exit; }

$stmt = $pdo->prepare("
    SELECT p.*, c.name AS category_name, c.slug AS category_slug
    FROM products p
    LEFT JOIN categories c ON c.id = p.category_id
    WHERE p.id = ? AND p.is_active = 1
    LIMIT 1
");
$stmt->execute([$product_id]);
$produk = $stmt->fetch();

if (!$produk) { header('Location: dashboard.php'); exit; }

$addon_category_stmt = $pdo->prepare("SELECT id FROM categories WHERE slug = 'tambahan-extra-topping' OR LOWER(name) IN ('tambahan', 'tambahan / extra topping') ORDER BY (slug = 'tambahan-extra-topping') DESC LIMIT 1");
$addon_category_stmt->execute();
$addon_category_id = (int) $addon_category_stmt->fetchColumn();

if ($addon_category_id > 0 && (int) $produk['category_id'] === $addon_category_id) {
    header('Location: dashboard.php?tab=katalog');
    exit;
}

$addon_options = [];
if ($addon_category_id > 0) {
    $addon_query = $pdo->prepare("SELECT id, name, price, stock FROM products WHERE category_id = ? AND is_active = 1 AND stock > 0 ORDER BY name ASC");
    $addon_query->execute([$addon_category_id]);
    $addon_options = $addon_query->fetchAll();
}

// ============ HANDLE ADD TO CART / BUY NOW ============
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['add_to_cart', 'buy_now'])) {
    $qty = (int) ($_POST['quantity'] ?? 1);
    $is_buy_now = ($_POST['action'] === 'buy_now');
    $is_ajax    = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

    if ($qty < 1) $qty = 1;

    $selected_ids = $_POST['addons'] ?? [];
    if (!is_array($selected_ids)) $selected_ids = [];
    $selected_ids = array_values(array_unique(array_filter(array_map('intval', $selected_ids))));
    $selected_addons = [];

    if ($produk['stock'] <= 0) {
        $msg_error = 'Stok produk habis.';
    } elseif ($qty > $produk['stock']) {
        $msg_error = 'Jumlah melebihi stok tersedia (' . $produk['stock'] . ').';
    } elseif (!empty($selected_ids) && $addon_category_id <= 0) {
        $msg_error = 'Pilihan tambahan tidak tersedia.';
    } else {
        if (!empty($selected_ids)) {
            $placeholders = implode(',', array_fill(0, count($selected_ids), '?'));
            $addon_check = $pdo->prepare("SELECT id, name, price, stock FROM products WHERE category_id = ? AND is_active = 1 AND id IN ($placeholders)");
            $addon_check->execute(array_merge([$addon_category_id], $selected_ids));
            foreach ($addon_check->fetchAll() as $addon) {
                if ((int) $addon['stock'] < $qty) {
                    $msg_error = 'Stok tambahan "' . $addon['name'] . '" tidak cukup.';
                    break;
                }
                $selected_addons[(int) $addon['id']] = 1;
            }

            if ($msg_error === '' && count($selected_addons) !== count($selected_ids)) {
                $msg_error = 'Salah satu pilihan tambahan tidak valid.';
            }
        }

        if ($msg_error === '') {
            ksort($selected_addons);
            try {
                $pdo->beginTransaction();
                $cart_rows_stmt = $pdo->prepare("SELECT id, quantity FROM cart WHERE user_id = ? AND product_id = ? ORDER BY id ASC");
                $cart_rows_stmt->execute([$user_id, $product_id]);
                $matching_cart = null;

                foreach ($cart_rows_stmt->fetchAll() as $cart_row) {
                    $existing_addons_stmt = $pdo->prepare("SELECT addon_product_id, quantity FROM cart_addons WHERE cart_id = ? ORDER BY addon_product_id ASC");
                    $existing_addons_stmt->execute([$cart_row['id']]);
                    $existing_addons = [];
                    foreach ($existing_addons_stmt->fetchAll() as $existing_addon) {
                        $existing_addons[(int) $existing_addon['addon_product_id']] = (int) $existing_addon['quantity'];
                    }
                    ksort($existing_addons);

                    if ($existing_addons === $selected_addons) {
                        $matching_cart = $cart_row;
                        break;
                    }
                }

                if ($matching_cart) {
                    $new_qty = (int) $matching_cart['quantity'] + $qty;
                    if ($new_qty > (int) $produk['stock']) {
                        throw new Exception('Jumlah melebihi stok menu yang tersedia.');
                    }
                    foreach (array_keys($selected_addons) as $addon_id) {
                        $stock_stmt = $pdo->prepare("SELECT stock, name FROM products WHERE id = ? FOR UPDATE");
                        $stock_stmt->execute([$addon_id]);
                        $addon_stock = $stock_stmt->fetch();
                        if (!$addon_stock || (int) $addon_stock['stock'] < $new_qty) {
                            throw new Exception('Stok tambahan "' . ($addon_stock['name'] ?? 'menu') . '" tidak cukup.');
                        }
                    }
                    $pdo->prepare("UPDATE cart SET quantity = ? WHERE id = ?")
                        ->execute([$new_qty, $matching_cart['id']]);
                } else {
                    $pdo->prepare("INSERT INTO cart (user_id, product_id, quantity) VALUES (?, ?, ?)")
                        ->execute([$user_id, $product_id, $qty]);
                    $cart_id = (int) $pdo->lastInsertId();
                    $insert_addon = $pdo->prepare("INSERT INTO cart_addons (cart_id, addon_product_id, quantity) VALUES (?, ?, 1)");
                    foreach (array_keys($selected_addons) as $addon_id) {
                        $insert_addon->execute([$cart_id, $addon_id]);
                    }
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $msg_error = $e->getMessage();
            }
        }

        if ($msg_error !== '') {
            if ($is_ajax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'error' => $msg_error]);
                exit;
            }
        } else {
        // Response untuk AJAX
        if ($is_ajax) {
            header('Content-Type: application/json');
            echo json_encode([
                'success' => true,
                'cart_total' => cart_count($pdo),
                'message' => 'Produk ditambahkan ke keranjang',
            ]);
            exit;
        }

        if ($is_buy_now) {
            header('Location: checkout.php');
        } else {
            $_SESSION['flash_cart'] = 'Produk ditambahkan ke keranjang.';
            header('Location: cart.php');
        }
        exit;
        }
    }

    // Error di AJAX
    if ($is_ajax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => $msg_error]);
        exit;
    }
}

// Helper gambar
function find_product_image($filename) {
    if (empty($filename)) return null;
    if (file_exists(__DIR__ . '/uploads/products/' . $filename)) return 'uploads/products/' . $filename;
    if (file_exists(__DIR__ . '/gam/' . $filename)) return 'gam/' . $filename;
    return null;
}

$img_path = find_product_image($produk['image']);
if (!$img_path) {
    $img_path = 'https://via.placeholder.com/600x600/edf1ed/214b3b?text=' . urlencode($produk['name']);
}

$stmt = $pdo->prepare("
    SELECT r.*, u.name AS user_name, u.image AS user_image
    FROM reviews r
    LEFT JOIN users u ON u.id = r.user_id
    WHERE r.product_id = ? AND r.is_approved = 1
    ORDER BY r.created_at DESC
    LIMIT 5
");
$stmt->execute([$product_id]);
$reviews = $stmt->fetchAll();

$stmt = $pdo->prepare("SELECT AVG(rating) AS avg_rating, COUNT(*) AS total FROM reviews WHERE product_id = ? AND is_approved = 1");
$stmt->execute([$product_id]);
$rating_data = $stmt->fetch();
$avg_rating = round((float) ($rating_data['avg_rating'] ?? 0), 1);
$total_review = (int) ($rating_data['total'] ?? 0);

$produk_terkait = [];
if (!empty($produk['category_id'])) {
    $stmt = $pdo->prepare("
        SELECT p.*, c.name AS category_name
        FROM products p
        LEFT JOIN categories c ON c.id = p.category_id
        WHERE p.category_id = ? AND p.id <> ? AND p.is_active = 1 AND c.slug <> 'tambahan-extra-topping' AND LOWER(c.name) NOT IN ('tambahan', 'tambahan / extra topping')
        ORDER BY RAND()
        LIMIT 4
    ");
    $stmt->execute([$produk['category_id'], $product_id]);
    $produk_terkait = $stmt->fetchAll();
}

if (count($produk_terkait) < 4) {
    $exclude_ids = array_merge([$product_id], array_column($produk_terkait, 'id'));
    $placeholders = implode(',', array_fill(0, count($exclude_ids), '?'));
    $stmt = $pdo->prepare("
        SELECT p.*, c.name AS category_name
        FROM products p
        LEFT JOIN categories c ON c.id = p.category_id
        WHERE p.id NOT IN ($placeholders) AND p.is_active = 1 AND (c.slug IS NULL OR (c.slug <> 'tambahan-extra-topping' AND LOWER(c.name) NOT IN ('tambahan', 'tambahan / extra topping')))
        ORDER BY RAND()
        LIMIT " . (4 - count($produk_terkait)) . "
    ");
    $stmt->execute($exclude_ids);
    $produk_terkait = array_merge($produk_terkait, $stmt->fetchAll());
}

$cart_total = cart_count($pdo);

$stmt = $pdo->prepare("SELECT COUNT(*) FROM orders WHERE user_id = ? AND status NOT IN ('completed','cancelled')");
$stmt->execute([$user_id]);
$notif_total = (int) $stmt->fetchColumn();

$stmt = $pdo->prepare("SELECT id, order_code, status, delivery_method, created_at FROM orders WHERE user_id = ? AND status NOT IN ('completed','cancelled') ORDER BY created_at DESC LIMIT 5");
$stmt->execute([$user_id]);
$notif_items = $stmt->fetchAll();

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
<title><?= e($produk['name']) ?> - BGBH</title>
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

/* ============ DETAIL ============ */
.detail-section{width:min(1400px,calc(100% - 55px));margin:auto;padding:35px 0 60px}
.detail-grid{display:grid;grid-template-columns:0.8fr 1.2fr;gap:40px;align-items:start}

.detail-image-box{background:#fff;border-radius:18px;border:1px solid var(--border);overflow:hidden;box-shadow:0 10px 30px rgba(0,0,0,.05);position:sticky;top:100px;max-width:420px;margin:0 auto;width:100%;position:sticky}
.detail-image-box img{width:100%;height:auto;display:block;aspect-ratio:1/1;object-fit:cover}

.detail-info{padding-top:8px}
.detail-cat{display:inline-block;padding:5px 14px;background:var(--green-light);color:var(--green);border-radius:20px;font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:.7px;margin-bottom:14px}
.detail-name{font-family:var(--serif);font-size:clamp(24px,2.5vw,34px);line-height:1.15;color:var(--text);margin-bottom:12px}
.detail-rating{display:flex;align-items:center;gap:10px;margin-bottom:18px;font-size:13px}
.detail-rating .stars{color:#f0b429;font-size:18px;letter-spacing:2px}
.detail-rating .stars .off{color:#ddd}
.detail-rating .info{color:var(--muted)}
.detail-price{font-family:var(--serif);font-size:34px;font-weight:700;color:var(--green);margin-bottom:6px}
.detail-stock{font-size:13px;color:var(--muted);margin-bottom:22px}
.detail-stock strong{color:var(--text)}
.detail-stock .low{color:#c73c2f;font-weight:700}

.detail-divider{height:1px;background:var(--border);margin:22px 0}

.detail-desc-title{font-family:var(--serif);font-size:18px;color:var(--green);margin-bottom:10px}
.detail-desc{font-size:14.5px;line-height:1.8;color:#555;white-space:pre-line}
.addon-section{margin:24px 0 10px;padding:18px;background:#fff;border:1px solid var(--border);border-radius:12px}
.addon-title{font-size:14px;font-weight:700;color:var(--text);margin-bottom:4px}
.addon-hint{font-size:12px;color:var(--muted);margin-bottom:12px}
.addon-options{display:grid;gap:8px}
.addon-option{display:flex;align-items:center;gap:10px;padding:11px 12px;border:1px solid var(--border);border-radius:9px;cursor:pointer}
.addon-option:has(input:checked){border-color:var(--green);background:var(--green-light)}
.addon-option input{width:17px;height:17px;accent-color:var(--green)}
.addon-option-info{display:flex;justify-content:space-between;align-items:center;gap:12px;flex:1;min-width:0}
.addon-option-name{font-size:13px;font-weight:600}
.addon-option-price{font-size:12.5px;color:var(--green);font-weight:700;white-space:nowrap}
.addon-option-stock{font-size:11px;color:var(--muted)}

.qty-row{display:flex;align-items:center;gap:14px;margin:22px 0}
.qty-label{font-size:13px;font-weight:600;color:var(--text)}
.qty-control{display:flex;align-items:center;border:1px solid var(--border);border-radius:10px;overflow:hidden;background:#fff}
.qty-btn{width:40px;height:42px;border:none;background:transparent;font-size:20px;font-weight:700;color:var(--green);cursor:pointer;transition:.2s;display:grid;place-items:center}
.qty-btn:hover{background:var(--green-light)}
.qty-btn:disabled{color:#ccc;cursor:not-allowed}
.qty-input{width:60px;height:42px;text-align:center;border:none;outline:none;font-size:15px;font-weight:700;color:var(--text);background:transparent}

.action-row{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.btn{min-height:50px;padding:0 18px;display:inline-flex;align-items:center;justify-content:center;gap:8px;border-radius:11px;font-size:14px;font-weight:700;transition:.25s;border:none;cursor:pointer;font-family:inherit;width:100%}
.btn-cart{background:#fff;color:var(--green);border:1.5px solid var(--green)}
.btn-cart:hover{background:var(--green-light);transform:translateY(-2px)}
.btn-cart.loading{opacity:.7;pointer-events:none}
.btn-buy{background:var(--green);color:#fff}
.btn-buy:hover{background:var(--green-dark);transform:translateY(-2px);box-shadow:0 10px 25px rgba(33,75,59,.25)}
.btn:disabled{background:#c9d1c9;border-color:#c9d1c9;color:#fff;cursor:not-allowed;transform:none;box-shadow:none}

/* REVIEWS */
.reviews-section{margin-top:60px}
.section-title{margin-bottom:22px}
.section-title h2{font-family:var(--serif);color:var(--green);font-size:28px}
.section-title p{color:var(--muted);font-size:14px;margin-top:5px}

.review-summary{background:#fff;border:1px solid var(--border);border-radius:15px;padding:22px;display:flex;align-items:center;gap:22px;margin-bottom:22px;flex-wrap:wrap}
.review-big{font-family:var(--serif);font-size:52px;font-weight:700;color:var(--green);line-height:1}
.review-stars-big{color:#f0b429;font-size:22px;letter-spacing:2px}
.review-total{color:var(--muted);font-size:13px;margin-top:5px}

.review-list{display:grid;gap:14px}
.review-card{background:#fff;border-radius:15px;border:1px solid var(--border);padding:20px}
.review-head{display:flex;align-items:center;gap:12px;margin-bottom:12px}
.review-avatar{width:44px;height:44px;border-radius:50%;background:var(--green-light);display:grid;place-items:center;color:var(--green);font-weight:700;font-size:16px;overflow:hidden;flex-shrink:0}
.review-avatar img{width:100%;height:100%;object-fit:cover}
.review-meta{flex:1;line-height:1.3}
.review-meta strong{font-size:14px;color:var(--text);display:block}
.review-meta small{font-size:11.5px;color:var(--muted);margin-top:2px;display:block}
.review-rating{color:#f0b429;font-size:14px;letter-spacing:1px;margin-bottom:6px}
.review-rating .off{color:#ddd}
.review-text{color:#555;font-size:13.5px;line-height:1.7}
.review-tag-list{display:flex;flex-wrap:wrap;gap:6px;margin-top:10px}
.review-tag{padding:5px 9px;border-radius:20px;background:#fff1f1;color:#8f1010;font-size:11px;font-weight:600}
.review-media-list{display:grid;grid-template-columns:repeat(auto-fill,minmax(120px,1fr));gap:9px;margin-top:12px}
.review-media-list img,.review-media-list video{display:block;width:100%;aspect-ratio:1;object-fit:cover;border-radius:9px;background:#f1f1f1}

.related-section{margin-top:60px}
.related-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:20px}
.related-card{background:#fff;border-radius:15px;overflow:hidden;border:1px solid var(--border);transition:.25s;display:block}
.related-card:hover{transform:translateY(-5px);box-shadow:0 15px 30px rgba(32,55,42,.12)}
.related-img{height:180px;background:#edf1ed;overflow:hidden}
.related-img img{width:100%;height:100%;object-fit:cover;transition:.4s}
.related-card:hover .related-img img{transform:scale(1.05)}
.related-info{padding:14px}
.related-cat{font-size:10.5px;color:#789082;text-transform:uppercase;font-weight:700;letter-spacing:.6px;margin-bottom:4px}
.related-name{font-family:var(--serif);font-size:15px;color:var(--text);margin-bottom:7px;line-height:1.3;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.related-price{color:var(--green);font-size:14.5px;font-weight:700}

/* ============ ANIMASI FLY TO CART ============ */
.fly-img{
    position:fixed;
    z-index:9999;
    pointer-events:none;
    border-radius:16px;
    object-fit:cover;
    box-shadow:0 15px 40px rgba(0,0,0,.3);
    transition:all .85s cubic-bezier(.5,-0.3,.7,1);
}

/* Toast notifikasi */
.toast{
    position:fixed;
    bottom:30px;
    right:30px;
    z-index:10000;
    display:flex;
    align-items:center;
    gap:12px;
    padding:14px 20px;
    background:var(--green);
    color:#fff;
    border-radius:12px;
    font-size:13.5px;
    font-weight:600;
    box-shadow:0 15px 40px rgba(0,0,0,.3);
    opacity:0;
    transform:translateY(20px);
    pointer-events:none;
    transition:.4s cubic-bezier(.4,0,.2,1);
}
.toast.show{opacity:1;transform:translateY(0)}
.toast.error{background:var(--red)}
.toast svg{width:20px;height:20px;flex-shrink:0}
.toast-icon{display:grid;place-items:center;width:26px;height:26px;background:rgba(255,255,255,.2);border-radius:50%}

/* Cart icon pulse */
.icon-button.pulse{animation:pulse .4s ease}
@keyframes pulse{
    0%{transform:scale(1)}
    40%{transform:scale(1.35)}
    100%{transform:scale(1)}
}

/* Badge pop */
.badge.pop{animation:badgePop .4s ease}
@keyframes badgePop{
    0%{transform:scale(1)}
    50%{transform:scale(1.5)}
    100%{transform:scale(1)}
}

@media(max-width:900px){
    .detail-grid{grid-template-columns:1fr;gap:28px}
    .detail-image-box{position:static;max-width:100%}
}
@media(max-width:700px){
    .header-inner,.detail-section,.alert{width:calc(100% - 25px)}
    .header{height:70px}
    .brand{gap:7px;max-width:55%;font-size:12px;white-space:normal;line-height:1.15}
    .brand-logo{width:38px;height:38px;flex-basis:38px}
    .brand-name{white-space:normal;display:-webkit-box;-webkit-box-orient:vertical;-webkit-line-clamp:2;line-clamp:2}
    .profile-text,.arrow{display:none}
    .avatar{width:39px;height:39px;font-size:16px}
    .detail-name{font-size:24px}
    .detail-price{font-size:28px}
    .btn{font-size:13px;min-height:46px;padding:0 14px}
    .related-grid{grid-template-columns:repeat(2,1fr);gap:12px}
    .related-img{height:140px}
    .related-info{padding:11px}
    .related-name{font-size:13px}
    .related-price{font-size:13px}
    .toast{bottom:18px;right:18px;left:18px}
}
@media(max-width:480px){
    .related-grid{grid-template-columns:1fr}
    .action-row{grid-template-columns:1fr}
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
            <a href="cart.php" class="icon-button" id="cartIcon" title="Keranjang">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="9" cy="20" r="1"></circle><circle cx="19" cy="20" r="1"></circle>
                    <path d="M3 4h2l2.5 11h11L21 7H6"></path>
                </svg>
                <span class="badge" id="cartBadge" style="<?= $cart_total > 0 ? '' : 'display:none' ?>"><?= $cart_total ?></span>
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

<section class="detail-section">
    <div class="detail-grid">

        <div class="detail-image-box">
            <img id="productImage" src="<?= e($img_path) ?>?v=<?= time() ?>" alt="<?= e($produk['name']) ?>">
        </div>

        <div class="detail-info">
            <div class="detail-cat"><?= e($produk['category_name'] ?? 'Umum') ?></div>
            <h1 class="detail-name"><?= e($produk['name']) ?></h1>

            <div class="detail-rating">
                <?php if ($total_review > 0): ?>
                    <div class="stars">
                        <?php for ($i = 1; $i <= 5; $i++): ?>
                            <span class="<?= $i <= round($avg_rating) ? '' : 'off' ?>">★</span>
                        <?php endfor; ?>
                    </div>
                    <span class="info"><strong><?= $avg_rating ?></strong> · <?= $total_review ?> ulasan</span>
                <?php else: ?>
                    <span class="info">Belum ada ulasan</span>
                <?php endif; ?>
            </div>

            <div class="detail-price"><?= rupiah($produk['price']) ?></div>

            <div class="detail-stock">
                Stok tersedia: 
                <strong class="<?= $produk['stock'] <= $produk['low_stock_threshold'] ? 'low' : '' ?>">
                    <?= (int)$produk['stock'] ?> pcs
                </strong>
                <?php if ($produk['stock'] <= 0): ?>
                    <span style="color:#c73c2f;font-weight:700">· Stok habis</span>
                <?php endif; ?>
            </div>

            <div class="detail-divider"></div>

            <div class="detail-desc-title">Deskripsi Produk</div>
            <div class="detail-desc"><?= nl2br(e($produk['description'] ?? 'Tidak ada deskripsi.')) ?></div>

            <div class="detail-divider"></div>

            <?php if ($produk['stock'] > 0): ?>
                <form method="post" id="cartForm">
                    <?php if (!empty($addon_options)): ?>
                        <div class="addon-section">
                            <div class="addon-title">Tambahan Menu <span style="font-weight:400;color:var(--muted)">(Opsional)</span></div>
                            <div class="addon-hint">Pilih tambahan yang diinginkan. Jumlah mengikuti jumlah menu.</div>
                            <div class="addon-options">
                                <?php foreach ($addon_options as $addon): ?>
                                    <label class="addon-option">
                                        <input type="checkbox" name="addons[]" value="<?= (int) $addon['id'] ?>">
                                        <span class="addon-option-info">
                                            <span>
                                                <span class="addon-option-name"><?= e($addon['name']) ?></span><br>
                                                <span class="addon-option-stock">Stok tersedia <?= (int) $addon['stock'] ?> pcs</span>
                                            </span>
                                            <span class="addon-option-price">+ <?= rupiah($addon['price']) ?></span>
                                        </span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>

                    <div class="qty-row">
                        <span class="qty-label">Jumlah:</span>
                        <div class="qty-control">
                            <button type="button" class="qty-btn" onclick="changeQty(-1)" id="btnMinus">−</button>
                            <input type="number" name="quantity" id="qtyInput" class="qty-input" value="1" min="1" max="<?= (int)$produk['stock'] ?>" readonly>
                            <button type="button" class="qty-btn" onclick="changeQty(1)" id="btnPlus">+</button>
                        </div>
                    </div>

                    <div class="action-row">
                        <button type="button" id="btnAddToCart" class="btn btn-cart">
                            <svg class="svg-icon" viewBox="0 0 24 24" style="width:16px;height:16px">
                                <circle cx="9" cy="20" r="1"></circle><circle cx="19" cy="20" r="1"></circle>
                                <path d="M3 4h2l2.5 11h11L21 7H6"></path>
                            </svg>
                            Tambah ke Keranjang
                        </button>
                        <button type="submit" name="action" value="buy_now" class="btn btn-buy">
                            <svg class="svg-icon" viewBox="0 0 24 24" style="width:16px;height:16px">
                                <path d="M13 2 3 14h9l-1 8 10-12h-9l1-8z"></path>
                            </svg>
                            Beli Sekarang
                        </button>
                    </div>
                </form>
            <?php else: ?>
                <div class="action-row">
                    <button class="btn btn-cart" disabled>Stok Habis</button>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="reviews-section">
        <div class="section-title">
            <h2>Ulasan Pembeli</h2>
            <p>Pendapat dari pelanggan yang sudah membeli produk ini.</p>
        </div>

        <?php if ($total_review > 0): ?>
            <div class="review-summary">
                <div style="text-align:center">
                    <div class="review-big"><?= $avg_rating ?></div>
                    <div class="review-stars-big">
                        <?php for ($i = 1; $i <= 5; $i++): ?>
                            <span class="<?= $i <= round($avg_rating) ? '' : 'off' ?>" style="<?= $i > round($avg_rating) ? 'color:#ddd' : '' ?>">★</span>
                        <?php endfor; ?>
                    </div>
                    <div class="review-total"><?= $total_review ?> ulasan</div>
                </div>
                <div style="flex:1;min-width:200px;color:var(--muted);font-size:13.5px;line-height:1.7">
                    Ulasan yang ditampilkan sudah melalui moderasi admin. Terima kasih untuk pelanggan yang sudah memberikan feedback!
                </div>
            </div>
        <?php endif; ?>

        <?php if (empty($reviews)): ?>
            <div style="background:#fff;border:1px dashed var(--border);border-radius:15px;padding:50px 20px;text-align:center;color:var(--muted);font-size:13.5px">
                <strong style="display:block;color:var(--text);font-size:16px;margin-bottom:6px;font-family:var(--serif)">Belum ada ulasan</strong>
                Jadilah yang pertama memberi ulasan setelah membeli produk ini.
            </div>
        <?php else: ?>
            <div class="review-list">
                <?php foreach ($reviews as $rv): ?>
                    <?php
                        $user_img = null;
                        if (!empty($rv['user_image']) && file_exists(__DIR__ . '/uploads/avatars/' . $rv['user_image'])) {
                            $user_img = 'uploads/avatars/' . $rv['user_image'];
                        }
                        $initial = strtoupper(substr($rv['name'] ?? $rv['user_name'] ?? 'U', 0, 1));
                        $review_tags = json_decode($rv['tags_json'] ?? '[]', true) ?: [];
                        $review_media = json_decode($rv['media_json'] ?? '[]', true) ?: [];
                    ?>
                    <div class="review-card">
                        <div class="review-head">
                            <div class="review-avatar">
                                <?php if ($user_img): ?>
                                    <img src="<?= e($user_img) ?>" alt="">
                                <?php else: ?>
                                    <?= e($initial) ?>
                                <?php endif; ?>
                            </div>
                            <div class="review-meta">
                                <strong><?= e($rv['user_name'] ?? $rv['name'] ?? 'Pelanggan') ?></strong>
                                <small><?= date('d M Y', strtotime($rv['created_at'])) ?></small>
                            </div>
                        </div>
                        <div class="review-rating">
                            <?php for ($i = 1; $i <= 5; $i++): ?>
                                <span class="<?= $i <= $rv['rating'] ? '' : 'off' ?>">★</span>
                            <?php endfor; ?>
                        </div>
                        <div class="review-text"><?= nl2br(e($rv['message'])) ?></div>
                        <?php if (!empty($review_tags)): ?>
                            <div class="review-tag-list">
                                <?php foreach ($review_tags as $tag): ?>
                                    <span class="review-tag"><?= e($tag) ?></span>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($review_media)): ?>
                            <div class="review-media-list">
                                <?php foreach ($review_media as $media): ?>
                                    <?php if (!empty($media['path']) && is_file(__DIR__ . '/' . $media['path'])): ?>
                                        <?php if (($media['type'] ?? '') === 'video'): ?>
                                            <video controls preload="metadata" src="<?= e($media['path']) ?>"></video>
                                        <?php else: ?>
                                            <a href="<?= e($media['path']) ?>" target="_blank" rel="noopener"><img src="<?= e($media['path']) ?>" alt="Foto ulasan"></a>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <?php if (!empty($produk_terkait)): ?>
        <div class="related-section">
            <div class="section-title">
                <h2>Produk Lainnya</h2>
                <p>Mungkin Anda juga suka produk-produk ini.</p>
            </div>

            <div class="related-grid">
                <?php foreach ($produk_terkait as $rt): ?>
                    <?php
                        $rt_img = find_product_image($rt['image']);
                        if (!$rt_img) $rt_img = 'https://via.placeholder.com/300x300/edf1ed/214b3b?text=' . urlencode($rt['name']);
                    ?>
                    <a href="detail.php?id=<?= (int)$rt['id'] ?>" class="related-card">
                        <div class="related-img">
                            <img src="<?= e($rt_img) ?>" alt="<?= e($rt['name']) ?>">
                        </div>
                        <div class="related-info">
                            <div class="related-cat"><?= e($rt['category_name'] ?? 'Umum') ?></div>
                            <div class="related-name"><?= e($rt['name']) ?></div>
                            <div class="related-price"><?= rupiah($rt['price']) ?></div>
                        </div>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

</section>

<!-- TOAST -->
<div class="toast" id="toast">
    <div class="toast-icon" id="toastIcon">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
            <polyline points="20 6 9 17 4 12"></polyline>
        </svg>
    </div>
    <span id="toastMsg">Produk ditambahkan ke keranjang</span>
</div>

<script>
/* ============ NOTIFIKASI DROPDOWN ============ */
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

/* ============ QTY CONTROL ============ */
const qtyInput = document.getElementById('qtyInput');
const btnMinus = document.getElementById('btnMinus');
const btnPlus = document.getElementById('btnPlus');
const maxStock = <?= (int)$produk['stock'] ?>;

function changeQty(delta) {
    if (!qtyInput) return;
    let val = parseInt(qtyInput.value) || 1;
    val += delta;
    if (val < 1) val = 1;
    if (val > maxStock) val = maxStock;
    qtyInput.value = val;
    updateQtyButtons();
}

function updateQtyButtons() {
    if (!qtyInput) return;
    const val = parseInt(qtyInput.value);
    if (btnMinus) btnMinus.disabled = val <= 1;
    if (btnPlus) btnPlus.disabled = val >= maxStock;
}

if (qtyInput) updateQtyButtons();

/* ============ FLY TO CART ANIMATION ============ */
function flyToCart() {
    const img = document.getElementById('productImage');
    const cartIcon = document.getElementById('cartIcon');
    if (!img || !cartIcon) return;

    const imgRect = img.getBoundingClientRect();
    const cartRect = cartIcon.getBoundingClientRect();

    // Clone gambar
    const clone = img.cloneNode();
    clone.className = 'fly-img';
    clone.style.top = imgRect.top + 'px';
    clone.style.left = imgRect.left + 'px';
    clone.style.width = imgRect.width + 'px';
    clone.style.height = imgRect.height + 'px';
    clone.style.borderRadius = '18px';
    clone.style.opacity = '1';

    document.body.appendChild(clone);

    // Trigger animasi di frame berikutnya
    requestAnimationFrame(() => {
        requestAnimationFrame(() => {
            clone.style.top = (cartRect.top + cartRect.height / 2 - 12) + 'px';
            clone.style.left = (cartRect.left + cartRect.width / 2 - 12) + 'px';
            clone.style.width = '24px';
            clone.style.height = '24px';
            clone.style.borderRadius = '50%';
            clone.style.opacity = '0.4';
        });
    });

    // Hapus clone setelah selesai + pulse icon
    setTimeout(() => {
        clone.style.opacity = '0';
        setTimeout(() => clone.remove(), 300);
    }, 850);
}

/* ============ TOAST ============ */
let toastTimer = null;
function showToast(message, type = 'success') {
    const toast = document.getElementById('toast');
    const toastMsg = document.getElementById('toastMsg');
    const toastIcon = document.getElementById('toastIcon');

    toastMsg.textContent = message;
    toast.classList.toggle('error', type === 'error');

    if (type === 'error') {
        toastIcon.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>';
    } else {
        toastIcon.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"></polyline></svg>';
    }

    toast.classList.add('show');

    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => {
        toast.classList.remove('show');
    }, 2500);
}

/* ============ ADD TO CART (AJAX) ============ */
const btnAdd = document.getElementById('btnAddToCart');
if (btnAdd) {
    btnAdd.addEventListener('click', async function() {
        const qty = parseInt(document.getElementById('qtyInput').value) || 1;

        // Loading state
        btnAdd.classList.add('loading');
        const originalHtml = btnAdd.innerHTML;
        btnAdd.innerHTML = '<svg class="svg-icon" viewBox="0 0 24 24" style="width:16px;height:16px;animation:spin 1s linear infinite"><circle cx="12" cy="12" r="10" stroke-opacity=".25"></circle><path d="M12 2a10 10 0 0 1 10 10" stroke-linecap="round"></path></svg> Menambahkan...';

        // Animasi fly
        flyToCart();

        try {
            const formData = new FormData();
            formData.append('action', 'add_to_cart');
            formData.append('quantity', qty);
            document.querySelectorAll('input[name="addons[]"]:checked').forEach((addon) => {
                formData.append('addons[]', addon.value);
            });

            const res = await fetch('detail.php?id=<?= $product_id ?>', {
                method: 'POST',
                body: formData,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });
            const data = await res.json();

            if (data.success) {
                // Update badge keranjang
                const badge = document.getElementById('cartBadge');
                if (badge) {
                    badge.textContent = data.cart_total;
                    badge.style.display = '';
                    badge.classList.remove('pop');
                    void badge.offsetWidth;
                    badge.classList.add('pop');
                } else {
                    // Kalau badge belum ada, buat baru
                    const cartIcon = document.getElementById('cartIcon');
                    const newBadge = document.createElement('span');
                    newBadge.id = 'cartBadge';
                    newBadge.className = 'badge pop';
                    newBadge.textContent = data.cart_total;
                    cartIcon.appendChild(newBadge);
                }

                // Pulse ikon keranjang
                const cartIcon = document.getElementById('cartIcon');
                cartIcon.classList.remove('pulse');
                void cartIcon.offsetWidth;
                cartIcon.classList.add('pulse');

                showToast(data.message || 'Berhasil ditambahkan ke keranjang');

                // Reset quantity ke 1
                document.getElementById('qtyInput').value = 1;
                updateQtyButtons();
            } else {
                showToast(data.error || 'Gagal menambahkan', 'error');
            }
        } catch (err) {
            console.error(err);
            showToast('Terjadi kesalahan, coba lagi', 'error');
        } finally {
            btnAdd.classList.remove('loading');
            btnAdd.innerHTML = originalHtml;
        }
    });
}

/* Spin keyframe untuk loading */
const styleSpin = document.createElement('style');
styleSpin.textContent = '@keyframes spin{to{transform:rotate(360deg)}}';
document.head.appendChild(styleSpin);
</script>

</body>
</html>