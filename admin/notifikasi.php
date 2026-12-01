<?php
require_once __DIR__ . '/../config/koneksi.php';

if (!is_logged_in()) { header('Location: ../login.php'); exit; }
if (!is_admin()) { header('Location: ../dashboard.php'); exit; }

$page_title   = 'Notifikasi';
$current_page = 'notifikasi';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_all'])) {
    try {
        $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE is_read = 0")->execute();
        $_SESSION['flash_admin_notice'] = 'Semua notifikasi sudah dibaca.';
    } catch (Throwable $e) {
        $_SESSION['flash_admin_notice'] = 'Tidak dapat memperbarui notifikasi.';
    }
    header('Location: notifikasi.php');
    exit;
}

$notifications = [];
try {
    $notifications = $pdo->query("SELECT id, type, message, is_read, created_at FROM notifications ORDER BY created_at DESC")->fetchAll();
} catch (Throwable $e) {
    $notifications = [];
}

ob_start();
?>

<div class="page-header">
    <h2>Notifikasi</h2>
    <p>Kelola semua pemberitahuan penting toko dan status aktivitas terbaru.</p>
</div>

<div class="card" style="margin-bottom:22px;">
    <div class="card-body" style="padding:18px 20px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;">
        <span style="font-size:13px;color:#6b766f;">Total: <?= count($notifications) ?> notifikasi</span>
        <form method="post">
            <button type="submit" name="mark_all" value="1" style="padding:10px 16px;border:none;border-radius:10px;background:#214b3b;color:#fff;font-weight:700;cursor:pointer;">Tandai semua dibaca</button>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-head">
        <h3>Daftar Notifikasi</h3>
    </div>
    <div class="card-body">
        <?php if (empty($notifications)): ?>
            <div class="empty">Belum ada notifikasi.</div>
        <?php else: ?>
            <?php foreach ($notifications as $note): ?>
                <div class="notif-item-dd <?= !$note['is_read'] ? 'unread' : '' ?>" style="margin:10px 0;">
                    <strong><?= e($note['message'] ?? 'Notifikasi baru') ?></strong>
                    <small><?= date('d M Y, H:i', strtotime($note['created_at'])) ?></small>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<?php
if (!empty($_SESSION['flash_admin_notice'])):
    echo '<script>alert(' . json_encode($_SESSION['flash_admin_notice']) . ');</script>';
    unset($_SESSION['flash_admin_notice']);
endif;

$page_content = ob_get_clean();
require_once __DIR__ . '/_layout.php';
?>
