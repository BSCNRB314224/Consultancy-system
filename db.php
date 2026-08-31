<?php
date_default_timezone_set('Africa/Nairobi');

$host = 'localhost';
$db   = 'consultancy_db';
$user = 'root';
$pass = ''; // Leave blank if you haven't set a password in XAMPP phpMyAdmin
$charset = 'utf8mb4';

$dsn = "mysql:host=$host;dbname=$db;charset=$charset";
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
     $pdo = new PDO($dsn, $user, $pass, $options);
} catch (\PDOException $e) {
     $msg = $e->getMessage();
     if (stripos($msg, 'could not find driver') !== false) {
          // Try a mysqli fallback so the app can still function in environments
          // where PDO MySQL isn't available but the mysqli extension is.
          $mysqli = @new mysqli($host, $user, $pass, $db);
          if ($mysqli && $mysqli->connect_errno === 0) {
               // Expose both variables so other files can choose which to use.
               $pdo = null;
               // Set charset to utf8mb4
               $mysqli->set_charset('utf8mb4');
          } else {
               $hint = "PDO MySQL driver not enabled and mysqli connection failed.\n" .
                         "Open your PHP configuration (php.ini) and enable the pdo_mysql extension, e.g. uncomment extension=pdo_mysql or extension=php_pdo_mysql.dll.\n" .
                         "For XAMPP the file is usually at C:\\Program Files (x86)\\xammp\\php\\php.ini — then restart Apache/XAMPP.\n" .
                         "mysqli connect error: " . ($mysqli ? $mysqli->connect_error : 'unknown');
               die(nl2br(htmlspecialchars($hint)));
          }
     } else {
          throw new \PDOException($msg, (int)$e->getCode());
     }
}

/** Record a tamper-evident audit block for a business change. */
function audit_event(PDO $pdo, string $action, string $entity, ?int $entityId = null, array $details = []): void
{
     $previousStmt = $pdo->query("SELECT block_hash FROM audit_blocks ORDER BY id DESC LIMIT 1 FOR UPDATE");
     $previousHash = $previousStmt->fetchColumn() ?: str_repeat('0', 64);
     $actorId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
     $actorRole = $_SESSION['role'] ?? 'system';
     $createdAt = (new DateTimeImmutable())->format('Y-m-d H:i:s.u');
     $payload = json_encode([
          'previous_hash' => $previousHash,
          'actor_id' => $actorId,
          'actor_role' => $actorRole,
          'action' => $action,
          'entity' => $entity,
          'entity_id' => $entityId,
          'details' => $details,
          'created_at' => $createdAt,
     ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
     $blockHash = hash('sha256', $payload);
     $stmt = $pdo->prepare("INSERT INTO audit_blocks (previous_hash, block_hash, actor_id, actor_role, action, entity, entity_id, details, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
     $stmt->execute([$previousHash, $blockHash, $actorId, $actorRole, $action, $entity, $entityId, $payload, $createdAt]);
}
?>