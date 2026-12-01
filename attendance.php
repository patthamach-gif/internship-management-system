<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/db.php';

if (empty($_SESSION['user_id']) || !in_array($_SESSION['role'] ?? '', ['Admin', 'Staff', 'Student'], true)) {
    header('Location: index.php');
    exit;
}

date_default_timezone_set('Asia/Bangkok');

$role = (string) $_SESSION['role'];
$userId = (int) $_SESSION['user_id'];

// เจ้าหน้าที่ (Staff): ดูได้เหมือนแอดมิน (อ่านอย่างเดียว) แต่เฉพาะนักศึกษาในแผนกตนเอง
$isStaff = ($role === 'Staff');
$staffDeptId = 0;
if ($isStaff) {
    $role = 'Admin';
    $deptSt = $pdo->prepare('SELECT department_id FROM users WHERE user_id = :uid LIMIT 1');
    $deptSt->execute(['uid' => $userId]);
    $staffDeptId = (int) $deptSt->fetchColumn();
}
$today = date('Y-m-d');

if (empty($_SESSION['attendance_csrf'])) {
    $_SESSION['attendance_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['attendance_csrf'];

// ข้อมูลผู้ใช้มุมขวาบน (เหมือนหน้าแดชบอร์ด)
$headerName = $_SESSION['fullname'] ?? $_SESSION['username'] ?? 'ผู้ใช้งาน';
$headerImage = null;
try {
    $hStmt = $pdo->prepare("
        SELECT u.fullname, s.profile_image
        FROM users u
        LEFT JOIN students s ON s.user_id = u.user_id
        WHERE u.user_id = :user_id
        LIMIT 1
    ");
    $hStmt->execute(['user_id' => $userId]);
    $hRow = $hStmt->fetch(PDO::FETCH_ASSOC);
    if ($hRow) {
        $headerName = $hRow['fullname'] ?: $headerName;
        $headerImage = $hRow['profile_image'] ?? null;
    }
} catch (Throwable $e) {
}
$headerImagePath = !empty($headerImage) ? __DIR__ . '/' . ltrim((string)$headerImage, '/\\') : '';
$hasHeaderImage = !empty($headerImage) && is_file($headerImagePath);
$headerImageVersion = $hasHeaderImage ? filemtime($headerImagePath) : 0;

function att_h($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function att_flash(string $type, string $message): void
{
    $_SESSION['attendance_flash'] = ['type' => $type, 'message' => $message];
}

function att_distance_m(float $lat1, float $lon1, float $lat2, float $lon2): float
{
    $earthRadius = 6371000;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) ** 2
        + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
    return $earthRadius * 2 * atan2(sqrt($a), sqrt(1 - $a));
}

/*
 * อ่านพิกัดและรัศมีจาก system_settings
 * หากยังไม่มีข้อมูลตั้งค่า จะไม่อนุญาตให้บันทึกเวลา
 */
$locationSettings = $pdo->query(
    "SELECT latitude, longitude, allowed_radius, work_start_time, work_end_time
     FROM system_settings
     ORDER BY setting_id ASC
     LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);

$locationReady = $locationSettings
    && is_numeric($locationSettings['latitude'] ?? null)
    && is_numeric($locationSettings['longitude'] ?? null)
    && (int)($locationSettings['allowed_radius'] ?? 0) > 0;

$locationMessage = $locationReady
    ? 'ระบบจะตรวจสอบตำแหน่งก่อนบันทึกเวลา โดยต้องอยู่ภายในรัศมีที่กำหนด'
    : 'ยังไม่มีการตั้งค่าพิกัดสถานที่ฝึกงาน กรุณาให้ผู้ดูแลระบบตั้งค่าพิกัดและรัศมีก่อนใช้งาน';

// เวลาเริ่มงาน/เลิกงาน จาก system_settings (ค่าเริ่มต้น 08:30 / 16:30)
$workStart = substr((string)($locationSettings['work_start_time'] ?? '08:30:00'), 0, 5);
$workEnd = substr((string)($locationSettings['work_end_time'] ?? '16:30:00'), 0, 5);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $role === 'Student') {
    $postedToken = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrfToken, $postedToken)) {
        att_flash('error', 'คำขอไม่ถูกต้อง กรุณาโหลดหน้าใหม่แล้วลองอีกครั้ง');
        header('Location: attendance.php');
        exit;
    }

    $action = (string)($_POST['action'] ?? '');
    $latitude = filter_var($_POST['latitude'] ?? null, FILTER_VALIDATE_FLOAT);
    $longitude = filter_var($_POST['longitude'] ?? null, FILTER_VALIDATE_FLOAT);
    $accuracy = filter_var($_POST['accuracy'] ?? null, FILTER_VALIDATE_FLOAT);

    if (!in_array($action, ['check_in', 'check_out'], true)) {
        att_flash('error', 'ไม่พบรายการบันทึกเวลาที่ต้องการ');
    } elseif (!$locationReady) {
        att_flash('error', $locationMessage);
    } elseif ($latitude === false || $longitude === false
        || $latitude < -90 || $latitude > 90
        || $longitude < -180 || $longitude > 180) {
        att_flash('error', 'ไม่สามารถอ่านตำแหน่งของอุปกรณ์ได้ กรุณาอนุญาตการเข้าถึงตำแหน่งแล้วลองใหม่');
    } else {
        $distance = att_distance_m(
            (float)$latitude,
            (float)$longitude,
            (float)$locationSettings['latitude'],
            (float)$locationSettings['longitude']
        );
        $allowedRadius = (int)$locationSettings['allowed_radius'];

        if ($distance > $allowedRadius) {
            att_flash('error', 'ไม่สามารถบันทึกเวลาได้ เนื่องจากคุณอยู่นอกรัศมีสถานที่ฝึกงาน (ระยะห่างประมาณ ' . number_format($distance, 0) . ' เมตร)');
        } else {
            try {
                $studentStmt = $pdo->prepare(
                    "SELECT student_id, status
                     FROM students
                     WHERE user_id = :user_id
                     LIMIT 1"
                );
                $studentStmt->execute(['user_id' => $userId]);
                $student = $studentStmt->fetch(PDO::FETCH_ASSOC);

                if (!$student) {
                    throw new RuntimeException('ไม่พบข้อมูลนักศึกษาที่เชื่อมโยงกับบัญชีนี้');
                }
                if (($student['status'] ?? '') !== 'กำลังฝึกงาน') {
                    throw new RuntimeException('บัญชีนี้ไม่ได้อยู่ในสถานะกำลังฝึกงาน จึงไม่สามารถบันทึกเวลาได้');
                }

                $studentId = (int)$student['student_id'];
                $now = date('Y-m-d H:i:s');
                $date = date('Y-m-d');

                if ($action === 'check_in') {
                    $insert = $pdo->prepare(
                        "INSERT INTO attendance
                            (student_id, attendance_date, check_in_time,
                             check_in_latitude, check_in_longitude, check_in_accuracy)
                         VALUES
                            (:student_id, :attendance_date, :check_in_time,
                             :latitude, :longitude, :accuracy)"
                    );
                    $insert->execute([
                        'student_id' => $studentId,
                        'attendance_date' => $date,
                        'check_in_time' => $now,
                        'latitude' => $latitude,
                        'longitude' => $longitude,
                        'accuracy' => $accuracy === false ? null : $accuracy
                    ]);
                    att_flash('success', 'บันทึกเวลาเข้างานเรียบร้อยแล้ว');
                } else {
                    $update = $pdo->prepare(
                        "UPDATE attendance
                         SET check_out_time = :check_out_time,
                             check_out_latitude = :latitude,
                             check_out_longitude = :longitude,
                             check_out_accuracy = :accuracy
                         WHERE student_id = :student_id
                           AND attendance_date = :attendance_date
                           AND check_in_time IS NOT NULL
                           AND check_out_time IS NULL"
                    );
                    $update->execute([
                        'check_out_time' => $now,
                        'latitude' => $latitude,
                        'longitude' => $longitude,
                        'accuracy' => $accuracy === false ? null : $accuracy,
                        'student_id' => $studentId,
                        'attendance_date' => $date
                    ]);

                    if ($update->rowCount() !== 1) {
                        throw new RuntimeException('ยังไม่มีรายการเข้างานของวันนี้ หรือบันทึกเวลาออกไปแล้ว');
                    }
                    att_flash('success', 'บันทึกเวลาออกงานเรียบร้อยแล้ว');
                }
            } catch (PDOException $e) {
                if ($action === 'check_in' && (string)$e->getCode() === '23000') {
                    att_flash('error', 'วันนี้คุณบันทึกเวลาเข้าแล้ว ไม่สามารถบันทึกซ้ำได้');
                } else {
                    error_log('Attendance error: ' . $e->getMessage());
                    att_flash('error', 'เกิดข้อผิดพลาดในการบันทึกข้อมูล กรุณาลองใหม่อีกครั้ง');
                }
            } catch (RuntimeException $e) {
                att_flash('error', $e->getMessage());
            }
        }
    }

    header('Location: attendance.php');
    exit;
}

$flash = $_SESSION['attendance_flash'] ?? null;
unset($_SESSION['attendance_flash']);

$todayAttendance = null;
$studentProfile = null;
$adminRows = [];
$summary = ['total' => 0, 'completed' => 0, 'total_seconds' => 0];

if ($role === 'Student') {
    $profileStmt = $pdo->prepare(
        "SELECT s.student_id, s.fullname, s.status,
                d.department_name
         FROM students s
         LEFT JOIN departments d ON d.department_id = s.department_id
         WHERE s.user_id = :user_id
         LIMIT 1"
    );
    $profileStmt->execute(['user_id' => $userId]);
    $studentProfile = $profileStmt->fetch(PDO::FETCH_ASSOC);

    if ($studentProfile) {
        $todayStmt = $pdo->prepare(
            "SELECT *
             FROM attendance
             WHERE student_id = :student_id AND attendance_date = :today
             LIMIT 1"
        );
        $todayStmt->execute([
            'student_id' => (int)$studentProfile['student_id'],
            'today' => $today
        ]);
        $todayAttendance = $todayStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
} else {
    $keyword = trim((string)($_GET['q'] ?? ''));
    $dateFrom = trim((string)($_GET['from'] ?? ''));
    $dateTo = trim((string)($_GET['to'] ?? ''));
    $statusFilter = (string)($_GET['status'] ?? '');

    // ค่าเริ่มต้น = ภาพรวมทุกวัน (ไม่กรองวันที่) จะกรองเฉพาะเมื่อผู้ใช้เลือกวันที่เอง
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) $dateFrom = '';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) $dateTo = '';
    if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
        [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
    }
    if (!in_array($statusFilter, ['ontime', 'late', 'leave', 'none'], true)) {
        $statusFilter = '';
    }

    $where = [];
    $params = [];
    if ($isStaff) {
        $where[] = "s.department_id = :staff_dept";
        $params['staff_dept'] = $staffDeptId;
    }
    if ($dateFrom !== '') {
        $where[] = "a.attendance_date >= :date_from";
        $params['date_from'] = $dateFrom;
    }
    if ($dateTo !== '') {
        $where[] = "a.attendance_date <= :date_to";
        $params['date_to'] = $dateTo;
    }
    if ($keyword !== '') {
        $where[] = "(s.fullname LIKE :kw2 OR u.fullname LIKE :kw3)";
        $params['kw2'] = $params['kw3'] = '%' . $keyword . '%';
    }
    $statusConditions = [
        'ontime'  => "(a.check_in_time IS NOT NULL AND TIME_FORMAT(a.check_in_time, '%H:%i') <= :ws)",
        'late'    => "(a.check_in_time IS NOT NULL AND TIME_FORMAT(a.check_in_time, '%H:%i') > :ws)",
        'leave'   => "(a.check_in_time IS NULL AND a.leave_type IS NOT NULL)",
        'none'    => "(a.check_in_time IS NULL AND a.leave_type IS NULL)"
    ];
    if ($statusFilter !== '') {
        $where[] = $statusConditions[$statusFilter];
        if (in_array($statusFilter, ['ontime', 'late'], true)) {
            $params['ws'] = $workStart;
        }
    }

    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    // รวมวันที่ลงเวลา กับวันที่ลา (เฉพาะวันที่ไม่มีรายการลงเวลา) เป็นชุดข้อมูลเดียว
    $fromSql = "FROM (
                    SELECT a0.attendance_id, a0.student_id, a0.attendance_date,
                           a0.check_in_time, a0.check_out_time,
                           a0.check_in_latitude, a0.check_in_longitude,
                           a0.check_out_latitude, a0.check_out_longitude,
                           a0.check_out_note, a0.edit_note, a0.edited_at,
                           (SELECT l0.leave_type FROM leave_records l0
                             WHERE l0.student_id = a0.student_id AND l0.leave_date = a0.attendance_date
                             ORDER BY l0.leave_id LIMIT 1) AS leave_type,
                           (SELECT l0.reason FROM leave_records l0
                             WHERE l0.student_id = a0.student_id AND l0.leave_date = a0.attendance_date
                             ORDER BY l0.leave_id LIMIT 1) AS leave_reason
                    FROM attendance a0
                    UNION ALL
                    SELECT NULL, l.student_id, l.leave_date,
                           NULL, NULL, NULL, NULL, NULL, NULL,
                           NULL, NULL, NULL,
                           l.leave_type, l.reason
                    FROM leave_records l
                    WHERE NOT EXISTS (SELECT 1 FROM attendance a1
                                       WHERE a1.student_id = l.student_id AND a1.attendance_date = l.leave_date)
                      AND l.leave_id = (SELECT MIN(l2.leave_id) FROM leave_records l2
                                         WHERE l2.student_id = l.student_id AND l2.leave_date = l.leave_date)
                ) a
                INNER JOIN students s ON s.student_id = a.student_id
                INNER JOIN users u ON u.user_id = s.user_id
                LEFT JOIN departments d ON d.department_id = s.department_id";

    $filterQuery = array_filter([
        'q' => $keyword,
        'from' => $dateFrom,
        'to' => $dateTo,
        'status' => $statusFilter
    ], static fn($v) => $v !== '');

    // สรุปตามตัวกรองที่เลือก
    $summaryStmt = $pdo->prepare(
        "SELECT COUNT(*) AS total,
                SUM(CASE WHEN a.check_in_time IS NOT NULL AND a.check_out_time IS NOT NULL THEN 1 ELSE 0 END) AS completed,
                COALESCE(SUM(CASE WHEN a.check_in_time IS NOT NULL AND a.check_out_time IS NOT NULL
                                   AND a.check_out_time > a.check_in_time
                                  THEN TIMESTAMPDIFF(SECOND, a.check_in_time, a.check_out_time)
                                  ELSE 0 END), 0) AS total_seconds
         " . $fromSql . "
         " . $whereSql
    );
    $summaryStmt->execute($params);
    $summary = $summaryStmt->fetch(PDO::FETCH_ASSOC) ?: $summary;

    // ภาพรวมทั้งระบบ + ของวันนี้ (ไม่ขึ้นกับตัวกรอง)
    $deptStudents = $isStaff ? " AND department_id = " . (int)$staffDeptId : '';
    $deptScope = $isStaff
        ? " WHERE student_id IN (SELECT student_id FROM students WHERE department_id = " . (int)$staffDeptId . ")"
        : '';
    $activeStudents = (int)$pdo->query("SELECT COUNT(*) FROM students WHERE status = 'กำลังฝึกงาน'" . $deptStudents)->fetchColumn();

    $overallStmt = $pdo->prepare(
        "SELECT SUM(CASE WHEN check_in_time IS NOT NULL THEN 1 ELSE 0 END) AS in_all,
                SUM(CASE WHEN check_in_time IS NOT NULL AND attendance_date = :t1 THEN 1 ELSE 0 END) AS in_today,
                SUM(CASE WHEN check_in_time IS NOT NULL AND TIME_FORMAT(check_in_time, '%H:%i') > :ws1 THEN 1 ELSE 0 END) AS late_all,
                SUM(CASE WHEN check_in_time IS NOT NULL AND TIME_FORMAT(check_in_time, '%H:%i') > :ws2 AND attendance_date = :t2 THEN 1 ELSE 0 END) AS late_today,
                COALESCE(SUM(CASE WHEN check_in_time IS NOT NULL AND check_out_time IS NOT NULL AND check_out_time > check_in_time
                                  THEN TIMESTAMPDIFF(SECOND, check_in_time, check_out_time) ELSE 0 END), 0) AS seconds_all
         FROM attendance" . $deptScope
    );
    $overallStmt->execute(['t1' => $today, 't2' => $today, 'ws1' => $workStart, 'ws2' => $workStart]);
    $overall = $overallStmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $leaveStmt = $pdo->prepare(
        "SELECT COUNT(*) AS leave_all,
                COUNT(DISTINCT CASE WHEN leave_date = :today THEN student_id END) AS leave_today
         FROM leave_records" . $deptScope
    );
    $leaveStmt->execute(['today' => $today]);
    $leaveStats = $leaveStmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $inAll = (int)($overall['in_all'] ?? 0);
    $inToday = (int)($overall['in_today'] ?? 0);
    $lateAll = (int)($overall['late_all'] ?? 0);
    $lateToday = (int)($overall['late_today'] ?? 0);
    $secondsAll = (int)($overall['seconds_all'] ?? 0);
    $leaveAll = (int)($leaveStats['leave_all'] ?? 0);
    $leaveToday = (int)($leaveStats['leave_today'] ?? 0);
    $hasFilter = $filterQuery !== [];

    // แบ่งหน้า
    $perPage = 50;
    $totalRows = (int)$summary['total'];
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $page = min(max(1, (int)($_GET['page'] ?? 1)), $totalPages);
    $offset = ($page - 1) * $perPage;

    $listStmt = $pdo->prepare(
        "SELECT a.attendance_id, a.attendance_date, a.check_in_time,
                a.check_out_time, a.check_in_latitude, a.check_in_longitude,
                a.check_out_latitude, a.check_out_longitude,
                a.check_out_note, a.edit_note, a.edited_at,
                a.leave_type, a.leave_reason,
                COALESCE(NULLIF(s.fullname, ''), u.fullname) AS student_name,
                d.department_name
         " . $fromSql . "
         " . $whereSql . "
         ORDER BY a.attendance_date DESC, a.check_in_time DESC, a.attendance_id DESC
         LIMIT " . (int)$perPage . " OFFSET " . (int)$offset
    );
    $listStmt->execute($params);
    $adminRows = $listStmt->fetchAll(PDO::FETCH_ASSOC);
}

function att_time(?string $datetime): string
{
    return $datetime ? date('H:i:s', strtotime($datetime)) : '—';
}

function att_duration(int $seconds): string
{
    $minutes = intdiv(max(0, $seconds), 60);
    return intdiv($minutes, 60) . ' ชม. ' . ($minutes % 60) . ' นาที';
}

function att_date(?string $date): string
{
    if (!$date) return '—';
    $timestamp = strtotime($date);
    return $timestamp ? date('d/m/Y', $timestamp) : '—';
}

function att_row_status(array $row, string $workStart = '08:30'): array
{
    if (empty($row['check_in_time'])) {
        if (!empty($row['leave_type'])) return ['ลา · ' . $row['leave_type'], 'leave'];
        return ['ไม่มีเวลาเข้า', 'none'];
    }
    return date('H:i', strtotime((string)$row['check_in_time'])) > $workStart
        ? ['สาย', 'late']
        : ['ตรงเวลา', 'done'];
}

function att_row_seconds(array $row): ?int
{
    if (empty($row['check_in_time']) || empty($row['check_out_time'])) return null;
    $diff = strtotime((string)$row['check_out_time']) - strtotime((string)$row['check_in_time']);
    return $diff > 0 ? $diff : null;
}

?>
<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>บันทึกเวลาเข้า-ออก</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="style.css?v=23">
<style>
/* ===== Design tokens: โทนเดียว สีเน้นเพียงสีเดียว ===== */
body{background:#f7f8fa}
.attendance-page{
  --ink:#1f2937;--ink-2:#4b5563;--ink-3:#8a93a3;
  --line:#eceef2;--line-2:#f2f4f7;--bg:#f7f8fa;--surface:#fff;
  --accent:#3b5bdb;--accent-hover:#3351c4;--accent-soft:#eef2ff;
  --ok:#2f9e6b;--warn:#d9922b;--info:#4a90d9;--bad:#d1453b;--idle:#b7bdc8;
  width:100%;min-width:0}
/* ตัวอักษรของเนื้อหา — ตั้งที่การ์ด ไม่ตั้งที่ wrapper เพื่อไม่ให้กระทบ header */
.att-card,.att-student-hero,.att-alert{font-family:'Prompt',sans-serif;color:var(--ink);font-size:14px;line-height:1.6;font-variant-numeric:tabular-nums}


/* ===== Card ===== */
.att-card{background:var(--surface);border:1px solid var(--line);border-radius:14px;box-shadow:0 1px 2px rgba(16,24,40,.04)}

/* ===== Summary cards (เรียบ ไม่ใส่สีที่ตัวเลข) ===== */
.att-summary-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:16px;margin-bottom:20px}
.att-summary-grid.four{grid-template-columns:repeat(4,minmax(0,1fr))}
.att-stat{padding:18px 20px}
.att-stat-label{font-size:13px;font-weight:400;color:var(--ink-3)}
.att-stat-value{font-size:26px;font-weight:600;line-height:1.3;margin-top:6px;color:var(--ink)}
.att-stat-value.green{color:#168b58}
.att-stat-value.amber{color:#a36b12}
.att-stat-value.blue{color:#2859a6}
.att-stat-value.sm{font-size:20px;margin-top:10px}
.att-unit{font-size:13px;font-weight:400;color:var(--ink-3);margin-left:2px}

/* ===== Section ===== */
.att-section{padding:24px 26px;margin-top:0}
.att-section-head{display:flex;justify-content:space-between;align-items:baseline;gap:12px;flex-wrap:wrap;margin-bottom:20px}
.att-section-title{font-size:16px;font-weight:600;margin:0;color:var(--ink)}
.att-detail{font-size:13px;color:var(--ink-3);font-weight:400}
.att-found{display:inline-block;padding:5px 12px;border-radius:20px;color:var(--accent);background:var(--accent-soft);font-size:14px;font-weight:500;white-space:nowrap;margin-right:2px}
.att-found b{font-weight:700;font-size:15px}

/* ===== Filter ===== */
.att-filter{display:grid;grid-template-columns:2fr 1fr 1fr auto auto;gap:12px;align-items:end;margin-bottom:22px}
.att-filter.admin{grid-template-columns:2fr 1fr 1fr 1fr auto auto}
.att-field label{display:block;font-size:12.5px;font-weight:500;color:var(--ink-3);margin:0 0 6px}
.att-field input,.att-field select{width:100%;height:42px;border:1px solid #e1e4ea;border-radius:10px;padding:0 12px;font-family:inherit;font-size:14px;background:#fff;color:var(--ink);transition:border-color .15s,box-shadow .15s}
.att-field input::placeholder{color:#a8afbb}
.att-field input:focus,.att-field select:focus{outline:0;border-color:var(--accent);box-shadow:0 0 0 3px rgba(59,91,219,.12)}
.att-filter-btn{height:40px;padding:0 20px;border:1px solid var(--accent);border-radius:10px;font-family:inherit;font-size:14px;font-weight:500;cursor:pointer;background:var(--accent);color:#fff;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;white-space:nowrap;transition:background .15s}
.att-filter-btn:hover{background:var(--accent-hover)}
.att-filter-reset{background:#fff;border-color:#e1e4ea;color:var(--ink-2)}
.att-filter-reset:hover{background:var(--bg)}

/* ===== Table (ไม่มีพื้นหัวตาราง เส้นคั่นบาง ๆ) ===== */
.att-table-wrap{overflow-x:auto}
.att-table{width:100%;border-collapse:collapse;min-width:760px;font-size:14px}
.att-table th{background:#f1f4fb;color:var(--ink);font-size:14px;font-weight:600;text-align:left;padding:13px 16px;white-space:nowrap;border-bottom:2px solid #dbe2f3}
.att-table th:first-child{border-top-left-radius:10px}
.att-table th:last-child{border-top-right-radius:10px}
.att-table td{padding:16px;border-bottom:1px solid var(--line-2);color:var(--ink);vertical-align:middle}
.att-table tbody tr{transition:background .12s}
.att-table tbody tr:hover{background:#fafbfc}
.att-table tr:last-child td{border-bottom:0}
.att-name{font-weight:500;color:var(--ink)}
.att-sub{font-size:12.5px;color:var(--ink-3);margin-top:2px;font-weight:400}
.att-muted{color:var(--ink-3)}
.att-warn{color:var(--warn)}
.att-empty{text-align:center!important;color:var(--ink-3)!important;padding:40px!important}

/* ===== Status: จุดสี + ข้อความ แทนก้อนสีทึบ ===== */
.att-badge{display:inline-flex;align-items:center;gap:8px;padding:0;background:none;border-radius:0;font-size:13.5px;font-weight:400;color:var(--ink);white-space:nowrap}
.att-badge::before{content:"";width:7px;height:7px;border-radius:50%;background:var(--idle);flex:0 0 7px}
.att-badge.done::before{background:var(--ok)}
.att-badge.late::before,.att-badge.pending::before{background:var(--warn)}
.att-badge.leave::before{background:var(--info)}
.att-badge.none::before{background:var(--idle)}

/* ===== GPS (เรียบ ๆ สองบรรทัด) ===== */
.att-geo{font-size:13px;color:var(--ink-2)}
.att-geo .in,.att-geo .out{color:var(--ink-2);font-weight:400}
.att-geo .out{color:var(--bad)}
.att-maps{font-size:12.5px;color:var(--ink-3);margin-top:2px}
.att-maps a{color:var(--accent);text-decoration:none}
.att-maps a:hover{text-decoration:underline}

/* ===== Pager ===== */
.att-pager{display:flex;justify-content:space-between;align-items:center;gap:10px;margin-top:18px;padding-top:16px;border-top:1px solid var(--line-2);font-size:13px;color:var(--ink-3);flex-wrap:wrap}
.att-pager-nav{display:flex;align-items:center;gap:10px}
.att-pager a,.att-pager span.btn{display:inline-flex;align-items:center;height:32px;padding:0 14px;border-radius:8px;border:1px solid #e1e4ea;color:var(--ink-2);text-decoration:none;background:#fff;font-size:13px}
.att-pager a:hover{background:var(--bg)}
.att-pager span.btn{opacity:.45}

/* ===== Alert ===== */
.att-alert{padding:12px 16px;border-radius:10px;margin-bottom:18px;font-size:13.5px;border:1px solid transparent}
.att-alert.success{background:#f0faf5;color:#1f7a50;border-color:#d5efe2}
.att-alert.error{background:#fef4f3;color:#b23a31;border-color:#f6d9d6}

/* ===== Student view ===== */
.att-student-hero{padding:20px 24px;background:var(--accent-soft);color:var(--ink);border-radius:14px;display:flex;align-items:center;justify-content:space-between;gap:16px;margin-bottom:20px}
.att-student-name{font-size:18px;font-weight:600;margin:0 0 2px}
.att-student-meta{font-size:13px;color:var(--ink-2)}
.att-live{display:inline-flex;align-items:center;gap:8px;background:#fff;padding:7px 14px;border-radius:30px;font-size:12.5px;color:var(--ink-2)}
.att-live-dot{width:8px;height:8px;border-radius:50%;background:var(--ok);box-shadow:0 0 0 4px rgba(47,158,107,.15)}
.att-clock-card{padding:32px 28px;text-align:center;margin-bottom:20px}
.att-clock-label{font-size:13px;color:var(--ink-3)}
.att-clock{font-size:clamp(38px,6vw,58px);font-weight:500;letter-spacing:1px;color:var(--ink);line-height:1.25;margin:6px 0}
.att-clock-date{font-size:13px;color:var(--ink-3)}
.att-status{display:inline-flex;align-items:center;gap:8px;margin:18px auto 24px;padding:6px 14px;border-radius:30px;font-size:13px;font-weight:400;background:var(--bg);color:var(--ink-2)}
.att-status::before{content:"";width:7px;height:7px;border-radius:50%;background:var(--idle)}
.att-status.good::before{background:var(--ok)}
.att-status.wait::before{background:var(--warn)}
.att-clock-card .att-summary-grid{margin-bottom:26px}
.att-clock-card .att-stat{background:var(--bg);border:0;box-shadow:none;text-align:left}
.att-actions form{display:flex;justify-content:center;gap:12px;flex-wrap:wrap}
.att-btn{border:1px solid transparent;border-radius:10px;padding:12px 24px;font-family:inherit;font-size:14px;font-weight:500;cursor:pointer;min-width:190px;transition:background .15s,transform .15s}
.att-btn:disabled{opacity:.4;cursor:not-allowed}
.att-btn-in{background:var(--accent);color:#fff}
.att-btn-in:hover:not(:disabled){background:var(--accent-hover)}
.att-btn-out{background:#fff;color:var(--bad);border-color:#efc9c5}
.att-btn-out:hover:not(:disabled){background:#fef4f3}
.att-note{font-size:12.5px;color:var(--ink-3);margin:14px auto 0;max-width:650px;line-height:1.7}
.att-location{margin:20px auto 0;padding:10px 14px;border-radius:10px;background:var(--bg);color:var(--ink-2);font-size:13px;max-width:650px}

/* ===== Responsive ===== */
@media(max-width:1050px){
  .att-summary-grid.four{grid-template-columns:repeat(2,minmax(0,1fr))}
  .att-filter,.att-filter.admin{grid-template-columns:repeat(3,minmax(0,1fr))}
  .att-filter-btn{width:100%}
}
@media(max-width:700px){
  .att-student-hero{padding:18px;align-items:flex-start;flex-direction:column}
  .att-summary-grid,.att-summary-grid.four{grid-template-columns:1fr 1fr}
  .att-clock-card{padding:24px 14px}
  .att-btn{width:100%}
  .att-filter,.att-filter.admin{grid-template-columns:1fr 1fr}
  .att-filter .wide{grid-column:1/-1}
  .att-section{padding:18px 14px}
}
/* ปุ่มค้นหา / ล้างค่า — แพทเทินเดียวกันทุกหน้า (ขนาด 96 x 42 px เท่ากัน) */
.filter-btn{box-sizing:border-box;width:96px;min-width:96px;height:42px;min-height:42px;padding:0;margin:0;border:1px solid #3b5bdb;border-radius:10px;background:#3b5bdb;color:#fff;font-family:'Prompt',sans-serif;font-size:14px;font-weight:500;line-height:1;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;white-space:nowrap;cursor:pointer;box-shadow:none;transform:none;transition:background .15s}
.filter-btn:hover{background:#3351c4;box-shadow:none;transform:none}
.filter-btn.filter-btn-reset{background:#fff;border-color:#e1e4ea;color:#4b5563}
.filter-btn.filter-btn-reset:hover{background:#f7f8fa}
/* จัดข้อความทุกคอลัมน์ในตาราง (หัวตารางและข้อมูล) ให้อยู่กึ่งกลาง */
.att-table th,.att-table td{text-align:center}
</style>
</head>
<body>
<?php include __DIR__ . '/sidebar.php'; ?>
<main class="main">
<div class="dashboard-content attendance-page">

    <header class="dashboard-header">

        <div class="dashboard-heading">
            <h1>บันทึกเวลาเข้า-ออก</h1>
            <p>ระบบบันทึกและตรวจสอบเวลาเข้าปฏิบัติงานของนักศึกษาฝึกงาน</p>
        </div>

        <div class="dashboard-user">
            <div class="dashboard-user-icon">
                <?php if ($hasHeaderImage): ?>
                    <img src="<?= att_h($headerImage) ?>?v=<?= att_h($headerImageVersion) ?>" alt="รูปโปรไฟล์">
                <?php else: ?>
                    <?= att_h(mb_substr((string)$headerName, 0, 1, 'UTF-8')) ?>
                <?php endif; ?>
            </div>
            <div class="dashboard-user-info">
                <strong><?= att_h($headerName) ?></strong>
                <span><?= $isStaff ? 'เจ้าหน้าที่' : ($role === 'Admin' ? 'ผู้ดูแลระบบ' : 'นักศึกษาฝึกงาน') ?></span>
            </div>
        </div>

    </header>

    <?php if ($flash): ?>
        <div class="att-alert <?= att_h($flash['type']) ?>"><?= att_h($flash['message']) ?></div>
    <?php endif; ?>

    <?php if ($role === 'Student'): ?>
        <?php if (!$studentProfile): ?>
            <section class="att-card att-section">
                <h2 class="att-section-title">ไม่พบข้อมูลนักศึกษา</h2>
                <p class="att-note">บัญชีนี้ยังไม่มีข้อมูลที่เชื่อมโยงในตาราง students กรุณาติดต่อผู้ดูแลระบบ</p>
            </section>
        <?php else: ?>
            <?php
                $hasIn = !empty($todayAttendance['check_in_time']);
                $hasOut = !empty($todayAttendance['check_out_time']);
                $statusText = !$hasIn ? 'ยังไม่ได้บันทึกเวลาเข้า' : ($hasOut ? 'บันทึกเวลาเข้าและออกแล้ว' : 'บันทึกเวลาเข้าแล้ว · รอเวลาออก');
                $statusClass = !$hasIn ? '' : ($hasOut ? 'good' : 'wait');
            ?>
            <section class="att-student-hero">
                <div>
                    <h2 class="att-student-name"><?= att_h($studentProfile['fullname']) ?></h2>
                    <div class="att-student-meta">
                        <?= att_h($studentProfile['department_name'] ?: 'ไม่ระบุหน่วยงาน') ?>
                    </div>
                </div>
                <span class="att-live"><span class="att-live-dot"></span> เวลาปัจจุบัน</span>
            </section>

            <section class="att-card att-clock-card">
                <div class="att-clock-label">เวลาปัจจุบันของระบบ</div>
                <div class="att-clock" id="bigClock">--:--:--</div>
                <div class="att-clock-date"><?= att_h(att_date($today)) ?></div>
                <div class="att-status <?= att_h($statusClass) ?>"><?= att_h($statusText) ?></div>

                <div class="att-summary-grid">
                    <div class="att-card att-stat">
                        <div class="att-stat-label">เวลาเข้างานวันนี้</div>
                        <div class="att-stat-value"><?= att_h(att_time($todayAttendance['check_in_time'] ?? null)) ?></div>
                    </div>
                    <div class="att-card att-stat">
                        <div class="att-stat-label">เวลาออกงานวันนี้</div>
                        <div class="att-stat-value green"><?= att_h(att_time($todayAttendance['check_out_time'] ?? null)) ?></div>
                    </div>
                    <div class="att-card att-stat">
                        <div class="att-stat-label">สถานะการบันทึก</div>
                        <div class="att-stat-value" style="font-size:16px"><?= $hasOut ? 'ครบแล้ว' : ($hasIn ? 'รอออกงาน' : 'รอเข้างาน') ?></div>
                    </div>
                </div>

                <div class="att-actions">
                    <form method="post" id="attendanceForm">
                        <input type="hidden" name="csrf_token" value="<?= att_h($csrfToken) ?>">
                        <input type="hidden" name="latitude" id="latitude">
                        <input type="hidden" name="longitude" id="longitude">
                        <input type="hidden" name="accuracy" id="accuracy">
                        <input type="hidden" name="action" id="attendanceAction">
                        <button type="button" class="att-btn att-btn-in" id="checkInBtn"
                            <?= (!$locationReady || $hasIn || $studentProfile['status'] !== 'กำลังฝึกงาน') ? 'disabled' : '' ?>>
                            บันทึกเวลาเข้า
                        </button>
                        <button type="button" class="att-btn att-btn-out" id="checkOutBtn"
                            <?= (!$locationReady || !$hasIn || $hasOut || $studentProfile['status'] !== 'กำลังฝึกงาน') ? 'disabled' : '' ?>>
                            บันทึกเวลาออก
                        </button>
                    </form>
                </div>
                <div class="att-location" id="locationMessage"><?= att_h($locationMessage) ?></div>
                <p class="att-note">เมื่อกดบันทึก ระบบจะขอตำแหน่งจากอุปกรณ์และส่งเวลา ณ ขณะนั้นจากเซิร์ฟเวอร์ ไม่สามารถเลือกเวลาเองได้</p>
            </section>
        <?php endif; ?>

    <?php else: ?>
        <?php
            $pageQuery = static fn(int $p): string => 'attendance.php?' . http_build_query($filterQuery + ['page' => $p]);
        ?>
        <?php if (!$isStaff): ?>
        <section class="att-summary-grid four">
            <div class="att-card att-stat"><div class="att-stat-label">ลงเวลาเข้าทั้งหมด</div><div class="att-stat-value green"><?= number_format($inAll) ?><span class="att-unit"> วัน</span></div></div>
            <div class="att-card att-stat"><div class="att-stat-label">มาสายทั้งหมด</div><div class="att-stat-value amber"><?= number_format($lateAll) ?><span class="att-unit"> ครั้ง</span></div></div>
            <div class="att-card att-stat"><div class="att-stat-label">ลาทั้งหมด</div><div class="att-stat-value blue"><?= number_format($leaveAll) ?><span class="att-unit"> วัน</span></div></div>
            <div class="att-card att-stat"><div class="att-stat-label">เวลาฝึกงานสะสมทั้งระบบ</div><div class="att-stat-value sm"><?= att_h(att_duration($secondsAll)) ?></div></div>
        </section>
        <?php endif; ?>

        <section class="att-card att-section">
            <div class="att-section-head">
                <h2 class="att-section-title">ประวัติการลงเวลาเข้า-ออก</h2>
                <span class="att-detail"><span class="att-found"><b><?= number_format($totalRows) ?></b> รายการ</span></span>
            </div>
            <form method="get" class="att-filter admin">
                <div class="att-field"><label for="q">ค้นหาชื่อนักศึกษา</label><input id="q" name="q" type="search" value="<?= att_h($keyword) ?>" placeholder="กรอกชื่อ-นามสกุล"></div>
                <div class="att-field"><label for="from">ตั้งแต่วันที่</label><input id="from" type="date" name="from" value="<?= att_h($dateFrom) ?>"></div>
                <div class="att-field"><label for="to">ถึงวันที่</label><input id="to" type="date" name="to" value="<?= att_h($dateTo) ?>"></div>
                <div class="att-field">
                    <label for="status">สถานะ</label>
                    <select id="status" name="status">
                        <option value="">ทุกสถานะ</option>
                        <option value="ontime" <?= $statusFilter === 'ontime' ? 'selected' : '' ?>>ตรงเวลา</option>
                        <option value="late" <?= $statusFilter === 'late' ? 'selected' : '' ?>>สาย</option>
                        <option value="leave" <?= $statusFilter === 'leave' ? 'selected' : '' ?>>ลา</option>
                        <option value="none" <?= $statusFilter === 'none' ? 'selected' : '' ?>>ไม่มีเวลาเข้า</option>
                    </select>
                </div>
                <button class="filter-btn" type="submit">ค้นหา</button>
                <a class="filter-btn filter-btn-reset" href="attendance.php">ล้างค่า</a>
            </form>
            <div class="att-table-wrap">
                <table class="att-table">
                    <thead><tr><th>วันที่</th><th>ชื่อ-สกุล</th><th>เข้างาน</th><th>ออกงาน</th><th>ชั่วโมงทำงาน</th><th>สถานะ</th><th>ตำแหน่ง GPS</th></tr></thead>
                    <tbody>
                    <?php if (!$adminRows): ?>
                        <tr><td colspan="7" class="att-empty">ไม่พบรายการบันทึกเวลาในเงื่อนไขที่เลือก</td></tr>
                    <?php else: foreach ($adminRows as $row): ?>
                        <?php
                            [$rowStatus, $rowClass] = att_row_status($row, $workStart);
                            $rowSeconds = att_row_seconds($row);
                            $rowHasIn = !empty($row['check_in_time']);
                            $rowHasOut = !empty($row['check_out_time']);

                            $distanceHtml = '';
                            if ($locationReady && $row['check_in_latitude'] !== null && $row['check_in_longitude'] !== null) {
                                $dist = att_distance_m(
                                    (float)$row['check_in_latitude'],
                                    (float)$row['check_in_longitude'],
                                    (float)$locationSettings['latitude'],
                                    (float)$locationSettings['longitude']
                                );
                                $inside = $dist <= (int)$locationSettings['allowed_radius'];
                                $distanceHtml = '<div class="' . ($inside ? 'in' : 'out') . '">'
                                    . ($inside ? 'ในรัศมี' : 'นอกรัศมี') . ' · ' . number_format($dist, 0) . ' ม.</div>';
                            }

                            $maps = [];
                            if ($row['check_in_latitude'] !== null && $row['check_in_longitude'] !== null) {
                                $maps[] = '<a target="_blank" rel="noopener" href="https://www.google.com/maps?q=' . rawurlencode($row['check_in_latitude'] . ',' . $row['check_in_longitude']) . '">เข้า</a>';
                            }
                            if ($row['check_out_latitude'] !== null && $row['check_out_longitude'] !== null) {
                                $maps[] = '<a target="_blank" rel="noopener" href="https://www.google.com/maps?q=' . rawurlencode($row['check_out_latitude'] . ',' . $row['check_out_longitude']) . '">ออก</a>';
                            }
                        ?>
                        <tr>
                            <td><?= att_h(att_date($row['attendance_date'])) ?></td>
                            <td>
                                <div class="att-name"><?= att_h($row['student_name']) ?></div>
                                <div class="att-sub"><?= att_h($row['department_name'] ?: 'ไม่ระบุหน่วยงาน') ?></div>
                                <?php if (!empty($row['edited_at'])): ?><div class="att-sub">มีการแก้ไขเมื่อ <?= att_h($row['edited_at']) ?></div><?php endif; ?>
                            </td>
                            <td><?= att_h(att_time($row['check_in_time'])) ?></td>
                            <td>
                                <?php if ($rowHasIn && !$rowHasOut): ?>
                                    <span class="att-muted">ยังไม่ออก</span>
                                <?php else: ?>
                                    <?= att_h(att_time($row['check_out_time'])) ?>
                                    <?php if ($rowHasOut && date('H:i', strtotime((string)$row['check_out_time'])) < $workEnd): ?><div class="att-sub att-warn">ก่อนเวลาเลิกงาน</div><?php endif; ?>
                                <?php endif; ?>
                            </td>
                            <td><?= $rowSeconds === null ? '—' : att_h(att_duration($rowSeconds)) ?></td>
                            <td><span class="att-badge <?= att_h($rowClass) ?>"><?= att_h($rowStatus) ?></span><?php if (!empty($row['leave_reason'])): ?><div class="att-sub"><?= att_h(mb_strimwidth((string)$row['leave_reason'], 0, 60, '…', 'UTF-8')) ?></div><?php endif; ?></td>
                            <td class="att-geo"><?= $distanceHtml ?><?= $maps ? '<div class="att-maps">แผนที่: ' . implode(' · ', $maps) . '</div>' : ($distanceHtml === '' ? '<span class="att-muted">ไม่มีพิกัด</span>' : '') ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>

            <div class="att-pager">
                <span>แสดงรายการที่ <?= $totalRows ? number_format($offset + 1) : 0 ?>–<?= number_format(min($offset + $perPage, $totalRows)) ?> จาก <?= number_format($totalRows) ?></span>
                <div class="att-pager-nav">
                    <?php if ($page > 1): ?><a href="<?= att_h($pageQuery($page - 1)) ?>">ก่อนหน้า</a><?php else: ?><span class="btn">ก่อนหน้า</span><?php endif; ?>
                    <span>หน้า <?= $page ?> / <?= $totalPages ?></span>
                    <?php if ($page < $totalPages): ?><a href="<?= att_h($pageQuery($page + 1)) ?>">ถัดไป</a><?php else: ?><span class="btn">ถัดไป</span><?php endif; ?>
                </div>
            </div>
        </section>
    <?php endif; ?>
</div>
</main>
<script>
(function () {
    function updateClock() {
        const now = new Date();
        const time = now.toLocaleTimeString('th-TH', {
            hour: '2-digit', minute: '2-digit', second: '2-digit',
            hour12: false, timeZone: 'Asia/Bangkok'
        });
        const small = document.getElementById('liveClock');
        const big = document.getElementById('bigClock');
        if (small) small.textContent = time;
        if (big) big.textContent = time;
    }
    updateClock();
    setInterval(updateClock, 1000);

    const form = document.getElementById('attendanceForm');
    if (!form) return;

    const message = document.getElementById('locationMessage');
    const inButton = document.getElementById('checkInBtn');
    const outButton = document.getElementById('checkOutBtn');

    function submitAttendance(action) {
        if (!navigator.geolocation) {
            message.textContent = 'อุปกรณ์หรือเบราว์เซอร์นี้ไม่รองรับการระบุตำแหน่ง';
            return;
        }
        inButton.disabled = true;
        outButton.disabled = true;
        message.textContent = 'กำลังตรวจสอบตำแหน่ง กรุณารอสักครู่...';

        navigator.geolocation.getCurrentPosition(function (position) {
            document.getElementById('latitude').value = position.coords.latitude;
            document.getElementById('longitude').value = position.coords.longitude;
            document.getElementById('accuracy').value = position.coords.accuracy;
            document.getElementById('attendanceAction').value = action;

            if (confirm(action === 'check_in' ? 'ยืนยันบันทึกเวลาเข้างาน ณ เวลาปัจจุบัน?' : 'ยืนยันบันทึกเวลาออกงาน ณ เวลาปัจจุบัน?')) {
                form.submit();
            } else {
                inButton.disabled = false;
                outButton.disabled = false;
                message.textContent = 'ยกเลิกการบันทึกเวลา';
            }
        }, function (error) {
            inButton.disabled = false;
            outButton.disabled = false;
            const messages = {
                1: 'คุณยังไม่ได้อนุญาตให้เข้าถึงตำแหน่ง กรุณาอนุญาตในเบราว์เซอร์',
                2: 'ไม่สามารถระบุตำแหน่งได้ กรุณาเปิด GPS หรือ Location',
                3: 'การตรวจสอบตำแหน่งใช้เวลานานเกินไป กรุณาลองใหม่'
            };
            message.textContent = messages[error.code] || 'เกิดข้อผิดพลาดในการอ่านตำแหน่ง';
        }, {
            enableHighAccuracy: true,
            timeout: 15000,
            maximumAge: 0
        });
    }

    if (inButton) inButton.addEventListener('click', function () { submitAttendance('check_in'); });
    if (outButton) outButton.addEventListener('click', function () { submitAttendance('check_out'); });
})();
</script>
</body>
</html>