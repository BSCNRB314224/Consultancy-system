<?php
require_once 'db.php';
session_start();

$error = null;
$success = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = trim($_POST['name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    if (!empty($name) && !empty($email) && !empty($password)) {
        try {
            // Check if email already exists
            $checkStmt = $pdo->prepare("SELECT id FROM users WHERE email = :email");
            $checkStmt->execute(['email' => $email]);
            
            if ($checkStmt->fetch()) {
                $error = "This email is already registered.";
            } else {
                // Securely hash password for high scalability protection
                $hashedPassword = password_hash($password, PASSWORD_BCRYPT);
                
                $insertStmt = $pdo->prepare("INSERT INTO users (name, email, password, role) VALUES (:name, :email, :password, 'client')");
                $insertStmt->execute([
                    'name' => $name,
                    'email' => $email,
                    'password' => $hashedPassword
                ]);
                audit_event($pdo, 'client_registered', 'user', (int)$pdo->lastInsertId(), ['name' => $name, 'email' => $email, 'role' => 'client']);
                
                $success = "Registration successful! You can now log in.";
            }
        } catch (PDOException $e) {
            $error = "Database error occurred. Please try again later.";
        }
    } else {
        $error = "Please fill in all fields.";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Amani Therapy Services - Register</title>
    <style>
        body { font-family: 'Segoe UI', sans-serif; background-color: #f7f9f6; display: flex; justify-content: center; align-items: center; height: 100vh; margin: 0; }
        .card { background: white; padding: 2.5rem; border-radius: 12px; box-shadow: 0 4px 20px rgba(0,0,0,0.05); width: 100%; max-width: 400px; border-top: 5px solid #4a6b52; }
        h2 { color: #2d4031; margin-top: 0; }
        .input-group { margin-bottom: 1.25rem; }
        label { display: block; margin-bottom: 0.5rem; color: #4a6b52; font-size: 0.9rem; font-weight: 600; }
        input { width: 100%; padding: 0.75rem; border: 1px solid #dcdfdc; border-radius: 6px; box-sizing: border-box; font-size: 1rem; }
        input:focus { border-color: #4a6b52; outline: none; }
        button { width: 100%; padding: 0.75rem; background-color: #4a6b52; color: white; border: none; border-radius: 6px; font-size: 1rem; cursor: pointer; font-weight: bold; }
        button:hover { background-color: #3b5440; }
        .alert { padding: 0.75rem; border-radius: 6px; margin-bottom: 1rem; font-size: 0.9rem; }
        .error { background-color: #fdf2f2; color: #9b1c1c; }
        .success { background-color: #f3faf7; color: #046c4e; }
        .link { text-align: center; margin-top: 1.25rem; font-size: 0.9rem; color: #6b7280; }
        .link a { color: #4a6b52; text-decoration: none; font-weight: bold; }
    </style>
</</head>
<body>
    <div class="card">
        <h2>Create Account</h2>
        <?php if ($error): ?><div class="alert error"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
        <?php if ($success): ?><div class="alert success"><?php echo htmlspecialchars($success); ?></div><?php endif; ?>
        
        <form method="POST" action="register.php">
            <div class="input-group">
                <label>Full Name</label>
                <input type="text" name="name" required>
            </div>
            <div class="input-group">
                <label>Email Address</label>
                <input type="email" name="email" required>
            </div>
            <div class="input-group">
                <label>Password</label>
                <input type="password" name="password" required>
            </div>
            <button type="submit">Sign Up</button>
        </form>
        <div class="link">Already have an account? <a href="login.php">Log In</a></div>
    </div>
</body>
</html>