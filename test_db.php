<?php
/**
 * CivicTrack — Database Connection Diagnostic & Test Script
 * Use this to verify connection to Wasmer or any cloud/local MySQL database.
 * Does not expose passwords in browser output.
 */

// Enable error reporting for diagnostics
error_reporting(E_ALL);
ini_set('display_errors', '1');

require_once __DIR__ . '/config/database.php';

$testResults = [
    'env_host'     => DB_HOST,
    'env_port'     => DB_PORT,
    'env_name'     => DB_NAME,
    'env_user'     => DB_USER,
    'has_password' => (!empty(DB_PASS) || DB_PASS === '0') ? 'Yes (configured)' : 'No (empty)',
    'charset'      => DB_CHARSET,
    'connected'    => false,
    'error'        => null,
    'server_info'  => null,
    'tables_found' => []
];

try {
    $pdo = getDbConnection();
    $testResults['connected'] = true;
    $testResults['server_info'] = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);

    // List existing tables
    $stmt = $pdo->query("SHOW TABLES");
    $testResults['tables_found'] = $stmt->fetchAll(PDO::FETCH_COLUMN);

} catch (Throwable $e) {
    $testResults['connected'] = false;
    $testResults['error'] = $e->getMessage();
}

$isCli = (php_sapi_name() === 'cli');

if ($isCli) {
    echo "========================================\n";
    echo " CivicTrack Database Connection Test\n";
    echo "========================================\n";
    echo "Host:     " . $testResults['env_host'] . ":" . $testResults['env_port'] . "\n";
    echo "Database: " . $testResults['env_name'] . "\n";
    echo "User:     " . $testResults['env_user'] . "\n";
    echo "Password: " . $testResults['has_password'] . "\n";
    echo "Status:   " . ($testResults['connected'] ? "SUCCESS" : "FAILED") . "\n";
    if ($testResults['connected']) {
        echo "Server:   " . $testResults['server_info'] . "\n";
        echo "Tables (" . count($testResults['tables_found']) . "): " . implode(', ', $testResults['tables_found']) . "\n";
    } else {
        echo "Error:    " . $testResults['error'] . "\n";
    }
    echo "========================================\n";
    exit($testResults['connected'] ? 0 : 1);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>CivicTrack — DB Connection Test</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light py-5">
    <div class="container" style="max-width: 680px;">
        <div class="card shadow-sm border-0 rounded-4 overflow-hidden">
            <div class="card-header <?= $testResults['connected'] ? 'bg-success' : 'bg-danger' ?> text-white p-4 text-center">
                <h4 class="mb-1 fw-bold"><?= $testResults['connected'] ? '✅ Database Connected Successfully' : '❌ Database Connection Failed' ?></h4>
                <p class="mb-0 small opacity-75">CivicTrack Diagnostic Tool</p>
            </div>
            <div class="card-body p-4">
                <h6 class="fw-bold mb-3 text-secondary text-uppercase small">Active Configuration</h6>
                <table class="table table-sm table-bordered">
                    <tbody>
                        <tr><th class="w-25 bg-light">Host</th><td><code><?= htmlspecialchars($testResults['env_host']) ?></code></td></tr>
                        <tr><th class="bg-light">Port</th><td><code><?= htmlspecialchars($testResults['env_port']) ?></code></td></tr>
                        <tr><th class="bg-light">Database</th><td><code><?= htmlspecialchars($testResults['env_name']) ?></code></td></tr>
                        <tr><th class="bg-light">Username</th><td><code><?= htmlspecialchars($testResults['env_user']) ?></code></td></tr>
                        <tr><th class="bg-light">Password Set</th><td><span class="badge <?= ($testResults['has_password'] === 'Yes (configured)') ? 'bg-success' : 'bg-warning text-dark' ?>"><?= $testResults['has_password'] ?></span></td></tr>
                        <tr><th class="bg-light">Charset</th><td><code><?= htmlspecialchars($testResults['charset']) ?></code></td></tr>
                    </tbody>
                </table>

                <?php if ($testResults['connected']): ?>
                    <div class="alert alert-success mt-3 mb-3">
                        <strong>Server Version:</strong> <?= htmlspecialchars((string)$testResults['server_info']) ?><br>
                        <strong>Tables in Database:</strong> <?= count($testResults['tables_found']) ?>
                    </div>
                    <?php if (!empty($testResults['tables_found'])): ?>
                        <div class="p-3 bg-light rounded-3 small">
                            <strong>Found Tables:</strong><br>
                            <code><?= htmlspecialchars(implode(', ', $testResults['tables_found'])) ?></code>
                        </div>
                    <?php else: ?>
                        <div class="alert alert-warning small mb-0">
                            No tables found in database. Visit <a href="setup.php" class="alert-link fw-bold">setup.php</a> to run the 1-click database installer.
                        </div>
                    <?php endif; ?>
                <?php else: ?>
                    <div class="alert alert-danger mt-3">
                        <h6 class="fw-bold mb-1">Error Message:</h6>
                        <pre class="mb-0 small text-wrap"><?= htmlspecialchars((string)$testResults['error']) ?></pre>
                    </div>
                <?php endif; ?>

                <div class="d-flex justify-content-between mt-4">
                    <a href="index.php" class="btn btn-outline-secondary btn-sm">← Back to App</a>
                    <a href="setup.php" class="btn btn-primary btn-sm">Go to Setup Installer →</a>
                </div>
            </div>
        </div>
    </div>
</body>
</html>
