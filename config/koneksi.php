<?php
// =====================================================================
// KONEKSI DATABASE (PDO)
// Website: BGBH - Bebek Goreng Bumbu Hitam Madura
// =====================================================================

$DB_HOST = getenv('DB_HOST') ?: 'localhost';
$DB_USER = getenv('DB_USER') ?: 'root';
$DB_PASS = getenv('DB_PASS') ?: '';
$DB_CHARSET = getenv('DB_CHARSET') ?: 'utf8mb4';

$DB_NAME_CANDIDATES = array_values(array_unique([
    getenv('DB_NAME') ?: '',
    'umkm_ecommerce_v0.0',
    'umkm_ecommerce',
]));

$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

$pdo = null;
$lastDbError = null;
foreach ($DB_NAME_CANDIDATES as $candidate) {
    if ($candidate === '') continue;

    $dsn = "mysql:host=$DB_HOST;dbname=$candidate;charset=$DB_CHARSET";
    try {
        $pdo = new PDO($dsn, $DB_USER, $DB_PASS, $options);
        $DB_NAME = $candidate;
        break;
    } catch (PDOException $e) {
        $lastDbError = $e;
    }
}

if (!$pdo) {
    $dbNames = implode(', ', $DB_NAME_CANDIDATES);
    die('Koneksi database gagal. Database yang dicoba: ' . $dbNames . '. ' . ($lastDbError ? $lastDbError->getMessage() : ''));
}

// =====================================================================
// SESSION
// =====================================================================
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// =====================================================================
// HELPER FUNCTIONS
// =====================================================================

function get_settings(PDO $pdo): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $stmt = $pdo->query("SELECT setting_key, setting_value FROM settings");
    $cache = [];
    foreach ($stmt->fetchAll() as $row) {
        $cache[$row['setting_key']] = $row['setting_value'];
    }
    return $cache;
}

function setting(PDO $pdo, string $key, string $default = ''): string {
    $all = get_settings($pdo);
    return $all[$key] ?? $default;
}

function cart_count(PDO $pdo): int {
    if (empty($_SESSION['user_id'])) return 0;
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(quantity),0) FROM cart WHERE user_id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    return (int) $stmt->fetchColumn();
}

function ensure_addon_tables(PDO $pdo): void {
    static $ready = false;
    if ($ready) return;

    $cart_indexes = $pdo->query("SHOW INDEX FROM cart")->fetchAll();
    $has_unique_cart_index = false;
    $has_user_supporting_index = false;

    foreach ($cart_indexes as $index) {
        if ($index['Key_name'] === 'unique_cart_item') {
            $has_unique_cart_index = true;
        }
        if ($index['Key_name'] !== 'unique_cart_item' && $index['Column_name'] === 'user_id' && (int) $index['Seq_in_index'] === 1) {
            $has_user_supporting_index = true;
        }
    }

    if ($has_unique_cart_index && !$has_user_supporting_index) {
        $pdo->exec("ALTER TABLE cart ADD INDEX cart_user_idx (user_id)");
    }

    if ($has_unique_cart_index) {
        $pdo->exec("ALTER TABLE cart DROP INDEX unique_cart_item");
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS cart_addons (
        id int(11) NOT NULL AUTO_INCREMENT,
        cart_id int(11) NOT NULL,
        addon_product_id int(11) NOT NULL,
        quantity int(11) NOT NULL DEFAULT 1,
        PRIMARY KEY (id),
        UNIQUE KEY cart_addon_unique (cart_id, addon_product_id),
        CONSTRAINT cart_addons_cart_fk FOREIGN KEY (cart_id) REFERENCES cart (id) ON DELETE CASCADE,
        CONSTRAINT cart_addons_product_fk FOREIGN KEY (addon_product_id) REFERENCES products (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS order_item_addons (
        id int(11) NOT NULL AUTO_INCREMENT,
        order_item_id int(11) NOT NULL,
        addon_product_id int(11) DEFAULT NULL,
        addon_name varchar(150) NOT NULL,
        unit_price decimal(12,2) NOT NULL,
        quantity int(11) NOT NULL DEFAULT 1,
        PRIMARY KEY (id),
        KEY order_item_addons_item_idx (order_item_id),
        CONSTRAINT order_item_addons_item_fk FOREIGN KEY (order_item_id) REFERENCES order_items (id) ON DELETE CASCADE,
        CONSTRAINT order_item_addons_product_fk FOREIGN KEY (addon_product_id) REFERENCES products (id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pickup_pin_column = $pdo->query("SHOW COLUMNS FROM orders LIKE 'pickup_pin'")->fetch();
    if (!$pickup_pin_column) {
        $pdo->exec("ALTER TABLE orders ADD COLUMN pickup_pin CHAR(6) DEFAULT NULL AFTER status");
    }

    $delivery_partner_column = $pdo->query("SHOW COLUMNS FROM orders LIKE 'delivery_partner'")->fetch();
    if (!$delivery_partner_column) {
        $pdo->exec("ALTER TABLE orders ADD COLUMN delivery_partner VARCHAR(30) DEFAULT NULL AFTER delivery_method");
    }

    $courier_name_column = $pdo->query("SHOW COLUMNS FROM orders LIKE 'courier_name'")->fetch();
    if (!$courier_name_column) {
        $pdo->exec("ALTER TABLE orders ADD COLUMN courier_name VARCHAR(80) DEFAULT NULL AFTER delivery_partner");
    }

    $tracking_started_column = $pdo->query("SHOW COLUMNS FROM orders LIKE 'tracking_started_at'")->fetch();
    if (!$tracking_started_column) {
        $pdo->exec("ALTER TABLE orders ADD COLUMN tracking_started_at DATETIME DEFAULT NULL AFTER courier_name");
    }

    $review_tags_column = $pdo->query("SHOW COLUMNS FROM reviews LIKE 'tags_json'")->fetch();
    if (!$review_tags_column) {
        $pdo->exec("ALTER TABLE reviews ADD COLUMN tags_json TEXT DEFAULT NULL AFTER message");
    }

    $review_media_column = $pdo->query("SHOW COLUMNS FROM reviews LIKE 'media_json'")->fetch();
    if (!$review_media_column) {
        $pdo->exec("ALTER TABLE reviews ADD COLUMN media_json TEXT DEFAULT NULL AFTER tags_json");
    }

    $ready = true;
}

function delivery_partner_label(?string $partner): string {
    $labels = [
        'gosend' => 'GoSend',
        'grabexpress' => 'GrabExpress',
        'shopee_xpress' => 'SPX Express (Shopee)',
    ];

    return $labels[$partner ?? ''] ?? 'Mitra kurir';
}

function delivery_tracking_steps(): array {
    return [
        ['after' => 0, 'title' => 'Kurir menuju restoran'],
        ['after' => 60, 'title' => 'Kurir tiba di restoran'],
        ['after' => 120, 'title' => 'Pesanan diambil kurir'],
        ['after' => 180, 'title' => 'Kurir menuju alamat pelanggan'],
        ['after' => 240, 'title' => 'Kurir tiba di lokasi pelanggan'],
    ];
}

function delivery_tracking_stage_index(?string $started_at): ?int {
    if (!$started_at) return null;

    $started_timestamp = strtotime($started_at);
    if ($started_timestamp === false) return null;

    $elapsed = max(0, time() - $started_timestamp);
    $stage_index = 0;
    foreach (delivery_tracking_steps() as $index => $step) {
        if ($elapsed < $step['after']) break;
        $stage_index = $index;
    }

    return $stage_index;
}

function is_logged_in(): bool {
    return !empty($_SESSION['user_id']);
}

function is_admin(): bool {
    return isset($_SESSION['role']) && $_SESSION['role'] === 'admin';
}

function e($str): string {
    return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
}

function rupiah($angka): string {
    return 'Rp ' . number_format((float)$angka, 0, ',', '.');
}

function order_status_label(string $status, ?string $delivery_method = null): string {
    if ($status === 'shipped') {
        return $delivery_method === 'pickup' ? 'Siap diambil' : 'Sedang dikirim';
    }

    $labels = [
        'pending' => 'Menunggu konfirmasi admin',
        'confirmed' => 'Pesanan dikonfirmasi',
        'processing' => 'Pesanan sedang dibuat',
        'completed' => 'Pesanan selesai',
        'cancelled' => 'Pesanan dibatalkan',
    ];

    return $labels[$status] ?? ucfirst($status);
}