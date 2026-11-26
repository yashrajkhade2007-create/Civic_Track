<?php
/**
 * CivicTrack — Field Worker Profile
 */

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole('worker');

$userId = getUserId();
$baseUrl = getBaseUrl();
$user = null;
$errors = [];

try {
    $pdo = getDbConnection();

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!verifyCsrfToken()) {
            $errors[] = 'Security token expired. Please try again.';
        } else {
            $action = $_POST['action'] ?? '';

            if ($action === 'update_profile') {
                $name = trim($_POST['name'] ?? '');
                $phone = trim($_POST['phone'] ?? '');

                if (empty($name) || empty($phone)) {
                    $errors[] = 'Name and contact phone are required.';
                } else {
                    $stmt = $pdo->prepare("UPDATE users SET name = ?, phone = ? WHERE user_id = ?");
                    $stmt->execute([$name, $phone, $userId]);
                    $_SESSION['user_name'] = $name;
                    setFlash('success', 'Profile details updated.');
                    header('Location: profile.php');
                    exit;
                }
            } elseif ($action === 'change_password') {
                $currentPass = $_POST['current_password'] ?? '';
                $newPass = $_POST['new_password'] ?? '';
                $confirmPass = $_POST['confirm_password'] ?? '';

                $stmt = $pdo->prepare("SELECT password FROM users WHERE user_id = ?");
                $stmt->execute([$userId]);
                $dbPass = $stmt->fetchColumn();

                if (!password_verify($currentPass, $dbPass)) {
                    $errors[] = 'Current password is incorrect.';
                } elseif (strlen($newPass) < 6) {
                    $errors[] = 'New password must be at least 6 characters.';
                } elseif ($newPass !== $confirmPass) {
                    $errors[] = 'New password and confirmation do not match.';
                } else {
                    $newHash = password_hash($newPass, PASSWORD_BCRYPT);
                    $stmt = $pdo->prepare("UPDATE users SET password = ? WHERE user_id = ?");
                    $stmt->execute([$newHash, $userId]);
                    setFlash('success', 'Password updated successfully.');
                    header('Location: profile.php');
                    exit;
                }
            }
        }
    }

    $stmt = $pdo->prepare("
        SELECT u.*, d.dept_name, cat.category_name, o.name AS officer_name, o.phone AS officer_phone
        FROM users u
        LEFT JOIN departments d ON u.dept_id = d.dept_id
        LEFT JOIN complaint_categories cat ON u.assigned_category_id = cat.category_id
        LEFT JOIN users o ON u.assigned_officer_id = o.user_id
        WHERE u.user_id = ?
    ");
    $stmt->execute([$userId]);
    $user = $stmt->fetch();

} catch (Exception $e) {
    $errors[] = $e->getMessage();
}

$pageTitle = 'Worker Profile — CivicTrack';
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
                    <h5 class="fw-bold text-dark mb-0">Worker Profile</h5>
                    <small class="text-muted">Assigned Area: <?= e($user['assigned_area'] ?? 'None') ?> &bull; Category: <?= e($user['category_name'] ?? 'None') ?></small>
                </div>
            </div>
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

            <div class="row g-4">
                <div class="col-lg-7">
                    <div class="card border-0 shadow-sm rounded-4 bg-white">
                        <div class="card-header bg-light p-3 border-bottom rounded-top-4">
                            <h6 class="fw-bold text-dark mb-0"><i class="bi bi-person-vcard text-warning me-2"></i> Worker Details &amp; Assignment</h6>
                        </div>
                        <div class="card-body p-4">
                            <div class="row g-2 mb-4 p-3 bg-light rounded-3 border small">
                                <div class="col-md-6">
                                    <span class="text-muted d-block">Assigned Area / Location:</span>
                                    <strong class="text-dark"><?= e($user['assigned_area'] ?? 'Not Assigned') ?></strong>
                                </div>
                                <div class="col-md-6">
                                    <span class="text-muted d-block">Assigned Problem Category:</span>
                                    <strong class="text-dark"><?= e($user['category_name'] ?? 'Not Assigned') ?></strong>
                                </div>
                                <div class="col-md-6">
                                    <span class="text-muted d-block">Department:</span>
                                    <strong class="text-dark"><?= e($user['dept_name'] ?? 'Not Assigned') ?></strong>
                                </div>
                                <div class="col-md-6">
                                    <span class="text-muted d-block">Supervising Officer:</span>
                                    <strong class="text-success"><?= e($user['officer_name'] ?? 'Department Officer') ?></strong>
                                    <?php if (!empty($user['officer_phone'])): ?>
                                        <span class="text-muted">(<?= e($user['officer_phone']) ?>)</span>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <form method="POST" action="profile.php">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="update_profile">

                                <div class="mb-3">
                                    <label class="form-label small fw-bold text-dark">Official Email (Read-Only)</label>
                                    <input type="email" class="form-control bg-light" value="<?= e($user['email'] ?? '') ?>" readonly>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label small fw-bold text-dark">Full Name *</label>
                                    <input type="text" class="form-control" name="name" value="<?= e($user['name'] ?? '') ?>" required>
                                </div>

                                <div class="mb-4">
                                    <label class="form-label small fw-bold text-dark">Phone Number *</label>
                                    <input type="text" class="form-control" name="phone" value="<?= e($user['phone'] ?? '') ?>" required>
                                </div>

                                <button type="submit" class="btn btn-primary-civic px-4">Save Profile</button>
                            </form>
                        </div>
                    </div>
                </div>

                <div class="col-lg-5">
                    <div class="card border-0 shadow-sm rounded-4 bg-white">
                        <div class="card-header bg-light p-3 border-bottom rounded-top-4">
                            <h6 class="fw-bold text-dark mb-0"><i class="bi bi-key-fill text-primary me-2"></i> Change Password</h6>
                        </div>
                        <div class="card-body p-4">
                            <form method="POST" action="profile.php">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="change_password">

                                <div class="mb-3">
                                    <label class="form-label small fw-bold text-dark">Current Password *</label>
                                    <input type="password" class="form-control" name="current_password" required>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label small fw-bold text-dark">New Password *</label>
                                    <input type="password" class="form-control" name="new_password" required>
                                </div>

                                <div class="mb-4">
                                    <label class="form-label small fw-bold text-dark">Confirm New Password *</label>
                                    <input type="password" class="form-control" name="confirm_password" required>
                                </div>

                                <button type="submit" class="btn btn-outline-primary w-100">Update Password</button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </main>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
