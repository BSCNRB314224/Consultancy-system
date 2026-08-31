<?php
session_start();
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'consultant') {
    header('Location: login.php');
    exit;
}
require_once 'db.php';

$stmt = $pdo->prepare("SELECT a.appointment_date, a.appointment_time, a.payment_status, a.brief_note, c.name AS client_name, c.phone AS client_phone, c.email AS client_email FROM appointments a JOIN users c ON c.id = a.client_id WHERE a.consultant_id = ? AND a.payment_status <> 'declined' ORDER BY a.appointment_date, a.appointment_time");
$stmt->execute([$_SESSION['user_id']]);
$sessions = $stmt->fetchAll();

foreach ($sessions as &$session) {
    $time = DateTime::createFromFormat('H:i:s', $session['appointment_time'])
        ?: DateTime::createFromFormat('H:i', $session['appointment_time']);
    $session['formatted_time'] = $time ? $time->format('h:i A') : $session['appointment_time'];
}
unset($session);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Consultant Dashboard</title>
    <style>
        body { margin: 0; padding: 32px; background: #f7f9f6; color: #2b3d34; font-family: Arial, sans-serif; }
        main { max-width: 1100px; margin: 0 auto; }
        header { display:flex; justify-content:space-between; align-items:center; margin-bottom:28px; }
        h1 { margin: 0 0 6px; }
        .muted { color:#5f7466; }
        a { color:#4a6e58; font-weight:600; }
        .panel { background:#fff; border:1px solid #e2e9e4; border-radius:16px; padding:24px; overflow-x:auto; }
        table { width:100%; border-collapse:collapse; text-align:left; }
        th, td { padding:14px 12px; border-bottom:1px solid #e2e9e4; vertical-align:top; }
        th { color:#5f7466; font-size:.8rem; text-transform:uppercase; }
        .status { font-weight:700; }
        .confirmed { color:#137333; } .pending { color:#b06000; } .declined { color:#9b1c1c; }
    </style>
</head>
<body>
<main>
    <header>
        <div><h1>Consultant Dashboard</h1><div class="muted">Welcome, <?= htmlspecialchars($_SESSION['name']) ?></div></div>
        <a href="login.php">Log out</a>
    </header>
    <section class="panel">
        <h2>Assigned Sessions</h2>
        <?php if (!$sessions): ?>
            <p class="muted">No sessions have been assigned to you yet.</p>
        <?php else: ?>
            <table>
                <thead><tr><th>Date and time</th><th>Client</th><th>Contact</th><th>Note</th><th>Status</th></tr></thead>
                <tbody>
                <?php foreach ($sessions as $session): ?>
                    <tr>
                        <td><?= htmlspecialchars($session['appointment_date']) ?><br><?= htmlspecialchars($session['formatted_time']) ?></td>
                        <td><?= htmlspecialchars($session['client_name']) ?></td>
                        <td><?= htmlspecialchars($session['client_phone'] ?: 'Not provided') ?><br><?= htmlspecialchars($session['client_email']) ?></td>
                        <td><?= htmlspecialchars($session['brief_note'] ?: 'No note provided') ?></td>
                        <td class="status <?= htmlspecialchars($session['payment_status']) ?>"><?= $session['payment_status'] === 'paid' ? 'Confirmed' : htmlspecialchars(ucfirst($session['payment_status'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
