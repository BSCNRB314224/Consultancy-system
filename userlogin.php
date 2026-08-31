<?php
require_once 'db.php';
session_start();

$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $requestedRole = $_POST['role'] ?? '';

    if (!empty($email) && !empty($password) && in_array($requestedRole, ['admin', 'client', 'consultant'], true)) {
        try {
            // Highly optimized indexed scanning query
            $stmt = $pdo->prepare("SELECT id, name, password, role FROM users WHERE email = :email");
            $stmt->execute(['email' => $email]);
            $user = $stmt->fetch();

            if ($user && $user['role'] === $requestedRole && password_verify($password, $user['password'])) {
                // Instantiate the tracking session parameters
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['name'] = $user['name'];
                $_SESSION['role'] = $user['role'];

                // Explicit stakeholder routing logic
                if ($user['role'] === 'admin') {
                    header("Location: admin_dashboard.php");
                } elseif ($user['role'] === 'consultant') {
                    header("Location: consultant_dashboard.php");
                } else {
                    header("Location: dashboard.php");
                }
                exit;
            } else {
                $error = "Invalid email or password.";
            }
        } catch (PDOException $e) {
            $error = "An authentication error occurred.";
        }
    } else {
        $error = "Please provide both fields.";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Amani Therapy Services - Login</title>
    <style>
        body { font-family: 'Segoe UI', sans-serif; background-color: #f7f9f6; display: flex; justify-content: center; align-items: center; height: 100vh; margin: 0; }
        .card { background: white; padding: 2.5rem; border-radius: 12px; box-shadow: 0 4px 20px rgba(0,0,0,0.05); width: 100%; max-width: 400px; border-top: 5px solid #4a6b52; }
        h2 { color: #2d4031; margin-top: 0; }
        .input-group { margin-bottom: 1.25rem; }
        label { display: block; margin-bottom: 0.5rem; color: #4a6b52; font-size: 0.9rem; font-weight: 600; }
        input { width: 100%; padding: 0.75rem; border: 1px solid #dcdfdc; border-radius: 6px; box-sizing: border-box; font-size: 1rem; }
        button { width: 100%; padding: 0.75rem; background-color: #4a6b52; color: white; border: none; border-radius: 6px; font-size: 1rem; cursor: pointer; font-weight: bold; }
        button:hover { background-color: #3b5440; }
        .alert { padding: 0.75rem; border-radius: 6px; margin-bottom: 1rem; font-size: 0.9rem; background-color: #fdf2f2; color: #9b1c1c; }
        .link { text-align: center; margin-top: 1.25rem; font-size: 0.9rem; color: #6b7280; }
        .link a { color: #4a6b52; text-decoration: none; font-weight: bold; }
    </style>
</head>
<body>
    <div class="card">
        <h2>Welcome Back</h2>
        <?php if ($error): ?><div class="alert"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
        
        <form method="POST" action="login.php">
            <div class="input-group">
                <label>Email Address</label>
                <input type="email" name="email" required>
            </div>
            <div class="input-group">
                <label>Log In As</label>
                <select name="role" required>
                    <option value="" disabled selected>Select account type</option>
                    <option value="client">Client</option>
                    <option value="consultant">Consultant</option>
                    <option value="admin">Admin</option>
                </select>
            </div>
            <div class="input-group">
                <label>Password</label>
                <input type="password" name="password" required>
            </div>
            <button type="submit">Log In</button>
        </form>
        <div class="link">New stakeholder? <a href="register.php">Create Account</a></div>
    </div>
</body>
</html>