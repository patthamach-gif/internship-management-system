
<?php
session_start();
date_default_timezone_set('Asia/Bangkok');

// อนุญาตให้ออกจากระบบด้วย POST เท่านั้น
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

// ตรวจสอบ CSRF Token
$token = $_POST['csrf_token'] ?? '';
$sessionToken = $_SESSION['dashboard_csrf'] ?? '';

if (
    !is_string($token) ||
    !is_string($sessionToken) ||
    $sessionToken === '' ||
    !hash_equals($sessionToken, $token)
) {
    http_response_code(403);
    exit('คำขอไม่ถูกต้อง กรุณากลับไปลองใหม่');
}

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
