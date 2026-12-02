<?php
session_start();
date_default_timezone_set('Asia/Bangkok');

require_once 'db.php';

// หา user_id ที่ต้องล้างโทเคน "จำการเข้าสู่ระบบ"
$userId = (int)($_SESSION['user_id'] ?? 0);

if ($userId === 0 && !empty($_COOKIE['remember_me'])) {
    $parts = explode(':', (string)$_COOKIE['remember_me'], 2);
    $userId = (int)($parts[0] ?? 0);
}

// ลบโทเคน Remember Me ในฐานข้อมูล
if ($userId > 0) {
    try {
        $stmt = $pdo->prepare("
            UPDATE users
            SET remember_token_hash = NULL,
                remember_token_expires_at = NULL
            WHERE user_id = :user_id
        ");
        $stmt->execute(['user_id' => $userId]);
    } catch (Throwable $e) {
        error_log('Logout clear remember token error: ' . $e->getMessage());
    }
}

// ลบคุกกี้ Remember Me (ต้องใช้ path / ให้ตรงกับตอนตั้งค่า)
setcookie('remember_me', '', [
    'expires'  => time() - 3600,
    'path'     => '/',
    'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Lax',
]);
unset($_COOKIE['remember_me']);

// ล้างข้อมูล Session
$_SESSION = [];

// ลบ Session Cookie
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();

    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params['path'],
        $params['domain'],
        $params['secure'],
        $params['httponly']
    );
}

// ทำลาย Session
session_destroy();

// กลับไปหน้าเข้าสู่ระบบ
header('Location: index.php');
exit;