<?php
/**
 * CivicTrack — Officer: Monitor Assigned Field Workers, Tasks & Work Reports
 */

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole('officer');

$userId = getUserId();
$userName = getUserName();
$deptId = getUserDeptId();
$baseUrl = getBaseUrl();

$selectedWorkerId = (int)($_GET['worker_id'] ?? 0);
$workers = [];
$workerTasks = [];
$workerReports = [];

try {
    $pdo = getDbConnection();

    // Fetch workers assigned to this officer (or in this officer's department)
    $wStmt = $pdo->prepare("
        SELECT u.*, cat.category_name, d.dept_name,
               (SELECT COUNT(*) FROM complaints c WHERE c.assigned_worker_id = u.user_id) AS total_tasks,
               (SELECT COUNT(*) FROM complaints c WHERE c.assigned_worker_id = u.user_id AND c.status = 'In Progress') AS in_progress_tasks,
               (SELECT COUNT(*) FROM complaints c WHERE c.assigned_worker_id = u.user_id AND c.status IN ('Resolved', 'Closed')) AS resolved_tasks,
               (SELECT COUNT(*) FROM complaints c WHERE c.assigned_worker_id = u.user_id AND c.status NOT IN ('Resolved', 'Closed')) AS pending_tasks,
               (SELECT COUNT(*) FROM worker_reports wr WHERE wr.worker_id = u.user_id) AS total_reports
        FROM users u
        LEFT JOIN complaint_categories cat ON u.assigned_category_id = cat.category_id
        LEFT JOIN departments d ON u.dept_id = d.dept_id
        WHERE u.role = 'worker'
          AND (u.assigned_officer_id = ? OR u.dept_id = ?)
        ORDER BY u.name ASC
    ");
    $wStmt->execute([$userId, $deptId]);
    $workers = $wStmt->fetchAll();

    $workerIds = array_map(fn($w) => (int)$w['user_id'], $workers);

    if (!empty($workerIds)) {
        $filterIds = ($selectedWorkerId > 0 && in_array($selectedWorkerId, $workerIds, true))
            ? [$selectedWorkerId]
            : $workerIds;

        $placeholders = implode(',', array_fill(0, count($filterIds), '?'));

        // Fetch tasks assigned to these workers
        $tStmt = $pdo->prepare("
            SELECT c.*, cat.category_name, w.name AS worker_name, w.assigned_area AS worker_area
            FROM complaints c
            JOIN complaint_categories cat ON c.category_id = cat.category_id
            JOIN users w ON c.assigned_worker_id = w.user_id
            WHERE c.assigned_worker_id IN ({$placeholders})
            ORDER BY c.updated_at DESC
            LIMIT 25
        ");
        $tStmt->execute($filterIds);
        $workerTasks = $tStmt->fetchAll();

        // Fetch work reports & completion photos submitted by these workers
        $rStmt = $pdo->prepare("
            SELECT wr.*, c.reference_number, c.title AS complaint_title, c.address,
                   w.name AS worker_name, w.assigned_area AS worker_area
            FROM worker_reports wr
            JOIN complaints c ON wr.complaint_id = c.complaint_id
            JOIN users w ON wr.worker_id = w.user_id
            WHERE wr.worker_id IN ({$placeholders})
            ORDER BY wr.created_at DESC
            LIMIT 25
        ");
        $rStmt->execute($filterIds);
        $workerReports = $rStmt->fetchAll();
    }

} catch (Exception $e) {
    $error = $e->getMessage();
}

$pageTitle = 'My Field Workers — CivicTrack Officer';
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
                    <h5 class="fw-bold text-dark mb-0">Field Workers &amp; Work Reports</h5>
                    <small class="text-muted">Monitor assigned workers, live task progress, remarks, and completion photos</small>
                </div>
            </div>

            <div class="d-flex gap-2">
                <?php if ($selectedWorkerId > 0): ?>
                    <a href="workers.php" class="btn btn-sm btn-outline-primary">Show All Workers</a>
                <?php endif; ?>
                <a href="dashboard.php" class="btn btn-sm btn-outline-secondary">
                    <i class="bi bi-arrow-left me-1"></i> Desk Dashboard
                </a>
            </div>
        </header>

        <main class="dashboard-content">
            <?php renderFlash(); ?>

            <!-- Workers Overview Table -->
            <div class="card-civic mb-4">
                <div class="card-civic-header">
                    <div>
                        <h6 class="card-civic-title">Assigned Field Workers (<?= count($workers) ?>)</h6>
                        <small class="text-muted">Workers supervised by you or operating in your department</small>
                    </div>
                </div>
                <div class="card-civic-body p-0">
                    <?php if (!empty($workers)): ?>
                        <div class="table-responsive">
                            <table class="table table-civic mb-0">
                                <thead>
                                    <tr>
                                        <th>Worker</th>
                                        <th>Assigned Area</th>
                                        <th>Category</th>
                                        <th>Tasks Progress</th>
                                        <th>Reports</th>
                                        <th>Status</th>
                                        <th class="text-end">Inspect</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($workers as $w): ?>
                                        <?php
                                            $tot = (int)$w['total_tasks'];
                                            $res = (int)$w['resolved_tasks'];
                                            $pct = $tot > 0 ? round(($res / $tot) * 100) : 0;
                                        ?>
                                        <tr class="<?= ($selectedWorkerId === (int)$w['user_id']) ? 'table-primary' : '' ?>">
                                            <td>
                                                <div class="fw-bold text-dark"><?= e($w['name']) ?></div>
                                                <small class="text-muted"><?= e($w['phone']) ?> &bull; <?= e($w['email']) ?></small>
                                            </td>
                                            <td>
                                                <span class="badge bg-light text-dark border">
                                                    <i class="bi bi-geo-alt-fill text-danger me-1"></i><?= e($w['assigned_area'] ?: 'Unassigned') ?>
                                                </span>
                                            </td>
                                            <td><small class="text-dark fw-semibold"><?= e($w['category_name'] ?: 'General') ?></small></td>
                                            <td style="min-width:170px;">
                                                <div class="d-flex justify-content-between small mb-1">
                                                    <span><strong><?= $res ?></strong>/<?= $tot ?> resolved</span>
                                                    <span class="text-muted"><?= $pct ?>%</span>
                                                </div>
                                                <div class="progress" style="height:6px;">
                                                    <div class="progress-bar bg-success" style="width:<?= $pct ?>%"></div>
                                                </div>
                                                <small class="text-muted" style="font-size:0.72rem;">
                                                    In Progress: <?= (int)$w['in_progress_tasks'] ?> &bull; Open: <?= (int)$w['pending_tasks'] ?>
                                                </small>
                                            </td>
                                            <td>
                                                <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle">
                                                    <?= (int)$w['total_reports'] ?> report(s)
                                                </span>
                                            </td>
                                            <td>
                                                <?php if ($w['status'] === 'active'): ?>
                                                    <span class="badge bg-success-subtle text-success border border-success-subtle">Active</span>
                                                <?php else: ?>
                                                    <span class="badge bg-secondary-subtle text-secondary border"><?= ucfirst(e($w['status'])) ?></span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-end">
                                                <a href="workers.php?worker_id=<?= (int)$w['user_id'] ?>" class="btn btn-sm btn-outline-primary">
                                                    Filter Tasks &amp; Reports
                                                </a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <div class="text-center py-5">
                            <i class="bi bi-people fs-1 text-muted d-block mb-2"></i>
                            <h6 class="fw-bold text-dark">No Field Workers Assigned Yet</h6>
                            <p class="text-muted small mb-0">Municipal Administration can assign field workers to your supervision from Users &amp; Workers.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="row g-4">
                <!-- Worker Work Reports & Photos -->
                <div class="col-lg-6">
                    <div class="card-civic h-100">
                        <div class="card-civic-header">
                            <div>
                                <h6 class="card-civic-title">Worker Work Reports &amp; Photos</h6>
                                <small class="text-muted">Latest progress updates and completion photos reported by workers</small>
                            </div>
                        </div>
                        <div class="card-civic-body">
                            <?php if (!empty($workerReports)): ?>
                                <?php foreach ($workerReports as $rep): ?>
                                    <div class="border rounded-3 p-3 mb-3 bg-light">
                                        <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
                                            <div>
                                                <a href="complaint-details.php?id=<?= (int)$rep['complaint_id'] ?>" class="fw-bold font-monospace text-primary text-decoration-none">
                                                    <?= e($rep['reference_number']) ?>
                                                </a>
                                                <span class="small text-muted ms-1">by <strong><?= e($rep['worker_name']) ?></strong></span>
                                            </div>
                                            <?= getStatusBadge($rep['status_reported']) ?>
                                        </div>
                                        <div class="small fw-semibold text-dark mb-1"><?= e($rep['complaint_title']) ?></div>
                                        <p class="small text-muted mb-2"><?= nl2br(e($rep['work_summary'])) ?></p>
                                        <?php if (!empty($rep['completion_photo'])): ?>
                                            <div class="mb-2">
                                                <a href="<?= $baseUrl . e($rep['completion_photo']) ?>" target="_blank">
                                                    <img src="<?= $baseUrl . e($rep['completion_photo']) ?>" alt="Completion Proof"
                                                         class="img-thumbnail rounded-3" style="max-height:140px;">
                                                </a>
                                            </div>
                                        <?php endif; ?>
                                        <div class="d-flex justify-content-between align-items-center text-muted" style="font-size:0.75rem;">
                                            <span><i class="bi bi-clock me-1"></i><?= formatDateTime($rep['created_at']) ?></span>
                                            <a href="complaint-details.php?id=<?= (int)$rep['complaint_id'] ?>" class="text-primary text-decoration-none fw-semibold">
                                                Inspect Ticket &rarr;
                                            </a>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <p class="text-muted small text-center py-4 mb-0">No work reports submitted yet.</p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Assigned Tasks of Workers -->
                <div class="col-lg-6">
                    <div class="card-civic h-100">
                        <div class="card-civic-header">
                            <div>
                                <h6 class="card-civic-title">Worker Assigned Tasks (<?= count($workerTasks) ?>)</h6>
                                <small class="text-muted">Live status of complaints allocated to your workers</small>
                            </div>
                        </div>
                        <div class="card-civic-body p-0">
                            <?php if (!empty($workerTasks)): ?>
                                <div class="table-responsive">
                                    <table class="table table-civic mb-0">
                                        <thead>
                                            <tr>
                                                <th>Ticket</th>
                                                <th>Worker</th>
                                                <th>Status</th>
                                                <th class="text-end">View</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($workerTasks as $t): ?>
                                                <tr>
                                                    <td>
                                                        <div class="fw-bold font-monospace small text-primary"><?= e($t['reference_number']) ?></div>
                                                        <div class="small text-dark text-truncate" style="max-width:190px;" title="<?= e($t['title']) ?>"><?= e($t['title']) ?></div>
                                                        <small class="text-muted"><?= e($t['ward'] ?: $t['address']) ?></small>
                                                    </td>
                                                    <td>
                                                        <div class="small fw-semibold text-dark"><?= e($t['worker_name']) ?></div>
                                                        <small class="text-muted"><?= e($t['worker_area']) ?></small>
                                                    </td>
                                                    <td><?= getStatusBadge($t['status']) ?></td>
                                                    <td class="text-end">
                                                        <a href="complaint-details.php?id=<?= (int)$t['complaint_id'] ?>" class="btn btn-sm btn-outline-primary">
                                                            Open
                                                        </a>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php else: ?>
                                <p class="text-muted small text-center py-4 mb-0">No tasks assigned to workers yet.</p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </main>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
