<?php
/**
 * CivicTrack — Database Configuration & PDO Connection
 * Safe for local XAMPP / WAMP / LAMP setups
 */

// Optional local credentials override for team members (git-ignored)
if (file_exists(__DIR__ . '/database.local.php')) {
    require_once __DIR__ . '/database.local.php';
}

// Database credentials - support standard environment variables as well as Wasmer / cloud naming conventions
// Wasmer sets: DB_HOST, DB_PORT, DB_NAME, DB_USERNAME, DB_PASSWORD
// Render/Railway/Custom sets: DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS, DATABASE_URL
$envHost = getenv('DB_HOST') ?: (getenv('MYSQL_HOST') ?: 'localhost');
$envPort = getenv('DB_PORT') ?: (getenv('MYSQL_PORT') ?: '3306');
$envName = getenv('DB_NAME') ?: (getenv('MYSQL_DATABASE') ?: 'civictrack_db');
$envUser = getenv('DB_USERNAME') ?: (getenv('DB_USER') ?: (getenv('MYSQL_USER') ?: 'root'));
$envPass = getenv('DB_PASSWORD') !== false ? getenv('DB_PASSWORD') : (getenv('DB_PASS') !== false ? getenv('DB_PASS') : (getenv('MYSQL_PASSWORD') !== false ? getenv('MYSQL_PASSWORD') : ''));

if (!defined('DB_HOST')) define('DB_HOST', $envHost);
if (!defined('DB_PORT')) define('DB_PORT', $envPort);
if (!defined('DB_NAME')) define('DB_NAME', $envName);
if (!defined('DB_USER')) define('DB_USER', $envUser);
if (!defined('DB_PASS')) define('DB_PASS', $envPass);
if (!defined('DB_CHARSET')) define('DB_CHARSET', 'utf8mb4');

/**
 * Automatically ensures Worker role schema columns, worker_reports table,
 * and at least 1 Field Worker per active department exist on existing databases.
 * Runs once and marks completion in system_settings for zero repeated overhead.
 */
function ensureWorkerRoleSchema(PDO $pdo): void {
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        // Fast check: verify users table exists and check if migration already ran
        $tblCheck = $pdo->query("SHOW TABLES LIKE 'users'")->fetchColumn();
        if (!$tblCheck) {
            return;
        }

        $colCheck = $pdo->query("SHOW COLUMNS FROM `users` LIKE 'assigned_category_id'")->fetch();
        $wrTblCheck = $pdo->query("SHOW TABLES LIKE 'worker_reports'")->fetchColumn();

        $alreadySeeded = false;
        try {
            $sStmt = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'worker_role_seeded'");
            $sStmt->execute();
            $alreadySeeded = ($sStmt->fetchColumn() === '1');
        } catch (Exception $e) {
            $alreadySeeded = false;
        }

        if ($colCheck && $wrTblCheck && $alreadySeeded) {
            return;
        }

        // 1. Ensure users.role includes 'worker'
        try {
            $pdo->exec("ALTER TABLE `users` MODIFY COLUMN `role` ENUM('citizen', 'officer', 'worker', 'admin') NOT NULL DEFAULT 'citizen'");
        } catch (Exception $e) {}

        // 2. Ensure worker columns on users table
        if (!$pdo->query("SHOW COLUMNS FROM `users` LIKE 'assigned_area'")->fetch()) {
            $pdo->exec("ALTER TABLE `users` ADD COLUMN `assigned_area` VARCHAR(120) NULL AFTER `dept_id`");
        }
        if (!$pdo->query("SHOW COLUMNS FROM `users` LIKE 'assigned_category_id'")->fetch()) {
            $pdo->exec("ALTER TABLE `users` ADD COLUMN `assigned_category_id` INT NULL AFTER `assigned_area`");
        }
        if (!$pdo->query("SHOW COLUMNS FROM `users` LIKE 'assigned_officer_id'")->fetch()) {
            $pdo->exec("ALTER TABLE `users` ADD COLUMN `assigned_officer_id` INT NULL AFTER `assigned_category_id`");
        }

        // 3. Ensure assigned_worker_id column on complaints table
        if ($pdo->query("SHOW TABLES LIKE 'complaints'")->fetchColumn()) {
            if (!$pdo->query("SHOW COLUMNS FROM `complaints` LIKE 'assigned_worker_id'")->fetch()) {
                $pdo->exec("ALTER TABLE `complaints` ADD COLUMN `assigned_worker_id` INT NULL AFTER `assigned_officer_id`");
            }
        }

        // 4. Ensure worker_reports table exists
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `worker_reports` (
                `report_id` INT AUTO_INCREMENT PRIMARY KEY,
                `complaint_id` INT NOT NULL,
                `worker_id` INT NOT NULL,
                `officer_id` INT NULL,
                `status_reported` ENUM('In Progress', 'Resolved') NOT NULL,
                `work_summary` TEXT NOT NULL,
                `completion_photo` VARCHAR(255) NULL,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX `idx_wr_complaint` (`complaint_id`),
                INDEX `idx_wr_worker` (`worker_id`),
                INDEX `idx_wr_officer` (`officer_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // 5. Ensure at least one Field Worker exists for every active department
        $presetWorkers = [
            1 => ['name' => 'Suresh Jadhav (Roads Worker)',       'email' => 'worker.roads@civictrack.gov',      'phone' => '+91 9820551001', 'area' => 'Shivajinagar, FC Road',        'ward' => 'Ward 01 - Shivajinagar / Ghole Road'],
            2 => ['name' => 'Mahesh Kale (Sanitation Worker)',    'email' => 'worker.sanitation@civictrack.gov', 'phone' => '+91 9820551002', 'area' => 'Kothrud, Paud Road, Bavdhan',  'ward' => 'Ward 02 - Kothrud / Bavdhan'],
            3 => ['name' => 'Deepak Shinde (Electrical Worker)',  'email' => 'worker.power@civictrack.gov',      'phone' => '+91 9820551003', 'area' => 'Baner, Aundh',                 'ward' => 'Ward 03 - Aundh / Baner'],
            4 => ['name' => 'Nitin Gaikwad (Water Worker)',       'email' => 'worker.water@civictrack.gov',      'phone' => '+91 9820551004', 'area' => 'Viman Nagar, Nagar Road',      'ward' => 'Ward 05 - Viman Nagar / Nagar Road'],
            5 => ['name' => 'Santosh Pawar (Drainage Worker)',    'email' => 'worker.drainage@civictrack.gov',   'phone' => '+91 9820551005', 'area' => 'Hadapsar, Magarpatta',         'ward' => 'Ward 06 - Hadapsar / Magarpatta'],
            6 => ['name' => 'Ramesh More (Parks & Infra Worker)', 'email' => 'worker.parks@civictrack.gov',      'phone' => '+91 9820551006', 'area' => 'Swargate, Bibwewadi',          'ward' => 'Ward 08 - Swargate / Bibwewadi'],
        ];

        $workerHash = password_hash('Worker@123', PASSWORD_BCRYPT);
        $depts = $pdo->query("SELECT dept_id, dept_name, dept_code FROM departments WHERE is_active = 1 ORDER BY dept_id ASC")->fetchAll();

        foreach ($depts as $dept) {
            $dId = (int)$dept['dept_id'];
            $hasWorker = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role = 'worker' AND dept_id = ?");
            $hasWorker->execute([$dId]);
            if ((int)$hasWorker->fetchColumn() > 0) {
                continue;
            }

            // Find first active category for this department
            $cStmt = $pdo->prepare("SELECT category_id FROM complaint_categories WHERE dept_id = ? AND is_active = 1 ORDER BY category_id ASC LIMIT 1");
            $cStmt->execute([$dId]);
            $catId = $cStmt->fetchColumn();
            $catId = $catId ? (int)$catId : null;

            // Find supervising officer for this department
            $oStmt = $pdo->prepare("SELECT user_id FROM users WHERE role = 'officer' AND dept_id = ? AND status = 'active' ORDER BY user_id ASC LIMIT 1");
            $oStmt->execute([$dId]);
            $offId = $oStmt->fetchColumn();
            $offId = $offId ? (int)$offId : null;

            if (isset($presetWorkers[$dId])) {
                $w = $presetWorkers[$dId];
            } else {
                $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '', (string)$dept['dept_code'])) ?: ('dept' . $dId);
                $w = [
                    'name'  => $dept['dept_name'] . ' Field Worker',
                    'email' => "worker.{$slug}@civictrack.gov",
                    'phone' => '+91 98205510' . str_pad((string)$dId, 2, '0', STR_PAD_LEFT),
                    'area'  => 'City Center, Main Ward',
                    'ward'  => 'City Center'
                ];
            }

            // Avoid duplicate email collision
            $eChk = $pdo->prepare("SELECT COUNT(*) FROM users WHERE email = ?");
            $eChk->execute([$w['email']]);
            if ((int)$eChk->fetchColumn() === 0) {
                $ins = $pdo->prepare("
                    INSERT INTO users (name, email, phone, password, role, dept_id, assigned_area, assigned_category_id, assigned_officer_id, status, ward)
                    VALUES (?, ?, ?, ?, 'worker', ?, ?, ?, ?, 'active', ?)
                ");
                $ins->execute([$w['name'], $w['email'], $w['phone'], $workerHash, $dId, $w['area'], $catId, $offId, $w['ward']]);
            }
        }

        // Mark seeded in system_settings so we don't re-run on every request
        try {
            $pdo->exec("
                INSERT INTO system_settings (setting_key, setting_value, description)
                VALUES ('worker_role_seeded', '1', 'Worker role schema & default department workers initialized')
                ON DUPLICATE KEY UPDATE setting_value = '1'
            ");
        } catch (Exception $e) {}
    } catch (Exception $e) {
        error_log('ensureWorkerRoleSchema error: ' . $e->getMessage());
    }
}

/**
 * Returns a shared PDO database connection instance.
 *
 * @return PDO
 * @throws PDOException
 */
function getDbConnection(): PDO {
    static $pdo = null;

    if ($pdo === null) {
        $dsn = "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_TIMEOUT            => 5
        ];

        // Ensure charset encoding on connection
        if (defined('Pdo\Mysql::ATTR_INIT_COMMAND')) {
            $options[\Pdo\Mysql::ATTR_INIT_COMMAND] = "SET NAMES " . DB_CHARSET;
        } elseif (defined('PDO::MYSQL_ATTR_INIT_COMMAND')) {
            $options[PDO::MYSQL_ATTR_INIT_COMMAND] = "SET NAMES " . DB_CHARSET;
        }

        try {
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
            ensureWorkerRoleSchema($pdo);
        } catch (PDOException $e) {
            // Log full exception error internally for server debugging; NEVER expose DB_PASS or credentials to the browser
            error_log("Database connection error: " . $e->getMessage());

            // If the database does not exist, hint the user to run setup.php
            if (strpos($e->getMessage(), 'Unknown database') !== false) {
                http_response_code(500);
                die("
                <div style='font-family:sans-serif; max-width:600px; margin:50px auto; padding:25px; border:1px solid #fed7aa; border-radius:12px; background:#fffbeb;'>
                    <h2 style='color:#c2410c; margin-top:0;'>⚠️ Database Not Found</h2>
                    <p>The database <strong>" . htmlspecialchars(DB_NAME, ENT_QUOTES, 'UTF-8') . "</strong> was not found on host <code>" . htmlspecialchars(DB_HOST, ENT_QUOTES, 'UTF-8') . "</code>.</p>
                    <p>Please run the automatic installer or import your schema:</p>
                    <a href='setup.php' style='display:inline-block; background:#0284c7; color:#fff; text-decoration:none; padding:10px 18px; border-radius:6px; font-weight:600;'>🚀 Run CivicTrack Setup Installer</a>
                </div>
                ");
            }

            http_response_code(500);
            die("
            <div style='font-family:sans-serif; max-width:600px; margin:50px auto; padding:25px; border:1px solid #fca5a5; border-radius:12px; background:#fef2f2;'>
                <h2 style='color:#dc2626; margin-top:0;'>❌ Database Connection Failed</h2>
                <p>Could not connect to the database server at <code>" . htmlspecialchars(DB_HOST . ':' . DB_PORT, ENT_QUOTES, 'UTF-8') . "</code> as user <code>" . htmlspecialchars(DB_USER, ENT_QUOTES, 'UTF-8') . "</code>.</p>
                <p><strong>Troubleshooting:</strong></p>
                <ul>
                    <li>If deploying on Wasmer / Cloud: Verify environment variables (<code>DB_HOST</code>, <code>DB_PORT</code>, <code>DB_NAME</code>, <code>DB_USERNAME</code> / <code>DB_USER</code>, <code>DB_PASSWORD</code>).</li>
                    <li>If running locally: Ensure MySQL is running and credentials match in <code>config/database.php</code> or <code>config/database.local.php</code>.</li>
                </ul>
            </div>
            ");
        }
    }

    return $pdo;
}
