<?php
session_start();
require_once 'db.php';

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['appointment_id'])) {
    $appointment_id = $_POST['appointment_id'];
    $client_id = $_SESSION['user_id'];

    try {
        // Update status to 'declined' only if it belongs to the logged-in client
        $stmt = $pdo->prepare("
            UPDATE appointments 
            SET payment_status = 'declined' 
            WHERE id = ? AND client_id = ?
        ");
        $stmt->execute([$appointment_id, $client_id]);

        if ($stmt->rowCount() > 0) {
            audit_event($pdo, 'appointment_cancelled', 'appointment', (int)$appointment_id, ['previous_status' => 'pending_or_paid', 'new_status' => 'declined']);
            $_SESSION['toast'] = [
                'type' => 'success',
                'title' => 'Appointment Cancelled',
                'message' => 'Your appointment has been successfully cancelled.'
            ];
        } else {
            $_SESSION['toast'] = [
                'type' => 'error',
                'title' => 'Error',
                'message' => 'Appointment not found or unauthorized action.'
            ];
        }
    } catch (PDOException $e) {
        $_SESSION['toast'] = [
            'type' => 'error',
            'title' => 'System Error',
            'message' => 'Could not cancel appointment: ' . $e->getMessage()
        ];
    }
}

header("Location: dashboard.php");
exit;