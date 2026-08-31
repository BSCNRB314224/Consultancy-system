<?php
session_start();
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.php");
    exit;
}
require_once 'db.php';

$error_message = null;
$bookings = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'add_consultant') {
            $name = trim($_POST['name'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $password = $_POST['password'] ?? '';
            $specialization = trim($_POST['specialization'] ?? '');
            $hourlyRate = filter_input(INPUT_POST, 'hourly_rate', FILTER_VALIDATE_FLOAT);
            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '' || $specialization === '' || $hourlyRate === false || $hourlyRate < 0) {
                throw new RuntimeException('Provide a name, valid email, password, specialization, and non-negative service cost.');
            }
            $pdo->beginTransaction();
            $userStmt = $pdo->prepare("INSERT INTO users (name, email, password, role) VALUES (?, ?, ?, 'consultant')");
            $userStmt->execute([$name, $email, password_hash($password, PASSWORD_BCRYPT)]);
            $profileStmt = $pdo->prepare("INSERT INTO consultant_profiles (user_id, specialization, is_verified, hourly_rate) VALUES (?, ?, 1, ?)");
            $consultantId = (int)$pdo->lastInsertId();
            $profileStmt->execute([$consultantId, $specialization, $hourlyRate]);
            audit_event($pdo, 'consultant_added', 'consultant', $consultantId, ['name' => $name, 'specialization' => $specialization, 'hourly_rate' => $hourlyRate]);
            $pdo->commit();
            $_SESSION['toast'] = ['type' => 'success', 'title' => 'Consultant Added', 'message' => "$name is now available to clients."];
        } elseif ($action === 'update_consultant_rate') {
            $consultantId = filter_input(INPUT_POST, 'consultant_id', FILTER_VALIDATE_INT);
            $hourlyRate = filter_input(INPUT_POST, 'hourly_rate', FILTER_VALIDATE_FLOAT);
            if (!$consultantId || $hourlyRate === false || $hourlyRate < 0) {
                throw new RuntimeException('Provide a valid service cost.');
            }
            $rateStmt = $pdo->prepare("UPDATE consultant_profiles cp JOIN users u ON u.id = cp.user_id SET cp.hourly_rate = ? WHERE cp.user_id = ? AND u.role = 'consultant'");
            $rateStmt->execute([$hourlyRate, $consultantId]);
            audit_event($pdo, 'consultant_rate_updated', 'consultant_profile', $consultantId, ['hourly_rate' => $hourlyRate]);
            $_SESSION['toast'] = ['type' => 'success', 'title' => 'Service Cost Updated', 'message' => 'The consultant service cost has been updated.'];
        } elseif ($action === 'delete_consultant') {
            $consultantId = filter_input(INPUT_POST, 'consultant_id', FILTER_VALIDATE_INT);
            if (!$consultantId) {
                throw new RuntimeException('Invalid consultant selected.');
            }
            $deleteStmt = $pdo->prepare("DELETE FROM users WHERE id = ? AND role = 'consultant'");
            $deleteStmt->execute([$consultantId]);
            audit_event($pdo, 'consultant_removed', 'consultant', $consultantId);
            $_SESSION['toast'] = ['type' => 'success', 'title' => 'Consultant Removed', 'message' => 'The consultant is no longer listed.'];
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION['toast'] = ['type' => 'error', 'title' => 'Request Failed', 'message' => $e->getMessage()];
    }
    header('Location: admin_dashboard.php');
    exit;
}

$consultants = [];
$auditBlocks = [];
$auditChainValid = true;
try {
    $consultantStmt = $pdo->query("SELECT u.id, u.name, u.email, cp.specialization, cp.hourly_rate FROM users u JOIN consultant_profiles cp ON cp.user_id = u.id WHERE u.role = 'consultant' ORDER BY u.name");
    $consultants = $consultantStmt->fetchAll();
} catch (Exception $e) {
    $error_message = "Could not retrieve consultants: " . $e->getMessage();
}

try {
    $auditStmt = $pdo->query("SELECT id, previous_hash, block_hash, actor_role, action, entity, entity_id, created_at FROM audit_blocks ORDER BY id DESC LIMIT 25");
    $auditBlocks = $auditStmt->fetchAll();
    $chainStmt = $pdo->query("SELECT previous_hash, block_hash, actor_id, actor_role, action, entity, entity_id, details, created_at FROM audit_blocks ORDER BY id ASC");
    $expectedPrevious = str_repeat('0', 64);
    foreach ($chainStmt as $block) {
        $payload = json_decode($block['details'], true);
        $recalculated = hash('sha256', $block['details']);
        if (!$payload || $block['previous_hash'] !== $expectedPrevious || $recalculated !== $block['block_hash']) {
            $auditChainValid = false;
            break;
        }
        $expectedPrevious = $block['block_hash'];
    }
} catch (Exception $e) {
    $auditChainValid = false;
}

try {
    // Write a secure SQL query to fetch all records from the appointments (bookings) table.
    // Inner join on users table for both clients and consultants/doctors.
    // Order the results by the booking date in ascending order so upcoming sessions appear first.
    // Use SQL CASE statement to mark pending appointments in the past as 'Expired'
    $nowStr = (new DateTime())->format('Y-m-d H:i:s');
    $stmt = $pdo->prepare("
        SELECT 
            a.id,
            a.appointment_date,
            a.appointment_time,
            a.payment_status,
            CASE 
                WHEN a.payment_status = 'pending' AND TIMESTAMP(a.appointment_date, a.appointment_time) < :now THEN 'Expired'
                ELSE a.payment_status
            END AS display_status,
            a.brief_note,
            c.name AS client_name,
            c.phone AS client_phone,
            c.email AS client_email,
            con.name AS consultant_name
        FROM appointments a
        INNER JOIN users c ON a.client_id = c.id
        INNER JOIN users con ON a.consultant_id = con.id
        ORDER BY a.appointment_date ASC, a.appointment_time ASC
    ");
    $stmt->execute(['now' => $nowStr]);
    $bookings = $stmt->fetchAll();
} catch (Exception $e) {
    $error_message = "Could not retrieve session bookings: " . $e->getMessage();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Amani Therapy Services - Administrator Dashboard</title>
    
    <!-- Google Fonts for premium, soft, and highly readable typography -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700&family=Playfair+Display:ital,wght@0,400;0,600;1,400&display=swap" rel="stylesheet">
    
    <style>
        :root {
            /* Calm Sage and Soft Earth tones matching dashboard.php */
            --bg-primary: #F7F9F6;
            --bg-surface: #FFFFFF;
            --text-primary: #2B3D34;
            --text-secondary: #5F7466;
            --accent-primary: #4A6E58;
            --accent-hover: #3B5846;
            --accent-light: #EBF2EC;
            --border-color: #E2E9E4;
            
            /* Action Button Colors */
            --color-approve: #2E7D32;
            --color-approve-bg: #E8F5E9;
            --color-decline: #C62828;
            --color-decline-bg: #FFEBEE;
            
            /* Soft and Gentle Shadows */
            --shadow-soft: 0 8px 30px rgba(74, 110, 88, 0.04);
            --shadow-medium: 0 12px 40px rgba(74, 110, 88, 0.08);
            --transition-smooth: all 0.3s cubic-bezier(0.25, 0.8, 0.25, 1);
            
            --font-sans: 'Outfit', sans-serif;
            --font-serif: 'Playfair Display', Georgia, serif;
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            font-family: var(--font-sans);
            background-color: var(--bg-primary);
            color: var(--text-primary);
            line-height: 1.6;
            -webkit-font-smoothing: antialiased;
        }

        /* Banner Notification */
        .banner-alert {
            background-color: #EBF5EF;
            border-bottom: 1px solid #D6E8DC;
            color: #2F593F;
            padding: 12px 24px;
            text-align: center;
            font-size: 0.95rem;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            animation: fadeInDown 0.6s ease;
        }

        .banner-alert.error {
            background-color: #FDF2F2;
            border-bottom: 1px solid #FDE2E2;
            color: #9B1C1C;
        }

        /* Navigation Header */
        header.dashboard-header {
            background-color: var(--bg-surface);
            box-shadow: var(--shadow-soft);
            border-bottom: 1px solid var(--border-color);
            position: sticky;
            top: 0;
            z-index: 100;
        }

        .header-container {
            max-width: 1200px;
            margin: 0 auto;
            padding: 16px 24px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .logo-section {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .logo-icon {
            width: 36px;
            height: 36px;
            background: linear-gradient(135deg, #7CA190 0%, #4A6E58 100%);
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-weight: bold;
        }

        .logo-text {
            font-family: var(--font-sans);
            font-weight: 600;
            font-size: 1.25rem;
            letter-spacing: -0.5px;
            color: var(--text-primary);
        }

        .admin-tag {
            background-color: var(--accent-light);
            color: var(--accent-primary);
            font-size: 0.75rem;
            font-weight: 600;
            padding: 4px 10px;
            border-radius: 12px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        /* Main Workspace */
        main {
            max-width: 1200px;
            margin: 0 auto;
            padding: 40px 24px;
        }

        /* Page Title & Back link */
        .page-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 30px;
        }

        .page-title {
            font-family: var(--font-serif);
            font-size: 2rem;
            font-weight: 500;
        }

        .btn-back {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            color: var(--accent-primary);
            text-decoration: none;
            font-weight: 500;
            font-size: 0.95rem;
            transition: var(--transition-smooth);
        }

        .btn-back:hover {
            color: var(--accent-hover);
            transform: translateX(-2px);
        }

        /* Container Card */
        .admin-card {
            background-color: var(--bg-surface);
            border-radius: 24px;
            padding: 32px;
            box-shadow: var(--shadow-soft);
            border: 1px solid var(--border-color);
            animation: fadeInUp 0.6s ease;
        }

        /* Table Container and Responsive Table */
        .table-responsive {
            width: 100%;
            overflow-x: auto;
            border-radius: 16px;
            border: 1px solid var(--border-color);
            background-color: var(--bg-surface);
        }

        table.admin-table {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
            font-size: 0.95rem;
        }

        table.admin-table th {
            background-color: #FAFBF9;
            color: var(--text-secondary);
            font-weight: 600;
            text-transform: uppercase;
            font-size: 0.75rem;
            letter-spacing: 0.5px;
            padding: 16px 20px;
            border-bottom: 1px solid var(--border-color);
        }

        table.admin-table td {
            padding: 18px 20px;
            border-bottom: 1px solid var(--border-color);
            color: var(--text-primary);
            vertical-align: middle;
        }

        table.admin-table tbody tr:last-child td {
            border-bottom: none;
        }

        table.admin-table tbody tr {
            transition: var(--transition-smooth);
        }

        table.admin-table tbody tr:hover {
            background-color: #FAFBF9;
        }

        /* Text details in table */
        .client-name-cell {
            font-weight: 600;
        }

        .consultant-name-cell {
            font-weight: 500;
            color: var(--accent-primary);
        }

        .date-time-cell {
            display: flex;
            flex-direction: column;
            gap: 2px;
        }

        .date-text {
            font-weight: 600;
        }

        .time-text {
            font-size: 0.85rem;
            color: var(--text-secondary);
        }

        .note-cell {
            max-width: 250px;
            font-size: 0.9rem;
            color: var(--text-secondary);
            white-space: normal;
            word-wrap: break-word;
        }

        .empty-note {
            font-style: italic;
            opacity: 0.6;
        }

        /* Pill / Badge Styling (Exact matches from dashboard.php) */
        .status-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background-color: #FFF4E5;
            color: #B06000;
            font-size: 0.8rem;
            font-weight: 600;
            padding: 6px 12px;
            border-radius: 20px;
            white-space: nowrap;
        }

        .status-badge.confirmed {
            background-color: #E6F4EA;
            color: #137333;
        }

        .status-badge.declined {
            background-color: #FDF2F2;
            color: #9B1C1C;
        }

        .status-badge.expired {
            background-color: #F1F3F1;
            color: #7A8D80;
        }

        /* Action Buttons */
        .actions-wrapper {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .btn-action {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 34px;
            height: 34px;
            border-radius: 10px;
            border: none;
            cursor: pointer;
            transition: var(--transition-smooth);
            text-decoration: none;
            font-size: 0.95rem;
            font-weight: bold;
        }

        .btn-action.approve {
            background-color: var(--color-approve-bg);
            color: var(--color-approve);
        }

        .btn-action.approve:hover {
            background-color: var(--color-approve);
            color: white;
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(46, 125, 50, 0.2);
        }

        .btn-action.decline {
            background-color: var(--color-decline-bg);
            color: var(--color-decline);
        }

        .btn-action.decline:hover {
            background-color: var(--color-decline);
            color: white;
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(198, 40, 40, 0.2);
        }

        /* Empty state */
        .no-bookings {
            text-align: center;
            padding: 40px 20px;
            color: var(--text-secondary);
            font-style: italic;
        }

        /* Toast Notifications */
        .toast-notification {
            position: fixed;
            bottom: 30px;
            right: 30px;
            background-color: #FFFFFF;
            border-left: 6px solid var(--accent-primary);
            border-radius: 16px;
            box-shadow: 0 10px 40px rgba(0, 0, 0, 0.08);
            padding: 20px 24px;
            max-width: 450px;
            z-index: 2000;
            display: flex;
            gap: 16px;
            align-items: flex-start;
            animation: slideInRight 0.5s cubic-bezier(0.25, 0.8, 0.25, 1);
        }

        .toast-icon {
            width: 28px;
            height: 28px;
            background-color: var(--accent-light);
            color: var(--accent-primary);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            font-weight: bold;
        }

        .toast-body h5 {
            font-size: 1rem;
            font-weight: 600;
            margin-bottom: 4px;
            color: var(--text-primary);
        }

        .toast-body p {
            font-size: 0.9rem;
            color: var(--text-secondary);
            line-height: 1.4;
        }

        .toast-close {
            background: none;
            border: none;
            color: var(--text-secondary);
            font-size: 1.1rem;
            cursor: pointer;
            margin-left: auto;
        }

        /* Animations */
        @keyframes fadeInDown {
            from { opacity: 0; transform: translateY(-10px); }
            to { opacity: 1; transform: translateY(0); }
        }

        @keyframes fadeInUp {
            from { opacity: 0; transform: translateY(20px); }
            to { opacity: 1; transform: translateY(0); }
        }

        @keyframes slideInRight {
            from { opacity: 0; transform: translateX(40px); }
            to { opacity: 1; transform: translateX(0); }
        }
    </style>
</head>
<body>

    <!-- Alert Banner -->
    <?php if ($error_message): ?>
        <div class="banner-alert error">
            <svg width="20" height="20" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7 4a1 1 0 11-2 0 1 1 0 012 0zm-1-9a1 1 0 00-1 1v4a1 1 0 102 0V6a1 1 0 00-1-1z" clip-rule="evenodd"></path></svg>
            <span><?= htmlspecialchars($error_message) ?></span>
        </div>
    <?php endif; ?>

    <!-- Navigation Header -->
    <header class="dashboard-header">
        <div class="header-container">
            <div class="logo-section">
                <span class="logo-text">Amani Therapy Services</span>
            </div>
            <div>
                <span class="admin-tag">Admin Access</span>
            </div>
        </div>
    </header>

    <!-- Main Workspace -->
    <main>
        <div class="page-header">
            <h1 class="page-title">Session Booking Panel</h1>
            <a href="dashboard.php" class="btn-back">
                <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                    <line x1="19" y1="12" x2="5" y2="12"></line>
                    <polyline points="12 19 5 12 12 5"></polyline>
                </svg>
                Client Dashboard
            </a>
        </div>

        <section class="admin-card">
            <h2 style="margin-bottom: 18px;">Manage Consultants</h2>
            <form method="POST" style="display:grid;grid-template-columns:repeat(3,minmax(220px,1fr));gap:16px;margin-bottom:28px;padding:20px;background:#FAFBF9;border:1px solid var(--border-color);border-radius:16px;">
                <input type="hidden" name="action" value="add_consultant">
                <input class="form-control" name="name" placeholder="Full name" style="min-height:48px;" required>
                <input class="form-control" type="email" name="email" placeholder="Email" style="min-height:48px;" required>
                <input class="form-control" name="password" placeholder="Temporary password" style="min-height:48px;" required>
                <input class="form-control" name="specialization" placeholder="Specialization" style="min-height:48px;" required>
                <input class="form-control" type="number" name="hourly_rate" min="0" step="0.01" placeholder="Cost (KES)" style="min-height:48px;" required>
                <button class="btn-submit" type="submit" style="margin:0;min-height:48px;">Add Consultant</button>
            </form>
            <div class="table-responsive">
                <table class="admin-table">
                    <thead>
                        <tr>
                            <th>Consultant Name</th>
                            <th>Area of Specialization</th>
                            <th>Cost</th>
                            <th style="width: 100px;">Remove</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($consultants)): ?>
                            <tr>
                                <td colspan="4"><div class="no-bookings">No consultants have been added yet.</div></td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($consultants as $consultant): ?>
                                <tr>
                                    <td class="consultant-name-cell"><?= htmlspecialchars($consultant['name']) ?></td>
                                    <td><?= htmlspecialchars($consultant['specialization']) ?></td>
                                    <td>KES <?= number_format((float)$consultant['hourly_rate'], 2) ?></td>
                                    <td>
                                        <form method="POST" onsubmit="return confirm('Remove this consultant?');">
                                            <input type="hidden" name="action" value="delete_consultant">
                                            <input type="hidden" name="consultant_id" value="<?= (int)$consultant['id'] ?>">
                                            <button class="btn-action decline" type="submit" title="Remove consultant">✕</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="admin-card">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:16px;margin-bottom:18px;flex-wrap:wrap;">
                <div>
                    <h2>Project Change Ledger</h2>
                    <p style="color:var(--text-secondary);margin-top:4px;">Chained audit blocks record important project changes.</p>
                </div>
            </div>
            <div class="table-responsive">
                <table class="admin-table">
                    <thead>
                        <tr><th>Time</th><th>Actor</th><th>Action</th><th>Entity</th><th>Block Hash</th></tr>
                    </thead>
                    <tbody>
                        <?php if (empty($auditBlocks)): ?>
                            <tr><td colspan="5"><div class="no-bookings">No tracked changes yet.</div></td></tr>
                        <?php else: ?>
                            <?php foreach ($auditBlocks as $block): ?>
                                <tr>
                                    <td><?= htmlspecialchars($block['created_at']) ?></td>
                                    <td><?= htmlspecialchars($block['actor_role']) ?></td>
                                    <td><?= htmlspecialchars($block['action']) ?></td>
                                    <td><?= htmlspecialchars($block['entity']) ?> #<?= (int)$block['entity_id'] ?></td>
                                    <td style="font-family:monospace;font-size:.75rem;word-break:break-all;"><?= htmlspecialchars(substr($block['block_hash'], 0, 16)) ?>...</td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="admin-card">
            <h2 style="margin-bottom: 18px;">Processed and Pending Bookings</h2>
            <div class="table-responsive">
                <table class="admin-table">
                    <thead>
                        <tr>
                            <th>Client Name</th>
                            <th>Contact</th>
                            <th>Consultant Name</th>
                            <th>Preferred Date & Time</th>
                            <th>Brief Note</th>
                            <th>Status</th>
                            <th style="width: 100px;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($bookings)): ?>
                            <tr>
                                <td colspan="7">
                                    <div class="no-bookings">
                                        No session bookings found in the database.
                                    </div>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($bookings as $b): ?>
                                <?php 
                                    // Format Date
                                    $dt = DateTime::createFromFormat('Y-m-d', $b['appointment_date']);
                                    $dateFormatted = $dt ? $dt->format('d M Y') : $b['appointment_date'];
                                    
                                    // Format Time
                                    $timeObj = DateTime::createFromFormat('H:i:s', $b['appointment_time']);
                                    if (!$timeObj) {
                                        $timeObj = DateTime::createFromFormat('H:i', $b['appointment_time']);
                                    }
                                    $timeFormatted = $timeObj ? $timeObj->format('h:i A') : $b['appointment_time'];
                                ?>
                                <tr>
                                    <td class="client-name-cell">
                                        <?= htmlspecialchars($b['client_name']) ?>
                                    </td>
                                    <td>
                                        <?= htmlspecialchars($b['client_phone'] ?: 'Not provided') ?><br>
                                        <small><?= htmlspecialchars($b['client_email']) ?></small>
                                    </td>
                                    <td class="consultant-name-cell">
                                        <?= htmlspecialchars($b['consultant_name']) ?>
                                    </td>
                                    <td>
                                        <div class="date-time-cell">
                                            <span class="date-text"><?= htmlspecialchars($dateFormatted) ?></span>
                                            <span class="time-text"><?= htmlspecialchars($timeFormatted) ?></span>
                                        </div>
                                    </td>
                                    <td class="note-cell">
                                        <?php if (!empty($b['brief_note'])): ?>
                                            <?= htmlspecialchars($b['brief_note']) ?>
                                        <?php else: ?>
                                            <span class="empty-note">No note provided</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($b['display_status'] === 'paid'): ?>
                                            <span class="status-badge confirmed">✓ Confirmed</span>
                                        <?php elseif ($b['display_status'] === 'declined'): ?>
                                            <span class="status-badge declined">✕ Declined</span>
                                        <?php elseif ($b['display_status'] === 'Expired'): ?>
                                            <span class="status-badge expired">✕ Expired</span>
                                        <?php else: ?>
                                            <span class="status-badge">⏳ Booking Placed (Pending)</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="actions-wrapper">
                                            <?php if ($b['display_status'] === 'pending'): ?>
                                                <!-- Approve Checkmark Link -->
                                                <a href="update_booking.php?id=<?= (int)$b['id'] ?>&action=approve" 
                                                   class="btn-action approve" 
                                                   title="Approve booking">
                                                   ✓
                                                </a>
                                                <!-- Decline Cross Link -->
                                                <a href="update_booking.php?id=<?= (int)$b['id'] ?>&action=decline" 
                                                   class="btn-action decline" 
                                                   title="Decline booking">
                                                   ✕
                                                </a>
                                            <?php else: ?>
                                                <span style="font-size: 0.85rem; color: var(--text-secondary); font-style: italic;">No actions</span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </main>

    <!-- Alert / Toast Notifications for Actions -->
    <?php if (isset($_SESSION['toast'])): ?>
        <?php 
            $toast = $_SESSION['toast'];
            unset($_SESSION['toast']); // clear toast after display
            $borderColor = $toast['type'] === 'success' ? 'var(--accent-primary)' : 'var(--color-decline)';
            $iconBg = $toast['type'] === 'success' ? 'var(--accent-light)' : 'var(--color-decline-bg)';
            $iconColor = $toast['type'] === 'success' ? 'var(--accent-primary)' : 'var(--color-decline)';
            $iconSign = $toast['type'] === 'success' ? '✓' : '!';
        ?>
        <div class="toast-notification" id="action-toast" role="status" style="border-left-color: <?= $borderColor ?>;">
            <div class="toast-icon" style="background-color: <?= $iconBg ?>; color: <?= $iconColor ?>;"><?= $iconSign ?></div>
            <div class="toast-body">
                <h5><?= htmlspecialchars($toast['title']) ?></h5>
                <p><?= htmlspecialchars($toast['message']) ?></p>
            </div>
            <button class="toast-close" onclick="closeToast()" aria-label="Close notification">&times;</button>
        </div>
    <?php endif; ?>

    <script>
        function closeToast() {
            const toast = document.getElementById('action-toast');
            if (toast) {
                toast.style.display = 'none';
            }
        }

        // Auto-dismiss toast notification after 5 seconds
        setTimeout(() => {
            closeToast();
        }, 5000);
    </script>
</body>
</html>
