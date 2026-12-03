<?php
declare(strict_types=1);
session_start();
date_default_timezone_set('Asia/Bangkok');
require_once __DIR__ . '/db.php';

if (empty($_SESSION['user_id'])) { header('Location: index.php'); exit; }
$role = (string)($_SESSION['role'] ?? '');
if ($role !== 'Student') { http_response_code(403); exit('หน้านี้สำหรับนักศึกษาเท่านั้น'); }
if (!isset($pdo) || !$pdo instanceof PDO) { http_response_code(500); exit('ไม่สามารถเชื่อมต่อฐานข้อมูลได้'); }
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
$userId = (int)$_SESSION['user_id'];
$fullname = (string)($_SESSION['fullname'] ?? $_SESSION['username'] ?? 'นักศึกษา');

function ih($v): string { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function ihDate(?string $v): string {
    if (!$v) return '—';
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
    return $d ? $d->format('d/m/') . ((int)$d->format('Y') + 543) : '—';
}
function ihTime(?string $v): string {
    if (!$v) return '—';
    // รองรับทั้ง TIME (09:05:00) และ DATETIME/TIMESTAMP (2026-11-17 09:05:00)
    if (preg_match('/(\d{1,2}):(\d{2})(?::\d{2})?\s*$/', trim((string)$v), $m)) {
        return str_pad($m[1], 2, '0', STR_PAD_LEFT) . ':' . $m[2] . ' น.';
    }
    return '—';
}
// เวลาเริ่มงาน: เข้างานหลังเวลานี้ถือว่า "สาย" (แก้ได้ตามเกณฑ์ของหน่วยงาน)
const WORK_START_TIME = '08:30';
function ihLate(?string $v): ?bool {
    if (!$v || !preg_match('/(\d{1,2}):(\d{2})(?::(\d{2}))?\s*$/', trim((string)$v), $m)) return null;
    $secs = (int)$m[1] * 3600 + (int)$m[2] * 60 + (int)($m[3] ?? 0);
    [$h, $mi] = array_map('intval', explode(':', WORK_START_TIME));
    // สาย = เกินนาทีที่กำหนด (เช่น 08:30:59 ยังไม่ถือว่าสาย)
    return $secs >= ($h * 3600 + $mi * 60 + 60);
}
const IH_PER_PAGE = 50;
const IH_PAGE_KEYS = ['attendance' => 'pa', 'worklogs' => 'pw', 'leaves' => 'pl'];
function ihPageUrl(string $tab, array $pg, int $p): string {
    $q = ['tab' => $tab];
    $pg[$tab] = $p;
    foreach (IH_PAGE_KEYS as $t => $k) { if (($pg[$t] ?? 1) > 1) $q[$k] = $pg[$t]; }
    return 'internship_history.php?' . http_build_query($q);
}
function ihPager(string $tab, array $pg, int $pages, int $total, int $offset, int $shown): string {
    if ($pages <= 1) return '';
    $cur = $pg[$tab];
    $from = $offset + 1; $to = $offset + $shown;
    $h = '<div class="pager"><span class="pager-info">แสดง ' . number_format($from) . '–' . number_format($to) . ' จาก ' . number_format($total) . ' รายการ</span><nav class="pager-nav" aria-label="เลือกหน้า">';
    $link = static function(int $p, string $label, bool $active = false, bool $disabled = false) use ($tab, $pg): string {
        if ($disabled) return '<span class="pager-btn disabled">' . $label . '</span>';
        return '<a class="pager-btn' . ($active ? ' active' : '') . '" href="' . htmlspecialchars(ihPageUrl($tab, $pg, $p), ENT_QUOTES, 'UTF-8') . '"' . ($active ? ' aria-current="page"' : '') . '>' . $label . '</a>';
    };
    $h .= $link($cur - 1, '‹ ก่อนหน้า', false, $cur <= 1);
    $last = 0;
    for ($p = 1; $p <= $pages; $p++) {
        if ($p === 1 || $p === $pages || abs($p - $cur) <= 2) {
            if ($last && $p - $last > 1) $h .= '<span class="pager-dots">…</span>';
            $h .= $link($p, (string)$p, $p === $cur);
            $last = $p;
        }
    }
    $h .= $link($cur + 1, 'ถัดไป ›', false, $cur >= $pages);
    return $h . '</nav></div>';
}
function ihValidDate(string $v): bool {
    if ($v === '') return false;
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
    $e = DateTimeImmutable::getLastErrors();
    return $d !== false && $d->format('Y-m-d') === $v && ($e === false || ($e['warning_count'] === 0 && $e['error_count'] === 0));
}

try {
    $st = $pdo->prepare("SELECT u.fullname AS user_fullname, s.student_id, s.fullname, s.major, s.faculty, s.institution,
                                s.start_date, s.end_date, s.status, s.profile_image, d.department_name
                         FROM students s
                         INNER JOIN users u ON u.user_id = s.user_id
                         LEFT JOIN departments d ON d.department_id = s.department_id
                         WHERE s.user_id = :uid LIMIT 1");
    $st->execute(['uid' => $userId]);
    $student = $st->fetch(PDO::FETCH_ASSOC);
    if (!$student) { http_response_code(403); exit('ไม่พบข้อมูลนักศึกษาที่เชื่อมโยงกับบัญชีนี้'); }
    $studentId = (int)$student['student_id'];
    $fullname = (string)($student['fullname'] ?: $student['user_fullname'] ?: $fullname);
    $_SESSION['fullname'] = $fullname;
    $profileImage = $student['profile_image'] ?? '';
    $profilePath = $profileImage ? __DIR__ . '/' . ltrim((string)$profileImage, '/\\') : '';
    $hasProfile = $profileImage && is_file($profilePath);

    $tab = (string)($_GET['tab'] ?? 'attendance');
    if (!in_array($tab, ['attendance', 'worklogs', 'leaves'], true)) $tab = 'attendance';
    $params = ['sid' => $studentId];

    // หน้าปัจจุบันของแต่ละแท็บ (แท็บละ 50 รายการ)
    $pg = []; $pages = []; $totals = []; $offsets = [];
    $countSql = [
        'attendance' => 'SELECT COUNT(*) FROM attendance WHERE student_id = :sid',
        'worklogs'   => 'SELECT COUNT(*) FROM daily_logs WHERE student_id = :sid',
        'leaves'     => 'SELECT COUNT(*) FROM leave_records WHERE student_id = :sid',
    ];
    foreach (IH_PAGE_KEYS as $t => $k) {
        $c = $pdo->prepare($countSql[$t]); $c->execute($params);
        $totals[$t] = (int)$c->fetchColumn();
        $pages[$t] = max(1, (int)ceil($totals[$t] / IH_PER_PAGE));
        $pg[$t] = min($pages[$t], max(1, (int)($_GET[$k] ?? 1)));
        $offsets[$t] = ($pg[$t] - 1) * IH_PER_PAGE;
    }
    $lim = static fn(string $t): string => 'LIMIT ' . IH_PER_PAGE . ' OFFSET ' . (int)$offsets[$t];

    $attendanceStmt = $pdo->prepare("SELECT attendance_id, attendance_date, check_in_time, check_out_time
                                     FROM attendance WHERE student_id = :sid
                                     ORDER BY attendance_date DESC, attendance_id DESC " . $lim('attendance'));
    $attendanceStmt->execute($params); $attendanceRows = $attendanceStmt->fetchAll(PDO::FETCH_ASSOC);

    $logsStmt = $pdo->prepare("SELECT log_id, log_date, assigned_work, work_details, work_results, problems,
                                      lessons_learned, status
                               FROM daily_logs WHERE student_id = :sid
                               ORDER BY log_date DESC, log_id DESC " . $lim('worklogs'));
    $logsStmt->execute($params); $logRows = $logsStmt->fetchAll(PDO::FETCH_ASSOC);

    $leaveStmt = $pdo->prepare("SELECT leave_id, leave_date, leave_type, reason, leave_status,
                                       reviewed_at, review_note
                                FROM leave_records WHERE student_id = :sid
                                ORDER BY leave_date DESC, leave_id DESC " . $lim('leaves'));
    $leaveStmt->execute($params); $leaveRows = $leaveStmt->fetchAll(PDO::FETCH_ASSOC);

    $stats = [
        'attendance' => $totals['attendance'],
        'logs' => $totals['worklogs'],
        'leaves' => $totals['leaves'],
    ];
} catch (PDOException $e) {
    error_log('Internship history error: ' . $e->getMessage());
    http_response_code(500);
    exit('ไม่สามารถโหลดประวัติการฝึกงานได้ กรุณาตรวจสอบโครงสร้างฐานข้อมูล');
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>ประวัติการฝึกงาน</title>
<link rel="stylesheet" href="style.css?v=30">
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<style>
body{background:#f7f8fa;font-family:'Prompt',sans-serif}.history-page{--ink:#1f2937;--muted:#8a93a3;--line:#eceef2;width:100%;max-width:1500px;margin:0 auto;color:var(--ink);font-family:'Prompt',sans-serif}.history-page *{font-family:'Prompt',sans-serif;box-sizing:border-box}


.student-card,.panel,.stat-card{background:#fff;border:1px solid var(--line);border-radius:14px;box-shadow:0 1px 2px rgba(16,24,40,.04)}.student-card{padding:20px 24px;margin-bottom:20px;display:flex;justify-content:space-between;gap:20px;align-items:center}.student-info h2{font-size:17px;margin:0 0 8px;color:#24364d}.student-meta{display:flex;flex-wrap:wrap;gap:8px 20px;color:#788496;font-size:12px}.student-meta span{display:inline-flex;gap:5px}.student-status{padding:6px 12px;border-radius:30px;background:#e9f7f0;color:#238153;font-size:11px;white-space:nowrap}
.stats-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px;margin-bottom:20px}.stat-card{min-width:0;padding:20px 22px;display:flex;align-items:center;gap:15px}.stat-icon{width:48px;height:48px;flex:0 0 48px;display:grid;place-items:center;border-radius:12px;font-size:21px}.stat-icon.blue{color:#2877b9;background:#eaf3fc}.stat-icon.green{color:#2f9e6b;background:#e9f7f0}.stat-icon.orange{color:#c98216;background:#fdf3e3}.stat-icon.purple{color:#7950c5;background:#f1edff}.stat-label{display:block;color:var(--muted);font-size:12px}.stat-value{display:block;margin-top:2px;color:#1f2937;font-size:25px;font-weight:600;line-height:1.4}
.panel{padding:23px 25px;margin-bottom:20px}.panel-heading{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;margin-bottom:17px}.panel-heading h2{margin:0;color:#1f2937;font-size:16px;font-weight:600}.panel-heading p{margin:4px 0 0;color:var(--muted);font-size:12px}.count-pill{padding:5px 11px;border-radius:20px;color:#2877b9;background:#eaf3fc;font-size:11px;white-space:nowrap}
.filter-grid{display:grid;grid-template-columns:1fr 1fr auto auto;gap:12px;align-items:end}.form-group label{display:block;margin-bottom:7px;color:#34445a;font-size:12px;font-weight:500}.form-control{width:100%;min-height:43px;padding:10px 13px;border:1px solid #dce4ed;border-radius:9px;background:#fbfcfe;color:#26364a;font-size:12px;outline:none}.form-control:focus{border-color:#3978b8;box-shadow:0 0 0 3px rgba(57,120,184,.1)}.btn{min-height:40px;padding:9px 16px;border:0;border-radius:9px;display:inline-flex;align-items:center;justify-content:center;text-decoration:none;font-size:12px;font-weight:500;cursor:pointer}.btn-primary{color:#fff;background:linear-gradient(110deg,#174b7b,#2877b9);box-shadow:0 4px 10px rgba(35,100,157,.15)}.btn-light{color:#315778;background:#eaf3fc;border:1px solid #dce8f5}
.history-tabs{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:18px;padding:6px;background:#eaeff6;border:1px solid #dbe3ee;border-radius:14px}.history-tabs button{flex:1 1 0;min-width:170px;display:inline-flex;align-items:center;justify-content:center;gap:9px;padding:13px 18px;border:1px solid transparent;border-radius:10px;background:transparent;color:#5b6a7e;font:500 14px 'Prompt',sans-serif;cursor:pointer;transition:.15s}.history-tabs button:hover{color:#174b7b;background:#f6f9fd}.history-tabs button.active{color:#fff;background:#174b7b;border-color:#174b7b;font-weight:600;box-shadow:0 3px 10px rgba(23,75,123,.28)}.history-tabs .tab-count{padding:2px 9px;border-radius:20px;background:#fff;color:#526174;font-size:11px;font-weight:500}.history-tabs button.active .tab-count{background:rgba(255,255,255,.22);color:#fff}.tab-panel{display:none}.tab-panel.active{display:block}.table-wrap{width:100%;overflow-x:auto}.history-table{width:100%;min-width:760px;border-collapse:collapse}.history-table th{padding:12px 14px;text-align:left;white-space:nowrap;color:#25364c;background:#f1f4fb;font-size:12px;font-weight:600;border-bottom:2px solid #dbe2f3}.history-table th:first-child{border-radius:9px 0 0 0}.history-table th:last-child{border-radius:0 9px 0 0}.history-table td{padding:13px 14px;color:#4b5563;font-size:12px;border-bottom:1px solid #f0f2f5;vertical-align:top}.history-table tbody tr:hover{background:#fafbfc}.history-table tbody tr:last-child td{border-bottom:0}.main-text{color:#26364a;font-weight:500}.sub-text{display:block;margin-top:4px;color:#8a93a3;font-size:11px;white-space:normal}.badge{display:inline-flex;padding:5px 10px;border-radius:30px;font-size:10px;font-weight:500;white-space:nowrap}.badge.ok{color:#14743a;background:#e8f8ee}.badge.wait{color:#a15a08;background:#fff3dc}.badge.no{color:#b42318;background:#fff0f0}.badge.neutral{color:#526174;background:#eef1f5}.empty-state{padding:34px 12px!important;text-align:center;color:#9aa3b2!important}.section-anchor{scroll-margin-top:20px}.pager{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-top:16px;padding-top:14px;border-top:1px solid #eceef2}.pager-info{color:#8a93a3;font-size:12px}.pager-nav{display:flex;gap:6px;flex-wrap:wrap;align-items:center}.pager-btn{min-width:36px;height:36px;padding:0 12px;display:inline-flex;align-items:center;justify-content:center;border:1px solid #e1e4ea;border-radius:9px;background:#fff;color:#4b5563;font-size:13px;text-decoration:none;transition:.15s}.pager-btn:hover{background:#f4f8fc;border-color:#c9d6e6;color:#174b7b}.pager-btn.active{background:#174b7b;border-color:#174b7b;color:#fff;font-weight:600}.pager-btn.disabled{color:#c0c6d0;background:#f7f8fa;pointer-events:none}.pager-dots{color:#9aa3b2;padding:0 4px}.history-table.center-table th,.history-table.center-table td{text-align:center}.history-table.center-table th:first-child{border-radius:9px 0 0 0}
.mobile-menu-button{display:none;position:fixed;z-index:1100;top:14px;left:14px;width:42px;height:42px;border:0;border-radius:11px;color:#fff;background:#174b7b;box-shadow:0 4px 14px rgba(16,43,77,.2);font-size:20px}
@media(max-width:1100px){.stats-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}@media(max-width:900px){.main{margin-left:0;padding:76px 18px 25px}.mobile-menu-button{display:block}}@media(max-width:600px){.student-card{align-items:flex-start;flex-direction:column}.stats-grid{gap:10px}.stat-card{padding:15px 12px;gap:9px}.stat-icon{width:39px;height:39px;flex-basis:39px}.stat-value{font-size:21px}.panel{padding:18px 14px}.filter-grid{grid-template-columns:1fr 1fr}.filter-grid .btn{width:100%}}
/* ปุ่มค้นหา / ล้างค่า — แพทเทินเดียวกันทุกหน้า (ขนาด 96 x 42 px เท่ากัน) */
.filter-btn{box-sizing:border-box;width:96px;min-width:96px;height:42px;min-height:42px;padding:0;margin:0;border:1px solid #2877b9;border-radius:10px;background:#2877b9;color:#fff;font-family:'Prompt',sans-serif;font-size:14px;font-weight:500;line-height:1;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;white-space:nowrap;cursor:pointer;box-shadow:none;transform:none;transition:background .15s}
.filter-btn:hover{background:#1f6aa8;box-shadow:none;transform:none}
.filter-btn.filter-btn-reset{background:#fff;border-color:#e1e4ea;color:#4b5563}
.filter-btn.filter-btn-reset:hover{background:#f7f8fa}
.filter-grid .form-control{height:42px;min-height:42px}
.history-page .student-info{flex:1;min-width:0;width:100%}.history-page .student-info h2{font-size:20px;font-weight:600;margin:0 0 14px}.history-page .student-meta{display:flex;flex-wrap:nowrap;justify-content:space-between;align-items:flex-start;gap:12px 32px;width:100%}.history-page .meta-item{flex:0 1 auto}.history-page .meta-item{display:flex;flex-direction:column;gap:3px;padding:0;background:none;border:0;border-radius:0;min-width:0}.history-page .meta-item small{color:#6b7788;font-size:12px;font-weight:500}.history-page .meta-item strong{color:#1f2d40;font-size:15px;font-weight:600;line-height:1.4;overflow-wrap:anywhere}@media(max-width:1100px){.history-page .student-meta{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));justify-content:normal}}@media(max-width:600px){.history-page .student-meta{grid-template-columns:1fr}}
.history-page .student-card{position:relative}.history-page .student-status{position:absolute;top:20px;right:24px;margin:0}.history-page .student-info h2{padding-right:130px}
</style>
</head>
<body>
<div class="layout">
<?php include __DIR__ . '/sidebar.php'; ?>
<button class="mobile-menu-button" id="mobileMenuButton" type="button" aria-label="เปิดเมนู" aria-expanded="false">☰</button>
<main class="main"><div class="dashboard-content history-page">
<header class="dashboard-header"><div class="dashboard-heading"><h1>ประวัติการฝึกงาน</h1><p>ตรวจสอบประวัติการบันทึกเวลา การปฏิบัติงาน และการลาของคุณ</p></div>
<div class="dashboard-user"><div class="dashboard-user-icon"><?php if($hasProfile): ?><img src="<?= ih($profileImage) ?>" alt="รูปโปรไฟล์"><?php else: ?><?= ih(mb_substr($fullname,0,1,'UTF-8')) ?><?php endif; ?></div><div class="dashboard-user-info"><strong><?= ih($fullname) ?></strong><span>นักศึกษาฝึกงาน</span></div></div></header>
<section class="student-card"><div class="student-info"><h2><?= ih($fullname) ?></h2><div class="student-meta"><div class="meta-item"><small>หน่วยงาน</small><strong><?= ih($student['department_name'] ?: '—') ?></strong></div><div class="meta-item"><small>สาขา</small><strong><?= ih($student['major'] ?: '—') ?></strong></div><div class="meta-item"><small>สถานศึกษา</small><strong><?= ih($student['institution'] ?: '—') ?></strong></div><?php if(!empty($student['start_date']) || !empty($student['end_date'])): ?><div class="meta-item"><small>ระยะเวลาฝึกงาน</small><strong><?= ih(ihDate($student['start_date'])) ?> – <?= ih(ihDate($student['end_date'])) ?></strong></div><?php endif; ?></div></div><span class="student-status"><?= ih($student['status'] ?: 'ไม่ระบุสถานะ') ?></span></section>
<nav class="history-tabs" role="tablist" aria-label="เลือกประเภทประวัติ"><button type="button" role="tab" data-tab="attendance" class="<?= $tab === 'attendance' ? 'active' : '' ?>" aria-selected="<?= $tab === 'attendance' ? 'true' : 'false' ?>">บันทึกเวลาเข้า-ออก <span class="tab-count"><?= number_format($stats['attendance']) ?></span></button><button type="button" role="tab" data-tab="worklogs" class="<?= $tab === 'worklogs' ? 'active' : '' ?>" aria-selected="<?= $tab === 'worklogs' ? 'true' : 'false' ?>">บันทึกการปฏิบัติงาน <span class="tab-count"><?= number_format($stats['logs']) ?></span></button><button type="button" role="tab" data-tab="leaves" class="<?= $tab === 'leaves' ? 'active' : '' ?>" aria-selected="<?= $tab === 'leaves' ? 'true' : 'false' ?>">การลา <span class="tab-count"><?= number_format($stats['leaves']) ?></span></button></nav>
<section class="panel tab-panel<?= $tab === 'attendance' ? ' active' : '' ?>" id="attendance" role="tabpanel"><div class="panel-heading"><div><h2>ประวัติการบันทึกเวลาเข้า-ออก</h2><p>รายการลงเวลาทำงานของนักศึกษา</p></div><span class="count-pill"><?= number_format($totals['attendance']) ?> รายการ</span></div><div class="table-wrap"><table class="history-table center-table"><thead><tr><th>ลำดับ</th><th>วันที่</th><th>เวลาเข้างาน</th><th>เวลาออกงาน</th><th>สถานะการเข้างาน</th><th>สถานะการบันทึก</th></tr></thead><tbody>
<?php if(!$attendanceRows): ?><tr><td class="empty-state" colspan="6">ยังไม่มีประวัติการบันทึกเวลา</td></tr><?php else: foreach($attendanceRows as $i=>$r): ?><tr><td><?= $offsets['attendance']+$i+1 ?></td><td class="main-text"><?= ih(ihDate($r['attendance_date'])) ?></td><td><?= ih(ihTime($r['check_in_time'])) ?></td><td><?= ihTime($r['check_out_time']) ?></td><td><?php $late = ihLate($r['check_in_time'] ?? null); if ($late === null): ?><span class="badge neutral">—</span><?php elseif ($late): ?><span class="badge no">สาย</span><?php else: ?><span class="badge ok">ไม่สาย</span><?php endif; ?></td><td><span class="badge <?= empty($r['check_out_time'])?'wait':'ok' ?>"><?= empty($r['check_out_time'])?'ยังไม่บันทึกเวลาออก':'บันทึกครบแล้ว' ?></span></td></tr><?php endforeach; endif; ?>
</tbody></table></div><?= ihPager('attendance', $pg, $pages['attendance'], $totals['attendance'], $offsets['attendance'], count($attendanceRows)) ?></section>
<section class="panel tab-panel<?= $tab === 'worklogs' ? ' active' : '' ?>" id="worklogs" role="tabpanel"><div class="panel-heading"><div><h2>ประวัติการบันทึกการปฏิบัติงาน</h2><p>รายละเอียดงานและผลการปฏิบัติงานที่บันทึกไว้</p></div><span class="count-pill"><?= number_format($totals['worklogs']) ?> รายการ</span></div><div class="table-wrap"><table class="history-table"><thead><tr><th>ลำดับ</th><th>วันที่</th><th>งานที่ได้รับมอบหมาย</th><th>รายละเอียด / ผลการปฏิบัติงาน</th><th>สถานะ</th></tr></thead><tbody>
<?php if(!$logRows): ?><tr><td class="empty-state" colspan="5">ยังไม่มีประวัติการปฏิบัติงาน</td></tr><?php else: foreach($logRows as $i=>$r): $logStatus=(string)($r['status']??''); ?><tr><td><?= $offsets['worklogs']+$i+1 ?></td><td class="main-text"><?= ih(ihDate($r['log_date'])) ?></td><td><?= ih($r['assigned_work'] ?: '—') ?></td><td><?= ih($r['work_details'] ?: '—') ?><?php if(!empty($r['work_results'])): ?><span class="sub-text">ผลการปฏิบัติงาน: <?= ih($r['work_results']) ?></span><?php endif; ?><?php if(!empty($r['problems'])): ?><span class="sub-text">ปัญหา: <?= ih($r['problems']) ?></span><?php endif; ?><?php if(!empty($r['lessons_learned'])): ?><span class="sub-text">สิ่งที่ได้เรียนรู้: <?= ih($r['lessons_learned']) ?></span><?php endif; ?></td><td><span class="badge <?= $logStatus==='ตรวจสอบแล้ว'?'ok':($logStatus==='รอตรวจสอบ'?'wait':'neutral') ?>"><?= ih($logStatus ?: 'ไม่ระบุ') ?></span></td></tr><?php endforeach; endif; ?>
</tbody></table></div><?= ihPager('worklogs', $pg, $pages['worklogs'], $totals['worklogs'], $offsets['worklogs'], count($logRows)) ?></section>
<section class="panel tab-panel<?= $tab === 'leaves' ? ' active' : '' ?>" id="leaves" role="tabpanel"><div class="panel-heading"><div><h2>ประวัติการลา</h2><p>รายการคำขอลาและผลการพิจารณา</p></div><span class="count-pill"><?= number_format($totals['leaves']) ?> รายการ</span></div><div class="table-wrap"><table class="history-table"><thead><tr><th>ลำดับ</th><th>วันที่ลา</th><th>ประเภท</th><th>เหตุผล</th><th>สถานะ</th><th>หมายเหตุผู้พิจารณา</th></tr></thead><tbody>
<?php if(!$leaveRows): ?><tr><td class="empty-state" colspan="6">ยังไม่มีประวัติการลา</td></tr><?php else: foreach($leaveRows as $i=>$r): $leaveStatus=(string)$r['leave_status']; $badgeClass=$leaveStatus==='อนุมัติ'?'ok':($leaveStatus==='ไม่อนุมัติ'?'no':'wait'); ?><tr><td><?= $offsets['leaves']+$i+1 ?></td><td class="main-text"><?= ih(ihDate($r['leave_date'])) ?></td><td><?= ih($r['leave_type']) ?></td><td><?= nl2br(ih($r['reason'])) ?></td><td><span class="badge <?= $badgeClass ?>"><?= ih($leaveStatus) ?></span><?php if(!empty($r['reviewed_at'])): ?><span class="sub-text">พิจารณาเมื่อ <?= ih($r['reviewed_at']) ?></span><?php endif; ?></td><td><?= $r['review_note']!==null && $r['review_note']!==''?nl2br(ih($r['review_note'])):'—' ?></td></tr><?php endforeach; endif; ?>
</tbody></table></div><?= ihPager('leaves', $pg, $pages['leaves'], $totals['leaves'], $offsets['leaves'], count($leaveRows)) ?></section>
</div></main></div>
<script>
(function(){const b=document.getElementById('mobileMenuButton'),s=document.querySelector('.sidebar');let o=document.querySelector('.sidebar-overlay');if(!b||!s)return;if(!o){o=document.createElement('div');o.className='sidebar-overlay';document.body.appendChild(o)}function close(){s.classList.remove('open');o.classList.remove('show');b.setAttribute('aria-expanded','false')}function open(){s.classList.add('open');o.classList.add('show');b.setAttribute('aria-expanded','true')}b.addEventListener('click',()=>s.classList.contains('open')?close():open());o.addEventListener('click',close)})();
</script>
<script>
(function(){const tabs=document.querySelectorAll('.history-tabs button');function show(id){tabs.forEach(t=>{const on=t.dataset.tab===id;t.classList.toggle('active',on);t.setAttribute('aria-selected',on?'true':'false')});document.querySelectorAll('.tab-panel').forEach(p=>p.classList.toggle('active',p.id===id));const u=new URL(location.href);u.searchParams.set('tab',id);history.replaceState(null,'',u)}tabs.forEach(t=>t.addEventListener('click',()=>show(t.dataset.tab)))})();
</script>
</body></html>