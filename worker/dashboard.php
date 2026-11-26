<?php
/**
 * CivicTrack — Field Worker Dashboard
 * Reuses Officer Dashboard design & CSS
 */

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole('worker');

$userId = getUserId();
$userName = getUserName();
$baseUrl = getBaseUrl();

$workerProfile = null;
$kpi = [
    'total' => 0,
    'pending' => 0,
    'in_progress' => 0,
    'resolved' => 0,
    'overdue' => 0
];
$activeQueue = [];

try {
    $pdo = getDbConnection();

    // Fetch worker assignment metadata (area, category, department, supervising officer)
    $stmt = $pdo->prepare("
        SELECT u.*, d.dept_name, cat.category_name, o.name AS officer_name, o.phone AS officer_phone
        FROM users u
        LEFT JOIN departments d ON u.dept_id = d.dept_id
        LEFT JOIN complaint_categories cat ON u.assigned_category_id = cat.category_id
        LEFT JOIN users o ON u.assigned_officer_id = o.user_id
        WHERE u.user_id = ?
    ");
    $stmt->execute([$userId]);
    $workerProfile = $stmt->fetch();

    // KPI counts strictly for complaints assigned to this worker
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM complaints WHERE assigned_worker_id = ?");
    $stmt->execute([$userId]);
    $kpi['total'] = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM complaints WHERE assigned_worker_id = ? AND status IN ('Submitted', 'Under Review', 'Assigned', 'Reopened')");
    $stmt->execute([$userId]);
    $kpi['pending'] = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM complaints WHERE assigned_worker_id = ? AND status = 'In Progress'");
    $stmt->execute([$userId]);
    $kpi['in_progress'] = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM complaints WHERE assigned_worker_id = ? AND status IN ('Resolved', 'Closed')");
    $stmt->execute([$userId]);
    $kpi['resolved'] = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM complaints WHERE assigned_worker_id = ? AND status NOT IN ('Resolved', 'Closed') AND sla_deadline < NOW()");
    $stmt->execute([$userId]);
    $kpi['overdue'] = (int)$stmt->fetchColumn();

    // Active priority task queue
    $stmt = $pdo->prepare("
        SELECT c.*, cat.category_name, cat.icon_class, u.name AS citizen_name, u.phone AS citizen_phone
        FROM complaints c
        JOIN complaint_categories cat ON c.category_id = cat.category_id
        JOIN users u ON c.citizen_id = u.user_id
        WHERE c.assigned_worker_id = ? AND c.status NOT IN ('Resolved', 'Closed')
        ORDER BY
            CASE c.priority
                WHEN 'Urgent' THEN 1
                WHEN 'High' THEN 2
                WHEN 'Medium' THEN 3
                ELSE 4
            END,
            c.sla_deadline ASC
        LIMIT 8
    ");
    $stmt->execute([$userId]);
    $activeQueue = $stmt->fetchAll();

} catch (Exception $e) {
    $error = $e->getMessage();
}

$pageTitle = 'Worker Desk — CivicTrack';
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
                    <h5 class="fw-bold text-dark mb-0">Field Worker Desk</h5>
                    <small class="text-muted">
                        <?= e($userName) ?>
                        &bull; Area: <strong class="text-primary"><?= e($workerProfile['assigned_area'] ?? 'Unassigned') ?></strong>
                        &bull; Category: <strong class="text-dark"><?= e($workerProfile['category_name'] ?? 'Unassigned') ?></strong>
                        <?php if (!empty($workerProfile['officer_name'])): ?>
                            &bull; Reports to: <strong class="text-success"><?= e($workerProfile['officer_name']) ?></strong>
                        <?php endif; ?>
                    </small>
                </div>
            </div>

            <div class="d-flex align-items-center gap-2">
                <a href="assigned-complaints.php" class="btn btn-sm btn-teal-civic">
                    <i class="bi bi-tools me-1"></i> View All Assigned Tasks
                </a>
            </div>
        </header>

        <main class="dashboard-content">
            <?php renderFlash(); ?>

            <?php if ($kpi['overdue'] > 0): ?>
                <div class="alert alert-danger shadow-sm border-danger d-flex align-items-center justify-content-between mb-4">
                    <div class="d-flex align-items-center gap-3">
                        <i class="bi bi-alarm-fill fs-2 text-danger"></i>
                        <div>
                            <h6 class="fw-bold mb-1">Attention: <?= $kpi['overdue'] ?> Assigned Task(s) Have Breached SLA!</h6>
                            <p class="mb-0 small">Please prioritize these overdue tasks and submit your completion report to your supervising officer.</p>
                        </div>
                    </div>
                    <a href="assigned-complaints.php?overdue=1" class="btn btn-sm btn-danger fw-bold px-3">
                        Inspect Overdue
                    </a>
                </div>
            <?php endif; ?>

            <!-- KPI Metric Cards -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-lg">
                    <a href="assigned-complaints.php" class="kpi-card kpi-card-clickable" title="View All Assigned Tasks">
                        <div>
                            <div class="kpi-title">Assigned Total <i class="bi bi-arrow-right-short"></i></div>
                            <div class="kpi-value"><?= $kpi['total'] ?></div>
                        </div>
                        <div class="kpi-icon-circle kpi-blue">
                            <i class="bi bi-folder-fill"></i>
                        </div>
                    </a>
                </div>

                <div class="col-6 col-lg">
                    <a href="assigned-complaints.php?status=Pending" class="kpi-card kpi-card-clickable" title="View Pending / Assigned Tasks">
                        <div>
                            <div class="kpi-title">Pending Tasks <i class="bi bi-arrow-right-short"></i></div>
                            <div class="kpi-value text-amber"><?= $kpi['pending'] ?></div>
                        </div>
                        <div class="kpi-icon-circle kpi-amber">
                            <i class="bi bi-hourglass-split"></i>
                        </div>
                    </a>
                </div>

                <div class="col-6 col-lg">
                    <a href="assigned-complaints.php?status=In+Progress" class="kpi-card kpi-card-clickable" title="View In Progress Tasks">
                        <div>
                            <div class="kpi-title">In Progress <i class="bi bi-arrow-right-short"></i></div>
                            <div class="kpi-value text-primary"><?= $kpi['in_progress'] ?></div>
                        </div>
                        <div class="kpi-icon-circle kpi-purple">
                            <i class="bi bi-gear-wide-connected"></i>
                        </div>
                    </a>
                </div>

                <div class="col-6 col-lg">
                    <a href="assigned-complaints.php?status=Resolved" class="kpi-card kpi-card-clickable" title="View Completed Tasks">
                        <div>
                            <div class="kpi-title">Resolved <i class="bi bi-arrow-right-short"></i></div>
                            <div class="kpi-value text-success"><?= $kpi['resolved'] ?></div>
                        </div>
                        <div class="kpi-icon-circle kpi-green">
                            <i class="bi bi-check-circle-fill"></i>
                        </div>
                    </a>
                </div>

                <div class="col-6 col-lg">
                    <a href="assigned-complaints.php?overdue=1" class="kpi-card kpi-card-clickable" title="View SLA Overdue Tasks">
                        <div>
                            <div class="kpi-title">SLA Overdue <i class="bi bi-arrow-right-short"></i></div>
                            <div class="kpi-value text-danger"><?= $kpi['overdue'] ?></div>
                        </div>
                        <div class="kpi-icon-circle kpi-red">
                            <i class="bi bi-alarm-fill"></i>
                        </div>
                    </a>
                </div>
            </div>

            <!-- Active Task Queue -->
            <div class="card-civic">
                <div class="card-civic-header">
                    <div>
                        <h6 class="card-civic-title">Active Field Task Queue</h6>
                        <small class="text-muted">Complaints assigned to your area &amp; category sorted by urgency and SLA deadline</small>
                    </div>
                    <a href="assigned-complaints.php" class="btn btn-sm btn-outline-primary">
                        View All Tasks (<?= $kpi['total'] ?>) &rarr;
                    </a>
                </div>

                <div class="card-civic-body p-0">
                    <?php if (!empty($activeQueue)): ?>
                        <div class="table-responsive">
                            <table class="table table-civic mb-0">
                                <thead>
                                    <tr>
                                        <th>Ticket ID</th>
                                        <th>Complaint &amp; Citizen</th>
                                        <th>Category</th>
                                        <th>Area &amp; Address</th>
                                        <th>Priority</th>
                                        <th>Status</th>
                                        <th>SLA Deadline</th>
                                        <th class="text-end">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($activeQueue as $ticket): ?>
                                        <tr>
                                            <td>
                                                <a href="complaint-details.php?id=<?= $ticket['complaint_id'] ?>" class="fw-bold font-monospace text-primary text-decoration-none">
                                                    <?= e($ticket['reference_number']) ?>
                                                </a>
                                                <div class="text-muted" style="font-size:0.75rem;"><?= timeAgo($ticket['created_at']) ?></div>
                                            </td>
                                            <td>
                                                <div class="fw-bold text-dark text-truncate" style="max-width:220px;" title="<?= e($ticket['title']) ?>">
                                                    <?= e($ticket['title']) ?>
                                                </div>
                                                <small class="text-muted">By <?= e($ticket['citizen_name']) ?> (<?= e($ticket['citizen_phone']) ?>)</small>
                                            </td>
                                            <td>
                                                <span class="small text-secondary">
                                                    <i class="bi <?= e($ticket['icon_class'] ?: 'bi-tag') ?> me-1 text-primary"></i>
                                                    <?= e($ticket['category_name']) ?>
                                                </span>
                                            </td>
                                            <td>
                                                <small class="text-dark fw-semibold d-block"><?= e($ticket['ward'] ?: 'General Area') ?></small>
                                                <small class="text-muted text-truncate d-block" style="max-width:180px;" title="<?= e($ticket['address']) ?>">
                                                    <?= e($ticket['address']) ?>
                                                </small>
                                            </td>
                                            <td><?= getPriorityBadge($ticket['priority']) ?></td>
                                            <td><?= getStatusBadge($ticket['status']) ?></td>
                                            <td>
                                                <?php if (isComplaintOverdue($ticket)): ?>
                                                    <span class="text-danger fw-bold small">
                                                        <i class="bi bi-exclamation-circle-fill me-1"></i> Overdue
                                                    </span>
                                                    <div class="text-muted" style="font-size:0.72rem;"><?= formatDateTime($ticket['sla_deadline']) ?></div>
                                                <?php else: ?>
                                                    <span class="text-dark small fw-semibold"><?= formatDateTime($ticket['sla_deadline']) ?></span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-end">
                                                <a href="complaint-details.php?id=<?= $ticket['complaint_id'] ?>" class="btn btn-sm btn-primary-civic">
                                                    Update &amp; Report <i class="bi bi-arrow-right ms-1"></i>
                                                </a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <div class="text-center py-5">
                            <i class="bi bi-check-circle-fill text-success fs-1 d-block mb-2"></i>
                            <h6 class="fw-bold text-dark">No Active Tasks Pending</h6>
                            <p class="text-muted small mb-0">All complaints assigned to you are currently resolved or closed.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </main>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
