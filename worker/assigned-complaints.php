<?php
/**
 * CivicTrack — Worker Assigned Complaints Queue
 */

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole('worker');

$userId = getUserId();
$userName = getUserName();
$baseUrl = getBaseUrl();

// Filter parameters
$statusFilter = trim($_GET['status'] ?? '');
$priorityFilter = trim($_GET['priority'] ?? '');
$overdueOnly = !empty($_GET['overdue']);
$searchTerm = trim($_GET['search'] ?? '');

$complaints = [];
$statusHeading = 'My Assigned Tasks';
$isFiltered = false;

try {
    $pdo = getDbConnection();

    $sql = "
        SELECT c.*, cat.category_name, cat.icon_class,
               u.name AS citizen_name, u.phone AS citizen_phone
        FROM complaints c
        JOIN complaint_categories cat ON c.category_id = cat.category_id
        JOIN users u ON c.citizen_id = u.user_id
        WHERE c.assigned_worker_id = :worker_id
    ";
    $params = [':worker_id' => $userId];

    if (!empty($statusFilter)) {
        $normStatus = strtolower(str_replace(['_', '-'], ' ', $statusFilter));
        if ($normStatus === 'pending' || $normStatus === 'awaiting action') {
            $sql .= " AND c.status IN ('Submitted', 'Under Review', 'Assigned', 'Reopened')";
            $statusHeading = 'Pending / Assigned Tasks';
            $isFiltered = true;
        } elseif ($normStatus === 'in progress') {
            $sql .= " AND c.status = 'In Progress'";
            $statusHeading = 'In Progress Tasks';
            $isFiltered = true;
        } elseif ($normStatus === 'resolved' || $normStatus === 'completed') {
            $sql .= " AND c.status IN ('Resolved', 'Closed')";
            $statusHeading = 'Resolved / Completed Tasks';
            $isFiltered = true;
        } else {
            $sql .= " AND c.status = :status";
            $params[':status'] = $statusFilter;
            $statusHeading = $statusFilter . ' Tasks';
            $isFiltered = true;
        }
    }

    if (!empty($priorityFilter)) {
        $sql .= " AND c.priority = :priority";
        $params[':priority'] = $priorityFilter;
        $isFiltered = true;
    }

    if ($overdueOnly) {
        $sql .= " AND c.status NOT IN ('Resolved', 'Closed') AND c.sla_deadline < NOW()";
        $statusHeading = 'SLA Overdue Tasks';
        $isFiltered = true;
    }

    if (!empty($searchTerm)) {
        $sql .= " AND (c.reference_number LIKE :search OR c.title LIKE :search OR u.name LIKE :search OR c.address LIKE :search OR c.ward LIKE :search)";
        $params[':search'] = '%' . $searchTerm . '%';
        $isFiltered = true;
    }

    $sql .= " ORDER BY c.created_at DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $complaints = $stmt->fetchAll();

} catch (Exception $e) {
    $error = $e->getMessage();
}

$pageTitle = e($statusHeading) . ' — CivicTrack';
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
                    <h5 class="fw-bold text-dark mb-0"><?= e($statusHeading) ?></h5>
                    <small class="text-muted">Showing <?= count($complaints) ?> assigned complaint(s)</small>
                </div>
            </div>

            <a href="dashboard.php" class="btn btn-sm btn-outline-secondary">
                <i class="bi bi-arrow-left me-1"></i> Dashboard
            </a>
        </header>

        <main class="dashboard-content">
            <?php renderFlash(); ?>

            <!-- Filter Bar -->
            <div class="card border-0 shadow-sm rounded-4 mb-4 bg-white">
                <div class="card-body p-3">
                    <form method="GET" action="assigned-complaints.php" class="row g-2 align-items-center">
                        <div class="col-md-4">
                            <div class="input-group input-group-sm">
                                <span class="input-group-text bg-light border-end-0"><i class="bi bi-search"></i></span>
                                <input type="text" name="search" class="form-control border-start-0"
                                       placeholder="Search ticket #, title, address..." value="<?= e($searchTerm) ?>">
                            </div>
                        </div>

                        <div class="col-md-3">
                            <select name="status" class="form-select form-select-sm">
                                <option value="">-- All Statuses --</option>
                                <option value="Pending" <?= (strtolower($statusFilter) === 'pending') ? 'selected' : '' ?>>Pending / Assigned</option>
                                <option value="In Progress" <?= ($statusFilter === 'In Progress') ? 'selected' : '' ?>>In Progress</option>
                                <option value="Resolved" <?= ($statusFilter === 'Resolved') ? 'selected' : '' ?>>Resolved / Closed</option>
                            </select>
                        </div>

                        <div class="col-md-3">
                            <select name="priority" class="form-select form-select-sm">
                                <option value="">-- All Priorities --</option>
                                <option value="Urgent" <?= ($priorityFilter === 'Urgent') ? 'selected' : '' ?>>Urgent</option>
                                <option value="High" <?= ($priorityFilter === 'High') ? 'selected' : '' ?>>High</option>
                                <option value="Medium" <?= ($priorityFilter === 'Medium') ? 'selected' : '' ?>>Medium</option>
                                <option value="Low" <?= ($priorityFilter === 'Low') ? 'selected' : '' ?>>Low</option>
                            </select>
                        </div>

                        <div class="col-md-2 d-flex gap-2">
                            <button type="submit" class="btn btn-sm btn-primary-civic w-100">Filter</button>
                            <?php if ($isFiltered): ?>
                                <a href="assigned-complaints.php" class="btn btn-sm btn-outline-secondary" title="Clear"><i class="bi bi-x"></i></a>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Tasks Table -->
            <div class="card-civic">
                <div class="card-civic-body p-0">
                    <?php if (!empty($complaints)): ?>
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
                                    <?php foreach ($complaints as $c): ?>
                                        <tr>
                                            <td>
                                                <a href="complaint-details.php?id=<?= $c['complaint_id'] ?>" class="fw-bold font-monospace text-primary text-decoration-none">
                                                    <?= e($c['reference_number']) ?>
                                                </a>
                                                <div class="text-muted" style="font-size:0.75rem;"><?= date('d M Y', strtotime($c['created_at'])) ?></div>
                                            </td>
                                            <td>
                                                <div class="fw-bold text-dark text-truncate" style="max-width:220px;" title="<?= e($c['title']) ?>">
                                                    <?= e($c['title']) ?>
                                                </div>
                                                <small class="text-muted"><?= e($c['citizen_name']) ?> &bull; <?= e($c['citizen_phone']) ?></small>
                                            </td>
                                            <td>
                                                <span class="small text-secondary">
                                                    <i class="bi <?= e($c['icon_class'] ?: 'bi-tag') ?> me-1 text-primary"></i>
                                                    <?= e($c['category_name']) ?>
                                                </span>
                                            </td>
                                            <td>
                                                <small class="text-dark fw-semibold d-block"><?= e($c['ward'] ?: 'General') ?></small>
                                                <small class="text-muted text-truncate d-block" style="max-width:180px;" title="<?= e($c['address']) ?>">
                                                    <?= e($c['address']) ?>
                                                </small>
                                            </td>
                                            <td><?= getPriorityBadge($c['priority']) ?></td>
                                            <td><?= getStatusBadge($c['status']) ?></td>
                                            <td>
                                                <?php if (isComplaintOverdue($c)): ?>
                                                    <span class="text-danger fw-bold small"><i class="bi bi-alarm-fill me-1"></i>Overdue</span>
                                                <?php else: ?>
                                                    <small class="text-dark"><?= formatDateTime($c['sla_deadline']) ?></small>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-end">
                                                <a href="complaint-details.php?id=<?= $c['complaint_id'] ?>" class="btn btn-sm btn-primary-civic">
                                                    Open <i class="bi bi-arrow-right ms-1"></i>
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
                            <h6 class="fw-bold text-dark">No Tasks Found</h6>
                            <p class="text-muted small mb-0">No complaints match your current filter criteria.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </main>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
