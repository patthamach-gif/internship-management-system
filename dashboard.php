<?php
session_start();
date_default_timezone_set('Asia/Bangkok');

require_once 'db.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: index.php');
    exit;
}

if (!in_array($_SESSION['role'] ?? '', ['Admin', 'Staff', 'Student'], true)) {
    session_destroy();
    header('Location: index.php');
    exit;
}

$userId = (int) $_SESSION['user_id'];
$role = $_SESSION['role'];
$fullname = $_SESSION['fullname'] ?? $_SESSION['username'] ?? 'ผู้ใช้งาน';
$profileImage = null;

$student = null;
$staffDeptId = 0;
$staffDeptName = '';
$isStaff = ($_SESSION['role'] ?? '') === 'Staff';
$stats = [];
$recentAttendance = [];
$recentLeaves = [];
$chartTrend = ['labels' => [], 'values' => []];
$leaveStatusCounts = [];
$chartGroup = ['labels' => [], 'values' => []];
$todayPresent = 0;
$leaveCounts = [];
$todayAttendance = null;
$hasTodayLog = false;
$reviewedLeaves = [];
$progress = [];
$notices = [];
$inPeriod = false;
$checkedIn = false;
$checkedOut = false;

try {

    // ดึงชื่อและรูปโปรไฟล์ล่าสุดจากฐานข้อมูล
    $stmt = $pdo->prepare("
        SELECT
            u.fullname,
            s.profile_image
        FROM users u
        LEFT JOIN students s ON s.user_id = u.user_id
        WHERE u.user_id = :user_id
        LIMIT 1
    ");

    $stmt->execute(['user_id' => $userId]);
    $userData = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($userData) {
        $fullname = $userData['fullname'] ?: $fullname;
        $profileImage = $userData['profile_image'] ?? null;
        $_SESSION['fullname'] = $fullname;
    }

    // เจ้าหน้าที่: ดึงแผนกที่รับผิดชอบ (เห็นข้อมูลเฉพาะแผนกตัวเอง)
    if ($isStaff) {
        $stmt = $pdo->prepare("
            SELECT u.department_id, d.department_name
            FROM users u
            LEFT JOIN departments d ON d.department_id = u.department_id
            WHERE u.user_id = :user_id
            LIMIT 1
        ");
        $stmt->execute(['user_id' => $userId]);
        $deptRow = $stmt->fetch(PDO::FETCH_ASSOC);
        $staffDeptId = (int) ($deptRow['department_id'] ?? 0);
        $staffDeptName = (string) ($deptRow['department_name'] ?? '');
    }

    if ($role === 'Student') {

        // ดึงข้อมูลนักศึกษา
        $stmt = $pdo->prepare("
            SELECT
                s.student_id,
                s.user_id,
                s.fullname,
                s.faculty,
                s.major,
                s.institution,
                s.phone,
                s.email,
                s.start_date,
                s.end_date,
                s.status,
                s.mentor_name,
                d.department_name
            FROM students s
            LEFT JOIN departments d
                ON d.department_id = s.department_id
            WHERE s.user_id = :user_id
            LIMIT 1
        ");

        $stmt->execute(['user_id' => $userId]);
        $student = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$student) {
            header('Location: profile.php');
            exit;
        }

        // ตรวจสอบข้อมูลที่จำเป็น
        $requiredFields = [
            'email',
            'start_date',
            'end_date'
        ];

        foreach ($requiredFields as $field) {
            if (empty($student[$field])) {
                header('Location: profile.php');
                exit;
            }
        }

        $studentId = (int) $student['student_id'];

        // จำนวนวันที่บันทึกเวลาเข้า
        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM attendance
            WHERE student_id = :student_id
              AND check_in_time IS NOT NULL
        ");
        $stmt->execute(['student_id' => $studentId]);
        $stats['attendance'] = (int) $stmt->fetchColumn();

        // จำนวนรายการลา
        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM leave_records
            WHERE student_id = :student_id
        ");
        $stmt->execute(['student_id' => $studentId]);
        $stats['leaves'] = (int) $stmt->fetchColumn();

        // จำนวนบันทึกการปฏิบัติงาน
        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM daily_logs
            WHERE student_id = :student_id
        ");
        $stmt->execute(['student_id' => $studentId]);
        $stats['logs'] = (int) $stmt->fetchColumn();

        // สถานะการลา (จำนวนแยกตามสถานะ)
        $stmt = $pdo->prepare("
            SELECT leave_status, COUNT(*) AS total
            FROM leave_records
            WHERE student_id = :student_id
            GROUP BY leave_status
        ");
        $stmt->execute(['student_id' => $studentId]);
        $leaveCounts = ['รออนุมัติ' => 0, 'อนุมัติ' => 0, 'ไม่อนุมัติ' => 0];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $leaveCounts[$r['leave_status']] = (int) $r['total'];
        }

        // เวลาทำงานสะสม (นับเฉพาะวันที่ลงเวลาทั้งเข้าและออก)
        $stmt = $pdo->prepare("
            SELECT
                COALESCE(SUM(GREATEST(TIMESTAMPDIFF(SECOND, check_in_time, check_out_time), 0)), 0) AS total_seconds,
                COUNT(*) AS total_days
            FROM attendance
            WHERE student_id = :student_id
              AND check_in_time IS NOT NULL
              AND check_out_time IS NOT NULL
        ");
        $stmt->execute(['student_id' => $studentId]);
        $workRow = $stmt->fetch(PDO::FETCH_ASSOC);
        $workSeconds = (int) ($workRow['total_seconds'] ?? 0);
        $stats['work_days'] = (int) ($workRow['total_days'] ?? 0);
        $stats['work_hours'] = intdiv($workSeconds, 3600);
        $stats['work_minutes'] = intdiv($workSeconds % 3600, 60);

        // การลงเวลาของวันนี้
        $stmt = $pdo->prepare("
            SELECT check_in_time, check_out_time
            FROM attendance
            WHERE student_id = :student_id
              AND attendance_date = CURDATE()
            ORDER BY attendance_id DESC
            LIMIT 1
        ");
        $stmt->execute(['student_id' => $studentId]);
        $todayAttendance = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

        // บันทึกการปฏิบัติงานของวันนี้
        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM daily_logs
            WHERE student_id = :student_id
              AND log_date = CURDATE()
        ");
        $stmt->execute(['student_id' => $studentId]);
        $hasTodayLog = ((int) $stmt->fetchColumn()) > 0;

        // ผลการพิจารณาคำขอลาล่าสุด (ภายใน 14 วัน)
        $stmt = $pdo->prepare("
            SELECT leave_date, leave_status, review_note
            FROM leave_records
            WHERE student_id = :student_id
              AND leave_status IN ('อนุมัติ', 'ไม่อนุมัติ')
              AND reviewed_at >= DATE_SUB(NOW(), INTERVAL 14 DAY)
            ORDER BY reviewed_at DESC
            LIMIT 3
        ");
        $stmt->execute(['student_id' => $studentId]);
        $reviewedLeaves = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // ความคืบหน้าการฝึกงาน
        $today = new DateTimeImmutable('today');
        $startDate = DateTimeImmutable::createFromFormat('!Y-m-d', substr((string) $student['start_date'], 0, 10));
        $endDate = DateTimeImmutable::createFromFormat('!Y-m-d', substr((string) $student['end_date'], 0, 10));

        $progress = ['state' => 'unknown', 'total' => 0, 'elapsed' => 0, 'remaining' => 0, 'percent' => 0];

        if ($startDate && $endDate && $endDate >= $startDate) {
            $progress['total'] = $startDate->diff($endDate)->days + 1;

            if ($today < $startDate) {
                $progress['state'] = 'before';
                $progress['remaining'] = $today->diff($startDate)->days;
            } elseif ($today > $endDate) {
                $progress['state'] = 'ended';
                $progress['elapsed'] = $progress['total'];
            } else {
                $progress['state'] = 'active';
                $progress['elapsed'] = $startDate->diff($today)->days + 1;
                $progress['remaining'] = $today->diff($endDate)->days;
            }

            $progress['percent'] = (int) round($progress['elapsed'] / $progress['total'] * 100);
        }

        $inPeriod = $progress['state'] === 'active' && $student['status'] === 'กำลังฝึกงาน';
        $checkedIn = !empty($todayAttendance['check_in_time']);
        $checkedOut = !empty($todayAttendance['check_out_time']);

        // รายการแจ้งเตือน / สิ่งที่ต้องทำ
        $notices = [];

        if ($inPeriod && !$checkedIn) {
            $notices[] = ['type' => 'warn', 'text' => 'วันนี้ยังไม่ได้ลงเวลาเข้างาน', 'link' => 'attendance.php', 'label' => 'ลงเวลา'];
        } elseif ($inPeriod && !$checkedOut) {
            $notices[] = ['type' => 'info', 'text' => 'ลงเวลาเข้างานแล้ว อย่าลืมลงเวลาออกเมื่อเลิกงาน', 'link' => 'attendance.php', 'label' => 'ลงเวลา'];
        }

        if ($inPeriod && !$hasTodayLog) {
            $notices[] = ['type' => 'warn', 'text' => 'วันนี้ยังไม่ได้บันทึกการปฏิบัติงาน', 'link' => 'daily_logs.php', 'label' => 'บันทึกงาน'];
        }

        foreach ($reviewedLeaves as $lv) {
            $approved = $lv['leave_status'] === 'อนุมัติ';
            $text = 'คำขอลาวันที่ ' . thaiDate($lv['leave_date']) . ($approved ? ' ได้รับการอนุมัติ' : ' ไม่ได้รับการอนุมัติ');
            if (!empty($lv['review_note'])) {
                $text .= ' — หมายเหตุ: ' . $lv['review_note'];
            }
            $notices[] = ['type' => $approved ? 'ok' : 'no', 'text' => $text, 'link' => '', 'label' => ''];
        }

        if ($leaveCounts['รออนุมัติ'] > 0) {
            $notices[] = ['type' => 'info', 'text' => 'มีคำขอลา ' . $leaveCounts['รออนุมัติ'] . ' รายการ รอการพิจารณา', 'link' => '', 'label' => ''];
        }

        if ($progress['state'] === 'active' && $progress['remaining'] <= 7) {
            $notices[] = ['type' => 'info', 'text' => $progress['remaining'] === 0 ? 'วันนี้เป็นวันสุดท้ายของการฝึกงาน' : 'เหลืออีก ' . $progress['remaining'] . ' วัน จะสิ้นสุดการฝึกงาน', 'link' => '', 'label' => ''];
        }

        // ประวัติลงเวลาล่าสุด 5 รายการ
        $stmt = $pdo->prepare("
            SELECT
                attendance_date,
                check_in_time,
                check_out_time
            FROM attendance
            WHERE student_id = :student_id
            ORDER BY attendance_date DESC, attendance_id DESC
            LIMIT 5
        ");
        $stmt->execute(['student_id' => $studentId]);
        $recentAttendance = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // ประวัติการลาล่าสุด 5 รายการ
        $stmt = $pdo->prepare("
            SELECT
                leave_date,
                leave_type,
                reason,
                leave_status
            FROM leave_records
            WHERE student_id = :student_id
            ORDER BY leave_date DESC, leave_id DESC
            LIMIT 5
        ");
        $stmt->execute(['student_id' => $studentId]);
        $recentLeaves = $stmt->fetchAll(PDO::FETCH_ASSOC);

    } else {

        // เจ้าหน้าที่เห็นเฉพาะนักศึกษาในแผนกของตนเอง
        $dp = $isStaff ? ['dept' => $staffDeptId] : [];
        $dStu = $isStaff ? ' AND department_id = :dept' : '';
        $dS = $isStaff ? ' AND s.department_id = :dept' : '';

        // จำนวนผู้ฝึกงานทั้งหมด
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM students WHERE 1=1" . $dStu);
        $stmt->execute($dp);
        $stats['total_students'] = (int) $stmt->fetchColumn();

        // จำนวนนักศึกษาฝึกงานปัจจุบัน
        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM students
            WHERE status = 'กำลังฝึกงาน'
              AND CURDATE() BETWEEN start_date AND end_date" . $dStu);
        $stmt->execute($dp);
        $stats['current_students'] = (int) $stmt->fetchColumn();

        // จำนวนแผนกที่มีนักศึกษาสังกัด
        $stmt = $pdo->prepare("
            SELECT COUNT(DISTINCT d.department_id)
            FROM departments d
            INNER JOIN students s
                ON s.department_id = d.department_id
            WHERE 1=1" . $dS);
        $stmt->execute($dp);
        $stats['departments'] = (int) $stmt->fetchColumn();

        // จำนวนรายการลาทั้งหมด
        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM leave_records l
            INNER JOIN students s ON l.student_id = s.student_id
            WHERE 1=1" . $dS);
        $stmt->execute($dp);
        $stats['leaves'] = (int) $stmt->fetchColumn();

        // ===== ข้อมูลกราฟ =====
        // 1) แนวโน้มการเข้างาน 7 วันล่าสุด (นับนักศึกษาที่ลงเวลาเข้าในแต่ละวัน)
        $stmt = $pdo->prepare("
            SELECT a.attendance_date AS d, COUNT(DISTINCT a.student_id) AS c
            FROM attendance a
            INNER JOIN students s ON a.student_id = s.student_id
            WHERE a.check_in_time IS NOT NULL
              AND a.attendance_date >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
              AND a.attendance_date <= CURDATE()" . $dS . "
            GROUP BY a.attendance_date
        ");
        $stmt->execute($dp);
        $byDay = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $byDay[$r['d']] = (int) $r['c'];
        }
        $chartTrend = ['labels' => [], 'values' => []];
        for ($i = 6; $i >= 0; $i--) {
            $dt = new DateTimeImmutable("-{$i} day");
            $chartTrend['labels'][] = $dt->format('d/m');
            $chartTrend['values'][] = $byDay[$dt->format('Y-m-d')] ?? 0;
        }

        // 2) สัดส่วนสถานะการลา
        $stmt = $pdo->prepare("
            SELECT l.leave_status, COUNT(*) AS c
            FROM leave_records l
            INNER JOIN students s ON l.student_id = s.student_id
            WHERE 1=1" . $dS . "
            GROUP BY l.leave_status
        ");
        $stmt->execute($dp);
        $leaveStatusCounts = ['รออนุมัติ' => 0, 'อนุมัติ' => 0, 'ไม่อนุมัติ' => 0];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($leaveStatusCounts[$r['leave_status']])) {
                $leaveStatusCounts[$r['leave_status']] = (int) $r['c'];
            }
        }

        // 3) จำนวนนักศึกษา: แอดมินแยกตามแผนก / เจ้าหน้าที่แยกตามสถานะ
        if ($isStaff) {
            $stmt = $pdo->prepare("
                SELECT COALESCE(NULLIF(status, ''), 'ไม่ระบุ') AS label, COUNT(*) AS c
                FROM students
                WHERE 1=1" . $dStu . "
                GROUP BY label
                ORDER BY c DESC
            ");
        } else {
            $stmt = $pdo->prepare("
                SELECT COALESCE(d.department_name, 'ไม่ระบุแผนก') AS label, COUNT(*) AS c
                FROM students s
                LEFT JOIN departments d ON d.department_id = s.department_id
                GROUP BY label
                ORDER BY c DESC
                LIMIT 12
            ");
        }
        $stmt->execute($dp);
        $chartGroup = ['labels' => [], 'values' => []];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $chartGroup['labels'][] = $r['label'];
            $chartGroup['values'][] = (int) $r['c'];
        }

        // 4) การเข้างานวันนี้ (เทียบกับนักศึกษาที่กำลังฝึกงานอยู่)
        $stmt = $pdo->prepare("
            SELECT COUNT(DISTINCT a.student_id)
            FROM attendance a
            INNER JOIN students s ON a.student_id = s.student_id
            WHERE a.attendance_date = CURDATE()
              AND a.check_in_time IS NOT NULL
              AND s.status = 'กำลังฝึกงาน'
              AND CURDATE() BETWEEN s.start_date AND s.end_date" . $dS);
        $stmt->execute($dp);
        $todayPresent = (int) $stmt->fetchColumn();
    }

} catch (PDOException $e) {
    http_response_code(500);
    exit('ไม่สามารถโหลดข้อมูล Dashboard ได้ กรุณาตรวจสอบฐานข้อมูลและโครงสร้างตาราง');
}

function h($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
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

function displayTime($date): string
{
    if (empty($date)) {
        return '-';
    }

    $timestamp = strtotime($date);

    return $timestamp === false ? '-' : date('H:i', $timestamp) . ' น.';
}

function studentStatusClass($status): string
{
    if ($status === 'กำลังฝึกงาน') {
        return 'status-active';
    }

    if ($status === 'สิ้นสุดการฝึกงาน') {
        return 'status-ended';
    }

    return 'status-cancelled';
}

// ไอคอน SVG สำหรับการ์ด Admin
function dashboardIcon($name): string
{
    $icons = [

        'users' => '
            <svg viewBox="0 0 24 24" aria-hidden="true">
                <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/>
                <circle cx="9" cy="7" r="4"/>
                <path d="M22 21v-2a4 4 0 0 0-3-3.87"/>
                <path d="M16 3.13a4 4 0 0 1 0 7.75"/>
            </svg>
        ',

        'user-check' => '
            <svg viewBox="0 0 24 24" aria-hidden="true">
                <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/>
                <circle cx="9" cy="7" r="4"/>
                <path d="m16 11 2 2 4-4"/>
            </svg>
        ',

        'building' => '
            <svg viewBox="0 0 24 24" aria-hidden="true">
                <rect x="3" y="3" width="18" height="18" rx="2"/>
                <path d="M9 21V9h6v12"/>
                <path d="M7 7h.01M12 7h.01M17 7h.01"/>
                <path d="M7 12h.01M17 12h.01"/>
            </svg>
        ',

        'calendar' => '
            <svg viewBox="0 0 24 24" aria-hidden="true">
                <rect x="3" y="4" width="18" height="17" rx="2"/>
                <path d="M16 2v4M8 2v4M3 10h18"/>
                <path d="M8 14h.01M12 14h.01M16 14h.01M8 18h.01"/>
            </svg>
        ',

        'clock' => '
            <svg viewBox="0 0 24 24" aria-hidden="true">
                <circle cx="12" cy="12" r="9"/>
                <path d="M12 7v5l3 2"/>
            </svg>
        ',

        'timer' => '
            <svg viewBox="0 0 24 24" aria-hidden="true">
                <path d="M10 2h4"/>
                <circle cx="12" cy="14" r="8"/>
                <path d="m12 14 3-3"/>
            </svg>
        ',

        'check' => '
            <svg viewBox="0 0 24 24" aria-hidden="true">
                <path d="m5 12.5 4.5 4.5L19 7.5"/>
            </svg>
        ',

        'file' => '
            <svg viewBox="0 0 24 24" aria-hidden="true">
                <path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/>
                <path d="M14 3v5h5M9 13h6M9 17h6"/>
            </svg>
        '
    ];

    return $icons[$name] ?? '';
}

// ตรวจสอบไฟล์รูปโปรไฟล์
$imagePath = '';

if (!empty($profileImage)) {
    $imagePath = __DIR__ . '/' . ltrim($profileImage, '/\\');
}

$hasProfileImage = (
    !empty($profileImage) &&
    is_file($imagePath)
);

$imageVersion = $hasProfileImage ? filemtime($imagePath) : 0;
?>

<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>แดชบอร์ด</title>
    <link rel="stylesheet" href="style.css?v=23">

    <style>
        /* พื้นหลังเดียวกับหน้าอื่น */
        body { background: #f7f8fa; }

        .dashboard-content {
            --ink: #1f2937; --ink-2: #4b5563; --ink-3: #8a93a3;
            --line: #eceef2; --line-2: #f2f4f7;
            --ac: #3b5bdb; --ok: #2f9e6b; --idle: #b7bdc8;
        }

        .dashboard-stats .stat-card,
        .dashboard-content .dashboard-section {
            font-size: 14px; line-height: 1.6; color: var(--ink);
            font-variant-numeric: tabular-nums;
        }

        /* ===== การ์ดสรุป ===== */
        .dashboard-stats { gap: 16px; margin-bottom: 20px; }

        .dashboard-stats .stat-card {
            display: flex; align-items: center; gap: 16px;
            min-height: 0; padding: 20px 22px;
            background: #fff; border: 1px solid var(--line); border-radius: 14px;
            box-shadow: 0 1px 2px rgba(16, 24, 40, .04);
            transform: none; transition: border-color .15s, box-shadow .15s;
        }
        .dashboard-stats .stat-card:hover {
            transform: none; border-color: #dfe3ea;
            box-shadow: 0 6px 16px rgba(16, 24, 40, .06);
        }

        .dashboard-stats .stat-icon {
            width: 48px; height: 48px; min-width: 48px; border-radius: 12px;
            display: flex; align-items: center; justify-content: center;
            box-shadow: none;
        }
        .dashboard-stats .stat-icon svg {
            width: 24px; height: 24px; fill: none; stroke: currentColor;
            stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round;
        }
        .dashboard-stats .stat-icon.blue   { background: #eef2ff; color: #3b5bdb; }
        .dashboard-stats .stat-icon.green  { background: #e9f7f0; color: #2f9e6b; }
        .dashboard-stats .stat-icon.purple { background: #f3effd; color: #7a5ad0; }
        .dashboard-stats .stat-icon.orange { background: #fdf3e3; color: #c98216; }

        .dashboard-stats .stat-info span {
            display: block; color: var(--ink-3);
            font-size: 13px; font-weight: 400; line-height: 1.5;
        }
        .dashboard-stats .stat-info strong {
            display: flex; align-items: baseline; gap: 6px;
            color: var(--ink); font-size: 28px; font-weight: 600; line-height: 1.35;
        }
        .dashboard-stats .stat-info .stat-unit {
            display: inline; margin: 0; color: var(--ink-3);
            font-size: 13px; font-weight: 400;
        }

        /* ===== การ์ดเนื้อหา ===== */
        .dashboard-content .dashboard-section {
            padding: 24px 26px; margin-bottom: 20px;
            background: #fff; border: 1px solid var(--line); border-radius: 14px;
            box-shadow: 0 1px 2px rgba(16, 24, 40, .04);
        }
        .dashboard-content .section-header {
            display: flex; justify-content: space-between; align-items: flex-start;
            gap: 12px; min-height: 0; margin-bottom: 18px;
        }
        .dashboard-content .section-header h2 {
            margin: 0; color: var(--ink); font-size: 16px; font-weight: 600; line-height: 1.5;
        }
        .dashboard-content .section-header p {
            margin: 3px 0 0; color: var(--ink-3); font-size: 13px;
        }

        .dashboard-content .btn-light {
            padding: 8px 16px; background: #fff; color: var(--ink-2);
            border: 1px solid #e1e4ea; border-radius: 10px;
            font-size: 14px; font-weight: 500; box-shadow: none;
        }
        .dashboard-content .btn-light:hover { background: #f7f8fa; }

        /* ===== ตาราง ===== */
        .dashboard-content .table-responsive { width: 100%; overflow-x: auto; }
        .dashboard-content .dashboard-table { width: 100%; min-width: 480px; border-collapse: collapse; }
        .dashboard-content .dashboard-table th {
            padding: 13px 16px; background: #f1f4fb; color: var(--ink);
            font-size: 14px; font-weight: 600; text-align: left; white-space: nowrap;
            border-bottom: 2px solid #dbe2f3;
        }
        .dashboard-content .dashboard-table th:first-child { border-top-left-radius: 10px; }
        .dashboard-content .dashboard-table th:last-child  { border-top-right-radius: 10px; }
        .dashboard-content .dashboard-table td {
            padding: 15px 16px; color: var(--ink-2); font-size: 14px;
            border-bottom: 1px solid var(--line-2); vertical-align: middle;
        }
        .dashboard-content .dashboard-table tbody tr:hover { background: #fafbfc; }
        .dashboard-content .dashboard-table tr:last-child td { border-bottom: 0; }
        .dashboard-content .dashboard-table .table-empty {
            padding: 40px 16px; text-align: center; color: var(--ink-3);
        }
        .dashboard-content .dashboard-table .muted { color: var(--ink-3); }
        .dashboard-content .dashboard-table .cell-clip {
            max-width: 220px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
        }


        /* ===== กราฟ Admin (2x2 ขนาดเท่ากัน) ===== */
        .admin-charts {
            display: grid; grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 20px; width: 100%; margin-bottom: 20px;
        }
        .admin-charts .dashboard-section { min-width: 0; margin-bottom: 0; display: flex; flex-direction: column; }
        .admin-charts .section-header { min-height: 56px; }
        .chart-box { position: relative; flex: 1; width: 100%; height: 320px; }
        .chart-empty {
            display: flex; align-items: center; justify-content: center;
            color: var(--ink-3); font-size: 13px; background: #fafbfc; border-radius: 10px;
        }
        @media (max-width: 1000px) { .admin-charts { grid-template-columns: 1fr; } }

        /* ===== ตารางสองคอลัมน์ (ใช้ในหน้านักศึกษา) ===== */
        .admin-dashboard-tables {
            display: grid; grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 20px; align-items: start; width: 100%;
        }
        .admin-dashboard-tables .dashboard-section { min-width: 0; padding: 24px 26px; }

        /* ===== ข้อมูลนักศึกษา ===== */
        .dashboard-content .profile-grid {
            display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 24px 32px;
        }
        .dashboard-content .profile-item {
            padding: 0; background: none; border: 0; border-radius: 0; box-shadow: none;
        }
        .dashboard-content .profile-item > span {
            display: block; margin-bottom: 4px; color: var(--ink-3);
            font-size: 12.5px; font-weight: 400;
        }
        .dashboard-content .profile-item > strong {
            display: block; color: var(--ink); font-size: 15px; font-weight: 500;
            overflow-wrap: anywhere;
        }

        /* สถานะ: จุดสี + ข้อความ */
        .dashboard-content .status-badge {
            display: inline-flex; align-items: center; gap: 8px;
            padding: 0; background: none; border-radius: 0;
            color: var(--ink); font-size: 15px; font-weight: 500;
        }
        .dashboard-content .status-badge::before {
            content: ""; width: 7px; height: 7px; flex: 0 0 7px;
            border-radius: 50%; background: var(--idle);
        }
        .dashboard-content .status-badge.status-active::before { background: var(--ok); }


        /* ===== แดชบอร์ดนักศึกษา ===== */
        .dashboard-content .stat-note {
            display: block; margin-top: 2px; color: var(--ink-3);
            font-size: 12px; line-height: 1.4;
        }
        .dashboard-content .tag {
            display: inline-flex; align-items: center; gap: 6px;
            padding: 4px 11px; border-radius: 30px; white-space: nowrap;
            font-size: 12px; font-weight: 500;
            color: #526174; background: #eef1f5;
        }
        .dashboard-content .tag.ok   { color: #14743a; background: #e8f8ee; }
        .dashboard-content .tag.warn { color: #a15a08; background: #fff3dc; }
        .dashboard-content .tag.no   { color: #b42318; background: #fff0f0; }
        .dashboard-content .tag.info { color: #245d8d; background: #e8f2fc; }

        .student-top { align-items: stretch; }
        .student-top .dashboard-section { display: flex; flex-direction: column; }
        .today-list { margin: 0; padding: 0; list-style: none; }
        .today-item {
            display: flex; align-items: center; gap: 14px;
            padding: 14px 0; border-bottom: 1px solid var(--line-2);
        }
        .today-item:last-child { border-bottom: 0; }
        .ti-icon {
            width: 40px; height: 40px; flex: 0 0 40px; border-radius: 12px;
            display: flex; align-items: center; justify-content: center;
            color: #526174; background: #eef1f5;
        }
        .ti-icon svg { width: 20px; height: 20px; fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; }
        .ti-icon.ok   { color: #2f9e6b; background: #e9f7f0; }
        .ti-icon.warn { color: #c98216; background: #fdf3e3; }
        .ti-icon.info { color: #3b5bdb; background: #eef2ff; }
        .ti-text { flex: 1; min-width: 0; }
        .ti-text b { display: block; color: var(--ink); font-size: 14px; font-weight: 500; line-height: 1.4; }
        .ti-text small { display: block; margin-top: 1px; color: var(--ink-3); font-size: 12.5px; }
        .today-actions { display: flex; gap: 10px; margin-top: auto; padding-top: 18px; }
        .today-actions .btn {
            flex: 1 1 0; width: auto; height: 44px; margin: 0; padding: 0 16px;
            display: inline-flex; align-items: center; justify-content: center;
            font-size: 14px; white-space: nowrap;
        }

        .progress-figure { display: flex; align-items: baseline; gap: 8px; margin-bottom: 12px; }
        .progress-figure strong { color: var(--ink); font-size: 30px; font-weight: 600; line-height: 1.2; }
        .progress-figure span { color: var(--ink-3); font-size: 13px; }
        .progress-track { margin-bottom: 18px; height: 10px; overflow: hidden; border-radius: 10px; background: #edf1f7; }
        .progress-bar { height: 100%; border-radius: 10px; background: linear-gradient(90deg, #2877b9, #3b8cc9); }
        .progress-dates { display: flex; justify-content: space-between; margin-top: 10px; color: var(--ink-3); font-size: 12.5px; }
        .progress-summary { margin-top: auto !important; display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; margin-top: 18px; }
        .progress-summary div { padding: 12px 14px; background: #f6f9fd; border: 1px solid #e3eaf2; border-radius: 12px; }
        .progress-summary small { display: block; color: var(--ink-3); font-size: 12px; }
        .progress-summary b { display: block; margin-top: 2px; color: var(--ink); font-size: 18px; font-weight: 600; }

        .notice-list { margin: 0; padding: 0; list-style: none; }
        .notice-item {
            display: flex; align-items: center; gap: 12px;
            padding: 13px 0; border-bottom: 1px solid var(--line-2);
        }
        .notice-item:last-child { border-bottom: 0; }
        .notice-item p { flex: 1; min-width: 0; margin: 0; color: var(--ink-2); font-size: 14px; overflow-wrap: anywhere; }
        .notice-item .btn { height: 34px; padding: 0 14px; font-size: 13px; }
        .notice-empty { padding: 24px 0 6px; text-align: center; color: var(--ink-3); }

        @media (max-width: 600px) {
            .progress-summary { grid-template-columns: 1fr; }
            .today-item { align-items: flex-start; flex-direction: column; gap: 6px; }
        }

        @media (max-width: 900px) {
            .admin-dashboard-tables { grid-template-columns: minmax(0, 1fr); gap: 0; }
        }
        @media (max-width: 600px) {
            .dashboard-content .dashboard-section { padding: 18px 14px; }
        }
    </style>
</head>

<body>

<div class="layout">

    <?php include 'sidebar.php'; ?>

    <main class="main">
        <div class="dashboard-content">

            <header class="dashboard-header">

                <div class="dashboard-heading">
                    <h1>แดชบอร์ด</h1>
                    <p><?php if ($role === 'Student'): ?><?= h($student['department_name'] ?: 'ยังไม่ระบุหน่วยงาน') ?> · พี่เลี้ยง: <?= h($student['mentor_name'] ?: 'ยังไม่ระบุ') ?><?php elseif ($role === 'Staff'): ?>แผนก: <?= h($staffDeptName ?: 'ยังไม่ได้กำหนดแผนก') ?><?php else: ?>ภาพรวมของระบบ<?php endif; ?></p>
                </div>

                <div class="dashboard-user">

                    <div class="dashboard-user-icon">

                        <?php if ($hasProfileImage): ?>

                            <img
                                src="<?= h($profileImage) ?>?v=<?= h($imageVersion) ?>"
                                alt="รูปโปรไฟล์"
                            >

                        <?php else: ?>

                            <?= h(mb_substr($fullname, 0, 1, 'UTF-8')) ?>

                        <?php endif; ?>

                    </div>

                    <div class="dashboard-user-info">
                        <strong><?= h($fullname) ?></strong>
                        <span>
                            <?= $role === 'Admin' ? 'ผู้ดูแลระบบ' : ($role === 'Staff' ? 'เจ้าหน้าที่' : 'นักศึกษาฝึกงาน') ?>
                        </span>
                    </div>

                </div>

            </header>

            <?php if ($role !== 'Student'): ?>

                <!-- ADMIN / STAFF DASHBOARD -->

                <section class="dashboard-stats">

                    <div class="stat-card">
                        <div class="stat-icon blue">
                            <?= dashboardIcon('users') ?>
                        </div>

                        <div class="stat-info">
                            <span>นักศึกษาฝึกงานทั้งหมด</span>
                            <strong>
                                <?= number_format($stats['total_students']) ?>
                                <small class="stat-unit">คน</small>
                            </strong>
                        </div>
                    </div>

                    <div class="stat-card">
                        <div class="stat-icon green">
                            <?= dashboardIcon('user-check') ?>
                        </div>

                        <div class="stat-info">
                            <span>นักศึกษาฝึกงานปัจจุบัน</span>
                            <strong>
                                <?= number_format($stats['current_students']) ?>
                                <small class="stat-unit">คน</small>
                            </strong>
                        </div>
                    </div>

                    <div class="stat-card">
                        <div class="stat-icon purple">
                            <?= dashboardIcon('building') ?>
                        </div>

                        <div class="stat-info">
                            <?php if ($isStaff): ?>
                                <span>แผนกที่รับผิดชอบ</span>
                                <strong style="font-size:17px"><?= h($staffDeptName ?: '-') ?></strong>
                            <?php else: ?>
                                <span>แผนกที่รับนักศึกษาฝึกงาน</span>
                                <strong>
                                    <?= number_format($stats['departments']) ?>
                                    <small class="stat-unit">แผนก</small>
                                </strong>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="stat-card">
                        <div class="stat-icon orange">
                            <?= dashboardIcon('calendar') ?>
                        </div>

                        <div class="stat-info">
                            <span>รายการลาทั้งหมด</span>
                            <strong>
                                <?= number_format($stats['leaves']) ?>
                                <small class="stat-unit">รายการ</small>
                            </strong>
                        </div>
                    </div>

                </section>

                <!-- กราฟสรุป (4 กราฟ ขนาดเท่ากัน) -->
                <div class="admin-charts">

                    <section class="dashboard-section">
                        <div class="section-header">
                            <div>
                                <h2>แนวโน้มการเข้างาน</h2>
                                <p>จำนวนนักศึกษาที่ลงเวลาเข้างานในแต่ละวัน</p>
                            </div>
                        </div>
                        <div class="chart-box"><canvas id="trendChart"></canvas></div>
                    </section>

                    <section class="dashboard-section">
                        <div class="section-header">
                            <div>
                                <h2>การเข้างานวันนี้</h2>
                                <p>เทียบกับนักศึกษาที่กำลังฝึกงาน</p>
                            </div>
                        </div>
                        <?php if ((int) $stats['current_students'] > 0): ?>
                            <div class="chart-box"><canvas id="todayChart"></canvas></div>
                        <?php else: ?>
                            <div class="chart-box chart-empty">ไม่มีนักศึกษาที่กำลังฝึกงาน</div>
                        <?php endif; ?>
                    </section>

                    <section class="dashboard-section">
                        <div class="section-header">
                            <div>
                                <h2>สถานะการลา</h2>
                                <p>สัดส่วนคำขอลาทั้งหมด</p>
                            </div>
                        </div>
                        <?php if (array_sum($leaveStatusCounts) > 0): ?>
                            <div class="chart-box"><canvas id="leaveChart"></canvas></div>
                        <?php else: ?>
                            <div class="chart-box chart-empty">ยังไม่มีคำขอลา</div>
                        <?php endif; ?>
                    </section>

                    <section class="dashboard-section">
                        <div class="section-header">
                            <div>
                                <h2><?= $isStaff ? 'นักศึกษาแยกตามสถานะ' : 'นักศึกษาแยกตามแผนก' ?></h2>
                                <p><?= $isStaff ? 'จำนวนนักศึกษาในแผนกของคุณ' : 'จำนวนนักศึกษาฝึกงานในแต่ละแผนก' ?></p>
                            </div>
                        </div>
                        <?php if (!empty($chartGroup['values'])): ?>
                            <div class="chart-box"><canvas id="groupChart"></canvas></div>
                        <?php else: ?>
                            <div class="chart-box chart-empty">ยังไม่มีข้อมูลนักศึกษา</div>
                        <?php endif; ?>
                    </section>

                </div>

            <?php else: ?>

                <!-- STUDENT DASHBOARD -->

                <!-- การ์ดสรุป -->
                <section class="dashboard-stats">

                    <div class="stat-card">
                        <div class="stat-icon blue"><?= dashboardIcon('clock') ?></div>
                        <div class="stat-info">
                            <span>จำนวนวันที่ลงเวลาเข้า</span>
                            <strong><?= number_format($stats['attendance']) ?></strong>
                        </div>
                    </div>

                    <div class="stat-card">
                        <div class="stat-icon purple"><?= dashboardIcon('file') ?></div>
                        <div class="stat-info">
                            <span>บันทึกการปฏิบัติงาน</span>
                            <strong><?= number_format($stats['logs']) ?></strong>
                        </div>
                    </div>

                    <div class="stat-card">
                        <div class="stat-icon green"><?= dashboardIcon('timer') ?></div>
                        <div class="stat-info">
                            <span>เวลาทำงานสะสม</span>
                            <strong>
                                <?= number_format($stats['work_hours']) ?><small class="stat-unit">ชม.</small>
                                <?= $stats['work_minutes'] ?><small class="stat-unit">นาที</small>
                            </strong>
                        </div>
                    </div>

                    <div class="stat-card">
                        <div class="stat-icon orange"><?= dashboardIcon('calendar') ?></div>
                        <div class="stat-info">
                            <span>รายการลา</span>
                            <strong><?= number_format($stats['leaves']) ?></strong>
                        </div>
                    </div>

                </section>

                <!-- วันนี้ + ความคืบหน้า -->
                <div class="admin-dashboard-tables student-top">

                    <section class="dashboard-section">

                        <div class="section-header">
                            <div>
                                <h2>สถานะวันนี้</h2>
                                <p><?= h(thaiDate(date('Y-m-d'))) ?></p>
                            </div>
                        </div>

                        <?php if (!$inPeriod): ?>

                            <p class="notice-empty">
                                <?php if ($progress['state'] === 'before'): ?>
                                    ยังไม่ถึงช่วงเวลาฝึกงาน
                                <?php elseif ($progress['state'] === 'ended'): ?>
                                    สิ้นสุดช่วงเวลาฝึกงานแล้ว
                                <?php else: ?>
                                    สถานะการฝึกงานปัจจุบัน: <?= h($student['status']) ?>
                                <?php endif; ?>
                            </p>

                        <?php else: ?>

                            <ul class="today-list">

                                <li class="today-item">
                                    <span class="ti-icon <?= $checkedIn ? 'ok' : 'warn' ?>"><?= dashboardIcon($checkedIn ? 'check' : 'clock') ?></span>
                                    <div class="ti-text">
                                        <b>ลงเวลาเข้างาน</b>
                                        <small><?= $checkedIn ? 'เข้างานเมื่อ ' . h(displayTime($todayAttendance['check_in_time'])) : 'ยังไม่ได้ลงเวลาเข้างานวันนี้' ?></small>
                                    </div>
                                    <span class="tag <?= $checkedIn ? 'ok' : 'warn' ?>"><?= $checkedIn ? 'เรียบร้อย' : 'รอดำเนินการ' ?></span>
                                </li>

                                <li class="today-item">
                                    <span class="ti-icon <?= $checkedOut ? 'ok' : ($checkedIn ? 'info' : 'idle') ?>"><?= dashboardIcon($checkedOut ? 'check' : 'clock') ?></span>
                                    <div class="ti-text">
                                        <b>ลงเวลาออกงาน</b>
                                        <small><?= $checkedOut ? 'ออกงานเมื่อ ' . h(displayTime($todayAttendance['check_out_time'])) : ($checkedIn ? 'อย่าลืมลงเวลาออกเมื่อเลิกงาน' : 'ลงเวลาเข้างานก่อน') ?></small>
                                    </div>
                                    <span class="tag <?= $checkedOut ? 'ok' : ($checkedIn ? 'info' : '') ?>"><?= $checkedOut ? 'เรียบร้อย' : ($checkedIn ? 'ยังทำงานอยู่' : '-') ?></span>
                                </li>

                                <li class="today-item">
                                    <span class="ti-icon <?= $hasTodayLog ? 'ok' : 'warn' ?>"><?= dashboardIcon($hasTodayLog ? 'check' : 'file') ?></span>
                                    <div class="ti-text">
                                        <b>บันทึกการปฏิบัติงาน</b>
                                        <small><?= $hasTodayLog ? 'บันทึกงานของวันนี้แล้ว' : 'ยังไม่ได้บันทึกงานวันนี้' ?></small>
                                    </div>
                                    <span class="tag <?= $hasTodayLog ? 'ok' : 'warn' ?>"><?= $hasTodayLog ? 'เรียบร้อย' : 'รอดำเนินการ' ?></span>
                                </li>

                            </ul>

                            <div class="today-actions">
                                <a href="attendance.php" class="btn btn-primary">ลงเวลาเข้า-ออก</a>
                                <a href="daily_logs.php" class="btn btn-light">บันทึกการปฏิบัติงาน</a>
                            </div>

                        <?php endif; ?>

                    </section>

                    <section class="dashboard-section">

                        <div class="section-header">
                            <div>
                                <h2>ความคืบหน้าการฝึกงาน</h2>
                                <p><?= h(thaiDate($student['start_date'])) ?> – <?= h(thaiDate($student['end_date'])) ?></p>
                            </div>
                        </div>

                        <?php if ($progress['state'] === 'unknown'): ?>

                            <p class="notice-empty">ไม่สามารถคำนวณช่วงเวลาฝึกงานได้ กรุณาตรวจสอบวันที่ในข้อมูลส่วนตัว</p>

                        <?php else: ?>

                            <div class="progress-figure">
                                <strong><?= (int) $progress['percent'] ?>%</strong>
                                <span>
                                    <?php if ($progress['state'] === 'before'): ?>
                                        เริ่มฝึกงานในอีก <?= number_format($progress['remaining']) ?> วัน
                                    <?php elseif ($progress['state'] === 'ended'): ?>
                                        ครบตามระยะเวลาที่กำหนด
                                    <?php else: ?>
                                        ผ่านไป <?= number_format($progress['elapsed']) ?> จาก <?= number_format($progress['total']) ?> วัน
                                    <?php endif; ?>
                                </span>
                            </div>

                            <div class="progress-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= (int) $progress['percent'] ?>">
                                <div class="progress-bar" style="width: <?= (int) $progress['percent'] ?>%"></div>
                            </div>

                            <div class="progress-summary">
                                <div><small>ระยะเวลาทั้งหมด</small><b><?= number_format($progress['total']) ?> วัน</b></div>
                                <div><small>ผ่านไปแล้ว</small><b><?= number_format($progress['elapsed']) ?> วัน</b></div>
                                <div><small>เหลืออีก</small><b><?= $progress['state'] === 'active' ? number_format($progress['remaining']) . ' วัน' : '-' ?></b></div>
                            </div>

                        <?php endif; ?>

                    </section>

                </div>

                <!-- ตารางรายการล่าสุดสองฝั่ง -->
                <div class="admin-dashboard-tables">

                <!-- ประวัติลงเวลาล่าสุด -->
                <section class="dashboard-section">

                    <div class="section-header">

                        <div>
                            <h2>ลงเวลาปฏิบัติงานล่าสุด</h2>
                            <p>5 รายการล่าสุด</p>
                        </div>

                    </div>

                    <div class="table-responsive">
                        <table class="dashboard-table">

                            <thead>
                                <tr>
                                    <th>วันที่</th>
                                    <th>เวลาเข้า</th>
                                    <th>เวลาออก</th>
                                </tr>
                            </thead>

                            <tbody>

                                <?php if (empty($recentAttendance)): ?>

                                    <tr>
                                        <td colspan="3" class="table-empty">
                                            ยังไม่มีข้อมูลการลงเวลา
                                        </td>
                                    </tr>

                                <?php else: ?>

                                    <?php foreach ($recentAttendance as $row): ?>

                                        <tr>
                                            <td><?= h(thaiDate($row['attendance_date'])) ?></td>
                                            <td><?= h(displayTime($row['check_in_time'])) ?></td>
                                            <td><?= empty($row['check_out_time']) ? '<span class="muted">ยังไม่ออก</span>' : h(displayTime($row['check_out_time'])) ?></td>
                                        </tr>

                                    <?php endforeach; ?>

                                <?php endif; ?>

                            </tbody>

                        </table>
                    </div>

                </section>

                <!-- ประวัติการลาล่าสุด -->
                <section class="dashboard-section">

                    <div class="section-header">

                        <div>
                            <h2>การลาล่าสุด</h2>
                            <p>5 รายการล่าสุด</p>
                        </div>

                    </div>

                    <div class="table-responsive">
                        <table class="dashboard-table">

                            <thead>
                                <tr>
                                    <th>วันที่ลา</th>
                                    <th>ประเภทการลา</th>
                                    <th>เหตุผล</th>
                                    <th>สถานะ</th>
                                </tr>
                            </thead>

                            <tbody>

                                <?php if (empty($recentLeaves)): ?>

                                    <tr>
                                        <td colspan="4" class="table-empty">
                                            ยังไม่มีข้อมูลการลา
                                        </td>
                                    </tr>

                                <?php else: ?>

                                    <?php foreach ($recentLeaves as $row): ?>

                                        <tr>
                                            <td><?= h(thaiDate($row['leave_date'])) ?></td>
                                            <td><?= h($row['leave_type']) ?></td>
                                            <td class="cell-clip" title="<?= h($row['reason'] ?: '') ?>"><?= h($row['reason'] ?: '-') ?></td>
                                            <td><span class="tag <?= $row['leave_status'] === 'อนุมัติ' ? 'ok' : ($row['leave_status'] === 'ไม่อนุมัติ' ? 'no' : 'warn') ?>"><?= h($row['leave_status']) ?></span></td>
                                        </tr>

                                    <?php endforeach; ?>

                                <?php endif; ?>

                            </tbody>

                        </table>
                    </div>

                </section>

                </div>

            <?php endif; ?>

        </div>
    </main>

</div>

<script>
document.addEventListener('DOMContentLoaded', function () {

    const sidebar = document.querySelector('.sidebar');
    const menuButton = document.querySelector('.mobile-menu-btn');
    const overlay = document.querySelector('.sidebar-overlay');

    if (!sidebar || !menuButton || !overlay) {
        return;
    }

    function openSidebar() {
        sidebar.classList.add('open');
        overlay.classList.add('show');
        menuButton.setAttribute('aria-expanded', 'true');
    }

    function closeSidebar() {
        sidebar.classList.remove('open');
        overlay.classList.remove('show');
        menuButton.setAttribute('aria-expanded', 'false');
    }

    menuButton.addEventListener('click', function () {

        if (sidebar.classList.contains('open')) {
            closeSidebar();
        } else {
            openSidebar();
        }

    });

    overlay.addEventListener('click', closeSidebar);

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            closeSidebar();
        }
    });

    window.addEventListener('resize', function () {
        if (window.innerWidth > 850) {
            closeSidebar();
        }
    });

});
</script>

<?php if ($role !== 'Student'): ?>
<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    if (typeof Chart === 'undefined') return;
    Chart.defaults.font.family = "'Prompt', sans-serif";
    Chart.defaults.font.size = 12;
    Chart.defaults.color = '#6b7788';

    // แสดงตัวเลขบนแท่งกราฟ
    const valueLabels = {
        id: 'valueLabels',
        afterDatasetsDraw(chart) {
            if (chart.config.type !== 'bar' && chart.config.type !== 'line') return;
            const ctx = chart.ctx, horiz = chart.options.indexAxis === 'y', fmt = chart.data.datasets[0].fmt || (x => x);
            chart.getDatasetMeta(0).data.forEach(function (el, i) {
                const v = chart.data.datasets[0].data[i];
                if (!v) return;
                ctx.save();
                ctx.fillStyle = '#1f2937';
                ctx.font = "600 13px 'Prompt', sans-serif";
                if (horiz) { ctx.textAlign = 'left'; ctx.textBaseline = 'middle'; ctx.fillText(fmt(v), el.x + 10, el.y); }
                else { ctx.textAlign = 'center'; ctx.textBaseline = 'bottom'; ctx.fillText(fmt(v), el.x, el.y - 6); }
                ctx.restore();
            });
        }
    };

    // ----- แนวโน้มการเข้างาน -----
    const trend = <?= json_encode($chartTrend, JSON_UNESCAPED_UNICODE) ?>;
    const baseMax = Math.max(<?= (int) $stats['current_students'] ?>, 3);
    const trendEl = document.getElementById('trendChart');
    let trendChart = null;
    function drawTrend(days) {
        const labels = trend.labels.slice(-days), values = trend.values.slice(-days);
        if (trendChart) trendChart.destroy();
        trendChart = new Chart(trendEl, {
            type: 'line',
            data: { labels: labels, datasets: [{
                label: 'นักศึกษาที่เข้างาน (คน)', data: values,
                borderColor: '#3b5bdb', backgroundColor: 'rgba(59,91,219,.12)', borderWidth: 3,
                fill: true, tension: .35,
                pointRadius: 5, pointHoverRadius: 7, pointBackgroundColor: '#fff', pointBorderColor: '#3b5bdb', pointBorderWidth: 2.5
            }] },
            options: {
                responsive: true, maintainAspectRatio: false,
                layout: { padding: { top: 24, right: 14, left: 4 } },
                plugins: { legend: { display: false }, tooltip: { callbacks: { label: c => ' ' + c.parsed.y + ' คน' } } },
                scales: {
                    y: { beginAtZero: true, suggestedMax: baseMax, ticks: { precision: 0, stepSize: 1 }, grid: { color: '#eef0f4' }, border: { display: false } },
                    x: { offset: true, grid: { display: false }, border: { color: '#dfe3ea' }, ticks: { maxRotation: 0 } }
                }
            },
            plugins: [valueLabels]
        });
    }
    if (trendEl) {
        drawTrend(7);
    }

    // ----- สถานะการลา (โดนัท + ตัวเลขตรงกลาง) -----
    const leaveEl = document.getElementById('leaveChart');
    if (leaveEl) {
        const lv = <?= json_encode($leaveStatusCounts, JSON_UNESCAPED_UNICODE) ?>;
        const keys = Object.keys(lv), vals = Object.values(lv);
        const total = vals.reduce((a, b) => a + b, 0);
        const centerText = {
            id: 'centerText',
            afterDraw(chart) {
                const a = chart.chartArea, ctx = chart.ctx, x = (a.left + a.right) / 2, y = (a.top + a.bottom) / 2;
                ctx.save(); ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
                ctx.fillStyle = '#1f2937'; ctx.font = "600 30px 'Prompt', sans-serif"; ctx.fillText(total, x, y - 8);
                ctx.fillStyle = '#8a93a3'; ctx.font = "400 12px 'Prompt', sans-serif"; ctx.fillText('รายการทั้งหมด', x, y + 16);
                ctx.restore();
            }
        };
        new Chart(leaveEl, {
            type: 'doughnut',
            data: { labels: keys.map((k, i) => k + '  ' + vals[i]), datasets: [{ data: vals, backgroundColor: ['#f5a524', '#2f9e6b', '#e5484d'], borderColor: '#fff', borderWidth: 4, hoverOffset: 4 }] },
            options: {
                responsive: true, maintainAspectRatio: false, cutout: '70%',
                plugins: { legend: { position: 'bottom', labels: { usePointStyle: true, pointStyle: 'circle', padding: 16, boxWidth: 8 } },
                    tooltip: { callbacks: { label: c => ' ' + keys[c.dataIndex] + ': ' + c.parsed + ' รายการ' } } }
            },
            plugins: [centerText]
        });
    }

    // ----- นักศึกษาแยกตามแผนก/สถานะ -----
    const groupEl = document.getElementById('groupChart');
    if (groupEl) {
        const g = <?= json_encode($chartGroup, JSON_UNESCAPED_UNICODE) ?>;
        new Chart(groupEl, {
            type: 'bar',
            data: { labels: g.labels, datasets: [{ data: g.values, backgroundColor: '#4c6ef5', borderRadius: 8, maxBarThickness: 24, barPercentage: .7 }] },
            options: {
                indexAxis: 'y', responsive: true, maintainAspectRatio: false,
                layout: { padding: { right: 36 } },
                plugins: { legend: { display: false }, tooltip: { callbacks: { label: c => ' ' + c.parsed.x + ' คน' } } },
                scales: {
                    x: { beginAtZero: true, suggestedMax: Math.max(5, Math.max.apply(null, g.values) + 1), ticks: { precision: 0, stepSize: 1 }, grid: { color: '#eef0f4' }, border: { display: false } },
                    y: { grid: { display: false }, border: { display: false }, ticks: { color: '#374151', font: { size: 13 } } }
                }
            },
            plugins: [valueLabels]
        });
    }
    // ----- การเข้างานวันนี้ -----
    const todayEl = document.getElementById('todayChart');
    if (todayEl) {
        const present = <?= (int) $todayPresent ?>, expected = <?= (int) $stats['current_students'] ?>;
        const absent = Math.max(0, expected - present);
        new Chart(todayEl, {
            type: 'doughnut',
            data: { labels: ['เข้างานแล้ว  ' + present, 'ยังไม่เข้างาน  ' + absent], datasets: [{ data: [present, absent], backgroundColor: ['#2f9e6b', '#e3e7ee'], borderColor: '#fff', borderWidth: 4, hoverOffset: 4 }] },
            options: {
                responsive: true, maintainAspectRatio: false, cutout: '70%',
                plugins: { legend: { position: 'bottom', labels: { usePointStyle: true, pointStyle: 'circle', padding: 16, boxWidth: 8 } },
                    tooltip: { callbacks: { label: c => ' ' + c.parsed + ' คน' } } }
            },
            plugins: [{
                id: 'todayCenter',
                afterDraw(chart) {
                    const a = chart.chartArea, ctx = chart.ctx, x = (a.left + a.right) / 2, y = (a.top + a.bottom) / 2;
                    ctx.save(); ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
                    ctx.fillStyle = '#1f2937'; ctx.font = "600 30px 'Prompt', sans-serif"; ctx.fillText(present + '/' + expected, x, y - 8);
                    ctx.fillStyle = '#8a93a3'; ctx.font = "400 12px 'Prompt', sans-serif"; ctx.fillText('คนเข้างาน', x, y + 16);
                    ctx.restore();
                }
            }]
        });
    }
});
</script>
<?php endif; ?>

</body>
</html>