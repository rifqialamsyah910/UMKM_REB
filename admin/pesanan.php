<?php
require_once __DIR__ . '/../config/koneksi.php';

if (!is_logged_in()) { header('Location: ../login.php'); exit; }
if (!is_admin()) { header('Location: ../dashboard.php'); exit; }
ensure_addon_tables($pdo);

$workflow_message = $_SESSION['flash_order_workflow'] ?? '';
unset($_SESSION['flash_order_workflow']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $order_id = (int) ($_POST['order_id'] ?? 0);
    $transitions = [
        'confirm_order' => ['pending', 'confirmed'],
        'start_preparing' => ['confirmed', 'processing'],
        'mark_ready' => ['processing', 'shipped'],
    ];

    if (isset($transitions[$action]) && $order_id > 0) {
        try {
            $pdo->beginTransaction();
            $order_stmt = $pdo->prepare("SELECT id, order_code, status, delivery_method, delivery_partner, pickup_pin FROM orders WHERE id = ? FOR UPDATE");
            $order_stmt->execute([$order_id]);
            $order = $order_stmt->fetch();
            [$expected_status, $next_status] = $transitions[$action];

            if (!$order || $order['status'] !== $expected_status) {
                throw new RuntimeException('Status pesanan sudah berubah atau aksi tidak sesuai tahap. Muat ulang halaman.');
            }

            $pickup_pin = $order['pickup_pin'];
            if ($action === 'mark_ready' && $order['delivery_method'] === 'pickup' && empty($pickup_pin)) {
                $pickup_pin = (string) random_int(100000, 999999);
            }

            $courier_name = null;
            if ($action === 'mark_ready' && $order['delivery_method'] === 'delivery') {
                $partner = $order['delivery_partner'] ?: 'gosend';
                $couriers = [
                    'gosend' => ['Andi Pratama', 'Rizky Saputra', 'Dimas Setiawan'],
                    'grabexpress' => ['Budi Santoso', 'Fajar Maulana', 'Rian Hidayat'],
                    'shopee_xpress' => ['Ari Nugraha', 'Reza Firmansyah', 'Doni Kurniawan'],
                ];
                if (!isset($couriers[$partner])) $partner = 'gosend';
                $courier_name = $couriers[$partner][random_int(0, count($couriers[$partner]) - 1)];
                $tracking_started_at = date('Y-m-d H:i:s');

                $pdo->prepare("
                    UPDATE orders
                    SET status = ?, pickup_pin = ?, delivery_partner = ?, courier_name = ?, tracking_started_at = ?
                    WHERE id = ?
                ")->execute([$next_status, $pickup_pin, $partner, $courier_name, $tracking_started_at, $order_id]);
            } else {
                $pdo->prepare("UPDATE orders SET status = ?, pickup_pin = ? WHERE id = ?")
                    ->execute([$next_status, $pickup_pin, $order_id]);
            }

            $status_message = $next_status === 'confirmed'
                ? 'Pesanan dikonfirmasi'
                : ($next_status === 'processing' ? 'Pesanan mulai dibuat' : ($order['delivery_method'] === 'pickup' ? 'Pesanan siap diambil' : 'Pesanan siap dikirim'));
            $notification_message = $status_message . ' · ' . $order['order_code'];
            if ($courier_name !== null) {
                $notification_message .= ' · Kurir demo: ' . $courier_name;
            }
            $pdo->prepare("INSERT INTO notifications (type, reference_id, message) VALUES ('order_status', ?, ?)")
                ->execute([$order_id, $notification_message]);
            $pdo->commit();
            $_SESSION['flash_order_workflow'] = $status_message . ($courier_name !== null ? '. Kurir simulasi: ' . $courier_name . '.' : '.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $_SESSION['flash_order_workflow'] = $e instanceof RuntimeException ? $e->getMessage() : 'Gagal memperbarui status pesanan.';
        }

        header('Location: pesanan.php');
        exit;
    }

    if ($action === 'verify_pickup_pin' && $order_id > 0) {
        $submitted_pin = trim((string) ($_POST['pickup_pin'] ?? ''));
        try {
            $pdo->beginTransaction();
            $order_stmt = $pdo->prepare("SELECT id, order_code, status, delivery_method, pickup_pin, total_amount FROM orders WHERE id = ? FOR UPDATE");
            $order_stmt->execute([$order_id]);
            $order = $order_stmt->fetch();

            if (!$order || $order['status'] !== 'shipped' || $order['delivery_method'] !== 'pickup') {
                throw new RuntimeException('Pesanan ini belum siap atau bukan pesanan pickup.');
            }
            if (!preg_match('/^[0-9]{6}$/', $submitted_pin) || !hash_equals((string) $order['pickup_pin'], $submitted_pin)) {
                throw new RuntimeException('PIN salah. Pesanan belum dapat diserahkan.');
            }

            $pdo->prepare("UPDATE orders SET status = 'completed' WHERE id = ?")->execute([$order_id]);
            $income_check = $pdo->prepare("SELECT id FROM finance_records WHERE order_id = ? AND type = 'income' LIMIT 1");
            $income_check->execute([$order_id]);
            if (!$income_check->fetch()) {
                $pdo->prepare("INSERT INTO finance_records (order_id, type, amount, description) VALUES (?, 'income', ?, ?)")
                    ->execute([$order_id, $order['total_amount'], 'Pendapatan pickup ' . $order['order_code']]);
            }
            $pdo->prepare("INSERT INTO notifications (type, reference_id, message) VALUES ('order_status', ?, ?)")
                ->execute([$order_id, 'Pesanan pickup selesai diserahkan · ' . $order['order_code']]);
            $pdo->commit();
            $_SESSION['flash_order_workflow'] = 'PIN cocok. Pesanan ditandai selesai dan serah-terima tercatat.';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $_SESSION['flash_order_workflow'] = $e instanceof RuntimeException ? $e->getMessage() : 'Gagal memverifikasi PIN pickup.';
        }

        header('Location: pesanan.php');
        exit;
    }
}

$page_title   = 'Pesanan';
$current_page = 'pesanan';

$status_filter = $_GET['status'] ?? 'all';
$search = trim((string)($_GET['q'] ?? ''));

$orders = [];
try {
    $sql = "
         SELECT o.id, o.order_code, o.user_id, o.subtotal, o.shipping_cost, o.total_amount,
             o.payment_method, o.payment_detail, o.payment_status, o.delivery_method,
             o.delivery_partner, o.courier_name, o.tracking_started_at,
             o.shipping_address, o.phone, o.notes, o.status, o.created_at,
             u.name AS customer, u.email AS customer_email
        FROM orders o
        LEFT JOIN users u ON u.id = o.user_id
    ";
    $where = [];
    $params = [];

    if ($status_filter !== 'all') {
        $where[] = 'o.status = ?';
        $params[] = $status_filter;
    }

    if ($search !== '') {
        $where[] = '(o.order_code LIKE ? OR u.name LIKE ?)';
        $params[] = '%' . $search . '%';
        $params[] = '%' . $search . '%';
    }

    if (!empty($where)) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }

    $sql .= ' ORDER BY o.created_at DESC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $orders = $stmt->fetchAll();

    $order_items_map = [];
    $order_addons_map = [];
    if (!empty($orders)) {
        $order_ids = array_column($orders, 'id');
        $placeholders = implode(',', array_fill(0, count($order_ids), '?'));
        $items_stmt = $pdo->prepare("SELECT * FROM order_items WHERE order_id IN ($placeholders) ORDER BY id ASC");
        $items_stmt->execute($order_ids);
        $order_items = $items_stmt->fetchAll();

        foreach ($order_items as $item) {
            $order_items_map[$item['order_id']][] = $item;
        }

        if (!empty($order_items)) {
            $item_ids = array_column($order_items, 'id');
            $item_placeholders = implode(',', array_fill(0, count($item_ids), '?'));
            $addons_stmt = $pdo->prepare("SELECT * FROM order_item_addons WHERE order_item_id IN ($item_placeholders) ORDER BY id ASC");
            $addons_stmt->execute($item_ids);
            foreach ($addons_stmt->fetchAll() as $addon) {
                $order_addons_map[$addon['order_item_id']][] = $addon;
            }
        }
    }
} catch (Throwable $e) {
    $orders = [];
    $order_items_map = [];
    $order_addons_map = [];
}

ob_start();
?>

<div class="page-header">
    <h2>Kelola Pesanan</h2>
    <p>Review status, pencarian, dan daftar pesanan pelanggan secara cepat.</p>
</div>

<?php if ($workflow_message): ?>
    <div class="card" style="margin-bottom:16px;padding:13px 16px;color:#8b302b;border-color:#f0cbc7;">
        <?= e($workflow_message) ?>
    </div>
<?php endif; ?>

<style>
.order-detail-toggle{margin-top:8px;padding:7px 10px;border:1px solid #ead1cf;border-radius:7px;background:#fff;color:#b8322f;font-size:12px;font-weight:700;cursor:pointer}
.order-detail-toggle:hover{background:#fff0ed}
.order-detail{display:none;margin:0 12px 14px;padding:16px;background:#fff;border:1px solid #ece7e5;border-radius:10px}
.order-detail.open{display:block}
.order-detail-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px 20px;margin-bottom:16px}
.order-detail-label{display:block;margin-bottom:3px;color:#7a8479;font-size:11px;font-weight:700;text-transform:uppercase}
.order-detail-value{font-size:13px;color:#1f2620;overflow-wrap:anywhere}
.order-detail-items{border-top:1px solid #ece7e5;padding-top:12px}
.order-detail-items h4{margin:0 0 8px;font-size:13px;color:#1f2620}
.order-detail-item{display:flex;justify-content:space-between;gap:12px;padding:9px 0;border-bottom:1px solid #f1efed;font-size:12.5px}
.order-detail-item:last-child{border-bottom:none}
.order-detail-item-name{font-weight:700}
.order-detail-addon{margin-top:4px;color:#7a625e;font-size:11.5px}
.order-detail-total{display:flex;justify-content:space-between;gap:12px;padding-top:12px;font-size:13px;font-weight:700;color:#b8322f}
.order-workflow{margin:0 0 14px;padding:12px;background:#fff8f6;border:1px solid #f0dedb;border-radius:9px}
.order-workflow p{margin:0 0 9px;color:#71504c;font-size:12px}
.order-workflow button{padding:9px 12px;border:0;border-radius:7px;background:#e34d3d;color:#fff;font-size:12px;font-weight:700;cursor:pointer}
.order-workflow button:hover{background:#b8322f}
.pickup-pin-form{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.pickup-pin-form input{width:130px;padding:9px 10px;border:1px solid #e5c8c3;border-radius:7px;font:600 15px monospace;letter-spacing:3px;text-align:center}
.tracking-admin{margin:0 0 14px;padding:12px 14px;border:1px solid #f1dfb5;border-radius:9px;background:#fff9e9;color:#71531b;font-size:12px;line-height:1.6}
@media(max-width:600px){.order-detail-grid{grid-template-columns:1fr}.order-detail-item{font-size:12px}}
</style>

<div class="card" style="margin-bottom:22px;">
    <div class="card-body" style="padding:18px 20px;">
        <form method="get" style="display:flex;flex-wrap:wrap;gap:12px;align-items:center;">
            <input type="text" name="q" value="<?= e($search) ?>" placeholder="Cari kode / pelanggan..." style="flex:1;min-width:220px;padding:10px 12px;border:1px solid #dfe6e1;border-radius:10px;background:#fff;">
            <select name="status" style="padding:10px 12px;border:1px solid #dfe6e1;border-radius:10px;background:#fff;min-width:170px;">
                <option value="all" <?= $status_filter === 'all' ? 'selected' : '' ?>>Semua status</option>
                <option value="pending" <?= $status_filter === 'pending' ? 'selected' : '' ?>>Menunggu konfirmasi</option>
                <option value="confirmed" <?= $status_filter === 'confirmed' ? 'selected' : '' ?>>Dikonfirmasi</option>
                <option value="processing" <?= $status_filter === 'processing' ? 'selected' : '' ?>>Sedang dibuat</option>
                <option value="shipped" <?= $status_filter === 'shipped' ? 'selected' : '' ?>>Siap diambil / Dikirim</option>
                <option value="completed" <?= $status_filter === 'completed' ? 'selected' : '' ?>>Selesai</option>
                <option value="cancelled" <?= $status_filter === 'cancelled' ? 'selected' : '' ?>>Dibatalkan</option>
            </select>
            <button type="submit" style="padding:10px 16px;border:none;border-radius:10px;background:#214b3b;color:#fff;font-weight:700;cursor:pointer;">Filter</button>
            <a href="pesanan.php" style="padding:10px 16px;border:1px solid #dfe6e1;border-radius:10px;background:#f8faf8;color:#214b3b;font-weight:600;">Reset</a>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-head">
        <h3>Daftar Pesanan</h3>
        <span style="font-size:12px;color:#7a8479;"><?= count($orders) ?> data</span>
    </div>
    <div class="card-body">
        <?php if (empty($orders)): ?>
            <div class="empty">Belum ada pesanan yang sesuai dengan filter saat ini.</div>
        <?php else: ?>
            <?php foreach ($orders as $order): ?>
                <?php
                    $status_label = [
                        'pending' => 'Menunggu Konfirmasi',
                        'confirmed' => 'Dikonfirmasi',
                        'processing' => 'Sedang Dibuat',
                        'shipped' => $order['delivery_method'] === 'pickup' ? 'Siap Diambil' : 'Dikirim',
                        'completed' => 'Selesai',
                        'cancelled' => 'Dibatalkan',
                    ][$order['status']] ?? ucfirst($order['status']);
                ?>
                <div class="mini-order" style="padding:16px 12px;">
                    <div class="mo-left">
                        <div class="mo-icon">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"></path>
                                <path d="M3 6h18"></path>
                                <path d="M16 10a4 4 0 0 1-8 0"></path>
                            </svg>
                        </div>
                        <div class="mo-info">
                            <div class="mo-code"><?= e($order['order_code'] ?? 'ORDER') ?></div>
                            <div class="mo-name"><?= e($order['customer'] ?? 'Pelanggan') ?> · <?= date('d M Y, H:i', strtotime($order['created_at'])) ?></div>
                        </div>
                    </div>
                    <div class="mo-right">
                        <div class="mo-amount"><?= rupiah((float)($order['total_amount'] ?? 0)) ?></div>
                        <span class="mo-badge status-<?= e($order['status'] ?? 'pending') ?>"><?= e($status_label) ?></span>
                        <button type="button" class="order-detail-toggle" aria-expanded="false" onclick="toggleOrderDetail(<?= (int) $order['id'] ?>, this)">Lihat detail</button>
                    </div>
                </div>
                <div class="order-detail" id="order-detail-<?= (int) $order['id'] ?>">
                    <?php if ($order['status'] === 'pending'): ?>
                        <form class="order-workflow" method="post" onsubmit="return confirm('Konfirmasi menerima pesanan ini?')">
                            <input type="hidden" name="action" value="confirm_order">
                            <input type="hidden" name="order_id" value="<?= (int) $order['id'] ?>">
                            <p>Pesanan baru masuk dan menunggu konfirmasi admin.</p>
                            <button type="submit">Konfirmasi Pesanan</button>
                        </form>
                    <?php elseif ($order['status'] === 'confirmed'): ?>
                        <form class="order-workflow" method="post" onsubmit="return confirm('Mulai proses pembuatan pesanan ini?')">
                            <input type="hidden" name="action" value="start_preparing">
                            <input type="hidden" name="order_id" value="<?= (int) $order['id'] ?>">
                            <p>Pesanan sudah diterima dan siap mulai dibuat.</p>
                            <button type="submit">Mulai Buat Pesanan</button>
                        </form>
                    <?php elseif ($order['status'] === 'processing'): ?>
                        <form class="order-workflow" method="post" onsubmit="return confirm('Tandai pesanan selesai dibuat?')">
                            <input type="hidden" name="action" value="mark_ready">
                            <input type="hidden" name="order_id" value="<?= (int) $order['id'] ?>">
                            <p><?= $order['delivery_method'] === 'pickup' ? 'Pesanan selesai dibuat dan siap diserahkan kepada customer.' : 'Pesanan selesai dibuat dan siap dikirim.' ?></p>
                            <button type="submit"><?= $order['delivery_method'] === 'pickup' ? 'Pesanan Siap Diambil' : 'Tandai Dikirim' ?></button>
                        </form>
                    <?php elseif ($order['status'] === 'shipped' && $order['delivery_method'] === 'pickup'): ?>
                        <form class="order-workflow pickup-pin-form" method="post" onsubmit="return confirm('PIN cocok dan pesanan sudah diserahkan kepada customer?')">
                            <input type="hidden" name="action" value="verify_pickup_pin">
                            <input type="hidden" name="order_id" value="<?= (int) $order['id'] ?>">
                            <p style="flex-basis:100%">Minta PIN 6 digit dari customer sebelum menyerahkan pesanan.</p>
                            <input type="text" name="pickup_pin" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" placeholder="PIN customer" required>
                            <button type="submit">Verifikasi &amp; Selesaikan</button>
                        </form>
                    <?php elseif ($order['status'] === 'shipped'): ?>
                        <div class="order-workflow"><p>Pesanan sudah dikirim. Menunggu customer mengonfirmasi penerimaan.</p></div>
                    <?php endif; ?>

                    <div class="order-detail-grid">
                        <div><span class="order-detail-label">Pelanggan</span><div class="order-detail-value"><?= e($order['customer'] ?? 'Pelanggan') ?></div></div>
                        <div><span class="order-detail-label">Email</span><div class="order-detail-value"><?= e($order['customer_email'] ?? '-') ?></div></div>
                        <div><span class="order-detail-label">Nomor telepon</span><div class="order-detail-value"><?= e($order['phone'] ?? '-') ?></div></div>
                        <div><span class="order-detail-label">Pembayaran</span><div class="order-detail-value"><?= e(strtoupper($order['payment_method'])) ?><?= $order['payment_detail'] ? ' · ' . e(strtoupper($order['payment_detail'])) : '' ?> · <?= e(ucfirst($order['payment_status'])) ?></div></div>
                        <div><span class="order-detail-label">Pengiriman</span><div class="order-detail-value"><?= $order['delivery_method'] === 'pickup' ? 'Ambil di tempat' : 'Dikirim · ' . e(delivery_partner_label($order['delivery_partner'] ?? null)) ?></div></div>
                        <div><span class="order-detail-label">Alamat</span><div class="order-detail-value"><?= e($order['shipping_address'] ?: '-') ?></div></div>
                        <div><span class="order-detail-label">Catatan</span><div class="order-detail-value"><?= e($order['notes'] ?: '-') ?></div></div>
                    </div>

                    <?php if ($order['delivery_method'] === 'delivery' && !empty($order['tracking_started_at'])): ?>
                        <?php
                            $tracking_steps = delivery_tracking_steps();
                            $tracking_stage = delivery_tracking_stage_index($order['tracking_started_at']);
                        ?>
                        <div class="tracking-admin">
                            <strong>Tracking demo:</strong>
                            <?= e($order['courier_name'] ?: 'Kurir simulasi') ?> ·
                            <?= e(delivery_partner_label($order['delivery_partner'] ?? null)) ?> ·
                            <?= e($tracking_steps[$tracking_stage ?? 0]['title']) ?>.
                            Status bergerak otomatis tiap menit; ini bukan GPS langsung.
                        </div>
                    <?php endif; ?>

                    <div class="order-detail-items">
                        <h4>Item pesanan</h4>
                        <?php if (!empty($order_items_map[$order['id']])): ?>
                            <?php foreach ($order_items_map[$order['id']] as $item): ?>
                                <div class="order-detail-item">
                                    <div>
                                        <div class="order-detail-item-name"><?= e($item['product_name']) ?> · <?= (int) $item['quantity'] ?> × <?= rupiah($item['price']) ?></div>
                                        <?php foreach ($order_addons_map[$item['id']] ?? [] as $addon): ?>
                                            <div class="order-detail-addon">+ <?= e($addon['addon_name']) ?> · <?= (int) $addon['quantity'] ?> × <?= rupiah($addon['unit_price']) ?></div>
                                        <?php endforeach; ?>
                                    </div>
                                    <strong><?= rupiah($item['subtotal']) ?></strong>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="order-detail-value">Rincian item tidak tersedia.</div>
                        <?php endif; ?>
                        <div class="order-detail-total"><span>Subtotal <?= rupiah($order['subtotal']) ?> · Ongkir <?= rupiah($order['shipping_cost']) ?></span><span>Total <?= rupiah($order['total_amount']) ?></span></div>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<script>
function toggleOrderDetail(orderId, button) {
    const detail = document.getElementById('order-detail-' + orderId);
    const isOpen = detail.classList.toggle('open');
    button.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
    button.textContent = isOpen ? 'Tutup detail' : 'Lihat detail';
}
</script>

<?php
$page_content = ob_get_clean();
require_once __DIR__ . '/_layout.php';
?>
