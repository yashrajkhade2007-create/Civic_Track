<?php
/**
 * CivicTrack — Worker Complaint Details, Status Update & Work Report to Officer
 */

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole('worker');

$userId = getUserId();
$userName = getUserName();
$baseUrl = getBaseUrl();

$complaintId = (int)($_GET['id'] ?? 0);
$complaint = null;
$workerProfile = null;
$logs = [];
$workerReports = [];
$errors = [];

try {
    $pdo = getDbConnection();

    // Fetch worker's supervising officer info
    $wStmt = $pdo->prepare("
        SELECT u.*, o.name AS supervising_officer_name, o.phone AS supervising_officer_phone
        FROM users u
        LEFT JOIN users o ON u.assigned_officer_id = o.user_id
        WHERE u.user_id = ?
    ");
    $wStmt->execute([$userId]);
    $workerProfile = $wStmt->fetch();

    // Fetch complaint
    $stmt = $pdo->prepare("
        SELECT c.*, cat.category_name, cat.icon_class, d.dept_name,
               u.name AS citizen_name, u.phone AS citizen_phone,
               o.name AS officer_name
        FROM complaints c
        JOIN complaint_categories cat ON c.category_id = cat.category_id
        JOIN departments d ON c.dept_id = d.dept_id
        JOIN users u ON c.citizen_id = u.user_id
        LEFT JOIN users o ON c.assigned_officer_id = o.user_id
        WHERE c.complaint_id = ?
    ");
    $stmt->execute([$complaintId]);
    $complaint = $stmt->fetch();

    if (!$complaint) {
        setFlash('error', 'Grievance ticket not found.');
        header('Location: assigned-complaints.php');
        exit;
    }

    // Strict IDOR Protection: Worker can only access complaints assigned to them
    if ((int)$complaint['assigned_worker_id'] !== (int)$userId) {
        http_response_code(403);
        die("
        <div style='font-family:sans-serif; max-width:550px; margin:50px auto; padding:25px; border:1px solid #f87171; border-radius:12px; background:#fff5f5; text-align:center;'>
            <h3 style='color:#dc2626;'>403 Access Denied</h3>
            <p>This complaint is not assigned to your account.</p>
            <a href='assigned-complaints.php' style='color:#1d4ed8;'>&larr; Return to Assigned Tasks</a>
        </div>
        ");
    }

    // Process Worker Status Update & Report to Officer
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'worker_report') {
        if (!verifyCsrfToken()) {
            $errors[] = 'Security token invalid or expired. Please try again.';
        } else {
            $newStatus = trim($_POST['new_status'] ?? '');
            $remarks = trim($_POST['remarks'] ?? '');

            // Workers can update status to In Progress or Resolved
            $allowedStatuses = ['In Progress', 'Resolved'];
            if (!in_array($newStatus, $allowedStatuses, true)) {
                $errors[] = 'Invalid status selected. Choose In Progress or Resolved.';
            }

            if (empty($remarks)) {
                $errors[] = 'Please enter your work remarks / report summary for your supervising officer.';
            }

            // Handle completion/progress photo upload
            $completionPhoto = null;
            if (isset($_FILES['completion_photo']) && $_FILES['completion_photo']['error'] !== UPLOAD_ERR_NO_FILE) {
                try {
                    $completionPhoto = handleFileUpload($_FILES['completion_photo'], 'resolutions');
                } catch (Exception $e) {
                    $errors[] = 'Completion photo upload error: ' . $e->getMessage();
                }
            }

            if (empty($errors)) {
                $prevStatus = $complaint['status'];
                $supervisingOfficerId = !empty($workerProfile['assigned_officer_id'])
                    ? (int)$workerProfile['assigned_officer_id']
                    : (!empty($complaint['assigned_officer_id']) ? (int)$complaint['assigned_officer_id'] : null);

                // 1. Update complaint status (and resolved_at if Resolved)
                $updateStmt = $pdo->prepare("
                    UPDATE complaints
                    SET status = ?,
                        assigned_officer_id = COALESCE(assigned_officer_id, ?),
                        resolved_at = " . (($newStatus === 'Resolved') ? "NOW()" : "resolved_at") . "
                    WHERE complaint_id = ? AND assigned_worker_id = ?
                ");
                $updateStmt->execute([$newStatus, $supervisingOfficerId, $complaintId, $userId]);

                // 2. Save structured work report to worker_reports (Workers reporting to Officers)
                $repStmt = $pdo->prepare("
                    INSERT INTO worker_reports (complaint_id, worker_id, officer_id, status_reported, work_summary, completion_photo)
                    VALUES (?, ?, ?, ?, ?, ?)
                ");
                $repStmt->execute([$complaintId, $userId, $supervisingOfficerId, $newStatus, $remarks, $completionPhoto]);

                // 3. Log in complaint_logs audit trail
                $actionLabel = ($newStatus === 'Resolved') ? 'Worker Completion Report' : 'Worker Progress Update';
                logComplaintActivity(
                    $pdo,
                    $complaintId,
                    $userId,
                    $actionLabel,
                    $prevStatus,
                    $newStatus,
                    $remarks,
                    $completionPhoto
                );

                // 4. Notify Supervising Officer (or all active department officers if none directly linked)
                if ($supervisingOfficerId) {
                    createNotification(
                        $pdo,
                        $supervisingOfficerId,
                        $complaintId,
                        "Worker Report ({$newStatus}): #{$complaint['reference_number']}",
                        "Worker {$userName} updated #{$complaint['reference_number']} to '{$newStatus}'. Report: {$remarks}"
                    );
                } else {
                    $offStmt = $pdo->prepare("SELECT user_id FROM users WHERE dept_id = ? AND role = 'officer' AND status = 'active'");
                    $offStmt->execute([(int)$complaint['dept_id']]);
                    foreach ($offStmt->fetchAll() as $off) {
                        createNotification(
                            $pdo,
                            (int)$off['user_id'],
                            $complaintId,
                            "Worker Report ({$newStatus}): #{$complaint['reference_number']}",
                            "Worker {$userName} updated #{$complaint['reference_number']} to '{$newStatus}'. Report: {$remarks}"
                        );
                    }
                }

                // 5. Notify Citizen
                createNotification(
                    $pdo,
                    (int)$complaint['citizen_id'],
                    $complaintId,
                    "Ticket Status Updated: {$newStatus}",
                    "Field worker updated your grievance #{$complaint['reference_number']} to '{$newStatus}'. Remarks: {$remarks}"
                );

                setFlash('success', "Status updated to '{$newStatus}' and work report submitted to your supervising officer.");
                header("Location: complaint-details.php?id={$complaintId}");
                exit;
            }
        }
    }

    // Fetch activity logs
    $logStmt = $pdo->prepare("
        SELECT l.*, u.name AS acting_user_name, u.role AS acting_role
        FROM complaint_logs l
        LEFT JOIN users u ON l.user_id = u.user_id
        WHERE l.complaint_id = ?
        ORDER BY l.created_at ASC
    ");
    $logStmt->execute([$complaintId]);
    $logs = $logStmt->fetchAll();

    // Fetch worker reports submitted for this complaint
    $wrStmt = $pdo->prepare("
        SELECT wr.*, w.name AS worker_name, o.name AS officer_name
        FROM worker_reports wr
        JOIN users w ON wr.worker_id = w.user_id
        LEFT JOIN users o ON wr.officer_id = o.user_id
        WHERE wr.complaint_id = ?
        ORDER BY wr.created_at DESC
    ");
    $wrStmt->execute([$complaintId]);
    $workerReports = $wrStmt->fetchAll();

} catch (Exception $e) {
    $errors[] = $e->getMessage();
}

$pageTitle = 'Task #' . e($complaint['reference_number'] ?? '') . ' — CivicTrack';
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
                    <h5 class="fw-bold text-dark mb-0">Field Task #<?= e($complaint['reference_number']) ?></h5>
                    <small class="text-muted">
                        <?= e($complaint['category_name']) ?> &bull;
                        Reporting to: <strong><?= e($workerProfile['supervising_officer_name'] ?? ($complaint['officer_name'] ?? 'Department Officer')) ?></strong>
                    </small>
                </div>
            </div>

            <a href="assigned-complaints.php" class="btn btn-sm btn-outline-secondary">
                <i class="bi bi-arrow-left me-1"></i> Back to Tasks
            </a>
        </header>

        <main class="dashboard-content">
            <?php renderFlash(); ?>

            <?php if (!empty($errors)): ?>
                <div class="alert alert-danger small py-2 mb-4">
                    <ul class="mb-0 ps-3">
                        <?php foreach ($errors as $err): ?>
                            <li><?= e($err) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <!-- Header Status Card -->
            <div class="card border-0 shadow-sm rounded-4 mb-4 bg-white overflow-hidden">
                <div class="card-body p-4">
                    <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
                        <div>
                            <div class="d-flex align-items-center gap-2 mb-2">
                                <span class="fs-4 fw-bold font-monospace text-dark"><?= e($complaint['reference_number']) ?></span>
                                <?= getStatusBadge($complaint['status']) ?>
                                <?= getPriorityBadge($complaint['priority']) ?>
                                <?php if (isComplaintOverdue($complaint)): ?>
                                    <span class="badge bg-danger text-white px-2 py-1">
                                        <i class="bi bi-alarm-fill me-1"></i> SLA Breached
                                    </span>
                                <?php endif; ?>
                            </div>
                            <h4 class="fw-bold text-dark mb-1"><?= e($complaint['title']) ?></h4>
                            <div class="small text-muted">
                                <i class="bi bi-person-fill text-primary me-1"></i> Citizen: <strong><?= e($complaint['citizen_name']) ?></strong> (<?= e($complaint['citizen_phone']) ?>) &bull;
                                <i class="bi bi-geo-alt-fill text-danger me-1"></i> <?= e($complaint['ward'] ?: 'General') ?> — <?= e($complaint['address']) ?>
                            </div>
                        </div>

                        <div class="text-md-end">
                            <small class="text-muted d-block">SLA Deadline:</small>
                            <span class="fw-bold fs-6 <?= isComplaintOverdue($complaint) ? 'text-danger' : 'text-primary' ?>">
                                <i class="bi bi-clock-history me-1"></i> <?= formatDateTime($complaint['sla_deadline']) ?>
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            <div class="row g-4">
                <!-- Left Column: Worker Update & Report Form -->
                <div class="col-lg-6">
                    <div class="card border-0 shadow-sm rounded-4 mb-4 bg-white">
                        <div class="card-header bg-dark text-white p-3 rounded-top-4">
                            <h6 class="fw-bold mb-0"><i class="bi bi-tools me-2 text-warning"></i> Update Task Status &amp; Report to Officer</h6>
                        </div>

                        <div class="card-body p-4">
                            <form method="POST" action="complaint-details.php?id=<?= $complaintId ?>" enctype="multipart/form-data">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="worker_report">

                                <div class="mb-3">
                                    <label for="new_status" class="form-label fw-bold text-dark small">Work Status *</label>
                                    <select class="form-select" id="new_status" name="new_status" required>
                                        <option value="In Progress" <?= ($complaint['status'] === 'In Progress') ? 'selected' : '' ?>>In Progress (Work Underway)</option>
                                        <option value="Resolved" <?= ($complaint['status'] === 'Resolved') ? 'selected' : '' ?>>Resolved (Work Completed)</option>
                                    </select>
                                </div>

                                <div class="mb-3">
                                    <label for="remarks" class="form-label fw-bold text-dark small">Work Remarks / Report to Officer *</label>
                                    <textarea class="form-control" id="remarks" name="remarks" rows="4"
                                              placeholder="Describe work performed, materials used, site condition, or completion details..." required></textarea>
                                    <div class="form-text small">
                                        This report is sent directly to your supervising officer (<strong><?= e($workerProfile['supervising_officer_name'] ?? 'Department Officer') ?></strong>) and logged in the complaint timeline.
                                    </div>
                                </div>

                                <div class="mb-4">
                                    <label for="completion_photo" class="form-label fw-bold text-dark small">
                                        Upload Completion / Progress Photo (JPG, PNG, WEBP, Max 5MB)
                                    </label>
                                    <input type="file" class="form-control" id="completion_photo" name="completion_photo" accept="image/jpeg,image/png,image/webp">
                                    <div id="proofPreviewContainer"></div>
                                </div>

                                <button type="submit" class="btn btn-primary-civic w-100 py-2 fw-bold shadow-sm">
                                    <i class="bi bi-send-check-fill me-1"></i> Submit Update &amp; Report to Officer
                                </button>
                            </form>
                        </div>
                    </div>

                    <!-- Submitted Work Reports History -->
                    <div class="card border-0 shadow-sm rounded-4 bg-white">
                        <div class="card-header bg-light p-3 rounded-top-4 border-bottom">
                            <h6 class="fw-bold text-dark mb-0"><i class="bi bi-clipboard-check-fill text-success me-2"></i> Submitted Work Reports (<?= count($workerReports) ?>)</h6>
                        </div>
                        <div class="card-body p-4">
                            <?php if (!empty($workerReports)): ?>
                                <?php foreach ($workerReports as $rep): ?>
                                    <div class="border rounded-3 p-3 mb-3 bg-light">
                                        <div class="d-flex justify-content-between align-items-center mb-2">
                                            <?= getStatusBadge($rep['status_reported']) ?>
                                            <small class="text-muted"><?= formatDateTime($rep['created_at']) ?></small>
                                        </div>
                                        <p class="small text-dark mb-2"><?= nl2br(e($rep['work_summary'])) ?></p>
                                        <?php if (!empty($rep['completion_photo'])): ?>
                                            <a href="<?= $baseUrl . e($rep['completion_photo']) ?>" target="_blank">
                                                <img src="<?= $baseUrl . e($rep['completion_photo']) ?>" alt="Completion Photo"
                                                     class="img-thumbnail rounded-3" style="max-height:150px;">
                                            </a>
                                        <?php endif; ?>
                                        <div class="text-muted mt-2" style="font-size:0.75rem;">
                                            Reported to: <strong><?= e($rep['officer_name'] ?? 'Department Officer') ?></strong>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <p class="text-muted small mb-0 text-center py-2">No work reports submitted yet for this task.</p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Right Column: Complaint Evidence, Location & Timeline -->
                <div class="col-lg-6">
                    <div class="card border-0 shadow-sm rounded-4 mb-4 bg-white">
                        <div class="card-header bg-light p-3 rounded-top-4 border-bottom">
                            <h6 class="fw-bold text-dark mb-0"><i class="bi bi-file-earmark-text-fill text-primary me-2"></i> Grievance Details &amp; Evidence</h6>
                        </div>
                        <div class="card-body p-4">
                            <p class="text-dark small mb-3"><?= nl2br(e($complaint['description'])) ?></p>

                            <?php if (!empty($complaint['image_url'])): ?>
                                <div class="mb-3">
                                    <small class="fw-bold text-muted d-block mb-1">Citizen Evidence Photo:</small>
                                    <a href="<?= $baseUrl . e($complaint['image_url']) ?>" target="_blank">
                                        <img src="<?= $baseUrl . e($complaint['image_url']) ?>" alt="Complaint Evidence"
                                             class="img-fluid rounded-3 border" style="max-height:240px;">
                                    </a>
                                </div>
                            <?php endif; ?>

                            <?php if (!empty($complaint['latitude']) && !empty($complaint['longitude'])): ?>
                                <div class="mb-0">
                                    <small class="fw-bold text-muted d-block mb-1">Site Location Pin:</small>
                                    <div id="workerReadOnlyMap" class="rounded-3 border" style="height:200px;"></div>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Audit Timeline -->
                    <div class="card border-0 shadow-sm rounded-4 bg-white">
                        <div class="card-header bg-light p-3 rounded-top-4 border-bottom">
                            <h6 class="fw-bold text-dark mb-0"><i class="bi bi-clock-history text-primary me-2"></i> Activity Timeline</h6>
                        </div>
                        <div class="card-body p-4">
                            <?php foreach ($logs as $log): ?>
                                <div class="border-start border-2 border-primary ps-3 pb-3 mb-2">
                                    <div class="d-flex justify-content-between align-items-center">
                                        <strong class="small text-dark"><?= e($log['action']) ?></strong>
                                        <small class="text-muted"><?= formatDateTime($log['created_at']) ?></small>
                                    </div>
                                    <div class="small text-muted mb-1">
                                        By <?= e($log['acting_user_name'] ?? 'System') ?> (<?= ucfirst(e($log['acting_role'] ?? 'system')) ?>)
                                        &rarr; <?= getStatusBadge($log['new_status']) ?>
                                    </div>
                                    <?php if (!empty($log['remarks'])): ?>
                                        <div class="small text-dark"><?= e($log['remarks']) ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($log['proof_image'])): ?>
                                        <div class="mt-2">
                                            <a href="<?= $baseUrl . e($log['proof_image']) ?>" target="_blank">
                                                <img src="<?= $baseUrl . e($log['proof_image']) ?>" alt="Proof" class="img-thumbnail" style="max-height:110px;">
                                            </a>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>
        </main>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    if (typeof initImagePreview === 'function') {
        initImagePreview('completion_photo', 'proofPreviewContainer');
    }
    <?php if (!empty($complaint['latitude']) && !empty($complaint['longitude'])): ?>
    if (typeof L !== 'undefined' && document.getElementById('workerReadOnlyMap')) {
        const lat = <?= json_encode((float)$complaint['latitude']) ?>;
        const lng = <?= json_encode((float)$complaint['longitude']) ?>;
        const map = L.map('workerReadOnlyMap').setView([lat, lng], 15);
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19 }).addTo(map);
        L.marker([lat, lng]).addTo(map).bindPopup(<?= json_encode($complaint['address']) ?>).openPopup();
    }
    <?php endif; ?>
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
