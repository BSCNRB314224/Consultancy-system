<?php
require_once 'db.php';

try {
    // Clear existing tables to prevent duplicates during testing
    $pdo->exec("SET FOREIGN_KEY_CHECKS = 0;");
    $pdo->exec("TRUNCATE TABLE consultant_profiles;");
    $pdo->exec("TRUNCATE TABLE users;");
    $pdo->exec("SET FOREIGN_KEY_CHECKS = 1;");

    echo "Truncated tables users and consultant_profiles.\n";

    // Begin transaction for data insertion
    $pdo->beginTransaction();

    // Sample consultant users
    $consultants = [
        [
            'name' => 'Dr. Elizabeth',
            'email' => 'elizabeth@example.com',
            'password' => password_hash('password123', PASSWORD_BCRYPT),
            'role' => 'consultant',
            'profile' => [
                'specialization' => 'Trauma & Grief Support',
                'credentials_path' => 'credentials/elizabeth_cert.pdf',
                'is_verified' => 1,
                'hourly_rate' => 3500.00,
                'rating' => 4.90
            ]
        ],
        [
            'name' => 'Marcus',
            'email' => 'marcus@example.com',
            'password' => password_hash('password123', PASSWORD_BCRYPT),
            'role' => 'consultant',
            'profile' => [
                'specialization' => 'Anxiety & Stress Management',
                'credentials_path' => 'credentials/marcus_cert.pdf',
                'is_verified' => 1,
                'hourly_rate' => 2800.00,
                'rating' => 4.85
            ]
        ],
        [
            'name' => 'Grace',
            'email' => 'grace@example.com',
            'password' => password_hash('password123', PASSWORD_BCRYPT),
            'role' => 'consultant',
            'profile' => [
                'specialization' => 'Relationship & Family Counseling',
                'credentials_path' => 'credentials/grace_cert.pdf',
                'is_verified' => 1,
                'hourly_rate' => 4000.00,
                'rating' => 4.95
            ]
        ],
        [
            'name' => 'David',
            'email' => 'david@example.com',
            'password' => password_hash('password123', PASSWORD_BCRYPT),
            'role' => 'consultant',
            'profile' => [
                'specialization' => 'Career Transition & Burnout',
                'credentials_path' => 'credentials/david_cert.pdf',
                'is_verified' => 1,
                'hourly_rate' => 3000.00,
                'rating' => 4.75
            ]
        ],
        [
            'name' => 'Sarah',
            'email' => 'sarah@example.com',
            'password' => password_hash('password123', PASSWORD_BCRYPT),
            'role' => 'consultant',
            'profile' => [
                'specialization' => 'Depression & Self-Esteem Support',
                'credentials_path' => 'credentials/sarah_cert.pdf',
                'is_verified' => 1,
                'hourly_rate' => 3200.00,
                'rating' => 4.90
            ]
        ],
        [
            'name' => 'Dr. James',
            'email' => 'james@example.com',
            'password' => password_hash('password123', PASSWORD_BCRYPT),
            'role' => 'consultant',
            'profile' => [
                'specialization' => 'Addiction & Recovery Counseling',
                'credentials_path' => 'credentials/james_cert.pdf',
                'is_verified' => 1,
                'hourly_rate' => 3800.00,
                'rating' => 4.80
            ]
        ]
    ];

    $userStmt = $pdo->prepare("INSERT INTO users (name, email, password, role) VALUES (?, ?, ?, ?)");
    $profileStmt = $pdo->prepare("INSERT INTO consultant_profiles (user_id, specialization, credentials_path, is_verified, hourly_rate, rating) VALUES (?, ?, ?, ?, ?, ?)");

    foreach ($consultants as $c) {
        // Insert User
        $userStmt->execute([$c['name'], $c['email'], $c['password'], $c['role']]);
        $userId = $pdo->lastInsertId();

        // Insert Profile
        $p = $c['profile'];
        $profileStmt->execute([
            $userId,
            $p['specialization'],
            $p['credentials_path'],
            $p['is_verified'],
            $p['hourly_rate'],
            $p['rating']
        ]);
        echo "Seeded consultant: {$c['name']} (ID: $userId)\n";
    }

    $pdo->commit();
    echo "Successfully seeded database without errors!\n";
} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo "Seeding failed: " . $e->getMessage() . "\n";
}
