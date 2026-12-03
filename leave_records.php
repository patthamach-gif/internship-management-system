<?php
declare(strict_types=1);

session_start();
date_default_timezone_set('Asia/Bangkok');
require_once __DIR__ . '/db.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: index.php');
    exit;
}

$role = (string)($_SESSION['role'] ?? '');
if (!in_array($role, ['Admin', 'Staff', 'Student'], true)) {
    session_destroy();
    header('Location: index.php');
    exit;
}

if (!isset($pdo) || !$pdo instanceof PDO) {
    http_response_code(500);
    exit('ไม่สามารถเชื่อมต่อฐานข้อมูลได้ กรุณาตรวจสอบไฟล์ db.php');
}

$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);

$userId = (int)$_SESSION['user_id'];
$fullname = (string)($_SESSION['fullname'] ?? $_SESSION['username'] ?? 'ผู้ใช้งาน');

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = (string)$_SESSION['csrf_token'];

function h($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function thaiDate(?string $date): string
{
    if (!$date) return '-';
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $dt ? $dt->format('d/m/') . ((int)$dt->format('Y') + 543) : '-';
}

function statusClass(string $status): string
{
    if ($status === 'อนุมัติ') return 'approved';
    if ($status === 'ไม่อนุมัติ') return 'rejected';
    return 'pending';
}

function redirectWithFlash(string $type, string $message, string $query = ''): void
{
    $_SESSION['leave_flash'] = ['type' => $type, 'message' => $message];
    header('Location: leave_records.php' . ($query !== '' ? '?' . $query : ''));
    exit;
}

function validYmd(string $value): bool
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $errors = DateTimeImmutable::getLastErrors();
    return $date !== false
        && $date->format('Y-m-d') === $value
        && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0));
}

$student = null;
$studentId = 0;
$userData = [];
$flash = $_SESSION['leave_flash'] ?? null;
unset($_SESSION['leave_flash']);

try {
    $userStmt = $pdo->prepare(
        'SELECT u.fullname, s.profile_image
         FROM users u
         LEFT JOIN students s ON s.user_id = u.user_id
         WHERE u.user_id = :user_id LIMIT 1'
    );
    $userStmt->execute(['user_id' => $userId]);
    $userData = $userStmt->fetch(PDO::FETCH_ASSOC) ?: [];

    if (!empty($userData['fullname'])) {
        $fullname = (string)$userData['fullname'];
        $_SESSION['fullname'] = $fullname;
    }

    if ($role === 'Student') {
        $studentStmt = $pdo->prepare(
            'SELECT s.student_id, s.user_id, s.fullname, s.major, s.institution,
                    s.faculty, s.status, s.department_id, d.department_name
             FROM students s
             LEFT JOIN departments d ON d.department_id = s.department_id
             WHERE s.user_id = :user_id LIMIT 1'
        );
        $studentStmt->execute(['user_id' => $userId]);
        $student = $studentStmt->fetch(PDO::FETCH_ASSOC);

        if (!$student) {
            http_response_code(403);
            exit('ไม่พบข้อมูลนักศึกษาที่เชื่อมโยงกับบัญชีนี้');
        }
        $studentId = (int)$student['student_id'];
    }

    // เจ้าหน้าที่: เห็นเฉพาะคำขอลาของนักศึกษาในแผนกตนเอง และอนุมัติ/ไม่อนุมัติได้
    $staffDeptId = 0;
    if ($role === 'Staff') {
        $deptStmt = $pdo->prepare('SELECT department_id FROM users WHERE user_id = :user_id LIMIT 1');
        $deptStmt->execute(['user_id' => $userId]);
        $staffDeptId = (int)$deptStmt->fetchColumn();
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($csrfToken, (string)($_POST['csrf_token'] ?? ''))) {
            redirectWithFlash('error', 'คำขอไม่ถูกต้องหรือหมดอายุ กรุณาลองใหม่');
        }

        $action = (string)($_POST['action'] ?? '');

        if ($action === 'submit_leave') {
            if ($role !== 'Student' || !$student) {
                http_response_code(403);
                exit('ไม่มีสิทธิ์ดำเนินการ');
            }
            if (($student['status'] ?? '') !== 'กำลังฝึกงาน') {
                redirectWithFlash('error', 'สถานะนักศึกษาไม่สามารถยื่นคำขอลาได้');
            }

            $leaveDate = trim((string)($_POST['leave_date'] ?? ''));
            $leaveType = trim((string)($_POST['leave_type'] ?? ''));
            $reason = trim((string)($_POST['reason'] ?? ''));

            if (!validYmd($leaveDate)) redirectWithFlash('error', 'กรุณาเลือกวันที่ลาให้ถูกต้อง');
            if (!in_array($leaveType, ['ลาป่วย', 'ลากิจ', 'อื่น ๆ'], true)) {
                redirectWithFlash('error', 'ประเภทการลาไม่ถูกต้อง');
            }
            if ($reason === '' || mb_strlen($reason, 'UTF-8') > 2000) {
                redirectWithFlash('error', 'กรุณาระบุเหตุผลการลา (ไม่เกิน 2,000 ตัวอักษร)');
            }

            try {
                $pdo->beginTransaction();

                $lockStmt = $pdo->prepare(
                    'SELECT student_id, status FROM students
                     WHERE student_id = :student_id AND user_id = :user_id FOR UPDATE'
                );
                $lockStmt->execute(['student_id' => $studentId, 'user_id' => $userId]);
                $lockedStudent = $lockStmt->fetch(PDO::FETCH_ASSOC);

                if (!$lockedStudent || $lockedStudent['status'] !== 'กำลังฝึกงาน') {
                    throw new RuntimeException('สถานะนักศึกษาไม่สามารถยื่นคำขอลาได้');
                }

                $attendanceStmt = $pdo->prepare(
                    'SELECT attendance_id FROM attendance
                     WHERE student_id = :student_id AND attendance_date = :leave_date LIMIT 1'
                );
                $attendanceStmt->execute(['student_id' => $studentId, 'leave_date' => $leaveDate]);
                if ($attendanceStmt->fetchColumn()) {
                    throw new RuntimeException('วันที่เลือกมีรายการบันทึกเวลาแล้ว ไม่สามารถยื่นลาได้');
                }

                $duplicateStmt = $pdo->prepare(
                    "SELECT leave_id FROM leave_records
                     WHERE student_id = :student_id AND leave_date = :leave_date
                       AND leave_status IN ('รออนุมัติ', 'อนุมัติ') LIMIT 1"
                );
                $duplicateStmt->execute(['student_id' => $studentId, 'leave_date' => $leaveDate]);
                if ($duplicateStmt->fetchColumn()) {
                    throw new RuntimeException('วันที่เลือกมีคำขอลาที่รออนุมัติหรือได้รับอนุมัติแล้ว');
                }

                $insertStmt = $pdo->prepare(
                    "INSERT INTO leave_records
                     (student_id, leave_date, leave_type, reason, created_at, leave_status)
                     VALUES (:student_id, :leave_date, :leave_type, :reason, :created_at, 'รออนุมัติ')"
                );
                $insertStmt->execute([
                    'student_id' => $studentId,
                    'leave_date' => $leaveDate,
                    'leave_type' => $leaveType,
                    'reason' => $reason,
                    'created_at' => date('Y-m-d H:i:s')
                ]);

                $pdo->commit();
                redirectWithFlash('success', 'ส่งคำขอลาเรียบร้อยแล้ว กรุณารอผู้ดูแลระบบพิจารณา');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                if ($e instanceof RuntimeException) redirectWithFlash('error', $e->getMessage());
                error_log('Leave submission error: ' . $e->getMessage());
                redirectWithFlash('error', 'ไม่สามารถส่งคำขอลาได้ กรุณาลองใหม่หรือติดต่อผู้ดูแลระบบ');
            }
        }

        if ($action === 'review_leave') {
            if (!in_array($role, ['Admin', 'Staff'], true)) {
                http_response_code(403);
                exit('ไม่มีสิทธิ์ดำเนินการ');
            }

            $leaveId = filter_var($_POST['leave_id'] ?? null, FILTER_VALIDATE_INT);
            $decision = trim((string)($_POST['decision'] ?? ''));
            $reviewNote = trim((string)($_POST['review_note'] ?? ''));

            if (!$leaveId || $leaveId < 1) redirectWithFlash('error', 'รหัสคำขอลาไม่ถูกต้อง');
            if (!in_array($decision, ['อนุมัติ', 'ไม่อนุมัติ'], true)) {
                redirectWithFlash('error', 'ผลการพิจารณาไม่ถูกต้อง');
            }
            if (mb_strlen($reviewNote, 'UTF-8') > 2000) {
                redirectWithFlash('error', 'หมายเหตุต้องไม่เกิน 2,000 ตัวอักษร');
            }

            try {
                $pdo->beginTransaction();

                // เจ้าหน้าที่พิจารณาได้เฉพาะคำขอของนักศึกษาในแผนกตนเอง
                if ($role === 'Staff') {
                    $pendingStmt = $pdo->prepare(
                        "SELECT l.leave_id FROM leave_records l
                         INNER JOIN students s ON s.student_id = l.student_id
                         WHERE l.leave_id = :leave_id AND l.leave_status = 'รออนุมัติ'
                           AND s.department_id = :dept FOR UPDATE"
                    );
                    $pendingStmt->execute(['leave_id' => $leaveId, 'dept' => $staffDeptId]);
                } else {
                    $pendingStmt = $pdo->prepare(
                        "SELECT leave_id FROM leave_records
                         WHERE leave_id = :leave_id AND leave_status = 'รออนุมัติ' FOR UPDATE"
                    );
                    $pendingStmt->execute(['leave_id' => $leaveId]);
                }
                if (!$pendingStmt->fetchColumn()) {
                    throw new RuntimeException('คำขอนี้ถูกพิจารณาแล้วหรือไม่มีอยู่ในระบบ');
                }

                $reviewStmt = $pdo->prepare(
                    'UPDATE leave_records
                     SET leave_status = :leave_status, reviewed_by = :reviewed_by,
                         reviewed_at = :reviewed_at, review_note = :review_note
                     WHERE leave_id = :leave_id AND leave_status = :old_status'
                );
                $reviewStmt->execute([
                    'leave_status' => $decision,
                    'reviewed_by' => $userId,
                    'reviewed_at' => date('Y-m-d H:i:s'),
                    'review_note' => $reviewNote !== '' ? $reviewNote : null,
                    'leave_id' => $leaveId,
                    'old_status' => 'รออนุมัติ'
                ]);

                if ($reviewStmt->rowCount() !== 1) {
                    throw new RuntimeException('ไม่สามารถบันทึกผลการพิจารณาได้ เนื่องจากสถานะคำขอเปลี่ยนแปลง');
                }

                $pdo->commit();
                redirectWithFlash('success', 'บันทึกผลการพิจารณาคำขอเรียบร้อยแล้ว');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                if ($e instanceof RuntimeException) redirectWithFlash('error', $e->getMessage());
                error_log('Leave review error: ' . $e->getMessage());
                redirectWithFlash('error', 'ไม่สามารถบันทึกผลการพิจารณาได้ กรุณาลองใหม่');
            }
        }

        // ผู้ดูแลระบบ: แก้ไขข้อมูลคำขอลา + ใส่ความเห็นได้จริง
        if ($action === 'admin_update_leave') {
            if ($role !== 'Admin') {
                http_response_code(403);
                exit('ไม่มีสิทธิ์ดำเนินการ');
            }

            $leaveId = filter_var($_POST['leave_id'] ?? null, FILTER_VALIDATE_INT);
            $leaveDate = trim((string)($_POST['leave_date'] ?? ''));
            $leaveType = trim((string)($_POST['leave_type'] ?? ''));
            $reason = trim((string)($_POST['reason'] ?? ''));
            $newStatus = trim((string)($_POST['leave_status'] ?? ''));
            $reviewNote = trim((string)($_POST['review_note'] ?? ''));
            $backQuery = (string)($_POST['back_query'] ?? '');

            if (!$leaveId || $leaveId < 1) redirectWithFlash('error', 'รหัสคำขอลาไม่ถูกต้อง', $backQuery);
            if (!validYmd($leaveDate)) redirectWithFlash('error', 'กรุณาเลือกวันที่ลาให้ถูกต้อง', $backQuery);
            if (!in_array($leaveType, ['ลาป่วย', 'ลากิจ', 'อื่น ๆ'], true)) {
                redirectWithFlash('error', 'ประเภทการลาไม่ถูกต้อง', $backQuery);
            }
            if (!in_array($newStatus, ['รออนุมัติ', 'อนุมัติ', 'ไม่อนุมัติ'], true)) {
                redirectWithFlash('error', 'สถานะไม่ถูกต้อง', $backQuery);
            }
            if ($reason === '' || mb_strlen($reason, 'UTF-8') > 2000) {
                redirectWithFlash('error', 'กรุณาระบุเหตุผลการลา (ไม่เกิน 2,000 ตัวอักษร)', $backQuery);
            }
            if (mb_strlen($reviewNote, 'UTF-8') > 2000) {
                redirectWithFlash('error', 'ความเห็นต้องไม่เกิน 2,000 ตัวอักษร', $backQuery);
            }

            try {
                $pdo->beginTransaction();

                $curStmt = $pdo->prepare(
                    'SELECT leave_id, student_id, leave_status, reviewed_by, reviewed_at, review_note
                     FROM leave_records WHERE leave_id = :leave_id FOR UPDATE'
                );
                $curStmt->execute(['leave_id' => $leaveId]);
                $cur = $curStmt->fetch(PDO::FETCH_ASSOC);
                if (!$cur) {
                    throw new RuntimeException('ไม่พบคำขอลาที่ต้องการแก้ไข');
                }

                // วันที่ลาซ้ำกับคำขออื่นของนักศึกษาคนเดียวกัน
                if ($newStatus !== 'ไม่อนุมัติ') {
                    $dupStmt = $pdo->prepare(
                        "SELECT leave_id FROM leave_records
                         WHERE student_id = :student_id AND leave_date = :leave_date
                           AND leave_id <> :leave_id
                           AND leave_status IN ('รออนุมัติ', 'อนุมัติ') LIMIT 1"
                    );
                    $dupStmt->execute([
                        'student_id' => $cur['student_id'],
                        'leave_date' => $leaveDate,
                        'leave_id' => $leaveId
                    ]);
                    if ($dupStmt->fetchColumn()) {
                        throw new RuntimeException('วันที่เลือกมีคำขอลาอื่นที่รออนุมัติหรือได้รับอนุมัติแล้ว');
                    }
                }

                // รออนุมัติ = ยังไม่มีผู้พิจารณา, อื่น ๆ = บันทึกผู้พิจารณาล่าสุด
                $noteValue = $reviewNote !== '' ? $reviewNote : null;
                if ($newStatus === 'รออนุมัติ') {
                    $reviewedBy = null;
                    $reviewedAt = null;
                } else {
                    $changed = ($cur['leave_status'] !== $newStatus)
                        || ((string)$cur['review_note'] !== $reviewNote)
                        || empty($cur['reviewed_at']);
                    $reviewedBy = $changed ? $userId : $cur['reviewed_by'];
                    $reviewedAt = $changed ? date('Y-m-d H:i:s') : $cur['reviewed_at'];
                }

                $upd = $pdo->prepare(
                    'UPDATE leave_records
                     SET leave_date = :leave_date, leave_type = :leave_type, reason = :reason,
                         leave_status = :leave_status, reviewed_by = :reviewed_by,
                         reviewed_at = :reviewed_at, review_note = :review_note
                     WHERE leave_id = :leave_id'
                );
                $upd->execute([
                    'leave_date' => $leaveDate,
                    'leave_type' => $leaveType,
                    'reason' => $reason,
                    'leave_status' => $newStatus,
                    'reviewed_by' => $reviewedBy,
                    'reviewed_at' => $reviewedAt,
                    'review_note' => $noteValue,
                    'leave_id' => $leaveId
                ]);

                $pdo->commit();
                redirectWithFlash('success', 'บันทึกการแก้ไขคำขอลาเรียบร้อยแล้ว', $backQuery);
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                if ($e instanceof RuntimeException) redirectWithFlash('error', $e->getMessage(), $backQuery);
                error_log('Leave admin update error: ' . $e->getMessage());
                redirectWithFlash('error', 'ไม่สามารถบันทึกการแก้ไขได้ กรุณาลองใหม่', $backQuery);
            }
        }

        redirectWithFlash('error', 'ไม่พบคำสั่งที่ต้องการดำเนินการ');
    }

    $search = trim((string)($_GET['q'] ?? ''));
    $filterStatus = trim((string)($_GET['status'] ?? ''));
    $filterType = trim((string)($_GET['type'] ?? ''));
    $dateFrom = trim((string)($_GET['date_from'] ?? ''));
    $dateTo = trim((string)($_GET['date_to'] ?? ''));

    $validStatuses = ['รออนุมัติ', 'อนุมัติ', 'ไม่อนุมัติ'];
    $validTypes = ['ลาป่วย', 'ลากิจ', 'อื่น ๆ'];
    if (!in_array($filterStatus, $validStatuses, true)) $filterStatus = '';
    if (!in_array($filterType, $validTypes, true)) $filterType = '';
    if ($dateFrom !== '' && !validYmd($dateFrom)) $dateFrom = '';
    if ($dateTo !== '' && !validYmd($dateTo)) $dateTo = '';

    $where = [];
    $params = [];

    if ($role === 'Staff') {
        $where[] = 's.department_id = :staff_dept';
        $params['staff_dept'] = $staffDeptId;
    }

    if ($role === 'Student') {
        $where[] = 'l.student_id = :student_id';
        $params['student_id'] = $studentId;
    } elseif ($search !== '') {
        $where[] = '(s.fullname LIKE :search_student_name OR u.fullname LIKE :search_user_name)';
        $like = '%' . $search . '%';
        $params['search_student_name'] = $like;
        $params['search_user_name'] = $like;
    }

    if ($filterStatus !== '') {
        $where[] = 'l.leave_status = :filter_status';
        $params['filter_status'] = $filterStatus;
    }
    if ($filterType !== '') {
        $where[] = 'l.leave_type = :filter_type';
        $params['filter_type'] = $filterType;
    }
    if ($dateFrom !== '') {
        $where[] = 'l.leave_date >= :date_from';
        $params['date_from'] = $dateFrom;
    }
    if ($dateTo !== '') {
        $where[] = 'l.leave_date <= :date_to';
        $params['date_to'] = $dateTo;
    }

    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $countStmt = $pdo->prepare(
        "SELECT COUNT(*) AS total,
                SUM(CASE WHEN l.leave_status = 'รออนุมัติ' THEN 1 ELSE 0 END) AS pending,
                SUM(CASE WHEN l.leave_status = 'อนุมัติ' THEN 1 ELSE 0 END) AS approved,
                SUM(CASE WHEN l.leave_status = 'ไม่อนุมัติ' THEN 1 ELSE 0 END) AS rejected
         FROM leave_records l
         INNER JOIN students s ON s.student_id = l.student_id
         LEFT JOIN users u ON u.user_id = s.user_id $whereSql"
    );
    $countStmt->execute($params);
    $stats = $countStmt->fetch(PDO::FETCH_ASSOC) ?: [];

    // แบ่งหน้า: แสดงหน้าละ 50 รายการ
    $perPage = 50;
    $totalRows = (int)($stats['total'] ?? 0);
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $page = min(max(1, (int)($_GET['page'] ?? 1)), $totalPages);
    $offset = ($page - 1) * $perPage;

    $listStmt = $pdo->prepare(
        "SELECT l.leave_id, l.student_id, l.leave_date, l.leave_type, l.reason,
                l.created_at, l.leave_status, l.reviewed_by, l.reviewed_at, l.review_note,
                COALESCE(NULLIF(s.fullname, ''), u.fullname) AS student_name,
                d.department_name, reviewer.fullname AS reviewer_name
         FROM leave_records l
         INNER JOIN students s ON s.student_id = l.student_id
         LEFT JOIN users u ON u.user_id = s.user_id
         LEFT JOIN departments d ON d.department_id = s.department_id
         LEFT JOIN users reviewer ON reviewer.user_id = l.reviewed_by
         $whereSql
         ORDER BY CASE WHEN l.leave_status = 'รออนุมัติ' THEN 0 ELSE 1 END,
                  l.leave_date DESC, l.leave_id DESC
         LIMIT " . $perPage . " OFFSET " . $offset
    );
    $listStmt->execute($params);
    $leaveRows = $listStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    error_log('Leave records database error: ' . $e->getMessage());
    http_response_code(500);
    exit('ไม่สามารถโหลดข้อมูลการลาได้ กรุณาตรวจสอบการเชื่อมต่อและโครงสร้างฐานข้อมูล');
}

$profileImage = $userData['profile_image'] ?? null;
$imagePath = $profileImage ? __DIR__ . '/' . ltrim((string)$profileImage, '/\\') : '';
$hasProfileImage = $profileImage && is_file($imagePath);
$imageVersion = $hasProfileImage ? (string)filemtime($imagePath) : '0';

$queryString = http_build_query([
    'q' => $search, 'status' => $filterStatus, 'type' => $filterType,
    'date_from' => $dateFrom, 'date_to' => $dateTo
]);
$pageUrl = static function (int $p) use ($queryString): string {
    return 'leave_records.php?' . ($queryString !== '' ? $queryString . '&' : '') . 'page=' . $p;
};
?>
<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>ประวัติการลา</title>
<link rel="stylesheet" href="style.css?v=31">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<style>
body{background:#f7f8fa;font-family:'Prompt',sans-serif}
.leave-page{--ink:#1f2937;--ink2:#4b5563;--muted:#8a93a3;--line:#eceef2;--blue:#2877b9;width:100%;max-width:1500px;margin:0 auto;color:var(--ink);font-family:'Prompt',sans-serif}
.leave-page *{font-family:'Prompt',sans-serif;box-sizing:border-box}
.panel{margin-bottom:20px;padding:24px 26px;background:#fff;border:1px solid var(--line);border-radius:14px;box-shadow:0 1px 2px rgba(16,24,40,.04)}
.panel-heading{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;margin-bottom:17px}
.panel-heading h2{margin:0;color:var(--ink);font-size:16px;font-weight:600}.panel-heading p{margin:3px 0 0;color:var(--muted);font-size:12px}
.count-pill{padding:5px 12px;border-radius:20px;color:#2877b9;background:#eaf3fc;font-size:14px;font-weight:500;white-space:nowrap}
.count-pill b{font-weight:700;font-size:15px}
.alert{padding:12px 15px;margin-bottom:17px;border-radius:10px;font-size:13px;line-height:1.65}
.alert.success{color:#167345;background:#ecfdf3;border:1px solid #c9f0d8}.alert.error{color:#b42318;background:#fff1f1;border:1px solid #ffd4d4}
.form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:15px 18px}.form-group{min-width:0}.form-group.full{grid-column:1/-1}
.form-group label{display:block;margin-bottom:7px;color:#34445a;font-size:12px;font-weight:500}
.form-control{display:block;width:100%;height:43px;padding:9px 12px;border:1px solid #dce4ed;border-radius:9px;outline:none;color:#26364a;background:#fbfcfe;font-size:12px;transition:.2s}
.form-control:focus{border-color:#3978b8;background:#fff;box-shadow:0 0 0 3px rgba(57,120,184,.10)}
.form-control::placeholder{color:#aab5c2}textarea.form-control{height:auto;min-height:95px;resize:vertical}
.form-hint,.sub-text{display:block;margin-top:4px;color:var(--muted);font-size:11px}
.btn{height:39px;display:inline-flex;align-items:center;justify-content:center;gap:7px;padding:8px 15px;border:0;border-radius:9px;font-size:12px;font-weight:500;text-decoration:none;white-space:nowrap;cursor:pointer;transition:.18s}
.btn-primary{color:#fff;background:linear-gradient(110deg,#174b7b,#2877b9);box-shadow:0 4px 10px rgba(35,100,157,.14)}
.btn-primary:hover{background:linear-gradient(110deg,#102b4d,#2168a8)}
.btn-success{color:#fff;background:#16834a}.btn-danger{color:#fff;background:#c23b3b}
.btn-light{color:#315778;background:#eaf3fc;border:1px solid #dce8f5}.btn-light:hover{background:#dcecff}
.filter-grid{display:grid;grid-template-columns:minmax(0,2fr) repeat(4,minmax(0,1fr)) auto;gap:12px;align-items:end;margin-bottom:20px}
.filter-grid .form-group{min-width:0}.filter-grid .form-group label{margin-bottom:7px;white-space:nowrap}
.filter-grid .form-control{height:42px;min-height:42px;font-size:14px;border-radius:10px;background:#fff}
.filter-actions label{visibility:hidden}.filter-btns{display:flex;gap:8px;white-space:nowrap}.filter-btns .btn{height:43px!important;min-height:43px;margin:0!important;padding:0 22px;border:1px solid #2877b9;border-radius:10px;font-size:14px;line-height:1;box-sizing:border-box;box-shadow:none!important;transform:none!important;transition:background .15s}.filter-btns .btn-primary{color:#fff;background:#2877b9}.filter-btns .btn-primary:hover{background:#1f6aa8;transform:none!important;box-shadow:none!important}.filter-btns .btn-light{color:#4b5563;background:#fff;border-color:#e1e4ea}.filter-btns .btn-light:hover{background:#f7f8fa}
.table-wrap{width:100%;overflow-x:auto}
.pager{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;margin-top:16px;padding-top:16px;border-top:1px solid #f2f4f7;font-size:13px;color:var(--muted)}
.pager-nav{display:flex;align-items:center;gap:8px}
.pager-nav a,.pager-nav .b{padding:7px 14px;border:1px solid #e1e4ea;border-radius:8px;background:#fff;color:#4b5563;text-decoration:none}
.pager-nav a:hover{background:#f7f8fa}
.pager-nav .b{opacity:.45}
.leave-page table{width:100%;min-width:850px;border-collapse:collapse}
.leave-page th{padding:13px 16px;text-align:center;white-space:nowrap;color:var(--ink);background:#f1f4fb;font-size:14px;font-weight:600;border-bottom:2px solid #dbe2f3}
.leave-page th:first-child{border-top-left-radius:10px}.leave-page th:last-child{border-top-right-radius:10px}
.leave-page td{padding:16px;color:var(--ink2);font-size:14px;border-bottom:1px solid #eceef2;vertical-align:middle}
.leave-page tbody tr:hover{background:#fafbfc}.leave-page tbody tr:last-child td{border-bottom:0}
.student-name{color:var(--ink);font-weight:500}
.badge{display:inline-flex;align-items:center;padding:5px 10px;border-radius:30px;font-size:11px;font-weight:500;white-space:nowrap}
.badge.pending{color:#a15a08;background:#fff3dc}.badge.approved{color:#14743a;background:#e8f8ee}.badge.rejected{color:#b42318;background:#fff0f0}
.empty-state{padding:40px 16px!important;text-align:center;color:var(--muted)!important}
.review-open,.manage-open{height:34px;padding:0 16px}.review-dialog.manage-dialog{width:min(560px,calc(100vw - 32px))}.manage-dialog .form-grid{margin-top:2px}.review-dialog{width:min(480px,calc(100vw - 32px));padding:0;border:0;border-radius:16px;color:#1f2937;background:#fff;box-shadow:0 24px 60px rgba(16,24,40,.28)}.review-dialog::backdrop{background:rgba(15,30,50,.5);backdrop-filter:blur(2px)}.review-dialog form{padding:22px 24px 20px}.rv-head{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;margin-bottom:16px}.rv-head h3{margin:0;font-size:17px;font-weight:600;color:#172b45}.rv-head p{margin:4px 0 0;font-size:12px;color:#8a93a3}.rv-close{width:32px;height:32px;border:0;border-radius:50%;background:#f1f4f8;color:#526174;font-size:20px;line-height:1;cursor:pointer}.rv-close:hover{background:#e3eaf2}.rv-info{padding:14px 16px;margin-bottom:16px;background:#f6f9fd;border:1px solid #e3eaf2;border-radius:12px}.rv-who strong{display:block;font-size:14px;font-weight:600;color:#172b45}.rv-who span{display:block;margin-top:2px;font-size:12px;color:#6b7788}.rv-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px;margin:12px 0;padding:12px 0;border-top:1px solid #e3eaf2;border-bottom:1px solid #e3eaf2}.rv-info small{display:block;margin-bottom:3px;font-size:11px;color:#8a93a3}.rv-info b{font-size:13px;font-weight:500;color:#26364a}.rv-reason p{margin:0;max-height:110px;overflow:auto;font-size:13px;line-height:1.6;color:#26364a;white-space:pre-wrap;overflow-wrap:anywhere}.rv-note{display:block;margin-bottom:7px;font-size:12px;font-weight:500;color:#34445a}.rv-note em{font-style:normal;color:#8a93a3;font-weight:400}.review-dialog textarea{min-height:84px;resize:vertical}.rv-actions{display:flex;justify-content:flex-end;gap:8px;margin-top:18px}.rv-actions .btn{height:40px;padding:0 20px}@media(max-width:480px){.rv-actions{flex-wrap:wrap}.rv-actions .btn{flex:1 1 100%}}
.mobile-menu-button{display:none;position:fixed;z-index:1100;top:14px;left:14px;width:42px;height:42px;border:0;border-radius:11px;color:#fff;background:#174b7b;box-shadow:0 4px 14px rgba(16,43,77,.2);font-size:20px}
@media(max-width:1250px){.filter-grid{grid-template-columns:repeat(3,minmax(0,1fr))}.filter-actions{grid-column:auto}}
@media(max-width:900px){.main{margin-left:0;padding:76px 18px 25px}.mobile-menu-button{display:block}}
@media(max-width:900px){.filter-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:600px){.panel{padding:18px 14px}.form-grid,.filter-grid{grid-template-columns:1fr}.form-group.full{grid-column:auto}.panel-heading{align-items:flex-start}.filter-actions{grid-column:auto}}
/* ปุ่มค้นหา / ล้างค่า — แพทเทินเดียวกันทุกหน้า (ขนาด 96 x 42 px เท่ากัน) */
.filter-btn{box-sizing:border-box;width:96px;min-width:96px;height:42px;min-height:42px;padding:0;margin:0;border:1px solid #2877b9;border-radius:10px;background:#2877b9;color:#fff;font-family:'Prompt',sans-serif;font-size:14px;font-weight:500;line-height:1;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;white-space:nowrap;cursor:pointer;box-shadow:none;transform:none;transition:background .15s}
.filter-btn:hover{background:#1f6aa8;box-shadow:none;transform:none}
.filter-btn.filter-btn-reset{background:#fff;border-color:#e1e4ea;color:#4b5563}
.filter-btn.filter-btn-reset:hover{background:#f7f8fa}
/* จัดข้อความทุกคอลัมน์ในตาราง (หัวตารางและข้อมูล) ให้อยู่กึ่งกลาง */
.leave-page th,.leave-page td{text-align:center}
/* ตัด margin-bottom ของ .form-group (style.css) ที่ทำให้ช่องกรองห่างตารางเกิน: ระยะรวมเหลือ 20px เท่าทุกหน้า */
.filter-grid .form-group{margin-bottom:0}
/* ปุ่มไอคอนแก้ไข */
.btn.icon-btn{width:38px;min-width:38px;height:38px;padding:0;border-radius:10px;color:#fff;background:linear-gradient(135deg,#ff9f1c,#f07a0a);border:0;box-shadow:0 3px 8px rgba(240,122,10,.38)}
.btn.icon-btn:hover{background:linear-gradient(135deg,#f58f0c,#d96a00);transform:translateY(-1px);box-shadow:0 5px 12px rgba(240,122,10,.5)}
.btn.icon-btn svg{display:block;width:19px;height:19px;stroke-width:2.2}
/* หน้าต่างแก้ไขคำขอลา: กระชับ สมดุล พอดีหน้าจอ */
.review-dialog.manage-dialog{width:min(560px,calc(100vw - 32px));max-height:calc(100vh - 24px)}
.manage-dialog form{padding:18px 22px 18px}
.manage-dialog .rv-head{margin-bottom:12px}
.manage-dialog .rv-head h3{font-size:16px}
.manage-dialog .rv-info{padding:9px 14px;margin-bottom:12px}
.manage-dialog .form-grid{grid-template-columns:repeat(3,minmax(0,1fr));gap:12px 12px;margin-top:0}
.manage-dialog .form-group,.manage-dialog .form-group.full{margin:0}
.manage-dialog .form-group label{margin-bottom:5px}
.manage-dialog .form-control{height:38px;padding:7px 10px}
.manage-dialog textarea.form-control{height:56px;min-height:56px;resize:none}
.manage-dialog .rv-actions{display:flex;justify-content:flex-end;gap:8px;margin-top:14px}
.manage-dialog .rv-actions .btn{flex:0 0 auto;width:auto;min-width:96px;height:38px;padding:0 20px}
.manage-dialog .rv-actions .btn-success{background:#16834a;box-shadow:0 3px 8px rgba(22,131,74,.28)}.manage-dialog .rv-actions .btn-success:hover{background:#126c3d}
.manage-dialog .rv-actions .btn-light{color:#4b5563;background:#e5e7eb;border:1px solid #e5e7eb}.manage-dialog .rv-actions .btn-light:hover{background:#d1d5db;border-color:#d1d5db}
@media(max-width:600px){.manage-dialog .form-grid{grid-template-columns:1fr}.manage-dialog .rv-actions .btn{flex:1 1 0}}
</style>
</head>
<body>
<div class="layout">
<?php include __DIR__ . '/sidebar.php'; ?>
<button class="mobile-menu-button" id="mobileMenuButton" type="button" aria-label="เปิดเมนู" aria-expanded="false">☰</button>
<main class="main">
<div class="leave-page">
<header class="dashboard-header">
    <div class="dashboard-heading">
        <h1>ประวัติการลา</h1>
        <p><?= $role === 'Admin' ? 'ตรวจสอบ แก้ไข และให้ความเห็นต่อคำขอลาของนักศึกษาฝึกงาน' : ($role === 'Staff' ? 'ดูและพิจารณาคำขอลาของนักศึกษาในแผนกของคุณ' : 'ระบบยื่นคำขอลาและตรวจสอบผลการพิจารณาของนักศึกษาฝึกงาน') ?></p>
    </div>
    <div class="dashboard-user">
        <div class="dashboard-user-icon">
            <?php if ($hasProfileImage): ?>
                <img src="<?= h($profileImage) ?>?v=<?= h($imageVersion) ?>" alt="รูปโปรไฟล์">
            <?php else: ?>
                <?= h(mb_substr($fullname, 0, 1, 'UTF-8')) ?>
            <?php endif; ?>
        </div>
        <div class="dashboard-user-info">
            <strong><?= h($fullname) ?></strong>
            <span><?= $role === 'Admin' ? 'ผู้ดูแลระบบ' : ($role === 'Staff' ? 'เจ้าหน้าที่' : 'นักศึกษาฝึกงาน') ?></span>
        </div>
    </div>
</header>

<?php if (is_array($flash)): $__tt = (($flash['type'] ?? '') === 'success' ? 'success' : 'error'); $__ms = $__tt === 'success' ? 5000 : 7000; ?>
<div class="app-toast-wrap" aria-live="polite">
    <div class="app-toast <?= $__tt ?>" role="<?= $__tt === 'success' ? 'status' : 'alert' ?>" data-ms="<?= $__ms ?>">
        <div class="app-toast-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><?php if ($__tt === 'success'): ?><path d="M5 12.5l4.5 4.5L19 7.5"/><?php else: ?><path d="M12 8v5"/><path d="M12 16.5v.01"/><circle cx="12" cy="12" r="9"/><?php endif; ?></svg></div>
        <div class="app-toast-text"><?= h(($flash['message'] ?? '')) ?></div>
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

<?php if ($role !== 'Student'): ?>
<section class="dashboard-stats" aria-label="สรุปข้อมูลการลา">
    <article class="stat-card"><div class="stat-icon blue"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M8 13h8M8 17h8"/></svg></div><div class="stat-info"><span>คำขอลาทั้งหมด</span><strong><?= number_format((int)($stats['total'] ?? 0)) ?> <small class="stat-unit">รายการ</small></strong></div></article>
    <article class="stat-card"><div class="stat-icon orange"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg></div><div class="stat-info"><span>รออนุมัติ</span><strong><?= number_format((int)($stats['pending'] ?? 0)) ?> <small class="stat-unit">รายการ</small></strong></div></article>
    <article class="stat-card"><div class="stat-icon green"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/></svg></div><div class="stat-info"><span>อนุมัติแล้ว</span><strong><?= number_format((int)($stats['approved'] ?? 0)) ?> <small class="stat-unit">รายการ</small></strong></div></article>
    <article class="stat-card"><div class="stat-icon red"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="m9 9 6 6M15 9l-6 6"/></svg></div><div class="stat-info"><span>ไม่อนุมัติ</span><strong><?= number_format((int)($stats['rejected'] ?? 0)) ?> <small class="stat-unit">รายการ</small></strong></div></article>
</section>
<?php endif; ?>

<?php if ($role === 'Student'): ?>
<section class="panel">
    <div class="panel-heading"><div><h2>ยื่นคำขอลา</h2><p>กรอกวันที่ ประเภท และเหตุผลในการลาเพื่อส่งให้ผู้ดูแลระบบพิจารณา</p></div></div>
    <div style="margin-bottom:16px;padding:13px 15px;background:#faf7ff;border:1px solid #eee5fa;border-radius:10px">
        <strong><?= h($student['fullname'] ?: $fullname) ?></strong>
        <span class="sub-text"><?= h($student['department_name'] ?: 'ยังไม่ระบุหน่วยงาน') ?></span>
    </div>
    <?php if (($student['status'] ?? '') === 'กำลังฝึกงาน'): ?>
    <form method="post" action="leave_records.php" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
        <input type="hidden" name="action" value="submit_leave">
        <div class="form-grid">
            <div class="form-group"><label for="leave_date">วันที่ลา <span style="color:#c23b4b">*</span></label><input class="form-control" type="date" id="leave_date" name="leave_date" required></div>
            <div class="form-group"><label for="leave_type">ประเภทการลา <span style="color:#c23b4b">*</span></label><select class="form-control" id="leave_type" name="leave_type" required><option value="">เลือกประเภทการลา</option><option value="ลาป่วย">ลาป่วย</option><option value="ลากิจ">ลากิจ</option><option value="อื่น ๆ">อื่น ๆ</option></select></div>
            <div class="form-group full"><label for="reason">เหตุผลการลา <span style="color:#c23b4b">*</span></label><textarea class="form-control" id="reason" name="reason" maxlength="2000" placeholder="กรุณาระบุเหตุผลในการลา..." required></textarea><span class="form-hint">คำขอจะมีสถานะ “รออนุมัติ” จนกว่าผู้ดูแลระบบจะพิจารณา</span></div>
            <div class="form-group full"><button class="btn btn-primary" type="submit">ส่งคำขอลา</button></div>
        </div>
    </form>
    <?php else: ?>
    <div class="alert error">สถานะนักศึกษาปัจจุบันไม่ใช่ “กำลังฝึกงาน” จึงไม่สามารถยื่นคำขอลาได้</div>
    <?php endif; ?>
</section>
<?php else: ?>
<section class="panel">
    <div class="panel-heading">
        <div><h2>ประวัติการลา</h2></div>
        <span class="count-pill"><b><?= number_format($totalRows) ?></b> รายการ</span>
    </div>
    <form method="get" action="leave_records.php" id="filterForm">
        <div class="filter-grid">
            <div class="form-group"><label for="q">ค้นหานักศึกษา</label><input class="form-control" type="search" id="q" name="q" value="<?= h($search) ?>" placeholder="พิมพ์ชื่อนักศึกษา"></div>
            <div class="form-group"><label for="type">ประเภทการลา</label><select class="form-control" id="type" name="type"><option value="">ทุกประเภท</option><?php foreach ($validTypes as $type): ?><option value="<?= h($type) ?>" <?= $filterType === $type ? 'selected' : '' ?>><?= h($type) ?></option><?php endforeach; ?></select></div>
            <div class="form-group"><label for="status">สถานะ</label><select class="form-control" id="status" name="status"><option value="">ทุกสถานะ</option><?php foreach ($validStatuses as $status): ?><option value="<?= h($status) ?>" <?= $filterStatus === $status ? 'selected' : '' ?>><?= h($status) ?></option><?php endforeach; ?></select></div>
            <div class="form-group"><label for="date_from">ตั้งแต่วันที่</label><input class="form-control" type="date" id="date_from" name="date_from" value="<?= h($dateFrom) ?>"></div>
            <div class="form-group"><label for="date_to">ถึงวันที่</label><input class="form-control" type="date" id="date_to" name="date_to" value="<?= h($dateTo) ?>"></div>
            <div class="form-group filter-actions"><label aria-hidden="true">&nbsp;</label><div class="filter-btns"><button class="filter-btn" type="submit">ค้นหา</button><a class="filter-btn filter-btn-reset" href="leave_records.php">ล้างค่า</a></div></div>
        </div>
    </form>
    <div class="table-wrap">
    <table>
        <thead><tr>
            <th>ลำดับ</th>
            <th>ชื่อ-สกุล</th><th>หน่วยงาน</th>
            <th>วันที่ลา</th><th>ประเภท</th><th>เหตุผล</th><th>สถานะ</th>
            <th>ผู้พิจารณา / วันที่พิจารณา</th><th>จัดการ</th>
        </tr></thead>
        <tbody>
        <?php if (!$leaveRows): ?>
            <tr><td class="empty-state" colspan="9">ยังไม่มีข้อมูลคำขอลา</td></tr>
        <?php else: ?>
            <?php foreach ($leaveRows as $index => $row): ?>
            <tr>
                <td><?= number_format($offset + $index + 1) ?></td>
                <td><span class="student-name"><?= h($row['student_name']) ?></span></td><td><?= h($row['department_name'] ?: '-') ?></td>
                <td><?= h(thaiDate($row['leave_date'])) ?></td>
                <td><?= h($row['leave_type']) ?></td>
                <td style="max-width:230px;white-space:normal;overflow-wrap:anywhere"><?= nl2br(h($row['reason'])) ?></td>
                <td><span class="badge <?= h(statusClass((string)$row['leave_status'])) ?>"><?= h($row['leave_status']) ?></span></td>
                <?php if ($role !== 'Student'): ?>
                <td><?= h($row['reviewer_name'] ?: '-') ?><span class="sub-text"><?= h($row['reviewed_at'] ?: 'ยังไม่พิจารณา') ?></span><?php if (!empty($row['review_note'])): ?><span class="sub-text">หมายเหตุ: <?= h($row['review_note']) ?></span><?php endif; ?></td>
                <td>
                    <?php if ($role === 'Admin'): ?>
                    <button type="button" class="btn btn-light manage-open icon-btn" title="แก้ไข / ความเห็น" aria-label="แก้ไข / ความเห็น"
                        data-id="<?= (int)$row['leave_id'] ?>"
                        data-name="<?= h($row['student_name']) ?>"
                        data-dept="<?= h($row['department_name'] ?: '-') ?>"
                        data-date="<?= h($row['leave_date']) ?>"
                        data-type="<?= h($row['leave_type']) ?>"
                        data-status="<?= h($row['leave_status']) ?>"
                        data-reason="<?= h($row['reason']) ?>"
                        data-note="<?= h($row['review_note'] ?? '') ?>"><svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg></button>
                    <?php elseif ($row['leave_status'] === 'รออนุมัติ'): ?>
                    <button type="button" class="btn btn-light review-open" data-id="<?= (int)$row['leave_id'] ?>" data-name="<?= h($row['student_name']) ?>" data-dept="<?= h($row['department_name'] ?: '-') ?>" data-date="<?= h(thaiDate($row['leave_date'])) ?>" data-type="<?= h($row['leave_type']) ?>" data-reason="<?= h($row['reason']) ?>">พิจารณา</button>
                    <?php else: ?><span class="sub-text">พิจารณาแล้ว</span><?php endif; ?>
                </td>
                <?php else: ?>
                <td style="max-width:250px;white-space:normal;overflow-wrap:anywhere">
                    <?= $row['review_note'] !== null && $row['review_note'] !== '' ? nl2br(h($row['review_note'])) : '<span class="sub-text">-</span>' ?>
                    <?php if (!empty($row['reviewed_at'])): ?><span class="sub-text">พิจารณาเมื่อ <?= h($row['reviewed_at']) ?></span><?php endif; ?>
                </td>
                <?php endif; ?>
            </tr>
            <?php endforeach; ?>
        <?php endif; ?>
        </tbody>
    </table>
    </div>
    <div class="pager">
        <span>แสดงรายการที่ <?= $totalRows ? number_format($offset + 1) : 0 ?>–<?= number_format(min($offset + $perPage, $totalRows)) ?> จาก <?= number_format($totalRows) ?></span>
        <div class="pager-nav">
            <?php if ($page > 1): ?><a href="<?= h($pageUrl($page - 1)) ?>">ก่อนหน้า</a><?php else: ?><span class="b">ก่อนหน้า</span><?php endif; ?>
            <span>หน้า <?= $page ?> / <?= $totalPages ?></span>
            <?php if ($page < $totalPages): ?><a href="<?= h($pageUrl($page + 1)) ?>">ถัดไป</a><?php else: ?><span class="b">ถัดไป</span><?php endif; ?>
        </div>
    </div>
</section>
<?php if ($role === 'Admin'): ?>
<dialog class="review-dialog manage-dialog" id="manageDialog" aria-labelledby="manageTitle">
    <form method="post" action="leave_records.php" id="manageForm">
        <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
        <input type="hidden" name="action" value="admin_update_leave">
        <input type="hidden" name="back_query" value="<?= h($queryString) ?>">
        <input type="hidden" name="leave_id" id="mgId" value="">
        <div class="rv-head">
            <div><h3 id="manageTitle">แก้ไขคำขอลา</h3><p>แก้ไขรายละเอียด เปลี่ยนสถานะ และใส่ความเห็นของผู้ดูแลระบบ</p></div>
            <button type="button" class="rv-close" id="mgClose" aria-label="ปิด">&times;</button>
        </div>
        <div class="rv-info">
            <div class="rv-who"><strong id="mgName"></strong><span id="mgDept"></span></div>
        </div>
        <div class="form-grid">
            <div class="form-group"><label for="mgDate">วันที่ลา</label><input class="form-control" type="date" id="mgDate" name="leave_date" required></div>
            <div class="form-group"><label for="mgType">ประเภทการลา</label><select class="form-control" id="mgType" name="leave_type" required><option value="ลาป่วย">ลาป่วย</option><option value="ลากิจ">ลากิจ</option><option value="อื่น ๆ">อื่น ๆ</option></select></div>
            <div class="form-group"><label for="mgStatus">สถานะ</label><select class="form-control" id="mgStatus" name="leave_status" required><option value="รออนุมัติ">รออนุมัติ</option><option value="อนุมัติ">อนุมัติ</option><option value="ไม่อนุมัติ">ไม่อนุมัติ</option></select></div>
            <div class="form-group full"><label for="mgReason">เหตุผลการลา</label><textarea class="form-control" id="mgReason" name="reason" maxlength="2000" required></textarea></div>
            <div class="form-group full"><label for="mgNote">ความเห็นของผู้ดูแลระบบ <span class="form-hint" style="display:inline">(นักศึกษาจะเห็นความเห็นนี้)</span></label><textarea class="form-control" id="mgNote" name="review_note" maxlength="2000" placeholder="ระบุความเห็น / หมายเหตุ..."></textarea></div>
        </div>
        <div class="rv-actions">
            <button type="button" class="btn btn-light" id="mgCancel">ยกเลิก</button>
            <button type="submit" class="btn btn-success">บันทึกการแก้ไข</button>
        </div>
    </form>
</dialog>
<?php endif; ?>
<?php if ($role === 'Staff'): ?>
<dialog class="review-dialog" id="reviewDialog" aria-labelledby="reviewTitle">
    <form method="post" action="leave_records.php<?= $queryString !== '' ? '?' . h($queryString) : '' ?>" id="reviewForm">
        <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
        <input type="hidden" name="action" value="review_leave">
        <input type="hidden" name="leave_id" id="rvId" value="">
        <div class="rv-head">
            <div><h3 id="reviewTitle">พิจารณาคำขอลา</h3><p>ตรวจสอบรายละเอียดก่อนอนุมัติหรือไม่อนุมัติ</p></div>
            <button type="button" class="rv-close" id="rvClose" aria-label="ปิด">&times;</button>
        </div>
        <div class="rv-info">
            <div class="rv-who"><strong id="rvName"></strong><span id="rvDept"></span></div>
            <div class="rv-grid">
                <div><small>วันที่ลา</small><b id="rvDate"></b></div>
                <div><small>ประเภทการลา</small><b id="rvType"></b></div>
            </div>
            <div class="rv-reason"><small>เหตุผลการลา</small><p id="rvReason"></p></div>
        </div>
        <label class="rv-note" for="rvNote">หมายเหตุจากผู้พิจารณา <em>(ไม่บังคับ)</em></label>
        <textarea class="form-control" id="rvNote" name="review_note" maxlength="2000" placeholder="ระบุหมายเหตุการพิจารณา..."></textarea>
        <div class="rv-actions">
            <button type="button" class="btn btn-light" id="rvCancel">ยกเลิก</button>
            <button type="submit" class="btn btn-danger" name="decision" value="ไม่อนุมัติ">ไม่อนุมัติ</button>
            <button type="submit" class="btn btn-success" name="decision" value="อนุมัติ">อนุมัติ</button>
        </div>
    </form>
</dialog>
<?php endif; ?>
<?php endif; ?>
</div>
</main>
</div>
<script>
(function(){
    'use strict';
    const button=document.getElementById('mobileMenuButton');
    const sidebar=document.querySelector('.sidebar');
    let overlay=document.querySelector('.sidebar-overlay');
    if(button&&sidebar){
        if(!overlay){overlay=document.createElement('div');overlay.className='sidebar-overlay';document.body.appendChild(overlay);}
        function openMenu(){sidebar.classList.add('open');overlay.classList.add('show');button.setAttribute('aria-expanded','true');}
        function closeMenu(){sidebar.classList.remove('open');overlay.classList.remove('show');button.setAttribute('aria-expanded','false');}
        button.addEventListener('click',function(){sidebar.classList.contains('open')?closeMenu():openMenu();});
        overlay.addEventListener('click',closeMenu);
    }
})();
</script>
<script>
(function(){
const md=document.getElementById('manageDialog');
if(!md||typeof md.showModal!=='function')return;
const g=id=>document.getElementById(id);
document.querySelectorAll('.manage-open').forEach(b=>b.addEventListener('click',()=>{
g('mgId').value=b.dataset.id;g('mgName').textContent=b.dataset.name;g('mgDept').textContent=b.dataset.dept;
g('mgDate').value=b.dataset.date;g('mgType').value=b.dataset.type;g('mgStatus').value=b.dataset.status;
g('mgReason').value=b.dataset.reason;g('mgNote').value=b.dataset.note;md.showModal();
}));
const closeM=()=>md.close();
g('mgClose').addEventListener('click',closeM);g('mgCancel').addEventListener('click',closeM);
md.addEventListener('click',e=>{if(e.target===md)closeM();});
g('manageForm').addEventListener('submit',e=>{
if(!confirm('บันทึกการแก้ไขคำขอลาของ '+g('mgName').textContent+' ใช่หรือไม่?'))e.preventDefault();
});
})();
</script>
<script>
(function(){
const dlg=document.getElementById('reviewDialog');
if(!dlg||typeof dlg.showModal!=='function')return;
const f=id=>document.getElementById(id);
document.querySelectorAll('.review-open').forEach(b=>b.addEventListener('click',()=>{
f('rvId').value=b.dataset.id;f('rvName').textContent=b.dataset.name;f('rvDept').textContent=b.dataset.dept;
f('rvDate').textContent=b.dataset.date;f('rvType').textContent=b.dataset.type;f('rvReason').textContent=b.dataset.reason;
f('rvNote').value='';dlg.showModal();
}));
const close=()=>dlg.close();
f('rvClose').addEventListener('click',close);f('rvCancel').addEventListener('click',close);
dlg.addEventListener('click',e=>{if(e.target===dlg)close();});
f('reviewForm').addEventListener('submit',e=>{
const d=e.submitter?e.submitter.value:'';
if(!confirm('ยืนยัน'+d+'คำขอลาของ '+f('rvName').textContent+' ใช่หรือไม่?'))e.preventDefault();
});
})();
</script>
<script>
(function(){
const form=document.getElementById('filterForm');
if(!form)return;
const q=document.getElementById('q'),from=document.getElementById('date_from'),to=document.getElementById('date_to');
const msg='กรุณาเลือกวันที่ให้ครบทั้งวันเริ่มและวันสิ้นสุด';
const go=()=>{
try{sessionStorage.setItem('leaveFocusQ',document.activeElement===q?'1':'');}catch(e){}
form.submit();
};
let timer;
q.addEventListener('input',e=>{if(e.isComposing)return;clearTimeout(timer);timer=setTimeout(go,450);});
form.querySelectorAll('select').forEach(el=>el.addEventListener('change',go));
const sync=()=>{to.min=from.value||'';from.max=to.value||'';from.setCustomValidity('');to.setCustomValidity('');};
const dateChange=()=>{sync();const a=from.value,b=to.value;if((a&&b)||(!a&&!b))go();};
from.addEventListener('change',dateChange);
to.addEventListener('change',dateChange);
sync();
/* กด Enter / ปุ่มค้นหา ขณะใส่วันที่ไม่ครบ ให้แจ้งเตือนแทน */
form.addEventListener('submit',e=>{
const a=from.value,b=to.value;
if(!!a!==!!b){e.preventDefault();(a?to:from).setCustomValidity(msg);(a?to:from).reportValidity();}
});
/* คืนตำแหน่งเคอร์เซอร์ในช่องค้นหาหลังโหลดใหม่ */
try{
if(sessionStorage.getItem('leaveFocusQ')==='1'){
sessionStorage.removeItem('leaveFocusQ');
q.focus();const n=q.value.length;q.setSelectionRange(n,n);
}
}catch(e){}
})();
</script>
</body>
</html>