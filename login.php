<?php
session_start();
require_once 'db.php';

// Auto-seed demo accounts if not present
try {
    $stmtClientCheck = $pdo->prepare("SELECT COUNT(*) FROM users WHERE email = 'arnold@example.com'");
    $stmtClientCheck->execute();
    if ($stmtClientCheck->fetchColumn() == 0) {
        $clientPassword = password_hash('arnold123', PASSWORD_BCRYPT);
        $insertClient = $pdo->prepare("INSERT INTO users (name, email, password, role) VALUES ('Arnold', 'arnold@example.com', ?, 'client')");
        $insertClient->execute([$clientPassword]);
    }

    $stmtAdminCheck = $pdo->prepare("SELECT COUNT(*) FROM users WHERE email = 'admin@example.com'");
    $stmtAdminCheck->execute();
    if ($stmtAdminCheck->fetchColumn() == 0) {
        $adminPassword = password_hash('admin123', PASSWORD_BCRYPT);
        $insertAdmin = $pdo->prepare("INSERT INTO users (name, email, password, role) VALUES ('Admin User', 'admin@example.com', ?, 'admin')");
        $insertAdmin->execute([$adminPassword]);
    }

} catch (Exception $e) {
    // Silent fail if seeding fails, so it doesn't block loading
}

$error = null;
$success = isset($_SESSION['register_success']) ? $_SESSION['register_success'] : null;
unset($_SESSION['register_success']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = filter_input(INPUT_POST, 'email', FILTER_SANITIZE_EMAIL);
    $password = $_POST['password'] ?? '';
    $requestedRole = $_POST['role'] ?? '';

    if (empty($email) || empty($password) || !in_array($requestedRole, ['admin', 'client', 'consultant'], true)) {
        $error = "Please fill in all fields.";
    } else {
        try {
            $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
            $stmt->execute([$email]);
            $user = $stmt->fetch();

            if ($user && $user['role'] === $requestedRole && password_verify($password, $user['password'])) {
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['name'] = $user['name'];
                $_SESSION['role'] = $user['role'];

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
        } catch (Exception $e) {
            $error = "An error occurred: " . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Amani Therapy Services - Login</title>
    
    <!-- Google Fonts for typography -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700&family=Playfair+Display:ital,wght@0,400;0,600;1,400&display=swap" rel="stylesheet">
    
    <style>
        :root {
            --bg-primary: #F7F9F6;
            --bg-surface: #FFFFFF;
            --text-primary: #2B3D34;
            --text-secondary: #5F7466;
            --accent-primary: #4A6E58;
            --accent-hover: #3B5846;
            --accent-light: #EBF2EC;
            --border-color: #E2E9E4;
            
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
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }

        .login-card {
            background-color: var(--bg-surface);
            border-radius: 24px;
            padding: 40px;
            width: 100%;
            max-width: 450px;
            box-shadow: var(--shadow-medium);
            border: 1px solid var(--border-color);
            animation: fadeInUp 0.6s ease;
        }

        .logo-section {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            margin-bottom: 24px;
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
            font-size: 1.10rem;
        }

        .logo-text {
            font-weight: 600;
            font-size: 1.25rem;
            letter-spacing: -0.5px;
        }

        .card-header {
            text-align: center;
            margin-bottom: 30px;
        }

        .card-title {
            font-family: var(--font-serif);
            font-size: 1.8rem;
            font-weight: 500;
            margin-bottom: 8px;
        }

        .card-subtitle {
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
            padding: 14px 16px;
            border-radius: 12px;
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

        .btn-submit {
            width: 100%;
            background-color: var(--accent-primary);
            color: white;
            border: none;
            padding: 14px;
            border-radius: 12px;
            font-family: var(--font-sans);
            font-size: 1rem;
            font-weight: 600;
            cursor: pointer;
            transition: var(--transition-smooth);
            margin-top: 10px;
        }

        .btn-submit:hover {
            background-color: var(--accent-hover);
        }

        /* Banner alerts */
        .alert {
            padding: 12px 16px;
            border-radius: 12px;
            font-size: 0.9rem;
            margin-bottom: 24px;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .alert.error {
            background-color: #FDF2F2;
            color: #9B1C1C;
            border: 1px solid #FDE2E2;
        }

        .alert.success {
            background-color: #EBF5EF;
            color: #2F593F;
            border: 1px solid #D6E8DC;
        }

        .demo-panel {
            background-color: var(--accent-light);
            border-radius: 12px;
            padding: 16px;
            margin-top: 28px;
            border: 1px dashed #CDE2D4;
        }

        .demo-title {
            font-size: 0.8rem;
            font-weight: 700;
            text-transform: uppercase;
            color: var(--accent-primary);
            margin-bottom: 8px;
            letter-spacing: 0.5px;
        }

        .demo-credentials {
            font-size: 0.85rem;
            color: var(--text-secondary);
            margin-bottom: 4px;
        }

        .demo-credentials code {
            font-weight: 600;
            background-color: #FFFFFF;
            padding: 2px 6px;
            border-radius: 4px;
            border: 1px solid var(--border-color);
        }

        .card-footer {
            text-align: center;
            margin-top: 24px;
            font-size: 0.9rem;
        }

        .card-footer a {
            color: var(--accent-primary);
            text-decoration: none;
            font-weight: 600;
        }

        .card-footer a:hover {
            color: var(--accent-hover);
            text-decoration: underline;
        }

        @keyframes fadeInUp {
            from { opacity: 0; transform: translateY(20px); }
            to { opacity: 1; transform: translateY(0); }
        }
    </style>
</head>
<body>

    <div class="login-card">
        <div class="logo-section">
            <span class="logo-text">Amani Therapy Services</span>
        </div>

        <div class="card-header">
            <h1 class="card-title">Welcome back</h1>
            <p class="card-subtitle">Login to access your personalized support workspace</p>
        </div>

        <?php if ($error): ?>
            <div class="alert error">
                <span>⚠️ <?= htmlspecialchars($error) ?></span>
            </div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="alert success">
                <span>✓ <?= htmlspecialchars($success) ?></span>
            </div>
        <?php endif; ?>

        <form action="login.php" method="POST">
            <div class="form-group">
                <label for="email" class="form-label">Email Address</label>
                <input type="email" class="form-control" name="email" id="email" required placeholder="name@example.com">
            </div>

            <div class="form-group">
                <label for="role" class="form-label">Log in as</label>
                <select class="form-control" name="role" id="role" required>
                    <option value="" disabled selected>Select account type</option>
                    <option value="client">Client</option>
                    <option value="consultant">Consultant</option>
                    <option value="admin">Admin</option>
                </select>
            </div>

            <div class="form-group">
                <label for="password" class="form-label">Password</label>
                <input type="password" class="form-control" name="password" id="password" required placeholder="••••••••">
            </div>

            <button type="submit" class="btn-submit">Login</button>
        </form>

        <div class="card-footer">
            <p>Don't have an account? <a href="register.php">Create Account</a></p>
        </div>
    </div>

</body>
</html>
