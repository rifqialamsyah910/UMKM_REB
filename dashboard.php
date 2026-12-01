<?php
require_once __DIR__ . '/config/koneksi.php';

if (!is_logged_in()) { header('Location: login.php'); exit; }
if (is_admin()) { header('Location: admin/dashboard.php'); exit; }
ensure_addon_tables($pdo);

$user_id = (int) $_SESSION['user_id'];
$msg_success = '';
$msg_error   = '';
$review_tag_options = ['Rasa enak', 'Porsi pas', 'Kemasan bagus', 'Kebersihan', 'Harga sesuai', 'Pelayanan ramah'];

// =========================================================
// HANDLE POST ACTIONS
// =========================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $redirect_tab = $_POST['redirect_tab'] ?? 'profil';

    if ($action === 'update_profile') {
        $name    = trim($_POST['name'] ?? '');
        $email   = trim($_POST['email'] ?? '');
        $phone   = trim($_POST['phone'] ?? '');
        $address = trim($_POST['address'] ?? '');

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
                $pdo->prepare("UPDATE users SET name=?, email=?, phone=?, address=? WHERE id=?")
                    ->execute([$name, $email, $phone, $address, $user_id]);
                $_SESSION['name'] = $name;
                $_SESSION['email'] = $email;
                $msg_success = 'Profil berhasil diperbarui.';
            }
        }
    }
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
                $dir = __DIR__ . '/uploads/avatars';
                if (!is_dir($dir)) @mkdir($dir, 0755, true);
                $new_name = 'u' . $user_id . '_' . time() . '.' . $ext;
                $target = $dir . '/' . $new_name;

                if (move_uploaded_file($file['tmp_name'], $target)) {
                    $stmt = $pdo->prepare("SELECT image FROM users WHERE id = ?");
                    $stmt->execute([$user_id]);
                    $old_img = $stmt->fetchColumn();
                    if ($old_img && file_exists($dir . '/' . $old_img)) @unlink($dir . '/' . $old_img);
                    $pdo->prepare("UPDATE users SET image = ? WHERE id = ?")->execute([$new_name, $user_id]);
                    $msg_success = 'Foto profil berhasil diperbarui.';
                } else {
                    $msg_error = 'Gagal menyimpan foto. Cek permission folder.';
                }
            }
        }
    }
    elseif ($action === 'delete_avatar') {
        $stmt = $pdo->prepare("SELECT image FROM users WHERE id = ?");
        $stmt->execute([$user_id]);
        $old_img = $stmt->fetchColumn();
        if ($old_img) {
            $path = __DIR__ . '/uploads/avatars/' . $old_img;
            if (file_exists($path)) @unlink($path);
        }
        $pdo->prepare("UPDATE users SET image = NULL WHERE id = ?")->execute([$user_id]);
        $msg_success = 'Foto profil dihapus.';
    }
    elseif ($action === 'cancel_order') {
        $order_id = (int) ($_POST['order_id'] ?? 0);
        $stmt = $pdo->prepare("SELECT * FROM orders WHERE id = ? AND user_id = ? LIMIT 1");
        $stmt->execute([$order_id, $user_id]);
        $order = $stmt->fetch();

        if (!$order) { $msg_error = 'Pesanan tidak ditemukan.'; }
        elseif (!in_array($order['status'], ['pending', 'confirmed'])) { $msg_error = 'Pesanan tidak dapat dibatalkan pada status ini.'; }
        else {
            $pdo->beginTransaction();
            try {
                $pdo->prepare("UPDATE orders SET status = 'cancelled' WHERE id = ?")->execute([$order_id]);
                $items = $pdo->prepare("SELECT product_id, quantity FROM order_items WHERE order_id = ?");
                $items->execute([$order_id]);
                foreach ($items->fetchAll() as $it) {
                    $pdo->prepare("UPDATE products SET stock = stock + ? WHERE id = ?")->execute([$it['quantity'], $it['product_id']]);
                    $cur = $pdo->prepare("SELECT stock FROM products WHERE id = ?");
                    $cur->execute([$it['product_id']]);
                    $stock_after = (int) $cur->fetchColumn();
                    $pdo->prepare("INSERT INTO stock_history (product_id, change_type, quantity, stock_after, reference, notes) VALUES (?, 'in', ?, ?, ?, 'Pesanan dibatalkan pembeli')")
                        ->execute([$it['product_id'], $it['quantity'], $stock_after, $order['order_code']]);
                }
                $addons = $pdo->prepare("SELECT oia.addon_product_id, oia.addon_name, oia.quantity FROM order_item_addons oia JOIN order_items oi ON oi.id = oia.order_item_id WHERE oi.order_id = ? AND oia.addon_product_id IS NOT NULL");
                $addons->execute([$order_id]);
                foreach ($addons->fetchAll() as $addon) {
                    $pdo->prepare("UPDATE products SET stock = stock + ? WHERE id = ?")
                        ->execute([$addon['quantity'], $addon['addon_product_id']]);
                    $cur = $pdo->prepare("SELECT stock FROM products WHERE id = ?");
                    $cur->execute([$addon['addon_product_id']]);
                    $stock_after = (int) $cur->fetchColumn();
                    $pdo->prepare("INSERT INTO stock_history (product_id, change_type, quantity, stock_after, reference, notes) VALUES (?, 'in', ?, ?, ?, 'Tambahan pesanan dibatalkan pembeli')")
                        ->execute([$addon['addon_product_id'], $addon['quantity'], $stock_after, $order['order_code']]);
                }
                $pdo->prepare("INSERT INTO notifications (type, reference_id, message) VALUES ('order_status', ?, ?)")
                    ->execute([$order_id, 'Pesanan ' . $order['order_code'] . ' dibatalkan pembeli']);
                $pdo->commit();
                $msg_success = 'Pesanan berhasil dibatalkan & stok dikembalikan.';
            } catch (Exception $e) { $pdo->rollBack(); $msg_error = 'Gagal membatalkan pesanan.'; }
        }
    }
    elseif ($action === 'confirm_received') {
        $order_id = (int) ($_POST['order_id'] ?? 0);
        $stmt = $pdo->prepare("SELECT * FROM orders WHERE id = ? AND user_id = ? LIMIT 1");
        $stmt->execute([$order_id, $user_id]);
        $order = $stmt->fetch();

        if (!$order) { $msg_error = 'Pesanan tidak ditemukan.'; }
        elseif ($order['status'] !== 'shipped') { $msg_error = 'Pesanan belum dikirim.'; }
        elseif ($order['delivery_method'] !== 'delivery') { $msg_error = 'Pesanan pickup harus diselesaikan oleh admin menggunakan PIN pengambilan.'; }
        else {
            $pdo->beginTransaction();
            try {
                $pdo->prepare("UPDATE orders SET status = 'completed' WHERE id = ?")->execute([$order_id]);
                $cek = $pdo->prepare("SELECT id FROM finance_records WHERE order_id = ? AND type = 'income' LIMIT 1");
                $cek->execute([$order_id]);
                if (!$cek->fetch()) {
                    $pdo->prepare("INSERT INTO finance_records (order_id, type, amount, description) VALUES (?, 'income', ?, ?)")
                        ->execute([$order_id, $order['total_amount'], 'Pendapatan pesanan ' . $order['order_code']]);
                }
                $pdo->prepare("INSERT INTO notifications (type, reference_id, message) VALUES ('order_status', ?, ?)")
                    ->execute([$order_id, 'Pesanan ' . $order['order_code'] . ' selesai dikonfirmasi pembeli']);
                $pdo->commit();
                $msg_success = 'Terima kasih! Pesanan dikonfirmasi selesai.';
            } catch (Exception $e) { $pdo->rollBack(); $msg_error = 'Gagal konfirmasi pesanan.'; }
        }
    }
    elseif ($action === 'reorder') {
        $order_id = (int) ($_POST['order_id'] ?? 0);
        $stmt = $pdo->prepare("SELECT oi.id AS order_item_id, oi.product_id, oi.quantity FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE o.id = ? AND o.user_id = ?");
        $stmt->execute([$order_id, $user_id]);
        $items = $stmt->fetchAll();

        if (empty($items)) { $msg_error = 'Tidak ada item yang bisa dipesan ulang.'; }
        else {
            foreach ($items as $it) {
                $order_addons_stmt = $pdo->prepare("SELECT addon_product_id, quantity FROM order_item_addons WHERE order_item_id = ? AND addon_product_id IS NOT NULL ORDER BY addon_product_id ASC");
                $order_addons_stmt->execute([$it['order_item_id']]);
                $ordered_addons = [];
                foreach ($order_addons_stmt->fetchAll() as $addon) {
                    $ordered_addons[(int) $addon['addon_product_id']] = max(1, (int) floor($addon['quantity'] / max(1, (int) $it['quantity'])));
                }

                $cart_rows_stmt = $pdo->prepare("SELECT id, quantity FROM cart WHERE user_id = ? AND product_id = ? ORDER BY id ASC");
                $cart_rows_stmt->execute([$user_id, $it['product_id']]);
                $matching_cart = null;
                foreach ($cart_rows_stmt->fetchAll() as $cart_row) {
                    $cart_addons_stmt = $pdo->prepare("SELECT addon_product_id, quantity FROM cart_addons WHERE cart_id = ? ORDER BY addon_product_id ASC");
                    $cart_addons_stmt->execute([$cart_row['id']]);
                    $cart_addons = [];
                    foreach ($cart_addons_stmt->fetchAll() as $addon) {
                        $cart_addons[(int) $addon['addon_product_id']] = (int) $addon['quantity'];
                    }
                    if ($cart_addons === $ordered_addons) {
                        $matching_cart = $cart_row;
                        break;
                    }
                }

                if ($matching_cart) {
                    $pdo->prepare("UPDATE cart SET quantity = quantity + ? WHERE id = ?")
                        ->execute([$it['quantity'], $matching_cart['id']]);
                } else {
                    $pdo->prepare("INSERT INTO cart (user_id, product_id, quantity) VALUES (?, ?, ?)")
                        ->execute([$user_id, $it['product_id'], $it['quantity']]);
                    $cart_id = (int) $pdo->lastInsertId();
                    $insert_addon = $pdo->prepare("INSERT INTO cart_addons (cart_id, addon_product_id, quantity) VALUES (?, ?, ?)");
                    foreach ($ordered_addons as $addon_id => $addon_quantity) {
                        $insert_addon->execute([$cart_id, $addon_id, $addon_quantity]);
                    }
                }
            }
            $msg_success = 'Semua item dimasukkan ke keranjang.';
            $redirect_tab = 'katalog';
        }
    }
    elseif ($action === 'submit_review') {
        $product_id = (int) ($_POST['product_id'] ?? 0);
        $order_id   = (int) ($_POST['order_id'] ?? 0);
        $rating     = (int) ($_POST['rating'] ?? 5);
        $message    = trim($_POST['message'] ?? '');
        $allowed_review_tags = ['Rasa enak', 'Porsi pas', 'Kemasan bagus', 'Kebersihan', 'Harga sesuai', 'Pelayanan ramah'];
        $submitted_tags = $_POST['review_tags'] ?? [];
        if (!is_array($submitted_tags)) $submitted_tags = [];
        $submitted_tags = array_values(array_unique(array_filter($submitted_tags, 'is_string')));
        $review_tags = array_values(array_intersect($allowed_review_tags, array_unique($submitted_tags)));

        if ($product_id <= 0 || $rating < 1 || $rating > 5 || $message === '') {
            $msg_error = 'Data ulasan tidak lengkap.';
        } else {
            $cek = $pdo->prepare("SELECT oi.id FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE o.user_id = ? AND oi.product_id = ? AND o.status = 'completed' LIMIT 1");
            $cek->execute([$user_id, $product_id]);

            if (!$cek->fetch()) { $msg_error = 'Anda hanya bisa mengulas produk yang sudah dibeli.'; }
            else {
                $existing = $pdo->prepare("SELECT id, media_json FROM reviews WHERE user_id = ? AND product_id = ? LIMIT 1");
                $existing->execute([$user_id, $product_id]);
                $row = $existing->fetch();
                $review_media = $row ? (json_decode($row['media_json'] ?? '[]', true) ?: []) : [];
                $new_media_paths = [];
                $upload_error = '';
                $upload = $_FILES['review_media'] ?? null;

                if ($upload && is_array($upload['name'] ?? null)) {
                    $upload_indexes = [];
                    foreach ($upload['name'] as $index => $filename) {
                        if ($filename !== '' && ($upload['error'][$index] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                            $upload_indexes[] = $index;
                        }
                    }

                    if (count($review_media) + count($upload_indexes) > 4) {
                        $upload_error = 'Maksimal 4 foto/video untuk satu ulasan.';
                    } else {
                        $review_upload_dir = __DIR__ . '/uploads/reviews/';
                        if (!is_dir($review_upload_dir) && !@mkdir($review_upload_dir, 0755, true)) {
                            $upload_error = 'Folder penyimpanan ulasan tidak tersedia.';
                        }

                        $allowed_review_mimes = [
                            'image/jpeg' => 'jpg',
                            'image/png' => 'png',
                            'image/webp' => 'webp',
                            'video/mp4' => 'mp4',
                            'video/webm' => 'webm',
                            'video/quicktime' => 'mov',
                        ];

                        foreach ($upload_indexes as $index) {
                            if ($upload_error !== '') break;
                            $file_error = (int) ($upload['error'][$index] ?? UPLOAD_ERR_NO_FILE);
                            $file_size = (int) ($upload['size'][$index] ?? 0);
                            $temporary_file = $upload['tmp_name'][$index] ?? '';

                            if ($file_error !== UPLOAD_ERR_OK || !is_uploaded_file($temporary_file)) {
                                $upload_error = 'Salah satu file gagal diunggah.';
                                break;
                            }
                            if ($file_size > 25 * 1024 * 1024) {
                                $upload_error = 'Ukuran video maksimal 25 MB dan foto maksimal 8 MB.';
                                break;
                            }

                            $finfo = new finfo(FILEINFO_MIME_TYPE);
                            $mime = $finfo->file($temporary_file);
                            if (!isset($allowed_review_mimes[$mime])) {
                                $upload_error = 'Format yang didukung: JPG, PNG, WEBP, MP4, WEBM, atau MOV.';
                                break;
                            }
                            if (strpos($mime, 'image/') === 0 && $file_size > 8 * 1024 * 1024) {
                                $upload_error = 'Ukuran foto maksimal 8 MB.';
                                break;
                            }

                            try {
                                $random_name = bin2hex(random_bytes(8));
                            } catch (Throwable $e) {
                                $random_name = uniqid('', true);
                            }
                            $stored_name = 'review_' . date('Ymd_His') . '_' . $random_name . '.' . $allowed_review_mimes[$mime];
                            if (!move_uploaded_file($temporary_file, $review_upload_dir . $stored_name)) {
                                $upload_error = 'Gagal menyimpan file ulasan.';
                                break;
                            }

                            $media_entry = [
                                'path' => 'uploads/reviews/' . $stored_name,
                                'type' => strpos($mime, 'video/') === 0 ? 'video' : 'image',
                            ];
                            $review_media[] = $media_entry;
                            $new_media_paths[] = $review_upload_dir . $stored_name;
                        }
                    }
                }

                if ($upload_error !== '') {
                    foreach ($new_media_paths as $new_media_path) {
                        if (is_file($new_media_path)) @unlink($new_media_path);
                    }
                    $msg_error = $upload_error;
                } else {
                    $tags_json = json_encode($review_tags, JSON_UNESCAPED_UNICODE);
                    $media_json = json_encode($review_media, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

                    if ($row) {
                        $pdo->prepare("UPDATE reviews SET rating = ?, message = ?, tags_json = ?, media_json = ?, is_approved = 0 WHERE id = ?")
                            ->execute([$rating, $message, $tags_json, $media_json, $row['id']]);
                        $msg_success = 'Ulasan diperbarui dan dikirim untuk ditinjau ulang.';
                    } else {
                        $pdo->prepare("INSERT INTO reviews (user_id, name, product_id, order_id, rating, message, tags_json, media_json) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                            ->execute([$user_id, $_SESSION['name'], $product_id, $order_id ?: null, $rating, $message, $tags_json, $media_json]);
                        $msg_success = 'Ulasan berhasil dikirim.';
                    }
                }
            }
        }
    }
    elseif ($action === 'delete_review') {
        $review_id = (int) ($_POST['review_id'] ?? 0);
        $pdo->prepare("DELETE FROM reviews WHERE id = ? AND user_id = ?")->execute([$review_id, $user_id]);
        $msg_success = 'Ulasan dihapus.';
    }

    $_SESSION['flash_dashboard'] = ['success' => $msg_success, 'error' => $msg_error];
    header('Location: dashboard.php?tab=' . urlencode($redirect_tab));
    exit;
}

if (!empty($_SESSION['flash_dashboard'])) {
    $msg_success = $_SESSION['flash_dashboard']['success'] ?? '';
    $msg_error   = $_SESSION['flash_dashboard']['error'] ?? '';
    unset($_SESSION['flash_dashboard']);
}

$tab = $_GET['tab'] ?? 'katalog';
if (!in_array($tab, ['katalog','profil','pesanan','ulasan'])) $tab = 'katalog';

$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$user_id]);
$user = $stmt->fetch();
$user_name = $user['name'];
$user_role = 'Pelanggan';
$user_avatar = $user['image'] ?? null;

// =========================================================
// HELPER: Cari path gambar produk di 2 folder
// =========================================================
function find_product_image($filename) {
    if (empty($filename)) return null;
    if (file_exists(__DIR__ . '/uploads/products/' . $filename)) {
        return 'uploads/products/' . $filename;
    }
    if (file_exists(__DIR__ . '/gam/' . $filename)) {
        return 'gam/' . $filename;
    }
    return null;
}

// --- Katalog ---
$kategori_list = $pdo->query("SELECT id, name, slug FROM categories WHERE slug <> 'tambahan-extra-topping' AND LOWER(name) NOT IN ('tambahan', 'tambahan / extra topping') ORDER BY name ASC")->fetchAll();
$kategori_aktif = $_GET['kategori'] ?? 'semua';
$keyword = $_GET['q'] ?? '';

$sql = "SELECT p.*, c.name AS category_name, c.slug AS category_slug FROM products p LEFT JOIN categories c ON p.category_id = c.id WHERE p.is_active = 1 AND (c.slug IS NULL OR (c.slug <> 'tambahan-extra-topping' AND LOWER(c.name) NOT IN ('tambahan', 'tambahan / extra topping')))";
$params = [];
if ($kategori_aktif !== 'semua' && $kategori_aktif !== '') { $sql .= " AND c.slug = ?"; $params[] = $kategori_aktif; }
if ($keyword !== '') { $sql .= " AND p.name LIKE ?"; $params[] = '%' . $keyword . '%'; }
$sql .= " ORDER BY p.created_at DESC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$produk_list = $stmt->fetchAll();
$total_produk_aktif = (int) $pdo->query("SELECT COUNT(*) FROM products p LEFT JOIN categories c ON c.id = p.category_id WHERE p.is_active = 1 AND (c.slug IS NULL OR (c.slug <> 'tambahan-extra-topping' AND LOWER(c.name) NOT IN ('tambahan', 'tambahan / extra topping')))")->fetchColumn();

// --- Pesanan ---
$status_filter = $_GET['status'] ?? 'semua';
$sql_o = "SELECT * FROM orders WHERE user_id = ?";
$params_o = [$user_id];
if ($status_filter !== 'semua') { $sql_o .= " AND status = ?"; $params_o[] = $status_filter; }
$sql_o .= " ORDER BY created_at DESC";
$stmt = $pdo->prepare($sql_o);
$stmt->execute($params_o);
$orders = $stmt->fetchAll();

$order_items_map = [];
$order_item_addons_map = [];
if (!empty($orders)) {
    $ids = array_column($orders, 'id');
    $in = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT * FROM order_items WHERE order_id IN ($in)");
    $stmt->execute($ids);
    $ordered_items = $stmt->fetchAll();
    foreach ($ordered_items as $it) { $order_items_map[$it['order_id']][] = $it; }
    if (!empty($ordered_items)) {
        $order_item_ids = array_column($ordered_items, 'id');
        $item_placeholders = implode(',', array_fill(0, count($order_item_ids), '?'));
        $addon_stmt = $pdo->prepare("SELECT * FROM order_item_addons WHERE order_item_id IN ($item_placeholders) ORDER BY id ASC");
        $addon_stmt->execute($order_item_ids);
        foreach ($addon_stmt->fetchAll() as $addon) {
            $order_item_addons_map[$addon['order_item_id']][] = $addon;
        }
    }
}

// --- Ulasan ---
$stmt = $pdo->prepare("SELECT r.*, p.name AS product_name, p.image AS product_image FROM reviews r LEFT JOIN products p ON p.id = r.product_id WHERE r.user_id = ? ORDER BY r.created_at DESC");
$stmt->execute([$user_id]);
$my_reviews = $stmt->fetchAll();

$stmt = $pdo->prepare("SELECT DISTINCT oi.product_id, p.name AS product_name, p.image AS product_image, MAX(o.id) AS order_id FROM order_items oi JOIN orders o ON o.id = oi.order_id JOIN products p ON p.id = oi.product_id WHERE o.user_id = ? AND o.status = 'completed' AND oi.product_id NOT IN (SELECT product_id FROM reviews WHERE user_id = ?) GROUP BY oi.product_id, p.name, p.image");
$stmt->execute([$user_id, $user_id]);
$can_review = $stmt->fetchAll();

// --- Global ---
$cart_total = cart_count($pdo);
$stmt = $pdo->prepare("SELECT COUNT(*) FROM orders WHERE user_id = ? AND status NOT IN ('completed','cancelled')");
$stmt->execute([$user_id]);
$notif_total = (int) $stmt->fetchColumn();

$stmt = $pdo->prepare("SELECT id, order_code, status, delivery_method, created_at FROM orders WHERE user_id = ? AND status NOT IN ('completed','cancelled') ORDER BY created_at DESC LIMIT 5");
$stmt->execute([$user_id]);
$notif_items = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Dashboard - BGBH</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Playfair+Display:wght@500;600;700&display=swap" rel="stylesheet">
<style>
:root{--green:#b81414;--green-dark:#8f1010;--green-light:#fff1f1;--cream:#f7f5ef;--white:#fff;--text:#222821;--muted:#747b75;--border:#e3e7e2;--red:#b81414;--gold:#d7a53d;--serif:"Playfair Display",Georgia,serif;--sans:"DM Sans",Arial,sans-serif}
*{margin:0;padding:0;box-sizing:border-box}
html{scroll-behavior:smooth}
body{margin:0;font-family:var(--sans);background:var(--cream);color:var(--text);line-height:1.5}
button,input,select,textarea{font-family:inherit}
a{text-decoration:none;color:inherit}
.svg-icon{width:18px;height:18px;flex-shrink:0;stroke:currentColor;fill:none;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round;display:inline-block;vertical-align:middle}
.svg-icon-sm{width:15px;height:15px}

.header{width:100%;height:82px;background:var(--green);color:#fff;display:flex;align-items:center;position:sticky;top:0;z-index:1000;box-shadow:0 4px 20px rgba(0,0,0,.12)}
.header-inner{width:min(1450px,calc(100% - 55px));margin:auto;display:flex;align-items:center}
.brand{display:flex;align-items:center;gap:10px;min-width:0;max-width:calc(100% - 280px);font-family:var(--serif);font-size:22px;font-weight:700;color:#fff;letter-spacing:0;white-space:nowrap;cursor:pointer}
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
.dropdown-item .svg-icon{color:#889288;transition:.2s}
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
.notif-item{display:block;padding:11px 13px;border-radius:9px;margin-bottom:5px;background:#f8f9f7;border-left:3px solid var(--green);transition:.2s;color:inherit;text-decoration:none}
.notif-item:hover{background:var(--green-light)}
.notif-item strong{display:block;font-size:13px;color:#222}
.notif-item small{display:block;margin-top:3px;color:#888;font-size:11px}
.notif-empty{padding:25px 15px;text-align:center;color:#888;font-size:13px}

.alert-wrap{width:min(1400px,calc(100% - 55px));margin:20px auto 0}
.alert{display:flex;align-items:center;gap:12px;padding:14px 18px;border-radius:12px;font-size:13.5px;line-height:1.5;margin-bottom:12px}
.alert svg{width:20px;height:20px;flex-shrink:0;stroke-width:2}
.alert-success{border:1px solid rgba(33,75,59,.25);background:#e8f3ec;color:#1a4a35}
.alert-success svg{stroke:#1a4a35}
.alert-error{border:1px solid rgba(227,77,61,.3);background:#fdeeec;color:#8a2920}
.alert-error svg{stroke:#8a2920}

.hero{position:relative;min-height:480px;overflow:hidden;background:var(--green);color:#fff;display:flex;align-items:center;padding:60px 0 55px}
.hero::before{content:"";position:absolute;inset:0;background-image:url("gam/ban.jpeg");background-size:cover;background-position:center;z-index:0}
.hero::after{content:"";position:absolute;inset:0;background:linear-gradient(90deg,rgba(20,47,37,.90) 0%,rgba(20,47,37,.70) 32%,rgba(20,47,37,.40) 62%,rgba(20,47,37,.16) 100%);z-index:1}
.hero-inner{width:min(1400px,calc(100% - 55px));margin:auto;position:relative;z-index:2;display:grid;grid-template-columns:1.1fr .9fr;gap:50px;align-items:center}
.hero-eyebrow{color:#e3b85b;font-family:var(--serif);font-style:italic;font-size:17px;margin-bottom:9px}
.hero h1{font-family:var(--serif);color:#fff;font-size:clamp(36px,3.8vw,56px);line-height:1.08;max-width:650px;margin-bottom:18px;letter-spacing:-.8px}
.hero .lead{color:#e0e7e2;max-width:570px;font-size:15.5px;line-height:1.7;margin-bottom:22px}
.hero-actions{display:flex;gap:12px;flex-wrap:wrap}
.btn{min-height:46px;padding:0 21px;display:inline-flex;align-items:center;justify-content:center;gap:8px;border-radius:10px;font-size:14px;font-weight:600;transition:.25s;border:none;cursor:pointer}
.btn-primary{background:var(--gold);color:#1d281f}
.btn-primary:hover{background:#edbd55;transform:translateY(-2px)}
.btn-ghost{color:#fff;border:1px solid rgba(255,255,255,.55);background:rgba(255,255,255,.05)}
.btn-ghost:hover{background:#fff;color:var(--green)}
.btn-green{background:var(--green);color:#fff}
.btn-green:hover{background:var(--green-dark)}
.btn-red{background:var(--red);color:#fff}
.btn-red:hover{background:#c73c2f}
.btn-outline{background:#fff;color:var(--green);border:1px solid var(--border)}
.btn-outline:hover{border-color:var(--green);background:var(--green-light)}
.btn-sm{min-height:36px;padding:0 14px;font-size:12.5px;border-radius:8px}
.hero-art{background:rgba(32,76,60,.58);color:#fff;border:1px solid rgba(255,255,255,.30);border-radius:18px;padding:27px;box-shadow:0 20px 45px rgba(0,0,0,.16);backdrop-filter:blur(4px);animation:float 5s ease-in-out infinite}
@keyframes float{0%,100%{transform:translateY(0)}50%{transform:translateY(-7px)}}
.hero-art h3{font-family:var(--serif);color:#fff;font-size:22px;margin-bottom:18px}
.hero-stats{display:grid;grid-template-columns:1fr 1fr;gap:12px}
.hero-stat{padding:17px;background:rgba(255,255,255,.14);border:1px solid rgba(255,255,255,.20);border-radius:12px}
.hero-stat:hover{transform:translateY(-3px);background:rgba(255,255,255,.20)}
.hero-stat .num{display:block;font-family:var(--serif);font-size:26px;color:#f0c969;font-weight:700}
.hero-stat .lbl{display:block;color:#eef3ef;font-size:12px;margin-top:2px}

.section{width:min(1400px,calc(100% - 55px));margin:auto;padding:50px 0 80px}
.section-title{margin-bottom:22px}
.section-title h2{font-family:var(--serif);color:var(--green);font-size:30px}
.section-title p{color:var(--muted);font-size:14px;margin-top:5px}

.search-area{display:flex;gap:10px;margin-bottom:18px}
.search-box{flex:1;height:49px;background:#fff;border:1px solid var(--border);border-radius:12px;display:flex;align-items:center;padding:0 15px;transition:.2s}
.search-box:focus-within{border-color:var(--green);box-shadow:0 0 0 3px rgba(33,75,59,.08)}
.search-box svg{width:19px;color:#888;margin-right:10px}
.search-box input{width:100%;border:none;outline:none;background:transparent;font-size:14px}
.search-button{height:49px;padding:0 25px;border:none;border-radius:12px;background:var(--green);color:#fff;font-weight:600;cursor:pointer}
.search-button:hover{background:var(--green-dark)}
.categories{display:flex;gap:9px;overflow-x:auto;padding-bottom:7px;margin-bottom:26px}
.category{padding:9px 17px;border-radius:30px;background:#fff;border:1px solid var(--border);color:#666;font-size:13px;white-space:nowrap;cursor:pointer;display:inline-block;transition:.3s}
.category:hover{color:var(--green);border-color:var(--green);background:#f5faf6;box-shadow:0 0 0 2px rgba(33,75,59,.08),0 0 15px rgba(33,75,59,.20)}
.category.active{background:var(--green);border-color:var(--green);color:#fff;box-shadow:0 0 12px rgba(33,75,59,.25)}

.product-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(235px,1fr));gap:22px}
.product-card{background:#fff;border-radius:17px;overflow:hidden;border:1px solid #e7ebe6;transition:.3s;display:flex;flex-direction:column}
.product-card:hover{transform:translateY(-7px);box-shadow:0 18px 35px rgba(32,55,42,.12)}
.product-image{height:225px;background:#edf1ed;overflow:hidden}
.product-image img{width:100%;height:100%;object-fit:cover;transition:.5s}
.product-card:hover .product-image img{transform:scale(1.06)}
.product-info{padding:17px;flex:1}
.product-category{font-size:11px;color:#789082;text-transform:uppercase;letter-spacing:.7px;font-weight:700;margin-bottom:5px}
.product-name{font-family:var(--serif);font-size:18px;color:#222;margin-bottom:9px}
.product-price{color:var(--green);font-size:17px;font-weight:700}
.product-stock{font-size:12px;color:#888;margin-top:5px}
.detail-button{width:calc(100% - 34px);height:42px;margin:0 17px 17px;border:none;border-radius:9px;background:var(--green);color:#fff;font-size:13px;font-weight:600;cursor:pointer;transition:.2s;display:flex;align-items:center;justify-content:center}
.detail-button:hover{background:var(--green-dark)}

.empty-state{text-align:center;padding:60px 20px;color:var(--muted);background:#fff;border-radius:17px;border:1px dashed var(--border)}
.empty-state strong{display:block;color:var(--text);font-size:17px;margin-bottom:5px}

.profile-layout{display:grid;grid-template-columns:340px 1fr;gap:26px;align-items:start}
.card{background:#fff;border-radius:17px;border:1px solid var(--border);padding:26px;box-shadow:0 4px 16px rgba(0,0,0,.03)}
.card h3{font-family:var(--serif);font-size:20px;color:var(--green);margin-bottom:5px}
.card .card-sub{color:var(--muted);font-size:13px;margin-bottom:20px}

.avatar-box{text-align:center}
.avatar-large{width:150px;height:150px;border-radius:50%;background:linear-gradient(135deg,#d8ded9,#bcc7bd);display:flex;align-items:center;justify-content:center;color:var(--green);font-size:60px;font-weight:700;margin:0 auto 18px;overflow:hidden;border:4px solid #fff;box-shadow:0 10px 30px rgba(0,0,0,.1)}
.avatar-large img{width:100%;height:100%;object-fit:cover;display:block}
.avatar-actions{display:flex;flex-direction:column;gap:9px;max-width:230px;margin:0 auto}
.avatar-actions label,.avatar-actions button{width:100%;padding:11px;border-radius:10px;font-size:13px;font-weight:600;cursor:pointer;border:none;transition:.25s;display:flex;align-items:center;justify-content:center;gap:8px;font-family:inherit}
.avatar-actions label{background:var(--green);color:#fff}
.avatar-actions label:hover{background:var(--green-dark)}
.avatar-actions button{background:#fff;color:var(--red);border:1px solid #f4c7c1}
.avatar-actions button:hover{background:#fdeeec}
.avatar-actions input[type="file"]{display:none}

.info-list{margin-top:22px;padding-top:22px;border-top:1px dashed var(--border)}
.info-item{display:flex;justify-content:space-between;align-items:center;padding:10px 0;font-size:13px;border-bottom:1px solid #f4f6f3}
.info-item:last-child{border-bottom:none}
.info-item span:first-child{color:var(--muted)}
.info-item span:last-child{font-weight:600;color:var(--text);text-align:right;max-width:60%}
.badge-role{display:inline-block;padding:4px 10px;background:var(--green-light);color:var(--green);border-radius:20px;font-size:11px;font-weight:700}

.form-grid{display:grid;grid-template-columns:1fr 1fr;gap:16px}
.form-field{display:flex;flex-direction:column}
.form-field.full{grid-column:1/-1}
.form-field label{font-size:12.5px;font-weight:600;color:var(--text);margin-bottom:7px}
.form-field input,.form-field textarea,.form-field select{width:100%;padding:12px 14px;border:1px solid var(--border);border-radius:10px;outline:none;font-size:13.5px;background:#fdfdfc;transition:.2s;font-family:inherit}
.form-field input:focus,.form-field textarea:focus{border-color:var(--green);background:#fff;box-shadow:0 0 0 3px rgba(33,75,59,.08)}
.form-field textarea{resize:vertical;min-height:90px}

.filter-tabs{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:22px}
.filter-tab{padding:9px 17px;border-radius:20px;background:#fff;border:1px solid var(--border);color:#666;font-size:12.5px;font-weight:600;cursor:pointer;transition:.25s}
.filter-tab:hover{border-color:var(--green);color:var(--green)}
.filter-tab.active{background:var(--green);color:#fff;border-color:var(--green)}

.order-list{display:flex;flex-direction:column;gap:16px}
.order-card{background:#fff;border-radius:15px;border:1px solid var(--border);overflow:hidden;transition:.25s}
.order-card:hover{box-shadow:0 8px 24px rgba(0,0,0,.05)}
.order-head{display:flex;justify-content:space-between;align-items:center;padding:18px 22px;background:#fafcf9;border-bottom:1px solid var(--border);flex-wrap:wrap;gap:10px}
.order-code{font-weight:700;font-size:14px;color:var(--green);font-family:var(--serif)}
.order-date{font-size:12px;color:var(--muted);margin-left:10px}
.order-status{padding:5px 13px;border-radius:20px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.5px}
.status-pending{background:#fef3c7;color:#92400e}
.status-confirmed{background:#dbeafe;color:#1e40af}
.status-processing{background:#e9d5ff;color:#6b21a8}
.status-shipped{background:#cffafe;color:#155e75}
.status-completed{background:#d1fae5;color:#065f46}
.status-cancelled{background:#fee2e2;color:#991b1b}

.order-body{padding:18px 22px}
.order-item{display:flex;align-items:center;gap:14px;padding:12px 0;border-bottom:1px dashed #eef1ec}
.order-item:last-child{border-bottom:none;padding-bottom:0}
.order-item-img{width:60px;height:60px;border-radius:10px;background:#f0f3ef;overflow:hidden;flex-shrink:0}
.order-item-img img{width:100%;height:100%;object-fit:cover}
.order-item-info{flex:1;min-width:0}
.order-item-name{font-weight:600;font-size:13.5px;color:var(--text);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.order-item-detail{font-size:12px;color:var(--muted);margin-top:3px}
.order-item-price{font-weight:700;font-size:13.5px;color:var(--green);white-space:nowrap}

.order-summary{padding:14px 22px;background:#fafcf9;border-top:1px solid var(--border);display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px}
.order-total{font-size:13px;color:var(--muted)}
.order-total strong{font-family:var(--serif);font-size:19px;color:var(--green);margin-left:6px}
.order-actions{display:flex;gap:8px;flex-wrap:wrap}
.tracking-demo{margin-top:16px;padding:15px;border:1px solid #f0dfb8;border-radius:12px;background:#fffdf6}
.tracking-demo-head{display:flex;justify-content:space-between;align-items:flex-start;gap:10px;flex-wrap:wrap}
.tracking-demo-title{font-size:13px;font-weight:800;color:#714f0b}
.tracking-demo-note{font-size:10.5px;color:#846b3d}
.tracking-courier{margin-top:9px;font-size:12px;color:var(--text)}
.tracking-current{margin:10px 0 8px;padding:9px 11px;border-radius:8px;background:#fff3d4;color:#684a0b;font-size:12px;font-weight:700}
.tracking-steps{list-style:none;display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:5px;margin:12px 0}
.tracking-steps li{position:relative;display:flex;flex-direction:column;gap:5px;color:#92958c;font-size:10px;line-height:1.35}
.tracking-steps li:before{content:"";height:4px;border-radius:4px;background:#e8e5dc}
.tracking-steps li.is-done:before,.tracking-steps li.is-current:before{background:#d7a53d}
.tracking-steps li.is-current{color:#714f0b;font-weight:800}
.tracking-notify{padding:7px 10px;border:1px solid #d7c58e;border-radius:7px;background:#fff;color:#684a0b;font-size:11px;font-weight:700;cursor:pointer}
.tracking-notify:disabled{opacity:.65;cursor:default}
@media(max-width:600px){.tracking-steps{grid-template-columns:repeat(2,minmax(0,1fr));gap:9px}}

.review-form-box{background:#fbfdfa;border:1px dashed var(--border);border-radius:14px;padding:20px;margin-bottom:22px}
.review-form-box h4{font-family:var(--serif);color:var(--green);font-size:16px;margin-bottom:12px;display:flex;align-items:center;gap:8px}
.star-input{display:flex;gap:5px;margin-bottom:12px;font-size:28px;cursor:pointer;user-select:none}
.star-input span{color:#ddd;transition:.2s}
.star-input span.on{color:#f0b429}
.star-input span:hover{transform:scale(1.15)}

.review-list{display:flex;flex-direction:column;gap:14px}
.review-card{background:#fff;border-radius:15px;border:1px solid var(--border);padding:20px}
.review-head{display:flex;gap:14px;align-items:flex-start;margin-bottom:12px}
.review-img{width:64px;height:64px;border-radius:12px;overflow:hidden;background:#f0f3ef;flex-shrink:0}
.review-img img{width:100%;height:100%;object-fit:cover}
.review-meta{flex:1;min-width:0}
.review-product{font-family:var(--serif);font-size:16px;color:var(--green);margin-bottom:4px}
.review-stars{color:#f0b429;font-size:16px;letter-spacing:2px}
.review-stars .off{color:#ddd}
.review-date{font-size:11.5px;color:var(--muted);margin-top:4px}
.review-text{color:#555;font-size:13.5px;line-height:1.7;padding:10px 0 0;border-top:1px dashed #eef1ec;margin-top:10px}
.review-badge{display:inline-block;padding:4px 10px;border-radius:20px;font-size:10.5px;font-weight:700;text-transform:uppercase;margin-left:8px}
.badge-approved{background:#d1fae5;color:#065f46}
.badge-pending{background:#fef3c7;color:#92400e}
.review-actions{display:flex;gap:8px;margin-top:12px;padding-top:12px;border-top:1px dashed #eef1ec}
.review-tag-options{display:flex;flex-wrap:wrap;gap:8px}
.review-tag-option{position:relative;cursor:pointer}
.review-tag-option input{position:absolute;opacity:0;pointer-events:none}
.review-tag-option span,.review-tag-chip{display:inline-flex;padding:7px 11px;border:1px solid var(--border);border-radius:20px;background:#fff;color:var(--muted);font-size:12px;transition:.2s}
.review-tag-option input:checked+span{border-color:var(--green);background:var(--green-light);color:var(--green);font-weight:700}
.review-tag-option input:focus-visible+span{outline:2px solid var(--green);outline-offset:2px}
.review-tags{display:flex;flex-wrap:wrap;gap:6px;margin-top:12px}
.review-tag-chip{padding:5px 9px;border:none;background:#fff1f1;color:#8f1010}
.review-media-input{padding:12px;border:1px dashed var(--border);border-radius:10px;background:#fff;width:100%;font-size:12px}
.review-media-preview,.review-media-list{display:grid;grid-template-columns:repeat(auto-fill,minmax(110px,1fr));gap:9px;margin-top:10px}
.review-media-preview img,.review-media-preview video,.review-media-list img,.review-media-list video{display:block;width:100%;aspect-ratio:1;object-fit:cover;border-radius:9px;background:#f1f1f1}
.review-media-name{font-size:10.5px;color:var(--muted);overflow-wrap:anywhere}

.modal-overlay{position:fixed;inset:0;background:rgba(15,25,20,.6);backdrop-filter:blur(4px);z-index:2000;display:none;align-items:center;justify-content:center;padding:20px}
.modal-overlay.open{display:flex}
.modal{background:#fff;border-radius:18px;width:min(520px,100%);max-height:90vh;overflow-y:auto;padding:28px;box-shadow:0 30px 80px rgba(0,0,0,.35);position:relative}
.modal h3{font-family:var(--serif);color:var(--green);font-size:22px;margin-bottom:6px}
.modal .modal-sub{color:var(--muted);font-size:13px;margin-bottom:22px}
.modal-close{position:absolute;top:14px;right:14px;width:34px;height:34px;border-radius:50%;border:none;background:#f4f6f3;cursor:pointer;display:grid;place-items:center;color:#666}
.modal-close:hover{background:#e8ece6}
.modal-close svg{width:18px;height:18px}

@media(max-width:900px){
  .hero{min-height:auto;padding:55px 0}
  .hero-inner{grid-template-columns:1fr;gap:35px}
  .hero-art{max-width:600px}
  .profile-layout{grid-template-columns:1fr}
}
@media(max-width:700px){
  .header{height:70px}
  .header-inner,.section,.alert-wrap{width:calc(100% - 25px)}
    .brand{gap:7px;max-width:55%;font-size:12px;white-space:normal;line-height:1.15}
    .brand-logo{width:38px;height:38px;flex-basis:38px}
    .brand-name{white-space:normal;display:-webkit-box;-webkit-box-orient:vertical;-webkit-line-clamp:2;line-clamp:2}
  .header-right{gap:0}
  .profile-text,.arrow{display:none}
  .avatar{width:39px;height:39px;font-size:16px}
  .hero h1{font-size:34px}
  .hero .lead{font-size:13.5px}
  .hero-art{padding:20px}
  .product-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
  .product-image{height:160px}
  .product-info{padding:13px}
  .product-name{font-size:15px}
  .product-price{font-size:15px}
  .detail-button{width:calc(100% - 26px);margin-left:13px;margin-right:13px;margin-bottom:13px}
  .form-grid{grid-template-columns:1fr}
  .order-head,.order-body,.order-summary{padding:14px 16px}
  .modal{padding:22px}
}
@media(max-width:480px){
  .search-area{flex-direction:column}
  .search-button{width:100%}
  .product-grid{grid-template-columns:1fr}
  .product-image{height:220px}
  .avatar-large{width:120px;height:120px;font-size:48px}
}
</style>
</head>
<body>

<!-- ============ HEADER ============ -->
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

<!-- ============ ALERT ============ -->
<?php if ($msg_success || $msg_error): ?>
<div class="alert-wrap">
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
</div>
<?php endif; ?>


<?php /* TAB: KATALOG */ ?>
<?php if ($tab === 'katalog'): ?>

<section class="hero">
    <div class="hero-inner">
        <div>
            <p class="hero-eyebrow">Belanja langsung dari pelaku usaha lokal</p>
            <h1>Produk UMKM pilihan, dari dapur &amp; workshop ke rumah Anda</h1>
            <p class="lead">Setiap pesanan tersambung langsung ke stok gudang dan pembukuan kami, jadi barang yang Anda lihat di sini benar-benar tersedia.</p>
            <div class="hero-actions">
                <a href="#produk" class="btn btn-primary">Lihat Produk</a>
                <a href="index.php" class="btn btn-ghost">Kembali ke Beranda</a>
            </div>
        </div>
        <div class="hero-art">
            <h3>Kenapa belanja di sini?</h3>
            <div class="hero-stats">
                <div class="hero-stat"><span class="num"><?= $total_produk_aktif ?>+</span><span class="lbl">Produk aktif</span></div>
                <div class="hero-stat"><span class="num">100%</span><span class="lbl">Stok tersinkron</span></div>
                <div class="hero-stat"><span class="num">COD</span><span class="lbl">&amp; Transfer</span></div>
                <div class="hero-stat"><span class="num">1x24j</span><span class="lbl">Pesanan diproses</span></div>
            </div>
        </div>
    </div>
</section>

<section class="section" id="produk">
    <div class="section-title">
        <h2>Katalog Produk</h2>
        <p>Pilih menu favorit dan pesan dengan mudah.</p>
    </div>

    <form class="search-area" method="get" action="dashboard.php">
        <input type="hidden" name="tab" value="katalog">
        <div class="search-box">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="7"></circle><path d="m20 20-4-4"></path></svg>
            <input type="text" id="searchInput" name="q" value="<?= e($keyword) ?>" placeholder="Cari produk...">
        </div>
        <?php if ($kategori_aktif !== 'semua'): ?>
            <input type="hidden" name="kategori" value="<?= e($kategori_aktif) ?>">
        <?php endif; ?>
        <button class="search-button" type="submit">Cari</button>
    </form>

    <div class="categories">
        <a href="dashboard.php?tab=katalog<?= $keyword ? '&q=' . urlencode($keyword) : '' ?>" class="category <?= $kategori_aktif === 'semua' ? 'active' : '' ?>">Semua</a>
        <?php foreach ($kategori_list as $k): ?>
            <a href="dashboard.php?tab=katalog&kategori=<?= urlencode($k['slug']) ?><?= $keyword ? '&q=' . urlencode($keyword) : '' ?>" class="category <?= $kategori_aktif === $k['slug'] ? 'active' : '' ?>"><?= e($k['name']) ?></a>
        <?php endforeach; ?>
    </div>

    <?php if (empty($produk_list)): ?>
        <div class="empty-state">
            <strong>Produk tidak ditemukan</strong>
            Coba kata kunci lain atau pilih kategori yang berbeda.
        </div>
    <?php else: ?>
        <div class="product-grid">
            <?php foreach ($produk_list as $p): ?>
                <?php
                    // ⭐ Cek gambar di 2 folder
                    $img_path = find_product_image($p['image']);
                    if (!$img_path) {
                        $img_path = 'https://via.placeholder.com/300x300/edf1ed/214b3b?text=' . urlencode($p['name']);
                    }
                ?>
                <div class="product-card">
                    <div class="product-image">
                        <img src="<?= e($img_path) ?>?v=<?= time() ?>" alt="<?= e($p['name']) ?>">
                    </div>
                    <div class="product-info">
                        <div class="product-category"><?= e($p['category_name'] ?? 'Umum') ?></div>
                        <div class="product-name"><?= e($p['name']) ?></div>
                        <div class="product-price"><?= rupiah($p['price']) ?></div>
                        <div class="product-stock"><?= $p['stock'] > 0 ? 'Stok tersedia (' . (int)$p['stock'] . ')' : 'Stok habis' ?></div>
                    </div>
                    <a href="detail.php?id=<?= (int)$p['id'] ?>" class="detail-button">Lihat Detail</a>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<?php endif; ?>


<?php /* TAB: PROFIL */ ?>
<?php if ($tab === 'profil'): ?>

<section class="section">
    <div class="section-title">
        <h2>Profil Saya</h2>
        <p>Kelola informasi pribadi dan keamanan akun Anda.</p>
    </div>

    <div class="profile-layout">
        <div class="card avatar-box">
            <div class="avatar-large" id="avatarPreview">
                <?php if ($user_avatar && file_exists(__DIR__ . '/uploads/avatars/' . $user_avatar)): ?>
                    <img id="avatarImg" src="uploads/avatars/<?= e($user_avatar) ?>?v=<?= time() ?>" alt="Foto Profil">
                <?php else: ?>
                    <span id="avatarInitial"><?= e(strtoupper(substr($user_name, 0, 1))) ?></span>
                <?php endif; ?>
            </div>

            <div class="avatar-actions">
                <label for="avatarInput">
                    <svg class="svg-icon" viewBox="0 0 24 24"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"></path><circle cx="12" cy="13" r="4"></circle></svg>
                    Unggah &amp; Edit Foto
                </label>
                <input type="file" id="avatarInput" accept="image/*">

                <?php if ($user_avatar): ?>
                    <form method="post" onsubmit="return confirm('Hapus foto profil?')" style="width:100%;margin:0">
                        <input type="hidden" name="action" value="delete_avatar">
                        <input type="hidden" name="redirect_tab" value="profil">
                        <button type="submit">
                            <svg class="svg-icon" viewBox="0 0 24 24"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path><line x1="10" y1="11" x2="10" y2="17"></line><line x1="14" y1="11" x2="14" y2="17"></line></svg>
                            Hapus Foto
                        </button>
                    </form>
                <?php endif; ?>
            </div>

            <div class="info-list">
                <div class="info-item"><span>Status Akun</span><span class="badge-role"><?= e($user_role) ?></span></div>
                <div class="info-item"><span>Bergabung</span><span><?= date('d M Y', strtotime($user['created_at'])) ?></span></div>
            </div>
        </div>

        <div>
            <form method="post" class="card" style="margin-bottom:22px">
                <input type="hidden" name="action" value="update_profile">
                <input type="hidden" name="redirect_tab" value="profil">

                <h3>Data Pribadi</h3>
                <p class="card-sub">Pastikan email &amp; alamat selalu aktif untuk pengiriman.</p>

                <div class="form-grid">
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
                    <div class="form-field full">
                        <label>Alamat Pengiriman Default</label>
                        <textarea name="address" placeholder="Alamat lengkap..."><?= e($user['address'] ?? '') ?></textarea>
                    </div>
                </div>

                <button type="submit" class="btn btn-green" style="margin-top:20px">
                    <svg class="svg-icon svg-icon-sm" viewBox="0 0 24 24"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"></path><polyline points="17 21 17 13 7 13 7 21"></polyline><polyline points="7 3 7 8 15 8"></polyline></svg>
                    Simpan Perubahan
                </button>
            </form>

            <form method="post" class="card">
                <input type="hidden" name="action" value="change_password">
                <input type="hidden" name="redirect_tab" value="profil">

                <h3>Ganti Password</h3>
                <p class="card-sub">Gunakan kombinasi yang kuat &amp; mudah Anda ingat.</p>

                <div class="form-grid">
                    <div class="form-field full">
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
                </div>

                <button type="submit" class="btn btn-green" style="margin-top:20px">
                    <svg class="svg-icon svg-icon-sm" viewBox="0 0 24 24"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
                    Ganti Password
                </button>
            </form>
        </div>
    </div>
</section>

<div class="modal-overlay" id="cropModal">
    <div class="modal">
        <button class="modal-close" onclick="closeCropModal()"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg></button>
        <h3>Edit Foto Profil</h3>
        <p class="modal-sub">Atur posisi, zoom, atau rotasi foto sebelum disimpan.</p>

        <div style="background:#f0f3ef;border-radius:12px;overflow:hidden;margin-bottom:18px;max-height:380px">
            <img id="cropImage" style="max-width:100%;display:block" alt="Crop">
        </div>

        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px;justify-content:center">
            <button type="button" class="btn btn-outline btn-sm" onclick="rotateCrop(-90)">↺ Rotasi Kiri</button>
            <button type="button" class="btn btn-outline btn-sm" onclick="rotateCrop(90)">↻ Rotasi Kanan</button>
            <button type="button" class="btn btn-outline btn-sm" onclick="flipCrop('h')">↔ Flip H</button>
            <button type="button" class="btn btn-outline btn-sm" onclick="flipCrop('v')">↕ Flip V</button>
            <button type="button" class="btn btn-outline btn-sm" onclick="resetCrop()">Reset</button>
        </div>

        <div style="display:flex;gap:10px">
            <button type="button" class="btn btn-outline" style="flex:1" onclick="closeCropModal()">Batal</button>
            <button type="button" class="btn btn-green" style="flex:1" onclick="saveCrop()">Simpan Foto</button>
        </div>
    </div>
</div>

<form method="post" id="uploadForm" enctype="multipart/form-data" style="display:none">
    <input type="hidden" name="action" value="upload_avatar">
    <input type="hidden" name="redirect_tab" value="profil">
    <input type="file" name="avatar" id="avatarFileHidden">
</form>

<?php endif; ?>


<?php /* TAB: PESANAN */ ?>
<?php if ($tab === 'pesanan'): ?>

<section class="section">
    <div class="section-title">
        <h2>Pesanan Saya</h2>
        <p>Lihat status, riwayat, dan aksi untuk setiap pesanan Anda.</p>
    </div>

    <div class="filter-tabs">
        <?php
            $status_options = [
                'semua'      => 'Semua',
                'pending'    => 'Menunggu',
                'confirmed'  => 'Dikonfirmasi',
                'processing' => 'Diproses',
                'shipped'    => 'Dikirim',
                'completed'  => 'Selesai',
                'cancelled'  => 'Dibatalkan',
            ];
        ?>
        <?php foreach ($status_options as $key => $label): ?>
            <a href="dashboard.php?tab=pesanan&status=<?= $key ?>" class="filter-tab <?= $status_filter === $key ? 'active' : '' ?>"><?= $label ?></a>
        <?php endforeach; ?>
    </div>

    <?php if (empty($orders)): ?>
        <div class="empty-state">
            <strong>Belum ada pesanan</strong>
            Mulai belanja dengan memilih produk di katalog.
        </div>
    <?php else: ?>
        <div class="order-list">
            <?php foreach ($orders as $o): ?>
                <?php
                    $customer_status_label = order_status_label($o['status'], $o['delivery_method']);
                ?>
                <div class="order-card" id="order-<?= (int) $o['id'] ?>">
                    <div class="order-head">
                        <div>
                            <span class="order-code"><?= e($o['order_code']) ?></span>
                            <span class="order-date"><?= date('d M Y, H:i', strtotime($o['created_at'])) ?></span>
                        </div>
                        <span class="order-status status-<?= e($o['status']) ?>"><?= e($customer_status_label) ?></span>
                    </div>

                    <div class="order-body">
                        <?php if (!empty($order_items_map[$o['id']])): ?>
                            <?php foreach ($order_items_map[$o['id']] as $it): ?>
                                <?php
                                    $stmt = $pdo->prepare("SELECT image FROM products WHERE id = ?");
                                    $stmt->execute([$it['product_id']]);
                                    $pimg = $stmt->fetchColumn();

                                    // ⭐ Cek gambar di 2 folder
                                    $pimg_path = find_product_image($pimg);
                                    if (!$pimg_path) {
                                        $pimg_path = 'https://via.placeholder.com/60x60/edf1ed/214b3b?text=?';
                                    }
                                ?>
                                <div class="order-item">
                                    <div class="order-item-img"><img src="<?= e($pimg_path) ?>" alt=""></div>
                                    <div class="order-item-info">
                                        <div class="order-item-name"><?= e($it['product_name']) ?></div>
                                        <div class="order-item-detail"><?= (int)$it['quantity'] ?> × <?= rupiah($it['price']) ?></div>
                                        <?php foreach ($order_item_addons_map[$it['id']] ?? [] as $addon): ?>
                                            <div class="order-item-detail">+ <?= e($addon['addon_name']) ?> × <?= (int) $addon['quantity'] ?> · <?= rupiah((float) $addon['unit_price'] * (int) $addon['quantity']) ?></div>
                                        <?php endforeach; ?>
                                    </div>
                                    <div class="order-item-price"><?= rupiah($it['subtotal']) ?></div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>

                        <?php if ($o['delivery_method'] === 'delivery' && !empty($o['tracking_started_at'])): ?>
                            <?php
                                $tracking_steps = delivery_tracking_steps();
                                $tracking_stage = delivery_tracking_stage_index($o['tracking_started_at']) ?? 0;
                                $tracking_started_timestamp = strtotime($o['tracking_started_at']);
                            ?>
                            <div class="tracking-demo"
                                 data-tracking-demo
                                 data-started-at="<?= $tracking_started_timestamp === false ? 0 : $tracking_started_timestamp ?>"
                                 data-order-code="<?= e($o['order_code']) ?>"
                                 data-courier="<?= e($o['courier_name'] ?: 'Kurir simulasi') ?>">
                                <div class="tracking-demo-head">
                                    <span class="tracking-demo-title">Pelacakan pengiriman · SIMULASI</span>
                                    <span class="tracking-demo-note">Bukan GPS langsung; tahap berganti otomatis tiap menit.</span>
                                </div>
                                <div class="tracking-courier">
                                    Mitra: <strong><?= e(delivery_partner_label($o['delivery_partner'] ?? null)) ?></strong>
                                    · Nama kurir demo: <strong><?= e($o['courier_name'] ?: 'Kurir simulasi') ?></strong>
                                </div>
                                <p class="tracking-current" data-tracking-current aria-live="polite">
                                    <?= e($tracking_steps[$tracking_stage]['title']) ?>
                                </p>
                                <ol class="tracking-steps">
                                    <?php foreach ($tracking_steps as $step_index => $step): ?>
                                        <li data-track-step data-after="<?= (int) $step['after'] ?>" data-label="<?= e($step['title']) ?>" class="<?= $step_index < $tracking_stage ? 'is-done' : ($step_index === $tracking_stage ? 'is-current' : '') ?>">
                                            <?= e($step['title']) ?>
                                        </li>
                                    <?php endforeach; ?>
                                </ol>
                                <button type="button" class="tracking-notify" data-tracking-notify>Aktifkan notifikasi browser</button>
                                <span class="tracking-demo-note">Notifikasi hanya muncul saat halaman pesanan terbuka.</span>
                            </div>
                        <?php endif; ?>

                        <?php if ($o['status'] === 'shipped' && $o['delivery_method'] === 'pickup' && !empty($o['pickup_pin'])): ?>
                            <div style="margin-top:12px;padding:12px 14px;border:1px solid #f0cbc7;border-radius:10px;background:#fff5f2;color:#7a302b;font-size:13px">
                                PIN pengambilan: <strong style="font:700 18px monospace;letter-spacing:3px"><?= e($o['pickup_pin']) ?></strong><br>
                                Tunjukkan PIN ini kepada admin saat mengambil pesanan.
                            </div>
                        <?php endif; ?>

                        <div style="margin-top:14px;padding-top:14px;border-top:1px dashed #eef1ec;font-size:12.5px;color:var(--muted);line-height:1.8">
                            <strong style="color:var(--text)">Metode Bayar:</strong> <?= strtoupper($o['payment_method']) ?> &nbsp;·&nbsp;
                            <strong style="color:var(--text)">Pengiriman:</strong> <?= $o['delivery_method'] === 'pickup' ? 'Ambil di tempat' : 'Dikirim' ?>
                            <?php if ($o['delivery_method'] === 'delivery'): ?>
                                <br><strong style="color:var(--text)">Mitra Kurir:</strong> <?= e(delivery_partner_label($o['delivery_partner'] ?? null)) ?>
                            <?php endif; ?>
                            <?php if ($o['delivery_method'] === 'delivery' && $o['shipping_address']): ?>
                                <br><strong style="color:var(--text)">Alamat:</strong> <?= e($o['shipping_address']) ?>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="order-summary">
                        <div class="order-total">Total Bayar <strong><?= rupiah($o['total_amount']) ?></strong></div>

                        <div class="order-actions">
                            <?php if (in_array($o['status'], ['pending', 'confirmed'])): ?>
                                <form method="post" onsubmit="return confirm('Yakin batalkan pesanan ini? Stok akan dikembalikan.')" style="display:inline">
                                    <input type="hidden" name="action" value="cancel_order">
                                    <input type="hidden" name="order_id" value="<?= (int)$o['id'] ?>">
                                    <input type="hidden" name="redirect_tab" value="pesanan">
                                    <button type="submit" class="btn btn-red btn-sm">Batalkan</button>
                                </form>
                            <?php endif; ?>

                            <?php if ($o['status'] === 'shipped' && $o['delivery_method'] === 'delivery'): ?>
                                <div style="flex-basis:100%;padding:10px 12px;background:#fff5f2;border-radius:8px;color:#7a302b;font-size:12px;line-height:1.5">
                                    Setelah pesanan sampai, tekan <strong>Pesanan Diterima</strong> untuk menyelesaikan pesanan.
                                </div>
                                <form method="post" onsubmit="return confirm('Konfirmasi bahwa Anda sudah menerima pesanan ini?')" style="display:inline">
                                    <input type="hidden" name="action" value="confirm_received">
                                    <input type="hidden" name="order_id" value="<?= (int)$o['id'] ?>">
                                    <input type="hidden" name="redirect_tab" value="pesanan">
                                    <button type="submit" class="btn btn-green btn-sm">Pesanan Diterima</button>
                                </form>
                            <?php endif; ?>

                            <?php if ($o['status'] === 'completed'): ?>
                                <a href="dashboard.php?tab=ulasan&order_id=<?= (int)$o['id'] ?>" class="btn btn-outline btn-sm">Beri Ulasan</a>
                            <?php endif; ?>

                            <form method="post" style="display:inline">
                                <input type="hidden" name="action" value="reorder">
                                <input type="hidden" name="order_id" value="<?= (int)$o['id'] ?>">
                                <input type="hidden" name="redirect_tab" value="pesanan">
                                <button type="submit" class="btn btn-primary btn-sm">Pesan Lagi</button>
                            </form>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<?php endif; ?>


<?php /* TAB: ULASAN */ ?>
<?php if ($tab === 'ulasan'): ?>

<section class="section">
    <div class="section-title">
        <h2>Ulasan Saya</h2>
        <p>Kelola ulasan Anda untuk produk yang pernah dibeli.</p>
    </div>

    <?php if (!empty($can_review)): ?>
        <div class="review-form-box">
            <h4>Tulis Ulasan Baru</h4>
            <p style="font-size:12.5px;color:var(--muted);margin-bottom:16px">Pilih produk yang ingin Anda ulas dari daftar produk yang sudah dibeli.</p>

            <form method="post" enctype="multipart/form-data">
                <input type="hidden" name="action" value="submit_review">
                <input type="hidden" name="redirect_tab" value="ulasan">
                <input type="hidden" name="rating" id="ratingInput" value="5">

                <div class="form-grid" style="grid-template-columns:1fr">
                    <div class="form-field">
                        <label>Pilih Produk</label>
                        <select name="product_id" id="productSelect" required onchange="updateOrderId()">
                            <option value="">— Pilih produk yang ingin diulas —</option>
                            <?php foreach ($can_review as $cr): ?>
                                <option value="<?= (int)$cr['product_id'] ?>" data-order="<?= (int)$cr['order_id'] ?>">
                                    <?= e($cr['product_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <input type="hidden" name="order_id" id="orderIdInput" value="">

                    <div class="form-field">
                        <label>Rating</label>
                        <div class="star-input" id="starInput">
                            <span data-v="1">★</span><span data-v="2">★</span><span data-v="3">★</span><span data-v="4">★</span><span data-v="5" class="on">★</span>
                        </div>
                    </div>

                    <div class="form-field">
                        <label>Penilaian tambahan (opsional)</label>
                        <div class="review-tag-options">
                            <?php foreach ($review_tag_options as $tag): ?>
                                <label class="review-tag-option">
                                    <input type="checkbox" name="review_tags[]" value="<?= e($tag) ?>">
                                    <span><?= e($tag) ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div class="form-field">
                        <label>Komentar</label>
                        <textarea name="message" placeholder="Ceritakan pengalaman Anda tentang produk ini..." required></textarea>
                    </div>

                    <div class="form-field">
                        <label>Foto/video (opsional)</label>
                        <input class="review-media-input" type="file" name="review_media[]" id="reviewMediaInput" accept="image/jpeg,image/png,image/webp,video/mp4,video/webm,video/quicktime" multiple>
                        <small style="display:block;margin-top:6px;color:var(--muted)">Maksimal 4 file. Foto 8 MB/file, video 25 MB/file.</small>
                        <div class="review-media-preview" id="reviewMediaPreview"></div>
                    </div>
                </div>

                <button type="submit" class="btn btn-green" style="margin-top:14px">Kirim Ulasan</button>
            </form>
        </div>
    <?php endif; ?>

    <?php if (empty($my_reviews)): ?>
        <div class="empty-state">
            <strong>Belum ada ulasan</strong>
            Setelah pesanan Anda selesai, Anda dapat memberikan ulasan di sini.
        </div>
    <?php else: ?>
        <div class="review-list">
            <?php foreach ($my_reviews as $r): ?>
                <?php
                    $rimg = find_product_image($r['product_image']);
                    if (!$rimg) {
                        $rimg = 'https://via.placeholder.com/64x64/edf1ed/214b3b?text=?';
                    }
                    $saved_review_tags = json_decode($r['tags_json'] ?? '[]', true) ?: [];
                    $saved_review_media = json_decode($r['media_json'] ?? '[]', true) ?: [];
                ?>
                <div class="review-card">
                    <div class="review-head">
                        <div class="review-img"><img src="<?= e($rimg) ?>" alt=""></div>
                        <div class="review-meta">
                            <div class="review-product"><?= e($r['product_name'] ?? 'Produk dihapus') ?></div>
                            <div class="review-stars">
                                <?php for ($i = 1; $i <= 5; $i++): ?>
                                    <span class="<?= $i <= $r['rating'] ? '' : 'off' ?>">★</span>
                                <?php endfor; ?>
                                <?php if ($r['is_approved']): ?>
                                    <span class="review-badge badge-approved">Disetujui</span>
                                <?php else: ?>
                                    <span class="review-badge badge-pending">Menunggu Review</span>
                                <?php endif; ?>
                            </div>
                            <div class="review-date">Ditulis: <?= date('d M Y, H:i', strtotime($r['created_at'])) ?></div>
                        </div>
                    </div>

                    <div class="review-text"><?= nl2br(e($r['message'])) ?></div>

                    <?php if (!empty($saved_review_tags)): ?>
                        <div class="review-tags">
                            <?php foreach ($saved_review_tags as $tag): ?>
                                <span class="review-tag-chip"><?= e($tag) ?></span>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($saved_review_media)): ?>
                        <div class="review-media-list">
                            <?php foreach ($saved_review_media as $media): ?>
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

                    <div class="review-actions">
                        <button type="button" class="btn btn-outline btn-sm" onclick="editReview(<?= (int)$r['id'] ?>, <?= (int)$r['product_id'] ?>, <?= (int)$r['rating'] ?>, <?= htmlspecialchars(json_encode($r['message']), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($saved_review_tags), ENT_QUOTES) ?>)">Edit</button>

                        <form method="post" onsubmit="return confirm('Hapus ulasan ini?')" style="display:inline">
                            <input type="hidden" name="action" value="delete_review">
                            <input type="hidden" name="review_id" value="<?= (int)$r['id'] ?>">
                            <input type="hidden" name="redirect_tab" value="ulasan">
                            <button type="submit" class="btn btn-red btn-sm">Hapus</button>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<?php endif; ?>


<div class="modal-overlay" id="editReviewModal">
    <div class="modal">
        <button class="modal-close" onclick="closeEditReview()"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg></button>
        <h3>Edit Ulasan</h3>
        <p class="modal-sub">Perbarui rating dan komentar ulasan Anda.</p>

        <form method="post" id="editReviewForm" enctype="multipart/form-data">
            <input type="hidden" name="action" value="submit_review">
            <input type="hidden" name="redirect_tab" value="ulasan">
            <input type="hidden" name="product_id" id="editProductId">
            <input type="hidden" name="order_id" id="editOrderId" value="">
            <input type="hidden" name="rating" id="editRatingInput" value="5">

            <div class="form-field" style="margin-bottom:14px">
                <label>Rating</label>
                <div class="star-input" id="editStarInput">
                    <span data-v="1">★</span><span data-v="2">★</span><span data-v="3">★</span><span data-v="4">★</span><span data-v="5">★</span>
                </div>
            </div>

            <div class="form-field" style="margin-bottom:18px">
                <label>Penilaian tambahan (opsional)</label>
                <div class="review-tag-options">
                    <?php foreach ($review_tag_options as $tag): ?>
                        <label class="review-tag-option">
                            <input type="checkbox" name="review_tags[]" value="<?= e($tag) ?>">
                            <span><?= e($tag) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="form-field" style="margin-bottom:18px">
                <label>Komentar</label>
                <textarea name="message" id="editMessage" required></textarea>
            </div>

            <div class="form-field" style="margin-bottom:18px">
                <label>Tambah foto/video (opsional)</label>
                <input class="review-media-input" type="file" name="review_media[]" accept="image/jpeg,image/png,image/webp,video/mp4,video/webm,video/quicktime" multiple>
                <small style="display:block;margin-top:6px;color:var(--muted)">Media lama tetap disimpan. Total maksimal 4 file.</small>
            </div>

            <div style="display:flex;gap:10px">
                <button type="button" class="btn btn-outline" style="flex:1" onclick="closeEditReview()">Batal</button>
                <button type="submit" class="btn btn-green" style="flex:1">Simpan Perubahan</button>
            </div>
        </form>
    </div>
</div>


<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.6.1/cropper.min.css">
<script src="https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.6.1/cropper.min.js"></script>

<script>
document.querySelectorAll('[data-tracking-demo]').forEach(function(card) {
    const startedAt = Number(card.dataset.startedAt) * 1000;
    const steps = Array.from(card.querySelectorAll('[data-track-step]'));
    const currentLabel = card.querySelector('[data-tracking-current]');
    const notifyButton = card.querySelector('[data-tracking-notify]');
    let notificationsEnabled = 'Notification' in window && Notification.permission === 'granted';
    let lastStage = null;

    function updateTracking() {
        const elapsed = Math.max(0, Math.floor((Date.now() - startedAt) / 1000));
        let currentStage = 0;

        steps.forEach(function(step, index) {
            const completed = elapsed >= Number(step.dataset.after);
            if (completed) currentStage = index;
            step.classList.toggle('is-done', index < currentStage);
            step.classList.toggle('is-current', index === currentStage);
        });

        const stageLabel = steps[currentStage].dataset.label;
        if (lastStage !== null && currentStage > lastStage && notificationsEnabled) {
            new Notification('Update pengiriman ' + card.dataset.orderCode, {
                body: card.dataset.courier + ': ' + stageLabel
            });
        }
        currentLabel.textContent = stageLabel;
        lastStage = currentStage;
    }

    if (!('Notification' in window)) {
        notifyButton.textContent = 'Notifikasi tidak didukung browser';
        notifyButton.disabled = true;
    } else if (notificationsEnabled) {
        notifyButton.textContent = 'Notifikasi browser aktif';
    } else if (Notification.permission === 'denied') {
        notifyButton.textContent = 'Notifikasi browser diblokir';
        notifyButton.disabled = true;
    } else {
        notifyButton.addEventListener('click', function() {
            Notification.requestPermission().then(function(permission) {
                notificationsEnabled = permission === 'granted';
                notifyButton.textContent = notificationsEnabled
                    ? 'Notifikasi browser aktif'
                    : 'Izin notifikasi belum diberikan';
                notifyButton.disabled = !notificationsEnabled;
            });
        });
    }

    updateTracking();
    window.setInterval(updateTracking, 10000);
});
</script>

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

const searchInput = document.querySelector("#searchInput");
if (searchInput) {
    searchInput.addEventListener("input", function() {
        const keyword = this.value.toLowerCase().trim();
        document.querySelectorAll(".product-card").forEach(function(product) {
            const name = product.querySelector(".product-name").textContent.toLowerCase();
            product.style.display = name.includes(keyword) ? "" : "none";
        });
    });
}

let cropper = null;
const avatarInput = document.getElementById("avatarInput");
const cropModal = document.getElementById("cropModal");
const cropImage = document.getElementById("cropImage");

if (avatarInput) {
    avatarInput.addEventListener("change", function(e) {
        const file = e.target.files[0];
        if (!file) return;
        if (!file.type.startsWith("image/")) { alert("File harus berupa gambar."); return; }

        if (file.type === "image/gif") {
            if (!confirm("File GIF akan diunggah langsung tanpa crop. GIF akan tetap bergerak. Lanjutkan?")) {
                avatarInput.value = "";
                return;
            }
            const preview = document.getElementById("avatarPreview");
            preview.innerHTML = '<img src="' + URL.createObjectURL(file) + '" alt="Preview">';
            const hiddenInput = document.getElementById("avatarFileHidden");
            const dt = new DataTransfer();
            dt.items.add(file);
            hiddenInput.files = dt.files;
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
                    aspectRatio: 1, viewMode: 1, autoCropArea: 0.9,
                    movable: true, zoomable: true, rotatable: true, scalable: true, background: false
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
    const canvas = cropper.getCroppedCanvas({ width: 500, height: 500, imageSmoothingQuality: 'high' });
    canvas.toBlob(function(blob) {
        const file = new File([blob], "avatar.jpg", { type: "image/jpeg", quality: 0.9 });
        const hiddenInput = document.getElementById("avatarFileHidden");
        const dt = new DataTransfer();
        dt.items.add(file);
        hiddenInput.files = dt.files;
        document.getElementById("avatarPreview").innerHTML = '<img src="' + URL.createObjectURL(blob) + '" alt="Preview">';
        closeCropModal();
        document.getElementById("uploadForm").submit();
    }, "image/jpeg", 0.9);
}

const starInput = document.getElementById("starInput");
if (starInput) {
    const stars = starInput.querySelectorAll("span");
    const ratingInput = document.getElementById("ratingInput");
    function setRating(v) {
        ratingInput.value = v;
        stars.forEach(function(s, i) { s.classList.toggle("on", (i + 1) <= v); });
    }
    stars.forEach(function(s) {
        s.addEventListener("click", function() { setRating(parseInt(this.dataset.v)); });
        s.addEventListener("mouseenter", function() {
            const v = parseInt(this.dataset.v);
            stars.forEach(function(x, i) { x.style.color = (i + 1) <= v ? "#f0b429" : ""; });
        });
    });
    starInput.addEventListener("mouseleave", function() {
        stars.forEach(function(s) { s.style.color = ""; });
        setRating(parseInt(ratingInput.value) || 5);
    });
}

function updateOrderId() {
    const sel = document.getElementById("productSelect");
    const opt = sel.options[sel.selectedIndex];
    document.getElementById("orderIdInput").value = opt.dataset.order || "";
}

const reviewMediaInput = document.getElementById('reviewMediaInput');
if (reviewMediaInput) {
    reviewMediaInput.addEventListener('change', function() {
        const preview = document.getElementById('reviewMediaPreview');
        preview.innerHTML = '';

        [...this.files].forEach((file) => {
            const isVideo = file.type.startsWith('video/');
            const maxSize = isVideo ? 25 * 1024 * 1024 : 8 * 1024 * 1024;
            if (file.size > maxSize) {
                alert(isVideo ? 'Ukuran video maksimal 25 MB.' : 'Ukuran foto maksimal 8 MB.');
                this.value = '';
                preview.innerHTML = '';
                return;
            }

            const wrapper = document.createElement('div');
            const media = document.createElement(isVideo ? 'video' : 'img');
            media.src = URL.createObjectURL(file);
            if (isVideo) {
                media.controls = true;
                media.muted = true;
            }
            const name = document.createElement('div');
            name.className = 'review-media-name';
            name.textContent = file.name;
            wrapper.append(media, name);
            preview.appendChild(wrapper);
        });

        if (this.files.length > 4) {
            alert('Maksimal pilih 4 file sekaligus.');
            this.value = '';
            preview.innerHTML = '';
        }
    });
}

const editReviewModal = document.getElementById("editReviewModal");
const editStarInput = document.getElementById("editStarInput");
let editStars = [];

if (editStarInput) {
    editStars = editStarInput.querySelectorAll("span");
    editStars.forEach(function(s) {
        s.addEventListener("click", function() {
            const v = parseInt(this.dataset.v);
            document.getElementById("editRatingInput").value = v;
            editStars.forEach(function(x, i) { x.classList.toggle("on", (i + 1) <= v); });
        });
    });
}

function editReview(reviewId, productId, rating, message, tags) {
    document.getElementById("editMessage").value = message;
    document.getElementById("editRatingInput").value = rating;
    document.getElementById("editProductId").value = productId;
    const selectedTags = new Set(Array.isArray(tags) ? tags : []);
    document.querySelectorAll('#editReviewForm input[name="review_tags[]"]').forEach(function(input) {
        input.checked = selectedTags.has(input.value);
    });
    editStars.forEach(function(x, i) { x.classList.toggle("on", (i + 1) <= rating); });
    editReviewModal.classList.add("open");
}

function closeEditReview() {
    editReviewModal.classList.remove("open");
}
</script>

</body>
</html>