<?php
session_start();
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'client') {
    header("Location: login.php");
    exit;
}
require_once 'db.php';

// Reassurance configuration: automatic creation of client profile if not existing
$db_error = null;
try {
    // Check if we have at least one client user
    $stmt = $pdo->prepare("SELECT id, name, phone FROM users WHERE role = 'client' LIMIT 1");
    $stmt->execute();
    $client = $stmt->fetch();
    
    if (!$client) {
        // Seed a mock client so the dashboard works out of the box
        $mockName = "Arnold";
        $mockEmail = "arnold@example.com";
        $mockPassword = password_hash('arnold123', PASSWORD_BCRYPT);
        $mockRole = 'client';
        
        $insertClient = $pdo->prepare("INSERT INTO users (name, email, password, role) VALUES (?, ?, ?, ?)");
        $insertClient->execute([$mockName, $mockEmail, $mockPassword, $mockRole]);
        $mockId = $pdo->lastInsertId();
        
        $client = [
            'id' => $mockId,
            'name' => $mockName,
            'phone' => ''
        ];
    }
    
    // Auto-login for demonstration if not logged in
    if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'client') {
        $_SESSION['user_id'] = $client['id'];
        $_SESSION['name'] = $client['name'];
        $_SESSION['role'] = 'client';
    }
} catch (Exception $e) {
    $db_error = $e->getMessage();
}

$booking_success = false;
$booking_error = null;
$success_message = "";

// Handle Appointment Booking
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'book_appointment') {
    if (isset($_SESSION['user_id'])) {
        $client_id = $_SESSION['user_id'];
        $consultant_id = filter_input(INPUT_POST, 'consultant_id', FILTER_VALIDATE_INT);
        $date = filter_input(INPUT_POST, 'appointment_date', FILTER_SANITIZE_SPECIAL_CHARS);
        $time = filter_input(INPUT_POST, 'appointment_time', FILTER_SANITIZE_SPECIAL_CHARS);
        $phone = trim(filter_input(INPUT_POST, 'phone', FILTER_SANITIZE_SPECIAL_CHARS) ?? '');
        $brief_note = filter_input(INPUT_POST, 'optional_message', FILTER_SANITIZE_SPECIAL_CHARS);
        
        if (!$consultant_id || !$date || !$time || $phone === '') {
            $booking_error = "Please fill in all requested fields.";
        } else {
            try {
                // Reject any booking where the date or time is in the past
                $booking_datetime = new DateTime("$date $time");
                $now = new DateTime();
                if ($booking_datetime < $now) {
                    $booking_error = "Choose another time";
                } else {
                    // Pending and approved bookings both reserve the consultant's slot.
                    $stmtCheck = $pdo->prepare("
                        SELECT COUNT(*) 
                        FROM appointments 
                        WHERE consultant_id = ? 
                          AND appointment_date = ? 
                          AND appointment_time = ? 
                          AND payment_status IN ('pending', 'paid')
                    ");
                    $stmtCheck->execute([$consultant_id, $date, $time]);
                    $overlap = $stmtCheck->fetchColumn();
                    
                    if ($overlap > 0) {
                        $booking_error = "Cannot book this slot. Please find another one because this one has already been taken by someone else.";
                    } else {
try {
            $stmt = $pdo->prepare("
            INSERT INTO appointments (client_id, consultant_id, appointment_date, appointment_time, payment_status, brief_note)
            VALUES (?, ?, ?, ?, 'pending', ?)
        ");
            
            // Pass EXACTLY these 4 variables inside the brackets:
            $stmt->execute([$client_id, $consultant_id, $date, $time, $brief_note]);
            $phoneStmt = $pdo->prepare("UPDATE users SET phone = ? WHERE id = ? AND role = 'client'");
            $phoneStmt->execute([$phone, $client_id]);
            audit_event($pdo, 'appointment_created', 'appointment', (int)$pdo->lastInsertId(), ['consultant_id' => $consultant_id, 'appointment_date' => $date, 'appointment_time' => $time]);
            audit_event($pdo, 'client_phone_updated', 'user', $client_id, ['source' => 'booking']);
            // Fetch consultant name for the confirmation message
            $stmtName = $pdo->prepare("SELECT name FROM users WHERE id = ?");
            $stmtName->execute([$consultant_id]);
            $consultant_name = $stmtName->fetchColumn();

            $booking_success = true;
            $success_message = "Your session with " . htmlspecialchars($consultant_name) . " has been booked!";

        } catch (PDOException $e) {
            // Catch the database-level duplicate entry error code (1062)
            if (isset($e->errorInfo[1]) && $e->errorInfo[1] == 1062) {
                $booking_error = "Cannot book this slot. Please find another one because this one has already been taken by someone else.";
            } else {
                // Fallback for other unexpected database errors
                $booking_error = "An unexpected system error occurred: " . $e->getMessage();
            }
        }
    }
                }
            } catch (Exception $e) {
                $booking_error = "Could not book the appointment: " . $e->getMessage();
            }
        }
    } else {
        $booking_error = "Session expired. Please refresh the page.";
    }
}

// Fetch Verified Consultants
$consultants = [];
if (!$db_error) {
    try {
        $stmt = $pdo->prepare("
            SELECT cp.*, u.name, u.email 
            FROM consultant_profiles cp 
            JOIN users u ON cp.user_id = u.id 
            WHERE cp.is_verified = 1
            ORDER BY u.name ASC
        ");
        $stmt->execute();
        $consultants = $stmt->fetchAll();
        // Consultants remain available while individual time slots are reserved separately.
        foreach ($consultants as &$cc) {
            $cc['is_available'] = true;
            $cc['rate_per_session'] = isset($cc['hourly_rate']) ? (float)$cc['hourly_rate'] : 0.0;
        }
        unset($cc);
    } catch (Exception $e) {
        $db_error = "Could not fetch consultants: " . $e->getMessage();
    }
}

// Fetch Client's Upcoming Appointments
$upcoming_appointments = [];
if (!$db_error && isset($_SESSION['user_id'])) {
    try {
        $stmtApp = $pdo->prepare("
            SELECT a.*, u.name as consultant_name, cp.specialization 
            FROM appointments a 
            JOIN users u ON a.consultant_id = u.id 
            JOIN consultant_profiles cp ON cp.user_id = u.id 
            WHERE a.client_id = ? 
            ORDER BY a.appointment_date ASC, a.appointment_time ASC
        ");
        $stmtApp->execute([$_SESSION['user_id']]);
        $upcoming_appointments = $stmtApp->fetchAll();
    } catch (Exception $e) {
        // Silent recovery to prevent breaking layout
        $upcoming_appointments = [];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Support & Counseling Dashboard</title>
    
    <!-- Google Fonts for premium, soft, and highly readable typography -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700&family=Playfair+Display:ital,wght@0,400;0,600;1,400&display=swap" rel="stylesheet">
    
    <style>
        :root {
            /* Calm Sage and Soft Earth tones designed to reduce visual stress */
            --bg-primary: #F7F9F6;
            --bg-surface: #FFFFFF;
            --text-primary: #2B3D34;
            --text-secondary: #5F7466;
            --accent-primary: #4A6E58;
            --accent-hover: #3B5846;
            --accent-light: #EBF2EC;
            --border-color: #E2E9E4;
            
            /* Supportive Color Tokens */
            --tag-inactive: #EFF2EF;
            --tag-active: #4A6E58;
            --tag-text-active: #FFFFFF;
            --rating-color: #D4A373;
            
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

        /* Calm Banner / Header Notification */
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

        /* Navigation */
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

        .client-profile-summary {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .avatar-small {
            width: 36px;
            height: 36px;
            background-color: var(--accent-light);
            color: var(--accent-primary);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 600;
            font-size: 0.9rem;
        }

        .client-name {
            font-weight: 500;
            font-size: 0.95rem;
        }

        /* Main Workspace */
        main {
            max-width: 1200px;
            margin: 0 auto;
            padding: 40px 24px;
        }

        /* Gentle Hero / Welcome Block */
        .hero-section {
            background: linear-gradient(135deg, #F0F4F1 0%, #E2EAE4 100%);
            border-radius: 24px;
            padding: 40px;
            margin-bottom: 40px;
            position: relative;
            overflow: hidden;
            display: flex;
            justify-content: space-between;
            align-items: center;
            box-shadow: var(--shadow-soft);
        }

        .hero-text {
            max-width: 60%;
            z-index: 2;
        }

        .hero-title {
            font-family: var(--font-serif);
            font-size: 2.2rem;
            font-weight: 400;
            margin-bottom: 12px;
            line-height: 1.2;
        }

        .hero-subtitle {
            font-size: 1.1rem;
            color: var(--text-secondary);
            margin-bottom: 8px;
        }

        .hero-guidance {
            font-size: 0.95rem;
            color: var(--text-secondary);
            font-style: italic;
        }

        /* Search and Dynamic Filtering */
        .filter-section {
            background-color: var(--bg-surface);
            border-radius: 20px;
            padding: 24px;
            box-shadow: var(--shadow-soft);
            border: 1px solid var(--border-color);
            margin-bottom: 40px;
        }

        .search-wrapper {
            position: relative;
            margin-bottom: 20px;
        }

        .search-icon {
            position: absolute;
            left: 20px;
            top: 50%;
            transform: translateY(-50%);
            color: var(--text-secondary);
            pointer-events: none;
        }

        .search-input {
            width: 100%;
            padding: 16px 20px 16px 52px;
            border-radius: 12px;
            border: 1px solid var(--border-color);
            background-color: #FAFAF9;
            font-family: var(--font-sans);
            font-size: 1.05rem;
            color: var(--text-primary);
            transition: var(--transition-smooth);
            outline: none;
        }

        .search-input:focus {
            background-color: var(--bg-surface);
            border-color: var(--accent-primary);
            box-shadow: 0 0 0 4px rgba(74, 110, 88, 0.1);
        }

        /* Specialization Quick Tags */
        .tags-container {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            align-items: center;
        }

        .tag-label {
            font-size: 0.85rem;
            font-weight: 600;
            color: var(--text-secondary);
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-right: 8px;
        }

        .filter-tag {
            background-color: var(--tag-inactive);
            border: none;
            color: var(--text-primary);
            padding: 8px 16px;
            border-radius: 30px;
            font-family: var(--font-sans);
            font-size: 0.9rem;
            font-weight: 500;
            cursor: pointer;
            transition: var(--transition-smooth);
        }

        .filter-tag:hover {
            background-color: #E2E7E3;
        }

        .filter-tag.active {
            background-color: var(--tag-active);
            color: var(--tag-text-active);
        }

        /* Consultant Grid and Cards */
        .consultants-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(350px, 1fr));
            gap: 28px;
            margin-bottom: 50px;
        }

        .consultant-card {
            background-color: var(--bg-surface);
            border-radius: 20px;
            border: 1px solid var(--border-color);
            padding: 28px;
            box-shadow: var(--shadow-soft);
            transition: var(--transition-smooth);
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            position: relative;
            overflow: hidden;
            animation: fadeInUp 0.6s ease;
        }

        .consultant-card:hover {
            transform: translateY(-4px);
            box-shadow: var(--shadow-medium);
            border-color: #D3DDD6;
        }

        .card-top {
            display: flex;
            gap: 18px;
            margin-bottom: 20px;
        }

        .avatar-large {
            width: 64px;
            height: 64px;
            background-color: var(--accent-light);
            color: var(--accent-primary);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 700;
            font-size: 1.4rem;
            flex-shrink: 0;
            box-shadow: inset 0 2px 8px rgba(74, 110, 88, 0.08);
        }

        .profile-title-area {
            display: flex;
            flex-direction: column;
            justify-content: center;
        }

        .verified-badge {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            background-color: #E6F4EA;
            color: #137333;
            font-size: 0.75rem;
            font-weight: 600;
            padding: 2px 8px;
            border-radius: 12px;
            width: fit-content;
            margin-bottom: 6px;
        }

        .consultant-name {
            font-family: var(--font-serif);
            font-size: 1.25rem;
            font-weight: 600;
            color: var(--text-primary);
        }

        .specialization-label {
            font-size: 0.95rem;
            color: var(--accent-primary);
            font-weight: 500;
            margin-bottom: 12px;
        }

        /* Consultant Stats details */
        .card-stats {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 12px;
            background-color: #FAFBF9;
            padding: 12px;
            border-radius: 12px;
            margin-bottom: 20px;
            border: 1px dashed var(--border-color);
        }

        .stat-item {
            display: flex;
            flex-direction: column;
        }

        .stat-label {
            font-size: 0.75rem;
            color: var(--text-secondary);
            text-transform: uppercase;
            font-weight: 600;
            letter-spacing: 0.5px;
            margin-bottom: 2px;
        }

        .stat-value {
            font-size: 0.95rem;
            font-weight: 600;
            color: var(--text-primary);
        }

        .rating-star {
            color: var(--rating-color);
            margin-right: 3px;
        }

        .card-actions {
            margin-top: auto;
        }

        .btn-book {
            width: 100%;
            background-color: var(--accent-primary);
            color: white;
            border: none;
            padding: 14px 20px;
            border-radius: 12px;
            font-family: var(--font-sans);
            font-size: 0.95rem;
            font-weight: 600;
            cursor: pointer;
            transition: var(--transition-smooth);
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            text-decoration: none;
        }

        .btn-book:hover {
            background-color: var(--accent-hover);
        }

        /* Empty search state */
        .no-results {
            grid-column: 1 / -1;
            text-align: center;
            padding: 60px 20px;
            background-color: var(--bg-surface);
            border-radius: 20px;
            border: 1px dashed var(--border-color);
        }

        .no-results-title {
            font-family: var(--font-serif);
            font-size: 1.5rem;
            margin-bottom: 8px;
            color: var(--text-secondary);
        }

        /* Upcoming Sessions Section */
        .appointments-section {
            background-color: var(--bg-surface);
            border-radius: 24px;
            padding: 32px;
            box-shadow: var(--shadow-soft);
            border: 1px solid var(--border-color);
            margin-top: 20px;
        }

        .section-title {
            font-family: var(--font-serif);
            font-size: 1.6rem;
            margin-bottom: 24px;
            font-weight: 500;
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .section-title-icon {
            color: var(--accent-primary);
        }

        .appointments-list {
            display: flex;
            flex-direction: column;
            gap: 16px;
        }

        .appointment-item {
            display: flex;
            align-items: center;
            justify-content: justify;
            padding: 20px;
            border-radius: 16px;
            background-color: #FAFBF9;
            border: 1px solid var(--border-color);
            transition: var(--transition-smooth);
        }

        .appointment-item:hover {
            border-color: #C3DEC7;
            background-color: #F4F7F4;
        }

        .appointment-details {
            display: flex;
            align-items: center;
            gap: 20px;
            flex-grow: 1;
        }

        .appointment-date-badge {
            background-color: var(--accent-light);
            color: var(--accent-primary);
            padding: 10px 16px;
            border-radius: 12px;
            text-align: center;
            font-weight: 600;
            min-width: 90px;
        }

        .appointment-date-day {
            font-size: 1.1rem;
            display: block;
        }

        .appointment-date-month {
            font-size: 0.75rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .appointment-info-text h4 {
            font-size: 1.1rem;
            font-weight: 600;
            margin-bottom: 2px;
        }

        .appointment-info-text p {
            font-size: 0.9rem;
            color: var(--text-secondary);
        }

        .appointment-status-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background-color: #FFF4E5;
            color: #B06000;
            font-size: 0.8rem;
            font-weight: 600;
            padding: 6px 12px;
            border-radius: 20px;
        }

        .appointment-status-badge.confirmed {
            background-color: #E6F4EA;
            color: #137333;
        }

        .appointment-status-badge.declined {
            background-color: #FDF2F2;
            color: #9B1C1C;
        }

        .appointment-status-badge.pending {
            background-color: transparent;
            padding: 0;
            border-radius: 0;
        }

        .no-appointments {
            text-align: center;
            padding: 30px;
            color: var(--text-secondary);
            font-style: italic;
            font-size: 0.95rem;
        }

        /* Calm Modal Window (Booking Form) */
        .modal-overlay {
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background-color: rgba(43, 61, 52, 0.4);
            backdrop-filter: blur(4px);
            z-index: 1000;
            display: flex;
            align-items: center;
            justify-content: center;
            opacity: 0;
            pointer-events: none;
            transition: opacity 0.3s ease;
        }

        .modal-overlay.active {
            opacity: 1;
            pointer-events: auto;
        }

        .modal-content {
            background-color: var(--bg-surface);
            width: 100%;
            max-width: 500px;
            border-radius: 24px;
            padding: 36px 44px 36px 36px;
            box-shadow: 0 20px 60px rgba(0, 0, 0, 0.15);
            border: 1px solid var(--border-color);
            transform: translateY(20px);
            transition: transform 0.3s cubic-bezier(0.25, 0.8, 0.25, 1);
            position: relative;
            max-height: 85vh;
            overflow-y: auto;
            overflow-x:hidden;
        }
        /* Style the scrollbar inside the modal */
.modal-content::-webkit-scrollbar {
    width: 8px;
}

.modal-content::-webkit-scrollbar-track {
    background: transparent;
}

.modal-content::-webkit-scrollbar-thumb {
    background-color: rgba(0, 0, 0, 0.15);
    border-radius: 10px;
}

.modal-content::-webkit-scrollbar-thumb:hover {
    background-color: rgba(0, 0, 0, 0.25);
}
        .modal-overlay.active .modal-content {
            transform: translateY(0);
        }

        .modal-header {
            margin-bottom: 24px;
            text-align: center;
        }

        .modal-title {
            font-family: var(--font-serif);
            font-size: 1.6rem;
            font-weight: 500;
            margin-bottom: 8px;
        }

        .modal-subtitle {
            font-size: 0.95rem;
            color: var(--text-secondary);
        }

        .form-group {
            margin-bottom: 20px;
        }

        .form-label {
            display: block;
            font-size: 0.85rem;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--text-secondary);
            margin-bottom: 8px;
        }

        .form-control {
            width: 100%;
            padding: 12px 16px;
            border-radius: 10px;
            border: 1px solid var(--border-color);
            font-family: var(--font-sans);
            font-size: 0.95rem;
            color: var(--text-primary);
            outline: none;
            background-color: #FAFBF9;
            transition: var(--transition-smooth);
        }

        .form-control:focus {
            background-color: var(--bg-surface);
            border-color: var(--accent-primary);
            box-shadow: 0 0 0 3px rgba(74, 110, 88, 0.08);
        }

        .modal-buttons {
            display: flex;
            gap: 12px;
            margin-top: 30px;
        }

        .btn-cancel {
            flex: 1;
            background-color: #FAFBF9;
            color: var(--text-primary);
            border: 1px solid var(--border-color);
            padding: 14px;
            border-radius: 12px;
            font-family: var(--font-sans);
            font-weight: 600;
            cursor: pointer;
            text-align: center;
            transition: var(--transition-smooth);
        }

        .btn-cancel:hover {
            background-color: #F1F3F1;
        }

        .btn-confirm {
            flex: 2;
            background-color: var(--accent-primary);
            color: white;
            border: none;
            padding: 14px;
            border-radius: 12px;
            font-family: var(--font-sans);
            font-weight: 600;
            cursor: pointer;
            transition: var(--transition-smooth);
        }

        .btn-confirm:hover {
            background-color: var(--accent-hover);
        }

        .close-modal-btn {
            position: absolute;
            top: 20px;
            right: 20px;
            background: none;
            border: none;
            font-size: 1.5rem;
            color: var(--text-secondary);
            cursor: pointer;
            transition: var(--transition-smooth);
        }

        .close-modal-btn:hover {
            color: var(--text-primary);
        }

        /* Success/Confirmation Calm Message Overlay */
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
            from {
                opacity: 0;
                transform: translateY(-10px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        @keyframes fadeInUp {
            from {
                opacity: 0;
                transform: translateY(20px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        @keyframes slideInRight {
            from {
                opacity: 0;
                transform: translateX(40px);
            }
            to {
                opacity: 1;
                transform: translateX(0);
            }
        }

        /* Responsive Breakpoints */
        @media (max-width: 768px) {
            .hero-section {
                flex-direction: column;
                text-align: center;
                padding: 28px;
            }
            .hero-text {
                max-width: 100%;
                margin-bottom: 24px;
            }
            .consultants-grid {
                grid-template-columns: 1fr;
            }
            .appointment-item {
                flex-direction: column;
                align-items: flex-start;
                gap: 16px;
            }
            .appointment-status-badge {
                align-self: flex-start;
            }
        }
    </style>
</head>
<body>

    <!-- Calm Status Messages -->
    <?php if ($db_error): ?>
        <div class="banner-alert error" id="db-alert">
            <svg width="20" height="20" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7 4a1 1 0 11-2 0 1 1 0 012 0zm-1-9a1 1 0 00-1 1v4a1 1 0 102 0V6a1 1 0 00-1-1z" clip-rule="evenodd"></path></svg>
            <span>Temporary connection limit. Some services are restricted, but you can still preview design cards: <?= htmlspecialchars($db_error) ?></span>
        </div>
    <?php endif; ?>

    <!-- Navigation Header -->
    <header class="dashboard-header">
        <div class="header-container">
            <div class="logo-section">
                <span class="logo-text">Amani Therapy Services</span>
            </div>
            
            <?php if (isset($_SESSION['name'])): ?>
                <div class="client-profile-summary">
                    <span class="client-name">Hello, <?= htmlspecialchars($_SESSION['name']) ?></span>
                    <div class="avatar-small">
                        <?php 
                            $initials = '';
                            $words = explode(' ', $_SESSION['name']);
                            foreach ($words as $w) {
                                $initials .= strtoupper($w[0] ?? '');
                            }
                            echo htmlspecialchars(substr($initials, 0, 2));
                        ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </header>

    <!-- Main Content -->
    <main>
        
        <!-- Welcome Hero Section -->
        <section class="hero-section">
            <div class="hero-text">
                <h1 class="hero-title">Find clarity and relief.</h1>
                <p class="hero-subtitle">You don't have to carry it all on your own. Browse verified specialists who are ready to listen, guide, and support you at your own pace.</p>
                <p class="hero-guidance">Choose a consultant and reserve a time that works for you.</p>
            </div>
        </section>

        <section class="admin-card" style="margin-bottom: 40px; display:flex; justify-content:space-between; align-items:center; gap:24px; flex-wrap:wrap;">
            <div>
                <h2 class="section-title" style="margin-bottom:8px;">Pay for your session</h2>
                <p style="color:var(--text-secondary);">Use the placeholder payment details below. Replace them with your organisation's approved details before launch.</p>
            </div>
            <div style="border:2px dashed #CDE2D4; padding:20px 28px; border-radius:16px; background:var(--accent-light); min-width:260px;">
                <strong style="display:block; color:var(--accent-primary);">M-Pesa Paybill</strong>
                <span style="display:block; font-size:1.5rem; font-weight:700; letter-spacing:2px;">000000</span>
                <small>Account: AMANI-CLIENT</small>
            </div>
        </section>

        <!-- Search and Filter Panel -->
        <section class="filter-section" aria-label="Search and filter options">
            <div class="search-wrapper">
                <!-- Calm search icon (magnifying glass) -->
                <svg class="search-icon" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <circle cx="11" cy="11" r="8"></circle>
                    <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
                </svg>
                <input type="text" class="search-input" id="search-bar" placeholder="Search either for consultant name or specialization" aria-label="Search consultants">
            </div>
            
            <div class="tags-container">
                <span class="tag-label">Specializations:</span>
                <button class="filter-tag active" data-filter="all">Show All Support</button>
                <button class="filter-tag" data-filter="Trauma">Trauma & Grief</button>
                <button class="filter-tag" data-filter="Anxiety">Anxiety & Stress</button>
                <button class="filter-tag" data-filter="Relationship">Relationships</button>
                <button class="filter-tag" data-filter="Career">Career & Burnout</button>
                <button class="filter-tag" data-filter="Depression">Self-Esteem & Depression</button>
                <button class="filter-tag" data-filter="Addiction">Addiction & Recovery</button>
            </div>
        </section>

        <!-- Consultant Grid -->
        <section>
                <h2 class="section-title" style="margin-bottom: 24px;">
                Available Consultants
            </h2>
            <div class="consultants-grid" id="consultants-grid">
                <?php if (empty($consultants)): ?>
                    <div class="no-results" id="initial-empty-state">
                        <h3 class="no-results-title">No consultants found</h3>
                        <p style="color: var(--text-secondary);">We couldn't locate any active consultants in the database. Please run the database seeder.</p>
                    </div>
                <?php else: ?>
                    <?php foreach ($consultants as $c): ?>
                        <?php 
                            // Get Initials for Avatar
                            $initials = '';
                            $words = explode(' ', $c['name']);
                            foreach ($words as $w) {
                                $initials .= strtoupper($w[0] ?? '');
                            }
                            $initials = substr($initials, 0, 2);
                        ?>
                        <article class="consultant-card" 
                                 data-name="<?= htmlspecialchars(strtolower($c['name'])) ?>" 
                                 data-specialization="<?= htmlspecialchars(strtolower($c['specialization'])) ?>">
                            <div>
                                <div class="card-top">
                                    <div class="avatar-large" aria-hidden="true"><?= htmlspecialchars($initials) ?></div>
                                    <div class="profile-title-area">
                                        <span class="availability-badge" style="display:inline-block;margin-left:8px;padding:4px 8px;border-radius:12px;background:#E8F7EE;color:#2F6F43;font-size:0.75rem;font-weight:600;">Available</span>
                                        <h3 class="consultant-name"><?= htmlspecialchars($c['name']) ?></h3>
                                        <p class="specialization-label"><?= htmlspecialchars($c['specialization']) ?></p>
                                    </div>
                                </div>
                                
                                <div class="card-stats">
                                    <div class="stat-item">
                                        <span class="stat-label">Session Cost</span>
                                        <span class="stat-value">KES <?= number_format($c['rate_per_session'] ?? $c['hourly_rate']) ?> <span style="font-size: 0.75rem; font-weight: normal; color: var(--text-secondary);">/ session</span></span>
                                    </div>
                                </div>
                            </div>
                            
                            <div class="card-actions">
                                <button class="btn-book" 
                                        data-id="<?= (int)$c['user_id'] ?>" 
                                        data-name="<?= htmlspecialchars($c['name']) ?>" 
                                        data-rate="KES <?= number_format($c['hourly_rate']) ?>"
                                        data-specialization="<?= htmlspecialchars($c['specialization']) ?>">
                                    <span>Schedule a Session</span>
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <line x1="5" y1="12" x2="19" y2="12"></line>
                                        <polyline points="12 5 19 12 12 19"></polyline>
                                    </svg>
                                </button>
                            </div>
                        </article>
                    <?php endforeach; ?>
                    
                    <!-- JS No results fallback -->
                    <div class="no-results" id="js-no-results" style="display: none;">
                        <h3 class="no-results-title">No matching guides found</h3>
                        <p style="color: var(--text-secondary);">Try adjusting your search criteria or clicking "Show All Support" above. We are here to help you find the right fit.</p>
                    </div>
                <?php endif; ?>
            </div>
        </section>

        <!-- Upcoming Appointments Section (Immense reassurance for clients) -->
        <section class="appointments-section">
            <h2 class="section-title">
                <span class="section-title-icon">📅</span> Your Scheduled Sessions
            </h2>
            <?php if (empty($upcoming_appointments)): ?>
                <div class="no-appointments">
                    <p>You don't have any scheduled sessions yet. When you book, they will appear here for easy reference.</p>
                </div>
            <?php else: ?>
<div class="appointments-list">
                <?php foreach ($upcoming_appointments as $app): 
                    // Format Date and Time beautifully
                    $dt = DateTime::createFromFormat('Y-m-d', $app['appointment_date']);
                    $day = $dt ? $dt->format('d') : '';
                    $month = $dt ? $dt->format('M Y') : '';
                    
                    $timeObj = DateTime::createFromFormat('H:i:s', $app['appointment_time']);
                    if (!$timeObj) {
                        $timeObj = DateTime::createFromFormat('H:i', $app['appointment_time']);
                    }
                    $timeFormatted = $timeObj ? $timeObj->format('g:i A') : $app['appointment_time'];
                ?>
                
                <div class="appointment-item">
                    <div class="appointment-details">
                        <div class="appointment-date-badge">
                            <span><?= htmlspecialchars($day) ?></span>
                            <span><?= htmlspecialchars($month) ?></span>
                        </div>
                        
                        <div class="appointment-info-text">
                            <h4><?= htmlspecialchars($app['consultant_name'] ?? 'Consultant') ?></h4>
                            <p><?= htmlspecialchars($app['specialization'] ?? 'General Support') ?></p>
                            <p style="margin-top: 4px; font-weight: 500;">
                                Time: <?= htmlspecialchars($timeFormatted) ?>
                            </p>
                        </div>
                    </div>
<div style="display: flex; flex-direction: column; align-items: flex-end; justify-content: space-between;">
                        <div>
                            <?php if ($app['payment_status'] === 'paid'): ?>
                                <span class="appointment-status-badge confirmed">✓ Confirmed</span>
                            <?php elseif ($app['payment_status'] === 'declined'): ?>
                                <span class="appointment-status-badge declined">✕ Cancelled</span>
                            <?php else: ?>
                                <span class="appointment-status-badge pending">⏳ Pending</span>
                            <?php endif; ?>
                        </div>

                        <?php if ($app['payment_status'] !== 'declined'): ?>
                            <form action="cancel_appointment.php" method="POST" onsubmit="return confirm('Are you sure you want to cancel this appointment?');" style="margin-top: 12px; display: block;">
                                <input type="hidden" name="appointment_id" value="<?= htmlspecialchars($app['id']) ?>">
                                <button type="submit" style="background-color: #dc3545; color: white; border: none; padding: 6px 14px; border-radius: 4px; cursor: pointer; font-size: 13px; font-weight: 500;">
                                    Cancel Appointment
                                </button>
                            </form>
                        <?php endif; ?>
</div>
                </div>
                <?php endforeach; ?>
            </div> <?php endif; ?>
    <div class="modal-overlay" id="booking-modal" aria-hidden="true" style="display: none;">
        <div class="modal-content">
            <button class="close-modal-btn" id="close-modal" aria-label="Close booking modal">&times;</button>
            <h3 class="modal-title" id="modal-title">Schedule A Session</h3>
            <p class="modal-subtitle" id="modal-subtitle">Select your preferred date and time. Let's make this simple.</p>
            <form action="dashboard.php" method="POST">
                <input type="hidden" name="action" value="book_appointment">
                <input type="hidden" name="consultant_id" id="form-consultant-id">
                
                <div class="form-group">
                    <label class="form-label">Consultant</label>
                    <input type="text" class="form-control" id="form-consultant-name" readonly style="background-color: var(--accent-light); border-color: #CDE2D4; font-weight: 600;">
                </div>
                
                <div class="form-group">
                    <label class="form-label">Session Rate</label>
                    <input type="text" class="form-control" id="form-consultant-rate" readonly style="background-color: var(--accent-light); border-color: #CDE2D4; font-weight: 600;">
                </div>

                <div class="form-group">
                    <label for="appointment_date" class="form-label">Preferred Date</label>
                    <input type="date" class="form-control" name="appointment_date" id="appointment_date" required min="<?= date('Y-m-d') ?>">
                </div>

                <div class="form-group">
                    <label for="appointment_time" class="form-label">Preferred Time</label>
                    <!-- Providing discrete options to avoid complex manual typing, reducing load -->
                    <select class="form-control" name="appointment_time" id="appointment_time" required>
                        <option value="" disabled selected>Choose a convenient time...</option>
                        <option value="09:00">09:00 AM (Morning)</option>
                        <option value="10:00">10:00 AM (Morning)</option>
                        <option value="11:00">11:00 AM (Morning)</option>
                        <option value="12:00">12:00 PM (Midday)</option>
                        <option value="14:00">02:00 PM (Afternoon)</option>
                        <option value="15:00">03:00 PM (Afternoon)</option>
                        <option value="16:00">04:00 PM (Late Afternoon)</option>
                        <option value="17:00">05:00 PM (Evening)</option>
                    </select>
                </div>

                <div class="form-group">
                    <label for="booking_phone" class="form-label">Phone Number</label>
                    <input type="tel" class="form-control" name="phone" id="booking_phone" required value="<?= htmlspecialchars($client['phone'] ?? '') ?>" placeholder="Enter your contact number">
                </div>

                <!-- Reassuring optional message input -->
                <div class="form-group">
                    <label for="optional_message" class="form-label">Brief note (Optional)</label>
                    <textarea class="form-control" name="optional_message" id="optional_message" rows="2" style="resize: none;" placeholder="If you'd like, write a brief sentence about what is on your mind. You can also leave this blank."></textarea>
                </div>
                
                <div class="modal-buttons">
                    <button type="button" class="btn-cancel" id="cancel-booking">Go Back</button>
                    <button type="submit" class="btn-confirm">Confirm Appointment</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Reassuring Toast Notification for successful bookings -->
    <?php if ($booking_success): ?>
        <div class="toast-notification" id="success-toast" role="status">
            <div class="toast-icon">✓</div>
            <div class="toast-body">
                <h5>Booking Confirmed</h5>
                <p><?= htmlspecialchars($success_message) ?></p>
            </div>
            <button class="toast-close" onclick="closeToast()" aria-label="Close notification">&times;</button>
        </div>
    <?php elseif ($booking_error): ?>
        <div class="toast-notification" id="error-toast" role="status" style="border-left-color: #DC2626;">
            <div class="toast-icon" style="background-color: #FEE2E2; color: #DC2626;">!</div>
            <div class="toast-body">
                <h5>Could Not Complete Booking</h5>
                <p><?= htmlspecialchars($booking_error) ?></p>
            </div>
            <button class="toast-close" onclick="closeToast()" aria-label="Close notification">&times;</button>
        </div>
    <?php endif; ?>

    <script>
        // Real-time Search and Filtering Logic
        const searchBar = document.getElementById('search-bar');
        const filterTags = document.querySelectorAll('.filter-tag');
        const consultantCards = document.querySelectorAll('.consultant-card');
        const noResultsMessage = document.getElementById('js-no-results');

        let currentSearchQuery = '';
        let currentFilterCategory = 'all';

        function applyFilters() {
            let visibleCount = 0;
            
            consultantCards.forEach(card => {
                const name = card.getAttribute('data-name');
                const specialization = card.getAttribute('data-specialization');
                
                const matchesSearch = name.includes(currentSearchQuery) || specialization.includes(currentSearchQuery);
                const matchesCategory = currentFilterCategory === 'all' || specialization.includes(currentFilterCategory.toLowerCase());
                
                if (matchesSearch && matchesCategory) {
                    card.style.display = 'flex';
                    // Trigger a tiny micro-animation fade-in for filtered cards
                    card.style.animation = 'none';
                    card.offsetHeight; // Trigger reflow
                    card.style.animation = 'fadeInUp 0.4s ease';
                    visibleCount++;
                } else {
                    card.style.display = 'none';
                }
            });

            // Display "no matching guides" helper message
            if (visibleCount === 0 && consultantCards.length > 0) {
                noResultsMessage.style.display = 'block';
            } else {
                noResultsMessage.style.display = 'none';
            }
        }

        // Listen for user typing
        if (searchBar) {
            searchBar.addEventListener('input', (e) => {
                currentSearchQuery = e.target.value.toLowerCase().trim();
                applyFilters();
            });
        }

        // Listen for tag button clicks
        filterTags.forEach(tag => {
            tag.addEventListener('click', () => {
                filterTags.forEach(t => t.classList.remove('active'));
                tag.classList.add('active');
                
                currentFilterCategory = tag.getAttribute('data-filter');
                applyFilters();
            });
        });

        // Booking Modal Interaction Logic
        const bookingModal = document.getElementById('booking-modal');
        const closeModalBtn = document.getElementById('close-modal');
        const cancelBookingBtn = document.getElementById('cancel-booking');
        
        const formConsultantId = document.getElementById('form-consultant-id');
        const formConsultantName = document.getElementById('form-consultant-name');
        const formConsultantRate = document.getElementById('form-consultant-rate');

        function openModal(id, name, rate) {
            formConsultantId.value = id;
            formConsultantName.value = name;
            formConsultantRate.value = rate + ' (per hour session)';
            
            bookingModal.classList.add('active');
            bookingModal.setAttribute('aria-hidden', 'false');
            
            // Auto focus date input to reduce clicking steps
            setTimeout(() => {
                document.getElementById('appointment_date').focus();
            }, 100);
        }

        function closeModal() {
            bookingModal.classList.remove('active');
            bookingModal.setAttribute('aria-hidden', 'true');
        }

        // Bind booking buttons on cards
        document.querySelectorAll('.btn-book').forEach(btn => {
            btn.addEventListener('click', () => {
                const id = btn.getAttribute('data-id');
                const name = btn.getAttribute('data-name');
                const rate = btn.getAttribute('data-rate');
                openModal(id, name, rate);
            });
        });

        if (closeModalBtn) closeModalBtn.addEventListener('click', closeModal);
        if (cancelBookingBtn) cancelBookingBtn.addEventListener('click', closeModal);
        
        // Escape key to close modal for safety/convenience
        window.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && bookingModal.classList.contains('active')) {
                closeModal();
            }
        });

        // Toast Dismissal
        function closeToast() {
            const successToast = document.getElementById('success-toast');
            const errorToast = document.getElementById('error-toast');
            if (successToast) successToast.style.display = 'none';
            if (errorToast) errorToast.style.display = 'none';
        }

        // Auto dismiss toast after 8 seconds to let user read it comfortably
        setTimeout(() => {
            closeToast();
        }, 8000);
    </script>
    <script>
document.addEventListener('DOMContentLoaded', function() {
    const modal = document.getElementById('booking-modal');
    const openButtons = document.querySelectorAll('.btn-book');
    const closeButton = document.getElementById('close-modal');

    // Open modal when any 'btn-book' button is clicked
    openButtons.forEach(button => {
        button.addEventListener('click', function() {
            modal.style.display = 'flex';
        });
    });

    // Close modal when the 'close-modal' button is clicked
    if (closeButton) {
        closeButton.addEventListener('click', function() {
            modal.style.display = 'none';
        });
    }
});
</script>
<aside id="amani-assistant" aria-label="Amani Assistant">
    <button id="assistant-toggle" type="button">Amani Assistant</button>
    <div id="assistant-panel" hidden>
        <div class="assistant-header"><strong>Amani Assistant</strong><button id="assistant-close" type="button" aria-label="Close assistant">&times;</button></div>
        <div id="assistant-messages" class="assistant-messages"><p class="assistant-message">Hello. I can help with booking, payments, consultants, and session status.</p></div>
        <form id="assistant-form" class="assistant-form">
            <input id="assistant-input" type="text" placeholder="Ask Amani Assistant..." autocomplete="off" required>
            <button type="submit">Send</button>
        </form>
    </div>
</aside>
<style>
    #amani-assistant { position:fixed; right:24px; bottom:24px; z-index:1500; font-family:var(--font-sans); }
    #assistant-toggle { border:0; border-radius:999px; padding:16px 22px; background:var(--accent-primary); color:#fff; font-weight:700; cursor:pointer; box-shadow:var(--shadow-medium); font-size:.98rem; }
    #assistant-panel { width:min(400px, calc(100vw - 32px)); margin-bottom:12px; background:#fff; border:1px solid var(--border-color); border-radius:16px; box-shadow:var(--shadow-medium); overflow:hidden; }
    .assistant-header { display:flex; justify-content:space-between; padding:16px 18px; background:var(--accent-light); color:var(--text-primary); font-size:1.05rem; }
    .assistant-header button { border:0; background:transparent; font-size:1.2rem; cursor:pointer; color:var(--text-secondary); }
    .assistant-messages { max-height:340px; overflow-y:auto; padding:16px; }
    .assistant-message { margin:0 0 10px; padding:11px 13px; border-radius:10px; background:#f2f5f3; color:var(--text-primary); font-size:.95rem; line-height:1.45; }
    .assistant-message.user { background:var(--accent-primary); color:#fff; margin-left:28px; }
    .assistant-form { display:flex; gap:10px; padding:14px; border-top:1px solid var(--border-color); }
    .assistant-form input { min-width:0; flex:1; border:1px solid var(--border-color); border-radius:8px; padding:11px; font-size:.95rem; }
    .assistant-form button { border:0; border-radius:8px; padding:11px 15px; background:var(--accent-primary); color:#fff; cursor:pointer; }
</style>
<script>
    const assistantConsultants = <?= json_encode(array_map(static function ($consultant) {
        return [
            'name' => $consultant['name'],
            'specialization' => $consultant['specialization'],
            'cost' => (float)($consultant['hourly_rate'] ?? 0),
        ];
    }, $consultants), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const assistantToggle = document.getElementById('assistant-toggle');
    const assistantPanel = document.getElementById('assistant-panel');
    const assistantClose = document.getElementById('assistant-close');
    const assistantForm = document.getElementById('assistant-form');
    const assistantInput = document.getElementById('assistant-input');
    const assistantMessages = document.getElementById('assistant-messages');
    const addAssistantMessage = (text, user = false) => {
        const message = document.createElement('p');
        message.className = user ? 'assistant-message user' : 'assistant-message';
        message.textContent = text;
        assistantMessages.appendChild(message);
        assistantMessages.scrollTop = assistantMessages.scrollHeight;
    };
    const assistantReply = (question) => {
        const text = question.toLowerCase();
        const matchedConsultant = assistantConsultants.find((consultant) => {
            const nameParts = consultant.name.toLowerCase().split(/\s+/).filter((part) => part.length > 2);
            return nameParts.some((part) => text.includes(part));
        });
        if (matchedConsultant) {
            return `${matchedConsultant.name} specializes in ${matchedConsultant.specialization}. The session cost is KES ${matchedConsultant.cost.toLocaleString()} per session. Select this consultant below to choose an available time.`;
        }
        if (text.includes('special') || text.includes('area') || text.includes('expertise') || text.includes('field')) {
            const specializations = [...new Set(assistantConsultants.map((consultant) => consultant.specialization))];
            return specializations.length
                ? `Our current areas of specialization are: ${specializations.join(', ')}.`
                : 'Consultant specializations are being updated. Please check the consultant list below.';
        }
        if (text.includes('cost') || text.includes('price') || text.includes('rate') || text.includes('fee') || text.includes('charge')) {
            if (!assistantConsultants.length) return 'There are no consultant costs available yet.';
            return `Session costs are: ${assistantConsultants.map((consultant) => `${consultant.name}: KES ${consultant.cost.toLocaleString()}`).join('; ')}.`;
        }
        if (text.includes('who') || text.includes('available consultant') || text.includes('consultants') || text.includes('therapist')) {
            if (!assistantConsultants.length) return 'There are no consultants listed yet. Please check back after the administrator adds one.';
            return `Our current consultants are: ${assistantConsultants.map((consultant) => `${consultant.name} (${consultant.specialization})`).join('; ')}.`;
        }
        if (text.includes('service') || text.includes('help') || text.includes('offer') || text.includes('provide')) return 'Amani Therapy Services offers one-to-one consultation sessions with consultants across the specializations listed below. You can compare consultants and session costs, reserve a time, pay using the demo M-Pesa details, and track approval here.';
        if (text.includes('book') || text.includes('session') || text.includes('slot')) return 'Choose a consultant, select a date and time, then submit the booking form. A slot cannot be reserved by more than one client.';
        if (text.includes('pay') || text.includes('mpesa') || text.includes('money')) return 'Use the M-Pesa Paybill poster on this dashboard. It contains clearly marked placeholder details for demonstration.';
        if (text.includes('approve') || text.includes('status')) return 'Bookings remain pending until an administrator approves or rejects them. Approved sessions appear in your scheduled sessions.';
        return 'I can answer questions about our services, consultant names, specializations, session costs, bookings, M-Pesa payments, and approval status.';
    };
    assistantToggle.addEventListener('click', () => { assistantPanel.hidden = !assistantPanel.hidden; });
    assistantClose.addEventListener('click', () => { assistantPanel.hidden = true; });
    assistantForm.addEventListener('submit', (event) => {
        event.preventDefault();
        const question = assistantInput.value.trim();
        if (!question) return;
        addAssistantMessage(question, true);
        assistantInput.value = '';
        window.setTimeout(() => addAssistantMessage(assistantReply(question)), 250);
    });
</script>
</body>
</html>
