<?php
require_once 'db.php';
try {
    $userCount = $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
    $consultantCount = $pdo->query("SELECT COUNT(*) FROM consultant_profiles")->fetchColumn();
    echo "Users: $userCount\n";
    echo "Consultants: $consultantCount\n";
    if ($consultantCount > 0) {
        $consultants = $pdo->query("SELECT cp.*, u.name, u.email FROM consultant_profiles cp JOIN users u ON cp.user_id = u.id LIMIT 5")->fetchAll();
        print_r($consultants);
    }
} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
