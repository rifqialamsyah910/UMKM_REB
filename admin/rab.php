<?php
require_once __DIR__ . '/../config/koneksi.php';

if (!is_logged_in()) { header('Location: ../login.php'); exit; }
if (!is_admin()) { header('Location: ../dashboard.php'); exit; }

$pdo->exec("CREATE TABLE IF NOT EXISTS rab_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    budget_name VARCHAR(120) NOT NULL,
    category VARCHAR(80) NOT NULL DEFAULT 'Lainnya',
    item_name VARCHAR(150) NOT NULL,
    unit VARCHAR(30) NOT NULL DEFAULT 'pcs',
    quantity DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    unit_price DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    needed_by DATE NOT NULL,
    notes TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_rab_needed_by (needed_by),
    KEY idx_rab_budget_name (budget_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$page_title = 'RAB & Anggaran';
$current_page = 'rab';

if (empty($_SESSION['rab_csrf_token'])) {
    $_SESSION['rab_csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['rab_csrf_token'];
$flash = $_SESSION['rab_flash'] ?? null;
unset($_SESSION['rab_flash']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submitted_token = (string) ($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrf_token, $submitted_token)) {
        $_SESSION['rab_flash'] = ['error' => 'Sesi formulir tidak valid. Muat ulang halaman lalu coba lagi.'];
        header('Location: rab.php');
        exit;
    }

    if (isset($_POST['add_rab_item'])) {
        $budget_name = trim((string) ($_POST['budget_name'] ?? ''));
        $category = trim((string) ($_POST['category'] ?? 'Lainnya'));
        $item_name = trim((string) ($_POST['item_name'] ?? ''));
        $unit = trim((string) ($_POST['unit'] ?? ''));
        $quantity_input = trim((string) ($_POST['quantity'] ?? ''));
        $unit_price_input = trim((string) ($_POST['unit_price'] ?? ''));
        $needed_by = trim((string) ($_POST['needed_by'] ?? ''));
        $notes = trim((string) ($_POST['notes'] ?? ''));

        $quantity = filter_var($quantity_input, FILTER_VALIDATE_FLOAT);
        $unit_price = filter_var($unit_price_input, FILTER_VALIDATE_FLOAT);
        $date = DateTime::createFromFormat('!Y-m-d', $needed_by);
        $valid_date = $date && $date->format('Y-m-d') === $needed_by;

        if ($budget_name === '' || $item_name === '' || $unit === '' || !$valid_date || $quantity === false || $quantity <= 0 || $unit_price === false || $unit_price < 0) {
            $_SESSION['rab_flash'] = ['error' => 'Lengkapi nama RAB, kebutuhan, satuan, tanggal, volume, dan harga dengan nilai yang valid.'];
        } else {
            $stmt = $pdo->prepare("INSERT INTO rab_items (budget_name, category, item_name, unit, quantity, unit_price, needed_by, notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                $budget_name,
                $category ?: 'Lainnya',
                $item_name,
                $unit,
                $quantity,
                $unit_price,
                $needed_by,
                $notes !== '' ? $notes : null,
            ]);
            $_SESSION['rab_flash'] = ['success' => 'Item anggaran berhasil ditambahkan.'];
        }

        header('Location: rab.php?month=' . rawurlencode(substr($needed_by, 0, 7)));
        exit;
    }

    if (isset($_POST['delete_rab_item'])) {
        $item_id = filter_var($_POST['item_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$item_id || $item_id <= 0) {
            $_SESSION['rab_flash'] = ['error' => 'Item anggaran tidak valid.'];
        } else {
            $stmt = $pdo->prepare("DELETE FROM rab_items WHERE id = ?");
            $stmt->execute([$item_id]);
            $_SESSION['rab_flash'] = $stmt->rowCount() > 0
                ? ['success' => 'Item anggaran berhasil dihapus.']
                : ['error' => 'Item anggaran tidak ditemukan.'];
        }
        header('Location: rab.php?month=' . rawurlencode((string) ($_POST['month'] ?? date('Y-m'))));
        exit;
    }
}

$month = (string) ($_GET['month'] ?? date('Y-m'));
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
    $month = date('Y-m');
}

$summary_stmt = $pdo->prepare("SELECT COUNT(*) AS item_count, COALESCE(SUM(quantity * unit_price), 0) AS total_budget FROM rab_items WHERE DATE_FORMAT(needed_by, '%Y-%m') = ?");
$summary_stmt->execute([$month]);
$summary = $summary_stmt->fetch();

$items_stmt = $pdo->prepare("SELECT id, budget_name, category, item_name, unit, quantity, unit_price, needed_by, notes, (quantity * unit_price) AS line_total FROM rab_items WHERE DATE_FORMAT(needed_by, '%Y-%m') = ? ORDER BY needed_by DESC, created_at DESC");
$items_stmt->execute([$month]);
$items = $items_stmt->fetchAll();

ob_start();
?>

<div class="page-header">
    <h2>RAB &amp; Anggaran</h2>
    <p>Rencanakan biaya kebutuhan usaha. Total setiap item dihitung otomatis dari volume dikali harga satuan.</p>
</div>

<?php if ($flash): ?>
    <div class="alert-auto" role="status" style="padding:12px 16px;border-radius:10px;margin-bottom:18px;<?= !empty($flash['error']) ? 'background:#fdecea;color:#991b1b;border:1px solid #f4c7c2;' : 'background:#eafaf0;color:#065f46;border:1px solid #bfe9ce;' ?>">
        <?= e($flash['error'] ?? $flash['success']) ?>
    </div>
<?php endif; ?>

<div class="rab-summary">
    <div class="stat-card">
        <div class="sc-label">Total Rencana Anggaran</div>
        <div class="sc-value"><?= rupiah((float) $summary['total_budget']) ?></div>
        <div class="sc-sub">Periode <?= e($month) ?></div>
    </div>
    <div class="stat-card">
        <div class="sc-label">Item Kebutuhan</div>
        <div class="sc-value"><?= number_format((int) $summary['item_count'], 0, ',', '.') ?></div>
        <div class="sc-sub">Baris anggaran pada periode ini</div>
    </div>
</div>

<div class="rab-layout">
    <section class="card">
        <div class="card-head">
            <h3>Tambah Item RAB</h3>
        </div>
        <div class="card-body rab-form-body">
            <form method="post" class="rab-form">
                <input type="hidden" name="csrf_token" value="<?= e($csrf_token) ?>">
                <input type="hidden" name="add_rab_item" value="1">

                <label>
                    <span>Nama RAB / kebutuhan</span>
                    <input type="text" name="budget_name" maxlength="120" required placeholder="Contoh: Belanja operasional November">
                </label>

                <label>
                    <span>Nama barang / kebutuhan</span>
                    <input type="text" name="item_name" maxlength="150" required placeholder="Contoh: Minyak goreng">
                </label>

                <div class="rab-form-row">
                    <label>
                        <span>Kategori</span>
                        <select name="category">
                            <option>Bahan Baku</option>
                            <option>Operasional</option>
                            <option>Peralatan</option>
                            <option>Perawatan</option>
                            <option>Lainnya</option>
                        </select>
                    </label>
                    <label>
                        <span>Tanggal kebutuhan</span>
                        <input type="date" name="needed_by" value="<?= e(date('Y-m-d')) ?>" required>
                    </label>
                </div>

                <div class="rab-form-row">
                    <label>
                        <span>Volume</span>
                        <input type="number" name="quantity" min="0.01" step="0.01" required placeholder="1">
                    </label>
                    <label>
                        <span>Satuan</span>
                        <input type="text" name="unit" maxlength="30" required placeholder="kg, liter, pcs">
                    </label>
                </div>

                <label>
                    <span>Harga per satuan (Rp)</span>
                    <input type="number" name="unit_price" min="0" step="1" required placeholder="0">
                </label>

                <label>
                    <span>Catatan <small>(opsional)</small></span>
                    <textarea name="notes" rows="3" placeholder="Detail atau spesifikasi kebutuhan"></textarea>
                </label>

                <button type="submit" class="rab-submit">Tambah ke RAB</button>
            </form>
        </div>
    </section>

    <section class="card">
        <div class="card-head rab-list-head">
            <h3>Rincian Anggaran</h3>
            <form method="get" class="rab-filter">
                <label for="rab-month">Periode</label>
                <input type="month" id="rab-month" name="month" value="<?= e($month) ?>">
                <button type="submit">Tampilkan</button>
            </form>
        </div>
        <div class="rab-table-wrap">
            <?php if (empty($items)): ?>
                <div class="empty">Belum ada item anggaran pada periode ini.</div>
            <?php else: ?>
                <table class="rab-table">
                    <thead>
                        <tr>
                            <th>Kebutuhan</th>
                            <th>Volume</th>
                            <th>Harga / satuan</th>
                            <th>Total</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items as $item): ?>
                            <tr>
                                <td>
                                    <strong><?= e($item['item_name']) ?></strong>
                                    <small><?= e($item['budget_name']) ?> · <?= e($item['category']) ?></small>
                                    <small><?= date('d M Y', strtotime($item['needed_by'])) ?><?php if ($item['notes']): ?> · <?= e($item['notes']) ?><?php endif; ?></small>
                                </td>
                                <td><?= rtrim(rtrim(number_format((float) $item['quantity'], 2, ',', '.'), '0'), ',') ?> <?= e($item['unit']) ?></td>
                                <td><?= rupiah((float) $item['unit_price']) ?></td>
                                <td><strong><?= rupiah((float) $item['line_total']) ?></strong></td>
                                <td>
                                    <form method="post" onsubmit="return confirm('Hapus item anggaran ini?')">
                                        <input type="hidden" name="csrf_token" value="<?= e($csrf_token) ?>">
                                        <input type="hidden" name="delete_rab_item" value="1">
                                        <input type="hidden" name="item_id" value="<?= (int) $item['id'] ?>">
                                        <input type="hidden" name="month" value="<?= e($month) ?>">
                                        <button type="submit" class="rab-delete" aria-label="Hapus <?= e($item['item_name']) ?>">Hapus</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="3">Total rencana anggaran</td>
                            <td colspan="2"><?= rupiah((float) $summary['total_budget']) ?></td>
                        </tr>
                    </tfoot>
                </table>
            <?php endif; ?>
        </div>
    </section>
</div>

<style>
.rab-summary{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px;margin-bottom:22px}
.rab-layout{display:grid;grid-template-columns:minmax(280px,.8fr) minmax(0,1.6fr);gap:22px;align-items:start}
.rab-summary,.rab-layout{font-family:var(--sans)}
.rab-form-body{padding:20px}
.rab-form{display:grid;gap:14px}
.rab-form label{display:grid;gap:6px;min-width:0}
.rab-form label>span,.rab-filter label{font-size:12px;color:#5f6d61;font-weight:700}
.rab-form label small{font-weight:500;color:#879087}
.rab-form input,.rab-form select,.rab-form textarea,.rab-filter input{width:100%;padding:10px 12px;border:1px solid #dfe6e1;border-radius:9px;background:#fff;color:var(--text);font-family:var(--sans);font-size:14px}
.rab-form textarea{resize:vertical}
.rab-form-row{display:grid;grid-template-columns:1fr 1fr;gap:12px}
.rab-submit,.rab-filter button{padding:10px 15px;border:0;border-radius:9px;background:var(--green);color:#fff;font-family:var(--sans);font-size:14px;font-weight:700;cursor:pointer}
.rab-list-head{gap:16px;flex-wrap:wrap}
.rab-filter{display:flex;align-items:center;gap:8px}
.rab-filter input{width:auto;padding:8px 10px}
.rab-filter button{padding:9px 12px}
.rab-table-wrap{overflow-x:auto}
.rab-table{width:100%;border-collapse:collapse;font-family:var(--sans);font-size:14px}
.rab-table th,.rab-table td{padding:13px 15px;text-align:left;border-bottom:1px solid #f0f3ef;vertical-align:top;white-space:nowrap}
.rab-table th{font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;background:#fff}
.rab-table td:first-child{min-width:210px;white-space:normal}
.rab-table td strong{color:var(--text);font-size:15px}
.rab-table td small{display:block;color:var(--muted);font-size:12px;margin-top:3px}
.rab-table tfoot td{background:#fafcf9;color:var(--green);font-weight:700;border-bottom:0}
.rab-delete{padding:6px 9px;border:1px solid #f4c7c2;border-radius:7px;background:#fff;color:#a52a21;font-family:var(--sans);font-size:12px;font-weight:700;cursor:pointer}
@media(max-width:1050px){.rab-layout{grid-template-columns:1fr}}
@media(max-width:600px){.rab-summary{grid-template-columns:1fr;gap:12px}.rab-form-row{grid-template-columns:1fr}.rab-list-head{align-items:flex-start}.rab-filter{width:100%;flex-wrap:wrap}.rab-filter input{flex:1;min-width:130px}}
</style>

<?php
$page_content = ob_get_clean();
require_once __DIR__ . '/_layout.php';
?>
