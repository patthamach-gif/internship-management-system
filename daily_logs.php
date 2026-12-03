<?php
declare(strict_types=1);

/*
 * daily_logs.php — บันทึกการปฏิบัติงาน
 *  - Student : บันทึกงานรายวัน (วันละ 1 รายการ), แก้ไขได้ถ้ายัง "รอตรวจสอบ", ดูประวัติ
 *  - Admin   : ดูรายการ, กรอง, แก้ไขบันทึก และใส่ความเห็นได้
 *  - Staff   : ดูรายการและรายละเอียด (อ่านอย่างเดียว) เฉพาะนักศึกษาในแผนกตนเอง
 *
 * รูปภาพ (ไม่บังคับ): ต้องสร้างตาราง daily_log_images ก่อน (ดูไฟล์ daily_log_images.sql)
 * ถ้ายังไม่มีตาราง หน้านี้ยังใช้งานได้ตามปกติ แต่จะซ่อนส่วนแนบรูป
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/db.php';

if (empty($_SESSION['user_id']) || !in_array($_SESSION['role'] ?? '', ['Admin', 'Staff', 'Student'], true)) {
    header('Location: index.php');
    exit;
}

date_default_timezone_set('Asia/Bangkok');

const WL_PENDING   = 'รอตรวจสอบ';
const WL_DONE      = 'ตรวจสอบแล้ว';
const WL_MAX_IMAGES = 3;
const WL_MAX_BYTES  = 5 * 1024 * 1024;
const WL_MAX_TEXT   = 3000;
const WL_UPLOAD_REL = 'uploads/worklogs';

$role   = (string) $_SESSION['role'];
$userId = (int) $_SESSION['user_id'];
$today  = date('Y-m-d');

// เจ้าหน้าที่ (Staff): ดูได้อย่างเดียว เฉพาะนักศึกษาในแผนกตนเอง (ไม่แก้ไข/ไม่ใส่ความเห็น)
$isStaff = ($role === 'Staff');
$staffDeptId = 0;
if ($isStaff) {
    $role = 'Admin';
    $deptSt = $pdo->prepare('SELECT department_id FROM users WHERE user_id = :uid LIMIT 1');
    $deptSt->execute(['uid' => $userId]);
    $staffDeptId = (int) $deptSt->fetchColumn();
}

if (empty($_SESSION['worklog_csrf'])) {
    $_SESSION['worklog_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['worklog_csrf'];

// เฉพาะผู้ดูแลระบบ (Admin) เท่านั้นที่แก้ไขบันทึกและใส่ความเห็นได้
$canManage = ($role === 'Admin' && !$isStaff);

/* ---------- ข้อมูลผู้ใช้มุมขวาบน (เหมือนหน้าอื่น) ---------- */
$headerName  = $_SESSION['fullname'] ?? $_SESSION['username'] ?? 'ผู้ใช้งาน';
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
        $headerName  = $hRow['fullname'] ?: $headerName;
        $headerImage = $hRow['profile_image'] ?? null;
    }
} catch (Throwable $e) {
}
$headerImagePath    = !empty($headerImage) ? __DIR__ . '/' . ltrim((string) $headerImage, '/\\') : '';
$hasHeaderImage     = !empty($headerImage) && is_file($headerImagePath);
$headerImageVersion = $hasHeaderImage ? filemtime($headerImagePath) : 0;

/* ---------- helpers ---------- */
function wl_h($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function wl_flash(string $type, string $message): void
{
    $_SESSION['worklog_flash'] = ['type' => $type, 'message' => $message];
}

function wl_date(?string $date): string
{
    if (!$date) {
        return '—';
    }
    $t = strtotime($date);
    return $t ? date('d/m/', $t) . ((int) date('Y', $t) + 543) : '—';
}

function wl_valid_date($v): string
{
    $v = (string) $v;
    $d = DateTime::createFromFormat('Y-m-d', $v);
    return ($d && $d->format('Y-m-d') === $v) ? $v : '';
}

function wl_text($v): ?string
{
    $v = trim((string) $v);
    return $v === '' ? null : $v;
}

function wl_filters(array $src, string $role): array
{
    $tab = (string) ($src['status'] ?? 'all');
    if (!in_array($tab, ['all', 'pending', 'done'], true)) {
        $tab = 'all';
    }
    $month = (string) ($src['month'] ?? '');
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
        $month = '';
    }
    return [
        'tab'   => $tab,
        'q'     => mb_substr(trim((string) ($src['q'] ?? '')), 0, 100, 'UTF-8'),
        'from'  => wl_valid_date($src['from'] ?? ''),
        'to'    => wl_valid_date($src['to'] ?? ''),
        'month' => $month,
        'department' => max(0, (int) ($src['department'] ?? 0)),
    ];
}

function wl_url(array $f, array $extra = []): string
{
    $p = [
        'status' => $f['tab'],
        'q'      => $f['q'],
        'from'   => $f['from'],
        'to'     => $f['to'],
        'month'  => $f['month'],
        'department' => $f['department'],
    ];
    $p = array_filter(array_merge($p, $extra), static fn($v) => $v !== '' && $v !== null);
    return 'daily_logs.php' . ($p ? '?' . http_build_query($p) : '');
}

function wl_like(string $q): string
{
    return '%' . addcslashes($q, '%_\\') . '%';
}

function wl_collect_uploads(): array
{
    $out = [];
    if (empty($_FILES['images']) || !is_array($_FILES['images']['name'])) {
        return $out;
    }
    foreach ($_FILES['images']['name'] as $i => $n) {
        $err = (int) $_FILES['images']['error'][$i];
        if ($err === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $out[] = [
            'tmp'   => (string) $_FILES['images']['tmp_name'][$i],
            'size'  => (int) $_FILES['images']['size'][$i],
            'error' => $err,
        ];
    }
    return $out;
}

function wl_store_image(array $f): string
{
    if ($f['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException(
            in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? 'ไฟล์รูปมีขนาดใหญ่เกินที่เซิร์ฟเวอร์กำหนด'
                : 'อัปโหลดรูปภาพไม่สำเร็จ กรุณาลองใหม่อีกครั้ง'
        );
    }
    if ($f['size'] > WL_MAX_BYTES) {
        throw new RuntimeException('รูปภาพแต่ละรูปต้องมีขนาดไม่เกิน 5 MB');
    }
    if (!is_uploaded_file($f['tmp'])) {
        throw new RuntimeException('ไฟล์อัปโหลดไม่ถูกต้อง');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp']);
    $ext  = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
    if ($ext === null || @getimagesize($f['tmp']) === false) {
        throw new RuntimeException('รองรับเฉพาะไฟล์รูป JPG, PNG และ WebP');
    }
    $absDir = __DIR__ . '/' . WL_UPLOAD_REL;
    if (!is_dir($absDir) && !mkdir($absDir, 0755, true) && !is_dir($absDir)) {
        throw new RuntimeException('ไม่สามารถสร้างโฟลเดอร์เก็บรูปภาพได้');
    }
    $guard = $absDir . '/.htaccess';
    if (!is_file($guard)) {
        @file_put_contents($guard, "<FilesMatch \"\\.(php|phtml|phar)$\">\nRequire all denied\n</FilesMatch>\n");
    }
    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp'], $absDir . '/' . $name)) {
        throw new RuntimeException('ไม่สามารถบันทึกไฟล์รูปภาพได้');
    }
    return WL_UPLOAD_REL . '/' . $name;
}

function wl_unlink_rel(string $rel): void
{
    if (strpos($rel, WL_UPLOAD_REL . '/') === 0 && strpos($rel, '..') === false) {
        $abs = __DIR__ . '/' . $rel;
        if (is_file($abs)) {
            @unlink($abs);
        }
    }
}

function wl_load_detail(PDO $pdo, int $logId, ?int $studentId, bool $withImages): ?array
{
    $sql = "
        SELECT dl.*, s.fullname AS student_name, d.department_name
        FROM daily_logs dl
        INNER JOIN students s ON s.student_id = dl.student_id
        LEFT JOIN departments d ON d.department_id = s.department_id
        WHERE dl.log_id = :id" . ($studentId !== null ? " AND dl.student_id = :sid" : "") . "
        LIMIT 1";
    $st = $pdo->prepare($sql);
    $params = ['id' => $logId];
    if ($studentId !== null) {
        $params['sid'] = $studentId;
    }
    $st->execute($params);
    $log = $st->fetch(PDO::FETCH_ASSOC);
    if (!$log) {
        return null;
    }
    $log['images'] = [];
    if ($withImages) {
        $st = $pdo->prepare("SELECT image_id, file_path FROM daily_log_images WHERE log_id = :id ORDER BY image_id");
        $st->execute(['id' => $logId]);
        $log['images'] = $st->fetchAll(PDO::FETCH_ASSOC);
    }
    $st = $pdo->prepare("
        SELECT lr.comment, lr.reviewed_at, u.fullname AS admin_name
        FROM log_reviews lr
        LEFT JOIN users u ON u.user_id = lr.admin_id
        WHERE lr.log_id = :id
        ORDER BY lr.review_id DESC
    ");
    $st->execute(['id' => $logId]);
    $log['reviews'] = $st->fetchAll(PDO::FETCH_ASSOC);
    return $log;
}

/* ---------- ตรวจว่ามีตารางรูปภาพหรือยัง ---------- */
$imagesEnabled = false;
try {
    $imagesEnabled = (bool) $pdo->query("SHOW TABLES LIKE 'daily_log_images'")->fetchColumn();
} catch (Throwable $e) {
}

/* ---------- ข้อมูลนักศึกษา (เฉพาะ Student) ---------- */
$studentProfile = null;
$studentId      = null;
if ($role === 'Student') {
    $st = $pdo->prepare("
        SELECT s.student_id, s.fullname, s.status, d.department_name
        FROM students s
        LEFT JOIN departments d ON d.department_id = s.department_id
        WHERE s.user_id = :uid
        LIMIT 1
    ");
    $st->execute(['uid' => $userId]);
    $studentProfile = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    $studentId = $studentProfile ? (int) $studentProfile['student_id'] : null;
}

$formError = '';
$old       = [];
$postedLog = 0;

/* =====================================================================
 *  POST
 * ===================================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrfToken, (string) ($_POST['csrf_token'] ?? ''))) {
        wl_flash('error', 'คำขอไม่ถูกต้อง กรุณาโหลดหน้าใหม่แล้วลองอีกครั้ง');
        header('Location: daily_logs.php');
        exit;
    }
    $action = (string) ($_POST['action'] ?? '');

    /* ----- นักศึกษา: บันทึก/แก้ไข ----- */
    if ($role === 'Student' && $studentId !== null && $action === 'save') {
        $postedLog = (int) ($_POST['log_id'] ?? 0);
        $old = [
            'log_date'        => trim((string) ($_POST['log_date'] ?? '')),
            'assigned_work'   => trim((string) ($_POST['assigned_work'] ?? '')),
            'work_details'    => trim((string) ($_POST['work_details'] ?? '')),
            'work_results'    => trim((string) ($_POST['work_results'] ?? '')),
            'problems'        => trim((string) ($_POST['problems'] ?? '')),
            'lessons_learned' => trim((string) ($_POST['lessons_learned'] ?? '')),
        ];
        $uploads  = $imagesEnabled ? wl_collect_uploads() : [];
        $newPaths = [];
        $oldPaths = [];

        try {
            foreach ($old as $v) {
                if (mb_strlen($v, 'UTF-8') > WL_MAX_TEXT) {
                    throw new RuntimeException('ข้อความแต่ละช่องต้องไม่เกิน ' . number_format(WL_MAX_TEXT) . ' ตัวอักษร');
                }
            }
            if ($old['assigned_work'] === '' || $old['work_details'] === '') {
                throw new RuntimeException('กรุณากรอกงานที่ได้รับมอบหมายและรายละเอียดการปฏิบัติงาน');
            }
            $logDate = $postedLog > 0 ? '' : wl_valid_date($old['log_date']);
            if ($postedLog === 0) {
                if ($logDate === '') {
                    throw new RuntimeException('กรุณาเลือกวันที่ต้องการบันทึก');
                }
                if ($logDate > $today) {
                    throw new RuntimeException('ไม่สามารถบันทึกวันที่ในอนาคตได้');
                }
            }
            if (count($uploads) > WL_MAX_IMAGES) {
                throw new RuntimeException('แนบรูปได้สูงสุด ' . WL_MAX_IMAGES . ' รูป');
            }

            $pdo->beginTransaction();

            if ($postedLog > 0) {
                $st = $pdo->prepare("SELECT log_id, status FROM daily_logs WHERE log_id = :id AND student_id = :sid FOR UPDATE");
                $st->execute(['id' => $postedLog, 'sid' => $studentId]);
                $row = $st->fetch(PDO::FETCH_ASSOC);
                if (!$row) {
                    throw new RuntimeException('ไม่พบบันทึกที่ต้องการแก้ไข');
                }
                if ($row['status'] !== WL_PENDING) {
                    throw new RuntimeException('บันทึกนี้ได้รับการตรวจสอบแล้ว ไม่สามารถแก้ไขได้');
                }
                $logId = $postedLog;
                $pdo->prepare("
                    UPDATE daily_logs
                    SET assigned_work = :a, work_details = :d, work_results = :r, problems = :p, lessons_learned = :l
                    WHERE log_id = :id AND student_id = :sid
                ")->execute([
                    'a' => $old['assigned_work'], 'd' => $old['work_details'],
                    'r' => wl_text($old['work_results']), 'p' => wl_text($old['problems']),
                    'l' => wl_text($old['lessons_learned']), 'id' => $logId, 'sid' => $studentId,
                ]);
            } else {
                if ($studentProfile['status'] !== 'กำลังฝึกงาน') {
                    throw new RuntimeException('สถานะการฝึกงานของคุณไม่อนุญาตให้บันทึกงาน');
                }
                $pdo->prepare("
                    INSERT INTO daily_logs (student_id, log_date, assigned_work, work_details, work_results, problems, lessons_learned)
                    VALUES (:sid, :dt, :a, :d, :r, :p, :l)
                ")->execute([
                    'sid' => $studentId, 'dt' => $logDate,
                    'a' => $old['assigned_work'], 'd' => $old['work_details'],
                    'r' => wl_text($old['work_results']), 'p' => wl_text($old['problems']),
                    'l' => wl_text($old['lessons_learned']),
                ]);
                $logId = (int) $pdo->lastInsertId();
            }

            if ($imagesEnabled) {
                $remove = array_values(array_filter(array_map('intval', (array) ($_POST['remove_images'] ?? []))));
                $st = $pdo->prepare("SELECT image_id, file_path FROM daily_log_images WHERE log_id = :id");
                $st->execute(['id' => $logId]);
                $existing = $st->fetchAll(PDO::FETCH_ASSOC);
                $keep = 0;
                foreach ($existing as $img) {
                    if (in_array((int) $img['image_id'], $remove, true)) {
                        $pdo->prepare("DELETE FROM daily_log_images WHERE image_id = :iid AND log_id = :id")
                            ->execute(['iid' => $img['image_id'], 'id' => $logId]);
                        $oldPaths[] = (string) $img['file_path'];
                    } else {
                        $keep++;
                    }
                }
                if ($keep + count($uploads) > WL_MAX_IMAGES) {
                    throw new RuntimeException('แนบรูปได้สูงสุด ' . WL_MAX_IMAGES . ' รูปต่อบันทึก');
                }
                foreach ($uploads as $f) {
                    $path = wl_store_image($f);
                    $newPaths[] = $path;
                    $pdo->prepare("INSERT INTO daily_log_images (log_id, file_path) VALUES (:id, :p)")
                        ->execute(['id' => $logId, 'p' => $path]);
                }
            }

            $pdo->commit();
            foreach ($oldPaths as $p) {
                wl_unlink_rel($p);
            }
            wl_flash('success', $postedLog > 0 ? 'แก้ไขบันทึกการปฏิบัติงานเรียบร้อยแล้ว' : 'บันทึกการปฏิบัติงานเรียบร้อยแล้ว');
            header('Location: daily_logs.php');
            exit;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            foreach ($newPaths as $p) {
                wl_unlink_rel($p);
            }
            if ($e instanceof RuntimeException) {
                $formError = $e->getMessage();
            } elseif ($e instanceof PDOException && (string) $e->getCode() === '23000') {
                $formError = 'วันที่เลือกมีบันทึกอยู่แล้ว กรุณาเลือกวันอื่น หรือใช้ปุ่มแก้ไขบันทึกเดิม';
            } else {
                $formError = 'เกิดข้อผิดพลาดในการบันทึกข้อมูล กรุณาลองใหม่อีกครั้ง';
            }
        }
    }

    /* ----- ผู้ดูแลระบบ: แก้ไขบันทึก / ใส่ความเห็น ----- */
    if ($canManage && in_array($action, ['admin_save', 'admin_comment'], true)) {
        $targetId = (int) ($_POST['log_id'] ?? 0);
        $backUrl  = 'daily_logs.php?view=' . $targetId . ($action === 'admin_save' ? '&mode=edit' : '');
        try {
            $st = $pdo->prepare("SELECT log_id, status FROM daily_logs WHERE log_id = :id");
            $st->execute(['id' => $targetId]);
            if (!$st->fetch(PDO::FETCH_ASSOC)) {
                throw new RuntimeException('ไม่พบบันทึกการปฏิบัติงานที่ต้องการ');
            }

            if ($action === 'admin_save') {
                $v = [
                    'assigned_work'   => trim((string) ($_POST['assigned_work'] ?? '')),
                    'work_details'    => trim((string) ($_POST['work_details'] ?? '')),
                    'work_results'    => trim((string) ($_POST['work_results'] ?? '')),
                    'problems'        => trim((string) ($_POST['problems'] ?? '')),
                    'lessons_learned' => trim((string) ($_POST['lessons_learned'] ?? '')),
                ];
                foreach ($v as $text) {
                    if (mb_strlen($text, 'UTF-8') > WL_MAX_TEXT) {
                        throw new RuntimeException('ข้อความแต่ละช่องต้องไม่เกิน ' . number_format(WL_MAX_TEXT) . ' ตัวอักษร');
                    }
                }
                if ($v['assigned_work'] === '' || $v['work_details'] === '') {
                    throw new RuntimeException('กรุณากรอกงานที่ได้รับมอบหมายและรายละเอียดการปฏิบัติงาน');
                }
                $newDate = wl_valid_date($_POST['log_date'] ?? '');
                if ($newDate === '') {
                    throw new RuntimeException('กรุณาเลือกวันที่ปฏิบัติงานให้ถูกต้อง');
                }
                if ($newDate > $today) {
                    throw new RuntimeException('ไม่สามารถกำหนดวันที่ในอนาคตได้');
                }
                $newStatus = (string) ($_POST['status'] ?? '');
                if (!in_array($newStatus, [WL_PENDING, WL_DONE], true)) {
                    throw new RuntimeException('สถานะไม่ถูกต้อง');
                }
                $pdo->prepare("
                    UPDATE daily_logs
                    SET log_date = :dt, assigned_work = :a, work_details = :d, work_results = :r,
                        problems = :p, lessons_learned = :l, status = :s
                    WHERE log_id = :id
                ")->execute([
                    'dt' => $newDate, 'a' => $v['assigned_work'], 'd' => $v['work_details'],
                    'r' => wl_text($v['work_results']), 'p' => wl_text($v['problems']),
                    'l' => wl_text($v['lessons_learned']), 's' => $newStatus, 'id' => $targetId,
                ]);
                wl_flash('success', 'บันทึกการแก้ไขเรียบร้อยแล้ว');
                $pgBack  = (int) ($_GET['page'] ?? 1);
                $backUrl = wl_url(wl_filters($_GET, $role), ['page' => $pgBack > 1 ? $pgBack : null]);
            } else {
                $comment = trim((string) ($_POST['comment'] ?? ''));
                if ($comment === '') {
                    throw new RuntimeException('กรุณาพิมพ์ความเห็น');
                }
                if (mb_strlen($comment, 'UTF-8') > WL_MAX_TEXT) {
                    throw new RuntimeException('ความเห็นต้องไม่เกิน ' . number_format(WL_MAX_TEXT) . ' ตัวอักษร');
                }
                $pdo->beginTransaction();
                $pdo->prepare("
                    INSERT INTO log_reviews (log_id, admin_id, comment, reviewed_at)
                    VALUES (:id, :admin, :c, :t)
                ")->execute([
                    'id' => $targetId, 'admin' => $userId, 'c' => $comment, 't' => date('Y-m-d H:i:s'),
                ]);
                if (!empty($_POST['mark_done'])) {
                    $pdo->prepare("UPDATE daily_logs SET status = :s WHERE log_id = :id")
                        ->execute(['s' => WL_DONE, 'id' => $targetId]);
                }
                $pdo->commit();
                wl_flash('success', 'บันทึกความเห็นเรียบร้อยแล้ว');
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof RuntimeException) {
                wl_flash('error', $e->getMessage());
            } elseif ($e instanceof PDOException && (string) $e->getCode() === '23000') {
                wl_flash('error', 'นักศึกษาคนนี้มีบันทึกในวันที่เลือกอยู่แล้ว กรุณาเลือกวันอื่น');
            } else {
                error_log('Worklog admin action error: ' . $e->getMessage());
                wl_flash('error', 'เกิดข้อผิดพลาดในการบันทึกข้อมูล กรุณาลองใหม่อีกครั้ง');
            }
        }
        header('Location: ' . $backUrl);
        exit;
    }
}

$flash = $_SESSION['worklog_flash'] ?? null;
unset($_SESSION['worklog_flash']);

/* =====================================================================
 *  GET: รายการ / รายละเอียด
 * ===================================================================== */
$f       = wl_filters($_GET, $role);
$departmentOptions = [];
if ($role === 'Admin') {
    if ($isStaff) {
        $deptList = $pdo->prepare('SELECT department_id, department_name FROM departments WHERE department_id = :dept ORDER BY department_name');
        $deptList->execute(['dept' => $staffDeptId]);
    } else {
        $deptList = $pdo->query('SELECT department_id, department_name FROM departments ORDER BY department_name');
    }
    $departmentOptions = $deptList->fetchAll(PDO::FETCH_ASSOC);
}
$viewId  = (int) ($_GET['view'] ?? 0);
$editMode = $canManage && (($_GET['mode'] ?? '') === 'edit');
$editId  = (int) ($_GET['edit'] ?? 0);
$scopeSid = $role === 'Student' ? $studentId : null;

// ----- นับตามสถานะ (ไม่ขึ้นกับตัวกรองอื่น) -----
$counts = ['all' => 0, 'pending' => 0, 'done' => 0];
if ($role === 'Admin') {
    if ($isStaff) {
        $sql = "SELECT dl.status, COUNT(*) FROM daily_logs dl INNER JOIN students s ON s.student_id = dl.student_id WHERE s.department_id = :dept GROUP BY dl.status";
        $st  = $pdo->prepare($sql);
        $st->execute(['dept' => $staffDeptId]);
    } else {
        $sql = "SELECT status, COUNT(*) FROM daily_logs" . ($scopeSid !== null ? " WHERE student_id = :sid" : "") . " GROUP BY status";
        $st  = $pdo->prepare($sql);
        $st->execute($scopeSid !== null ? ['sid' => $scopeSid] : []);
    }
    foreach ($st->fetchAll(PDO::FETCH_NUM) as [$s, $c]) {
        $counts[$s === WL_PENDING ? 'pending' : 'done'] += (int) $c;
        $counts['all'] += (int) $c;
    }
}

// ----- รายการ -----
$rows = [];
$totalRows = 0;
$perPage = 50;
$page = 1;
$totalPages = 1;
$offset = 0;

if ($role === 'Admin') {
    $where = [];
    $params = [];
    if ($isStaff) {
        $where[] = 's.department_id = :staff_dept';
        $params['staff_dept'] = $staffDeptId;
    }
    if ($scopeSid !== null) {
        $where[] = 'dl.student_id = :sid';
        $params['sid'] = $scopeSid;
    }
    if ($f['tab'] !== 'all') {
        $where[] = 'dl.status = :st';
        $params['st'] = $f['tab'] === 'pending' ? WL_PENDING : WL_DONE;
    }
    if ($f['q'] !== '') {
        if ($role === 'Admin') {
            $where[] = "(s.fullname LIKE :q1 ESCAPE '\\\\' OR dl.assigned_work LIKE :q2 ESCAPE '\\\\')";
            $params['q1'] = wl_like($f['q']);
            $params['q2'] = wl_like($f['q']);
        } else {
            $where[] = "dl.assigned_work LIKE :q1 ESCAPE '\\\\'";
            $params['q1'] = wl_like($f['q']);
        }
    }
    if ($role === 'Admin' && $f['department'] > 0) {
        $where[] = 's.department_id = :filter_dept';
        $params['filter_dept'] = $f['department'];
    }
    // เลือกกรองวันที่ได้อิสระ: ตั้งแต่วันที่อย่างเดียว หรือถึงวันที่อย่างเดียวก็ได้
    if ($role === 'Admin' && $f['from'] !== '') {
        $where[] = 'dl.log_date >= :df';
        $params['df'] = $f['from'];
    }
    if ($role === 'Admin' && $f['to'] !== '') {
        $where[] = 'dl.log_date <= :dt';
        $params['dt'] = $f['to'];
    }
    if ($role === 'Student' && $f['month'] !== '') {
        $where[] = "DATE_FORMAT(dl.log_date, '%Y-%m') = :mo";
        $params['mo'] = $f['month'];
    }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    $from = "FROM daily_logs dl
             INNER JOIN students s ON s.student_id = dl.student_id
             LEFT JOIN departments d ON d.department_id = s.department_id";

    $st = $pdo->prepare("SELECT COUNT(*) $from $whereSql");
    $st->execute($params);
    $totalRows  = (int) $st->fetchColumn();
    $totalPages = max(1, (int) ceil($totalRows / $perPage));
    $page       = min(max(1, (int) ($_GET['page'] ?? 1)), $totalPages);
    $offset     = ($page - 1) * $perPage;

    $imgCount = $imagesEnabled
        ? "(SELECT COUNT(*) FROM daily_log_images i WHERE i.log_id = dl.log_id)"
        : "0";
    $st = $pdo->prepare("
        SELECT dl.log_id, dl.log_date, dl.assigned_work, dl.work_details, dl.work_results, dl.status,
               s.fullname AS student_name, d.department_name,
               $imgCount AS image_count
        $from
        $whereSql
        ORDER BY dl.log_date DESC, dl.log_id DESC
        LIMIT " . (int) $perPage . " OFFSET " . (int) $offset);
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
}

// ----- รายละเอียด -----
$detail = null;
if ($viewId > 0 && ($role === 'Admin' || $studentId !== null)) {
    $detail = wl_load_detail($pdo, $viewId, $scopeSid, $imagesEnabled);
    if ($detail && $isStaff) {
        // เจ้าหน้าที่เปิดดูได้เฉพาะบันทึกของนักศึกษาในแผนกตนเอง
        $chk = $pdo->prepare('SELECT COUNT(*) FROM daily_logs dl INNER JOIN students s ON s.student_id = dl.student_id WHERE dl.log_id = :id AND s.department_id = :dept');
        $chk->execute(['id' => $viewId, 'dept' => $staffDeptId]);
        if ((int) $chk->fetchColumn() === 0) {
            $detail = null;
        }
    }
}

// ----- ฟอร์มนักศึกษา: โหมดสร้าง / แก้ไข -----
$todayLog = null;
$editLog  = null;
if ($studentId !== null) {
    $st = $pdo->prepare("SELECT log_id, status FROM daily_logs WHERE student_id = :sid AND log_date = :d LIMIT 1");
    $st->execute(['sid' => $studentId, 'd' => $today]);
    $todayLog = $st->fetch(PDO::FETCH_ASSOC) ?: null;

    $wantEdit = $postedLog > 0 ? $postedLog : $editId;
    if ($wantEdit > 0) {
        $cand = wl_load_detail($pdo, $wantEdit, $studentId, $imagesEnabled);
        if ($cand && $cand['status'] === WL_PENDING) {
            $editLog = $cand;
        }
    }
}
$formValues = $old ?: ($editLog ? [
    'log_date'        => (string) $editLog['log_date'],
    'assigned_work'   => (string) $editLog['assigned_work'],
    'work_details'    => (string) $editLog['work_details'],
    'work_results'    => (string) ($editLog['work_results'] ?? ''),
    'problems'        => (string) ($editLog['problems'] ?? ''),
    'lessons_learned' => (string) ($editLog['lessons_learned'] ?? ''),
] : [
    'log_date' => $todayLog ? '' : $today,
    'assigned_work' => '', 'work_details' => '', 'work_results' => '', 'problems' => '', 'lessons_learned' => ''
]);

// เปิดฟอร์มให้เลือกวันที่ย้อนหลังได้ แม้จะบันทึกงานของวันนี้ไปแล้ว
$showForm = (bool) $studentProfile;
$pageQuery = static fn(int $p): string => wl_url($f, ['page' => $p > 1 ? $p : null]);

/* ---------- ส่วนแสดงรายละเอียด (ใช้ร่วมกัน) ---------- */
function wl_render_detail(array $log, string $role, array $f, string $csrfToken, bool $canManage = false, bool $editMode = false, string $today = ''): void
{
    $isPending = $log['status'] === WL_PENDING;
    $viewUrl   = wl_url($f, ['view' => (int) $log['log_id']]);
    $curPage   = max(1, (int) ($_GET['page'] ?? 1));
    $closeUrl  = wl_url($f, ['page' => $curPage > 1 ? $curPage : null]); // ปิดหน้าต่างทั้งหมด กลับไปหน้ารายการ
    ?>
    <div class="wl-detail-head">
        <div>
            <div class="wl-detail-title" id="detailTitle"><?= wl_h($editMode ? 'แก้ไขบันทึกการปฏิบัติงาน' : $log['assigned_work']) ?></div>
            <div class="wl-sub">
                <?php if ($role === 'Admin'): ?><?= wl_h($log['student_name']) ?> · <?php endif; ?>
                <?= wl_h(wl_date($log['log_date'])) ?>
            </div>
        </div>
        <span class="wl-badge <?= $isPending ? 'wa' : 'ok' ?>"><?= wl_h($log['status']) ?></span>
    </div>

    <?php if ($editMode): ?>
    <form method="post" class="wl-edit-form">
        <input type="hidden" name="csrf_token" value="<?= wl_h($csrfToken) ?>">
        <input type="hidden" name="action" value="admin_save">
        <input type="hidden" name="log_id" value="<?= (int) $log['log_id'] ?>">
        <div class="wl-grid-date">
            <div class="wl-field">
                <label for="ed_date">วันที่ปฏิบัติงาน</label>
                <input id="ed_date" name="log_date" type="date" required max="<?= wl_h($today) ?>" value="<?= wl_h($log['log_date']) ?>">
            </div>
            <div class="wl-field">
                <label for="ed_assigned">งานที่ได้รับมอบหมาย</label>
                <input id="ed_assigned" name="assigned_work" required maxlength="<?= WL_MAX_TEXT ?>" value="<?= wl_h($log['assigned_work']) ?>">
            </div>
        </div>
        <div class="wl-field" style="margin-bottom:16px">
            <label for="ed_details">รายละเอียดการปฏิบัติงาน</label>
            <textarea id="ed_details" name="work_details" required maxlength="<?= WL_MAX_TEXT ?>"><?= wl_h($log['work_details']) ?></textarea>
        </div>
        <div class="wl-grid-2">
            <div class="wl-field">
                <label for="ed_results">ผลการปฏิบัติงาน</label>
                <textarea id="ed_results" name="work_results" maxlength="<?= WL_MAX_TEXT ?>"><?= wl_h($log['work_results'] ?? '') ?></textarea>
            </div>
            <div class="wl-field">
                <label for="ed_problems">ปัญหาและอุปสรรค</label>
                <textarea id="ed_problems" name="problems" maxlength="<?= WL_MAX_TEXT ?>"><?= wl_h($log['problems'] ?? '') ?></textarea>
            </div>
        </div>
        <div class="wl-grid-2">
            <div class="wl-field">
                <label for="ed_lessons">สิ่งที่ได้เรียนรู้</label>
                <textarea id="ed_lessons" name="lessons_learned" maxlength="<?= WL_MAX_TEXT ?>"><?= wl_h($log['lessons_learned'] ?? '') ?></textarea>
            </div>
            <div class="wl-field">
                <label for="ed_status">สถานะ</label>
                <select id="ed_status" name="status">
                    <option value="<?= wl_h(WL_PENDING) ?>" <?= $isPending ? 'selected' : '' ?>><?= wl_h(WL_PENDING) ?></option>
                    <option value="<?= wl_h(WL_DONE) ?>" <?= !$isPending ? 'selected' : '' ?>><?= wl_h(WL_DONE) ?></option>
                </select>
            </div>
        </div>
        <div class="wl-actions">
            <a class="wl-btn wl-btn-o" href="<?= wl_h($closeUrl) ?>">ยกเลิก</a>
            <button class="wl-btn" type="submit">บันทึกการแก้ไข</button>
        </div>
    </form>
    <?php
        return;
    endif;

    foreach ([
        'work_details'    => 'รายละเอียดการปฏิบัติงาน',
        'work_results'    => 'ผลการปฏิบัติงาน',
        'problems'        => 'ปัญหาและอุปสรรค',
        'lessons_learned' => 'สิ่งที่ได้เรียนรู้',
    ] as $key => $label): if (trim((string) ($log[$key] ?? '')) === '') continue; ?>
        <div class="wl-read">
            <div class="wl-read-label"><?= wl_h($label) ?></div>
            <div class="wl-read-text"><?= nl2br(wl_h($log[$key])) ?></div>
        </div>
    <?php endforeach; ?>

    <?php if (!empty($log['images'])): ?>
        <div class="wl-read">
            <div class="wl-read-label">รูปที่แนบ (<?= count($log['images']) ?>)</div>
            <div class="wl-thumbs">
                <?php foreach ($log['images'] as $img): ?>
                    <a href="<?= wl_h($img['file_path']) ?>" target="_blank" rel="noopener">
                        <img src="<?= wl_h($img['file_path']) ?>" alt="รูปที่แนบกับบันทึกงาน" loading="lazy">
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($canManage): ?>
        <div class="wl-actions">
            <a class="wl-btn wl-btn-o" href="<?= wl_h(wl_url($f, ['view' => (int) $log['log_id'], 'mode' => 'edit'])) ?>">แก้ไขบันทึก</a>
        </div>
    <?php endif; ?>

    <?php if ($role === 'Student' && $isPending): ?>
        <a class="wl-btn wl-btn-o wl-btn-block" href="daily_logs.php?edit=<?= (int) $log['log_id'] ?>#form">แก้ไขบันทึกนี้</a>
    <?php endif; ?>
    <?php
}
?>
<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>บันทึกการปฏิบัติงาน</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="style.css?v=31">
<style>
body{background:#f7f8fa}
.worklog-page{
  --ink:#1f2937;--ink-2:#4b5563;--ink-3:#6b7280;
  --line:#eceef2;--line-2:#f2f4f7;--bg:#f7f8fa;--surface:#fff;
  --accent:#2877b9;--accent-hover:#1f6aa8;--accent-soft:#eaf3fc;
  --ok:#2f9e6b;--warn:#d9922b;--bad:#d1453b;--idle:#b7bdc8;
  width:100%;min-width:0}
.wl-card,.wl-alert{font-family:'Prompt',sans-serif;color:var(--ink);font-size:14px;line-height:1.6;font-variant-numeric:tabular-nums}
.wl-card{background:var(--surface);border:1px solid var(--line);border-radius:14px;box-shadow:0 1px 2px rgba(16,24,40,.04);padding:24px 26px;margin-bottom:20px;min-width:0}
.wl-title{font-size:16px;font-weight:600;margin:0}
.wl-head{display:flex;justify-content:space-between;align-items:baseline;gap:12px;flex-wrap:wrap;margin-bottom:18px}
.wl-note{font-size:13px;color:var(--ink-3)}
.wl-count-pill{padding:5px 12px;border-radius:20px;color:#2877b9;background:#eaf3fc;font-size:14px;font-weight:500;white-space:nowrap}
.wl-count-pill b{font-weight:700;font-size:15px}
.wl-sub{font-size:12.5px;color:var(--ink-3);margin-top:2px}
.wl-muted{color:var(--ink-3)}
.wl-name{font-weight:500}

/* alert */
.wl-alert{padding:12px 16px;border-radius:10px;margin-bottom:18px;font-size:13.5px;border:1px solid transparent}
.wl-alert.success{background:#f0faf5;color:#1f7a50;border-color:#d5efe2}
.wl-alert.error{background:#fef4f3;color:#b23a31;border-color:#f6d9d6}

/* tabs */
.wl-tabs{display:flex;gap:28px;border-bottom:1px solid var(--line);margin-bottom:18px;overflow-x:auto;scrollbar-width:none}
.wl-tabs::-webkit-scrollbar{display:none}
.wl-tab{font-family:'Prompt',sans-serif;font-size:14px;color:var(--ink-2);padding:12px 0;margin-bottom:-1px;border-bottom:2px solid transparent;text-decoration:none;white-space:nowrap}
.wl-tab span{margin-left:4px;color:var(--ink-3)}
.wl-tab.on{color:var(--accent);border-bottom-color:var(--accent);font-weight:500}

/* form */
.wl-field label{display:block;font-size:12.5px;font-weight:500;color:var(--ink-3);margin:0 0 6px}
.wl-field label em{color:var(--bad);font-style:normal}
.wl-field input,.wl-field select,.wl-field textarea{width:100%;box-sizing:border-box;border:1px solid #e1e4ea;border-radius:10px;padding:0 12px;height:42px;font-family:'Prompt',sans-serif;font-size:14px;color:var(--ink);background:#fff;transition:border-color .15s,box-shadow .15s}
.wl-field textarea{height:auto;min-height:96px;padding:10px 12px;resize:vertical;line-height:1.6}
.wl-field input[readonly]{background:var(--bg);color:var(--ink-2)}
.wl-field input:focus,.wl-field select:focus,.wl-field textarea:focus{outline:0;border-color:var(--accent);box-shadow:0 0 0 3px rgba(40,119,185,.12)}
.wl-grid-2{display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:16px}
.wl-grid-date{display:grid;grid-template-columns:200px 1fr;gap:16px;margin-bottom:16px}
.wl-btn{height:42px;padding:0 22px;border:1px solid var(--accent);border-radius:10px;font-family:'Prompt',sans-serif;font-size:14px;font-weight:500;cursor:pointer;background:var(--accent);color:#fff;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;white-space:nowrap;transition:background .15s}
.wl-btn:hover{background:var(--accent-hover)}
.wl-btn-o{background:#fff;border-color:#e1e4ea;color:var(--ink-2)}
.wl-btn-o:hover{background:var(--bg)}
.wl-btn-block{width:100%;margin-top:14px}
.wl-actions{display:flex;justify-content:flex-end;gap:12px;margin-top:20px}

/* upload */
.wl-drop{border:1px dashed #cdd3df;border-radius:10px;padding:14px 16px;background:#fafbfc;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
.wl-drop input[type=file]{display:none}
.wl-previews,.wl-thumbs{display:flex;gap:10px;flex-wrap:wrap;margin-top:12px}
.wl-previews:empty{display:none}
.wl-thumbs{margin-top:6px}
.wl-thumbs img,.wl-previews img{width:96px;height:96px;object-fit:cover;border-radius:10px;border:1px solid var(--line);display:block}
.wl-existing{display:flex;gap:10px;flex-wrap:wrap;margin-top:12px}
.wl-existing label{display:block;font-size:12.5px;color:var(--ink-2);text-align:center;margin:0;font-weight:400}
.wl-existing label img{width:96px;height:96px;object-fit:cover;border-radius:10px;border:1px solid var(--line);display:block;margin-bottom:6px}

/* filter */
.wl-filter{display:grid;grid-template-columns:minmax(220px,2fr) minmax(150px,1.2fr) minmax(145px,1fr) minmax(145px,1fr) auto auto;gap:12px;align-items:end;margin-bottom:20px}
.wl-filter.student{grid-template-columns:2fr 1fr auto auto}
.wl-date-hint{grid-column:1/-1;margin-top:-4px;font-size:12px;color:var(--ink-3)}

/* table */
.wl-table-wrap{overflow-x:auto}
.wl-table{width:100%;border-collapse:collapse;font-size:14px}
.wl-table th{background:#f1f4fb;color:var(--ink);font-weight:600;text-align:center;padding:13px 16px;white-space:nowrap;border-bottom:2px solid #dbe2f3}
.wl-table th:first-child{border-top-left-radius:10px}
.wl-table th:last-child{border-top-right-radius:10px}
.wl-table td{padding:16px;border-bottom:1px solid var(--line-2);vertical-align:middle}
.wl-table tr:last-child td{border-bottom:0}
.wl-table tr.sel td{background:var(--accent-soft)}
.wl-link{color:var(--accent);text-decoration:none;font-size:13.5px;margin-right:14px;display:inline-block;padding:4px 0}
.wl-link:hover{text-decoration:underline}
/* ปุ่มจัดการแบบไอคอน */
.wl-act-group{display:flex;justify-content:center;gap:8px;white-space:nowrap}
.wl-act{width:38px;height:38px;border:1px solid transparent;border-radius:10px;display:inline-flex;align-items:center;justify-content:center;cursor:pointer;text-decoration:none;transition:.2s}
.wl-act svg{width:18px;height:18px;fill:none;stroke:currentColor;stroke-width:2.1;stroke-linecap:round;stroke-linejoin:round}
.wl-act-view{background:#eaf3fc;color:#2877b9;border-color:#d9e1ff}
.wl-act-view:hover{background:#2877b9;color:#fff}
.wl-act-edit{background:linear-gradient(135deg,#ff9f1c,#f07a0a);color:#fff;box-shadow:0 3px 8px rgba(240,122,10,.38)}
.wl-act-edit:hover{background:linear-gradient(135deg,#f58f0c,#d96a00);transform:translateY(-1px);box-shadow:0 5px 12px rgba(240,122,10,.5)}
.wl-badge{display:inline-flex;align-items:center;gap:8px;font-size:13.5px;white-space:nowrap}
.wl-badge::before{content:"";width:7px;height:7px;border-radius:50%;background:var(--idle);flex:0 0 7px}
.wl-badge.ok::before{background:var(--ok)}
.wl-badge.wa::before{background:var(--warn)}
.wl-img-count{font-size:13px;white-space:nowrap}
.wl-empty{text-align:center!important;color:var(--ink-3);padding:40px!important}

/* pager */
.wl-pager{display:flex;justify-content:space-between;align-items:center;gap:10px;margin-top:18px;padding-top:16px;border-top:1px solid var(--line-2);font-size:13px;color:var(--ink-3);flex-wrap:wrap}
.wl-pager-nav{display:flex;align-items:center;gap:10px}
.wl-pager a,.wl-pager span.b{display:inline-flex;align-items:center;height:36px;padding:0 14px;border-radius:8px;border:1px solid #e1e4ea;color:var(--ink-2);text-decoration:none;background:#fff;font-size:13px}
.wl-pager span.b{opacity:.45}

/* detail */
.wl-split{display:grid;grid-template-columns:minmax(0,1.7fr) minmax(320px,1fr);gap:20px;align-items:start}
.wl-split .wl-card{margin-bottom:0}
#detail{scroll-margin-top:16px}
.wl-detail-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:16px}
.wl-detail-title{font-size:15.5px;font-weight:600;line-height:1.5;word-break:break-word}
.wl-read{margin-bottom:16px}
.wl-read-label{font-size:12.5px;font-weight:500;color:var(--ink-3);margin-bottom:4px}
.wl-read-text{font-size:14px;color:var(--ink-2);word-break:break-word}
.wl-review{padding:10px 12px;background:var(--bg);border-radius:10px;margin-top:6px}
.wl-review-form{border-top:1px solid var(--line-2);padding-top:16px;margin-top:6px}
.wl-check{display:flex;align-items:flex-start;gap:9px;margin-top:12px;font-size:13px;color:var(--ink-2);cursor:pointer}
.wl-check input{margin-top:3px;width:16px;height:16px;flex:0 0 16px;accent-color:var(--accent)}
.wl-actions-split{justify-content:space-between}
.wl-edit-form .wl-actions{margin-top:6px}
.wl-hint{font-size:13.5px;color:var(--ink-3);text-align:center;padding:24px 8px}
.wl-today-note{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}

/* modal (แอดมิน) */
.wl-modal{position:fixed;inset:0;z-index:1000;display:flex;align-items:center;justify-content:center;padding:20px;font-family:'Prompt',sans-serif;font-size:14px;line-height:1.6;color:var(--ink)}
.wl-modal-bg{position:absolute;inset:0;background:rgba(17,24,39,.45)}
.wl-modal-box{position:relative;background:#fff;border-radius:14px;box-shadow:0 10px 40px rgba(16,24,40,.25);width:100%;max-width:640px;max-height:calc(100vh - 40px);max-height:calc(100dvh - 40px);overflow-y:auto;padding:24px 26px;box-sizing:border-box;font-variant-numeric:tabular-nums}
.wl-close{position:absolute;top:12px;right:12px;width:40px;height:40px;display:flex;align-items:center;justify-content:center;border-radius:10px;color:var(--ink-3);text-decoration:none;font-size:26px;line-height:1}
.wl-close:hover{background:var(--bg)}
.wl-modal-box .wl-detail-head{padding-right:40px}

/* ===== Tablet / iPad ===== */
@media(max-width:1100px){
  .wl-split{grid-template-columns:1fr}
  .wl-split .wl-card+.wl-card{margin-top:20px}
  .wl-hint-card{display:none}
  .wl-filter{grid-template-columns:repeat(2,minmax(0,1fr))}
  .wl-filter .wl-field.wide{grid-column:1/-1}
  .wl-filter .wl-date-hint{grid-column:1/-1}
  .wl-filter .wl-btn{width:100%}
  .wl-field input,.wl-field select{height:46px}
  .wl-btn{height:46px}
}
/* ===== Mobile ===== */
@media(max-width:700px){
  .wl-card{padding:18px 14px}
  .wl-modal{padding:0;align-items:flex-end}
  .wl-modal-box{max-width:none;border-radius:16px 16px 0 0;max-height:92vh;max-height:92dvh;padding:20px 16px}
  .wl-grid-2,.wl-grid-date{grid-template-columns:1fr}
  .wl-filter,.wl-filter.student{grid-template-columns:1fr 1fr}
  .wl-actions{flex-direction:column-reverse}
  .wl-actions .wl-btn{width:100%}
  .wl-table-wrap{overflow:visible}
  .wl-table thead{display:none}
  .wl-table,.wl-table tbody,.wl-table tr,.wl-table td{display:block;width:100%;box-sizing:border-box}
  .wl-table tr{border:1px solid var(--line);border-radius:12px;padding:12px 14px;margin-bottom:12px}
  .wl-table tr.sel{background:var(--accent-soft)}
  .wl-table td{padding:5px 0;border:0}
  .wl-table tr.sel td{background:none}
  .wl-table td[data-label]::before{content:attr(data-label);display:block;font-size:12px;color:var(--ink-3)}
  .wl-link{padding:10px 0;margin-right:20px}
  .wl-thumbs img,.wl-previews img,.wl-existing label img{width:84px;height:84px}
}
/* ปุ่มค้นหา / ล้างค่า — แพทเทินเดียวกันทุกหน้า (ขนาด 96 x 42 px เท่ากัน) */
.filter-btn{box-sizing:border-box;width:96px;min-width:96px;height:42px;min-height:42px;padding:0;margin:0;border:1px solid #2877b9;border-radius:10px;background:#2877b9;color:#fff;font-family:'Prompt',sans-serif;font-size:14px;font-weight:500;line-height:1;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;white-space:nowrap;cursor:pointer;box-shadow:none;transform:none;transition:background .15s}
.filter-btn:hover{background:#1f6aa8;box-shadow:none;transform:none}
.filter-btn.filter-btn-reset{background:#fff;border-color:#e1e4ea;color:#4b5563}
.filter-btn.filter-btn-reset:hover{background:#f7f8fa}
/* จัดข้อความทุกคอลัมน์ในตาราง (หัวตารางและข้อมูล) ให้อยู่กึ่งกลาง — เฉพาะจอกว้าง เพราะมือถือแสดงเป็นการ์ด */
@media(min-width:701px){.wl-table th,.wl-table td{text-align:center}}
/* หน้าต่างรายละเอียด: พื้นหลังเบลอ + กระชับให้พอดีหน้าจอ */
.wl-modal-bg{background:rgba(15,30,50,.5);-webkit-backdrop-filter:blur(2px);backdrop-filter:blur(2px)}
.wl-modal-box{border-radius:16px;box-shadow:0 24px 60px rgba(16,24,40,.28)}
@media(min-width:701px){
.wl-modal-box{padding:18px 24px 20px}
.wl-modal-box .wl-detail-head{margin-bottom:10px}
.wl-modal-box .wl-read{margin-bottom:9px}
.wl-modal-box .wl-read-label{margin-bottom:2px}
.wl-modal-box .wl-review{padding:8px 12px;margin-top:4px}
.wl-modal-box .wl-review-form{padding-top:12px;margin-top:4px}
.wl-modal-box .wl-review-form .wl-field textarea{min-height:56px;height:56px;resize:none}
.wl-modal-box .wl-edit-form .wl-field textarea{min-height:64px}
.wl-modal-box .wl-check{margin-top:8px}
.wl-modal-box .wl-actions{margin-top:14px}
.wl-modal-box .wl-edit-form .wl-actions{margin-top:4px}
.wl-modal-box .wl-grid-2,.wl-modal-box .wl-grid-date{margin-bottom:12px;gap:12px}
}
/* ปุ่มในหน้าต่าง: แพทเทินสีเดียวกับทั้งระบบ (บันทึก = เขียว, ยกเลิก/รอง = เทา) */
.wl-modal-box .wl-actions .wl-btn:not(.wl-btn-o){background:#16834a;border-color:#16834a;color:#fff;box-shadow:0 3px 8px rgba(22,131,74,.28)}
.wl-modal-box .wl-actions .wl-btn:not(.wl-btn-o):hover{background:#126c3d;border-color:#126c3d}
.wl-modal-box .wl-actions .wl-btn.wl-btn-o{background:#e5e7eb;border-color:#e5e7eb;color:#4b5563}
.wl-modal-box .wl-actions .wl-btn.wl-btn-o:hover{background:#d1d5db;border-color:#d1d5db}
@media(min-width:701px){.wl-modal-box .wl-actions .wl-btn{height:38px;min-width:96px;padding:0 20px}}
</style>
</head>
<body>
<?php include __DIR__ . '/sidebar.php'; ?>
<main class="main">
<div class="dashboard-content worklog-page">

    <header class="dashboard-header">
        <div class="dashboard-heading">
            <h1>บันทึกการปฏิบัติงาน</h1>
            <p><?= $role === 'Admin'
                ? ($isStaff ? 'ดูบันทึกการปฏิบัติงานของนักศึกษาในแผนกของคุณ' : 'ตรวจสอบ แก้ไข และให้ความเห็นต่อบันทึกการปฏิบัติงานของนักศึกษาฝึกงาน')
                : 'บันทึกงานที่ทำในแต่ละวัน และติดตามผลการตรวจสอบ' ?></p>
        </div>
        <div class="dashboard-user">
            <div class="dashboard-user-icon">
                <?php if ($hasHeaderImage): ?>
                    <img src="<?= wl_h($headerImage) ?>?v=<?= wl_h($headerImageVersion) ?>" alt="รูปโปรไฟล์">
                <?php else: ?>
                    <?= wl_h(mb_substr((string) $headerName, 0, 1, 'UTF-8')) ?>
                <?php endif; ?>
            </div>
            <div class="dashboard-user-info">
                <strong><?= wl_h($headerName) ?></strong>
                <span><?= $isStaff ? 'เจ้าหน้าที่' : ($role === 'Admin' ? 'ผู้ดูแลระบบ' : 'นักศึกษาฝึกงาน') ?></span>
            </div>
        </div>
    </header>

<?php if ($flash): $__tt = $flash['type']; $__ms = $__tt === 'success' ? 5000 : 7000; ?>
<div class="app-toast-wrap" aria-live="polite">
    <div class="app-toast <?= $__tt ?>" role="<?= $__tt === 'success' ? 'status' : 'alert' ?>" data-ms="<?= $__ms ?>">
        <div class="app-toast-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><?php if ($__tt === 'success'): ?><path d="M5 12.5l4.5 4.5L19 7.5"/><?php else: ?><path d="M12 8v5"/><path d="M12 16.5v.01"/><circle cx="12" cy="12" r="9"/><?php endif; ?></svg></div>
        <div class="app-toast-text"><?= wl_h($flash['message']) ?></div>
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

<?php if ($role === 'Student'): ?>

    <?php if (!$studentProfile): ?>
        <section class="wl-card">
            <h2 class="wl-title">ไม่พบข้อมูลนักศึกษา</h2>
            <p class="wl-note">บัญชีนี้ยังไม่มีข้อมูลที่เชื่อมโยงในตาราง students กรุณาติดต่อผู้ดูแลระบบ</p>
        </section>
    <?php else: ?>

        <?php if ($formError): ?><div class="wl-alert error"><?= wl_h($formError) ?></div><?php endif; ?>

        <?php if ($showForm): ?>
        <section class="wl-card" id="form">
            <div class="wl-head">
                <h2 class="wl-title"><?= $editLog ? 'แก้ไขบันทึกการปฏิบัติงาน' : 'บันทึกงานวันนี้' ?></h2>
            </div>
            <form method="post" enctype="multipart/form-data" id="logForm">
                <input type="hidden" name="csrf_token" value="<?= wl_h($csrfToken) ?>">
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="log_id" value="<?= $editLog ? (int) $editLog['log_id'] : 0 ?>">

                <div class="wl-grid-date">
                    <div class="wl-field">
                        <label for="log_date">วันที่ปฏิบัติงาน <em>*</em></label>
                        <input id="log_date" name="log_date" type="date" required max="<?= wl_h($today) ?>"
                               value="<?= wl_h($formValues['log_date'] ?? '') ?>" <?= $editLog ? 'readonly' : '' ?>>
                    </div>
                    <div class="wl-field">
                        <label for="assigned_work">งานที่ได้รับมอบหมาย <em>*</em></label>
                        <input id="assigned_work" name="assigned_work" required maxlength="<?= WL_MAX_TEXT ?>"
                               value="<?= wl_h($formValues['assigned_work']) ?>" placeholder="เช่น ติดตั้งโปรแกรมเครื่องคอมพิวเตอร์ห้องธุรการ">
                    </div>
                </div>

                <div class="wl-grid-2">
                    <div class="wl-field">
                        <label for="work_details">รายละเอียดการปฏิบัติงาน <em>*</em></label>
                        <textarea id="work_details" name="work_details" required maxlength="<?= WL_MAX_TEXT ?>" placeholder="ทำอะไร ที่ไหน กับใคร อย่างไร"><?= wl_h($formValues['work_details']) ?></textarea>
                    </div>
                    <div class="wl-field">
                        <label for="work_results">ผลการปฏิบัติงาน (ไม่บังคับ)</label>
                        <textarea id="work_results" name="work_results" maxlength="<?= WL_MAX_TEXT ?>" placeholder="ผลที่ได้จากงานนี้"><?= wl_h($formValues['work_results']) ?></textarea>
                    </div>
                </div>

                <div class="wl-grid-2">
                    <div class="wl-field">
                        <label for="problems">ปัญหาและอุปสรรค (ไม่บังคับ)</label>
                        <textarea id="problems" name="problems" maxlength="<?= WL_MAX_TEXT ?>" placeholder="ถ้ามี"><?= wl_h($formValues['problems']) ?></textarea>
                    </div>
                    <div class="wl-field">
                        <label for="lessons_learned">สิ่งที่ได้เรียนรู้ (ไม่บังคับ)</label>
                        <textarea id="lessons_learned" name="lessons_learned" maxlength="<?= WL_MAX_TEXT ?>" placeholder="ถ้ามี"><?= wl_h($formValues['lessons_learned']) ?></textarea>
                    </div>
                </div>

                <?php if ($imagesEnabled): ?>
                <div class="wl-field">
                    <label>แนบรูปภาพ (ไม่บังคับ)</label>
                    <?php if ($editLog && $editLog['images']): ?>
                        <div class="wl-existing">
                            <?php foreach ($editLog['images'] as $img): ?>
                                <label>
                                    <img src="<?= wl_h($img['file_path']) ?>" alt="รูปที่แนบไว้เดิม">
                                    <input type="checkbox" name="remove_images[]" value="<?= (int) $img['image_id'] ?>"> ลบรูปนี้
                                </label>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <div class="wl-drop" style="margin-top:10px">
                        <span class="wl-note">JPG, PNG, WebP ไม่เกิน 5 MB ต่อรูป · รวมไม่เกิน <?= WL_MAX_IMAGES ?> รูป</span>
                        <label class="wl-btn wl-btn-o" for="images" style="margin:0;color:var(--ink-2);font-size:14px">เลือกรูปภาพ</label>
                        <input type="file" id="images" name="images[]" accept="image/jpeg,image/png,image/webp" multiple>
                    </div>
                    <div class="wl-previews" id="previews"></div>
                </div>
                <?php endif; ?>

                <div class="wl-actions">
                    <?php if ($editLog): ?><a class="wl-btn wl-btn-o" href="daily_logs.php">ยกเลิก</a><?php endif; ?>
                    <button class="wl-btn" type="submit"><?= $editLog ? 'บันทึกการแก้ไข' : 'บันทึกงาน' ?></button>
                </div>
            </form>
        </section>
        <?php elseif ($todayLog): ?>
        <section class="wl-card">
            <div class="wl-today-note">
                <div>
                    <h2 class="wl-title">วันนี้คุณบันทึกงานแล้ว</h2>
                    <div class="wl-note">สถานะ: <?= wl_h($todayLog['status']) ?></div>
                </div>
                <?php if ($todayLog['status'] === WL_PENDING): ?>
                    <a class="wl-btn" href="daily_logs.php?edit=<?= (int) $todayLog['log_id'] ?>#form">แก้ไขบันทึกวันนี้</a>
                <?php else: ?>
                    <a class="wl-btn wl-btn-o" href="daily_logs.php?view=<?= (int) $todayLog['log_id'] ?>#detail">ดูรายละเอียด</a>
                <?php endif; ?>
            </div>
        </section>
        <?php endif; ?>

        <?php if ($detail): ?>
        <section class="wl-card" id="detail">
            <?php wl_render_detail($detail, 'Student', $f, $csrfToken); ?>
        </section>
        <?php endif; ?>

    <?php endif; ?>

<?php else: /* ===================== ADMIN ===================== */ ?>

    <section class="wl-card">
        <div class="wl-head">
            <h2 class="wl-title">รายการบันทึกงาน</h2>
            <span class="wl-count-pill"><b><?= number_format($totalRows) ?></b> รายการ</span>
        </div>
        <form method="get" class="wl-filter" style="margin-bottom:20px">
            <div class="wl-field wide">
                <label for="q">ค้นหานักศึกษา / งาน</label>
                <input id="q" name="q" type="search" value="<?= wl_h($f['q']) ?>" placeholder="พิมพ์ชื่อหรือชื่องาน">
            </div>
            <div class="wl-field">
                <label for="department">แผนก</label>
                <select id="department" name="department">
                    <option value="0">ทุกแผนก</option>
                    <?php foreach ($departmentOptions as $dept): ?>
                        <option value="<?= (int) $dept['department_id'] ?>" <?= $f['department'] === (int) $dept['department_id'] ? 'selected' : '' ?>><?= wl_h($dept['department_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="wl-field">
                <label for="from">ตั้งแต่วันที่</label>
                <input id="from" name="from" type="date" value="<?= wl_h($f['from']) ?>">
            </div>
            <div class="wl-field">
                <label for="to">ถึงวันที่</label>
                <input id="to" name="to" type="date" value="<?= wl_h($f['to']) ?>">
            </div>
            <button class="filter-btn" type="submit">ค้นหา</button>
            <a class="filter-btn filter-btn-reset" href="daily_logs.php">ล้างค่า</a>
        </form>
            <div class="wl-table-wrap">
                <table class="wl-table">
                    <thead><tr><th>วันที่</th><th>ชื่อ-สกุล</th><th>งานที่ได้รับมอบหมาย</th><th>ผลการปฏิบัติงาน</th><th>รูปแนบ</th><th>สถานะ</th><th>จัดการ</th></tr></thead>
                    <tbody>
                    <?php if (!$rows): ?>
                        <tr><td colspan="7" class="wl-empty">ไม่พบบันทึกการปฏิบัติงานในเงื่อนไขที่เลือก</td></tr>
                    <?php else: foreach ($rows as $r): $href = wl_url($f, ['view' => $r['log_id'], 'page' => $page > 1 ? $page : null]); ?>
                        <tr class="<?= $detail && (int) $detail['log_id'] === (int) $r['log_id'] ? 'sel' : '' ?>">
                            <td data-label="วันที่"><?= wl_h(wl_date($r['log_date'])) ?></td>
                            <td data-label="ชื่อ-สกุล">
                                <div class="wl-name"><?= wl_h($r['student_name']) ?></div>
                                <div class="wl-sub"><?= wl_h($r['department_name'] ?: 'ไม่ระบุหน่วยงาน') ?></div>
                            </td>
                            <td data-label="งานที่ได้รับมอบหมาย"><?= wl_h(mb_strimwidth((string) $r['assigned_work'], 0, 60, '…', 'UTF-8')) ?></td>
                            <td data-label="ผลการปฏิบัติงาน"><?= wl_h(mb_strimwidth((string) $r['work_results'], 0, 60, '…', 'UTF-8') ?: '-') ?></td>
                            <td data-label="รูปแนบ">
                                <?php if ((int) $r['image_count'] > 0): ?><span class="wl-img-count">📎 <?= (int) $r['image_count'] ?></span><?php else: ?><span class="wl-sub">-</span><?php endif; ?>
                            </td>
                            <td data-label="สถานะ"><span class="wl-badge <?= $r['status'] === WL_PENDING ? 'wa' : 'ok' ?>"><?= wl_h($r['status']) ?></span></td>
                            <td data-label="จัดการ"><div class="wl-act-group"><?php if ($canManage): ?><a class="wl-act wl-act-edit" href="<?= wl_h(wl_url($f, ['view' => $r['log_id'], 'mode' => 'edit', 'page' => $page > 1 ? $page : null])) ?>" title="แก้ไขบันทึก" aria-label="แก้ไขบันทึก"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg></a><?php else: ?><a class="wl-act wl-act-view" href="<?= wl_h($href) ?>" title="ดูรายละเอียด" aria-label="ดูรายละเอียด"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"/><circle cx="12" cy="12" r="3"/></svg></a><?php endif; ?></div></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
            <div class="wl-pager">
                <span>แสดงรายการที่ <?= $totalRows ? number_format($offset + 1) : 0 ?>–<?= number_format(min($offset + $perPage, $totalRows)) ?> จาก <?= number_format($totalRows) ?></span>
                <div class="wl-pager-nav">
                    <?php if ($page > 1): ?><a href="<?= wl_h($pageQuery($page - 1)) ?>">ก่อนหน้า</a><?php else: ?><span class="b">ก่อนหน้า</span><?php endif; ?>
                    <span>หน้า <?= $page ?> / <?= $totalPages ?></span>
                    <?php if ($page < $totalPages): ?><a href="<?= wl_h($pageQuery($page + 1)) ?>">ถัดไป</a><?php else: ?><span class="b">ถัดไป</span><?php endif; ?>
                </div>
            </div>
        </section>

    <?php if ($detail): $closeUrl = wl_url($f, ['page' => $page > 1 ? $page : null]); ?>
    <div class="wl-modal" id="detail" role="dialog" aria-modal="true" aria-labelledby="detailTitle">
        <a class="wl-modal-bg" href="<?= wl_h($closeUrl) ?>" aria-label="ปิดหน้าต่าง"></a>
        <div class="wl-modal-box">
            <a class="wl-close" href="<?= wl_h($closeUrl) ?>" aria-label="ปิดหน้าต่าง">&times;</a>
            <?php wl_render_detail($detail, 'Admin', $f, $csrfToken, $canManage, $editMode, $today); ?>
        </div>
    </div>
    <script>
    (function () {
        document.body.style.overflow = 'hidden';
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') { location.href = <?= json_encode($closeUrl) ?>; }
        });
    })();
    </script>
    <?php endif; ?>

<?php endif; ?>

</div>
</main>

<?php if ($role === 'Student' && $showForm && $imagesEnabled): ?>
<script>
/* เลือกรูป → ย่อขนาดอัตโนมัติ (รูปจากมือถือมักใหญ่เกินกำหนดอัปโหลดของเซิร์ฟเวอร์) + แสดงตัวอย่าง */
(function () {
    var input = document.getElementById('images');
    var box = document.getElementById('previews');
    var max = <?= (int) WL_MAX_IMAGES ?>;
    var existing = document.querySelectorAll('.wl-existing input[type=checkbox]');
    if (!input || !window.DataTransfer) return;

    function keptExisting() {
        var n = 0;
        existing.forEach(function (c) { if (!c.checked) n++; });
        return n;
    }
    function resize(file) {
        return new Promise(function (resolve) {
            if (file.size < 900 * 1024) { resolve(file); return; }
            var url = URL.createObjectURL(file);
            var img = new Image();
            img.onload = function () {
                var s = Math.min(1, 1600 / Math.max(img.width, img.height));
                var c = document.createElement('canvas');
                c.width = Math.round(img.width * s);
                c.height = Math.round(img.height * s);
                c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
                URL.revokeObjectURL(url);
                c.toBlob(function (b) {
                    if (!b) { resolve(file); return; }
                    var name = file.name.replace(/\.[^.]+$/, '') + '.jpg';
                    resolve(new File([b], name, { type: 'image/jpeg' }));
                }, 'image/jpeg', 0.82);
            };
            img.onerror = function () { URL.revokeObjectURL(url); resolve(file); };
            img.src = url;
        });
    }
    input.addEventListener('change', function () {
        var room = Math.max(0, max - keptExisting());
        var files = Array.prototype.slice.call(input.files, 0, room);
        if (input.files.length > room) {
            alert('แนบรูปได้สูงสุด ' + max + ' รูปต่อบันทึก');
        }
        Promise.all(files.map(resize)).then(function (done) {
            var dt = new DataTransfer();
            box.innerHTML = '';
            done.forEach(function (f) {
                dt.items.add(f);
                var im = document.createElement('img');
                im.alt = 'ตัวอย่างรูปที่เลือก';
                im.src = URL.createObjectURL(f);
                box.appendChild(im);
            });
            input.files = dt.files;
        });
    });
})();
</script>
<?php endif; ?>
<script>
/* ค้นหาอัตโนมัติ: คำค้นรอ 0.5 วินาที; แผนกและวันที่ค้นหาทันที */
(function () {
    var form = document.querySelector('.wl-filter');
    if (!form) return;

    var q = form.querySelector('input[name="q"]');
    var department = form.querySelector('select[name="department"]');
    var from = form.querySelector('input[name="from"]');
    var to = form.querySelector('input[name="to"]');
    var timer = null;

    function submitSearch() {
        if (typeof form.requestSubmit === 'function') form.requestSubmit();
        else form.submit();
    }

    if (q) {
        q.addEventListener('input', function () {
            window.clearTimeout(timer);
            timer = window.setTimeout(submitSearch, 500);
        });
    }

    if (department) {
        department.addEventListener('change', function () {
            window.clearTimeout(timer);
            submitSearch();
        });
    }

    function onDateChange() {
        window.clearTimeout(timer);
        submitSearch();
    }
    if (from) from.addEventListener('change', onDateChange);
    if (to) to.addEventListener('change', onDateChange);

})();
</script>
</body>
</html>