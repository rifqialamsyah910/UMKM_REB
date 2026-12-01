<?php
require_once __DIR__ . '/../config/koneksi.php';

if (!is_logged_in()) {
    header('Location: ../login.php');
    exit;
}

if (!is_admin()) {
    header('Location: ../dashboard.php');
    exit;
}

$user_id = (int) $_SESSION['user_id'];

$msg_success = '';
$msg_error   = '';

/*
|--------------------------------------------------------------------------
| KONFIGURASI GAMBAR PRODUK
|--------------------------------------------------------------------------
| Semua upload baru akan disimpan di:
| ../uploads/products/
|
| File lama di ../gam/ tetap bisa ditampilkan.
|--------------------------------------------------------------------------
*/

$product_upload_dir = __DIR__ . '/../uploads/products/';
$product_upload_url = '../uploads/products/';
$legacy_image_dir   = __DIR__ . '/../gam/';
$legacy_image_url   = '../gam/';

/*
|--------------------------------------------------------------------------
| Pastikan folder upload tersedia
|--------------------------------------------------------------------------
*/

if (!is_dir($product_upload_dir)) {
    @mkdir($product_upload_dir, 0755, true);
}

/*
|--------------------------------------------------------------------------
| Helper: URL gambar produk
|--------------------------------------------------------------------------
*/

function get_product_image_url($image)
{
    global $product_upload_dir, $product_upload_url;
    global $legacy_image_dir, $legacy_image_url;

    if (empty($image)) {
        return null;
    }

    $image = basename($image);

    // Prioritas folder uploads/products
    $new_file = $product_upload_dir . $image;

    if (is_file($new_file)) {
        $version = @filemtime($new_file);
        return $product_upload_url . rawurlencode($image) . ($version ? '?v=' . $version : '');
    }

    // Fallback gambar lama di folder gam
    $legacy_file = $legacy_image_dir . $image;

    if (is_file($legacy_file)) {
        $version = @filemtime($legacy_file);
        return $legacy_image_url . rawurlencode($image) . ($version ? '?v=' . $version : '');
    }

    return null;
}

/*
|--------------------------------------------------------------------------
| Helper: hapus gambar hanya dari folder uploads/products
|--------------------------------------------------------------------------
*/

function delete_product_image($image)
{
    global $product_upload_dir;

    if (empty($image)) {
        return;
    }

    $image = basename($image);
    $file = $product_upload_dir . $image;

    if (is_file($file)) {
        @unlink($file);
    }
}

/*
|--------------------------------------------------------------------------
| HANDLE POST
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $action = $_POST['action'] ?? '';

    if ($action === 'create_category') {
        $category_name = trim($_POST['category_name'] ?? '');

        if ($category_name === '') {
            $_SESSION['flash_produk'] = ['error' => 'Nama kategori wajib diisi.'];
            header('Location: produk.php');
            exit;
        }

        $category_check = $pdo->prepare("SELECT id FROM categories WHERE LOWER(name) = LOWER(?) LIMIT 1");
        $category_check->execute([$category_name]);

        if ($category_check->fetch()) {
            $_SESSION['flash_produk'] = ['error' => 'Kategori tersebut sudah tersedia.'];
            header('Location: produk.php');
            exit;
        }

        $category_slug = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '-', $category_name), '-'));
        if ($category_slug === '') {
            $category_slug = 'kategori';
        }

        $slug_check = $pdo->prepare("SELECT id FROM categories WHERE slug = ? LIMIT 1");
        $slug_check->execute([$category_slug]);
        if ($slug_check->fetch()) {
            $category_slug .= '-' . time();
        }

        $create_category = $pdo->prepare("INSERT INTO categories (name, slug) VALUES (?, ?)");
        $create_category->execute([$category_name, $category_slug]);
        $new_category_id = (int) $pdo->lastInsertId();
        $last_category_order = (int) $pdo->query("SELECT COALESCE(MAX(sort_order), 0) FROM categories WHERE id <> " . $new_category_id)->fetchColumn();
        $pdo->prepare("UPDATE categories SET sort_order = ? WHERE id = ?")
            ->execute([$last_category_order + 1, $new_category_id]);

        $_SESSION['flash_produk'] = ['success' => 'Kategori berhasil dibuat.'];
        header('Location: produk.php?new_category=' . $new_category_id);
        exit;
    }

    if ($action === 'delete_category') {
        $category_id = (int) ($_POST['category_id'] ?? 0);
        $category_query = $pdo->prepare("SELECT name FROM categories WHERE id = ? LIMIT 1");
        $category_query->execute([$category_id]);
        $category = $category_query->fetch();

        if (!$category) {
            $_SESSION['flash_produk'] = ['error' => 'Kategori tidak ditemukan.'];
        } elseif (in_array(strtolower($category['name']), ['makanan', 'minuman', 'paket hemat', 'tambahan / extra topping'], true)) {
            $_SESSION['flash_produk'] = ['error' => 'Kategori utama tidak dapat dihapus.'];
        } else {
            try {
                $pdo->beginTransaction();
                $pdo->prepare("UPDATE products SET category_id = NULL WHERE category_id = ?")
                    ->execute([$category_id]);
                $pdo->prepare("DELETE FROM categories WHERE id = ?")
                    ->execute([$category_id]);
                $pdo->commit();
                $_SESSION['flash_produk'] = ['success' => 'Kategori berhasil dihapus. Menu di dalamnya tetap tersimpan tanpa kategori.'];
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $_SESSION['flash_produk'] = ['error' => 'Gagal menghapus kategori.'];
            }
        }

        header('Location: produk.php');
        exit;
    }

    if ($action === 'reorder_products') {
        $order = $_POST['order'] ?? '';
        $ids = array_values(array_filter(array_map('intval', explode(',', $order))));

        if (!empty($ids)) {
            $pdo->beginTransaction();
            try {
                foreach ($ids as $index => $id) {
                    $pdo->prepare("UPDATE products SET sort_order = ? WHERE id = ?")
                        ->execute([$index + 1, $id]);
                }
                $pdo->commit();
                header('Content-Type: application/json');
                echo json_encode(['success' => true]);
                exit;
            } catch (Throwable $e) {
                $pdo->rollBack();
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
                exit;
            }
        }

        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Invalid order data']);
        exit;
    }

    if ($action === 'reorder_categories') {
        $order = $_POST['order'] ?? '';
        $ids = array_values(array_filter(array_map('intval', explode(',', $order))));

        if (!empty($ids)) {
            $pdo->beginTransaction();
            try {
                $update_category_order = $pdo->prepare("UPDATE categories SET sort_order = ? WHERE id = ?");
                foreach ($ids as $index => $id) {
                    $update_category_order->execute([$index + 1, $id]);
                }
                $pdo->commit();
                header('Content-Type: application/json');
                echo json_encode(['success' => true]);
                exit;
            } catch (Throwable $e) {
                $pdo->rollBack();
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => 'Gagal menyimpan urutan kategori.']);
                exit;
            }
        }

        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Urutan kategori tidak valid.']);
        exit;
    }

    /*
    |--------------------------------------------------------------------------
    | SAVE PRODUCT
    |--------------------------------------------------------------------------
    */

    if ($action === 'save_product') {

        $id          = (int) ($_POST['id'] ?? 0);
        $return_mode = ($_POST['product_mode'] ?? 'menu') === 'variasi' ? 'variasi' : 'menu';
        $name        = trim($_POST['name'] ?? '');
        $category_id = (int) ($_POST['category_id'] ?? 0);
        $description = trim($_POST['description'] ?? '');
        $price       = (float) ($_POST['price'] ?? 0);
        $stock       = (int) ($_POST['stock'] ?? 0);
        $threshold   = (int) ($_POST['low_stock_threshold'] ?? 5);
        $is_active   = isset($_POST['is_active']) ? 1 : 0;
        $variation_category_id = (int) $pdo->query("SELECT id FROM categories WHERE slug = 'tambahan-extra-topping' LIMIT 1")->fetchColumn();

        if ($id === 0 && $category_id <= 0) {

            $msg_error = 'Pilih kategori untuk produk baru.';

        } elseif ($category_id > 0 && !$pdo->query("SELECT id FROM categories WHERE id = " . $category_id)->fetch()) {

            $msg_error = 'Kategori yang dipilih tidak valid.';

        } elseif ($category_id > 0 && (($return_mode === 'variasi' && $category_id !== $variation_category_id) || ($return_mode === 'menu' && $category_id === $variation_category_id))) {

            $msg_error = 'Kategori tidak sesuai dengan jenis yang sedang dikelola.';

        } elseif ($name === '') {

            $msg_error = 'Nama produk wajib diisi.';

        } elseif ($price <= 0) {

            $msg_error = 'Harga produk harus lebih dari 0.';

        } elseif ($stock < 0) {

            $msg_error = 'Stok tidak boleh negatif.';

        } elseif ($threshold < 0) {

            $msg_error = 'Batas stok rendah tidak boleh negatif.';

        } else {

            /*
            |--------------------------------------------------------------------------
            | SLUG
            |--------------------------------------------------------------------------
            */

            $slug_base = strtolower(
                trim(
                    preg_replace(
                        '/[^a-zA-Z0-9]+/',
                        '-',
                        $name
                    ),
                    '-'
                )
            );

            if ($slug_base === '') {
                $slug_base = 'produk';
            }

            if ($id > 0) {

                $old = $pdo->prepare(
                    "SELECT slug, image
                     FROM products
                     WHERE id = ?"
                );

                $old->execute([$id]);
                $old_product = $old->fetch();

                if (!$old_product) {
                    $msg_error = 'Produk tidak ditemukan.';
                } else {

                    /*
                    |--------------------------------------------------------------------------
                    | Saat edit, slug lama dipertahankan.
                    |--------------------------------------------------------------------------
                    */

                    $slug = $old_product['slug'] ?: $slug_base;
                }

            } else {

                $slug = $slug_base;

                /*
                |--------------------------------------------------------------------------
                | Pastikan slug unik
                |--------------------------------------------------------------------------
                */

                $slug_check = $pdo->prepare(
                    "SELECT id
                     FROM products
                     WHERE slug = ?
                     LIMIT 1"
                );

                $slug_check->execute([$slug]);

                if ($slug_check->fetch()) {

                    $slug = $slug_base . '-' . time();

                    /*
                    | Kalau masih bentrok, tambahkan random string.
                    */

                    $slug_check->execute([$slug]);

                    if ($slug_check->fetch()) {
                        $slug = $slug_base . '-' . time() . '-' . random_int(100, 999);
                    }
                }
            }

            /*
            |--------------------------------------------------------------------------
            | GAMBAR LAMA
            |--------------------------------------------------------------------------
            */

            $existing_image = trim($_POST['existing_image'] ?? '');
            $image_name = $existing_image !== '' ? basename($existing_image) : null;

            /*
            |--------------------------------------------------------------------------
            | UPLOAD GAMBAR
            |--------------------------------------------------------------------------
            */

            if (
                isset($_FILES['image']) &&
                !empty($_FILES['image']['name']) &&
                $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE
            ) {

                $file = $_FILES['image'];

                if ($file['error'] !== UPLOAD_ERR_OK) {

                    $msg_error = 'Gagal mengunggah gambar. Kode error: ' . $file['error'];

                } elseif (!is_uploaded_file($file['tmp_name'])) {

                    $msg_error = 'File gambar tidak valid.';

                } elseif ($file['size'] > 8 * 1024 * 1024) {

                    $msg_error = 'Ukuran gambar maksimal 8 MB.';

                } else {

                    /*
                    |--------------------------------------------------------------------------
                    | Validasi MIME
                    |--------------------------------------------------------------------------
                    */

                    $finfo = new finfo(FILEINFO_MIME_TYPE);
                    $mime  = $finfo->file($file['tmp_name']);

                    $allowed_mimes = [
                        'image/jpeg' => 'jpg',
                        'image/png'  => 'png',
                        'image/webp' => 'webp',
                        'image/gif'  => 'gif',
                    ];

                    if (!isset($allowed_mimes[$mime])) {

                        $msg_error = 'Format gambar harus JPG, PNG, WEBP, atau GIF.';

                    } else {

                        $extension = $allowed_mimes[$mime];

                        /*
                        |--------------------------------------------------------------------------
                        | Pastikan folder upload tersedia
                        |--------------------------------------------------------------------------
                        */

                        if (!is_dir($product_upload_dir)) {
                            @mkdir($product_upload_dir, 0755, true);
                        }

                        if (!is_dir($product_upload_dir) || !is_writable($product_upload_dir)) {

                            $msg_error =
                                'Folder uploads/products tidak tersedia atau tidak memiliki permission tulis.';

                        } else {

                            /*
                            |--------------------------------------------------------------------------
                            | Nama file benar-benar unik
                            |--------------------------------------------------------------------------
                            */

                            try {
                                $random_name = bin2hex(random_bytes(8));
                            } catch (Exception $e) {
                                $random_name = uniqid();
                            }

                            $new_name =
                                'product_' .
                                date('Ymd_His') .
                                '_' .
                                $random_name .
                                '.' .
                                $extension;

                            $target = $product_upload_dir . $new_name;

                            if (move_uploaded_file($file['tmp_name'], $target)) {

                                /*
                                |--------------------------------------------------------------------------
                                | Hapus gambar lama jika berasal dari uploads/products
                                |--------------------------------------------------------------------------
                                */

                                if (
                                    $image_name &&
                                    is_file($product_upload_dir . basename($image_name))
                                ) {
                                    @unlink(
                                        $product_upload_dir . basename($image_name)
                                    );
                                }

                                $image_name = $new_name;

                            } else {

                                $msg_error =
                                    'Gagal menyimpan gambar ke folder uploads/products/.';
                            }
                        }
                    }
                }
            }

            /*
            |--------------------------------------------------------------------------
            | SIMPAN DATABASE
            |--------------------------------------------------------------------------
            */

            if ($msg_error === '') {

                try {

                    $pdo->beginTransaction();

                    if ($id > 0) {

                        /*
                        |--------------------------------------------------------------------------
                        | Ambil stok lama
                        |--------------------------------------------------------------------------
                        */

                        $old_stmt = $pdo->prepare(
                            "SELECT stock
                             FROM products
                             WHERE id = ?
                             FOR UPDATE"
                        );

                        $old_stmt->execute([$id]);
                        $old_stock_value = $old_stmt->fetchColumn();

                        if ($old_stock_value === false) {
                            throw new Exception('Produk tidak ditemukan.');
                        }

                        $old_stock = (int) $old_stock_value;

                        /*
                        |--------------------------------------------------------------------------
                        | Update produk
                        |--------------------------------------------------------------------------
                        */

                        $update = $pdo->prepare(
                            "UPDATE products
                             SET
                                category_id = ?,
                                name = ?,
                                slug = ?,
                                description = ?,
                                price = ?,
                                stock = ?,
                                low_stock_threshold = ?,
                                image = ?,
                                is_active = ?
                             WHERE id = ?"
                        );

                        $update->execute([
                            $category_id ?: null,
                            $name,
                            $slug,
                            $description,
                            $price,
                            $stock,
                            $threshold,
                            $image_name,
                            $is_active,
                            $id
                        ]);

                        /*
                        |--------------------------------------------------------------------------
                        | Catat perubahan stok
                        |--------------------------------------------------------------------------
                        */

                        if ($stock !== $old_stock) {

                            $diff = $stock - $old_stock;

                            $type = $diff > 0
                                ? 'in'
                                : 'out';

                            $history = $pdo->prepare(
                                "INSERT INTO stock_history
                                (
                                    product_id,
                                    change_type,
                                    quantity,
                                    stock_after,
                                    reference,
                                    notes
                                )
                                VALUES (?, ?, ?, ?, ?, ?)"
                            );

                            $history->execute([
                                $id,
                                $type,
                                abs($diff),
                                $stock,
                                'admin-edit',
                                'Diubah manual oleh admin'
                            ]);
                        }

                        $msg_success = 'Produk berhasil diperbarui.';

                    } else {

                        /*
                        |--------------------------------------------------------------------------
                        | Insert produk baru
                        |--------------------------------------------------------------------------
                        */

                        $sort_order = (int) $pdo->query(
                            "SELECT COALESCE(MAX(sort_order), 0) + 1
                             FROM products"
                        )->fetchColumn();

                        $insert = $pdo->prepare(
                            "INSERT INTO products
                            (
                                category_id,
                                name,
                                slug,
                                description,
                                price,
                                stock,
                                low_stock_threshold,
                                image,
                                is_active,
                                sort_order
                            )
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                        );

                        $insert->execute([
                            $category_id ?: null,
                            $name,
                            $slug,
                            $description,
                            $price,
                            $stock,
                            $threshold,
                            $image_name,
                            $is_active,
                            $sort_order
                        ]);

                        $new_id = (int) $pdo->lastInsertId();

                        /*
                        |--------------------------------------------------------------------------
                        | Catat stok awal
                        |--------------------------------------------------------------------------
                        */

                        if ($stock > 0) {

                            $history = $pdo->prepare(
                                "INSERT INTO stock_history
                                (
                                    product_id,
                                    change_type,
                                    quantity,
                                    stock_after,
                                    reference,
                                    notes
                                )
                                VALUES (?, 'in', ?, ?, 'initial', ?)"
                            );

                            $history->execute([
                                $new_id,
                                $stock,
                                $stock,
                                'Stok awal produk baru'
                            ]);
                        }

                        $msg_success = 'Produk baru berhasil ditambahkan.';
                    }

                    $pdo->commit();

                } catch (Throwable $e) {

                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }

                    $msg_error = 'Gagal menyimpan produk: ' . $e->getMessage();
                }
            }
        }

        $_SESSION['flash_produk'] = [
            'success' => $msg_success,
            'error'   => $msg_error
        ];

        header('Location: produk.php?jenis=' . $return_mode);
        exit;
    }

    /*
    |--------------------------------------------------------------------------
    | DELETE PRODUCT
    |--------------------------------------------------------------------------
    */

    elseif ($action === 'delete_product') {

        $id = (int) ($_POST['id'] ?? 0);

        if ($id <= 0) {

            $_SESSION['flash_produk'] = [
                'error' => 'ID produk tidak valid.'
            ];

            header('Location: produk.php');
            exit;
        }

        $stmt = $pdo->prepare(
            "SELECT image
             FROM products
             WHERE id = ?"
        );

        $stmt->execute([$id]);
        $img = $stmt->fetchColumn();

        if ($img === false) {

            $_SESSION['flash_produk'] = [
                'error' => 'Produk tidak ditemukan.'
            ];

            header('Location: produk.php');
            exit;
        }

        /*
        |--------------------------------------------------------------------------
        | Cek apakah pernah dibeli
        |--------------------------------------------------------------------------
        */

        $cek = $pdo->prepare(
            "SELECT COUNT(*)
             FROM order_items
             WHERE product_id = ?"
        );

        $cek->execute([$id]);

        $pernah_dibeli = (int) $cek->fetchColumn();

        if ($pernah_dibeli > 0) {

            $_SESSION['flash_produk'] = [
                'error' =>
                    'Produk tidak bisa dihapus karena sudah pernah dibeli. ' .
                    'Nonaktifkan saja lewat tombol slider.'
            ];

        } else {

            try {

                $pdo->beginTransaction();

                $pdo->prepare(
                    "DELETE FROM cart
                     WHERE product_id = ?"
                )->execute([$id]);

                $pdo->prepare(
                    "DELETE FROM stock_history
                     WHERE product_id = ?"
                )->execute([$id]);

                $pdo->prepare(
                    "DELETE FROM products
                     WHERE id = ?"
                )->execute([$id]);

                /*
                |--------------------------------------------------------------------------
                | Hapus file gambar
                |--------------------------------------------------------------------------
                */

                if ($img) {
                    delete_product_image($img);
                }

                $pdo->commit();

                $_SESSION['flash_produk'] = [
                    'success' => 'Produk berhasil dihapus.'
                ];

            } catch (Throwable $e) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                $_SESSION['flash_produk'] = [
                    'error' => 'Gagal hapus: ' . $e->getMessage()
                ];
            }
        }

        header('Location: produk.php');
        exit;
    }

    /*
    |--------------------------------------------------------------------------
    | TOGGLE ACTIVE
    |--------------------------------------------------------------------------
    */

    elseif ($action === 'toggle_active') {

        $id = (int) ($_POST['id'] ?? 0);

        $stmt = $pdo->prepare(
            "UPDATE products
             SET is_active = 1 - is_active
             WHERE id = ?"
        );

        $stmt->execute([$id]);

        $_SESSION['flash_produk'] = [
            'success' => 'Status produk berhasil diubah.'
        ];

        header('Location: produk.php');
        exit;
    }
}

/*
|--------------------------------------------------------------------------
| FLASH MESSAGE
|--------------------------------------------------------------------------
*/

if (!empty($_SESSION['flash_produk'])) {

    $msg_success =
        $_SESSION['flash_produk']['success'] ?? '';

    $msg_error =
        $_SESSION['flash_produk']['error'] ?? '';

    unset($_SESSION['flash_produk']);
}

/*
|--------------------------------------------------------------------------
| DATA KATEGORI
|--------------------------------------------------------------------------
*/

foreach (['Makanan', 'Minuman', 'Paket Hemat'] as $default_category_name) {
    $category_exists = $pdo->prepare("SELECT id FROM categories WHERE LOWER(name) = LOWER(?) LIMIT 1");
    $category_exists->execute([$default_category_name]);

    if (!$category_exists->fetch()) {
        $default_slug = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '-', $default_category_name), '-'));
        $slug_exists = $pdo->prepare("SELECT id FROM categories WHERE slug = ? LIMIT 1");
        $slug_exists->execute([$default_slug]);

        if ($slug_exists->fetch()) {
            $default_slug .= '-' . time();
        }

        $insert_category = $pdo->prepare("INSERT INTO categories (name, slug) VALUES (?, ?)");
        $insert_category->execute([$default_category_name, $default_slug]);
    }
}

$extra_category_name = 'Tambahan / Extra Topping';
$extra_category_check = $pdo->prepare("SELECT id FROM categories WHERE LOWER(name) = LOWER(?) LIMIT 1");
$extra_category_check->execute([$extra_category_name]);
$extra_category = $extra_category_check->fetch();

$legacy_extra_check = $pdo->prepare("SELECT id FROM categories WHERE LOWER(name) = LOWER('Tambahan') LIMIT 1");
$legacy_extra_check->execute();
$legacy_extra = $legacy_extra_check->fetch();

if (!$extra_category && $legacy_extra) {
    $pdo->prepare("UPDATE categories SET name = ?, slug = 'tambahan-extra-topping' WHERE id = ?")
        ->execute([$extra_category_name, $legacy_extra['id']]);
} elseif (!$extra_category) {
    $pdo->prepare("INSERT INTO categories (name, slug) VALUES (?, 'tambahan-extra-topping')")
        ->execute([$extra_category_name]);
} elseif ($legacy_extra) {
    $pdo->prepare("UPDATE products SET category_id = ? WHERE category_id = ?")
        ->execute([$extra_category['id'], $legacy_extra['id']]);
    $pdo->prepare("DELETE FROM categories WHERE id = ?")
        ->execute([$legacy_extra['id']]);
}

$food_category = $pdo->prepare("SELECT id FROM categories WHERE LOWER(name) = LOWER('Makanan') LIMIT 1");
$food_category->execute();
$food_category_id = (int) $food_category->fetchColumn();

$legacy_food_categories = $pdo->query("SELECT id FROM categories WHERE LOWER(name) IN ('bebek goreng', 'ayam goreng')")->fetchAll(PDO::FETCH_COLUMN);
if ($legacy_food_categories) {
    $move_legacy_food = $pdo->prepare("UPDATE products SET category_id = ? WHERE category_id = ?");
    $delete_legacy_food = $pdo->prepare("DELETE FROM categories WHERE id = ?");

    foreach ($legacy_food_categories as $legacy_food_id) {
        $move_legacy_food->execute([$food_category_id, $legacy_food_id]);
        $delete_legacy_food->execute([$legacy_food_id]);
    }
}

$columns = $pdo->query("SHOW COLUMNS FROM products LIKE 'sort_order'")->fetch();
if (!$columns) {
    $pdo->exec("ALTER TABLE products ADD COLUMN sort_order INT NOT NULL DEFAULT 0 AFTER low_stock_threshold");
    $pdo->exec("UPDATE products SET sort_order = id WHERE sort_order = 0 OR sort_order IS NULL");
}

$category_order_column = $pdo->query("SHOW COLUMNS FROM categories LIKE 'sort_order'")->fetch();
if (!$category_order_column) {
    $pdo->exec("ALTER TABLE categories ADD COLUMN sort_order INT NOT NULL DEFAULT 0 AFTER slug");
    $pdo->exec("UPDATE categories SET sort_order = id WHERE sort_order = 0 OR sort_order IS NULL");
}

$kategori_list = $pdo
    ->query(
        "SELECT c.id, c.name, c.sort_order, COUNT(p.id) AS product_count
         FROM categories c
         LEFT JOIN products p ON p.category_id = c.id
         GROUP BY c.id, c.name, c.sort_order
         ORDER BY c.sort_order ASC, c.id ASC"
    )
    ->fetchAll();

$variation_category_id = (int) $pdo->query("SELECT id FROM categories WHERE slug = 'tambahan-extra-topping' LIMIT 1")->fetchColumn();
$product_mode = ($_GET['jenis'] ?? 'menu') === 'variasi' ? 'variasi' : 'menu';
$kategori_tampil = array_values(array_filter($kategori_list, function ($category) use ($variation_category_id, $product_mode) {
    return $product_mode === 'variasi'
        ? (int) $category['id'] === $variation_category_id
        : (int) $category['id'] !== $variation_category_id;
}));

/*
|--------------------------------------------------------------------------
| FILTER
|--------------------------------------------------------------------------
*/

$filter_kategori = $_GET['kategori'] ?? 'semua';
$filter_search   = trim($_GET['q'] ?? '');
$filter_status   = $_GET['status'] ?? 'semua';

/*
|--------------------------------------------------------------------------
| QUERY PRODUK
|--------------------------------------------------------------------------
*/

$sql = "
    SELECT
        p.*,
        c.name AS category_name
    FROM products p
    LEFT JOIN categories c
        ON c.id = p.category_id
    WHERE 1 = 1
";

$params = [];

if ($variation_category_id > 0) {
    if ($product_mode === 'variasi') {
        $sql .= " AND p.category_id = ?";
    } else {
        $sql .= " AND (p.category_id IS NULL OR p.category_id <> ?)";
    }
    $params[] = $variation_category_id;
}

if (
    $filter_kategori !== 'semua' &&
    $filter_kategori !== ''
) {

    $sql .= " AND p.category_id = ?";

    $params[] = (int) $filter_kategori;
}

if ($filter_search !== '') {

    $sql .= " AND p.name LIKE ?";

    $params[] = '%' . $filter_search . '%';
}

if ($filter_status === 'aktif') {

    $sql .= " AND p.is_active = 1";

} elseif ($filter_status === 'nonaktif') {

    $sql .= " AND p.is_active = 0";

} elseif ($filter_status === 'stok_rendah') {

    $sql .= "
        AND p.is_active = 1
        AND p.stock <= p.low_stock_threshold
    ";
}

$sql .= " ORDER BY p.sort_order ASC, p.created_at DESC, p.id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);

$products = $stmt->fetchAll();

/*
|--------------------------------------------------------------------------
| DATA PRODUK UNTUK JAVASCRIPT
|--------------------------------------------------------------------------
*/

$products_js = [];

foreach ($products as $p) {

    $image_url = get_product_image_url(
        $p['image'] ?? ''
    );

    $products_js[$p['id']] = [
        'id'                  => (int) $p['id'],
        'name'                => $p['name'],
        'category_id'         => $p['category_id'],
        'description'         => $p['description'],
        'price'               => $p['price'],
        'stock'               => (int) $p['stock'],
        'low_stock_threshold' => (int) $p['low_stock_threshold'],
        'image'               => $p['image'],
        'image_url'           => $image_url,
        'is_active'           => (int) $p['is_active'],
    ];
}

/*
|--------------------------------------------------------------------------
| STATISTIK
|--------------------------------------------------------------------------
*/

$total_produk = (int) $pdo
    ->query(
        "SELECT COUNT(*)
         FROM products p
         WHERE " . ($product_mode === 'variasi' ? "p.category_id = " . $variation_category_id : "(p.category_id IS NULL OR p.category_id <> " . $variation_category_id . ")")
    )
    ->fetchColumn();

$total_aktif = (int) $pdo
    ->query(
        "SELECT COUNT(*)
         FROM products
         WHERE is_active = 1 AND " . ($product_mode === 'variasi' ? "category_id = " . $variation_category_id : "(category_id IS NULL OR category_id <> " . $variation_category_id . ")")
    )
    ->fetchColumn();

$total_nonaktif = (int) $pdo
    ->query(
        "SELECT COUNT(*)
         FROM products
         WHERE is_active = 0 AND " . ($product_mode === 'variasi' ? "category_id = " . $variation_category_id : "(category_id IS NULL OR category_id <> " . $variation_category_id . ")")
    )
    ->fetchColumn();

$total_stok_rendah = (int) $pdo
    ->query(
        "SELECT COUNT(*)
         FROM products
         WHERE is_active = 1
         AND stock <= low_stock_threshold
         AND " . ($product_mode === 'variasi' ? "category_id = " . $variation_category_id : "(category_id IS NULL OR category_id <> " . $variation_category_id . ")")
    )
    ->fetchColumn();

$page_title    = 'Kelola Produk';
$current_page  = 'produk';

$extra_head =
    '<link rel="stylesheet"
    href="https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.6.1/cropper.min.css">';

$extra_script =
    '<script src="https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.6.1/cropper.min.js"></script>';

ob_start();
?>

<style>
.produk-header{
    display:flex;
    justify-content:space-between;
    align-items:flex-start;
    gap:14px;
    flex-wrap:wrap;
    margin-bottom:22px
}

.btn-tambah{
    display:inline-flex;
    align-items:center;
    gap:8px;
    padding:12px 20px;
    background:var(--green);
    color:#fff;
    border:none;
    border-radius:11px;
    font-size:13.5px;
    font-weight:600;
    cursor:pointer;
    transition:.25s;
    font-family:inherit
}

.btn-tambah:hover{
    background:var(--green-dark);
    transform:translateY(-2px);
    box-shadow:0 8px 20px rgba(33,75,59,.25)
}

.mini-stat{
    display:grid;
    grid-template-columns:repeat(4,1fr);
    gap:12px;
    margin-bottom:22px
}

.ms-card{
    background:#fff;
    border:1px solid var(--border);
    border-radius:12px;
    padding:14px 16px;
    display:flex;
    align-items:center;
    gap:12px
}

.ms-icon{
    width:38px;
    height:38px;
    border-radius:10px;
    display:grid;
    place-items:center;
    color:#fff;
    flex-shrink:0
}

.ms-icon.g{
    background:linear-gradient(135deg,#2c6650,#1a4636)
}

.ms-icon.gr{
    background:linear-gradient(135deg,#6b7280,#4b5563)
}

.ms-icon.r{
    background:linear-gradient(135deg,#e5544a,#b0322a)
}

.ms-icon svg{
    width:19px;
    height:19px
}

.ms-val{
    font-family:var(--serif);
    font-size:19px;
    font-weight:700;
    color:var(--green)
}

.ms-lbl{
    font-size:11px;
    color:var(--muted);
    margin-top:2px
}

.filter-bar{
    background:#fff;
    border:1px solid var(--border);
    border-radius:13px;
    padding:14px;
    display:flex;
    gap:10px;
    flex-wrap:wrap;
    margin-bottom:20px;
    align-items:center
}

.product-mode-tabs{
    display:flex;
    gap:6px;
    border-bottom:1px solid var(--border);
    margin-bottom:18px
}

.product-mode-tabs a{
    padding:11px 16px;
    color:var(--muted);
    text-decoration:none;
    font-size:13px;
    font-weight:600;
    border-bottom:2px solid transparent
}

.product-mode-tabs a.active{color:var(--green);border-bottom-color:var(--green)}

.category-panel{
    background:#fff;
    border:1px solid var(--border);
    border-radius:14px;
    overflow:hidden;
    margin-bottom:20px
}

.category-panel h3{
    margin:0;
    padding:17px 20px;
    background:#f4f6f3;
    border-bottom:1px solid var(--border);
    font-family:var(--serif);
    font-size:18px;
    color:var(--text)
}

.category-list{
    display:grid;
    grid-template-columns:repeat(2,minmax(0,1fr))
}

.category-item{
    display:flex;
    align-items:stretch;
    border-bottom:1px solid #f0f2ef;
    transition:background .2s
}

.category-sort-item{cursor:grab;transition:opacity .2s,background .2s}
.category-sort-item.dragging{opacity:.5}
.category-sort-item.drag-over{outline:2px dashed rgba(33,75,59,.7);outline-offset:-2px}

.category-item:nth-child(odd){
    border-right:1px solid #f0f2ef
}

.category-item.selected,.category-item:hover{
    background:#f2f7f3;
    color:var(--green)
}

.category-item-link{
    flex:1;
    min-width:0;
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:12px;
    padding:14px 20px;
    color:inherit;
    text-decoration:none
}

.category-item-name{font-weight:600}
.category-item-count{font-size:12px;color:var(--muted)}

.category-delete-form{
    display:flex;
    align-items:center;
    padding:0 12px
}

.category-delete-btn{
    width:34px;
    height:34px;
    display:grid;
    place-items:center;
    border:1px solid transparent;
    border-radius:8px;
    background:transparent;
    color:#8a2920;
    cursor:pointer
}

.category-delete-btn:hover{
    background:#fdeeec;
    border-color:#f4c7c1
}

.category-delete-btn svg{width:16px;height:16px}

.category-actions{
    display:flex;
    justify-content:flex-end;
    padding:12px 16px
}

.category-picker-list{
    display:grid;
    gap:8px;
    max-height:280px;
    overflow:auto;
    margin-bottom:18px
}

.category-choice{
    display:flex;
    justify-content:space-between;
    align-items:center;
    padding:13px 14px;
    border:1px solid var(--border);
    border-radius:9px;
    background:#fff;
    color:var(--text);
    font:inherit;
    font-size:14px;
    font-weight:600;
    cursor:pointer;
    text-align:left
}

.category-choice:hover{border-color:var(--green);background:#f5f8f5}
.category-create{border-top:1px solid var(--border);padding-top:16px}
.category-create h4{margin:0 0 12px;font-size:14px}
.category-create .form-field{margin-bottom:12px}

.filter-search{
    flex:1;
    min-width:200px;
    height:42px;
    border:1px solid var(--border);
    border-radius:10px;
    padding:0 14px;
    background:#fdfdfc;
    font-size:13px;
    outline:none
}

.filter-search:focus{
    border-color:var(--green);
    background:#fff;
    box-shadow:0 0 0 3px rgba(33,75,59,.08)
}

.filter-select{
    height:42px;
    padding:0 14px;
    border:1px solid var(--border);
    border-radius:10px;
    background:#fdfdfc;
    font-size:13px;
    outline:none;
    cursor:pointer;
    font-family:inherit
}

.filter-btn{
    height:42px;
    padding:0 18px;
    background:var(--green);
    color:#fff;
    border:none;
    border-radius:10px;
    font-size:13px;
    font-weight:600;
    cursor:pointer;
    font-family:inherit;
    display:inline-flex;
    align-items:center;
    gap:6px
}

.filter-btn:hover{
    background:var(--green-dark)
}

.filter-reset{
    height:42px;
    padding:0 16px;
    background:#fff;
    color:#666;
    border:1px solid var(--border);
    border-radius:10px;
    font-size:13px;
    font-weight:600;
    text-decoration:none;
    display:inline-flex;
    align-items:center;
    gap:6px
}

.table-wrap{
    background:#fff;
    border:1px solid var(--border);
    border-radius:14px;
    overflow:hidden
}

.table-wrap table{
    width:100%;
    border-collapse:collapse
}

.table-wrap th{
    padding:14px 16px;
    text-align:left;
    font-size:11.5px;
    font-weight:700;
    color:var(--muted);
    text-transform:uppercase;
    letter-spacing:.5px;
    background:#fafcf9;
    border-bottom:1px solid var(--border);
    white-space:nowrap
}

.table-wrap td{
    padding:14px 16px;
    border-bottom:1px solid #f4f6f3;
    font-size:13.5px;
    vertical-align:middle
}

.table-wrap tr:last-child td{
    border-bottom:none
}

.table-wrap tr:hover td{
    background:#fafcf9
}

.prod-cell{
    display:flex;
    align-items:center;
    gap:12px
}

.prod-img{
    width:52px;
    height:52px;
    border-radius:10px;
    background:#f0f3ef;
    overflow:hidden;
    flex-shrink:0;
    border:1px solid var(--border)
}

.prod-img img{
    width:100%;
    height:100%;
    object-fit:cover;
    display:block
}

.prod-img .ph{
    width:100%;
    height:100%;
    display:grid;
    place-items:center;
    color:#adb8ae
}

.prod-img .ph svg{
    width:22px;
    height:22px
}

.prod-name{
    font-weight:600;
    font-size:13.5px;
    white-space:nowrap;
    overflow:hidden;
    text-overflow:ellipsis;
    max-width:260px
}

.prod-cat{
    font-size:11.5px;
    color:var(--muted);
    margin-top:3px
}

.price-cell{
    font-weight:700;
    color:var(--green);
    white-space:nowrap
}

.stock-pill{
    display:inline-flex;
    padding:5px 11px;
    border-radius:20px;
    font-size:11.5px;
    font-weight:700;
    white-space:nowrap
}

.stock-pill.low{
    background:#fee2e2;
    color:#991b1b
}

.stock-pill.med{
    background:#fef3c7;
    color:#92400e
}

.stock-pill.ok{
    background:#d1fae5;
    color:#065f46
}

.stock-pill.habis{
    background:#fee2e2;
    color:#991b1b
}

.status-toggle{
    position:relative;
    display:inline-block;
    width:42px;
    height:24px;
    cursor:pointer
}

.status-toggle input{
    opacity:0;
    width:0;
    height:0
}

.slider{
    position:absolute;
    inset:0;
    background:#d5dbd4;
    border-radius:24px;
    transition:.3s
}

.slider:before{
    content:"";
    position:absolute;
    height:18px;
    width:18px;
    left:3px;
    bottom:3px;
    background:#fff;
    border-radius:50%;
    transition:.3s
}

.status-toggle input:checked + .slider{
    background:var(--green)
}

.status-toggle input:checked + .slider:before{
    transform:translateX(18px)
}

.actions{
    display:flex;
    gap:6px;
    justify-content:flex-end
}

.act-btn{
    width:34px;
    height:34px;
    border-radius:8px;
    border:1px solid var(--border);
    background:#fff;
    color:#666;
    display:grid;
    place-items:center;
    cursor:pointer;
    transition:.2s
}

.act-btn:hover{
    background:var(--green-light);
    color:var(--green);
    border-color:var(--green)
}

.act-btn.danger:hover{
    background:#fdeeec;
    color:var(--red);
    border-color:#f4c7c1
}

.act-btn svg{
    width:15px;
    height:15px
}

.empty-row{
    padding:60px 20px;
    text-align:center;
    color:var(--muted);
    font-size:13.5px
}

.empty-row strong{
    display:block;
    color:var(--text);
    font-size:16px;
    margin-bottom:6px;
    font-family:var(--serif)
}

.modal-overlay{
    position:fixed;
    inset:0;
    background:rgba(15,25,20,.6);
    backdrop-filter:blur(4px);
    z-index:2000;
    display:none;
    align-items:flex-start;
    justify-content:center;
    padding:20px;
    overflow-y:auto
}

.modal-overlay.open{
    display:flex
}

.modal{
    background:#fff;
    border-radius:18px;
    width:min(640px,100%);
    margin:auto;
    padding:28px;
    box-shadow:0 30px 80px rgba(0,0,0,.35);
    animation:slideUp .3s ease;
    position:relative
}

@keyframes slideUp{
    from{
        transform:translateY(20px);
        opacity:0
    }
    to{
        transform:none;
        opacity:1
    }
}

.modal h3{
    font-family:var(--serif);
    color:var(--green);
    font-size:22px;
    margin-bottom:5px
}

.modal .modal-sub{
    color:var(--muted);
    font-size:13px;
    margin-bottom:22px
}

.modal-close{
    position:absolute;
    top:14px;
    right:14px;
    width:34px;
    height:34px;
    border-radius:50%;
    border:none;
    background:#f4f6f3;
    cursor:pointer;
    display:grid;
    place-items:center;
    color:#666
}

.modal-close:hover{
    background:#e8ece6
}

.modal-close svg{
    width:18px;
    height:18px
}

.form-grid{
    display:grid;
    grid-template-columns:1fr 1fr;
    gap:14px
}

.form-field{
    display:flex;
    flex-direction:column
}

.form-field.full{
    grid-column:1/-1
}

.form-field label{
    font-size:12.5px;
    font-weight:600;
    margin-bottom:7px;
    color:var(--text)
}

.form-field input,
.form-field select,
.form-field textarea{
    width:100%;
    padding:11px 13px;
    border:1px solid var(--border);
    border-radius:10px;
    outline:none;
    font-size:13.5px;
    background:#fdfdfc;
    font-family:inherit;
    transition:.2s
}

.form-field input:focus,
.form-field select:focus,
.form-field textarea:focus{
    border-color:var(--green);
    background:#fff;
    box-shadow:0 0 0 3px rgba(33,75,59,.08)
}

.form-field textarea{
    resize:vertical;
    min-height:80px
}

.img-upload-box{
    border:2px dashed var(--border);
    border-radius:12px;
    padding:14px;
    text-align:center;
    cursor:pointer;
    transition:.2s;
    background:#fafcf9
}

.img-upload-box:hover{
    border-color:var(--green);
    background:var(--green-light)
}

.img-preview{
    width:150px;
    height:150px;
    margin:0 auto 10px;
    border-radius:12px;
    overflow:hidden;
    background:#f0f3ef;
    display:grid;
    place-items:center;
    color:#adb8ae;
    border:1px solid var(--border)
}

.img-preview img{
    width:100%;
    height:100%;
    object-fit:cover;
    display:block
}

.img-preview svg{
    width:38px;
    height:38px
}

.img-hint{
    font-size:11.5px;
    color:var(--muted);
    margin-top:6px
}

.checkbox-row{
    display:flex;
    align-items:center;
    gap:9px;
    padding:10px 12px;
    background:#fafcf9;
    border-radius:10px;
    cursor:pointer
}

.checkbox-row input{
    width:18px;
    height:18px;
    accent-color:var(--green);
    cursor:pointer
}

.modal-actions{
    display:flex;
    gap:10px;
    margin-top:22px;
    justify-content:flex-end
}

.btn-cancel{
    padding:11px 22px;
    background:#fff;
    color:#666;
    border:1px solid var(--border);
    border-radius:10px;
    font-size:13.5px;
    font-weight:600;
    cursor:pointer;
    font-family:inherit
}

.btn-cancel:hover{
    background:#f4f6f3
}

.btn-save{
    padding:11px 22px;
    background:var(--green);
    color:#fff;
    border:none;
    border-radius:10px;
    font-size:13.5px;
    font-weight:600;
    cursor:pointer;
    font-family:inherit;
    display:inline-flex;
    align-items:center;
    gap:8px
}

.btn-save:hover{
    background:var(--green-dark)
}

#cropModal{
    z-index:2100
}

.crop-tools{
    display:flex;
    gap:8px;
    flex-wrap:wrap;
    margin-bottom:14px;
    justify-content:center
}

.crop-btn{
    display:inline-flex;
    align-items:center;
    gap:6px;
    padding:9px 14px;
    background:#fff;
    border:1px solid var(--border);
    border-radius:8px;
    font-size:12.5px;
    font-weight:600;
    color:var(--green);
    cursor:pointer;
    transition:.2s;
    font-family:inherit
}

.crop-btn:hover{
    background:var(--green-light);
    border-color:var(--green)
}

@media(max-width:820px){

    .mini-stat{
        grid-template-columns:repeat(2,1fr)
    }

    .form-grid{
        grid-template-columns:1fr
    }

    .table-wrap{
        overflow-x:auto
    }

    .table-wrap table{
        min-width:800px
    }
}

@media(max-width:480px){

    .mini-stat{
        grid-template-columns:1fr
    }

    .modal{
        padding:22px
    }

    .category-list{grid-template-columns:1fr}
    .category-item:nth-child(odd){border-right:none}
}
</style>

<div class="page-header">
    <h2><?= $product_mode === 'variasi' ? 'Kelola Variasi Menu' : 'Kelola Menu' ?></h2>
    <p><?= $product_mode === 'variasi' ? 'Atur tambahan opsional seperti nasi dan topping.' : 'Tambah, edit, dan atur menu yang dijual di toko Anda.' ?></p>
</div>

<?php if ($msg_success || $msg_error): ?>

    <div style="margin-bottom:18px">

        <?php if ($msg_success): ?>

            <div
                class="alert-auto"
                style="
                    display:flex;
                    align-items:center;
                    gap:12px;
                    padding:14px 18px;
                    border-radius:12px;
                    background:#e8f3ec;
                    border:1px solid rgba(33,75,59,.25);
                    color:#1a4a35;
                    font-size:13.5px
                "
            >

                <svg
                    class="svg-icon"
                    viewBox="0 0 24 24"
                    style="stroke:#1a4a35"
                >
                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                    <polyline points="22 4 12 14.01 9 11.01"></polyline>
                </svg>

                <?= e($msg_success) ?>

            </div>

        <?php endif; ?>

        <?php if ($msg_error): ?>

            <div
                class="alert-auto"
                style="
                    display:flex;
                    align-items:center;
                    gap:12px;
                    padding:14px 18px;
                    border-radius:12px;
                    background:#fdeeec;
                    border:1px solid rgba(227,77,61,.3);
                    color:#8a2920;
                    font-size:13.5px
                "
            >

                <svg
                    class="svg-icon"
                    viewBox="0 0 24 24"
                    style="stroke:#8a2920"
                >
                    <circle cx="12" cy="12" r="10"></circle>
                    <line x1="12" y1="8" x2="12" y2="12"></line>
                    <line x1="12" y1="16" x2="12.01" y2="16"></line>
                </svg>

                <?= e($msg_error) ?>

            </div>

        <?php endif; ?>

    </div>

<?php endif; ?>

<div class="produk-header">

    <div></div>

    <button
        type="button"
        class="btn-tambah"
        onclick="<?= $product_mode === 'variasi' ? 'openProductModal(' . $variation_category_id . ')' : 'openCategoryPicker()' ?>"
    >

        <svg
            class="svg-icon svg-icon-sm"
            viewBox="0 0 24 24"
        >
            <line x1="12" y1="5" x2="12" y2="19"></line>
            <line x1="5" y1="12" x2="19" y2="12"></line>
        </svg>

        <?= $product_mode === 'variasi' ? 'Tambah Variasi' : 'Tambah Produk' ?>

    </button>

</div>

<nav class="product-mode-tabs" aria-label="Jenis produk">
    <a class="<?= $product_mode === 'menu' ? 'active' : '' ?>" href="produk.php?jenis=menu">Menu</a>
    <a class="<?= $product_mode === 'variasi' ? 'active' : '' ?>" href="produk.php?jenis=variasi">Variasi Menu</a>
</nav>

<section class="category-panel">
    <h3><?= $product_mode === 'variasi' ? 'Kategori Variasi' : 'Kategori Menu' ?></h3>
    <div class="category-list">
        <?php foreach ($kategori_tampil as $k): ?>
            <?php $is_core_category = in_array(strtolower($k['name']), ['makanan', 'minuman', 'paket hemat', 'tambahan / extra topping'], true); ?>
            <div class="category-item category-sort-item <?= (string) $filter_kategori === (string) $k['id'] ? 'selected' : '' ?>" draggable="true" data-category-id="<?= (int) $k['id'] ?>">
                <a class="category-item-link" href="produk.php?jenis=<?= e($product_mode) ?>&kategori=<?= (int) $k['id'] ?>">
                    <span class="category-item-name"><?= e($k['name']) ?></span>
                    <span class="category-item-count"><?= (int) $k['product_count'] ?> <?= $product_mode === 'variasi' ? 'variasi' : 'menu' ?> &rsaquo;</span>
                </a>
                <?php if (!$is_core_category): ?>
                    <form
                        class="category-delete-form"
                        method="post"
                        action="produk.php"
                        onsubmit="return confirm('Hapus kategori ini? Menu di dalamnya tetap tersimpan tanpa kategori.');"
                    >
                        <input type="hidden" name="action" value="delete_category">
                        <input type="hidden" name="category_id" value="<?= (int) $k['id'] ?>">
                        <button type="submit" class="category-delete-btn" aria-label="Hapus kategori <?= e($k['name']) ?>" title="Hapus kategori">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                                <polyline points="3 6 5 6 21 6"></polyline>
                                <path d="m19 6-.9 14H5.9L5 6"></path>
                                <path d="M10 11v6M14 11v6"></path>
                                <path d="M9 6V4h6v2"></path>
                            </svg>
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
    <div class="category-actions">
        <?php if ($product_mode === 'menu'): ?>
            <button type="button" class="filter-reset" onclick="openCategoryPicker()">+ Tambah kategori</button>
        <?php endif; ?>
    </div>
</section>

<div class="mini-stat">

    <div class="ms-card">

        <div class="ms-icon g">

            <svg
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="1.8"
            >
                <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"></path>
            </svg>

        </div>

        <div>

            <div class="ms-val">
                <?= number_format($total_produk, 0, ',', '.') ?>
            </div>

            <div class="ms-lbl">
                <?= $product_mode === 'variasi' ? 'Total Variasi' : 'Total Menu' ?>
            </div>

        </div>

    </div>

    <div class="ms-card">

        <div class="ms-icon g">

            <svg
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="1.8"
            >
                <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                <polyline points="22 4 12 14.01 9 11.01"></polyline>
            </svg>

        </div>

        <div>

            <div class="ms-val">
                <?= number_format($total_aktif, 0, ',', '.') ?>
            </div>

            <div class="ms-lbl">
                <?= $product_mode === 'variasi' ? 'Variasi Aktif' : 'Menu Aktif' ?>
            </div>

        </div>

    </div>

    <div class="ms-card">

        <div class="ms-icon gr">

            <svg
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="1.8"
            >
                <circle cx="12" cy="12" r="10"></circle>
                <line x1="4.93" y1="4.93" x2="19.07" y2="19.07"></line>
            </svg>

        </div>

        <div>

            <div class="ms-val">
                <?= number_format($total_nonaktif, 0, ',', '.') ?>
            </div>

            <div class="ms-lbl">
                Nonaktif
            </div>

        </div>

    </div>

    <div class="ms-card">

        <div class="ms-icon r">

            <svg
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="1.8"
            >
                <path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path>
                <line x1="12" y1="9" x2="12" y2="13"></line>
                <line x1="12" y1="17" x2="12.01" y2="17"></line>
            </svg>

        </div>

        <div>

            <div class="ms-val">
                <?= number_format($total_stok_rendah, 0, ',', '.') ?>
            </div>

            <div class="ms-lbl">
                Stok Rendah
            </div>

        </div>

    </div>

</div>

<form
    class="filter-bar"
    method="get"
    action="produk.php"
>

    <input type="hidden" name="jenis" value="<?= e($product_mode) ?>">

    <input
        type="text"
        class="filter-search"
        name="q"
        value="<?= e($filter_search) ?>"
        placeholder="Cari nama produk..."
    >

    <select
        class="filter-select"
        name="kategori"
        onchange="this.form.submit()"
    >

        <option value="semua">
            Semua Kategori
        </option>

        <?php foreach ($kategori_tampil as $k): ?>

            <option
                value="<?= (int) $k['id'] ?>"
                <?= (string) $filter_kategori === (string) $k['id'] ? 'selected' : '' ?>
            >
                <?= e($k['name']) ?>
            </option>

        <?php endforeach; ?>

    </select>

    <select
        class="filter-select"
        name="status"
        onchange="this.form.submit()"
    >

        <option
            value="semua"
            <?= $filter_status === 'semua' ? 'selected' : '' ?>
        >
            Semua Status
        </option>

        <option
            value="aktif"
            <?= $filter_status === 'aktif' ? 'selected' : '' ?>
        >
            Aktif
        </option>

        <option
            value="nonaktif"
            <?= $filter_status === 'nonaktif' ? 'selected' : '' ?>
        >
            Nonaktif
        </option>

        <option
            value="stok_rendah"
            <?= $filter_status === 'stok_rendah' ? 'selected' : '' ?>
        >
            Stok Rendah
        </option>

    </select>

    <button
        type="submit"
        class="filter-btn"
    >

        <svg
            class="svg-icon svg-icon-sm"
            viewBox="0 0 24 24"
        >
            <circle cx="11" cy="11" r="7"></circle>
            <path d="m20 20-4-4"></path>
        </svg>

        Filter

    </button>

    <?php if (
        $filter_search ||
        ($filter_kategori !== 'semua' && $filter_kategori !== '') ||
        $filter_status !== 'semua'
    ): ?>

        <a
            href="produk.php"
            class="filter-reset"
        >
            Reset
        </a>

    <?php endif; ?>

</form>

<div class="table-wrap">

    <table>

        <thead>

            <tr>

                <th style="width:44%">
                    Produk
                </th>

                <th>
                    Harga
                </th>

                <th>
                    Stok
                </th>

                <th>
                    Status
                </th>

                <th style="text-align:right;width:120px">
                    Aksi
                </th>

            </tr>

        </thead>

        <tbody>

        <?php if (empty($products)): ?>

            <tr>

                <td colspan="5">

                    <div class="empty-row">

                        <strong>
                            Belum ada produk
                        </strong>

                        Mulai tambahkan produk pertama Anda.

                    </div>

                </td>

            </tr>

        <?php else: ?>

            <?php foreach ($products as $p): ?>

                <?php

                /*
                |--------------------------------------------------------------------------
                | Tentukan URL gambar melalui PHP
                |--------------------------------------------------------------------------
                */

                $img_url = get_product_image_url(
                    $p['image'] ?? ''
                );

                $has_img = !empty($img_url);

                /*
                |--------------------------------------------------------------------------
                | Class stok
                |--------------------------------------------------------------------------
                */

                $stock_class = 'ok';

                if ((int) $p['stock'] <= 0) {

                    $stock_class = 'habis';

                } elseif (
                    (int) $p['stock'] <=
                    ((int) $p['low_stock_threshold'] / 2)
                ) {

                    $stock_class = 'low';

                } elseif (
                    (int) $p['stock'] <=
                    (int) $p['low_stock_threshold']
                ) {

                    $stock_class = 'med';
                }

                ?>

                <tr class="product-sort-row" draggable="true" data-product-id="<?= (int) $p['id'] ?>">

                    <td>

                        <div class="prod-cell">

                            <div class="prod-img">

                                <?php if ($has_img): ?>

                                    <img
                                        src="<?= e($img_url) ?>"
                                        alt="<?= e($p['name']) ?>"
                                        loading="lazy"
                                        onerror="this.style.display='none';this.parentElement.querySelector('.fallback-ph').style.display='grid';"
                                    >

                                    <div
                                        class="ph fallback-ph"
                                        style="display:none"
                                    >

                                        <svg
                                            viewBox="0 0 24 24"
                                            fill="none"
                                            stroke="currentColor"
                                            stroke-width="1.6"
                                        >
                                            <rect
                                                x="3"
                                                y="3"
                                                width="18"
                                                height="18"
                                                rx="2"
                                            ></rect>

                                            <circle
                                                cx="8.5"
                                                cy="8.5"
                                                r="1.5"
                                            ></circle>

                                            <polyline
                                                points="21 15 16 10 5 21"
                                            ></polyline>

                                        </svg>

                                    </div>

                                <?php else: ?>

                                    <div class="ph">

                                        <svg
                                            viewBox="0 0 24 24"
                                            fill="none"
                                            stroke="currentColor"
                                            stroke-width="1.6"
                                        >
                                            <rect
                                                x="3"
                                                y="3"
                                                width="18"
                                                height="18"
                                                rx="2"
                                            ></rect>

                                            <circle
                                                cx="8.5"
                                                cy="8.5"
                                                r="1.5"
                                            ></circle>

                                            <polyline
                                                points="21 15 16 10 5 21"
                                            ></polyline>

                                        </svg>

                                    </div>

                                <?php endif; ?>

                            </div>

                            <div>

                                <div class="prod-name">
                                    <?= e($p['name']) ?>
                                </div>

                                <div class="prod-cat">
                                    <?= e($p['category_name'] ?? 'Tanpa Kategori') ?>
                                </div>

                            </div>

                        </div>

                    </td>

                    <td class="price-cell">
                        <?= rupiah($p['price']) ?>
                    </td>

                    <td>

                        <span class="stock-pill <?= $stock_class ?>">
                            <?= (int) $p['stock'] ?> pcs
                        </span>

                    </td>

                    <td>

                        <form
                            method="post"
                            style="display:inline;margin:0"
                        >

                            <input
                                type="hidden"
                                name="action"
                                value="toggle_active"
                            >

                            <input
                                type="hidden"
                                name="id"
                                value="<?= (int) $p['id'] ?>"
                            >

                            <label class="status-toggle">

                                <input
                                    type="checkbox"
                                    <?= $p['is_active'] ? 'checked' : '' ?>
                                    onchange="this.form.submit()"
                                >

                                <span class="slider"></span>

                            </label>

                        </form>

                    </td>

                    <td>

                        <div class="actions">

                            <button
                                type="button"
                                class="act-btn"
                                title="Edit"
                                onclick="editProductById(<?= (int) $p['id'] ?>)"
                            >

                                <svg
                                    viewBox="0 0 24 24"
                                    fill="none"
                                    stroke="currentColor"
                                    stroke-width="1.8"
                                >
                                    <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path>
                                    <path d="M18.5 2.5a2.12 2.12 0 0 1 3 3L12 15l-4 1 1-4Z"></path>
                                </svg>

                            </button>

                            <form
                                method="post"
                                style="display:inline;margin:0"
                                onsubmit="return confirm('Hapus produk ini?')"
                            >

                                <input
                                    type="hidden"
                                    name="action"
                                    value="delete_product"
                                >

                                <input
                                    type="hidden"
                                    name="id"
                                    value="<?= (int) $p['id'] ?>"
                                >

                                <button
                                    type="submit"
                                    class="act-btn danger"
                                    title="Hapus"
                                >

                                    <svg
                                        viewBox="0 0 24 24"
                                        fill="none"
                                        stroke="currentColor"
                                        stroke-width="1.8"
                                    >
                                        <polyline points="3 6 5 6 21 6"></polyline>
                                        <path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path>
                                    </svg>

                                </button>

                            </form>

                        </div>

                    </td>

                </tr>

            <?php endforeach; ?>

        <?php endif; ?>

        </tbody>

    </table>

</div>


<!-- =====================================================
     MODAL PILIH KATEGORI
===================================================== -->

<div class="modal-overlay" id="categoryPickerModal">
    <div class="modal">
        <button type="button" class="modal-close" onclick="closeCategoryPicker()" aria-label="Tutup">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <line x1="18" y1="6" x2="6" y2="18"></line>
                <line x1="6" y1="6" x2="18" y2="18"></line>
            </svg>
        </button>
        <h3>Pilih Kategori Menu</h3>
        <p class="modal-sub">Pilih kategori untuk menu yang akan ditambahkan.</p>

        <div class="category-picker-list">
            <?php foreach ($kategori_tampil as $k): ?>
                <button
                    type="button"
                    class="category-choice"
                    onclick="openProductModal(<?= (int) $k['id'] ?>)"
                >
                    <?= e($k['name']) ?> <span aria-hidden="true">&rsaquo;</span>
                </button>
            <?php endforeach; ?>
        </div>

        <div class="category-create">
            <h4>Atau buat kategori baru</h4>
            <form method="post" action="produk.php">
                <input type="hidden" name="action" value="create_category">
                <div class="form-field">
                    <label for="newCategoryName">Nama kategori</label>
                    <input type="text" id="newCategoryName" name="category_name" maxlength="100" required placeholder="Contoh: Makanan">
                </div>
                <div class="modal-actions">
                    <button type="button" class="btn-cancel" onclick="closeCategoryPicker()">Batal</button>
                    <button type="submit" class="btn-save">Buat &amp; lanjut tambah menu</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- =====================================================
     MODAL PRODUK
===================================================== -->

<div
    class="modal-overlay"
    id="productModal"
>

    <div class="modal">

        <button
            type="button"
            class="modal-close"
            onclick="closeProductModal()"
        >

            <svg
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
            >
                <line x1="18" y1="6" x2="6" y2="18"></line>
                <line x1="6" y1="6" x2="18" y2="18"></line>
            </svg>

        </button>

        <h3 id="modalTitle">
            Tambah Produk
        </h3>

        <p
            class="modal-sub"
            id="modalSub"
        >
            Isi informasi produk dengan lengkap.
        </p>

        <form
            method="post"
            id="productForm"
            enctype="multipart/form-data"
        >

            <input
                type="hidden"
                name="action"
                value="save_product"
            >

            <input type="hidden" name="product_mode" value="<?= e($product_mode) ?>">

            <input
                type="hidden"
                name="id"
                id="fieldId"
                value="0"
            >

            <input
                type="hidden"
                name="existing_image"
                id="fieldExistingImage"
                value=""
            >

            <div class="form-grid">

                <div class="form-field full">

                    <label>
                        Gambar Produk
                    </label>

                    <div
                        class="img-upload-box"
                        onclick="triggerImagePick()"
                    >

                        <div
                            class="img-preview"
                            id="imgPreview"
                        >

                            <svg
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="1.5"
                            >
                                <rect
                                    x="3"
                                    y="3"
                                    width="18"
                                    height="18"
                                    rx="2"
                                ></rect>

                                <circle
                                    cx="8.5"
                                    cy="8.5"
                                    r="1.5"
                                ></circle>

                                <polyline
                                    points="21 15 16 10 5 21"
                                ></polyline>

                            </svg>

                        </div>

                        <div
                            style="
                                font-size:12.5px;
                                font-weight:600;
                                color:var(--green)
                            "
                        >
                            Klik untuk pilih &amp; edit gambar
                        </div>

                        <div class="img-hint">
                            JPG, PNG, WEBP, GIF — maksimal 8 MB
                        </div>

                    </div>

                    <input
                        type="file"
                        id="fieldImage"
                        name="image"
                        accept="image/jpeg,image/png,image/webp,image/gif"
                        style="display:none"
                    >

                </div>

                <div class="form-field full">

                    <label>
                        Nama Produk *
                    </label>

                    <input
                        type="text"
                        name="name"
                        id="fieldName"
                        required
                        placeholder="Contoh: Bebek Goreng Bumbu Hitam"
                    >

                </div>

                <div class="form-field">

                    <label>
                        Kategori
                    </label>

                    <select
                        name="category_id"
                        id="fieldCategory"
                        required
                    >

                        <option value="">
                            Pilih kategori
                        </option>

                        <?php foreach ($kategori_tampil as $k): ?>

                            <option
                                value="<?= (int) $k['id'] ?>"
                            >
                                <?= e($k['name']) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>

                <div class="form-field">

                    <label>
                        Harga (Rp) *
                    </label>

                    <input
                        type="number"
                        name="price"
                        id="fieldPrice"
                        required
                        min="0"
                        step="100"
                        placeholder="25000"
                    >

                </div>

                <div class="form-field">

                    <label>
                        Stok *
                    </label>

                    <input
                        type="number"
                        name="stock"
                        id="fieldStock"
                        required
                        min="0"
                        placeholder="0"
                    >

                </div>

                <div class="form-field">

                    <label>
                        Batas Stok Rendah
                    </label>

                    <input
                        type="number"
                        name="low_stock_threshold"
                        id="fieldThreshold"
                        min="0"
                        value="5"
                    >

                </div>

                <div class="form-field full">

                    <label>
                        Deskripsi
                    </label>

                    <textarea
                        name="description"
                        id="fieldDescription"
                        placeholder="Jelaskan detail produk..."
                    ></textarea>

                </div>

                <div class="form-field full">

                    <label class="checkbox-row">

                        <input
                            type="checkbox"
                            name="is_active"
                            id="fieldActive"
                            value="1"
                            checked
                        >

                        <span>
                            Aktifkan produk (tampil di katalog)
                        </span>

                    </label>

                </div>

            </div>

            <div class="modal-actions">

                <button
                    type="button"
                    class="btn-cancel"
                    onclick="closeProductModal()"
                >
                    Batal
                </button>

                <button
                    type="submit"
                    class="btn-save"
                >

                    <svg
                        class="svg-icon svg-icon-sm"
                        viewBox="0 0 24 24"
                    >
                        <polyline points="20 6 9 17 4 12"></polyline>
                    </svg>

                    Simpan Produk

                </button>

            </div>

        </form>

    </div>

</div>


<!-- =====================================================
     MODAL CROP
===================================================== -->

<div
    class="modal-overlay"
    id="cropModal"
>

    <div class="modal">

        <button
            type="button"
            class="modal-close"
            onclick="closeCropModal()"
        >

            <svg
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
            >
                <line x1="18" y1="6" x2="6" y2="18"></line>
                <line x1="6" y1="6" x2="18" y2="18"></line>
            </svg>

        </button>

        <h3>
            Edit Foto Produk
        </h3>

        <p class="modal-sub">
            Atur posisi, zoom, atau rotasi foto produk sebelum disimpan.
        </p>

        <div
            style="
                background:#f0f3ef;
                border-radius:12px;
                overflow:hidden;
                margin-bottom:18px;
                max-height:380px
            "
        >

            <img
                id="cropImage"
                style="
                    max-width:100%;
                    display:block
                "
                alt="Crop"
            >

        </div>

        <div class="crop-tools">

            <button
                type="button"
                class="crop-btn"
                onclick="rotateCrop(-90)"
            >
                Rotasi Kiri
            </button>

            <button
                type="button"
                class="crop-btn"
                onclick="rotateCrop(90)"
            >
                Rotasi Kanan
            </button>

            <button
                type="button"
                class="crop-btn"
                onclick="flipCrop('h')"
            >
                Flip H
            </button>

            <button
                type="button"
                class="crop-btn"
                onclick="flipCrop('v')"
            >
                Flip V
            </button>

            <button
                type="button"
                class="crop-btn"
                onclick="resetCrop()"
            >
                Reset
            </button>

        </div>

        <div class="modal-actions">

            <button
                type="button"
                class="btn-cancel"
                onclick="closeCropModal()"
            >
                Batal
            </button>

            <button
                type="button"
                class="btn-save"
                onclick="saveCrop()"
            >

                <svg
                    class="svg-icon svg-icon-sm"
                    viewBox="0 0 24 24"
                >
                    <polyline points="20 6 9 17 4 12"></polyline>
                </svg>

                Simpan Foto

            </button>

        </div>

    </div>

</div>

<?php

$page_content = ob_get_clean();

/*
|--------------------------------------------------------------------------
| JAVASCRIPT
|--------------------------------------------------------------------------
*/

ob_start();

?>

<script>

const productsData =
    <?= json_encode(
        $products_js,
        JSON_HEX_TAG |
        JSON_HEX_AMP |
        JSON_HEX_APOS |
        JSON_HEX_QUOT
    ) ?>;

let cropper = null;
let draggedProductRow = null;
let draggedCategoryItem = null;

document.querySelectorAll('.category-sort-item').forEach((item) => {
    item.addEventListener('dragstart', function (event) {
        draggedCategoryItem = item;
        item.classList.add('dragging');
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', item.dataset.categoryId);
    });

    item.addEventListener('dragover', function (event) {
        event.preventDefault();
        item.classList.add('drag-over');
    });

    item.addEventListener('dragleave', function () {
        item.classList.remove('drag-over');
    });

    item.addEventListener('drop', function (event) {
        event.preventDefault();
        item.classList.remove('drag-over');

        if (!draggedCategoryItem || draggedCategoryItem === item) {
            return;
        }

        const list = item.parentNode;
        const draggedIndex = [...list.children].indexOf(draggedCategoryItem);
        const targetIndex = [...list.children].indexOf(item);

        if (draggedIndex < targetIndex) {
            list.insertBefore(draggedCategoryItem, item.nextSibling);
        } else {
            list.insertBefore(draggedCategoryItem, item);
        }

        const order = [...list.querySelectorAll('.category-sort-item')]
            .map((category) => category.dataset.categoryId)
            .join(',');

        fetch('produk.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: 'action=reorder_categories&order=' + encodeURIComponent(order)
        })
        .then((response) => response.json())
        .then((data) => {
            if (!data.success) {
                alert(data.message || 'Gagal menyimpan urutan kategori.');
                window.location.reload();
            }
        })
        .catch(() => {
            alert('Gagal menyimpan urutan kategori.');
            window.location.reload();
        });
    });

    item.addEventListener('dragend', function () {
        item.classList.remove('dragging');
        document.querySelectorAll('.category-sort-item').forEach((category) => category.classList.remove('drag-over'));
        draggedCategoryItem = null;
    });
});

const productRows = document.querySelectorAll('.product-sort-row');

productRows.forEach((row) => {
    row.addEventListener('dragstart', function (event) {
        draggedProductRow = row;
        row.classList.add('dragging');
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', row.dataset.productId);
    });

    row.addEventListener('dragover', function (event) {
        event.preventDefault();
        row.classList.add('drag-over');
    });

    row.addEventListener('dragleave', function () {
        row.classList.remove('drag-over');
    });

    row.addEventListener('drop', function (event) {
        event.preventDefault();
        row.classList.remove('drag-over');

        if (!draggedProductRow || draggedProductRow === row) {
            return;
        }

        const tbody = row.parentNode;
        const draggedIndex = [...tbody.children].indexOf(draggedProductRow);
        const targetIndex = [...tbody.children].indexOf(row);

        if (draggedIndex < targetIndex) {
            tbody.insertBefore(draggedProductRow, row.nextSibling);
        } else {
            tbody.insertBefore(draggedProductRow, row);
        }

        const order = [...tbody.querySelectorAll('.product-sort-row')]
            .map((item) => item.dataset.productId)
            .join(',');

        fetch('produk.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: 'action=reorder_products&order=' + encodeURIComponent(order)
        })
        .then((response) => response.json())
        .then((data) => {
            if (!data.success) {
                alert(data.message || 'Gagal menyimpan urutan produk.');
            }
        })
        .catch(() => {
            alert('Gagal menyimpan urutan produk.');
        });
    });

    row.addEventListener('dragend', function () {
        row.classList.remove('dragging');
        document.querySelectorAll('.product-sort-row').forEach((item) => item.classList.remove('drag-over'));
        draggedProductRow = null;
    });
});

const style = document.createElement('style');
style.textContent = `
    .product-sort-row {
        cursor: grab;
        transition: background 0.2s ease, transform 0.2s ease;
    }
    .product-sort-row.dragging {
        opacity: 0.55;
    }
    .product-sort-row.drag-over {
        outline: 2px dashed rgba(33, 75, 59, 0.7);
        outline-offset: -2px;
        background: rgba(33, 75, 59, 0.04);
    }
`;
document.head.appendChild(style);


/*
|--------------------------------------------------------------------------
| BUKA MODAL TAMBAH
|--------------------------------------------------------------------------
*/

function openCategoryPicker() {
    document.getElementById('categoryPickerModal').classList.add('open');
}

function closeCategoryPicker() {
    document.getElementById('categoryPickerModal').classList.remove('open');
}

function openProductModal(categoryId = '') {

    closeCategoryPicker();

    const form = document.getElementById('productForm');

    form.reset();

    document.getElementById('modalTitle').textContent =
        productMode === 'variasi' ? 'Tambah Variasi Menu' : 'Tambah Produk';

    document.getElementById('modalSub').textContent =
        'Isi informasi produk dengan lengkap.';

    document.getElementById('fieldId').value = '0';

    document.getElementById('fieldCategory').value = categoryId || '';

    document.getElementById('fieldExistingImage').value = '';

    document.getElementById('fieldThreshold').value = '5';

    document.getElementById('fieldActive').checked = true;

    document.getElementById('fieldImage').value = '';

    resetImgPreview();

    document
        .getElementById('productModal')
        .classList
        .add('open');
}


/*
|--------------------------------------------------------------------------
| TUTUP MODAL PRODUK
|--------------------------------------------------------------------------
*/

function closeProductModal() {

    document
        .getElementById('productModal')
        .classList
        .remove('open');
}


/*
|--------------------------------------------------------------------------
| EDIT PRODUK
|--------------------------------------------------------------------------
*/

function editProductById(id) {

    const data = productsData[id];

    if (!data) {

        alert('Data produk tidak ditemukan.');

        return;
    }

    document.getElementById('modalTitle').textContent =
        'Edit Produk';

    document.getElementById('modalSub').textContent =
        'Perbarui informasi produk.';

    document.getElementById('fieldId').value =
        data.id || 0;

    document.getElementById('fieldName').value =
        data.name || '';

    document.getElementById('fieldCategory').value =
        data.category_id || '';

    document.getElementById('fieldPrice').value =
        data.price || '';

    document.getElementById('fieldStock').value =
        data.stock || 0;

    document.getElementById('fieldThreshold').value =
        data.low_stock_threshold ?? 5;

    document.getElementById('fieldDescription').value =
        data.description || '';

    document.getElementById('fieldActive').checked =
        parseInt(data.is_active, 10) === 1;

    document.getElementById('fieldExistingImage').value =
        data.image || '';

    document.getElementById('fieldImage').value = '';

    /*
    |--------------------------------------------------------------------------
    | Preview gambar
    |--------------------------------------------------------------------------
    |
    | TIDAK LAGI melakukan pengecekan:
    | ../uploads/products lalu ../gam
    | menggunakan new Image().
    |
    | PHP sudah menentukan URL gambar yang benar.
    |--------------------------------------------------------------------------
    */

    if (data.image_url) {

        setImagePreview(data.image_url);

    } else {

        resetImgPreview();
    }

    document
        .getElementById('productModal')
        .classList
        .add('open');
}


/*
|--------------------------------------------------------------------------
| SET PREVIEW
|--------------------------------------------------------------------------
*/

function setImagePreview(url) {

    const preview =
        document.getElementById('imgPreview');

    preview.innerHTML = '';

    const img =
        document.createElement('img');

    img.alt = 'Preview Produk';

    img.src = url;

    img.onload = function () {

        preview.innerHTML = '';

        preview.appendChild(img);
    };

    img.onerror = function () {

        resetImgPreview();

        console.warn(
            'Gambar tidak dapat dimuat:',
            url
        );
    };

    /*
    | Tambahkan langsung juga supaya browser segera mencoba.
    */

    preview.appendChild(img);
}


/*
|--------------------------------------------------------------------------
| RESET PREVIEW
|--------------------------------------------------------------------------
*/

function resetImgPreview() {

    document.getElementById('imgPreview').innerHTML = `
        <svg
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="1.5"
            style="width:38px;height:38px"
        >
            <rect
                x="3"
                y="3"
                width="18"
                height="18"
                rx="2"
            ></rect>

            <circle
                cx="8.5"
                cy="8.5"
                r="1.5"
            ></circle>

            <polyline
                points="21 15 16 10 5 21"
            ></polyline>

        </svg>
    `;
}


/*
|--------------------------------------------------------------------------
| KLIK DI LUAR MODAL
|--------------------------------------------------------------------------
*/

document
    .getElementById('productModal')
    .addEventListener('click', function(e) {

        if (e.target === this) {
            closeProductModal();
        }

    });

document
    .getElementById('categoryPickerModal')
    .addEventListener('click', function(e) {
        if (e.target === this) {
            closeCategoryPicker();
        }
    });


/*
|--------------------------------------------------------------------------
| FILE PICKER
|--------------------------------------------------------------------------
*/

function triggerImagePick() {

    document
        .getElementById('fieldImage')
        .click();
}


/*
|--------------------------------------------------------------------------
| FILE IMAGE CHANGE
|--------------------------------------------------------------------------
*/

document
    .getElementById('fieldImage')
    .addEventListener(
        'change',
        function(e) {

            const file =
                this.files[0];

            if (!file) {
                return;
            }

            /*
            |--------------------------------------------------------------------------
            | Validasi tipe
            |--------------------------------------------------------------------------
            */

            const allowedTypes = [
                'image/jpeg',
                'image/png',
                'image/webp',
                'image/gif'
            ];

            if (!allowedTypes.includes(file.type)) {

                alert(
                    'Format gambar harus JPG, PNG, WEBP, atau GIF.'
                );

                this.value = '';

                return;
            }

            /*
            |--------------------------------------------------------------------------
            | Validasi ukuran
            |--------------------------------------------------------------------------
            */

            if (file.size > 8 * 1024 * 1024) {

                alert(
                    'Ukuran gambar maksimal 8 MB.'
                );

                this.value = '';

                return;
            }

            /*
            |--------------------------------------------------------------------------
            | GIF
            |--------------------------------------------------------------------------
            |
            | GIF tidak dicrop agar animasi tetap terjaga.
            |--------------------------------------------------------------------------
            */

            if (file.type === 'image/gif') {

                const gifUrl =
                    URL.createObjectURL(file);

                setImagePreview(gifUrl);

                return;
            }

            /*
            |--------------------------------------------------------------------------
            | JPG / PNG / WEBP masuk Cropper
            |--------------------------------------------------------------------------
            */

            const reader =
                new FileReader();

            reader.onload = function(ev) {

                const cropImage =
                    document.getElementById('cropImage');

                cropImage.src =
                    ev.target.result;

                document
                    .getElementById('cropModal')
                    .classList
                    .add('open');

                /*
                |--------------------------------------------------------------------------
                | Tunggu gambar selesai dimuat
                |--------------------------------------------------------------------------
                */

                cropImage.onload = function() {

                    if (cropper) {

                        cropper.destroy();

                        cropper = null;
                    }

                    cropper =
                        new Cropper(
                            cropImage,
                            {
                                aspectRatio:1,

                                viewMode:1,

                                autoCropArea:.9,

                                movable:true,

                                zoomable:true,

                                rotatable:true,

                                scalable:true,

                                responsive:true,

                                background:false
                            }
                        );
                };
            };

            reader.readAsDataURL(file);
        }
    );


/*
|--------------------------------------------------------------------------
| ROTASI
|--------------------------------------------------------------------------
*/

function rotateCrop(deg) {

    if (cropper) {

        cropper.rotate(deg);
    }
}


/*
|--------------------------------------------------------------------------
| FLIP
|--------------------------------------------------------------------------
*/

function flipCrop(direction) {

    if (!cropper) {
        return;
    }

    const imageData =
        cropper.getImageData();

    if (direction === 'h') {

        cropper.scaleX(
            imageData.scaleX === -1
                ? 1
                : -1
        );
    }

    if (direction === 'v') {

        cropper.scaleY(
            imageData.scaleY === -1
                ? 1
                : -1
        );
    }
}


/*
|--------------------------------------------------------------------------
| RESET CROP
|--------------------------------------------------------------------------
*/

function resetCrop() {

    if (cropper) {

        cropper.reset();
    }
}


/*
|--------------------------------------------------------------------------
| TUTUP CROP MODAL
|--------------------------------------------------------------------------
*/

function closeCropModal() {

    document
        .getElementById('cropModal')
        .classList
        .remove('open');

    if (cropper) {

        cropper.destroy();

        cropper = null;
    }

    /*
    |--------------------------------------------------------------------------
    | Jangan langsung mengosongkan input jika user hanya menutup
    |--------------------------------------------------------------------------
    */

    const input =
        document.getElementById('fieldImage');

    /*
    | Jika file masih ada dan crop dibatalkan,
    | kosongkan agar user bisa memilih file yang sama lagi.
    */

    if (input.files.length > 0) {

        input.value = '';
    }
}


/*
|--------------------------------------------------------------------------
| SIMPAN CROP
|--------------------------------------------------------------------------
*/

function saveCrop() {

    if (!cropper) {

        alert(
            'Cropper belum siap. Silakan coba lagi.'
        );

        return;
    }

    const canvas =
        cropper.getCroppedCanvas({
            width:800,
            height:800,
            imageSmoothingEnabled:true,
            imageSmoothingQuality:'high'
        });

    if (!canvas) {

        alert(
            'Gagal membuat gambar hasil crop.'
        );

        return;
    }

    canvas.toBlob(
        function(blob) {

            if (!blob) {

                alert(
                    'Gagal membuat file gambar.'
                );

                return;
            }

            /*
            |--------------------------------------------------------------------------
            | Buat file JPG
            |--------------------------------------------------------------------------
            */

            const file =
                new File(
                    [blob],
                    'product.jpg',
                    {
                        type:'image/jpeg',
                        lastModified:Date.now()
                    }
                );

            const input =
                document.getElementById('fieldImage');

            /*
            |--------------------------------------------------------------------------
            | Masukkan hasil crop ke input file
            |--------------------------------------------------------------------------
            */

            try {

                const dt =
                    new DataTransfer();

                dt.items.add(file);

                input.files =
                    dt.files;

            } catch(error) {

                console.error(error);

                alert(
                    'Browser tidak mendukung proses file ini.'
                );

                return;
            }

            /*
            |--------------------------------------------------------------------------
            | Preview hasil crop
            |--------------------------------------------------------------------------
            */

            const previewUrl =
                URL.createObjectURL(blob);

            setImagePreview(previewUrl);

            /*
            |--------------------------------------------------------------------------
            | Tutup modal crop tanpa mengosongkan file
            |--------------------------------------------------------------------------
            */

            document
                .getElementById('cropModal')
                .classList
                .remove('open');

            if (cropper) {

                cropper.destroy();

                cropper = null;
            }

        },
        'image/jpeg',
        0.90
    );
}


/*
|--------------------------------------------------------------------------
| KLIK LUAR CROP MODAL
|--------------------------------------------------------------------------
*/

document
    .getElementById('cropModal')
    .addEventListener('click', function(e) {

        if (e.target === this) {

            closeCropModal();
        }

    });


/*
|--------------------------------------------------------------------------
| ESCAPE
|--------------------------------------------------------------------------
*/

document.addEventListener(
    'keydown',
    function(e) {

        if (e.key === 'Escape') {

            if (
                document
                    .getElementById('cropModal')
                    .classList
                    .contains('open')
            ) {

                closeCropModal();

            } else {
                if (document.getElementById('categoryPickerModal').classList.contains('open')) {
                    closeCategoryPicker();
                } else {
                    closeProductModal();
                }
            }
        }

    }
);


/*
|--------------------------------------------------------------------------
| CEGAH SUBMIT GANDA
|--------------------------------------------------------------------------
*/

document
    .getElementById('productForm')
    .addEventListener(
        'submit',
        function() {

            const button =
                this.querySelector('.btn-save');

            if (button) {

                button.disabled = true;

                button.style.opacity = '.7';

                button.innerHTML =
                    'Menyimpan...';
            }
        }
    );

const variationCategoryId = <?= (int) $variation_category_id ?>;
const productMode = <?= json_encode($product_mode) ?>;
const newCategoryId = <?= (int) ($_GET['new_category'] ?? 0) ?>;
if (newCategoryId > 0) {
    openProductModal(newCategoryId);
}

</script>

<?php

$extra_script .= ob_get_clean();

require_once __DIR__ . '/_layout.php';
?>
