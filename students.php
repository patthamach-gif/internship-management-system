<?php
session_start();
date_default_timezone_set('Asia/Bangkok');
require_once 'db.php';

/* =====================================================
   ตรวจสอบสิทธิ์
===================================================== */
if (!isset($_SESSION['user_id'])) {
    header('Location: index.php');
    exit;
}

if (!in_array($_SESSION['role'] ?? '', ['Admin', 'Staff'], true)) {
    header('Location: dashboard.php');
    exit;
}

$isStaff = ($_SESSION['role'] === 'Staff');
$staffDeptId = 0;

if ($isStaff) {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(403);
        exit('เจ้าหน้าที่ไม่มีสิทธิ์แก้ไขหรือลบข้อมูลนักศึกษา');
    }

    $deptSt = $pdo->prepare(
        'SELECT department_id FROM users WHERE user_id = :uid LIMIT 1'
    );
    $deptSt->execute(['uid' => (int)$_SESSION['user_id']]);
    $staffDeptId = (int)$deptSt->fetchColumn();
}

function h($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function thaiDate($date): string
{
    if (empty($date)) {
        return '-';
    }

    $timestamp = strtotime($date);

    if ($timestamp === false) {
        return '-';
    }

    return date('d/m/', $timestamp) . (date('Y', $timestamp) + 543);
}

function validDate($date): bool
{
    $d = DateTime::createFromFormat('!Y-m-d', (string)$date);
    return $d && $d->format('Y-m-d') === $date;
}

function statusClass($status): string
{
    if ($status === 'กำลังฝึกงาน') {
        return 'active';
    }

    if ($status === 'สิ้นสุดการฝึกงาน') {
        return 'ended';
    }

    return 'cancelled';
}

function redirectStudents($message = '', $type = 'error'): void
{
    if ($message !== '') {
        $_SESSION['students_flash'] = $message;
        $_SESSION['students_flash_type'] = $type === 'success' ? 'success' : 'error';
    }

    header('Location: students.php');
    exit;
}

/* =====================================================
   CSRF
===================================================== */
if (empty($_SESSION['students_csrf'])) {
    $_SESSION['students_csrf'] = bin2hex(random_bytes(32));
}

$csrf = $_SESSION['students_csrf'];

$flash = $_SESSION['students_flash'] ?? '';
$flashType = $_SESSION['students_flash_type'] ?? 'error';
unset($_SESSION['students_flash'], $_SESSION['students_flash_type']);

$errors = [];

$statuses = [
    'กำลังฝึกงาน',
    'สิ้นสุดการฝึกงาน',
    'ยกเลิก'
];

/* =====================================================
   โหลดหน่วยงาน
===================================================== */
try {
    $stmt = $pdo->query("
        SELECT department_id, department_name
        FROM departments
        WHERE status = 1
        ORDER BY
            CASE department_name
                WHEN 'กลุ่มงานตรวจชีววิทยาและดีเอ็นเอ' THEN 1
                WHEN 'กลุ่มงานตรวจทางเคมี ฟิสิกส์' THEN 2
                WHEN 'กลุ่มงานตรวจพิสูจน์อาชญากรรมคอมพิวเตอร์' THEN 3
                WHEN 'กลุ่มงานตรวจยาเสพติด' THEN 4
                WHEN 'กลุ่มงานตรวจลายนิ้วมือแฝง' THEN 5
                WHEN 'กลุ่มงานตรวจสถานที่เกิดเหตุ' THEN 6
                WHEN 'กลุ่มงานตรวจอาวุธปืนและเครื่องกระสุน' THEN 7
                WHEN 'กลุ่มงานตรวจเอกสาร' THEN 8
                WHEN 'กลุ่มงานผู้เชี่ยวชาญ' THEN 9
                WHEN 'ฝ่ายอำนวยการ' THEN 10
                ELSE 99
            END,
            department_name
    ");

    $departments = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    error_log($e->getMessage());
    exit('ไม่สามารถโหลดข้อมูลหน่วยงานได้');
}

$staffDeptName = '';

if ($isStaff) {
    foreach ($departments as $d) {
        if ((int)$d['department_id'] === $staffDeptId) {
            $staffDeptName = $d['department_name'];
            break;
        }
    }
}

/* =====================================================
   จัดการ POST: แก้ไข / ลบ
===================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals($csrf, $_POST['csrf_token'] ?? '')) {
        redirectStudents('คำขอไม่ถูกต้อง กรุณาลองใหม่');
    }

    $formAction = $_POST['form_action'] ?? '';

    /* ลบข้อมูลนักศึกษา */
    if ($formAction === 'delete') {

        $deleteId = filter_var(
            $_POST['student_id'] ?? null,
            FILTER_VALIDATE_INT
        );

        if (!$deleteId || $deleteId < 1) {
            redirectStudents('ไม่พบข้อมูลนักศึกษาที่ต้องการลบ');
        }

        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                SELECT student_id, user_id
                FROM students
                WHERE student_id = :id
                FOR UPDATE
            ");
            $stmt->execute(['id' => $deleteId]);

            $target = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$target) {
                throw new RuntimeException('ไม่พบข้อมูลนักศึกษา');
            }

            $stmt = $pdo->prepare("
                DELETE lr
                FROM log_reviews lr
                INNER JOIN daily_logs dl ON dl.log_id = lr.log_id
                WHERE dl.student_id = :id
            ");
            $stmt->execute(['id' => $deleteId]);

            $stmt = $pdo->prepare("
                DELETE FROM attendance WHERE student_id = :id
            ");
            $stmt->execute(['id' => $deleteId]);

            $stmt = $pdo->prepare("
                DELETE FROM daily_logs WHERE student_id = :id
            ");
            $stmt->execute(['id' => $deleteId]);

            $stmt = $pdo->prepare("
                DELETE FROM leave_records WHERE student_id = :id
            ");
            $stmt->execute(['id' => $deleteId]);

            $stmt = $pdo->prepare("
                DELETE FROM students WHERE student_id = :id
            ");
            $stmt->execute(['id' => $deleteId]);

            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('ไม่สามารถลบข้อมูลนักศึกษาได้');
            }

            $stmt = $pdo->prepare("
                SELECT COUNT(*) FROM log_reviews WHERE admin_id = :user_id
            ");
            $stmt->execute(['user_id' => $target['user_id']]);

            $hasReviewHistory = (int)$stmt->fetchColumn() > 0;

            if ($hasReviewHistory) {
                $stmt = $pdo->prepare("
                    UPDATE users SET status = 0 WHERE user_id = :user_id
                ");
            } else {
                $stmt = $pdo->prepare("
                    DELETE FROM users WHERE user_id = :user_id
                ");
            }

            $stmt->execute(['user_id' => $target['user_id']]);

            $pdo->commit();

            redirectStudents('ลบข้อมูลนักศึกษาเรียบร้อยแล้ว', 'success');

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('Delete student error: ' . $e->getMessage());

            if ($e instanceof RuntimeException) {
                redirectStudents($e->getMessage());
            }

            redirectStudents(
                'ไม่สามารถลบข้อมูลได้ กรุณาตรวจสอบข้อมูลที่เกี่ยวข้อง'
            );
        }
    }

    /* แก้ไขข้อมูลนักศึกษา */
    if ($formAction === 'edit') {

        $studentId = filter_var(
            $_POST['student_id'] ?? null,
            FILTER_VALIDATE_INT
        );

        if (!$studentId || $studentId < 1) {
            redirectStudents('ไม่พบข้อมูลนักศึกษา');
        }

        $data = [
            'fullname' => trim($_POST['fullname'] ?? ''),
            'institution' => trim($_POST['institution'] ?? ''),
            'faculty' => trim($_POST['faculty'] ?? ''),
            'major' => trim($_POST['major'] ?? ''),
            'phone' => trim($_POST['phone'] ?? ''),
            'email' => trim($_POST['email'] ?? ''),
            'address' => trim($_POST['address'] ?? ''),
            'department_id' => trim($_POST['department_id'] ?? ''),
            'mentor_name' => trim($_POST['mentor_name'] ?? ''),
            'start_date' => trim($_POST['start_date'] ?? ''),
            'end_date' => trim($_POST['end_date'] ?? ''),
            'status' => trim($_POST['status'] ?? '')
        ];

        if ($data['fullname'] === '') {
            $errors[] = 'กรุณากรอกชื่อ-นามสกุล';
        }

        if (mb_strlen($data['fullname'], 'UTF-8') > 150) {
            $errors[] = 'ชื่อ-นามสกุลยาวเกินไป';
        }

        if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'กรุณากรอกอีเมลให้ถูกต้อง';
        }

        if (!validDate($data['start_date'])) {
            $errors[] = 'กรุณาระบุวันที่เริ่มฝึกงาน';
        }

        if (!validDate($data['end_date'])) {
            $errors[] = 'กรุณาระบุวันที่สิ้นสุดการฝึกงาน';
        }

        if (
            validDate($data['start_date']) &&
            validDate($data['end_date']) &&
            $data['start_date'] > $data['end_date']
        ) {
            $errors[] = 'วันที่เริ่มฝึกงานต้องไม่เกินวันที่สิ้นสุด';
        }

        if (!in_array($data['status'], $statuses, true)) {
            $errors[] = 'สถานะนักศึกษาไม่ถูกต้อง';
        }

        if ($data['department_id'] !== '') {

            if (!ctype_digit($data['department_id'])) {
                $errors[] = 'หน่วยงานไม่ถูกต้อง';

            } else {
                $stmt = $pdo->prepare("
                    SELECT COUNT(*) FROM departments
                    WHERE department_id = :id AND status = 1
                ");

                $stmt->execute(['id' => (int)$data['department_id']]);

                if ((int)$stmt->fetchColumn() === 0) {
                    $errors[] = 'ไม่พบหน่วยงานที่เลือก';
                }
            }
        }

        if (mb_strlen($data['mentor_name'], 'UTF-8') > 150) {
            $errors[] = 'ชื่อพี่เลี้ยงต้องไม่เกิน 150 ตัวอักษร';
        }

        if (!$errors) {

            try {
                $pdo->beginTransaction();

                $stmt = $pdo->prepare("
                    SELECT user_id FROM students
                    WHERE student_id = :id
                    FOR UPDATE
                ");
                $stmt->execute(['id' => $studentId]);

                $existing = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$existing) {
                    throw new RuntimeException('ไม่พบข้อมูลนักศึกษา');
                }

                $stmt = $pdo->prepare("
                    UPDATE users SET fullname = :fullname
                    WHERE user_id = :user_id
                ");
                $stmt->execute([
                    'fullname' => $data['fullname'],
                    'user_id' => $existing['user_id']
                ]);

                $stmt = $pdo->prepare("
                    UPDATE students SET
                        department_id = :department_id,
                        mentor_name = :mentor_name,
                        fullname = :fullname,
                        major = :major,
                        institution = :institution,
                        faculty = :faculty,
                        phone = :phone,
                        email = :email,
                        address = :address,
                        start_date = :start_date,
                        end_date = :end_date,
                        status = :status
                    WHERE student_id = :student_id
                ");

                $stmt->execute([
                    'department_id' => $data['department_id'] !== ''
                        ? (int)$data['department_id'] : null,
                    'mentor_name' => $data['mentor_name'] !== ''
                        ? $data['mentor_name'] : null,
                    'fullname' => $data['fullname'],
                    'major' => $data['major'] ?: null,
                    'institution' => $data['institution'] ?: null,
                    'faculty' => $data['faculty'] ?: null,
                    'phone' => $data['phone'] ?: null,
                    'email' => $data['email'],
                    'address' => $data['address'] ?: null,
                    'start_date' => $data['start_date'],
                    'end_date' => $data['end_date'],
                    'status' => $data['status'],
                    'student_id' => $studentId
                ]);

                $pdo->commit();

                redirectStudents('บันทึกแล้ว', 'success');

            } catch (Throwable $e) {

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log('Edit student error: ' . $e->getMessage());

                if ($e instanceof PDOException && $e->getCode() === '23000') {
                    $errors[] = 'อีเมลนี้มีอยู่ในระบบแล้ว';

                } elseif ($e instanceof RuntimeException) {
                    $errors[] = $e->getMessage();

                } else {
                    $errors[] = 'ไม่สามารถบันทึกข้อมูลได้ กรุณาตรวจสอบฐานข้อมูล';
                }
            }
        }

        if ($errors) {
            $_SESSION['students_edit_errors'] = $errors;
            $_SESSION['students_edit_data'] = $data;

            header('Location: students.php?action=edit&id=' . $studentId);
            exit;
        }
    }
}

/* =====================================================
   หน้าปัจจุบัน
===================================================== */
$action = $_GET['action'] ?? 'list';

if (!in_array($action, ['list', 'edit'], true) || $isStaff) {
    $action = 'list';
}

$studentId = filter_var(
    $_GET['id'] ?? null,
    FILTER_VALIDATE_INT
);

$editStudent = null;
$formData = [];
$editErrors = [];

if ($action === 'edit') {

    if (!$studentId || $studentId < 1) {
        redirectStudents('ไม่พบข้อมูลนักศึกษา');
    }

    $stmt = $pdo->prepare("
        SELECT s.*, u.username
        FROM students s
        LEFT JOIN users u ON u.user_id = s.user_id
        WHERE s.student_id = :id
        LIMIT 1
    ");

    $stmt->execute(['id' => $studentId]);
    $editStudent = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$editStudent) {
        redirectStudents('ไม่พบข้อมูลนักศึกษา');
    }

    $formData = $editStudent;

    if (isset($_SESSION['students_edit_data'])) {
        $formData = array_merge(
            $formData,
            $_SESSION['students_edit_data']
        );

        unset($_SESSION['students_edit_data']);
    }

    $editErrors = $_SESSION['students_edit_errors'] ?? [];
    unset($_SESSION['students_edit_errors']);
}

/* =====================================================
   ค้นหาและตัวกรอง
===================================================== */
$searchKeyword = trim($_GET['keyword'] ?? '');

if ($searchKeyword === '') {
    $searchKeyword = trim($_GET['fullname'] ?? '');
}

$searchDepartment = $isStaff ? '' : trim($_GET['department_id'] ?? '');
$searchStatus = trim($_GET['status'] ?? '');
$searchStart = trim($_GET['start_date'] ?? '');
$searchEnd = trim($_GET['end_date'] ?? '');

$stats = [
    'total' => 0,
    'active' => 0,
    'finished' => 0,
    'cancelled' => 0
];

$students = [];
$totalRecords = 0;
$perPage = 10;
$page = max(1, (int)($_GET['page'] ?? 1));
$totalPages = 1;
$offset = 0;

if ($action === 'list') {

    try {
        $conditions = [];
        $params = [];

        if ($isStaff) {
            $conditions[] = 's.department_id = :staff_dept';
            $params['staff_dept'] = $staffDeptId;
        }

        if ($searchKeyword !== '') {
            $conditions[] = "
                COALESCE(NULLIF(s.fullname, ''), u.fullname)
                LIKE :keyword_name
            ";
            $params['keyword_name'] = '%' . $searchKeyword . '%';
        }

        if ($searchDepartment !== '') {
            if (ctype_digit($searchDepartment)) {
                $conditions[] = 's.department_id = :department_id';
                $params['department_id'] = (int)$searchDepartment;
            } else {
                $errors[] = 'หน่วยงานไม่ถูกต้อง';
            }
        }

        if ($searchStatus !== '') {
            if (in_array($searchStatus, $statuses, true)) {
                $conditions[] = 's.status = :status';
                $params['status'] = $searchStatus;
            } else {
                $errors[] = 'สถานะไม่ถูกต้อง';
            }
        }

        if ($searchStart !== '') {
            if (validDate($searchStart)) {
                $conditions[] = 's.start_date >= :start_date';
                $params['start_date'] = $searchStart;
            } else {
                $errors[] = 'วันที่เริ่มต้นไม่ถูกต้อง';
            }
        }

        if ($searchEnd !== '') {
            if (validDate($searchEnd)) {
                $conditions[] = 's.end_date <= :end_date';
                $params['end_date'] = $searchEnd;
            } else {
                $errors[] = 'วันที่สิ้นสุดไม่ถูกต้อง';
            }
        }

        if (
            $searchStart !== '' &&
            $searchEnd !== '' &&
            validDate($searchStart) &&
            validDate($searchEnd) &&
            $searchStart > $searchEnd
        ) {
            $errors[] = 'ช่วงวันที่ค้นหาไม่ถูกต้อง';
        }

        $where = $conditions
            ? ' WHERE ' . implode(' AND ', $conditions)
            : '';

        $stmt = $pdo->prepare("
            SELECT
                COUNT(*) AS total,
                COALESCE(SUM(s.status = 'กำลังฝึกงาน'), 0) AS active,
                COALESCE(SUM(s.status = 'สิ้นสุดการฝึกงาน'), 0) AS finished,
                COALESCE(SUM(s.status = 'ยกเลิก'), 0) AS cancelled
            FROM students s
            LEFT JOIN users u ON u.user_id = s.user_id
            $where
        ");

        $stmt->execute($params);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        foreach ($stats as $key => $value) {
            $stats[$key] = (int)($result[$key] ?? 0);
        }

        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM students s
            LEFT JOIN users u ON u.user_id = s.user_id
            $where
        ");

        $stmt->execute($params);
        $totalRecords = (int)$stmt->fetchColumn();

        $totalPages = max(1, (int)ceil($totalRecords / $perPage));
        $page = min($page, $totalPages);
        $offset = ($page - 1) * $perPage;

        $stmt = $pdo->prepare("
            SELECT
                s.student_id,
                COALESCE(NULLIF(s.fullname, ''), u.fullname) AS fullname,
                s.institution,
                s.faculty,
                s.major,
                s.phone,
                s.email,
                s.address,
                s.start_date,
                s.end_date,
                s.status,
                s.department_id,
                s.mentor_name,
                s.profile_image,
                d.department_name
            FROM students s
            LEFT JOIN users u ON u.user_id = s.user_id
            LEFT JOIN departments d
                ON d.department_id = s.department_id
            $where
            ORDER BY s.student_id DESC
            LIMIT :limit OFFSET :offset
        ");

        foreach ($params as $key => $value) {
            $stmt->bindValue(
                ':' . $key,
                $value,
                is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR
            );
        }

        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);

        $stmt->execute();
        $students = $stmt->fetchAll(PDO::FETCH_ASSOC);

    } catch (PDOException $e) {
        error_log('Students list error: ' . $e->getMessage());
        $errors[] = 'ไม่สามารถโหลดรายชื่อนักศึกษาได้';
    }
}

$paginationParams = $_GET;
unset($paginationParams['page']);

function pageLink($page, $params): string
{
    $params['page'] = $page;
    return 'students.php?' . http_build_query($params);
}

$adminName = $_SESSION['fullname']
    ?? $_SESSION['username']
    ?? ($isStaff ? 'เจ้าหน้าที่' : 'ผู้ดูแลระบบ');

$profileImage = null;

try {
    $uStmt = $pdo->prepare("
        SELECT u.fullname, s.profile_image
        FROM users u
        LEFT JOIN students s ON s.user_id = u.user_id
        WHERE u.user_id = :user_id
        LIMIT 1
    ");

    $uStmt->execute(['user_id' => (int)$_SESSION['user_id']]);
    $uData = $uStmt->fetch(PDO::FETCH_ASSOC);

    if ($uData) {
        $adminName = $uData['fullname'] ?: $adminName;
        $profileImage = $uData['profile_image'] ?? null;
    }

} catch (Throwable $e) {
}

$imagePath = !empty($profileImage)
    ? __DIR__ . '/' . ltrim((string)$profileImage, '/\\')
    : '';

$hasProfileImage = !empty($profileImage) && is_file($imagePath);
$imageVersion = $hasProfileImage ? filemtime($imagePath) : 0;
?>

<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>ข้อมูลนักศึกษาฝึกงาน</title>

<link rel="stylesheet" href="style.css?v=31">

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

<link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">

<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

<style>
/* =========================================
   พื้นฐาน
========================================= */
.students-content {
    width: 100%;
    min-width: 0;
}

.students-content > :not(.dashboard-header),
.students-content > :not(.dashboard-header) * {
    box-sizing: border-box;
}

.student-panel {
    background: #fff;
    border: 1px solid #edf0f5;
    border-radius: 16px;
    padding: 24px 26px;
    margin-bottom: 22px;
    box-shadow: 0 4px 18px rgba(15,23,42,.045);
    font-family: 'Prompt', sans-serif;
    color: #1f2937;
    font-size: 14px;
    line-height: 1.6;
}

.student-panel-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 14px;
    margin-bottom: 20px;
}

.student-panel-header h2 {
    font-size: 17px;
    font-weight: 600;
    color: #263348;
    margin: 0;
}

.student-panel-header p {
    font-size: 13px;
    color: #8a93a3;
    margin: 3px 0 0;
}

/* =========================================
   ช่องกรอกข้อมูล
========================================= */
.field {
    display: flex;
    flex-direction: column;
    gap: 7px;
    min-width: 0;
}

.field label {
    font-size: 13px;
    color: #4b5563;
    font-weight: 500;
}

.field input,
.field select,
.field textarea {
    width: 100%;
    border: 1px solid #e1e4ea;
    border-radius: 10px;
    padding: 10px 12px;
    background: #fff;
    color: #263348;
    font-family: 'Prompt', sans-serif;
    font-size: 14px;
    outline: none;
}

.field input,
.field select {
    height: 43px;
}

.field textarea {
    min-height: 95px;
    resize: vertical;
}

.field input:focus,
.field select:focus,
.field textarea:focus {
    border-color: #2877b9;
    box-shadow: 0 0 0 3px rgba(40,119,185,.12);
}

.field input::placeholder {
    color: #a8afbb;
}

.field-hint {
    display: block;
    margin-top: 2px;
    color: #8490a1;
    font-size: 11px;
    line-height: 1.5;
}

/* =========================================
   ปุ่ม
========================================= */
.btn-primary,
.btn-outline {
    display: inline-flex;
    justify-content: center;
    align-items: center;
    gap: 7px;
    min-height: 40px;
    border-radius: 10px;
    padding: 9px 17px;
    font-family: 'Prompt', sans-serif;
    font-size: 14px;
    font-weight: 500;
    text-decoration: none;
    cursor: pointer;
    transition: .2s;
}

.btn-primary {
    background: #2877b9;
    color: #fff;
    border: 1px solid #2877b9;
}

.btn-primary:hover {
    background: #1f6aa8;
    color: #fff;
}

.btn-outline {
    color: #526071;
    background: #fff;
    border: 1px solid #dfe4ec;
}

.btn-outline:hover {
    background: #f5f7fa;
}

.filter-btn {
    box-sizing: border-box;
    width: 96px;
    min-width: 96px;
    height: 42px;
    min-height: 42px;
    padding: 0;
    margin: 0;
    border: 1px solid #2877b9;
    border-radius: 10px;
    background: #2877b9;
    color: #fff;
    font-family: 'Prompt', sans-serif;
    font-size: 14px;
    font-weight: 500;
    line-height: 1;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    white-space: nowrap;
    cursor: pointer;
    transition: background .15s;
}

.filter-btn:hover {
    background: #1f6aa8;
}

.filter-btn.filter-btn-reset {
    background: #fff;
    border-color: #e1e4ea;
    color: #4b5563;
}

.filter-btn.filter-btn-reset:hover {
    background: #f7f8fa;
}

/* =========================================
   การ์ดรายชื่อนักศึกษาใบเดียว
========================================= */
.students-list-panel {
    background: #fff;
    border: 1px solid #edf0f5;
    border-radius: 16px;
    padding: 24px 26px;
    margin-bottom: 22px;
    box-shadow: 0 4px 18px rgba(15,23,42,.045);
}

/* หัวข้อและจำนวนรายการ */
.students-list-panel .student-panel-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 14px;
    margin-bottom: 22px;
}

.students-list-panel .student-panel-header h2 {
    font-size: 17px;
    font-weight: 600;
    color: #263348;
    margin: 0;
}

/* =========================================
   ฟอร์มค้นหา
========================================= */
.student-search-form {
    width: 100%;
}

/* เว้นระยะระหว่างฟอร์มค้นหากับตาราง (Admin) */
.student-search-form:not(.is-staff) + .table-responsive {
    margin-top: 20px;
}

.student-search-form.is-staff {
    display: flex;
    flex-wrap: nowrap;
    align-items: flex-end;
    gap: 12px;
    width: 100%;
    margin-bottom: 20px;
}

.student-search-form.is-staff .search-top-row,
.student-search-form.is-staff .search-grid {
    display: contents;
}

.search-top-row {
    display: grid;
    grid-template-columns: minmax(0,1fr) auto auto;
    gap: 10px;
    align-items: end;
    margin-bottom: 14px;
}

.search-top-row .field {
    gap: 6px;
}

.search-top-row .field label,
.search-grid .field label {
    font-size: 12.5px;
    color: #8a93a3;
    font-weight: 500;
}

.search-top-row input {
    height: 42px;
    padding: 8px 14px;
}

.search-grid {
    display: grid;
    grid-template-columns: minmax(150px,1.15fr) repeat(2,minmax(145px,1fr)) minmax(160px,1.1fr);
    gap: 14px;
    align-items: end;
}

.search-grid .field {
    gap: 6px;
}

.search-grid .field input,
.search-grid .field select {
    height: 42px;
    min-height: 42px;
    font-size: 13px;
    border-radius: 9px;
    padding: 6px 12px;
}

/* Staff: ช่องค้นหาชื่อ */
.student-search-form.is-staff .search-top-row .field {
    order: 1;
    flex: 2 1 240px;
    min-width: 150px;
}

/* Staff: วันที่และสถานะ */
.student-search-form.is-staff .search-grid .field {
    order: 2;
    flex: 1 1 150px;
    min-width: 120px;
}

/* Staff: ปุ่ม */
.student-search-form.is-staff .filter-btn {
    order: 3;
    flex: 0 0 96px;
    width: 96px;
}

/* =========================================
   จำนวนรายการ
========================================= */
.student-counts {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px 10px;
}

.count-chip {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    background: #f0f4ff;
    color: #2877b9;
    padding: 6px 12px;
    border-radius: 20px;
    font-size: 13px;
    white-space: nowrap;
}

.count-chip strong {
    font-size: 14px;
    font-weight: 700;
    color: inherit;
}

.count-chip.green {
    background: #e8f8ee;
    color: #14743a;
}

.count-chip.gray {
    background: #eceff3;
    color: #4b5563;
}

.count-chip.red {
    background: #fff0f0;
    color: #b42318;
}

.count-chip.green strong,
.count-chip.gray strong,
.count-chip.red strong {
    color: inherit;
}

/* =========================================
   ตาราง
========================================= */
.table-responsive {
    width: 100%;
    overflow-x: auto;
}

.students-table {
    width: 100%;
    min-width: 1000px;
    border-collapse: collapse;
    font-size: 14px;
}

.students-table th {
    padding: 14px 12px;
    background: #edf3ff;
    color: #263348;
    text-align: center;
    white-space: nowrap;
    font-weight: 600;
    font-size: 13px;
    border-bottom: 1px solid #dce6f7;
}

.students-table th:first-child {
    border-top-left-radius: 10px;
}

.students-table th:last-child {
    border-top-right-radius: 10px;
}

.students-table td {
    padding: 15px 12px;
    color: #526071;
    border-bottom: 1px solid #f2f4f7;
    vertical-align: middle;
    text-align: center;
}

.students-table tbody tr:hover {
    background: #f8faff;
}

.students-table tbody tr:last-child td {
    border-bottom: none;
}

.student-name-link {
    color: #263348;
    text-decoration: none;
    font-weight: 500;
    cursor: pointer;
}

.student-name-link:hover {
    color: #2877b9;
}

.student-sub {
    display: block;
    font-size: 12px;
    color: #8a93a3;
    font-weight: 400;
    margin-top: 3px;
}

/* =========================================
   สถานะ
========================================= */
.status-badge {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 0;
    border-radius: 0;
    font-size: 13px;
    font-weight: 400;
    white-space: nowrap;
    background: none;
    color: #263348;
}

.status-badge::before {
    content: "";
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: #b7bdc8;
    flex: 0 0 7px;
}

.status-badge.active::before {
    background: #2f9e6b;
}

.status-badge.ended::before {
    background: #b7bdc8;
}

.status-badge.cancelled::before {
    background: #d1453b;
}

/* =========================================
   ปุ่มจัดการ
========================================= */
.action-group {
    display: flex;
    gap: 8px;
    justify-content: center;
    white-space: nowrap;
}

.action-icon {
    width: 38px;
    height: 38px;
    border: 1px solid transparent;
    border-radius: 10px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    text-decoration: none;
    font-size: 14px;
    transition: .2s;
}

.action-edit svg {
    width: 18px;
    height: 18px;
    fill: none;
    stroke: currentColor;
    stroke-width: 2.1;
    stroke-linecap: round;
    stroke-linejoin: round;
}

.action-edit {
    background: linear-gradient(135deg,#ff9f1c,#f07a0a);
    color: #fff;
    border-color: transparent;
    box-shadow: 0 3px 8px rgba(240,122,10,.38);
}

.action-edit:hover {
    background: linear-gradient(135deg,#f58f0c,#d96a00);
    color: #fff;
    transform: translateY(-1px);
    box-shadow: 0 5px 12px rgba(240,122,10,.5);
}

.action-delete {
    background: #fef1f0;
    color: #d1453b;
    border-color: #f8d7d3;
}

.action-delete:hover {
    background: #d1453b;
    color: #fff;
}

/* =========================================
   ไม่พบข้อมูล
========================================= */
.empty-state {
    padding: 45px 15px !important;
    text-align: center;
    color: #8b95a5 !important;
}

/* =========================================
   Pagination
========================================= */
.pagination {
    display: flex;
    justify-content: flex-end;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
    border-top: 1px solid #edf0f5;
    margin-top: 18px;
    padding-top: 17px;
}

.pagination-info {
    font-size: 12px;
    color: #8490a1;
}

.pagination-links {
    display: flex;
    gap: 5px;
    align-items: center;
}

.pagination-links a,
.pagination-links span {
    min-width: 33px;
    height: 33px;
    padding: 0 9px;
    display: inline-flex;
    justify-content: center;
    align-items: center;
    border: 1px solid #e2e8f0;
    border-radius: 7px;
    text-decoration: none;
    color: #526071;
    font-size: 12px;
}

.pagination-links .current {
    color: #fff;
    background: #2877b9;
    border-color: #2877b9;
}

.pagination-links .disabled {
    opacity: .4;
    pointer-events: none;
}

/* =========================================
   ฟอร์มแก้ไข
========================================= */
.form-grid {
    display: grid;
    grid-template-columns: repeat(2,minmax(0,1fr));
    gap: 17px;
}

.form-grid .full {
    grid-column: 1 / -1;
}

.form-section-title {
    grid-column: 1 / -1;
    font-size: 15px;
    font-weight: 600;
    color: #263348;
    padding-bottom: 9px;
    border-bottom: 1px solid #eceef2;
    margin-top: 8px;
}

.required {
    color: #dc4545;
}

.form-actions {
    display: flex;
    flex-direction: row;
    flex-wrap: nowrap;
    justify-content: flex-end;
    align-items: center;
    gap: 12px;
    padding-top: 16px;
    border-top: 1px solid #edf0f5;
    margin-top: 19px;
}

.form-actions .btn-cancel,
.form-actions .btn-save {
    width: auto;
    min-width: 96px;
    height: 38px;
    min-height: 38px;
    padding: 0 20px;
    margin: 0;
    border-radius: 10px;
    font-family: inherit;
    font-size: 14px;
    font-weight: 500;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    white-space: nowrap;
    cursor: pointer;
    text-decoration: none;
    transition: background .15s;
}

/* ยกเลิก = เทา, บันทึก = เขียว (แพทเทินเดียวกับหน้าต่างในระบบบันทึกการปฏิบัติงาน) */
.form-actions .btn-cancel {
    background: #e5e7eb;
    border: 1px solid #e5e7eb;
    color: #4b5563;
}

.form-actions .btn-cancel:hover {
    background: #d1d5db;
    border-color: #d1d5db;
}

.form-actions .btn-save {
    background: #16834a;
    border: 1px solid #16834a;
    color: #fff;
    box-shadow: 0 3px 8px rgba(22,131,74,.28);
}

.form-actions .btn-save:hover {
    background: #126c3d;
    border-color: #126c3d;
}

/* =========================================
   Alert
========================================= */
.form-alert {
    background: #fef4f3;
    color: #b23a31;
    border: 1px solid #f6d9d6;
    padding: 12px 15px;
    border-radius: 10px;
    font-size: 13.5px;
    margin-bottom: 18px;
}

.form-alert.success {
    background: #f0faf5;
    color: #1f7a50;
    border-color: #d5efe2;
}

/* =========================================
   Popup
========================================= */
.student-modal-backdrop {
    position: fixed;
    inset: 0;
    background: rgba(15,23,42,.52);
    z-index: 9998;
    display: none;
    align-items: center;
    justify-content: center;
    padding: 18px;
    backdrop-filter: blur(3px);
}

.student-modal-backdrop.show {
    display: flex;
}

.student-modal {
    background: #fff;
    width: min(680px,100%);
    max-height: 90vh;
    overflow-y: auto;
    border-radius: 18px;
    box-shadow: 0 24px 70px rgba(0,0,0,.22);
    animation: modalIn .2s ease;
    font-family: 'Prompt',sans-serif;
}

@keyframes modalIn {
    from {
        opacity: 0;
        transform: translateY(12px) scale(.985);
    }
    to {
        opacity: 1;
        transform: translateY(0) scale(1);
    }
}

.modal-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 19px 22px;
    border-bottom: 1px solid #edf0f5;
    position: sticky;
    top: 0;
    background: #fff;
    z-index: 2;
}

.modal-head h3 {
    font-size: 16px;
    font-weight: 700;
    color: #172033;
    margin: 0;
}

.modal-head p {
    font-size: 11px;
    color: #8993a3;
    margin: 4px 0 0;
}

.modal-close {
    width: 34px;
    height: 34px;
    border: 0;
    border-radius: 9px;
    background: #f1f4f8;
    color: #64748b;
    cursor: pointer;
}

.modal-body {
    padding: 21px 22px;
}

.detail-hero {
    display: flex;
    align-items: center;
    gap: 14px;
    padding: 15px;
    background: #f5f8fd;
    border: 1px solid #e8eef7;
    border-radius: 13px;
    margin-bottom: 18px;
}

.detail-avatar {
    width: 52px;
    height: 52px;
    border-radius: 14px;
    background: #e3efff;
    color: #2864a6;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 22px;
}

.detail-hero h4 {
    font-size: 15px;
    color: #172033;
    margin: 0 0 4px;
    font-weight: 700;
}

.detail-hero p {
    font-size: 12px;
    color: #7b8798;
    margin: 0;
}

.detail-grid {
    display: grid;
    grid-template-columns: repeat(2,minmax(0,1fr));
    gap: 0 18px;
}

.detail-item {
    padding: 12px 4px;
    border-bottom: 1px solid #edf0f5;
    min-width: 0;
}

.detail-item span {
    display: block;
    font-size: 11px;
    color: #8a94a5;
    margin-bottom: 5px;
}

.detail-item strong {
    display: block;
    color: #263348;
    font-size: 13px;
    font-weight: 600;
    overflow-wrap: anywhere;
}

.detail-item.full {
    grid-column: 1 / -1;
}

.modal-footer {
    display: flex;
    justify-content: flex-end;
    gap: 9px;
    padding: 15px 22px;
    border-top: 1px solid #edf0f5;
}

.confirm-modal {
    width: min(420px,100%);
}

.warning-icon {
    width: 54px;
    height: 54px;
    border-radius: 50%;
    background: #fff0f0;
    color: #d04444;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 22px;
    margin: 4px auto 14px;
}

.confirm-title {
    text-align: center;
    font-size: 17px;
    font-weight: 700;
    color: #263348;
}

.confirm-text {
    text-align: center;
    font-size: 13px;
    line-height: 1.8;
    color: #748094;
}

.btn-delete-confirm {
    background: #c83e3e;
    border: 1px solid #c83e3e;
    color: #fff;
    border-radius: 9px;
    padding: 9px 18px;
    font-family: 'Prompt',sans-serif;
    font-size: 13px;
    cursor: pointer;
}

.btn-delete-confirm:hover {
    background: #a92d2d;
}

/* =========================================
   Responsive
========================================= */
@media(max-width:1100px) {
    .student-search-form.is-staff {
        flex-wrap: wrap;
    }

    .student-search-form.is-staff .search-top-row .field {
        flex: 1 1 100%;
    }

    .student-search-form.is-staff .search-grid .field {
        flex: 1 1 180px;
    }
}

@media(max-width:850px) {
    .student-panel,
    .students-list-panel {
        padding: 18px;
    }
}

@media(max-width:600px) {
    .search-grid,
    .form-grid,
    .detail-grid {
        grid-template-columns: 1fr;
    }

    .students-list-panel {
        padding: 14px;
    }

    .students-list-panel .student-panel-header {
        align-items: flex-start;
        flex-direction: column;
    }

    .students-list-panel .student-counts {
        justify-content: flex-start;
        width: 100%;
    }

    .student-search-form.is-staff {
        flex-wrap: wrap;
        gap: 10px;
    }

    .student-search-form.is-staff .search-top-row .field,
    .student-search-form.is-staff .search-grid .field {
        flex: 1 1 100%;
    }

    .student-search-form.is-staff .filter-btn {
        flex: 1 1 calc(50% - 6px);
        width: auto;
    }

    .form-grid .full,
    .form-section-title,
    .detail-item.full {
        grid-column: auto;
    }

    .modal-body {
        padding: 16px;
    }

    .modal-head,
    .modal-footer {
        padding: 15px 16px;
    }

    .form-actions {
        flex-direction: row;
        flex-wrap: nowrap;
    }

    .form-actions .btn-cancel,
    .form-actions .btn-save {
        flex: 1 1 0;
        width: auto;
        min-width: 0;
    }
}
</style>
</head>

<body>

<div class="layout">

    <?php include 'sidebar.php'; ?>

    <main class="main">

        <div class="dashboard-content students-content">

            <header class="dashboard-header">

                <div class="dashboard-heading">

                    <?php if ($action === 'edit'): ?>

                        <h1>แก้ไขข้อมูลนักศึกษาฝึกงาน</h1>
                        <p>จัดการข้อมูลส่วนตัวและรายละเอียดการฝึกงาน</p>

                    <?php else: ?>

                        <h1>ข้อมูลนักศึกษาฝึกงาน</h1>
                        <p>
                            <?= $isStaff && $staffDeptName !== ''
                                ? 'นักศึกษาในสังกัด ' . h($staffDeptName)
                                : 'จัดการข้อมูลและรายละเอียดนักศึกษาฝึกงาน' ?>
                        </p>

                    <?php endif; ?>

                </div>

                <div class="dashboard-user">

                    <div class="dashboard-user-icon">
                        <?php if ($hasProfileImage): ?>
                            <img
                                src="<?= h($profileImage) ?>?v=<?= h($imageVersion) ?>"
                                alt="รูปโปรไฟล์"
                            >
                        <?php else: ?>
                            <?= h(mb_substr((string)$adminName, 0, 1, 'UTF-8')) ?>
                        <?php endif; ?>
                    </div>

                    <div class="dashboard-user-info">
                        <strong><?= h($adminName) ?></strong>
                        <span><?= $isStaff ? 'เจ้าหน้าที่' : 'ผู้ดูแลระบบ' ?></span>
                    </div>

                </div>

            </header>

<?php if ($flash): $__tt = $flashType; $__ms = $__tt === 'success' ? 5000 : 7000; ?>
<div class="app-toast-wrap" aria-live="polite">
    <div class="app-toast <?= $__tt ?>" role="<?= $__tt === 'success' ? 'status' : 'alert' ?>" data-ms="<?= $__ms ?>">
        <div class="app-toast-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><?php if ($__tt === 'success'): ?><path d="M5 12.5l4.5 4.5L19 7.5"/><?php else: ?><path d="M12 8v5"/><path d="M12 16.5v.01"/><circle cx="12" cy="12" r="9"/><?php endif; ?></svg></div>
        <div class="app-toast-text"><?= h($flash) ?></div>
        <button type="button" class="app-toast-close" aria-label="ปิด">&times;</button>
        <div class="app-toast-bar" style="animation-duration:<?= $__ms ?>ms"></div>
    </div>
</div>
<script>
(function () {
    var t = document.querySelector('.app-toast');
    if (!t) { return; }
    function dismiss() {
        if (t.classList.contains('hide')) { return; }
        t.classList.add('hide');
        setTimeout(function () { t.remove(); }, 260);
    }
    t.querySelector('.app-toast-close').addEventListener('click', dismiss);
    setTimeout(dismiss, parseInt(t.dataset.ms, 10));
})();
</script>
<?php endif; ?>

            <?php if ($action === 'edit'): ?>

                <?php if ($editErrors): ?>
                    <div class="form-alert">
                        <?php foreach ($editErrors as $error): ?>
                            <div>• <?= h($error) ?></div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <section class="student-panel">

                    <div class="student-panel-header">
                        <div>
                            <h2>แก้ไขข้อมูลนักศึกษา</h2>
                            <p>แก้ไขข้อมูลที่นักศึกษาลงทะเบียนไว้</p>
                        </div>
                    </div>

                    <form method="POST" action="students.php?action=edit&id=<?= (int)$studentId ?>">

                        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                        <input type="hidden" name="form_action" value="edit">
                        <input type="hidden" name="student_id" value="<?= (int)$studentId ?>">

                        <div class="form-grid">

                            <div class="form-section-title">ข้อมูลส่วนตัว</div>

                            <div class="field">
                                <label>ชื่อ - สกุล <span class="required">*</span></label>
                                <input type="text" name="fullname" required maxlength="150"
                                    value="<?= h($formData['fullname']) ?>">
                            </div>

                            <div class="field">
                                <label>ชื่อผู้ใช้</label>
                                <input type="text"
                                    value="<?= h($editStudent['username'] ?? '') ?>" disabled>
                            </div>

                            <div class="field">
                                <label>เบอร์โทรศัพท์</label>
                                <input type="text" name="phone" maxlength="20"
                                    value="<?= h($formData['phone']) ?>">
                            </div>

                            <div class="field">
                                <label>อีเมล <span class="required">*</span></label>
                                <input type="email" name="email" required maxlength="150"
                                    value="<?= h($formData['email']) ?>">
                            </div>

                            <div class="field full">
                                <label>ที่อยู่</label>
                                <textarea name="address"><?= h($formData['address']) ?></textarea>
                            </div>

                            <div class="form-section-title">ข้อมูลการศึกษา</div>

                            <div class="field">
                                <label>สถานศึกษา</label>
                                <input type="text" name="institution" maxlength="200"
                                    value="<?= h($formData['institution']) ?>">
                            </div>

                            <div class="field">
                                <label>คณะ</label>
                                <input type="text" name="faculty" maxlength="150"
                                    value="<?= h($formData['faculty']) ?>">
                            </div>

                            <div class="field">
                                <label>สาขาวิชา</label>
                                <input type="text" name="major" maxlength="150"
                                    value="<?= h($formData['major']) ?>">
                            </div>

                            <div class="form-section-title">ข้อมูลการฝึกงาน</div>

                            <div class="field">
                                <label>วันที่เริ่มฝึกงาน <span class="required">*</span></label>
                                <input type="date" name="start_date" required
                                    value="<?= h($formData['start_date']) ?>">
                            </div>

                            <div class="field">
                                <label>วันที่สิ้นสุดการฝึกงาน <span class="required">*</span></label>
                                <input type="date" name="end_date" required
                                    value="<?= h($formData['end_date']) ?>">
                            </div>

                            <div class="field">
                                <label>หน่วยงาน / แผนก</label>
                                <select name="department_id">
                                    <option value="">เลือกหน่วยงาน</option>
                                    <?php foreach ($departments as $d): ?>
                                        <option value="<?= (int)$d['department_id'] ?>"
                                            <?= (string)$formData['department_id'] === (string)$d['department_id'] ? 'selected' : '' ?>>
                                            <?= h($d['department_name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="field">
                                <label for="mentor_name">พี่เลี้ยง</label>
                                <input type="text" id="mentor_name" name="mentor_name"
                                    maxlength="150"
                                    value="<?= h($formData['mentor_name'] ?? '') ?>"
                                    placeholder="กรอกชื่อ - นามสกุลพี่เลี้ยง">
                                <small class="field-hint">
                                    หากยังไม่ทราบชื่อพี่เลี้ยง สามารถเว้นว่างไว้และกรอกภายหลังได้
                                </small>
                            </div>

                            <div class="field">
                                <label>สถานะนักศึกษา</label>
                                <select name="status">
                                    <?php foreach ($statuses as $status): ?>
                                        <option value="<?= h($status) ?>"
                                            <?= $formData['status'] === $status ? 'selected' : '' ?>>
                                            <?= h($status) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                        </div>

                        <div class="form-actions">

                            <a href="students.php" class="btn-outline btn-cancel">
                                ยกเลิก
                            </a>

                            <button type="submit" class="btn-primary btn-save">
                                บันทึกการแก้ไข
                            </button>

                        </div>

                    </form>

                </section>

            <?php else: ?>

                <?php if ($errors): ?>
                    <div class="form-alert">
                        <?php foreach ($errors as $error): ?>
                            <div>• <?= h($error) ?></div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <?php if ($isStaff && $staffDeptId === 0): ?>
                    <div class="form-alert">
                        บัญชีของคุณยังไม่ได้กำหนดแผนก กรุณาติดต่อผู้ดูแลระบบ
                    </div>
                <?php endif; ?>

                <!-- =================================
                     การ์ดรายชื่อนักศึกษาใบเดียว
                ================================== -->
                <section class="student-panel students-list-panel">

                    <!-- หัวข้อและจำนวนรายการ -->
                    <div class="student-panel-header">

                        <div>
                            <h2>รายชื่อนักศึกษาฝึกงาน</h2>
                        </div>

                        <div class="student-counts">

                            <span class="count-chip">
                                นักศึกษาฝึกงานทั้งหมด
                                <strong><?= number_format($stats['total']) ?></strong>
                            </span>

                            <span class="count-chip green">
                                กำลังฝึกงาน
                                <strong><?= number_format($stats['active']) ?></strong>
                            </span>

                            <span class="count-chip gray">
                                สิ้นสุดการฝึกงาน
                                <strong><?= number_format($stats['finished']) ?></strong>
                            </span>

                        </div>

                    </div>

                    <!-- ฟอร์มค้นหา -->
                    <form method="GET" action="students.php"
                        class="student-search-form <?= $isStaff ? 'is-staff' : '' ?>">

                        <div class="search-top-row">

                            <div class="field">
                                <label for="keyword">ค้นหานักศึกษา</label>
                                <input
                                    type="text"
                                    id="keyword"
                                    name="keyword"
                                    value="<?= h($searchKeyword) ?>"
                                    placeholder="ค้นหาด้วยชื่อ-สกุล"
                                    aria-label="ค้นหาด้วยชื่อ-สกุล"
                                >
                            </div>

                            <button type="submit" class="filter-btn">ค้นหา</button>

                            <a href="students.php"
                                class="filter-btn filter-btn-reset">ล้างค่า</a>

                        </div>

                        <div class="search-grid <?= $isStaff ? 'is-staff' : '' ?>">

                            <?php if (!$isStaff): ?>
                            <div class="field">
                                <label>หน่วยงาน / แผนก</label>
                                <select name="department_id">
                                    <option value="">ทุกหน่วยงาน</option>

                                    <?php foreach ($departments as $d): ?>
                                        <option
                                            value="<?= (int)$d['department_id'] ?>"
                                            <?= (string)$searchDepartment === (string)$d['department_id'] ? 'selected' : '' ?>
                                        >
                                            <?= h($d['department_name']) ?>
                                        </option>
                                    <?php endforeach; ?>

                                </select>
                            </div>
                            <?php endif; ?>

                            <div class="field">
                                <label>ช่วงวันที่ฝึกงาน : เริ่มต้น</label>
                                <input type="date" name="start_date"
                                    value="<?= h($searchStart) ?>">
                            </div>

                            <div class="field">
                                <label>ถึง</label>
                                <input type="date" name="end_date"
                                    value="<?= h($searchEnd) ?>">
                            </div>

                            <div class="field">
                                <label>สถานะนักศึกษา</label>
                                <select name="status" id="studentStatusFilter">
                                    <option value="">ทุกสถานะ</option>

                                    <option value="กำลังฝึกงาน"
                                        <?= $searchStatus === 'กำลังฝึกงาน' ? 'selected' : '' ?>>
                                        กำลังฝึกงาน
                                    </option>

                                    <option value="สิ้นสุดการฝึกงาน"
                                        <?= $searchStatus === 'สิ้นสุดการฝึกงาน' ? 'selected' : '' ?>>
                                        สิ้นสุดการฝึกงาน
                                    </option>

                                </select>
                            </div>

                        </div>

                    </form>

                    <!-- ตารางนักศึกษา -->
                    <div class="table-responsive">

                        <table class="students-table">

                            <thead>
                                <tr>
                                    <th>ลำดับ</th>
                                    <th>ชื่อ - สกุล</th>
                                    <th>สาขาวิชา / คณะ</th>
                                    <th>สถานศึกษา</th>
                                    <th><?= $isStaff ? 'พี่เลี้ยง' : 'หน่วยงาน / แผนก' ?></th>
                                    <th>วันที่เริ่มฝึกงาน</th>
                                    <th>วันที่สิ้นสุด</th>
                                    <th>สถานะ</th>

                                    <?php if (!$isStaff): ?>
                                        <th>จัดการ</th>
                                    <?php endif; ?>
                                </tr>
                            </thead>

                            <tbody>

                            <?php if (!$students): ?>

                                <tr>
                                    <td colspan="<?= $isStaff ? 8 : 9 ?>" class="empty-state">
                                        <i class="fa-regular fa-folder-open fa-2x"></i>
                                        <div style="margin-top:9px">
                                            ไม่พบข้อมูลนักศึกษา
                                        </div>
                                    </td>
                                </tr>

                            <?php else: ?>

                                <?php foreach ($students as $i => $r): ?>

                                    <?php
                                    $detail = [
                                        'fullname' => $r['fullname'],
                                        'institution' => $r['institution'],
                                        'faculty' => $r['faculty'],
                                        'major' => $r['major'],
                                        'phone' => $r['phone'],
                                        'email' => $r['email'],
                                        'address' => $r['address'],
                                        'department_name' => $r['department_name'],
                                        'mentor_name' => $r['mentor_name'],
                                        'start_date' => thaiDate($r['start_date']),
                                        'end_date' => thaiDate($r['end_date']),
                                        'status' => $r['status']
                                    ];

                                    $detailJson = json_encode(
                                        $detail,
                                        JSON_UNESCAPED_UNICODE |
                                        JSON_HEX_APOS |
                                        JSON_HEX_QUOT |
                                        JSON_HEX_TAG |
                                        JSON_HEX_AMP
                                    );
                                    ?>

                                    <tr>

                                        <td>
                                            <?= number_format($offset + $i + 1) ?>
                                        </td>

                                        <td>
                                            <a
                                                href="#"
                                                class="student-name-link js-student-detail"
                                                data-detail="<?= h($detailJson) ?>"
                                            >
                                                <?= h($r['fullname']) ?>
                                            </a>
                                        </td>

                                        <td>
                                            <?= h($r['major'] ?: '-') ?>
                                            <span class="student-sub">
                                                <?= h($r['faculty'] ?: '-') ?>
                                            </span>
                                        </td>

                                        <td>
                                            <?= h($r['institution'] ?: '-') ?>
                                        </td>

                                        <td>
                                            <?php if ($isStaff): ?>
                                                <?= h($r['mentor_name'] ?: 'ยังไม่ระบุ') ?>
                                            <?php else: ?>
                                                <?= h($r['department_name'] ?: '-') ?>
                                                <span class="student-sub">
                                                    พี่เลี้ยง: <?= h($r['mentor_name'] ?: 'ยังไม่ระบุ') ?>
                                                </span>
                                            <?php endif; ?>
                                        </td>

                                        <td><?= h(thaiDate($r['start_date'])) ?></td>

                                        <td><?= h(thaiDate($r['end_date'])) ?></td>

                                        <td>
                                            <span class="status-badge <?= h(statusClass($r['status'])) ?>">
                                                <?= h($r['status']) ?>
                                            </span>
                                        </td>

                                        <?php if (!$isStaff): ?>
                                        <td>
                                            <div class="action-group">

                                                <a
                                                    class="action-icon action-edit"
                                                    href="students.php?action=edit&id=<?= (int)$r['student_id'] ?>"
                                                    title="แก้ไขข้อมูล"
                                                    aria-label="แก้ไขข้อมูล"
                                                >
                                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>
                                                </a>

                                                <button
                                                    type="button"
                                                    class="action-icon action-delete js-delete-student"
                                                    data-id="<?= (int)$r['student_id'] ?>"
                                                    data-name="<?= h($r['fullname']) ?>"
                                                    title="ลบข้อมูล"
                                                    aria-label="ลบข้อมูล"
                                                >
                                                    <i class="fa-solid fa-trash-can"></i>
                                                </button>

                                            </div>
                                        </td>
                                        <?php endif; ?>

                                    </tr>

                                <?php endforeach; ?>

                            <?php endif; ?>

                            </tbody>

                        </table>

                    </div>

                    <!-- Pagination -->
                    <?php if ($totalPages > 1): ?>

                        <div class="pagination">

                            <div class="pagination-links">

                                <a
                                    class="<?= $page <= 1 ? 'disabled' : '' ?>"
                                    href="<?= h(pageLink(max(1, $page - 1), $paginationParams)) ?>"
                                >‹</a>

                                <?php
                                $startPage = max(1, $page - 2);
                                $endPage = min($totalPages, $page + 2);
                                ?>

                                <?php if ($startPage > 1): ?>

                                    <a href="<?= h(pageLink(1, $paginationParams)) ?>">1</a>

                                    <?php if ($startPage > 2): ?>
                                        <span>…</span>
                                    <?php endif; ?>

                                <?php endif; ?>

                                <?php for ($p = $startPage; $p <= $endPage; $p++): ?>

                                    <?php if ($p === $page): ?>
                                        <span class="current"><?= $p ?></span>
                                    <?php else: ?>
                                        <a href="<?= h(pageLink($p, $paginationParams)) ?>">
                                            <?= $p ?>
                                        </a>
                                    <?php endif; ?>

                                <?php endfor; ?>

                                <?php if ($endPage < $totalPages): ?>

                                    <?php if ($endPage < $totalPages - 1): ?>
                                        <span>…</span>
                                    <?php endif; ?>

                                    <a href="<?= h(pageLink($totalPages, $paginationParams)) ?>">
                                        <?= $totalPages ?>
                                    </a>

                                <?php endif; ?>

                                <a
                                    class="<?= $page >= $totalPages ? 'disabled' : '' ?>"
                                    href="<?= h(pageLink(min($totalPages, $page + 1), $paginationParams)) ?>"
                                >›</a>

                            </div>

                        </div>

                    <?php endif; ?>

                </section>

            <?php endif; ?>

        </div>

    </main>

</div>

<!-- =========================================
     Popup รายละเอียดนักศึกษา
========================================= -->
<div class="student-modal-backdrop" id="detailBackdrop" aria-hidden="true">

    <section class="student-modal"
        role="dialog"
        aria-modal="true"
        aria-labelledby="detailTitle">

        <div class="modal-head">

            <div>
                <h3 id="detailTitle">รายละเอียดนักศึกษา</h3>
                <p>ข้อมูลส่วนตัว การศึกษา และการฝึกงาน</p>
            </div>

            <button type="button" class="modal-close"
                data-close="detail" aria-label="ปิด">
                <i class="fa-solid fa-xmark"></i>
            </button>

        </div>

        <div class="modal-body">

            <div class="detail-hero">

                <div class="detail-avatar">
                    <i class="fa-solid fa-user-graduate"></i>
                </div>

                <div>
                    <h4 id="detailName">-</h4>
                    <div style="margin-top:7px" id="detailStatus"></div>
                </div>

            </div>

            <div class="form-section-title">ข้อมูลส่วนตัว</div>

            <div class="detail-grid">

                <div class="detail-item">
                    <span>เบอร์โทรศัพท์</span>
                    <strong id="detailPhone">-</strong>
                </div>

                <div class="detail-item">
                    <span>อีเมล</span>
                    <strong id="detailEmail">-</strong>
                </div>

                <div class="detail-item full">
                    <span>ที่อยู่</span>
                    <strong id="detailAddress">-</strong>
                </div>

            </div>

            <div class="form-section-title">ข้อมูลการศึกษา</div>

            <div class="detail-grid">

                <div class="detail-item">
                    <span>สถานศึกษา</span>
                    <strong id="detailInstitution">-</strong>
                </div>

                <div class="detail-item">
                    <span>คณะ</span>
                    <strong id="detailFaculty">-</strong>
                </div>

                <div class="detail-item">
                    <span>สาขาวิชา</span>
                    <strong id="detailMajor">-</strong>
                </div>

            </div>

            <div class="form-section-title">ข้อมูลการฝึกงาน</div>

            <div class="detail-grid">

                <div class="detail-item">
                    <span>วันที่เริ่มฝึกงาน</span>
                    <strong id="detailStart">-</strong>
                </div>

                <div class="detail-item">
                    <span>วันที่สิ้นสุดการฝึกงาน</span>
                    <strong id="detailEnd">-</strong>
                </div>

                <?php if (!$isStaff): ?>
                <div class="detail-item full">
                    <span>หน่วยงาน / แผนก</span>
                    <strong id="detailDepartment">-</strong>
                </div>
                <?php endif; ?>

                <div class="detail-item full">
                    <span>พี่เลี้ยง</span>
                    <strong id="detailMentor">-</strong>
                </div>

            </div>

        </div>

        <div class="modal-footer">
            <button type="button" class="btn-outline" data-close="detail">
                ปิดหน้าต่าง
            </button>
        </div>

    </section>

</div>

<!-- =========================================
     Popup ยืนยันลบ
========================================= -->
<div class="student-modal-backdrop" id="deleteBackdrop" aria-hidden="true">

    <section class="student-modal confirm-modal"
        role="dialog"
        aria-modal="true"
        aria-labelledby="deleteTitle">

        <div class="modal-body">

            <div class="warning-icon">
                <i class="fa-solid fa-trash-can"></i>
            </div>

            <div class="confirm-title" id="deleteTitle">
                ยืนยันการลบนักศึกษา?
            </div>

            <div class="confirm-text">

                คุณกำลังจะลบนักศึกษา

                <br>

                <strong id="deleteStudentName"></strong>

                <br><br>

                ระบบจะลบประวัติการลงเวลา บันทึกการปฏิบัติงาน
                และข้อมูลการลาที่เกี่ยวข้องด้วย

                <br><br>

                <strong style="color:#c24141">
                    การดำเนินการนี้ไม่สามารถย้อนกลับได้
                </strong>

            </div>

        </div>

        <div class="modal-footer">

            <button type="button" class="btn-outline" data-close="delete">
                ยกเลิก
            </button>

            <form method="POST" action="students.php">

                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="form_action" value="delete">
                <input type="hidden" name="student_id" id="deleteStudentId">

                <button type="submit" class="btn-delete-confirm">
                    <i class="fa-solid fa-trash-can"></i>
                    ยืนยันลบข้อมูล
                </button>

            </form>

        </div>

    </section>

</div>

<script>
document.addEventListener('DOMContentLoaded', function () {

    /* =========================================
       ค้นหาอัตโนมัติ
    ========================================= */
    const studentSearchForm = document.querySelector('.student-search-form');

    if (studentSearchForm) {

        const keywordInput = studentSearchForm.querySelector(
            'input[name="keyword"]'
        );

        const autoChangeFields = studentSearchForm.querySelectorAll(
            'select[name="department_id"], select[name="status"]'
        );

        const dateFields = studentSearchForm.querySelectorAll(
            'input[name="start_date"], input[name="end_date"]'
        );

        let keywordTimer = null;
        let dateTimer = null;

        function submitDateFilterWhenComplete() {

            const startDate = studentSearchForm.querySelector(
                'input[name="start_date"]'
            );

            const endDate = studentSearchForm.querySelector(
                'input[name="end_date"]'
            );

            if (!startDate || !endDate ||
                !startDate.value || !endDate.value) {
                return;
            }

            window.clearTimeout(dateTimer);
            window.clearTimeout(keywordTimer);

            dateTimer = window.setTimeout(function () {
                studentSearchForm.requestSubmit();
            }, 0);
        }

        dateFields.forEach(function (field) {
            field.addEventListener('change', submitDateFilterWhenComplete);
        });

        if (keywordInput) {

            keywordInput.addEventListener('input', function () {

                window.clearTimeout(keywordTimer);

                keywordTimer = window.setTimeout(function () {
                    studentSearchForm.requestSubmit();
                }, 450);

            });

            keywordInput.addEventListener('keydown', function (event) {

                if (event.key === 'Enter') {
                    event.preventDefault();
                    window.clearTimeout(keywordTimer);
                    studentSearchForm.requestSubmit();
                }

            });

        }

        autoChangeFields.forEach(function (field) {

            field.addEventListener('change', function () {
                window.clearTimeout(keywordTimer);
                studentSearchForm.requestSubmit();
            });

        });

    }

    /* =========================================
       Popup
    ========================================= */
    const detailBackdrop = document.getElementById('detailBackdrop');
    const deleteBackdrop = document.getElementById('deleteBackdrop');

    function openModal(element) {
        element.classList.add('show');
        element.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';
    }

    function closeModal(element) {

        element.classList.remove('show');
        element.setAttribute('aria-hidden', 'true');

        if (!document.querySelector('.student-modal-backdrop.show')) {
            document.body.style.overflow = '';
        }

    }

    /* =========================================
       ดูรายละเอียดนักศึกษา
    ========================================= */
    document.querySelectorAll('.js-student-detail').forEach(function (link) {

        link.addEventListener('click', function (event) {

            event.preventDefault();

            let data;

            try {
                data = JSON.parse(this.dataset.detail);
            } catch (error) {
                alert('ไม่สามารถอ่านข้อมูลนักศึกษาได้');
                return;
            }

            function setText(id, value) {

                const el = document.getElementById(id);

                if (el) {
                    el.textContent = value || '-';
                }

            }

            setText('detailName', data.fullname);
            setText('detailPhone', data.phone);
            setText('detailEmail', data.email);
            setText('detailAddress', data.address);
            setText('detailInstitution', data.institution);
            setText('detailFaculty', data.faculty);
            setText('detailMajor', data.major);
            setText('detailStart', data.start_date);
            setText('detailEnd', data.end_date);
            setText('detailDepartment', data.department_name);
            setText('detailMentor', data.mentor_name);

            const statusContainer = document.getElementById('detailStatus');
            const badge = document.createElement('span');

            badge.className = 'status-badge ' +
                (
                    data.status === 'กำลังฝึกงาน'
                        ? 'active'
                        : data.status === 'สิ้นสุดการฝึกงาน'
                            ? 'ended'
                            : 'cancelled'
                );

            badge.textContent = data.status || '-';

            statusContainer.replaceChildren(badge);

            openModal(detailBackdrop);

        });

    });

    /* =========================================
       ยืนยันลบ
    ========================================= */
    document.querySelectorAll('.js-delete-student').forEach(function (button) {

        button.addEventListener('click', function () {

            document.getElementById('deleteStudentId').value =
                this.dataset.id;

            document.getElementById('deleteStudentName').textContent =
                this.dataset.name;

            openModal(deleteBackdrop);

        });

    });

    /* =========================================
       ปิด Popup
    ========================================= */
    document.querySelectorAll('[data-close]').forEach(function (button) {

        button.addEventListener('click', function () {

            if (this.dataset.close === 'detail') {
                closeModal(detailBackdrop);
            } else {
                closeModal(deleteBackdrop);
            }

        });

    });

    [detailBackdrop, deleteBackdrop].forEach(function (backdrop) {

        backdrop.addEventListener('click', function (event) {

            if (event.target === backdrop) {
                closeModal(backdrop);
            }

        });

    });

    document.addEventListener('keydown', function (event) {

        if (event.key === 'Escape') {
            closeModal(detailBackdrop);
            closeModal(deleteBackdrop);
        }

    });

    /* =========================================
       เมนู Sidebar มือถือ
    ========================================= */
    const sidebar = document.querySelector('.sidebar');
    const menuButton = document.querySelector('.mobile-menu-btn');
    const overlay = document.querySelector('.sidebar-overlay');

    if (sidebar && menuButton && overlay) {

        menuButton.addEventListener('click', function () {
            sidebar.classList.toggle('open');
            overlay.classList.toggle('show');
        });

        overlay.addEventListener('click', function () {
            sidebar.classList.remove('open');
            overlay.classList.remove('show');
        });

    }

});
</script>

</body>
</html>