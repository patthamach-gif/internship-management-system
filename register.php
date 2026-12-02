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

// ปี พ.ศ. สำหรับท้ายหน้า
$buddhistYear = (int)date('Y') + 543;
?>
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#f1f4f9">
    <title>สมัครสมาชิก | ระบบบันทึกการปฏิบัติงานของนักศึกษาฝึกงาน ศูนย์พิสูจน์หลักฐาน 3</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Prompt:wght@400;500;600;700&display=swap" rel="stylesheet">

    <style>
        :root {
            --accent: #0fb39a;
            --accent-dark: #0c9a85;
            --navy: #0f3a6b;
            --navy-deep: #0a2350;
            --text: #1f2937;
            --muted: #6b7587;
            --border: #d9dee8;
            --bg: #f1f4f9;
        }

        * { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; }

        body.login-page {
            min-height: 100vh;
            min-height: 100dvh;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 24px 16px;
            padding-top: max(24px, env(safe-area-inset-top));
            padding-bottom: max(24px, env(safe-area-inset-bottom));
            color: var(--text);
            font-family: 'Prompt', 'Noto Sans Thai', 'Sarabun', Tahoma, sans-serif;
            background:
                radial-gradient(900px 380px at 50% -8%, #e2eaf6 0%, transparent 70%),
                var(--bg);
            -webkit-text-size-adjust: 100%;
        }

        /* ---------- การ์ด ---------- */
        .login-card {
            width: 100%;
            max-width: 430px;
            padding: 36px 32px 28px;
            background: #fff;
            border-radius: 14px;
            box-shadow:
                0 1px 2px rgba(20, 30, 60, .05),
                0 14px 36px rgba(20, 30, 60, .08);
            animation: cardIn .45s ease-out both;
        }

        .login-head {
            text-align: center;
            margin-bottom: 26px;
        }

        .login-emblem {
            width: 68px;
            height: 68px;
            margin: 0 auto 18px;
            padding: 13px;
            border-radius: 50%;
            background: linear-gradient(160deg, var(--navy-deep) 0%, #14508a 100%);
            box-shadow: 0 8px 20px rgba(15, 58, 107, .28);
        }

        .login-emblem svg { display: block; width: 100%; height: 100%; }

        .login-title {
            margin: 0 0 10px;
            font-size: 1.45rem;
            font-weight: 600;
            letter-spacing: -.005em;
        }

        .login-sub {
            margin: 0;
            font-size: .92rem;
            line-height: 1.6;
        }

        .login-sub .sys {
            display: block;
            font-weight: 500;
            color: #46536b;
        }

        .login-sub .org {
            display: block;
            margin-top: 2px;
            font-weight: 600;
            color: var(--accent-dark);
        }

        /* ---------- แจ้งเตือน ---------- */
        .login-alert {
            margin-bottom: 18px;
            padding: 11px 14px;
            border-radius: 8px;
            font-size: .88rem;
            line-height: 1.5;
        }

        .login-alert.error   { background: #fdecec; color: #b42318; border: 1px solid #f7caca; }
        .login-alert.success { background: #e8f8f3; color: #0b7a5f; border: 1px solid #bfe9dc; }

        /* ---------- ฟอร์ม ---------- */
        .login-field { margin-bottom: 16px; }

        .login-field label {
            display: block;
            margin-bottom: 7px;
            font-size: .88rem;
            font-weight: 500;
            color: #2b3a55;
        }

        .field-hint {
            display: block;
            margin-top: 6px;
            font-size: .78rem;
            line-height: 1.5;
            color: var(--muted);
        }

        .login-input { position: relative; }

        .login-input .lead-icon {
            position: absolute;
            top: 50%; left: 14px;
            width: 18px; height: 18px;
            transform: translateY(-50%);
            color: #9aa5b8;
            pointer-events: none;
            transition: color .15s;
        }

        .login-input input[type="text"],
        .login-input input[type="password"] {
            display: block;
            width: 100%;
            height: 48px;
            padding: 0 14px 0 42px;
            border: 1px solid var(--border);
            border-radius: 8px;
            background: #fff;
            color: var(--text);
            font-family: inherit;
            font-size: 16px; /* กัน iPhone ซูมเอง */
            outline: none;
            transition: border-color .15s, box-shadow .15s;
        }

        .login-input input::placeholder { color: #a9b1c0; }

        .login-input input:focus {
            border-color: var(--accent);
            box-shadow: 0 0 0 3px rgba(15, 179, 154, .15);
        }

        .login-input:focus-within .lead-icon { color: var(--accent-dark); }

        .login-input.has-toggle input { padding-right: 52px; }

        .password-toggle {
            position: absolute;
            top: 50%; right: 6px;
            transform: translateY(-50%);
            width: 38px; height: 38px;
            padding: 0;
            border: 0;
            border-radius: 8px;
            background: transparent;
            color: #7b8aa0;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            -webkit-tap-highlight-color: transparent;
        }

        .password-toggle:hover { color: var(--accent-dark); background: rgba(15, 179, 154, .08); }
        .password-toggle:focus-visible { outline: 2px solid var(--accent); outline-offset: 1px; }
        .password-toggle svg { display: block; width: 20px; height: 20px; }

        /* ปุ่ม */
        .login-submit {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 100%;
            height: 50px;
            margin-top: 22px;
            border: 0;
            border-radius: 8px;
            background: var(--accent);
            color: #fff;
            font-family: inherit;
            font-size: 1rem;
            font-weight: 600;
            letter-spacing: .01em;
            cursor: pointer;
            box-shadow: 0 6px 16px rgba(15, 179, 154, .28);
            transition: background .15s, transform .1s, box-shadow .15s;
            -webkit-tap-highlight-color: transparent;
        }

        .login-submit:hover  { background: var(--accent-dark); box-shadow: 0 8px 20px rgba(15, 179, 154, .36); }
        .login-submit:active { transform: scale(.985); }
        .login-submit:focus-visible { outline: 3px solid rgba(15, 179, 154, .35); outline-offset: 2px; }

        .login-switch {
            margin-top: 22px;
            padding-top: 18px;
            border-top: 1px solid #eef1f6;
            text-align: center;
            font-size: .9rem;
            color: var(--muted);
        }

        .login-switch a {
            display: inline-block;
            padding: 4px 2px;
            color: var(--accent-dark);
            font-weight: 600;
            text-decoration: none;
        }

        .login-switch a:hover { text-decoration: underline; }

        .login-foot {
            margin-top: 18px;
            text-align: center;
            font-size: .78rem;
            color: #98a2b5;
        }

        /* ---------- มือถือ ---------- */
        @media (max-width: 520px) {
            body.login-page {
                justify-content: flex-start;
                padding: 16px 12px 24px;
                padding-top: max(16px, env(safe-area-inset-top));
            }

            .login-card { padding: 30px 20px 22px; border-radius: 16px; }
            .login-emblem { width: 62px; height: 62px; padding: 12px; margin-bottom: 14px; }
            .login-title { font-size: 1.35rem; }
        }

        @media (max-width: 360px) {
            .login-card { padding: 26px 16px 20px; }
        }

        @keyframes cardIn {
            from { opacity: 0; transform: translateY(14px); }
            to   { opacity: 1; transform: translateY(0); }
        }

        @media (prefers-reduced-motion: reduce) {
            .login-card { animation: none; }
        }
    </style>
</head>

<body class="login-page">

<main class="login-card">

    <div class="login-head">
        <div class="login-emblem">
            <svg viewBox="0 0 100 100" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                <path d="M50 5L84 17V45C84 67 70 84 50 95C30 84 16 67 16 45V17L50 5Z" stroke="#E3C98A" stroke-width="3.5"/>
                <path d="M50 14L76 23V45C76 62 66 75 50 85C34 75 24 62 24 45V23L50 14Z" stroke="#BFD9F5" stroke-width="1.5"/>
                <path d="M33 65V43L50 32L67 43V65" stroke="#FFFFFF" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
                <path d="M28 65H72M40 65V48M50 65V48M60 65V48" stroke="#FFFFFF" stroke-width="3" stroke-linecap="round"/>
                <path d="M45 32L50 23L55 32" stroke="#E3C98A" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
            </svg>
        </div>

        <h1 class="login-title">สมัครสมาชิก</h1>
        <p class="login-sub">
            <span class="sys">ระบบบันทึกการปฏิบัติงานของนักศึกษาฝึกงาน</span>
            <span class="org">ศูนย์พิสูจน์หลักฐาน 3</span>
        </p>
    </div>

    <?php if ($error !== ''): ?>
        <div class="login-alert error" role="alert">
            <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <form method="POST" action="">
        <input
            type="hidden"
            name="csrf_token"
            value="<?= htmlspecialchars($_SESSION['register_csrf'], ENT_QUOTES, 'UTF-8') ?>"
        >

        <!-- ชื่อ-นามสกุล -->
        <div class="login-field">
            <label for="fullname">ชื่อ-นามสกุล</label>
            <div class="login-input">
                <svg class="lead-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true">
                    <circle cx="12" cy="8" r="4"/>
                    <path d="M4 21c0-4.2 3.3-7 8-7s8 2.8 8 7"/>
                </svg>
                <input
                    type="text"
                    id="fullname"
                    name="fullname"
                    placeholder="ป้อนชื่อและนามสกุล"
                    value="<?= htmlspecialchars($_POST['fullname'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                    maxlength="150"
                    autocomplete="name"
                    required
                >
            </div>
        </div>

        <!-- ชื่อผู้ใช้ -->
        <div class="login-field">
            <label for="username">ชื่อผู้ใช้</label>
            <div class="login-input">
                <svg class="lead-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true">
                    <circle cx="12" cy="8" r="4"/>
                    <path d="M4 21c0-4.2 3.3-7 8-7s8 2.8 8 7"/>
                </svg>
                <input
                    type="text"
                    id="username"
                    name="username"
                    placeholder="ตั้งชื่อผู้ใช้"
                    value="<?= htmlspecialchars($_POST['username'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                    minlength="4"
                    maxlength="50"
                    autocomplete="username"
                    autocapitalize="none"
                    autocorrect="off"
                    spellcheck="false"
                    required
                >
            </div>
            <small class="field-hint">ภาษาอังกฤษ ตัวเลข และ . _ - ความยาว 4-50 ตัวอักษร</small>
        </div>

        <!-- รหัสผ่าน -->
        <div class="login-field">
            <label for="password">รหัสผ่าน</label>
            <div class="login-input has-toggle">
                <svg class="lead-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <rect x="4" y="10" width="16" height="11" rx="2"/>
                    <path d="M8 10V7a4 4 0 0 1 8 0v3"/>
                    <path d="M12 14v3"/>
                </svg>
                <input
                    type="password"
                    id="password"
                    name="password"
                    placeholder="กำหนดรหัสผ่าน"
                    minlength="8"
                    autocomplete="new-password"
                    required
                >
                <button type="button" class="password-toggle" data-target="password"
                        aria-label="แสดงรหัสผ่าน" aria-pressed="false" title="แสดงรหัสผ่าน">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/>
                        <circle cx="12" cy="12" r="3"/>
                    </svg>
                </button>
            </div>
            <small class="field-hint">รหัสผ่านอย่างน้อย 8 ตัวอักษร</small>
        </div>

        <!-- ยืนยันรหัสผ่าน -->
        <div class="login-field">
            <label for="confirm_password">ยืนยันรหัสผ่าน</label>
            <div class="login-input has-toggle">
                <svg class="lead-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <rect x="4" y="10" width="16" height="11" rx="2"/>
                    <path d="M8 10V7a4 4 0 0 1 8 0v3"/>
                    <path d="M12 14v3"/>
                </svg>
                <input
                    type="password"
                    id="confirm_password"
                    name="confirm_password"
                    placeholder="ป้อนรหัสผ่านอีกครั้ง"
                    minlength="8"
                    autocomplete="new-password"
                    required
                >
                <button type="button" class="password-toggle" data-target="confirm_password"
                        aria-label="แสดงรหัสผ่าน" aria-pressed="false" title="แสดงรหัสผ่าน">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/>
                        <circle cx="12" cy="12" r="3"/>
                    </svg>
                </button>
            </div>
        </div>

        <button type="submit" class="login-submit">สมัครสมาชิก</button>
    </form>

    <div class="login-switch">
        มีบัญชีอยู่แล้ว?
        <a href="index.php">เข้าสู่ระบบ</a>
    </div>

</main>

<footer class="login-foot">
    © <?= $buddhistYear ?> ศูนย์พิสูจน์หลักฐาน 3
</footer>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const eyeOpen = `
        <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/>
        <circle cx="12" cy="12" r="3"/>
    `;

    const eyeClosed = `
        <path d="M3 3L21 21"/>
        <path d="M10.6 10.6a2 2 0 0 0 2.8 2.8"/>
        <path d="M9.9 5.2A10.8 10.8 0 0 1 12 5c6.5 0 10 7 10 7a13.5 13.5 0 0 1-3 3.8"/>
        <path d="M6.2 6.2C3.5 8 2 12 2 12s3.5 7 10 7c1.4 0 2.6-.3 3.7-.8"/>
    `;

    document.querySelectorAll('.password-toggle').forEach(function (btn) {
        const input = document.getElementById(btn.dataset.target);
        const icon = btn.querySelector('svg');
        if (!input || !icon) return;

        btn.addEventListener('click', function () {
            const show = input.type === 'password';

            input.type = show ? 'text' : 'password';
            icon.innerHTML = show ? eyeClosed : eyeOpen;

            const label = show ? 'ซ่อนรหัสผ่าน' : 'แสดงรหัสผ่าน';
            btn.setAttribute('aria-label', label);
            btn.setAttribute('title', label);
            btn.setAttribute('aria-pressed', show ? 'true' : 'false');
        });
    });
});
</script>

</body>
</html>