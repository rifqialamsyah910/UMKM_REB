<?php
require_once __DIR__ . '/../config/koneksi.php';

if (!is_logged_in()) { header('Location: ../login.php'); exit; }
if (!is_admin()) { header('Location: ../dashboard.php'); exit; }

$pdo->exec("CREATE TABLE IF NOT EXISTS inventory_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(150) NOT NULL,
    category VARCHAR(80) NOT NULL DEFAULT 'Bahan',
    unit VARCHAR(30) NOT NULL DEFAULT 'pcs',
    stock INT NOT NULL DEFAULT 0,
    min_stock INT NOT NULL DEFAULT 0,
    notes TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$pdo->exec("CREATE TABLE IF NOT EXISTS inventory_transactions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    item_id INT NOT NULL,
    type ENUM('in','out','adjust') NOT NULL,
    quantity INT NOT NULL DEFAULT 0,
    unit_price DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    total_cost DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    reference VARCHAR(100) DEFAULT NULL,
    notes TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_item_id (item_id),
    KEY idx_created_at (created_at),
    CONSTRAINT fk_inventory_item FOREIGN KEY (item_id) REFERENCES inventory_items(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$page_title   = 'Stok & Inventaris';
$current_page = 'stok';

$flash = $_SESSION['inventory_flash'] ?? null;
unset($_SESSION['inventory_flash']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['add_item'])) {
        $name = trim((string) ($_POST['item_name'] ?? ''));
        $category = trim((string) ($_POST['item_category'] ?? 'Bahan'));
        $unit = trim((string) ($_POST['item_unit'] ?? 'pcs'));
        $stock = (int) ($_POST['item_stock'] ?? 0);
        $min_stock = (int) ($_POST['item_min_stock'] ?? 0);
        $notes = trim((string) ($_POST['item_notes'] ?? ''));

        if ($name === '') {
            $_SESSION['inventory_flash'] = ['error' => 'Nama barang wajib diisi.'];
        } else {
            $stmt = $pdo->prepare("INSERT INTO inventory_items (name, category, unit, stock, min_stock, notes) VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->execute([$name, $category ?: 'Bahan', $unit ?: 'pcs', max(0, $stock), max(0, $min_stock), $notes]);
            $_SESSION['inventory_flash'] = ['success' => 'Barang bahan berhasil ditambahkan.'];
        }
        header('Location: stok.php');
        exit;
    }

    if (isset($_POST['save_transaction'])) {
        $item_id = (int) ($_POST['item_id'] ?? 0);
        $type = $_POST['transaction_type'] ?? 'in';
        $quantity = (int) ($_POST['quantity'] ?? 0);
        $unit_price = (float) ($_POST['unit_price'] ?? 0);
        $total_cost = (float) ($_POST['total_cost'] ?? 0);
        $notes = trim((string) ($_POST['transaction_notes'] ?? ''));
        $reference = trim((string) ($_POST['reference'] ?? ''));

        if ($item_id <= 0 || $quantity <= 0) {
            $_SESSION['inventory_flash'] = ['error' => 'Pilih barang dan masukkan jumlah yang valid.'];
            header('Location: stok.php');
            exit;
        }

        $item = $pdo->prepare("SELECT id, name, stock FROM inventory_items WHERE id = ? LIMIT 1");
        $item->execute([$item_id]);
        $itemData = $item->fetch();

        if (!$itemData) {
            $_SESSION['inventory_flash'] = ['error' => 'Barang tidak ditemukan.'];
            header('Location: stok.php');
            exit;
        }

        $new_stock = (int) $itemData['stock'];
        if ($type === 'out' && $quantity > $new_stock) {
            $_SESSION['inventory_flash'] = ['error' => 'Jumlah pemakaian melebihi stok saat ini.'];
            header('Location: stok.php');
            exit;
        }

        if ($type === 'in') {
            $new_stock += $quantity;
        } elseif ($type === 'out') {
            $new_stock -= $quantity;
        } else {
            $new_stock += $quantity;
        }

        $unit_price = max(0, $unit_price);
        $total_cost = max(0, $total_cost);
        if ($total_cost <= 0 && $unit_price > 0) {
            $total_cost = $unit_price * $quantity;
        }

        $pdo->beginTransaction();
        try {
            $pdo->prepare("UPDATE inventory_items SET stock = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?")->execute([$new_stock, $item_id]);

            $pdo->prepare("INSERT INTO inventory_transactions (item_id, type, quantity, unit_price, total_cost, reference, notes) VALUES (?, ?, ?, ?, ?, ?, ?)")
                ->execute([$item_id, $type, $quantity, $unit_price, $total_cost, $reference ?: 'manual', $notes ?: 'Mutasi stok']);

            if ($type === 'in' && $total_cost > 0) {
                $pdo->prepare("INSERT INTO finance_records (type, amount, description, created_at) VALUES ('expense', ?, ?, NOW())")
                    ->execute([$total_cost, 'Pembelian bahan: ' . $itemData['name']]);
            }

            $pdo->commit();
            $_SESSION['inventory_flash'] = ['success' => 'Mutasi stok berhasil disimpan.'];
        } catch (Throwable $e) {
            $pdo->rollBack();
            $_SESSION['inventory_flash'] = ['error' => 'Gagal menyimpan mutasi stok: ' . $e->getMessage()];
        }
        header('Location: stok.php');
        exit;
    }
}

$stock_filter = $_GET['filter'] ?? 'all';
$search = trim((string) ($_GET['q'] ?? ''));

$items = [];
$transactions = [];

try {
    $sql = "SELECT * FROM inventory_items WHERE 1=1";
    $params = [];

    if ($stock_filter === 'low') {
        $sql .= ' AND stock <= min_stock';
    } elseif ($stock_filter === 'healthy') {
        $sql .= ' AND stock > min_stock';
    }

    if ($search !== '') {
        $sql .= ' AND name LIKE ?';
        $params[] = '%' . $search . '%';
    }

    $sql .= ' ORDER BY stock ASC, name ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $items = $stmt->fetchAll();

    $trans_stmt = $pdo->query("SELECT it.*, ii.name AS item_name, ii.unit FROM inventory_transactions it JOIN inventory_items ii ON ii.id = it.item_id ORDER BY it.created_at DESC LIMIT 12");
    $transactions = $trans_stmt->fetchAll();
} catch (Throwable $e) {
    $items = [];
    $transactions = [];
}

ob_start();
?>

<div class="page-header">
    <h2>Stok &amp; Inventaris</h2>
    <p>Kelola bahan baku toko seperti bebek, ayam, gula, garam, minyak, dan kebutuhan produksi harian.</p>
</div>

<?php if ($flash): ?>
    <div class="alert-auto" style="padding:12px 16px;border-radius:10px;margin-bottom:18px;<?= !empty($flash['error']) ? 'background:#fdecea;color:#991b1b;border:1px solid #f4c7c2;' : 'background:#eafaf0;color:#065f46;border:1px solid #bfe9ce;' ?>">
        <?= e($flash['error'] ?? $flash['success']) ?>
    </div>
<?php endif; ?>

<div class="card" style="margin-bottom:22px;">
    <div class="card-body" style="padding:18px 20px;">
        <form method="get" style="display:flex;flex-wrap:wrap;gap:12px;align-items:center;">
            <input type="text" name="q" value="<?= e($search) ?>" placeholder="Cari barang..." style="flex:1;min-width:200px;padding:10px 12px;border:1px solid #dfe6e1;border-radius:10px;background:#fff;">
            <select name="filter" style="padding:10px 12px;border:1px solid #dfe6e1;border-radius:10px;background:#fff;min-width:180px;">
                <option value="all" <?= $stock_filter === 'all' ? 'selected' : '' ?>>Semua stok</option>
                <option value="low" <?= $stock_filter === 'low' ? 'selected' : '' ?>>Stok rendah</option>
                <option value="healthy" <?= $stock_filter === 'healthy' ? 'selected' : '' ?>>Stok aman</option>
            </select>
            <button type="submit" style="padding:10px 16px;border:none;border-radius:10px;background:#214b3b;color:#fff;font-weight:700;cursor:pointer;">Filter</button>
            <a href="stok.php" style="padding:10px 16px;border:1px solid #dfe6e1;border-radius:10px;background:#f8faf8;color:#214b3b;font-weight:600;">Reset</a>
        </form>
    </div>
</div>

<div style="display:grid;grid-template-columns:1.1fr 1fr;gap:22px;align-items:start;">
    <div class="card">
        <div class="card-head">
            <h3>Daftar Bahan Baku</h3>
            <span style="font-size:12px;color:#7a8479;"><?= count($items) ?> item</span>
        </div>
        <div class="card-body">
            <?php if (empty($items)): ?>
                <div class="empty">Belum ada data bahan baku. Tambahkan barang baru di form sebelah.</div>
            <?php else: ?>
                <?php foreach ($items as $item): ?>
                    <?php
                        $stock = (int)($item['stock'] ?? 0);
                        $min_stock = (int)($item['min_stock'] ?? 0);
                        $status = 'ok';
                        if ($stock <= 0) {
                            $status = 'low';
                        } elseif ($stock <= $min_stock) {
                            $status = 'medium';
                        }
                    ?>
                    <div class="stock-item">
                        <div>
                            <div class="si-name"><?= e($item['name']) ?></div>
                            <div class="si-cat"><?= e($item['category']) ?> · <?= e($item['unit']) ?></div>
                        </div>
                        <div style="display:flex;align-items:center;gap:8px;">
                            <span style="font-size:12px;color:#7a8479;">Min <?= $min_stock ?></span>
                            <span class="stock-qty <?= $status ?>"><?= $stock ?> <?= e($item['unit']) ?></span>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

    <div style="display:grid;gap:22px;">
        <div class="card">
            <div class="card-head">
                <h3>Tambah Barang Baru</h3>
            </div>
            <div class="card-body" style="padding:18px;">
                <form method="post">
                    <input type="hidden" name="add_item" value="1">
                    <div style="display:grid;gap:12px;">
                        <div>
                            <label style="display:block;font-size:12px;color:#5f6d61;font-weight:700;margin-bottom:6px;">Nama barang</label>
                            <input type="text" name="item_name" placeholder="Contoh: Bebek, Ayam, Gula, Garam" style="width:100%;padding:10px 12px;border:1px solid #dfe6e1;border-radius:10px;background:#fff;">
                        </div>
                        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">
                            <div>
                                <label style="display:block;font-size:12px;color:#5f6d61;font-weight:700;margin-bottom:6px;">Kategori</label>
                                <input type="text" name="item_category" value="Bahan" style="width:100%;padding:10px 12px;border:1px solid #dfe6e1;border-radius:10px;background:#fff;">
                            </div>
                            <div>
                                <label style="display:block;font-size:12px;color:#5f6d61;font-weight:700;margin-bottom:6px;">Satuan</label>
                                <input type="text" name="item_unit" value="pcs" style="width:100%;padding:10px 12px;border:1px solid #dfe6e1;border-radius:10px;background:#fff;">
                            </div>
                        </div>
                        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">
                            <div>
                                <label style="display:block;font-size:12px;color:#5f6d61;font-weight:700;margin-bottom:6px;">Stok awal</label>
                                <input type="number" min="0" name="item_stock" value="0" style="width:100%;padding:10px 12px;border:1px solid #dfe6e1;border-radius:10px;background:#fff;">
                            </div>
                            <div>
                                <label style="display:block;font-size:12px;color:#5f6d61;font-weight:700;margin-bottom:6px;">Minimal stok</label>
                                <input type="number" min="0" name="item_min_stock" value="0" style="width:100%;padding:10px 12px;border:1px solid #dfe6e1;border-radius:10px;background:#fff;">
                            </div>
                        </div>
                        <div>
                            <label style="display:block;font-size:12px;color:#5f6d61;font-weight:700;margin-bottom:6px;">Catatan</label>
                            <textarea name="item_notes" rows="3" style="width:100%;padding:10px 12px;border:1px solid #dfe6e1;border-radius:10px;background:#fff;resize:vertical;" placeholder="Misalnya: Bahan utama untuk nasi bebek goreng"></textarea>
                        </div>
                        <button type="submit" style="padding:11px 16px;border:none;border-radius:10px;background:#214b3b;color:#fff;font-weight:700;cursor:pointer;">Simpan Barang</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-head">
                <h3>Tambah / Kurangi Stok</h3>
            </div>
            <div class="card-body" style="padding:18px;">
                <form method="post">
                    <input type="hidden" name="save_transaction" value="1">
                    <div style="display:grid;gap:12px;">
                        <div>
                            <label style="display:block;font-size:12px;color:#5f6d61;font-weight:700;margin-bottom:6px;">Barang</label>
                            <select name="item_id" required style="width:100%;padding:10px 12px;border:1px solid #dfe6e1;border-radius:10px;background:#fff;">
                                <option value="">-- Pilih barang --</option>
                                <?php foreach ($items as $item): ?>
                                    <option value="<?= (int) $item['id'] ?>"><?= e($item['name']) ?> (<?= e($item['stock']) ?> <?= e($item['unit']) ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label style="display:block;font-size:12px;color:#5f6d61;font-weight:700;margin-bottom:6px;">Jenis mutasi</label>
                            <select name="transaction_type" style="width:100%;padding:10px 12px;border:1px solid #dfe6e1;border-radius:10px;background:#fff;">
                                <option value="in">Tambah stok</option>
                                <option value="out">Kurangi stok</option>
                            </select>
                        </div>
                        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">
                            <div>
                                <label style="display:block;font-size:12px;color:#5f6d61;font-weight:700;margin-bottom:6px;">Jumlah</label>
                                <input type="number" min="1" name="quantity" value="1" style="width:100%;padding:10px 12px;border:1px solid #dfe6e1;border-radius:10px;background:#fff;">
                            </div>
                            <div>
                                <label style="display:block;font-size:12px;color:#5f6d61;font-weight:700;margin-bottom:6px;">Harga per unit</label>
                                <input type="number" min="0" step="0.01" name="unit_price" value="0" style="width:100%;padding:10px 12px;border:1px solid #dfe6e1;border-radius:10px;background:#fff;">
                            </div>
                        </div>
                        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">
                            <div>
                                <label style="display:block;font-size:12px;color:#5f6d61;font-weight:700;margin-bottom:6px;">Total pengeluaran</label>
                                <input type="number" min="0" step="0.01" name="total_cost" value="0" style="width:100%;padding:10px 12px;border:1px solid #dfe6e1;border-radius:10px;background:#fff;">
                            </div>
                            <div>
                                <label style="display:block;font-size:12px;color:#5f6d61;font-weight:700;margin-bottom:6px;">Referensi</label>
                                <input type="text" name="reference" placeholder="PO/Nota/Belanja" style="width:100%;padding:10px 12px;border:1px solid #dfe6e1;border-radius:10px;background:#fff;">
                            </div>
                        </div>
                        <div>
                            <label style="display:block;font-size:12px;color:#5f6d61;font-weight:700;margin-bottom:6px;">Catatan</label>
                            <textarea name="transaction_notes" rows="3" style="width:100%;padding:10px 12px;border:1px solid #dfe6e1;border-radius:10px;background:#fff;resize:vertical;" placeholder="Contoh: Beli gula untuk produksi nasi bebek dan ayam bakar"></textarea>
                        </div>
                        <button type="submit" style="padding:11px 16px;border:none;border-radius:10px;background:#214b3b;color:#fff;font-weight:700;cursor:pointer;">Simpan Mutasi</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<div class="card" style="margin-top:22px;">
    <div class="card-head">
        <h3>Riwayat Mutasi</h3>
        <span style="font-size:12px;color:#7a8479;">12 terakhir</span>
    </div>
    <div class="card-body">
        <?php if (empty($transactions)): ?>
            <div class="empty">Belum ada catatan mutasi stok.</div>
        <?php else: ?>
            <?php foreach ($transactions as $trx): ?>
                <div class="stock-item">
                    <div>
                        <div class="si-name"><?= e($trx['item_name']) ?></div>
                        <div class="si-cat"><?= e($trx['reference']) ?> · <?= date('d M Y, H:i', strtotime($trx['created_at'])) ?></div>
                    </div>
                    <div style="display:flex;align-items:center;gap:8px;">
                        <span class="stock-qty <?= $trx['type'] === 'in' ? 'ok' : 'low' ?>"><?= $trx['type'] === 'in' ? '+' : '-' ?><?= (int)$trx['quantity'] ?> <?= e($trx['unit']) ?></span>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<?php
$page_content = ob_get_clean();
require_once __DIR__ . '/_layout.php';
?>
