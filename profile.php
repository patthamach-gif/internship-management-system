<?php
session_start();
date_default_timezone_set('Asia/Bangkok');

require_once 'db.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: index.php');
    exit;
}

if (($_SESSION['role'] ?? '') !== 'Student') {
    header('Location: dashboard.php');
    exit;
}

$userId = (int) $_SESSION['user_id'];

function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

if (empty($_SESSION['profile_csrf'])) {
    $_SESSION['profile_csrf'] = bin2hex(random_bytes(32));
}

$errors = [];
$success = '';

/* =========================================
   ดึงข้อมูลบัญชีผู้ใช้
========================================= */

$stmt = $pdo->prepare("
    SELECT user_id, fullname
    FROM users
    WHERE user_id = ?
    LIMIT 1
");
$stmt->execute([$userId]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$user) {
    session_destroy();
    header('Location: index.php');
    exit;
}

/* =========================================
   ดึงข้อมูลแผนก
========================================= */

$departmentStmt = $pdo->query("
    SELECT department_id, department_name
    FROM departments
    WHERE status = 1
    ORDER BY department_id ASC
");

$departments = $departmentStmt->fetchAll(PDO::FETCH_ASSOC);

/* =========================================
   ดึงข้อมูลนักศึกษาเดิม
========================================= */

$stmt = $pdo->prepare("
    SELECT *
    FROM students
    WHERE user_id = ?
    LIMIT 1
");
$stmt->execute([$userId]);
$student = $stmt->fetch(PDO::FETCH_ASSOC);

$form = [
    'fullname' => $user['fullname'] ?? '',
    'faculty' => $student['faculty'] ?? '',
    'major' => $student['major'] ?? '',
    'institution' => $student['institution'] ?? '',
    'phone' => $student['phone'] ?? '',
    'email' => $student['email'] ?? '',
    'address' => $student['address'] ?? '',
    'start_date' => $student['start_date'] ?? '',
    'end_date' => $student['end_date'] ?? '',
    'department_id' => $student['department_id'] ?? '',
    'mentor_name' => $student['mentor_name'] ?? ''
];

$currentImage = $student['profile_image'] ?? '';

/* =========================================
   ประมวลผลการบันทึก
========================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    /* ตรวจสอบ CSRF */

    $token = $_POST['csrf_token'] ?? '';

    if (
        !is_string($token) ||
        !hash_equals($_SESSION['profile_csrf'], $token)
    ) {
        $errors[] = 'คำขอไม่ถูกต้อง กรุณาลองใหม่อีกครั้ง';
    }

    /* รับค่าจากฟอร์ม */

    foreach ($form as $key => $value) {
        $form[$key] = trim((string) ($_POST[$key] ?? ''));
    }

    /* ตรวจสอบช่องที่จำเป็น */

    $requiredFields = [
        'fullname' => 'ชื่อ-นามสกุล',
        'institution' => 'สถานศึกษา',
        'faculty' => 'คณะ',
        'major' => 'สาขาวิชา',
        'phone' => 'เบอร์โทรศัพท์',
        'email' => 'อีเมล',
        'address' => 'ที่อยู่',
        'start_date' => 'วันที่เริ่มฝึกงาน',
        'end_date' => 'วันที่สิ้นสุดการฝึกงาน',
        'department_id' => 'แผนกที่ฝึกงาน'
    ];

    foreach ($requiredFields as $field => $label) {
        if ($form[$field] === '') {
            $errors[] = 'กรุณากรอก' . $label;
        }
    }

    /* ตรวจสอบความยาวข้อมูล */

    $lengthRules = [
        'fullname' => [150, 'ชื่อ-นามสกุล'],
        'faculty' => [150, 'คณะ'],
        'major' => [150, 'สาขาวิชา'],
        'institution' => [200, 'สถานศึกษา'],
        'phone' => [20, 'เบอร์โทรศัพท์'],
        'email' => [150, 'อีเมล'],
        'mentor_name' => [150, 'พี่เลี้ยง']
    ];

    foreach ($lengthRules as $field => $rule) {
        if (mb_strlen($form[$field]) > $rule[0]) {
            $errors[] = $rule[1] . 'ยาวเกินจำนวนที่กำหนด';
        }
    }

    /* ตรวจสอบอีเมล */

    if (
        $form['email'] !== '' &&
        !filter_var($form['email'], FILTER_VALIDATE_EMAIL)
    ) {
        $errors[] = 'รูปแบบอีเมลไม่ถูกต้อง';
    }

    /* ตรวจสอบวันที่ */

    if ($form['start_date'] !== '' && $form['end_date'] !== '') {

        $startDate = DateTime::createFromFormat(
            '!Y-m-d',
            $form['start_date']
        );

        $endDate = DateTime::createFromFormat(
            '!Y-m-d',
            $form['end_date']
        );

        if (
            !$startDate ||
            !$endDate ||
            $startDate->format('Y-m-d') !== $form['start_date'] ||
            $endDate->format('Y-m-d') !== $form['end_date']
        ) {
            $errors[] = 'รูปแบบวันที่ไม่ถูกต้อง';
        } elseif ($endDate < $startDate) {
            $errors[] = 'วันสิ้นสุดการฝึกงานต้องไม่ก่อนวันเริ่มต้น';
        }
    }

    /* ตรวจสอบแผนก */

    $departmentId = filter_var(
        $form['department_id'],
        FILTER_VALIDATE_INT
    );

    if (!$departmentId || $departmentId < 1) {

        $errors[] = 'กรุณาเลือกแผนกที่ฝึกงาน';

    } else {

        $checkDepartment = $pdo->prepare("
            SELECT department_id
            FROM departments
            WHERE department_id = ?
              AND status = 1
            LIMIT 1
        ");

        $checkDepartment->execute([$departmentId]);

        if (!$checkDepartment->fetch()) {
            $errors[] = 'แผนกที่เลือกไม่ถูกต้อง';
        }
    }

    /* ข้อมูลนักศึกษาเดิม (ใช้ตรวจอีเมลซ้ำ) */

    $oldStudentId = $student
        ? (int) $student['student_id']
        : 0;

    /* ตรวจสอบอีเมลซ้ำ */

    if (!$errors) {

        $stmt = $pdo->prepare("
            SELECT student_id
            FROM students
            WHERE email = ?
              AND student_id != ?
            LIMIT 1
        ");

        $stmt->execute([
            $form['email'],
            $oldStudentId
        ]);

        if ($stmt->fetch()) {
            $errors[] = 'อีเมลนี้มีอยู่ในระบบแล้ว';
        }
    }

    /* =========================================
       ตรวจสอบรูปภาพ
    ========================================= */

    $newImage = $currentImage;
    $uploadedPath = null;
    $file = null;
    $mimeType = null;
    $allowedTypes = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp'
    ];

    $hasNewUpload = (
        isset($_FILES['profile_image']) &&
        $_FILES['profile_image']['error'] !== UPLOAD_ERR_NO_FILE
    );

    if ($hasNewUpload) {

        $file = $_FILES['profile_image'];

        if ($file['error'] !== UPLOAD_ERR_OK) {

            $errors[] = 'อัปโหลดรูปภาพไม่สำเร็จ';

        } elseif ($file['size'] > 5 * 1024 * 1024) {

            $errors[] = 'รูปภาพต้องมีขนาดไม่เกิน 5 MB';

        } elseif (!is_uploaded_file($file['tmp_name'])) {

            $errors[] = 'ไฟล์รูปภาพไม่ถูกต้อง';

        } else {

            $imageInfo = @getimagesize($file['tmp_name']);

            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mimeType = $finfo->file($file['tmp_name']);

            if (
                !$imageInfo ||
                !isset($allowedTypes[$mimeType]) ||
                $imageInfo['mime'] !== $mimeType
            ) {
                $errors[] = 'รองรับเฉพาะไฟล์ JPG, PNG และ WEBP เท่านั้น';
            }
        }
    }

    /* =========================================
       บันทึกข้อมูล
    ========================================= */

    $uploadDirectory = __DIR__ . '/uploads/profiles/';

    if (!$errors && !is_dir($uploadDirectory)) {

        if (!mkdir($uploadDirectory, 0755, true)) {
            $errors[] = 'ไม่สามารถสร้างโฟลเดอร์เก็บรูปภาพได้';
        }
    }

    if (!$errors) {

        try {

            if ($hasNewUpload) {

                $extension = $allowedTypes[$mimeType];

                $fileName = bin2hex(random_bytes(20)) . '.' . $extension;

                $destination = $uploadDirectory . $fileName;

                if (!move_uploaded_file($file['tmp_name'], $destination)) {
                    throw new RuntimeException('ไม่สามารถบันทึกรูปภาพได้');
                }

                $newImage = 'uploads/profiles/' . $fileName;
                $uploadedPath = $destination;
            }

            /* เริ่ม Transaction */

            $pdo->beginTransaction();

            /* อัปเดตชื่อในตาราง users */

            $stmt = $pdo->prepare("
                UPDATE users
                SET fullname = ?
                WHERE user_id = ?
            ");

            $stmt->execute([
                $form['fullname'],
                $userId
            ]);

            /* อัปเดตหรือเพิ่มข้อมูลนักศึกษา */

            if ($student) {

                $stmt = $pdo->prepare("
                    UPDATE students SET
                        fullname = ?,
                        department_id = ?,
                        mentor_name = ?,
                        faculty = ?,
                        major = ?,
                        institution = ?,
                        phone = ?,
                        email = ?,
                        address = ?,
                        start_date = ?,
                        end_date = ?,
                        profile_image = ?
                    WHERE user_id = ?
                ");

                $stmt->execute([
                    $form['fullname'],
                    $departmentId,
                    $form['mentor_name'],
                    $form['faculty'],
                    $form['major'],
                    $form['institution'],
                    $form['phone'],
                    $form['email'],
                    $form['address'],
                    $form['start_date'],
                    $form['end_date'],
                    $newImage,
                    $userId
                ]);

            } else {

                $stmt = $pdo->prepare("
                    INSERT INTO students (
                        user_id,
                        fullname,
                        department_id,
                        mentor_name,
                        faculty,
                        major,
                        institution,
                        phone,
                        email,
                        address,
                        start_date,
                        end_date,
                        status,
                        profile_image
                    ) VALUES (
                        ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,
                        'กำลังฝึกงาน', ?
                    )
                ");

                $stmt->execute([
                    $userId,
                    $form['fullname'],
                    $departmentId,
                    $form['mentor_name'],
                    $form['faculty'],
                    $form['major'],
                    $form['institution'],
                    $form['phone'],
                    $form['email'],
                    $form['address'],
                    $form['start_date'],
                    $form['end_date'],
                    $newImage
                ]);
            }

            $pdo->commit();

            /* อัปเดตชื่อใน Session */

            $_SESSION['fullname'] = $form['fullname'];

            /* ลบรูปเดิมเมื่อบันทึกรูปใหม่สำเร็จ */

            if (
                $uploadedPath &&
                $currentImage &&
                strpos($currentImage, 'uploads/profiles/') === 0
            ) {

                $oldPath = __DIR__ . '/' . $currentImage;

                if (is_file($oldPath)) {
                    unlink($oldPath);
                }
            }

            $_SESSION['profile_csrf'] = bin2hex(random_bytes(32));

            header('Location: profile.php?saved=1');
            exit;

        } catch (Throwable $ex) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            if ($uploadedPath && is_file($uploadedPath)) {
                unlink($uploadedPath);
            }

            $errors[] = 'ไม่สามารถบันทึกข้อมูลได้ กรุณาตรวจสอบฐานข้อมูลและลองใหม่';
        }
    }
}

/* =========================================
   โหลดข้อมูลหลังบันทึก
========================================= */

if (isset($_GET['saved']) && $_GET['saved'] === '1') {

    $success = 'บันทึกข้อมูลส่วนตัวเรียบร้อยแล้ว';

    $stmt = $pdo->prepare("
        SELECT user_id, fullname
        FROM users
        WHERE user_id = ?
        LIMIT 1
    ");
    $stmt->execute([$userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("
        SELECT *
        FROM students
        WHERE user_id = ?
        LIMIT 1
    ");
    $stmt->execute([$userId]);
    $student = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($student) {

        foreach ($form as $key => $value) {
            if ($key !== 'fullname') {
                $form[$key] = $student[$key] ?? '';
            }
        }

        $form['fullname'] = $user['fullname'] ?? '';
        $currentImage = $student['profile_image'] ?? '';
    }
}

/* ---------- ข้อมูลรูปโปรไฟล์ที่แถบหัวข้อด้านบน (เหมือนหน้าอื่น) ---------- */
$headerImagePath    = !empty($currentImage) ? __DIR__ . '/' . ltrim((string) $currentImage, '/\\') : '';
$hasHeaderImage     = !empty($currentImage) && is_file($headerImagePath);
$headerImageVersion = $hasHeaderImage ? filemtime($headerImagePath) : 0;
?>

<!DOCTYPE html>
<html lang="th">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ข้อมูลส่วนตัวนักศึกษา</title>

    <link rel="stylesheet" href="style.css?v=25">

    <style>
        .profile-input:read-only {
            color: #526b83;
            background: #f0f4f8;
            cursor: not-allowed;
        }

        .profile-photo-area {
            display: flex;
            align-items: center;
            gap: 25px;
            padding: 24px;
            margin-bottom: 30px;
            border: 1px dashed #cbd9e8;
            border-radius: 15px;
            background: linear-gradient(135deg,#f7faff,#edf5fc);
        }

        .profile-photo,
        .photo-placeholder {
            width: 125px;
            height: 125px;
            flex-shrink: 0;
            border-radius: 50%;
            border: 5px solid #fff;
            box-shadow: 0 5px 20px rgba(20,50,85,.13);
        }

        .profile-photo {
            object-fit: cover;
        }

        .photo-placeholder {
            display: flex;
            align-items: center;
            justify-content: center;
            background: linear-gradient(135deg,#174b7b,#55a3d8);
            color: #fff;
            font-size: 42px;
            font-weight: 500;
        }

        .photo-description strong {
            display: block;
            color: #1c3d60;
            font-size: 15px;
            margin-bottom: 6px;
        }

        .photo-description p {
            color: #7b8da2;
            font-size: 11px;
            margin: 0 0 13px;
        }

        .photo-input {
            max-width: 100%;
            padding: 10px;
            border: 1px solid #dce5ef;
            border-radius: 9px;
            background: #fff;
            color: #526176;
            font-family: 'Prompt',sans-serif;
            font-size: 11px;
        }

        @media(max-width:700px) {
            .profile-photo-area {
                align-items: center;
                flex-direction: column;
                text-align: center;
            }
        }
        /* ===== เลือกวันที่แบบปฏิทินไทย (พ.ศ.) ===== */
        .thd { position: relative; }
        .thd .thd-text { padding-right: 46px; }
        .thd-btn {
            position: absolute; right: 6px; top: 50%; transform: translateY(-50%);
            width: 34px; height: 34px; border: 0; border-radius: 9px; background: transparent;
            color: #6b7a90; cursor: pointer; display: flex; align-items: center; justify-content: center;
        }
        .thd-btn:hover { background: #eef2f8; color: #174b7b; }
        .thd-btn svg { width: 19px; height: 19px; fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }

        .thd-pop {
            position: absolute; left: 0; top: calc(100% + 6px); z-index: 50; width: 296px; padding: 14px;
            background: #fff; border-radius: 14px; font-family: 'Prompt', sans-serif; font-size: 14px; color: #1f2937;
            box-shadow: 0 14px 40px rgba(16, 24, 40, .2), 0 0 0 1px rgba(16, 24, 40, .07);
            animation: pfToastIn .18s ease;
        }
        .thd-pop[hidden] { display: none; }
        .thd-head { display: flex; align-items: center; gap: 6px; margin-bottom: 10px; }
        .thd-nav {
            width: 32px; height: 32px; flex: 0 0 32px; border: 1px solid #e1e6ee; border-radius: 9px;
            background: #fff; color: #4b5563; cursor: pointer; font-size: 16px; line-height: 1;
        }
        .thd-nav:hover { background: #f3f6fb; }
        .thd-head select {
            flex: 1; min-width: 0; height: 32px; padding: 0 6px; border: 1px solid #e1e6ee; border-radius: 9px;
            background: #fff; font-family: 'Prompt', sans-serif; font-size: 13px; color: #1f2937; cursor: pointer;
        }
        .thd-grid { display: grid; grid-template-columns: repeat(7, 1fr); gap: 2px; text-align: center; }
        .thd-dow { padding: 6px 0; font-size: 12px; font-weight: 500; color: #8a93a3; }
        .thd-dow.we, .thd-day.we { color: #d1453b; }
        .thd-day {
            height: 36px; border: 0; border-radius: 9px; background: transparent; font-family: 'Prompt', sans-serif;
            font-size: 13.5px; color: #1f2937; cursor: pointer;
        }
        .thd-day:hover { background: #eef2f8; }
        .thd-day.out { color: #c3c9d4; }
        .thd-day.today { box-shadow: inset 0 0 0 1px #9db8e0; }
        .thd-day.sel, .thd-day.sel:hover { background: #174b7b; color: #fff; }
        .thd-foot { display: flex; justify-content: space-between; margin-top: 10px; padding-top: 10px; border-top: 1px solid #eef0f4; }
        .thd-foot button { border: 0; background: none; color: #174b7b; font-family: 'Prompt', sans-serif; font-size: 13px; cursor: pointer; padding: 4px 6px; border-radius: 6px; }
        .thd-foot button:hover { background: #eef2f8; }
        .thd-foot .clear { color: #8a93a3; }

        /* ===== แจ้งผลการบันทึก (toast) ===== */
        .pf-toast-wrap {
            position: fixed; top: 20px; left: 50%; transform: translateX(-50%);
            z-index: 10000; display: flex; flex-direction: column; gap: 10px;
            width: min(440px, calc(100% - 28px)); pointer-events: none;
        }
        .pf-toast {
            position: relative; overflow: hidden; pointer-events: auto;
            display: flex; align-items: flex-start; gap: 13px;
            padding: 15px 16px 17px; border-radius: 14px; background: #fff;
            font-family: 'Prompt', sans-serif; font-size: 14px; line-height: 1.5; color: #1f2937;
            box-shadow: 0 12px 36px rgba(16, 24, 40, .18), 0 0 0 1px rgba(16, 24, 40, .06);
            animation: pfToastIn .35s cubic-bezier(.2, .9, .3, 1.2);
        }
        .pf-toast.hide { opacity: 0; transform: translateY(-10px); transition: .25s; }
        @keyframes pfToastIn { from { opacity: 0; transform: translateY(-18px) scale(.97); } to { opacity: 1; transform: none; } }
        .pf-toast-icon {
            width: 36px; height: 36px; flex: 0 0 36px; border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
        }
        .pf-toast-icon svg { width: 20px; height: 20px; fill: none; stroke: currentColor; stroke-width: 2.4; stroke-linecap: round; stroke-linejoin: round; }
        .pf-toast.success .pf-toast-icon { background: #e6f6ee; color: #1f9d63; }
        .pf-toast.error   .pf-toast-icon { background: #fdecea; color: #d1453b; }
        .pf-toast-text { flex: 1; min-width: 0; }
        .pf-toast-text strong { display: block; font-weight: 600; font-size: 15px; }
        .pf-toast-text span { color: #6b7280; font-size: 13px; }
        .pf-toast-close {
            border: 0; background: none; color: #9aa3b2; cursor: pointer;
            font-size: 20px; line-height: 1; padding: 2px 4px; border-radius: 6px;
        }
        .pf-toast-close:hover { background: #f1f3f6; color: #4b5563; }
        .pf-toast-bar { position: absolute; left: 0; bottom: 0; height: 3px; width: 100%; transform-origin: left; }
        .pf-toast.success .pf-toast-bar { background: #1f9d63; animation: pfBar linear forwards; }
        .pf-toast.error   .pf-toast-bar { background: #d1453b; animation: pfBar linear forwards; }
        @keyframes pfBar { from { transform: scaleX(1); } to { transform: scaleX(0); } }

        /* ปุ่มบันทึกขณะกำลังส่งข้อมูล */
        .profile-save.is-loading { opacity: .85; cursor: wait; pointer-events: none; }
        .profile-save .pf-spin {
            display: inline-block; width: 15px; height: 15px; margin-right: 9px; vertical-align: -2px;
            border: 2px solid rgba(255, 255, 255, .45); border-top-color: #fff; border-radius: 50%;
            animation: pfSpin .7s linear infinite;
        }
        @keyframes pfSpin { to { transform: rotate(360deg); } }

        /* ช่องที่ยังไม่ได้กรอก */
        .profile-input.pf-invalid, .photo-input.pf-invalid { border-color: #d1453b !important; box-shadow: 0 0 0 3px rgba(209, 69, 59, .14) !important; }

        @media (prefers-reduced-motion: reduce) {
            .pf-toast, .pf-toast-bar { animation: none; }
        }
    </style>
</head>

<body>

<?php include 'sidebar.php'; ?>

<main class="main">

    <div class="dashboard-content profile-page">

        <header class="dashboard-header">
            <div class="dashboard-heading">
                <h1>ข้อมูลส่วนตัว</h1>
                <p>กรอกข้อมูลส่วนตัวและข้อมูลการฝึกงานให้ครบถ้วน</p>
            </div>
            <div class="dashboard-user">
                <div class="dashboard-user-icon">
                    <?php if ($hasHeaderImage): ?>
                        <img src="<?= e($currentImage) ?>?v=<?= e($headerImageVersion) ?>" alt="รูปโปรไฟล์">
                    <?php else: ?>
                        <?= e(mb_substr((string) ($form['fullname'] ?: $user['fullname']), 0, 1, 'UTF-8')) ?>
                    <?php endif; ?>
                </div>
                <div class="dashboard-user-info">
                    <strong><?= e($user['fullname']) ?></strong>
                    <span>นักศึกษาฝึกงาน</span>
                </div>
            </div>
        </header>

        <div class="pf-toast-wrap" id="pfToastWrap" aria-live="polite">

            <?php if ($success): ?>
                <div class="pf-toast success" role="status" data-autohide="6000">
                    <div class="pf-toast-icon">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>
                    </div>
                    <div class="pf-toast-text">
                        <strong>บันทึกสำเร็จ</strong>
                        <span><?= e($success) ?></span>
                    </div>
                    <button type="button" class="pf-toast-close" aria-label="ปิด">&times;</button>
                    <div class="pf-toast-bar" style="animation-duration:6000ms"></div>
                </div>
            <?php endif; ?>

            <?php if ($errors): ?>
                <div class="pf-toast error" role="alert" data-autohide="8000">
                    <div class="pf-toast-icon">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 8v5"/><path d="M12 16.5v.01"/><circle cx="12" cy="12" r="9"/></svg>
                    </div>
                    <div class="pf-toast-text">
                        <strong>ยังบันทึกไม่สำเร็จ</strong>
                        <span>กรุณาตรวจสอบข้อมูลตามรายการที่แจ้งไว้ด้านบนของฟอร์ม</span>
                    </div>
                    <button type="button" class="pf-toast-close" aria-label="ปิด">&times;</button>
                    <div class="pf-toast-bar" style="animation-duration:8000ms"></div>
                </div>
            <?php endif; ?>

        </div>

        <?php if ($errors): ?>
            <div class="profile-alert error">
                <?php foreach ($errors as $error): ?>
                    <div><?= e($error) ?></div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <form
            method="POST"
            action="profile.php"
            enctype="multipart/form-data"
        >

            <input
                type="hidden"
                name="csrf_token"
                value="<?= e($_SESSION['profile_csrf']) ?>"
            >

            <!-- รูปโปรไฟล์ -->

            <section class="profile-form-card">

                <h2 class="profile-section-title">รูปโปรไฟล์นักศึกษา</h2>

                <div class="profile-photo-area">

                    <?php if ($currentImage): ?>

                        <img
                            src="<?= e($currentImage) ?>?v=<?= is_file(__DIR__ . '/' . $currentImage) ? filemtime(__DIR__ . '/' . $currentImage) : time() ?>"
                            alt="รูปโปรไฟล์นักศึกษา"
                            class="profile-photo"
                            id="profilePreview"
                        >

                    <?php else: ?>

                        <div
                            class="photo-placeholder"
                            id="profilePlaceholder"
                        >
                            <?= e(mb_substr($form['fullname'], 0, 1)) ?>
                        </div>

                        <img
                            src=""
                            alt="ตัวอย่างรูปโปรไฟล์"
                            class="profile-photo"
                            id="profilePreview"
                            style="display:none;"
                        >

                    <?php endif; ?>

                    <div class="photo-description">

                        <strong>รูปประจำตัวนักศึกษา <span style="color:#8a93a3;font-weight:400">(ไม่บังคับ)</span></strong>

                        <p>
                            รองรับ JPG, PNG และ WEBP
                            ขนาดไม่เกิน 5 MB
                        </p>

                        <input
                            type="file"
                            name="profile_image"
                            class="photo-input"
                            accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                            id="profileImageInput"
                        >

                        <?php if ($currentImage): ?>
                            <small class="profile-help">
                                หากไม่ต้องการเปลี่ยนรูป สามารถใช้รูปเดิมได้
                            </small>
                        <?php endif; ?>

                    </div>

                </div>

                <!-- ข้อมูลส่วนตัว -->

                <h2 class="profile-section-title">ข้อมูลส่วนตัว</h2>

                <div class="profile-form-grid">

                    <div class="profile-form-group">
                        <label>ชื่อ - นามสกุล <span>*</span></label>

                        <input
                            type="text"
                            name="fullname"
                            class="profile-input"
                            maxlength="150"
                            placeholder="กรอกชื่อและนามสกุล"
                            value="<?= e($form['fullname']) ?>"
                            autocomplete="name"
                            required
                        >
                    </div>

                    <div class="profile-form-group">
                        <label>สถานศึกษา <span>*</span></label>

                        <input
                            type="text"
                            name="institution"
                            class="profile-input"
                            maxlength="200"
                            placeholder="กรอกชื่อสถานศึกษา"
                            value="<?= e($form['institution']) ?>"
                            required
                        >
                    </div>

                    <div class="profile-form-group">
                        <label>คณะ <span>*</span></label>

                        <input
                            type="text"
                            name="faculty"
                            class="profile-input"
                            maxlength="150"
                            placeholder="กรอกชื่อคณะ"
                            value="<?= e($form['faculty']) ?>"
                            required
                        >
                    </div>

                    <div class="profile-form-group">
                        <label>สาขาวิชา <span>*</span></label>

                        <input
                            type="text"
                            name="major"
                            class="profile-input"
                            maxlength="150"
                            placeholder="กรอกสาขาวิชา"
                            value="<?= e($form['major']) ?>"
                            required
                        >
                    </div>

                    <div class="profile-form-group">
                        <label>เบอร์โทรศัพท์ <span>*</span></label>

                        <input
                            type="tel"
                            name="phone"
                            class="profile-input"
                            maxlength="20"
                            placeholder="กรอกเบอร์โทรศัพท์"
                            value="<?= e($form['phone']) ?>"
                            required
                        >
                    </div>

                    <div class="profile-form-group">
                        <label>อีเมล <span>*</span></label>

                        <input
                            type="email"
                            name="email"
                            class="profile-input"
                            maxlength="150"
                            placeholder="example@email.com"
                            value="<?= e($form['email']) ?>"
                            required
                        >
                    </div>

                    <div class="profile-form-group">
                        <label>แผนกที่ฝึกงาน <span>*</span></label>

                        <select
                            name="department_id"
                            class="profile-input"
                            required
                        >
                            <option value="">-- กรุณาเลือกแผนก --</option>

                            <?php foreach ($departments as $department): ?>
                                <option
                                    value="<?= (int) $department['department_id'] ?>"
                                    <?= (string) $form['department_id'] ===
                                        (string) $department['department_id']
                                        ? 'selected' : '' ?>
                                >
                                    <?= e($department['department_name']) ?>
                                </option>
                            <?php endforeach; ?>

                        </select>
                    </div>

                    <div class="profile-form-group">
                        <label>พี่เลี้ยง</label>

                        <input
                            type="text"
                            name="mentor_name"
                            class="profile-input"
                            maxlength="150"
                            placeholder="กรอกชื่อพี่เลี้ยงฝึกงาน"
                            value="<?= e($form['mentor_name']) ?>"
                        >
                    </div>

                    <div class="profile-form-group full">
                        <label>ที่อยู่ <span>*</span></label>

                        <textarea
                            name="address"
                            class="profile-input"
                            rows="3"
                            placeholder="กรอกบ้านเลขที่ ถนน ตำบล อำเภอ จังหวัด และรหัสไปรษณีย์"
                            required
                        ><?= e($form['address']) ?></textarea>
                    </div>

                </div>

            </section>

            <!-- ข้อมูลการฝึกงาน -->

            <section class="profile-form-card">

                <h2 class="profile-section-title">
                    ข้อมูลการฝึกงาน
                </h2>

                <div class="profile-form-grid">

                    <div class="profile-form-group">
                        <label>วันที่เริ่มฝึกงาน <span>*</span></label>

                        <div class="thd" data-thai-date>
                            <input
                                type="text"
                                class="profile-input thd-text"
                                inputmode="numeric"
                                maxlength="10"
                                placeholder="วว/ดด/ปปปป (พ.ศ.)"
                                autocomplete="off"
                                required
                            >
                            <button type="button" class="thd-btn" aria-label="เลือกวันที่">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M8 3v4M16 3v4M3 10h18"/></svg>
                            </button>
                            <input type="hidden" name="start_date" class="thd-value" value="<?= e($form['start_date']) ?>">
                        </div>
                    </div>

                    <div class="profile-form-group">
                        <label>วันที่สิ้นสุดการฝึกงาน <span>*</span></label>

                        <div class="thd" data-thai-date>
                            <input
                                type="text"
                                class="profile-input thd-text"
                                inputmode="numeric"
                                maxlength="10"
                                placeholder="วว/ดด/ปปปป (พ.ศ.)"
                                autocomplete="off"
                                required
                            >
                            <button type="button" class="thd-btn" aria-label="เลือกวันที่">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M8 3v4M16 3v4M3 10h18"/></svg>
                            </button>
                            <input type="hidden" name="end_date" class="thd-value" value="<?= e($form['end_date']) ?>">
                        </div>
                    </div>

                </div>

                <div class="profile-actions">

                    <button type="submit" class="profile-save">
                        บันทึกข้อมูล
                    </button>

                </div>

            </section>

        </form>

    </div>

</main>

<script>
const imageInput = document.getElementById('profileImageInput');
const preview = document.getElementById('profilePreview');
const placeholder = document.getElementById('profilePlaceholder');

if (imageInput) {

    imageInput.addEventListener('change', function () {

        const file = this.files[0];

        if (!file) {
            return;
        }

        const allowedTypes = [
            'image/jpeg',
            'image/png',
            'image/webp'
        ];

        if (!allowedTypes.includes(file.type)) {
            alert('กรุณาเลือกไฟล์ JPG, PNG หรือ WEBP เท่านั้น');
            this.value = '';
            return;
        }

        if (file.size > 5 * 1024 * 1024) {
            alert('รูปภาพต้องมีขนาดไม่เกิน 5 MB');
            this.value = '';
            return;
        }

        const reader = new FileReader();

        reader.onload = function (event) {

            preview.src = event.target.result;
            preview.style.display = 'block';

            if (placeholder) {
                placeholder.style.display = 'none';
            }
        };

        reader.readAsDataURL(file);
    });
}
/* ===== เลือกวันที่แบบปฏิทินไทย (พ.ศ.) : แสดง วว/ดด/ปปปป แต่ส่งค่า ค.ศ. (Y-m-d) ให้เซิร์ฟเวอร์ ===== */
(function () {

    const MONTHS = ['มกราคม', 'กุมภาพันธ์', 'มีนาคม', 'เมษายน', 'พฤษภาคม', 'มิถุนายน',
                    'กรกฎาคม', 'สิงหาคม', 'กันยายน', 'ตุลาคม', 'พฤศจิกายน', 'ธันวาคม'];
    const DOW = ['อา', 'จ', 'อ', 'พ', 'พฤ', 'ศ', 'ส'];
    const pad = function (n) { return String(n).padStart(2, '0'); };

    function toIso(y, m, d) { return y + '-' + pad(m) + '-' + pad(d); }
    function toThai(iso) {
        const p = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso || '');
        return p ? p[3] + '/' + p[2] + '/' + (parseInt(p[1], 10) + 543) : '';
    }
    function parseThai(text) {
        const p = /^(\d{2})\/(\d{2})\/(\d{4})$/.exec(text);
        if (!p) { return null; }
        const d = +p[1], m = +p[2];
        let y = +p[3];
        if (y >= 2400) { y -= 543; }
        const dt = new Date(y, m - 1, d);
        if (dt.getFullYear() !== y || dt.getMonth() !== m - 1 || dt.getDate() !== d) { return null; }
        return toIso(y, m, d);
    }

    const pickers = [];

    document.querySelectorAll('[data-thai-date]').forEach(function (box) {

        const text = box.querySelector('.thd-text');
        const value = box.querySelector('.thd-value');
        const btn = box.querySelector('.thd-btn');
        const pop = document.createElement('div');
        pop.className = 'thd-pop';
        pop.hidden = true;
        box.appendChild(pop);

        const today = new Date();
        let viewY = today.getFullYear(), viewM = today.getMonth();

        text.value = toThai(value.value);

        function setValue(iso) {
            value.value = iso || '';
            text.value = iso ? toThai(iso) : text.value;
            text.setCustomValidity('');
            text.classList.remove('pf-invalid');
            box.dispatchEvent(new CustomEvent('thd-change', { bubbles: true }));
        }

        function render() {
            const sel = value.value;
            const first = new Date(viewY, viewM, 1).getDay();
            const days = new Date(viewY, viewM + 1, 0).getDate();
            const prevDays = new Date(viewY, viewM, 0).getDate();

            let yearOpts = '';
            for (let y = viewY - 8; y <= viewY + 8; y++) {
                yearOpts += '<option value="' + y + '"' + (y === viewY ? ' selected' : '') + '>' + (y + 543) + '</option>';
            }
            const monthOpts = MONTHS.map(function (n, i) {
                return '<option value="' + i + '"' + (i === viewM ? ' selected' : '') + '>' + n + '</option>';
            }).join('');

            let html = '<div class="thd-head">' +
                '<button type="button" class="thd-nav" data-nav="-1" aria-label="เดือนก่อนหน้า">‹</button>' +
                '<select data-month aria-label="เดือน">' + monthOpts + '</select>' +
                '<select data-year aria-label="ปี พ.ศ.">' + yearOpts + '</select>' +
                '<button type="button" class="thd-nav" data-nav="1" aria-label="เดือนถัดไป">›</button>' +
                '</div><div class="thd-grid">';

            DOW.forEach(function (d, i) {
                html += '<div class="thd-dow' + (i === 0 || i === 6 ? ' we' : '') + '">' + d + '</div>';
            });

            for (let i = first - 1; i >= 0; i--) {
                html += '<button type="button" class="thd-day out" tabindex="-1" data-off="-1" data-d="' + (prevDays - i) + '">' + (prevDays - i) + '</button>';
            }
            for (let d = 1; d <= days; d++) {
                const iso = toIso(viewY, viewM + 1, d);
                const dow = new Date(viewY, viewM, d).getDay();
                const cls = 'thd-day' + (dow === 0 || dow === 6 ? ' we' : '') +
                    (iso === toIso(today.getFullYear(), today.getMonth() + 1, today.getDate()) ? ' today' : '') +
                    (iso === sel ? ' sel' : '');
                html += '<button type="button" class="' + cls + '" data-off="0" data-d="' + d + '">' + d + '</button>';
            }
            const total = first + days;
            for (let d = 1; d <= (7 - total % 7) % 7; d++) {
                html += '<button type="button" class="thd-day out" tabindex="-1" data-off="1" data-d="' + d + '">' + d + '</button>';
            }

            html += '</div><div class="thd-foot">' +
                '<button type="button" class="clear" data-clear>ล้างค่า</button>' +
                '<button type="button" data-today>วันนี้</button></div>';

            pop.innerHTML = html;
        }

        function open() {
            pickers.forEach(function (p) { if (p !== api) { p.close(); } });
            const cur = value.value ? new Date(value.value + 'T00:00:00') : today;
            viewY = cur.getFullYear();
            viewM = cur.getMonth();
            render();
            pop.hidden = false;
        }
        function close() { pop.hidden = true; }

        const api = { close: close };
        pickers.push(api);

        btn.addEventListener('click', function () { pop.hidden ? open() : close(); });
        text.addEventListener('focus', function () { if (pop.hidden) { open(); } });

        pop.addEventListener('click', function (e) {
            const t = e.target.closest('button');
            if (!t) { return; }

            if (t.dataset.nav) {
                viewM += +t.dataset.nav;
                if (viewM < 0) { viewM = 11; viewY--; }
                if (viewM > 11) { viewM = 0; viewY++; }
                render();
            } else if (t.hasAttribute('data-today')) {
                setValue(toIso(today.getFullYear(), today.getMonth() + 1, today.getDate()));
                close();
            } else if (t.hasAttribute('data-clear')) {
                value.value = '';
                text.value = '';
                text.setCustomValidity('');
                box.dispatchEvent(new CustomEvent('thd-change', { bubbles: true }));
                close();
            } else if (t.dataset.d) {
                let y = viewY, m = viewM + (+t.dataset.off);
                if (m < 0) { m = 11; y--; }
                if (m > 11) { m = 0; y++; }
                setValue(toIso(y, m + 1, +t.dataset.d));
                close();
            }
        });

        pop.addEventListener('change', function (e) {
            if (e.target.matches('[data-month]')) { viewM = +e.target.value; render(); }
            if (e.target.matches('[data-year]')) { viewY = +e.target.value; render(); }
        });

        // พิมพ์เองได้: เติม / ให้อัตโนมัติ
        text.addEventListener('input', function () {
            let d = text.value.replace(/\D/g, '').slice(0, 8);
            if (d.length > 4) { d = d.slice(0, 2) + '/' + d.slice(2, 4) + '/' + d.slice(4); }
            else if (d.length > 2) { d = d.slice(0, 2) + '/' + d.slice(2); }
            text.value = d;

            const iso = parseThai(d);
            value.value = iso || '';
            text.setCustomValidity(d.length === 10 && !iso ? 'วันที่ไม่ถูกต้อง' : '');
            if (iso) { box.dispatchEvent(new CustomEvent('thd-change', { bubbles: true })); }
        });

        text.addEventListener('keydown', function (e) { if (e.key === 'Escape') { close(); } });
    });

    document.addEventListener('click', function (e) {
        if (!e.target.closest('[data-thai-date]')) { pickers.forEach(function (p) { p.close(); }); }
    });

    // วันที่สิ้นสุดต้องไม่ก่อนวันที่เริ่ม
    const startBox = document.querySelector('[data-thai-date] .thd-value[name="start_date"]');
    const endBox = document.querySelector('[data-thai-date] .thd-value[name="end_date"]');

    function checkRange() {
        if (!startBox || !endBox) { return; }
        const endText = endBox.closest('[data-thai-date]').querySelector('.thd-text');
        if (startBox.value && endBox.value && endBox.value < startBox.value) {
            endText.setCustomValidity('วันสิ้นสุดต้องไม่ก่อนวันเริ่มฝึกงาน');
        } else if (endText.validationMessage === 'วันสิ้นสุดต้องไม่ก่อนวันเริ่มฝึกงาน') {
            endText.setCustomValidity('');
        }
    }
    document.addEventListener('thd-change', checkRange);
    checkRange();

})();

/* ===== แจ้งผลการบันทึก + ป้องกันกดซ้ำ ===== */
(function () {

    const wrap = document.getElementById('pfToastWrap');
    const form = document.querySelector('form[action="profile.php"]');
    const saveBtn = form ? form.querySelector('.profile-save') : null;

    function dismiss(toast) {
        if (!toast || toast.classList.contains('hide')) { return; }
        toast.classList.add('hide');
        setTimeout(function () { toast.remove(); }, 260);
    }

    function bindToast(toast) {
        const close = toast.querySelector('.pf-toast-close');
        if (close) { close.addEventListener('click', function () { dismiss(toast); }); }

        const ms = parseInt(toast.dataset.autohide || '0', 10);
        if (ms > 0) { setTimeout(function () { dismiss(toast); }, ms); }
    }

    function showToast(type, title, text) {
        if (!wrap) { return; }
        const toast = document.createElement('div');
        toast.className = 'pf-toast ' + type;
        toast.setAttribute('role', type === 'error' ? 'alert' : 'status');
        toast.dataset.autohide = '5000';
        toast.innerHTML =
            '<div class="pf-toast-icon"><svg viewBox="0 0 24 24" aria-hidden="true">' +
            (type === 'error'
                ? '<path d="M12 8v5"/><path d="M12 16.5v.01"/><circle cx="12" cy="12" r="9"/>'
                : '<path d="M5 12.5l4.5 4.5L19 7.5"/>') +
            '</svg></div>' +
            '<div class="pf-toast-text"><strong></strong><span></span></div>' +
            '<button type="button" class="pf-toast-close" aria-label="ปิด">&times;</button>' +
            '<div class="pf-toast-bar" style="animation-duration:5000ms"></div>';
        toast.querySelector('strong').textContent = title;
        toast.querySelector('span').textContent = text;
        wrap.innerHTML = '';
        wrap.appendChild(toast);
        bindToast(toast);
    }

    if (wrap) { wrap.querySelectorAll('.pf-toast').forEach(bindToast); }

    // บันทึกสำเร็จ: ล้าง ?saved=1 ออกจาก URL เพื่อไม่ให้รีเฟรชแล้วขึ้นซ้ำ
    if (window.history && history.replaceState && /[?&]saved=1/.test(location.search)) {
        history.replaceState(null, '', location.pathname);
    }

    // มีข้อผิดพลาดจากเซิร์ฟเวอร์: เลื่อนไปที่รายการข้อผิดพลาดให้เห็นชัด
    const inlineError = document.querySelector('.profile-alert.error');
    if (inlineError) {
        inlineError.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }

    if (!form) { return; }

    // กรอกไม่ครบ: บอกว่าช่องไหน และเลื่อนไปหาช่องนั้น
    form.addEventListener('invalid', function (e) {
        const field = e.target;
        field.classList.add('pf-invalid');

        if (!form.dataset.invalidShown) {
            form.dataset.invalidShown = '1';
            const group = field.closest('.profile-form-group') || field.closest('.photo-description');
            const label = group && group.querySelector('label, strong');
            const name = label ? label.textContent.replace('*', '').trim() : 'ข้อมูล';
            showToast('error', 'กรอกข้อมูลยังไม่ครบ', 'กรุณากรอก ' + name + ' แล้วกดบันทึกอีกครั้ง');
            setTimeout(function () { delete form.dataset.invalidShown; }, 600);
        }
    }, true);

    form.addEventListener('input', function (e) {
        e.target.classList.remove('pf-invalid');
    });

    // กำลังบันทึก: กันกดซ้ำ และให้เห็นว่าระบบกำลังทำงาน
    form.addEventListener('submit', function () {
        if (!saveBtn) { return; }
        saveBtn.classList.add('is-loading');
        saveBtn.dataset.label = saveBtn.textContent.trim();
        saveBtn.innerHTML = '<span class="pf-spin"></span>กำลังบันทึก...';
    });

    // กลับมาด้วยปุ่มย้อนกลับ: คืนค่าปุ่มบันทึก
    window.addEventListener('pageshow', function () {
        if (saveBtn && saveBtn.classList.contains('is-loading')) {
            saveBtn.classList.remove('is-loading');
            saveBtn.textContent = saveBtn.dataset.label || 'บันทึกข้อมูล';
        }
    });

})();
</script>

</body>
</html>