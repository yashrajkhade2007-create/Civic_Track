<?php
/**
 * CivicTrack — Officer Notifications Center
 */

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole('officer');

$userId = getUserId();
$notifications = [];

try {
    $pdo = getDbConnection();

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'mark_all_read') {
        if (verifyCsrfToken()) {
            $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ?")->execute([$userId]);
            setFlash('success', 'All notifications marked as read.');
        }
        header('Location: notifications.php');
        exit;
    }

    $stmt = $pdo->prepare("
        SELECT n.*, c.reference_number
        FROM notifications n
        LEFT JOIN complaints c ON n.complaint_id = c.complaint_id
        WHERE n.user_id = ?
        ORDER BY n.created_at DESC
        LIMIT 50
    ");
    $stmt->execute([$userId]);
    $notifications = $stmt->fetchAll();

} catch (Exception $e) {
    $error = $e->getMessage();
}

$pageTitle = 'Officer Notifications — CivicTrack';
$isDashboard = true;
require_once __DIR__ . '/../includes/header.php';
?>

<div class="dashboard-wrapper">
    <?php require_once __DIR__ . '/../includes/sidebar.php'; ?>

    <div class="dashboard-main">
        <header class="dashboard-topbar">
            <div class="d-flex align-items-center gap-3">
                <button class="btn btn-sm btn-light border d-lg-none" id="sidebarToggleBtn">
                    <i class="bi bi-list fs-5"></i>
                </button>
                <div>
                    <h5 class="fw-bold text-dark mb-0">Officer Notifications</h5>
                    <small class="text-muted">Worker progress reports, completion alerts, and department assignments</small>
                </div>
            </div>

            <form method="POST" action="notifications.php">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="mark_all_read">
                <button type="submit" class="btn btn-sm btn-outline-primary">
                    <i class="bi bi-check2-all me-1"></i> Mark All Read
                </button>
            </form>
        </header>

        <main class="dashboard-content">
            <?php renderFlash(); ?>

            <div class="card-civic">
                <div class="card-civic-body p-0">
                    <?php if (!empty($notifications)): ?>
                        <div class="list-group list-group-flush">
                            <?php foreach ($notifications as $n): ?>
                                <div class="list-group-item p-3 <?= $n['is_read'] ? '' : 'bg-light border-start border-4 border-primary' ?>">
                                    <div class="d-flex justify-content-between align-items-start gap-2">
                                        <div>
                                            <div class="fw-bold text-dark small">
                                                <?php if (!$n['is_read']): ?>
                                                    <span class="badge bg-primary me-1">New</span>
                                                <?php endif; ?>
                                                <?= e($n['title']) ?>
                                            </div>
                                            <p class="small text-muted mb-1"><?= e($n['message']) ?></p>
                                            <small class="text-muted" style="font-size:0.75rem;"><?= timeAgo($n['created_at']) ?></small>
                                        </div>
                                        <?php if (!empty($n['complaint_id'])): ?>
                                            <a href="complaint-details.php?id=<?= (int)$n['complaint_id'] ?>" class="btn btn-sm btn-outline-primary flex-shrink-0">
                                                View Ticket
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <div class="text-center py-5">
                            <i class="bi bi-bell-slash fs-1 text-muted d-block mb-2"></i>
                            <h6 class="fw-bold text-dark">No Notifications Yet</h6>
                            <p class="text-muted small mb-0">Worker reports and new department assignments will appear here.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </main>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
