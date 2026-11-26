<?php
/**
 * CivicTrack — Department Officer Complaint Management & Resolution
 */

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole('officer');

$userId = getUserId();
$userName = getUserName();
$officerDeptId = getUserDeptId();
$baseUrl = getBaseUrl();

$complaintId = (int)($_GET['id'] ?? 0);
$complaint = null;
$logs = [];
$feedback = null;
$errors = [];

try {
    $pdo = getDbConnection();

    // Query complaint details ensuring it belongs to officer's department
    $stmt = $pdo->prepare("
        SELECT c.*, cat.category_name, cat.icon_class, d.dept_name,
               u.name as citizen_name, u.email as citizen_email, u.phone as citizen_phone,
               o.name as officer_name, w.name as worker_name, w.phone as worker_phone
        FROM complaints c
        JOIN complaint_categories cat ON c.category_id = cat.category_id
        JOIN departments d ON c.dept_id = d.dept_id
        JOIN users u ON c.citizen_id = u.user_id
        LEFT JOIN users o ON c.assigned_officer_id = o.user_id
        LEFT JOIN users w ON c.assigned_worker_id = w.user_id
        WHERE c.complaint_id = ?
    ");
    $stmt->execute([$complaintId]);
    $complaint = $stmt->fetch();

    if (!$complaint) {
        setFlash('error', 'Grievance ticket not found.');
        header('Location: assigned-complaints.php');
        exit;
    }

    // Enforce Department Permission
    if ((int)$complaint['dept_id'] !== (int)$officerDeptId) {
        http_response_code(403);
        die("
        <div style='font-family:sans-serif; max-width:550px; margin:50px auto; padding:25px; border:1px solid #f87171; border-radius:12px; background:#fff5f5; text-align:center;'>
            <h3 style='color:#dc2626;'>403 Department Access Denied</h3>
            <p>This complaint is assigned to <strong>" . e($complaint['dept_name']) . "</strong>. You can only manage tickets assigned to your department.</p>
            <a href='assigned-complaints.php' style='color:#1d4ed8;'>&larr; Return to Assigned Queue</a>
        </div>
        ");
    }

    // Fetch active field workers supervised by this officer or in this department
    $deptWorkersStmt = $pdo->prepare("
        SELECT u.user_id, u.name, u.assigned_area, cat.category_name,
               (SELECT COUNT(*) FROM complaints c2 WHERE c2.assigned_worker_id = u.user_id AND c2.status NOT IN ('Resolved', 'Closed')) AS open_tasks
        FROM users u
        LEFT JOIN complaint_categories cat ON u.assigned_category_id = cat.category_id
        WHERE u.role = 'worker' AND u.status = 'active' AND (u.assigned_officer_id = ? OR u.dept_id = ?)
        ORDER BY open_tasks ASC, u.name ASC
    ");
    $deptWorkersStmt->execute([$userId, $officerDeptId]);
    $deptWorkers = $deptWorkersStmt->fetchAll();

    // Process Manual Field Worker Assignment
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'assign_worker') {
        if (!verifyCsrfToken()) {
            $errors[] = 'Security token invalid or expired. Please try again.';
        } else {
            $selectedWorkerId = !empty($_POST['worker_id']) ? (int)$_POST['worker_id'] : null;
            $prevStatus = $complaint['status'];
            $nextStatus = ($selectedWorkerId && in_array($prevStatus, ['Submitted', 'Under Review'], true)) ? 'Assigned' : $prevStatus;

            $stmtAssign = $pdo->prepare("UPDATE complaints SET assigned_worker_id = ?, assigned_officer_id = ?, status = ? WHERE complaint_id = ?");
            $stmtAssign->execute([$selectedWorkerId, $userId, $nextStatus, $complaintId]);

            if ($selectedWorkerId) {
                $wNameStmt = $pdo->prepare("SELECT name, assigned_area FROM users WHERE user_id = ?");
                $wNameStmt->execute([$selectedWorkerId]);
                $wRow = $wNameStmt->fetch();
                $wName = $wRow['name'] ?? 'Field Worker';

                logComplaintActivity($pdo, $complaintId, $userId, 'Assigned to Field Worker', $prevStatus, $nextStatus, "Officer {$userName} manually assigned ticket to {$wName}.", null);
                createNotification($pdo, $selectedWorkerId, $complaintId, 'New Task Assigned by Officer', "Officer {$userName} assigned complaint #{$complaint['reference_number']} ({$complaint['address']}) to you.");
                setFlash('success', "Complaint successfully assigned to field worker {$wName}.");
            } else {
                logComplaintActivity($pdo, $complaintId, $userId, 'Worker Unassigned', $prevStatus, $nextStatus, "Officer {$userName} cleared field worker assignment.", null);
                setFlash('info', 'Field worker assignment cleared.');
            }
            header("Location: complaint-details.php?id={$complaintId}");
            exit;
        }
    }

    // Process Automatic Field Worker Assignment (Dynamic Area + Category, with load-balanced Dept fallback)
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'auto_assign_worker') {
        if (!verifyCsrfToken()) {
            $errors[] = 'Security token invalid or expired. Please try again.';
        } else {
            $matched = autoAssignComplaintToWorker(
                $pdo,
                $complaintId,
                (int)$complaint['category_id'],
                (int)$complaint['dept_id'],
                (string)$complaint['address'],
                $complaint['ward'] ?? null,
                (string)$complaint['reference_number']
            );

            if ($matched) {
                setFlash('success', "Auto-assigned to {$matched['name']} (matched area: {$matched['detected_area']}).");
            } else {
                // Fallback: pick least-loaded active worker in same category, or same department
                $fbStmt = $pdo->prepare("
                    SELECT u.user_id, u.name, u.assigned_area,
                           (SELECT COUNT(*) FROM complaints c2 WHERE c2.assigned_worker_id = u.user_id AND c2.status NOT IN ('Resolved', 'Closed')) AS open_tasks
                    FROM users u
                    WHERE u.role = 'worker' AND u.status = 'active'
                      AND (u.assigned_category_id = ? OR u.dept_id = ? OR u.assigned_officer_id = ?)
                    ORDER BY (u.assigned_category_id = ?) DESC, open_tasks ASC, u.user_id ASC
                    LIMIT 1
                ");
                $fbStmt->execute([(int)$complaint['category_id'], (int)$complaint['dept_id'], $userId, (int)$complaint['category_id']]);
                $fbWorker = $fbStmt->fetch();

                if ($fbWorker) {
                    $prevStatus = $complaint['status'];
                    $nextStatus = in_array($prevStatus, ['Submitted', 'Under Review'], true) ? 'Assigned' : $prevStatus;
                    $pdo->prepare("UPDATE complaints SET assigned_worker_id = ?, assigned_officer_id = ?, status = ? WHERE complaint_id = ?")
                        ->execute([(int)$fbWorker['user_id'], $userId, $nextStatus, $complaintId]);
                    logComplaintActivity($pdo, $complaintId, $userId, 'Auto-Assigned to Field Worker', $prevStatus, $nextStatus, "No exact area match; auto-assigned by category & lowest workload to {$fbWorker['name']}.", null);
                    createNotification($pdo, (int)$fbWorker['user_id'], $complaintId, 'Task Auto-Assigned', "Complaint #{$complaint['reference_number']} ({$complaint['address']}) was auto-assigned to you.");
                    setFlash('success', "Auto-assigned to {$fbWorker['name']} (lowest workload in department/category).");
                } else {
                    setFlash('error', 'No active field workers found for this department. Please add a worker from Admin > Users & Workers.');
                }
            }
            header("Location: complaint-details.php?id={$complaintId}");
            exit;
        }
    }

    // Process Status Update Action
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_status') {
        if (!verifyCsrfToken()) {
            $errors[] = 'Security token invalid or expired. Please try again.';
        } else {
            $newStatus = trim($_POST['new_status'] ?? '');
            $remarks = trim($_POST['remarks'] ?? '');
            $actionLabel = trim($_POST['action_label'] ?? 'Status Update');
            $assignWorkerId = isset($_POST['assigned_worker_id']) ? (!empty($_POST['assigned_worker_id']) ? (int)$_POST['assigned_worker_id'] : null) : ($complaint['assigned_worker_id'] ? (int)$complaint['assigned_worker_id'] : null);

            $allowedStatuses = ['Under Review', 'Assigned', 'In Progress', 'Resolved', 'Closed'];
            if (!in_array($newStatus, $allowedStatuses, true)) {
                $errors[] = 'Invalid status selected.';
            }

            if (empty($remarks)) {
                $errors[] = 'Please provide officer progress remarks or resolution notes.';
            }

            // Handle resolution proof upload
            $proofImagePath = null;
            if (isset($_FILES['proof_photo']) && $_FILES['proof_photo']['error'] !== UPLOAD_ERR_NO_FILE) {
                try {
                    $proofImagePath = handleFileUpload($_FILES['proof_photo'], 'resolutions');
                } catch (Exception $e) {
                    $errors[] = 'Proof photo upload error: ' . $e->getMessage();
                }
            }

            // If marking Resolved, proof photo is strongly recommended
            if ($newStatus === 'Resolved' && empty($proofImagePath)) {
                // Check if an earlier proof exists in logs
                $hasPriorProof = false;
                $chkStmt = $pdo->prepare("SELECT COUNT(*) FROM complaint_logs WHERE complaint_id = ? AND proof_image IS NOT NULL");
                $chkStmt->execute([$complaintId]);
                if ($chkStmt->fetchColumn() > 0) {
                    $hasPriorProof = true;
                }
            }

            if (empty($errors)) {
                $prevStatus = $complaint['status'];
                $resolvedAtSql = ($newStatus === 'Resolved') ? "NOW()" : (($prevStatus === 'Resolved') ? "NULL" : "resolved_at");

                // Update complaint
                $updateStmt = $pdo->prepare("
                    UPDATE complaints 
                    SET status = ?, assigned_officer_id = ?, assigned_worker_id = ?, resolved_at = " . (($newStatus === 'Resolved') ? "NOW()" : "resolved_at") . "
                    WHERE complaint_id = ?
                ");
                $updateStmt->execute([$newStatus, $userId, $assignWorkerId, $complaintId]);
                if ($assignWorkerId && $assignWorkerId !== (int)($complaint['assigned_worker_id'] ?? 0)) {
                    createNotification($pdo, $assignWorkerId, $complaintId, 'Task Assigned by Officer', "Officer {$userName} assigned complaint #{$complaint['reference_number']} to you.");
                }

                // Insert into complaint_logs
                logComplaintActivity(
                    $pdo,
                    $complaintId,
                    $userId,
                    $actionLabel,
                    $prevStatus,
                    $newStatus,
                    $remarks,
                    $proofImagePath
                );

                // Send in-app notification to Citizen
                createNotification(
                    $pdo,
                    (int)$complaint['citizen_id'],
                    $complaintId,
                    "Ticket Status Updated: {$newStatus}",
                    "Your grievance #{$complaint['reference_number']} status was updated to '{$newStatus}'. Notes: {$remarks}"
                );

                // Dispatch SMS notification to Citizen's registered mobile number
                $smsResult = sendCaseSmsUpdate($pdo, $complaintId, 'Status Update', $remarks);
                $smsNotice = ($smsResult['success'] ?? false) 
                    ? " 📱 SMS alert dispatched to citizen's registered mobile ({$smsResult['masked_phone']})." 
                    : "";

                setFlash('success', "Grievance status successfully updated to '{$newStatus}'.{$smsNotice}");
                header("Location: complaint-details.php?id={$complaintId}");
                exit;
            }
        }
    }

    // Fetch activity logs
    $logStmt = $pdo->prepare("
        SELECT l.*, u.name as acting_user_name, u.role as acting_role
        FROM complaint_logs l
        LEFT JOIN users u ON l.user_id = u.user_id
        WHERE l.complaint_id = ?
        ORDER BY l.created_at ASC
    ");
    $logStmt->execute([$complaintId]);
    $logs = $logStmt->fetchAll();

    // Fetch worker reports submitted for this complaint
    $wrStmt = $pdo->prepare("
        SELECT wr.*, w.name AS worker_name, w.assigned_area
        FROM worker_reports wr
        JOIN users w ON wr.worker_id = w.user_id
        WHERE wr.complaint_id = ?
        ORDER BY wr.created_at DESC
    ");
    $wrStmt->execute([$complaintId]);
    $workerReports = $wrStmt->fetchAll();

    // Fetch feedback
    $fbStmt = $pdo->prepare("SELECT * FROM feedback WHERE complaint_id = ?");
    $fbStmt->execute([$complaintId]);
    $feedback = $fbStmt->fetch();

    // Fetch SMS dispatch history
    $smsLogs = getComplaintSmsLogs($pdo, $complaintId);

} catch (Exception $e) {
    $errors[] = $e->getMessage();
}

$pageTitle = 'Manage Ticket #' . e($complaint['reference_number']) . ' — CivicTrack';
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
                    <h5 class="fw-bold text-dark mb-0">Manage Grievance #<?= e($complaint['reference_number']) ?></h5>
                    <small class="text-muted">Assigned to: <?= e($complaint['dept_name']) ?></small>
                </div>
            </div>

            <div class="d-flex gap-2">
                <a href="assigned-complaints.php" class="btn btn-sm btn-outline-secondary">
                    <i class="bi bi-arrow-left me-1"></i> Back to Queue
                </a>
            </div>
        </header>

        <main class="dashboard-content">
            <?php renderFlash(); ?>

            <?php if (!empty($errors)): ?>
                <div class="alert alert-danger small py-2 mb-4">
                    <ul class="mb-0 ps-3">
                        <?php foreach ($errors as $e): ?>
                            <li><?= e($e) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <!-- Header Status Card -->
            <div class="card border-0 shadow-sm rounded-4 mb-4 bg-white overflow-hidden">
                <div class="card-body p-4 border-bottom">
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
                                <i class="bi bi-geo-alt-fill text-danger me-1"></i> <?= e($complaint['ward']) ?><?php if (!empty($complaint['worker_name'])): ?> &bull; <i class="bi bi-tools text-warning me-1"></i> Worker: <strong><?= e($complaint['worker_name']) ?></strong><?php endif; ?>
                            </div>
                        </div>

                        <div class="text-md-end">
                            <small class="text-muted d-block">Committed SLA Deadline:</small>
                            <span class="fw-bold fs-6 <?= isComplaintOverdue($complaint) ? 'text-danger' : 'text-primary' ?>">
                                <i class="bi bi-clock-history me-1"></i> <?= formatDateTime($complaint['sla_deadline']) ?>
                            </span>
                            <?php if ($complaint['status'] === 'Resolved' && $complaint['resolved_at']): ?>
                                <div class="text-success small fw-bold mt-1">
                                    <i class="bi bi-check-circle-fill me-1"></i> Resolved: <?= formatDateTime($complaint['resolved_at']) ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <div class="row g-4">
                <!-- Left Column: Action Form & Status Transition -->
                <div class="col-lg-6">
                    <!-- Field Worker Assignment Card (Manual + Automatic) -->
                    <div class="card border-0 shadow-sm rounded-4 mb-4 bg-white">
                        <div class="card-header bg-light p-3 rounded-top-4 border-bottom d-flex justify-content-between align-items-center">
                            <h6 class="fw-bold text-dark mb-0"><i class="bi bi-person-workspace text-warning me-2"></i> Assign Field Worker</h6>
                            <?php if (!empty($complaint['worker_name'])): ?>
                                <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle">
                                    <i class="bi bi-tools me-1"></i><?= e($complaint['worker_name']) ?>
                                </span>
                            <?php else: ?>
                                <span class="badge bg-secondary-subtle text-secondary border">Unassigned</span>
                            <?php endif; ?>
                        </div>
                        <div class="card-body p-4">
                            <form method="POST" action="complaint-details.php?id=<?= $complaintId ?>" class="mb-3">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="assign_worker">
                                <label for="manual_worker_id" class="form-label fw-bold text-dark small">Select Worker Manually</label>
                                <div class="input-group">
                                    <select class="form-select" id="manual_worker_id" name="worker_id">
                                        <option value="">-- Unassigned / Officer Handled --</option>
                                        <?php foreach ($deptWorkers as $dw): ?>
                                            <option value="<?= (int)$dw['user_id'] ?>" <?= ((int)($complaint['assigned_worker_id'] ?? 0) === (int)$dw['user_id']) ? 'selected' : '' ?>>
                                                <?= e($dw['name']) ?> &mdash; <?= e($dw['assigned_area'] ?: 'General') ?> (<?= (int)$dw['open_tasks'] ?> open)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button type="submit" class="btn btn-primary-civic fw-semibold">
                                        <i class="bi bi-person-check-fill me-1"></i> Assign
                                    </button>
                                </div>
                            </form>

                            <div class="d-flex align-items-center justify-content-between pt-3 border-top gap-2 flex-wrap">
                                <small class="text-muted">Or match automatically by area, category &amp; lowest workload:</small>
                                <form method="POST" action="complaint-details.php?id=<?= $complaintId ?>" class="m-0">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="auto_assign_worker">
                                    <button type="submit" class="btn btn-sm text-white fw-semibold" style="background:#d97706;">
                                        <i class="bi bi-lightning-charge-fill me-1"></i> Auto-Assign Worker
                                    </button>
                                </form>
                            </div>
                        </div>
                    </div>

                    <!-- Action Form Card -->
                    <div class="card border-0 shadow-sm rounded-4 mb-4 bg-white">
                        <div class="card-header bg-dark text-white p-3 rounded-top-4">
                            <h6 class="fw-bold mb-0"><i class="bi bi-tools me-2 text-info"></i> Update Status & Field Remarks</h6>
                        </div>

                        <div class="card-body p-4">
                            <form method="POST" action="complaint-details.php?id=<?= $complaintId ?>" enctype="multipart/form-data">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="update_status">

                                <div class="mb-3">
                                    <label for="new_status" class="form-label fw-bold text-dark small">New Progress Status *</label>
                                    <select class="form-select" id="new_status" name="new_status" required>
                                        <option value="Under Review" <?= ($complaint['status'] === 'Under Review') ? 'selected' : '' ?>>Under Review (Site Verification)</option>
                                        <option value="Assigned" <?= ($complaint['status'] === 'Assigned') ? 'selected' : '' ?>>Assigned (Crew Allocated)</option>
                                        <option value="In Progress" <?= ($complaint['status'] === 'In Progress') ? 'selected' : '' ?>>In Progress (Work in Motion)</option>
                                        <option value="Resolved" <?= ($complaint['status'] === 'Resolved') ? 'selected' : '' ?>>Resolved (Repair Completed)</option>
                                        <option value="Closed" <?= ($complaint['status'] === 'Closed') ? 'selected' : '' ?>>Closed (Administrative Closure)</option>
                                    </select>
                                </div>

                                <div class="mb-3">
                                    <label for="assigned_worker_id" class="form-label fw-bold text-dark small">Assign / Reassign Field Worker</label>
                                    <select class="form-select mb-3" id="assigned_worker_id" name="assigned_worker_id">
                                        <option value="">-- Unassigned / Officer Handled --</option>
                                        <?php foreach ($deptWorkers as $dw): ?>
                                            <option value="<?= (int)$dw['user_id'] ?>" <?= ((int)($complaint['assigned_worker_id'] ?? 0) === (int)$dw['user_id']) ? 'selected' : '' ?>>
                                                <?= e($dw['name']) ?> (<?= e($dw['assigned_area'] ?: 'General') ?>)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <label for="action_label" class="form-label fw-bold text-dark small">Action Headline / Stage</label>
                                    <input type="text" class="form-control" id="action_label" name="action_label" 
                                           placeholder="e.g. Field Inspection Completed / Repair Mix Dispatched" value="Status Update">
                                </div>

                                <div class="mb-3">
                                    <label for="remarks" class="form-label fw-bold text-dark small">Officer Remarks & Progress Notes *</label>
                                    <textarea class="form-control" id="remarks" name="remarks" rows="4" 
                                              placeholder="Provide detailed ground notes, contractor crew details, or resolution description..." required></textarea>
                                    <div class="form-text small">
                                        These notes are visible to the citizen and recorded in the permanent audit trail.
                                    </div>
                                </div>

                                <div class="mb-4">
                                    <label for="proof_photo" class="form-label fw-bold text-dark small">
                                        Upload After-Repair Resolution Proof Photo (JPG, PNG, WEBP)
                                    </label>
                                    <input type="file" class="form-control" id="proof_photo" name="proof_photo" accept="image/jpeg,image/png,image/webp">
                                    <div class="form-text small">
                                        Attach a photograph showing the rectified road, cleared garbage, or fixed streetlight as proof.
                                    </div>
                                    <div id="proofPreviewContainer"></div>
                                </div>

                                <div class="p-2 mb-3 bg-success-subtle bg-opacity-50 border border-success-subtle rounded-3 small text-dark d-flex align-items-center gap-2">
                                    <i class="bi bi-phone-vibrate-fill text-success fs-5"></i>
                                    <div>
                                        <strong>Mobile SMS Dispatch:</strong> An automatic SMS update will be sent to the citizen's registered mobile:
                                        <code class="text-dark fw-bold"><?= e($complaint['citizen_phone']) ?></code>
                                    </div>
                                </div>

                                <button type="submit" class="btn btn-primary-civic w-100 py-2 fw-bold shadow-sm">
                                    <i class="bi bi-send-check-fill me-2"></i> Save Status & Dispatch SMS Alert
                                </button>
                            </form>
                        </div>
                    </div>

                    <!-- Worker Work Reports Card -->
                    <div class="card border-0 shadow-sm rounded-4 mb-4 bg-white">
                        <div class="card-header bg-light p-3 rounded-top-4 border-bottom d-flex justify-content-between align-items-center">
                            <h6 class="fw-bold text-dark mb-0"><i class="bi bi-clipboard-check-fill text-warning me-2"></i> Field Worker Reports (<?= count($workerReports ?? []) ?>)</h6>
                            <a href="workers.php" class="small text-primary text-decoration-none fw-semibold">All Workers &rarr;</a>
                        </div>
                        <div class="card-body p-4">
                            <?php if (!empty($workerReports)): ?>
                                <?php foreach ($workerReports as $rep): ?>
                                    <div class="border rounded-3 p-3 mb-3 bg-light">
                                        <div class="d-flex justify-content-between align-items-center mb-1">
                                            <strong class="small text-dark"><?= e($rep['worker_name']) ?></strong>
                                            <?= getStatusBadge($rep['status_reported']) ?>
                                        </div>
                                        <p class="small text-dark mb-2"><?= nl2br(e($rep['work_summary'])) ?></p>
                                        <?php if (!empty($rep['completion_photo'])): ?>
                                            <a href="<?= $baseUrl . e($rep['completion_photo']) ?>" target="_blank">
                                                <img src="<?= $baseUrl . e($rep['completion_photo']) ?>" alt="Worker Completion Photo" class="img-thumbnail rounded-3 mb-2" style="max-height:140px;">
                                            </a>
                                        <?php endif; ?>
                                        <div class="text-muted" style="font-size:0.75rem;"><?= formatDateTime($rep['created_at']) ?></div>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <p class="text-muted small mb-0 text-center py-2">No work reports submitted by a field worker yet.</p>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Citizen Grievance Description Card -->
                    <div class="card border-0 shadow-sm rounded-4 mb-4 bg-white">
                        <div class="card-header bg-white p-3 border-bottom">
                            <h6 class="fw-bold text-dark mb-0"><i class="bi bi-file-earmark-text me-2 text-primary"></i> Citizen Grievance Summary</h6>
                        </div>
                        <div class="card-body p-4">
                            <p class="text-dark mb-3" style="line-height:1.7;"><?= nl2br(e($complaint['description'])) ?></p>

                            <div class="p-3 bg-light rounded-3 mb-3">
                                <div class="small text-muted mb-1"><i class="bi bi-geo-alt-fill text-danger me-1"></i> Location:</div>
                                <div class="fw-bold text-dark"><?= e($complaint['address']) ?></div>
                                <?php if (!empty($complaint['ward'])): ?>
                                    <div class="small text-muted">Ward: <strong><?= e($complaint['ward']) ?></strong></div>
                                <?php endif; ?>
                                <?php if (!empty($complaint['latitude']) && !empty($complaint['longitude'])): ?>
                                    <div class="small text-muted mt-1 d-flex flex-wrap align-items-center justify-content-between gap-2">
                                        <span>GPS: <code><?= e($complaint['latitude']) ?>, <?= e($complaint['longitude']) ?></code></span>
                                        <a href="https://www.google.com/maps?q=<?= urlencode($complaint['latitude'] . ',' . $complaint['longitude']) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline-primary py-0 px-2" style="font-size: 0.78rem;">
                                            <i class="bi bi-box-arrow-up-right me-1"></i> Open Google Maps
                                        </a>
                                    </div>
                                <?php endif; ?>
                            </div>

                            <div class="row g-3">
                                <div class="col-sm-6">
                                    <label class="form-label small fw-bold text-muted mb-1">Citizen Evidence Photo:</label>
                                    <?php if (!empty($complaint['image_url']) && file_exists(ROOT_PATH . '/' . $complaint['image_url'])): ?>
                                        <div class="border rounded-3 p-1 bg-light">
                                            <img src="<?= $baseUrl . e($complaint['image_url']) ?>" alt="Evidence" class="img-fluid rounded-2 w-100" style="max-height:200px; object-fit:cover;">
                                        </div>
                                    <?php else: ?>
                                        <div class="border rounded-3 p-3 text-center bg-light text-muted small">
                                            No photo provided by citizen
                                        </div>
                                    <?php endif; ?>
                                </div>

                                <div class="col-sm-6">
                                    <label class="form-label small fw-bold text-muted mb-1">Latest Resolution Photo:</label>
                                    <?php
                                    $proofImg = null;
                                    foreach ($logs as $l) {
                                        if (!empty($l['proof_image'])) {
                                            $proofImg = $l['proof_image'];
                                        }
                                    }
                                    ?>
                                    <?php if ($proofImg && file_exists(ROOT_PATH . '/' . $proofImg)): ?>
                                        <div class="border border-success rounded-3 p-1 bg-success-subtle bg-opacity-25">
                                            <img src="<?= $baseUrl . e($proofImg) ?>" alt="Resolution" class="img-fluid rounded-2 w-100" style="max-height:200px; object-fit:cover;">
                                        </div>
                                    <?php else: ?>
                                        <div class="border rounded-3 p-3 text-center bg-light text-muted small">
                                            No resolution photo attached yet
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Right Column: Audit Trail & Citizen Feedback -->
                <div class="col-lg-6">
                    <!-- Feedback Card if Rated -->
                    <?php if ($feedback): ?>
                        <div class="card border-0 shadow-sm rounded-4 mb-4 bg-white">
                            <div class="card-header bg-white p-3 border-bottom d-flex justify-content-between align-items-center">
                                <h6 class="fw-bold text-dark mb-0"><i class="bi bi-star-fill text-warning me-2"></i> Citizen Resolution Rating</h6>
                                <div>
                                    <?php for ($s = 1; $s <= 5; $s++): ?>
                                        <i class="bi bi-star-fill <?= ($s <= $feedback['rating']) ? 'text-warning' : 'text-muted opacity-25' ?>"></i>
                                    <?php endfor; ?>
                                </div>
                            </div>
                            <div class="card-body p-3">
                                <p class="text-dark mb-1 fst-italic">"<?= e($feedback['comments']) ?>"</p>
                                <small class="text-muted">Submitted on <?= formatDateTime($feedback['created_at']) ?></small>
                            </div>
                        </div>
                    <?php endif; ?>

                    <!-- Activity Log Timeline -->
                    <div class="card border-0 shadow-sm rounded-4 bg-white">
                        <div class="card-header bg-white p-3 border-bottom d-flex justify-content-between align-items-center">
                            <h6 class="fw-bold text-dark mb-0">
                                <i class="bi bi-journal-text me-2 text-primary"></i> Grievance Audit History
                            </h6>
                            <span class="badge bg-light text-dark border"><?= count($logs) ?> Events</span>
                        </div>

                        <div class="card-body p-3">
                            <?php if (!empty($logs)): ?>
                                <div class="timeline-civic">
                                    <?php foreach ($logs as $log): ?>
                                        <div class="timeline-step">
                                            <div class="timeline-dot completed"></div>
                                            <div class="timeline-content">
                                                <div class="d-flex justify-content-between align-items-center mb-1">
                                                    <span class="fw-bold text-dark small"><?= e($log['action']) ?></span>
                                                    <span class="timeline-time"><?= timeAgo($log['created_at']) ?></span>
                                                </div>
                                                <div class="small text-muted mb-2">
                                                    Shifted to <strong><?= e($log['new_status']) ?></strong> &bull; By <?= e($log['acting_user_name'] ?? 'System') ?> (<?= ucfirst(e($log['acting_role'] ?? '')) ?>)
                                                </div>
                                                <?php if (!empty($log['remarks'])): ?>
                                                    <div class="small text-secondary bg-white p-2 rounded border mb-2">
                                                        <?= nl2br(e($log['remarks'])) ?>
                                                    </div>
                                                <?php endif; ?>
                                                <?php if (!empty($log['proof_image']) && file_exists(ROOT_PATH . '/' . $log['proof_image'])): ?>
                                                    <div class="small text-success fw-semibold">
                                                        <i class="bi bi-paperclip me-1"></i> Attached Proof Photo:
                                                        <a href="<?= $baseUrl . e($log['proof_image']) ?>" target="_blank" class="ms-1">View Image</a>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php else: ?>
                                <div class="text-center py-4 text-muted small">
                                    No history recorded yet.
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Registered Mobile SMS Updates Card -->
                    <div class="card border-0 shadow-sm rounded-4 bg-white mt-4">
                        <div class="card-header bg-white p-3 border-bottom d-flex justify-content-between align-items-center">
                            <h6 class="fw-bold text-dark mb-0">
                                <i class="bi bi-phone-vibrate-fill me-2 text-success"></i> Registered Mobile SMS Alerts
                            </h6>
                            <span class="badge bg-success-subtle text-success border border-success-subtle">
                                <i class="bi bi-shield-check me-1"></i> SMS Active
                            </span>
                        </div>
                        <div class="card-body p-3">
                            <div class="d-flex align-items-center justify-content-between p-2 bg-light rounded-3 mb-3 border">
                                <div>
                                    <small class="text-muted d-block">Citizen Registered Mobile:</small>
                                    <span class="fw-bold text-dark font-monospace">
                                        <i class="bi bi-phone me-1 text-primary"></i><?= e($complaint['citizen_phone'] ?? 'N/A') ?>
                                    </span>
                                </div>
                                <span class="badge bg-dark"><?= count($smsLogs) ?> Sent</span>
                            </div>

                            <?php if (!empty($smsLogs)): ?>
                                <div class="d-flex flex-column gap-3">
                                    <?php foreach ($smsLogs as $sms): ?>
                                        <div class="p-3 rounded-3 border bg-light bg-opacity-50">
                                            <div class="d-flex justify-content-between align-items-center mb-1">
                                                <span class="badge bg-primary-subtle text-primary border border-primary-subtle small">
                                                    <?= e($sms['event_type']) ?>
                                                </span>
                                                <span class="text-muted" style="font-size:0.75rem;">
                                                    <i class="bi bi-clock me-1"></i><?= timeAgo($sms['created_at']) ?>
                                                </span>
                                            </div>
                                            <div class="p-2 bg-white rounded-2 border my-2 text-dark font-monospace" style="font-size:0.83rem; line-height:1.5;">
                                                <i class="bi bi-chat-quote-fill text-muted me-1"></i><?= e($sms['message']) ?>
                                            </div>
                                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-1" style="font-size:0.75rem;">
                                                <?php if ($sms['status'] === 'Delivered'): ?>
                                                    <span class="text-success fw-semibold">
                                                        <i class="bi bi-check2-all me-1"></i>Delivered to <?= e($sms['recipient_phone']) ?>
                                                    </span>
                                                <?php elseif ($sms['status'] === 'Failed'): ?>
                                                    <span class="text-danger fw-semibold">
                                                        <i class="bi bi-exclamation-triangle-fill me-1"></i><?= e($sms['gateway_response'] ?? 'Delivery Failed') ?>
                                                    </span>
                                                <?php else: ?>
                                                    <span class="text-secondary fw-semibold">
                                                        <i class="bi bi-arrow-repeat me-1"></i><?= e($sms['status']) ?> &bull; <?= e($sms['recipient_phone']) ?>
                                                    </span>
                                                <?php endif; ?>
                                                <span class="text-muted"><?= date('d M, h:i A', strtotime($sms['created_at'])) ?></span>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php else: ?>
                                <div class="text-center py-3 text-muted small">
                                    <i class="bi bi-chat-dots fs-3 d-block mb-1 text-secondary opacity-50"></i>
                                    When you update the case status or leave progress remarks, an SMS is automatically dispatched to the citizen's mobile (<strong><?= e($complaint['citizen_phone'] ?? 'N/A') ?></strong>).
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </main>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    initImagePreview('proof_photo', 'proofPreviewContainer');
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
