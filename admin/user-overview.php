<?php
/**
 * CivicTrack — Admin: Account Operational Overview (Citizen / Officer / Worker)
 * Displays complaint metrics, workload, and activity ONLY (no personal contact/address data).
 */

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole('admin');

$baseUrl = getBaseUrl();
$targetId = (int)($_GET['id'] ?? 0);

if ($targetId <= 0) {
    setFlash('error', 'Invalid account selected.');
    header('Location: users.php');
    exit;
}

$account = null;
$kpi = [
    'total' => 0,
    'pending' => 0,
    'in_progress' => 0,
    'resolved' => 0,
    'overdue' => 0
];
$complaints = [];
$supervisedWorkers = [];
$workerReports = [];
$avgRating = null;
$reportsCount = 0;

try {
    $pdo = getDbConnection();

    // Fetch strictly non-personal operational account details
    $stmt = $pdo->prepare("
        SELECT u.user_id, u.name, u.role, u.status, u.dept_id,
               u.assigned_area, u.assigned_category_id, u.assigned_officer_id, u.created_at,
               d.dept_name, cat.category_name, sup.name AS supervising_officer_name
        FROM users u
        LEFT JOIN departments d ON u.dept_id = d.dept_id
        LEFT JOIN complaint_categories cat ON u.assigned_category_id = cat.category_id
        LEFT JOIN users sup ON u.assigned_officer_id = sup.user_id
        WHERE u.user_id = ?
    ");
    $stmt->execute([$targetId]);
    $account = $stmt->fetch();

    if (!$account) {
        setFlash('error', 'Account not found.');
        header('Location: users.php');
        exit;
    }

    $role = $account['role'];

    if ($role === 'citizen') {
        $whereSql = "c.citizen_id = ?";
        $whereParam = [$targetId];

        $rStmt = $pdo->prepare("SELECT ROUND(AVG(rating), 1) FROM feedback WHERE citizen_id = ?");
        $rStmt->execute([$targetId]);
        $avgRating = $rStmt->fetchColumn();
    } elseif ($role === 'worker') {
        $whereSql = "c.assigned_worker_id = ?";
        $whereParam = [$targetId];

        $wrStmt = $pdo->prepare("
            SELECT wr.*, c.reference_number, c.title AS complaint_title
            FROM worker_reports wr
            JOIN complaints c ON wr.complaint_id = c.complaint_id
            WHERE wr.worker_id = ?
            ORDER BY wr.created_at DESC
            LIMIT 15
        ");
        $wrStmt->execute([$targetId]);
        $workerReports = $wrStmt->fetchAll();
        $reportsCount = count($workerReports);
    } elseif ($role === 'officer') {
        $whereSql = "(c.assigned_officer_id = ? OR c.dept_id = ?)";
        $whereParam = [$targetId, (int)($account['dept_id'] ?? 0)];

        $swStmt = $pdo->prepare("
            SELECT u.user_id, u.name, u.assigned_area, u.status, cat.category_name,
                   (SELECT COUNT(*) FROM complaints c WHERE c.assigned_worker_id = u.user_id) AS total_tasks,
                   (SELECT COUNT(*) FROM complaints c WHERE c.assigned_worker_id = u.user_id AND c.status IN ('Resolved', 'Closed')) AS resolved_tasks
            FROM users u
            LEFT JOIN complaint_categories cat ON u.assigned_category_id = cat.category_id
            WHERE u.role = 'worker' AND (u.assigned_officer_id = ? OR u.dept_id = ?)
            ORDER BY u.name ASC
        ");
        $swStmt->execute([$targetId, (int)($account['dept_id'] ?? 0)]);
        $supervisedWorkers = $swStmt->fetchAll();
    } else {
        // Admin operational activity
        $whereSql = "c.complaint_id IN (SELECT DISTINCT complaint_id FROM complaint_logs WHERE user_id = ?)";
        $whereParam = [$targetId];
    }

    // KPI aggregation
    $kpiStmt = $pdo->prepare("
        SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN c.status IN ('Submitted', 'Under Review', 'Assigned', 'Reopened') THEN 1 ELSE 0 END) AS pending,
            SUM(CASE WHEN c.status = 'In Progress' THEN 1 ELSE 0 END) AS in_progress,
            SUM(CASE WHEN c.status IN ('Resolved', 'Closed') THEN 1 ELSE 0 END) AS resolved,
            SUM(CASE WHEN c.status NOT IN ('Resolved', 'Closed') AND c.sla_deadline < NOW() THEN 1 ELSE 0 END) AS overdue
        FROM complaints c
        WHERE {$whereSql}
    ");
    $kpiStmt->execute($whereParam);
    $row = $kpiStmt->fetch();
    if ($row) {
        $kpi['total'] = (int)$row['total'];
        $kpi['pending'] = (int)$row['pending'];
        $kpi['in_progress'] = (int)$row['in_progress'];
        $kpi['resolved'] = (int)$row['resolved'];
        $kpi['overdue'] = (int)$row['overdue'];
    }

    // Recent complaints list (operational fields only)
    $listStmt = $pdo->prepare("
        SELECT c.complaint_id, c.reference_number, c.title, c.status, c.priority,
               c.ward, c.sla_deadline, c.created_at, c.resolved_at,
               cat.category_name, d.dept_name, w.name AS worker_name
        FROM complaints c
        JOIN complaint_categories cat ON c.category_id = cat.category_id
        JOIN departments d ON c.dept_id = d.dept_id
        LEFT JOIN users w ON c.assigned_worker_id = w.user_id
        WHERE {$whereSql}
        ORDER BY c.created_at DESC
        LIMIT 25
    ");
    $listStmt->execute($whereParam);
    $complaints = $listStmt->fetchAll();

} catch (Exception $e) {
    $error = $e->getMessage();
}

$resolutionRate = $kpi['total'] > 0 ? round(($kpi['resolved'] / $kpi['total']) * 100) : 0;
$pageTitle = e($account['name']) . ' — Operational Overview';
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
                    <h5 class="fw-bold text-dark mb-0"><?= e($account['name']) ?></h5>
                    <small class="text-muted">
                        Operational Activity &amp; Complaint Summary &bull;
                        <span class="text-uppercase fw-semibold"><?= e($account['role']) ?></span>
                    </small>
                </div>
            </div>

            <a href="users.php" class="btn btn-sm btn-outline-secondary">
                <i class="bi bi-arrow-left me-1"></i> Back to Users &amp; Workers
            </a>
        </header>

        <main class="dashboard-content">
            <?php renderFlash(); ?>

            <!-- Operational Role Banner (No Personal Data) -->
            <div class="card border-0 shadow-sm rounded-4 mb-4 bg-white">
                <div class="card-body p-4 d-flex flex-wrap justify-content-between align-items-center gap-3">
                    <div>
                        <div class="d-flex align-items-center gap-2 mb-2">
                            <?php if ($account['role'] === 'admin'): ?>
                                <span class="badge text-white px-2 py-1" style="background:#7c3aed;">Admin</span>
                            <?php elseif ($account['role'] === 'officer'): ?>
                                <span class="badge text-white px-2 py-1" style="background:#0d9488;">Officer</span>
                            <?php elseif ($account['role'] === 'worker'): ?>
                                <span class="badge text-white px-2 py-1" style="background:#d97706;">Field Worker</span>
                            <?php else: ?>
                                <span class="badge bg-primary text-white px-2 py-1">Citizen</span>
                            <?php endif; ?>

                            <?php if ($account['status'] === 'active'): ?>
                                <span class="badge bg-success-subtle text-success border border-success-subtle">Active</span>
                            <?php else: ?>
                                <span class="badge bg-secondary-subtle text-secondary border"><?= ucfirst(e($account['status'])) ?></span>
                            <?php endif; ?>

                            <span class="text-muted small">&bull; Active since <?= date('d M Y', strtotime($account['created_at'])) ?></span>
                        </div>

                        <div class="small text-muted d-flex flex-wrap gap-3">
                            <?php if (!empty($account['dept_name'])): ?>
                                <span><i class="bi bi-building me-1 text-primary"></i>Department: <strong class="text-dark"><?= e($account['dept_name']) ?></strong></span>
                            <?php endif; ?>
                            <?php if (!empty($account['category_name'])): ?>
                                <span><i class="bi bi-tag me-1 text-primary"></i>Category: <strong class="text-dark"><?= e($account['category_name']) ?></strong></span>
                            <?php endif; ?>
                            <?php if (!empty($account['assigned_area'])): ?>
                                <span><i class="bi bi-geo-alt-fill me-1 text-danger"></i>Assigned Area: <strong class="text-dark"><?= e($account['assigned_area']) ?></strong></span>
                            <?php endif; ?>
                            <?php if (!empty($account['supervising_officer_name'])): ?>
                                <span><i class="bi bi-person-badge me-1 text-success"></i>Supervising Officer: <strong class="text-dark"><?= e($account['supervising_officer_name']) ?></strong></span>
                            <?php endif; ?>
                            <?php if ($account['role'] === 'citizen' && $avgRating !== null): ?>
                                <span><i class="bi bi-star-fill me-1 text-warning"></i>Avg Rating Given: <strong class="text-dark"><?= e($avgRating) ?> / 5</strong></span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="text-md-end">
                        <small class="text-muted d-block">Resolution Rate</small>
                        <span class="fs-4 fw-bold text-success"><?= $resolutionRate ?>%</span>
                    </div>
                </div>
            </div>

            <!-- KPI Cards -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-lg">
                    <div class="kpi-card">
                        <div>
                            <div class="kpi-title">Total Complaints</div>
                            <div class="kpi-value"><?= $kpi['total'] ?></div>
                        </div>
                        <div class="kpi-icon-circle kpi-blue"><i class="bi bi-folder-fill"></i></div>
                    </div>
                </div>

                <div class="col-6 col-lg">
                    <div class="kpi-card">
                        <div>
                            <div class="kpi-title">Pending / Open</div>
                            <div class="kpi-value text-amber"><?= $kpi['pending'] ?></div>
                        </div>
                        <div class="kpi-icon-circle kpi-amber"><i class="bi bi-hourglass-split"></i></div>
                    </div>
                </div>

                <div class="col-6 col-lg">
                    <div class="kpi-card">
                        <div>
                            <div class="kpi-title">In Progress</div>
                            <div class="kpi-value text-primary"><?= $kpi['in_progress'] ?></div>
                        </div>
                        <div class="kpi-icon-circle kpi-purple"><i class="bi bi-gear-wide-connected"></i></div>
                    </div>
                </div>

                <div class="col-6 col-lg">
                    <div class="kpi-card">
                        <div>
                            <div class="kpi-title">Resolved / Closed</div>
                            <div class="kpi-value text-success"><?= $kpi['resolved'] ?></div>
                        </div>
                        <div class="kpi-icon-circle kpi-green"><i class="bi bi-check-circle-fill"></i></div>
                    </div>
                </div>

                <div class="col-6 col-lg">
                    <div class="kpi-card">
                        <div>
                            <div class="kpi-title">SLA Overdue</div>
                            <div class="kpi-value text-danger"><?= $kpi['overdue'] ?></div>
                        </div>
                        <div class="kpi-icon-circle kpi-red"><i class="bi bi-alarm-fill"></i></div>
                    </div>
                </div>
            </div>

            <!-- Officer: Supervised Field Workers -->
            <?php if ($account['role'] === 'officer' && !empty($supervisedWorkers)): ?>
                <div class="card-civic mb-4">
                    <div class="card-civic-header">
                        <div>
                            <h6 class="card-civic-title">Supervised Field Workers (<?= count($supervisedWorkers) ?>)</h6>
                            <small class="text-muted">Click any worker to view their task summary</small>
                        </div>
                    </div>
                    <div class="card-civic-body p-0">
                        <div class="table-responsive">
                            <table class="table table-civic mb-0">
                                <thead>
                                    <tr>
                                        <th>Worker</th>
                                        <th>Area</th>
                                        <th>Category</th>
                                        <th>Tasks Completed</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($supervisedWorkers as $sw): ?>
                                        <tr>
                                            <td>
                                                <a href="user-overview.php?id=<?= (int)$sw['user_id'] ?>" class="fw-bold text-primary text-decoration-none">
                                                    <?= e($sw['name']) ?>
                                                </a>
                                            </td>
                                            <td><small><?= e($sw['assigned_area'] ?: '—') ?></small></td>
                                            <td><small><?= e($sw['category_name'] ?: '—') ?></small></td>
                                            <td><small class="fw-semibold"><?= (int)$sw['resolved_tasks'] ?> / <?= (int)$sw['total_tasks'] ?></small></td>
                                            <td><span class="badge bg-success-subtle text-success"><?= ucfirst(e($sw['status'])) ?></span></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Worker: Submitted Work Reports -->
            <?php if ($account['role'] === 'worker' && !empty($workerReports)): ?>
                <div class="card-civic mb-4">
                    <div class="card-civic-header">
                        <div>
                            <h6 class="card-civic-title">Submitted Work Reports (<?= $reportsCount ?>)</h6>
                            <small class="text-muted">Field updates and completion photos reported to supervising officer</small>
                        </div>
                    </div>
                    <div class="card-civic-body">
                        <div class="row g-3">
                            <?php foreach ($workerReports as $rep): ?>
                                <div class="col-md-6">
                                    <div class="border rounded-3 p-3 bg-light h-100">
                                        <div class="d-flex justify-content-between align-items-center mb-1">
                                            <a href="complaint-details.php?id=<?= (int)$rep['complaint_id'] ?>" class="fw-bold font-monospace small text-primary text-decoration-none">
                                                <?= e($rep['reference_number']) ?>
                                            </a>
                                            <?= getStatusBadge($rep['status_reported']) ?>
                                        </div>
                                        <div class="small fw-semibold text-dark mb-1"><?= e($rep['complaint_title']) ?></div>
                                        <p class="small text-muted mb-2"><?= nl2br(e($rep['work_summary'])) ?></p>
                                        <?php if (!empty($rep['completion_photo'])): ?>
                                            <a href="<?= $baseUrl . e($rep['completion_photo']) ?>" target="_blank">
                                                <img src="<?= $baseUrl . e($rep['completion_photo']) ?>" alt="Completion Photo" class="img-thumbnail rounded-3 mb-1" style="max-height:110px;">
                                            </a>
                                        <?php endif; ?>
                                        <div class="text-muted" style="font-size:0.75rem;"><?= formatDateTime($rep['created_at']) ?></div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Related Complaints Table -->
            <div class="card-civic">
                <div class="card-civic-header">
                    <div>
                        <h6 class="card-civic-title">Related Complaints (<?= count($complaints) ?>)</h6>
                        <small class="text-muted">Operational complaint history associated with this account</small>
                    </div>
                </div>
                <div class="card-civic-body p-0">
                    <?php if (!empty($complaints)): ?>
                        <div class="table-responsive">
                            <table class="table table-civic mb-0">
                                <thead>
                                    <tr>
                                        <th>Ticket ID</th>
                                        <th>Summary</th>
                                        <th>Category &amp; Dept</th>
                                        <th>Area / Ward</th>
                                        <th>Priority</th>
                                        <th>Status</th>
                                        <th class="text-end">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($complaints as $c): ?>
                                        <tr>
                                            <td>
                                                <a href="complaint-details.php?id=<?= (int)$c['complaint_id'] ?>" class="fw-bold font-monospace text-primary text-decoration-none">
                                                    <?= e($c['reference_number']) ?>
                                                </a>
                                                <div class="text-muted" style="font-size:0.75rem;"><?= date('d M Y', strtotime($c['created_at'])) ?></div>
                                            </td>
                                            <td>
                                                <div class="fw-semibold text-dark text-truncate" style="max-width:220px;" title="<?= e($c['title']) ?>">
                                                    <?= e($c['title']) ?>
                                                </div>
                                                <?php if (!empty($c['worker_name'])): ?>
                                                    <small class="text-muted">Worker: <?= e($c['worker_name']) ?></small>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <div class="small text-dark"><?= e($c['category_name']) ?></div>
                                                <small class="text-muted"><?= e($c['dept_name']) ?></small>
                                            </td>
                                            <td><small class="text-muted"><?= e($c['ward'] ?: '—') ?></small></td>
                                            <td><?= getPriorityBadge($c['priority']) ?></td>
                                            <td><?= getStatusBadge($c['status']) ?></td>
                                            <td class="text-end">
                                                <a href="complaint-details.php?id=<?= (int)$c['complaint_id'] ?>" class="btn btn-sm btn-outline-primary">
                                                    View
                                                </a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <div class="text-center py-5">
                            <i class="bi bi-inbox fs-1 text-muted d-block mb-2"></i>
                            <h6 class="fw-bold text-dark">No Complaints Recorded</h6>
                            <p class="text-muted small mb-0">There are currently no complaints linked to this account.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </main>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
