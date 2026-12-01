<?php
require_once __DIR__ . '/../config/koneksi.php';

if (!is_logged_in()) { header('Location: ../login.php'); exit; }
if (!is_admin()) { header('Location: ../dashboard.php'); exit; }

$page_title   = 'Keuangan';
$current_page = 'keuangan';

$month = $_GET['month'] ?? date('Y-m');

$income = 0.0;
$expense = 0.0;
$records = [];

try {
    $stmt_income = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM finance_records WHERE type = 'income' AND DATE_FORMAT(created_at, '%Y-%m') = ?");
    $stmt_income->execute([$month]);
    $income = (float) $stmt_income->fetchColumn();

    $stmt_expense = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM finance_records WHERE type = 'expense' AND DATE_FORMAT(created_at, '%Y-%m') = ?");
    $stmt_expense->execute([$month]);
    $expense = (float) $stmt_expense->fetchColumn();

    $stmt_records = $pdo->prepare("SELECT id, type, amount, note, created_at FROM finance_records WHERE DATE_FORMAT(created_at, '%Y-%m') = ? ORDER BY created_at DESC LIMIT 10");
    $stmt_records->execute([$month]);
    $records = $stmt_records->fetchAll();
} catch (Throwable $e) {
    $income = 0.0;
    $expense = 0.0;
    $records = [];
}

$net = $income - $expense;
ob_start();
?>

<div class="page-header">
    <h2>Keuangan</h2>
    <p>Kelola pendapatan, pengeluaran, dan arus kas bulanan toko.</p>
</div>

<div class="card" style="margin-bottom:22px;">
    <div class="card-body" style="padding:18px 20px;">
        <form method="get" style="display:flex;flex-wrap:wrap;gap:12px;align-items:center;">
            <label for="month" style="font-size:13px;color:#5f6d61;font-weight:600;">Bulan</label>
            <input type="month" id="month" name="month" value="<?= e($month) ?>" style="padding:10px 12px;border:1px solid #dfe6e1;border-radius:10px;background:#fff;">
            <button type="submit" style="padding:10px 16px;border:none;border-radius:10px;background:#214b3b;color:#fff;font-weight:700;cursor:pointer;">Tampilkan</button>
        </form>
    </div>
</div>

<div class="stat-grid">
    <div class="stat-card">
        <div class="sc-head">
            <div class="sc-icon green">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                    <line x1="12" y1="1" x2="12" y2="23"></line>
                    <path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"></path>
                </svg>
            </div>
        </div>
        <div class="sc-label">Pendapatan</div>
        <div class="sc-value"><?= rupiah($income) ?></div>
        <div class="sc-sub">Total pemasukan</div>
    </div>

    <div class="stat-card">
        <div class="sc-head">
            <div class="sc-icon red">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                    <line x1="12" y1="1" x2="12" y2="23"></line>
                    <path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"></path>
                </svg>
            </div>
        </div>
        <div class="sc-label">Pengeluaran</div>
        <div class="sc-value"><?= rupiah($expense) ?></div>
        <div class="sc-sub">Biaya operasional</div>
    </div>

    <div class="stat-card" style="grid-column: span 2;">
        <div class="sc-head">
            <div class="sc-icon blue">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M3 12h18"></path>
                    <path d="M12 3v18"></path>
                </svg>
            </div>
        </div>
        <div class="sc-label">Saldo Bersih</div>
        <div class="sc-value"><?= rupiah($net) ?></div>
        <div class="sc-sub">Pendapatan dikurangi pengeluaran</div>
    </div>
</div>

<div class="card">
    <div class="card-head">
        <h3>Catatan Keuangan</h3>
        <span style="font-size:12px;color:#7a8479;">Periode <?= e($month) ?></span>
    </div>
    <div class="card-body">
        <?php if (empty($records)): ?>
            <div class="empty">Belum ada catatan keuangan untuk periode ini.</div>
        <?php else: ?>
            <?php foreach ($records as $rec): ?>
                <div class="stock-item">
                    <div>
                        <div class="si-name"><?= e($rec['note'] ?: 'Catatan transaksi') ?></div>
                        <div class="si-cat"><?= date('d M Y, H:i', strtotime($rec['created_at'])) ?></div>
                    </div>
                    <span class="stock-qty <?= ($rec['type'] ?? 'income') === 'income' ? 'ok' : 'low' ?>">
                        <?= (($rec['type'] ?? 'income') === 'income' ? '+' : '-') . rupiah((float)($rec['amount'] ?? 0)) ?>
                    </span>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<?php
$page_content = ob_get_clean();
require_once __DIR__ . '/_layout.php';
?>
