<?php
require_once __DIR__ . '/../config/koneksi.php';

// Cek login & admin
if (!is_logged_in()) { header('Location: ../login.php'); exit; }
if (!is_admin()) { header('Location: ../dashboard.php'); exit; }

$page_title   = 'Dashboard';
$current_page = 'dashboard';

ob_start();
?>

<div class="page-header">
    <h2>Ringkasan Toko</h2>
    <p>Pantau performa penjualan dan aktivitas toko Anda dalam satu tampilan.</p>
</div>

<?php
// Query
$total_produk = (int) $pdo->query("SELECT COUNT(*) FROM products WHERE is_active = 1")->fetchColumn();
$total_pesanan_hari_ini = (int) $pdo->query("SELECT COUNT(*) FROM orders WHERE DATE(created_at) = CURDATE()")->fetchColumn();
$total_pesanan_bulan_ini = (int) $pdo->query("SELECT COUNT(*) FROM orders WHERE MONTH(created_at) = MONTH(CURDATE()) AND YEAR(created_at) = YEAR(CURDATE())")->fetchColumn();
$pendapatan_bulan = (float) $pdo->query("SELECT COALESCE(SUM(amount), 0) FROM finance_records WHERE type = 'income' AND MONTH(created_at) = MONTH(CURDATE()) AND YEAR(created_at) = YEAR(CURDATE())")->fetchColumn();
$pending_orders = (int) $pdo->query("SELECT COUNT(*) FROM orders WHERE status = 'pending'")->fetchColumn();
$stok_rendah = $pdo->query("SELECT p.id, p.name, p.stock, p.low_stock_threshold, c.name AS category_name FROM products p LEFT JOIN categories c ON c.id = p.category_id WHERE p.is_active = 1 AND p.stock <= p.low_stock_threshold ORDER BY p.stock ASC LIMIT 8")->fetchAll();
$pesanan_terbaru = $pdo->query("SELECT o.id, o.order_code, o.total_amount, o.status, o.created_at, u.name AS customer FROM orders o LEFT JOIN users u ON u.id = o.user_id ORDER BY o.created_at DESC LIMIT 6")->fetchAll();
?>

<div class="stat-grid">
    <div class="stat-card">
        <div class="sc-head">
            <div class="sc-icon green">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"></path>
                    <polyline points="3.27 6.96 12 12.01 20.73 6.96"></polyline>
                    <line x1="12" y1="22.08" x2="12" y2="12"></line>
                </svg>
            </div>
        </div>
        <div class="sc-label">Produk Aktif</div>
        <div class="sc-value"><?= number_format($total_produk, 0, ',', '.') ?></div>
        <div class="sc-sub">Produk siap dijual</div>
    </div>

    <div class="stat-card">
        <div class="sc-head">
            <div class="sc-icon blue">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"></path>
                    <path d="M3 6h18"></path>
                    <path d="M16 10a4 4 0 0 1-8 0"></path>
                </svg>
            </div>
        </div>
        <div class="sc-label">Pesanan Hari Ini</div>
        <div class="sc-value"><?= number_format($total_pesanan_hari_ini, 0, ',', '.') ?></div>
        <div class="sc-sub"><?= $total_pesanan_bulan_ini ?> pesanan bulan ini</div>
    </div>

    <div class="stat-card">
        <div class="sc-head">
            <div class="sc-icon gold">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                    <line x1="12" y1="1" x2="12" y2="23"></line>
                    <path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"></path>
                </svg>
            </div>
        </div>
        <div class="sc-label">Pendapatan Bulan Ini</div>
        <div class="sc-value"><?= rupiah($pendapatan_bulan) ?></div>
        <div class="sc-sub">Total pendapatan tercatat</div>
    </div>

    <div class="stat-card">
        <div class="sc-head">
            <div class="sc-icon red">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="10"></circle>
                    <line x1="12" y1="8" x2="12" y2="12"></line>
                    <line x1="12" y1="16" x2="12.01" y2="16"></line>
                </svg>
            </div>
        </div>
        <div class="sc-label">Perlu Tindakan</div>
        <div class="sc-value"><?= number_format($pending_orders + count($stok_rendah), 0, ',', '.') ?></div>
        <div class="sc-sub"><?= $pending_orders ?> pesanan · <?= count($stok_rendah) ?> stok rendah</div>
    </div>
</div>

<div class="grid-2">
    <div class="card">
        <div class="card-head">
            <h3>Pesanan Terbaru</h3>
            <a href="pesanan.php">
                Lihat Semua
                <svg class="svg-icon svg-icon-sm" viewBox="0 0 24 24">
                    <line x1="5" y1="12" x2="19" y2="12"></line>
                    <polyline points="12 5 19 12 12 19"></polyline>
                </svg>
            </a>
        </div>
        <div class="card-body">
            <?php if (empty($pesanan_terbaru)): ?>
                <div class="empty">Belum ada pesanan masuk.</div>
            <?php else: ?>
                <?php foreach ($pesanan_terbaru as $pt): ?>
                    <a href="pesanan.php?id=<?= (int)$pt['id'] ?>" class="mini-order">
                        <div class="mo-left">
                            <div class="mo-icon">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"></path>
                                    <path d="M3 6h18"></path>
                                    <path d="M16 10a4 4 0 0 1-8 0"></path>
                                </svg>
                            </div>
                            <div class="mo-info">
                                <div class="mo-code"><?= e($pt['order_code']) ?></div>
                                <div class="mo-name"><?= e($pt['customer'] ?? 'Customer') ?> · <?= date('d M, H:i', strtotime($pt['created_at'])) ?></div>
                            </div>
                        </div>
                        <div class="mo-right">
                            <div class="mo-amount"><?= rupiah($pt['total_amount']) ?></div>
                            <span class="mo-badge status-<?= e($pt['status']) ?>"><?= e(ucfirst($pt['status'])) ?></span>
                        </div>
                    </a>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <div class="card-head">
            <h3>Stok Rendah</h3>
            <a href="produk.php">
                Kelola
                <svg class="svg-icon svg-icon-sm" viewBox="0 0 24 24">
                    <line x1="5" y1="12" x2="19" y2="12"></line>
                    <polyline points="12 5 19 12 12 19"></polyline>
                </svg>
            </a>
        </div>
        <div class="card-body">
            <?php if (empty($stok_rendah)): ?>
                <div class="empty">
                    Semua stok aman.<br>
                    <span style="font-size:12px">Tidak ada produk yang perlu segera diisi.</span>
                </div>
            <?php else: ?>
                <?php foreach ($stok_rendah as $sr): ?>
                    <?php
                        $qty_class = 'ok';
                        if ($sr['stock'] <= 0) $qty_class = 'low';
                        elseif ($sr['stock'] <= $sr['low_stock_threshold'] / 2) $qty_class = 'low';
                        elseif ($sr['stock'] <= $sr['low_stock_threshold']) $qty_class = 'medium';
                    ?>
                    <div class="stock-item">
                        <div>
                            <div class="si-name"><?= e($sr['name']) ?></div>
                            <div class="si-cat"><?= e($sr['category_name'] ?? 'Umum') ?></div>
                        </div>
                        <div class="stock-qty <?= $qty_class ?>"><?= (int)$sr['stock'] ?> tersisa</div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php
$page_content = ob_get_clean();
require_once __DIR__ . '/_layout.php';
?>