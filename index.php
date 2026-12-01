<?php
session_start();
date_default_timezone_set('Asia/Bangkok');

require_once 'db.php';

// สร้าง CSRF Token
if (empty($_SESSION['login_csrf'])) {
    $_SESSION['login_csrf'] = bin2hex(random_bytes(32));
}

$error = '';
$success = '';

if (isset($_GET['registered']) && $_GET['registered'] === '1') {
    $success = 'สมัครสมาชิกสำเร็จ กรุณาเข้าสู่ระบบ';
}

// ประมวลผลการเข้าสู่ระบบ
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? '';
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    if (
        !is_string($token) ||
        !hash_equals($_SESSION['login_csrf'], $token)
    ) {
        $error = 'คำขอไม่ถูกต้อง กรุณาลองใหม่';

    } elseif ($username === '' || $password === '') {
        $error = 'กรุณากรอกชื่อผู้ใช้และรหัสผ่าน';

    } else {

        try {
            $stmt = $pdo->prepare("
                SELECT
                    user_id,
                    username,
                    password,
                    fullname,
                    role,
                    status
                FROM users
                WHERE username = :username
                LIMIT 1
            ");

            $stmt->execute([
                'username' => $username
            ]);

            $user = $stmt->fetch();

            $authenticated = false;

            if ($user && (int)$user['status'] === 1) {

                $passwordInfo = password_get_info($user['password']);

                // ตรวจสอบรหัสผ่านแบบ Hash
                if ($passwordInfo['algo'] !== null) {

                    $authenticated = password_verify(
                        $password,
                        $user['password']
                    );

                } else {

                    // รองรับรหัสผ่านแบบเก่าที่ยังไม่ได้ Hash
                    if (hash_equals(
                        (string)$user['password'],
                        $password
                    )) {

                        $authenticated = true;

                        // เปลี่ยนรหัสผ่านเดิมเป็น Hash
                        $update = $pdo->prepare("
                            UPDATE users
                            SET password = :password
                            WHERE user_id = :user_id
                        ");

                        $update->execute([
                            'password' => password_hash(
                                $password,
                                PASSWORD_DEFAULT
                            ),
                            'user_id' => $user['user_id']
                        ]);
                    }
                }
            }

            if (!$authenticated) {

                $error = 'ชื่อผู้ใช้หรือรหัสผ่านไม่ถูกต้อง หรือบัญชีถูกระงับ';

            } elseif (!in_array(
                $user['role'],
                ['Admin', 'Staff', 'Student'],
                true
            )) {

                $error = 'บัญชีนี้ไม่มีสิทธิ์เข้าใช้งาน';

            } else {

                // ป้องกัน Session Fixation
                session_regenerate_id(true);

                // บันทึกข้อมูล Session
                $_SESSION['user_id'] = $user['user_id'];
                $_SESSION['username'] = $user['username'];
                $_SESSION['fullname'] = $user['fullname'];
                $_SESSION['role'] = $user['role'];

                // ล้าง Remember Token เดิม
                $clearToken = $pdo->prepare("
                    UPDATE users
                    SET remember_token_hash = NULL,
                        remember_token_expires_at = NULL
                    WHERE user_id = :user_id
                ");

                $clearToken->execute([
                    'user_id' => $user['user_id']
                ]);

                header('Location: dashboard.php');
                exit;
            }

        } catch (PDOException $e) {

            $error = 'ไม่สามารถเข้าสู่ระบบได้ กรุณาลองใหม่';

        }
    }
}
?>

<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>เข้าสู่ระบบ</title>

    <link rel="stylesheet" href="style.css?v=6">
</head>

<body class="auth-page">

<div class="auth-wrapper">

    <!-- ส่วนแสดงชื่อระบบ -->
    <section class="auth-brand">

        <div class="brand-decoration brand-decoration-one"></div>
        <div class="brand-decoration brand-decoration-two"></div>
        <div class="brand-decoration brand-decoration-three"></div>

        <div class="brand-content">

            <div class="brand-emblem">

                <svg
                    viewBox="0 0 100 100"
                    fill="none"
                    xmlns="http://www.w3.org/2000/svg"
                >
                    <path
                        d="M50 5L84 17V45C84 67 70 84 50 95C30 84 16 67 16 45V17L50 5Z"
                        stroke="#DCEEFF"
                        stroke-width="3.5"
                    />

                    <path
                        d="M50 14L76 23V45C76 62 66 75 50 85C34 75 24 62 24 45V23L50 14Z"
                        stroke="#8FC8FF"
                        stroke-width="1.5"
                    />

                    <path
                        d="M33 65V43L50 32L67 43V65"
                        stroke="#FFFFFF"
                        stroke-width="3"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                    />

                    <path
                        d="M28 65H72M40 65V48M50 65V48M60 65V48"
                        stroke="#FFFFFF"
                        stroke-width="3"
                        stroke-linecap="round"
                    />

                    <path
                        d="M45 32L50 23L55 32"
                        stroke="#8FC8FF"
                        stroke-width="2.5"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                    />
                </svg>

            </div>

            <div class="brand-heading">

                <h1>
                    การพัฒนาระบบบันทึกการปฏิบัติงานนักศึกษาฝึกงาน
                </h1>

                <p>ศูนย์พิสูจน์หลักฐาน 3</p>

            </div>

            <div class="brand-line"></div>

        </div>

        <div class="brand-bottom">

            <span>INTERNSHIP MANAGEMENT SYSTEM</span>
            <span>FORENSIC SCIENCE</span>

        </div>

    </section>

    <!-- ส่วนเข้าสู่ระบบ -->
    <section class="auth-form-panel">

        <div class="auth-form-content">

            <div class="auth-label">WELCOME BACK</div>

            <h2 class="auth-title">เข้าสู่ระบบ</h2>

            <p class="auth-description">
                กรุณากรอกชื่อผู้ใช้และรหัสผ่าน
            </p>

            <?php if ($error !== ''): ?>

                <div class="alert alert-danger">
                    <?= htmlspecialchars(
                        $error,
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>
                </div>

            <?php endif; ?>

            <?php if ($success !== ''): ?>

                <div class="alert alert-success">
                    <?= htmlspecialchars(
                        $success,
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>
                </div>

            <?php endif; ?>

            <form method="POST" action="">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= htmlspecialchars(
                        $_SESSION['login_csrf'],
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>"
                >

                <!-- ชื่อผู้ใช้ -->
                <div class="form-group">

                    <label for="username">ชื่อผู้ใช้</label>

                    <div class="input-icon">

                        <span class="field-icon">

                            <svg
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="1.8"
                                stroke-linecap="round"
                            >
                                <circle cx="12" cy="8" r="4"/>
                                <path d="M4 21c0-4.2 3.3-7 8-7s8 2.8 8 7"/>
                            </svg>

                        </span>

                        <input
                            class="form-control"
                            type="text"
                            id="username"
                            name="username"
                            placeholder="กรอกชื่อผู้ใช้"
                            value="<?= htmlspecialchars(
                                $_POST['username'] ?? '',
                                ENT_QUOTES,
                                'UTF-8'
                            ) ?>"
                            autocomplete="username"
                            required
                        >

                    </div>

                </div>

                <!-- รหัสผ่าน -->
                <div class="form-group">

                    <label for="password">รหัสผ่าน</label>

                    <div class="input-icon">

                        <span class="field-icon">

                            <svg
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="1.8"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                            >
                                <rect x="4" y="10" width="16" height="11" rx="2"/>
                                <path d="M8 10V7a4 4 0 0 1 8 0v3"/>
                                <path d="M12 14v3"/>
                            </svg>

                        </span>

                        <input
                            class="form-control"
                            type="password"
                            id="password"
                            name="password"
                            placeholder="กรอกรหัสผ่าน"
                            autocomplete="current-password"
                            required
                        >

                    </div>

                </div>

                <!-- ลืมรหัสผ่าน -->
                <div class="forgot-row">

                    <a href="forgot-password.php">
                        ลืมรหัสผ่าน?
                    </a>

                </div>

                <!-- ปุ่มเข้าสู่ระบบ -->
                <button type="submit" class="btn-primary">

                    <span>เข้าสู่ระบบ</span>

                    <span class="button-arrow">→</span>

                </button>

            </form>

            <div class="auth-switch">

                ยังไม่มีบัญชี?

                <a href="register.php">สมัครสมาชิก</a>

            </div>

        </div>

    </section>

</div>

</body>
</html>