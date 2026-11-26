<?php
/**
 * CivicTrack — Unified Authentication (Login)
 * Supports Citizens, Department Officers, Field Workers, and Administrators
 */

require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/functions.php';

// If already logged in, redirect to respective dashboard
if (isLoggedIn()) {
    header('Location: ' . getDashboardUrlByRole());
    exit;
}

$error = '';
$emailInput = trim($_POST['email'] ?? '');
$redirectTarget = trim($_GET['redirect'] ?? $_POST['redirect'] ?? '');
$hasSampleOfficer = false;
$hasSampleWorker = false;
$hasSampleCitizen = false;

// Determine and validate selected login portal (4 roles)
$validPortals = ['citizen', 'officer', 'worker', 'admin'];
$selectedPortal = trim($_POST['portal'] ?? $_GET['portal'] ?? 'citizen');
if (!in_array($selectedPortal, $validPortals, true)) {
    $selectedPortal = 'citizen';
}

try {
    $pdo = getDbConnection();
    $stmt = $pdo->query("SELECT COUNT(*) FROM users WHERE email = 'officer.roads@civictrack.gov'");
    $hasSampleOfficer = ((int)$stmt->fetchColumn()) > 0;
    $stmt = $pdo->query("SELECT COUNT(*) FROM users WHERE email = 'worker.roads@civictrack.gov'");
    $hasSampleWorker = ((int)$stmt->fetchColumn()) > 0;
    $stmt = $pdo->query("SELECT COUNT(*) FROM users WHERE email = 'aarav.mehta@example.com'");
    $hasSampleCitizen = ((int)$stmt->fetchColumn()) > 0;
} catch (Exception $e) {}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Validate CSRF
    if (!verifyCsrfToken()) {
        $error = 'Security session expired. Please refresh the page and try again.';
    } elseif (empty($_POST['email']) || empty($_POST['password'])) {
        $error = 'Please enter both your registered email and password.';
    } else {
        $email = trim($_POST['email']);
        $password = $_POST['password'];

        try {
            $pdo = getDbConnection();
            $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ? LIMIT 1");
            $stmt->execute([$email]);
            $user = $stmt->fetch();

            if ($user && password_verify($password, $user['password'])) {
                // Check if account is active
                if ($user['status'] !== 'active') {
                    $error = 'Your account has been deactivated or suspended. Please contact administrator.';
                } elseif ($selectedPortal !== $user['role']) {
                    // Strict Role-Based Portal Verification
                    $portalLabel = ucfirst($selectedPortal);
                    $error = "Access Denied: You cannot log in to the {$portalLabel} portal using a different role's credentials.";
                } else {
                    // Successful role-verified login
                    loginUser($user);

                    // If redirect parameter is present and strictly internal relative path, navigate there
                    if (!empty($redirectTarget) && $redirectTarget[0] === '/' && strpos($redirectTarget, '//') !== 0) {
                        header('Location: ' . $redirectTarget);
                    } else {
                        header('Location: ' . getDashboardUrlByRole($user['role']));
                    }
                    exit;
                }
            } else {
                $error = 'Invalid email address or password. Please verify and try again.';
            }
        } catch (Exception $e) {
            $error = 'Database error during authentication: ' . $e->getMessage();
        }
    }
}

$portalSubtitles = [
    'citizen' => 'Citizen Grievance Redressal Portal',
    'officer' => 'Department Officer Queue Desk',
    'worker'  => 'Field Worker Task & Resolution Desk',
    'admin'   => 'Administrator Command Console'
];

$pageTitle = 'CivicTrack — Portal Login';
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/navbar.php';
?>

<div class="container py-5 my-auto">
    <div class="row justify-content-center">
        <div class="col-md-9 col-lg-5">
            <div class="card border-0 shadow-lg rounded-4 overflow-hidden bg-white">
                <div class="card-header bg-dark text-white p-4 text-center border-0">
                    <div class="brand-icon mx-auto mb-2" style="width:50px; height:50px; font-size:1.5rem;">
                        <i class="bi bi-shield-lock-fill"></i>
                    </div>
                    <h4 class="fw-bold text-white mb-1">CivicTrack Portal</h4>
                    <p class="text-white-50 small mb-0" id="portalHeaderSubtitle">
                        <?= e($portalSubtitles[$selectedPortal] ?? $portalSubtitles['citizen']) ?>
                    </p>
                </div>

                <!-- Portal Selector Tabs (4 Roles: Citizen, Officer, Worker, Admin) -->
                <div class="px-4 pt-3 pb-0 bg-light border-bottom">
                    <label class="form-label small fw-bold text-muted text-uppercase mb-2 d-block" style="font-size:0.7rem; letter-spacing:0.05em;">
                        Select Login Portal:
                    </label>
                    <div class="nav nav-pills nav-fill gap-1 pb-3" id="portalTab" role="tablist">
                        <button type="button" class="nav-link py-2 px-1 text-truncate <?= ($selectedPortal === 'citizen') ? 'active bg-primary text-white fw-bold shadow-sm' : 'bg-white text-muted border' ?>" 
                                id="tab-citizen" onclick="selectPortal('citizen')" style="font-size:0.78rem;">
                            <i class="bi bi-person-fill me-1"></i> Citizen
                        </button>
                        <button type="button" class="nav-link py-2 px-1 text-truncate <?= ($selectedPortal === 'officer') ? 'active text-white fw-bold shadow-sm' : 'bg-white text-muted border' ?>" 
                                id="tab-officer" onclick="selectPortal('officer')" style="font-size:0.78rem; <?= ($selectedPortal === 'officer') ? 'background-color:#0d9488;' : '' ?>">
                            <i class="bi bi-person-badge-fill me-1"></i> Officer
                        </button>
                        <button type="button" class="nav-link py-2 px-1 text-truncate <?= ($selectedPortal === 'worker') ? 'active text-white fw-bold shadow-sm' : 'bg-white text-muted border' ?>" 
                                id="tab-worker" onclick="selectPortal('worker')" style="font-size:0.78rem; <?= ($selectedPortal === 'worker') ? 'background-color:#d97706;' : '' ?>">
                            <i class="bi bi-tools me-1"></i> Worker
                        </button>
                        <button type="button" class="nav-link py-2 px-1 text-truncate <?= ($selectedPortal === 'admin') ? 'active text-white fw-bold shadow-sm' : 'bg-white text-muted border' ?>" 
                                id="tab-admin" onclick="selectPortal('admin')" style="font-size:0.78rem; <?= ($selectedPortal === 'admin') ? 'background-color:#7c3aed;' : '' ?>">
                            <i class="bi bi-shield-lock-fill me-1"></i> Admin
                        </button>
                    </div>
                </div>

                <div class="card-body p-4 p-md-5">
                    <?php renderFlash(); ?>

                    <?php if ($error): ?>
                        <div class="alert alert-danger d-flex align-items-center small py-2 mb-4" role="alert">
                            <i class="bi bi-exclamation-triangle-fill fs-5 me-2 flex-shrink-0"></i>
                            <div><?= e($error) ?></div>
                        </div>
                    <?php endif; ?>

                    <form method="POST" action="login.php" id="loginForm" novalidate>
                        <?= csrfField() ?>
                        <input type="hidden" name="redirect" value="<?= e($redirectTarget) ?>">
                        <input type="hidden" name="portal" id="portalInput" value="<?= e($selectedPortal) ?>">

                        <div class="mb-3">
                            <label for="email" class="form-label fw-semibold text-dark small">Email Address</label>
                            <div class="input-group">
                                <span class="input-group-text bg-light text-muted border-end-0">
                                    <i class="bi bi-envelope"></i>
                                </span>
                                <input type="email" class="form-control border-start-0" id="email" name="email" 
                                       placeholder="name@example.com" value="<?= e($emailInput) ?>" required autofocus>
                            </div>
                        </div>

                        <div class="mb-4">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <label for="password" class="form-label fw-semibold text-dark small mb-0">Password</label>
                                <a href="forgot-password.php" class="small text-primary text-decoration-none fw-semibold">
                                    <i class="bi bi-phone-lock me-1"></i>Forgot Password?
                                </a>
                            </div>
                            <div class="input-group">
                                <span class="input-group-text bg-light text-muted border-end-0">
                                    <i class="bi bi-key"></i>
                                </span>
                                <input type="password" class="form-control border-start-0" id="password" name="password" 
                                       placeholder="••••••••" required>
                            </div>
                        </div>

                        <button type="submit" class="btn btn-primary-civic w-100 py-2 fw-bold shadow-sm" id="submitLoginBtn">
                            <i class="bi bi-box-arrow-in-right me-1"></i> 
                            <span id="submitBtnText">Sign In to <?= ucfirst($selectedPortal) ?> Portal</span>
                        </button>
                    </form>

                    <div class="text-center mt-3 pt-2 border-top" id="registerNotice">
                        <?php if ($selectedPortal === 'worker'): ?>
                            <p class="small text-muted mb-0">
                                <i class="bi bi-info-circle me-1"></i> Worker accounts are provisioned by Municipal Administration.
                            </p>
                        <?php else: ?>
                            <p class="small text-muted mb-0">
                                Don't have an account? <a href="register.php" class="fw-bold text-primary">Register as Citizen</a>
                            </p>
                        <?php endif; ?>
                    </div>

                    <!-- Quick Demo Credentials Filler -->
                    <div class="mt-4 pt-3 border-top">
                        <div class="small fw-bold text-muted text-uppercase mb-2 text-center" style="font-size:0.75rem; letter-spacing:0.05em;">
                            ⚡ 1-Click Login Shortcuts
                        </div>
                        <div class="row g-2 justify-content-center">
                            <div class="col-6 col-sm-3">
                                <button type="button" class="btn btn-sm w-100 text-truncate" style="border:1px solid #7c3aed; color:#7c3aed; font-size:0.74rem;" 
                                        onclick="fillDemo('admin@civictrack.gov', 'Admin@123', 'admin')">
                                    <i class="bi bi-shield-fill"></i> Admin
                                </button>
                            </div>
                            <?php if ($hasSampleOfficer): ?>
                                <div class="col-6 col-sm-3">
                                    <button type="button" class="btn btn-sm w-100 text-truncate" style="border:1px solid #0d9488; color:#0d9488; font-size:0.74rem;" 
                                            onclick="fillDemo('officer.roads@civictrack.gov', 'Officer@123', 'officer')">
                                        <i class="bi bi-person-badge"></i> Officer
                                    </button>
                                </div>
                            <?php endif; ?>
                            <?php if ($hasSampleWorker): ?>
                                <div class="col-6 col-sm-3">
                                    <button type="button" class="btn btn-sm w-100 text-truncate" style="border:1px solid #d97706; color:#d97706; font-size:0.74rem;" 
                                            onclick="fillDemo('worker.roads@civictrack.gov', 'Worker@123', 'worker')">
                                        <i class="bi bi-tools"></i> Worker
                                    </button>
                                </div>
                            <?php endif; ?>
                            <?php if ($hasSampleCitizen): ?>
                                <div class="col-6 col-sm-3">
                                    <button type="button" class="btn btn-sm btn-outline-primary w-100 text-truncate" style="font-size:0.74rem;" 
                                            onclick="fillDemo('aarav.mehta@example.com', 'Citizen@123', 'citizen')">
                                        <i class="bi bi-person-fill"></i> Citizen
                                    </button>
                                </div>
                            <?php endif; ?>
                            <?php if (!$hasSampleOfficer && !$hasSampleWorker && !$hasSampleCitizen): ?>
                                <div class="col-12 mt-2 text-center">
                                    <span class="text-muted" style="font-size:0.72rem;">
                                        Clean Mode: Demo accounts can be loaded via <a href="setup.php" class="text-primary text-decoration-none">Setup</a> or Citizens via <a href="register.php" class="text-primary text-decoration-none">Register</a>.
                                    </span>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
function selectPortal(role) {
    document.getElementById('portalInput').value = role;

    const tabs = {
        'citizen': { id: 'tab-citizen', bg: '#0d6efd', subtitle: 'Citizen Grievance Redressal Portal' },
        'officer': { id: 'tab-officer', bg: '#0d9488', subtitle: 'Department Officer Queue Desk' },
        'worker':  { id: 'tab-worker',  bg: '#d97706', subtitle: 'Field Worker Task & Resolution Desk' },
        'admin':   { id: 'tab-admin',   bg: '#7c3aed', subtitle: 'Administrator Command Console' }
    };

    for (const key in tabs) {
        const btn = document.getElementById(tabs[key].id);
        if (btn) {
            if (key === role) {
                btn.className = 'nav-link py-2 px-1 text-truncate active text-white fw-bold shadow-sm';
                btn.style.backgroundColor = tabs[key].bg;
            } else {
                btn.className = 'nav-link py-2 px-1 text-truncate bg-white text-muted border';
                btn.style.backgroundColor = '';
            }
        }
    }

    const subtitle = document.getElementById('portalHeaderSubtitle');
    if (subtitle && tabs[role]) {
        subtitle.textContent = tabs[role].subtitle;
    }

    const btnText = document.getElementById('submitBtnText');
    if (btnText) {
        btnText.textContent = 'Sign In to ' + role.charAt(0).toUpperCase() + role.slice(1) + ' Portal';
    }

    const regNotice = document.getElementById('registerNotice');
    if (regNotice) {
        if (role === 'worker' || role === 'officer' || role === 'admin') {
            regNotice.innerHTML = '<p class="small text-muted mb-0"><i class="bi bi-info-circle me-1"></i> ' + role.charAt(0).toUpperCase() + role.slice(1) + ' accounts are managed by Municipal Administration.</p>';
        } else {
            regNotice.innerHTML = '<p class="small text-muted mb-0">Don\'t have an account? <a href="register.php" class="fw-bold text-primary">Register as Citizen</a></p>';
        }
    }
}

function fillDemo(email, pass, role) {
    if (role) {
        selectPortal(role);
    }
    document.getElementById('email').value = email;
    document.getElementById('password').value = pass;
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
