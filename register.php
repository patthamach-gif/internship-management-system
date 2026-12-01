
<?php
session_start();
date_default_timezone_set('Asia/Bangkok');
require_once 'db.php';

if (isset($_SESSION['user_id'])) {
    header('Location: dashboard.php');
    exit;
}

if (empty($_SESSION['register_csrf'])) {
    $_SESSION['register_csrf'] = bin2hex(random_bytes(32));
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    $fullname = trim($_POST['fullname'] ?? '');
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if (!is_string($token) || !hash_equals($_SESSION['register_csrf'], $token)) {
        $error = 'คำขอไม่ถูกต้อง กรุณาลองใหม่';
    } elseif (
        $fullname === '' || $username === '' ||
        $password === '' || $confirmPassword === ''
    ) {
        $error = 'กรุณากรอกข้อมูลให้ครบทุกช่อง';
    } elseif (mb_strlen($fullname, 'UTF-8') > 150) {
        $error = 'ชื่อ-นามสกุลต้องไม่เกิน 150 ตัวอักษร';
    } elseif (
        strlen($username) < 4 ||
        strlen($username) > 50 ||
        !preg_match('/^[a-zA-Z0-9_.-]+$/', $username)
    ) {
        $error = 'ชื่อผู้ใช้ต้องมี 4-50 ตัวอักษร ใช้ภาษาอังกฤษ ตัวเลข . _ -';
    } elseif (strlen($password) < 8) {
        $error = 'รหัสผ่านต้องมีอย่างน้อย 8 ตัวอักษร';
    } elseif ($password !== $confirmPassword) {
        $error = 'รหัสผ่านทั้งสองช่องไม่ตรงกัน';
    } else {
        try {
            $check = $pdo->prepare("
                SELECT user_id
                FROM users
                WHERE username = :username
                LIMIT 1
            ");
            $check->execute(['username' => $username]);

            if ($check->fetch()) {
                $error = 'ชื่อผู้ใช้นี้ถูกใช้งานแล้ว';
            } else {
                $insert = $pdo->prepare("
                    INSERT INTO users
                        (username, password, fullname, role, status)
                    VALUES
                        (:username, :password, :fullname, 'Student', 1)
                ");

                $insert->execute([
                    'username' => $username,
                    'password' => password_hash($password, PASSWORD_DEFAULT),
                    'fullname' => $fullname
                ]);

                unset($_SESSION['register_csrf']);

                header('Location: index.php?registered=1');
                exit;
            }
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                $error = 'ชื่อผู้ใช้นี้ถูกใช้งานแล้ว';
            } else {
                $error = 'ไม่สามารถสมัครสมาชิกได้ กรุณาลองใหม่';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>สมัครสมาชิก</title>
    <link rel="stylesheet" href="style.css?v=6">
</head>

<body class="auth-page register-page">

<div class="auth-wrapper">

    <section class="auth-brand">
        <div class="brand-decoration brand-decoration-one"></div>
        <div class="brand-decoration brand-decoration-two"></div>
        <div class="brand-decoration brand-decoration-three"></div>

        <div class="brand-content">
            <div class="brand-emblem">
                <svg viewBox="0 0 100 100" fill="none" xmlns="http://www.w3.org/2000/svg">
                    <path d="M50 5L84 17V45C84 67 70 84 50 95C30 84 16 67 16 45V17L50 5Z"
                          stroke="#DCEEFF" stroke-width="3.5"/>
                    <path d="M50 14L76 23V45C76 62 66 75 50 85C34 75 24 62 24 45V23L50 14Z"
                          stroke="#8FC8FF" stroke-width="1.5"/>
                    <path d="M33 65V43L50 32L67 43V65"
                          stroke="#FFFFFF" stroke-width="3"
                          stroke-linecap="round" stroke-linejoin="round"/>
                    <path d="M28 65H72M40 65V48M50 65V48M60 65V48"
                          stroke="#FFFFFF" stroke-width="3" stroke-linecap="round"/>
                    <path d="M45 32L50 23L55 32"
                          stroke="#8FC8FF" stroke-width="2.5"
                          stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
            </div>

            <div class="brand-heading">
                <h1>การพัฒนาระบบบันทึกการปฏิบัติงานนักศึกษาฝึกงาน</h1>
                <p>ศูนย์พิสูจน์หลักฐาน 3</p>
            </div>

            <div class="brand-line"></div>
        </div>

        <div class="brand-bottom">
            <span>INTERNSHIP MANAGEMENT SYSTEM</span>
            <span>FORENSIC SCIENCE</span>
        </div>
    </section>

    <section class="auth-form-panel">
        <div class="auth-form-content">

            <div class="auth-label">CREATE ACCOUNT</div>
            <h2 class="auth-title">สมัครสมาชิก</h2>
            <p class="auth-description">สร้างบัญชีสำหรับนักศึกษาฝึกงาน</p>

            <?php if ($error !== ''): ?>
                <div class="alert alert-danger">
                    <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>

            <form method="POST" action="">
                <input type="hidden" name="csrf_token"
                       value="<?= htmlspecialchars($_SESSION['register_csrf'], ENT_QUOTES, 'UTF-8') ?>">

                <div class="form-group">
                    <label for="fullname">ชื่อ-นามสกุล</label>
                    <div class="input-icon">
                        <span class="field-icon">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                 stroke-width="1.8" stroke-linecap="round">
                                <circle cx="12" cy="8" r="4"/>
                                <path d="M4 21c0-4.2 3.3-7 8-7s8 2.8 8 7"/>
                            </svg>
                        </span>
                        <input class="form-control" type="text" id="fullname"
                               name="fullname" placeholder="กรอกชื่อและนามสกุล"
                               value="<?= htmlspecialchars($_POST['fullname'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                               maxlength="150" autocomplete="name" required>
                    </div>
                </div>

                <div class="form-group">
                    <label for="username">ชื่อผู้ใช้</label>
                    <div class="input-icon">
                        <span class="field-icon">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                 stroke-width="1.8" stroke-linecap="round">
                                <circle cx="12" cy="8" r="4"/>
                                <path d="M4 21c0-4.2 3.3-7 8-7s8 2.8 8 7"/>
                            </svg>
                        </span>
                        <input class="form-control" type="text" id="username"
                               name="username" placeholder="ตั้งชื่อผู้ใช้"
                               value="<?= htmlspecialchars($_POST['username'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                               minlength="4" maxlength="50"
                               autocomplete="username" required>
                    </div>
                    <small class="field-hint">ภาษาอังกฤษ ตัวเลข และ . _ - ความยาว 4-50 ตัวอักษร</small>
                </div>

                <div class="form-group">
                    <label for="password">รหัสผ่าน</label>
                    <div class="input-icon">
                        <span class="field-icon">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                 stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                <rect x="4" y="10" width="16" height="11" rx="2"/>
                                <path d="M8 10V7a4 4 0 0 1 8 0v3"/>
                            </svg>
                        </span>
                        <input class="form-control" type="password" id="password"
                               name="password" placeholder="กำหนดรหัสผ่าน"
                               minlength="8" autocomplete="new-password" required>
                    </div>
                    <small class="field-hint">รหัสผ่านอย่างน้อย 8 ตัวอักษร</small>
                </div>

                <div class="form-group">
                    <label for="confirm_password">ยืนยันรหัสผ่าน</label>
                    <div class="input-icon">
                        <span class="field-icon">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                 stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                <rect x="4" y="10" width="16" height="11" rx="2"/>
                                <path d="M8 10V7a4 4 0 0 1 8 0v3"/>
                            </svg>
                        </span>
                        <input class="form-control" type="password"
                               id="confirm_password" name="confirm_password"
                               placeholder="กรอกรหัสผ่านอีกครั้ง"
                               minlength="8" autocomplete="new-password" required>
                    </div>
                </div>

                <button type="submit" class="btn-primary">
                    <span>สมัครสมาชิก</span>
                    <span class="button-arrow">→</span>
                </button>
            </form>

            <div class="auth-switch">
                มีบัญชีอยู่แล้ว?
                <a href="index.php">เข้าสู่ระบบ</a>
            </div>

        </div>
    </section>

</div>
</body>
</html>
