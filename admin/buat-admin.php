<?php
require_once __DIR__ . '/../config/database.php';

$email = 'studio@pastpresentfurther.com'; // Bisa kamu ganti
$password = 'ppf303030'; // Password yang kamu minta
$hashedPassword = password_hash($password, PASSWORD_DEFAULT);

try {
    $stmt = $pdo->prepare("
        INSERT INTO users (full_name, email, password, role, is_active, created_at, updated_at) 
        VALUES ('pastpresent', :email, :password, 'admin', 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
    ");
    
    $stmt->execute([
        'email' => $email,
        'password' => $hashedPassword
    ]);

    echo "Akun admin berhasil dibuat!<br>";
    echo "Email: " . $email . "<br>";
    echo "Password: " . $password . "<br><br>";
    echo "<strong></strong>";

} catch (Throwable $e) {
    echo "Gagal membuat akun admin: " . $e->getMessage();
}
?>
