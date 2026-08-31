<?php
require_once 'db.php';
try {
    $userColumns = $pdo->query("DESCRIBE users")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('phone', $userColumns, true)) {
        $pdo->exec("ALTER TABLE users ADD COLUMN phone VARCHAR(30) DEFAULT NULL AFTER email");
        echo "Added phone column.\n";
    } else {
        echo "phone column already exists.\n";
    }

    // Add brief_note column if not exists
    $columns = $pdo->query("DESCRIBE appointments")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('brief_note', $columns)) {
        $pdo->exec("ALTER TABLE appointments ADD COLUMN brief_note VARCHAR(255) DEFAULT NULL");
        echo "Added brief_note column.\n";
    } else {
        echo "brief_note column already exists.\n";
    }
    
    // Modify payment_status enum
    $pdo->exec("ALTER TABLE appointments MODIFY COLUMN payment_status ENUM('pending', 'paid', 'declined') DEFAULT 'pending'");
    echo "Modified payment_status enum to include 'declined'.\n";

    $indexes = $pdo->query("SHOW INDEX FROM appointments WHERE Key_name = 'unique_consultant_slot'")->fetchAll();
    if (!$indexes) {
        $pdo->exec("ALTER TABLE appointments ADD UNIQUE KEY unique_consultant_slot (consultant_id, appointment_date, appointment_time)");
        echo "Added unique consultant slot constraint.\n";
    } else {
        echo "Unique consultant slot constraint already exists.\n";
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS audit_blocks (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        previous_hash CHAR(64) NOT NULL,
        block_hash CHAR(64) NOT NULL UNIQUE,
        actor_id INT NULL,
        actor_role VARCHAR(30) NOT NULL,
        action VARCHAR(80) NOT NULL,
        entity VARCHAR(80) NOT NULL,
        entity_id INT NULL,
        details JSON NOT NULL,
        created_at DATETIME(6) NOT NULL,
        INDEX idx_audit_created_at (created_at),
        FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL
    )");
    echo "Audit blockchain table is ready.\n";
    
} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
