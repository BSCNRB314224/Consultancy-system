<?php
session_start();
require_once 'db.php';

// Validate parameters
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$action = filter_input(INPUT_GET, 'action', FILTER_SANITIZE_SPECIAL_CHARS);

if (!$id || !$action) {
    $_SESSION['toast'] = [
        'type' => 'error',
        'title' => 'Invalid Request',
        'message' => 'The appointment ID or action parameter is missing or invalid.'
    ];
    header("Location: admin_dashboard.php");
    exit;
}

if ($action !== 'approve' && $action !== 'decline') {
    $_SESSION['toast'] = [
        'type' => 'error',
        'title' => 'Invalid Action',
        'message' => "The action '$action' is not recognized."
    ];
    header("Location: admin_dashboard.php");
    exit;
}

try {
    // Check if the booking exists
    $checkStmt = $pdo->prepare("
        SELECT 
            a.id, 
            a.payment_status, 
            a.appointment_date, 
            a.appointment_time, 
            c.name AS client_name 
        FROM appointments a 
        JOIN users c ON a.client_id = c.id 
        WHERE a.id = ?
    ");
    $checkStmt->execute([$id]);
    $booking = $checkStmt->fetch();

    if (!$booking) {
        $_SESSION['toast'] = [
            'type' => 'error',
            'title' => 'Booking Not Found',
            'message' => "Could not locate a booking with ID #$id."
        ];
        header("Location: admin_dashboard.php");
        exit;
    }

    // Safety checks: reject updates for processed or expired bookings
    $booking_datetime = new DateTime($booking['appointment_date'] . ' ' . $booking['appointment_time']);
    $now = new DateTime();
    
    if ($booking['payment_status'] !== 'pending') {
        $_SESSION['toast'] = [
            'type' => 'error',
            'title' => 'Action Not Allowed',
            'message' => 'This booking has already been processed.'
        ];
        header("Location: admin_dashboard.php");
        exit;
    }
    
    if ($booking_datetime < $now) {
        $_SESSION['toast'] = [
            'type' => 'error',
            'title' => 'Booking Expired',
            'message' => 'Cannot approve or decline an expired session.'
        ];
        header("Location: admin_dashboard.php");
        exit;
    }

    // Determine target status
    $newStatus = ($action === 'approve') ? 'paid' : 'declined';
    $statusText = ($action === 'approve') ? 'approved' : 'declined';

    // Perform secure update
    $updateStmt = $pdo->prepare("UPDATE appointments SET payment_status = ? WHERE id = ?");
    $updateStmt->execute([$newStatus, $id]);
    audit_event($pdo, 'booking_' . $statusText, 'appointment', $id, ['previous_status' => 'pending', 'new_status' => $newStatus]);

    $_SESSION['toast'] = [
        'type' => 'success',
        'title' => 'Status Updated',
        'message' => "Session booking for " . htmlspecialchars($booking['client_name']) . " has been successfully " . $statusText . "."
    ];

} catch (Exception $e) {
    $_SESSION['toast'] = [
        'type' => 'error',
        'title' => 'Database Error',
        'message' => 'Failed to update booking status: ' . $e->getMessage()
    ];
}

header("Location: admin_dashboard.php");
exit;
