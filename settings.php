<?php
session_start();
date_default_timezone_set('Asia/Bangkok');
require_once 'db.php';

/* =====================================================
   ตรวจสอบสิทธิ์ (เฉพาะผู้ดูแลระบบ)
===================================================== */
if (!isset($_SESSION['user_id'])) {
    header('Location: index.php');
    exit;
}

if (($_SESSION['role'] ?? '') !== 'Admin') {
    header('Location: dashboard.php');
    exit;
}

function h($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

// ไอคอน SVG สำหรับการ์ดสรุป (สไตล์เดียวกับแดชบอร์ด)
function settingsIcon(string $name): string
{
    $icons = [
        'users' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
        'user-check' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="m16 11 2 2 4-4"/></svg>',
        'user-x' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="m17 8 5 5"/><path d="m22 8-5 5"/></svg>',
        'building' => '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M9 21V9h6v12"/><path d="M7 7h.01M12 7h.01M17 7h.01"/><path d="M7 12h.01M17 12h.01"/></svg>',
    ];

    return $icons[$name] ?? '';
}

function thaiDateTime($date): string
{
    if (empty($date)) {
        return '-';
    }

    $timestamp = strtotime($date);

    if ($timestamp === false) {
        return '-';
    }

    return date('d/m/', $timestamp) . (date('Y', $timestamp) + 543) . date(' H:i', $timestamp);
}

function redirectSettings(string $message = '', string $type = 'success', string $tab = ''): void
{
    if ($message !== '') {
        $_SESSION['settings_flash'] = ['type' => $type, 'text' => $message];
    }

    header('Location: settings.php' . ($tab !== '' ? '?tab=' . urlencode($tab) : ''));
    exit;
}

/* =====================================================
   CSRF / Flash
===================================================== */
if (empty($_SESSION['settings_csrf'])) {
    $_SESSION['settings_csrf'] = bin2hex(random_bytes(32));
}

$csrf = $_SESSION['settings_csrf'];

$flash = $_SESSION['settings_flash'] ?? null;
unset($_SESSION['settings_flash']);

$adminId = (int)$_SESSION['user_id'];

/* =====================================================
   ตรวจว่าได้รัน SQL ปรับโครงสร้างตารางแล้วหรือยัง
   (ต้องมีคอลัมน์ users.department_id และ role = 'Staff')
===================================================== */
$schemaReady = false;

try {
    $col = $pdo->query("SHOW COLUMNS FROM users LIKE 'department_id'")->fetch();
    $roleCol = $pdo->query("SHOW COLUMNS FROM users LIKE 'role'")->fetch();

    $schemaReady = $col
        && $roleCol
        && strpos((string)$roleCol['Type'], "'Staff'") !== false;
} catch (PDOException $e) {
    error_log($e->getMessage());
}

/* =====================================================
   โหลดแผนก
===================================================== */
try {
    $departments = $pdo->query("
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
    ")->fetchAll();
} catch (PDOException $e) {
    error_log($e->getMessage());
    exit('ไม่สามารถโหลดข้อมูลแผนกได้');
}

$departmentIds = array_map('intval', array_column($departments, 'department_id'));

/* =====================================================
   ตำแหน่งที่ทำงาน (ตาราง system_settings)
   - ไม่เพิ่มตาราง/คอลัมน์ใหม่ ใช้คอลัมน์พิกัดที่มีอยู่แล้ว
   - ตรวจหาชื่อคอลัมน์อัตโนมัติ (latitude / longitude / radius / ชื่อสถานที่)
===================================================== */
$activeTab = (($_GET['tab'] ?? '') === 'location') ? 'location' : 'users';

function pickColumn(array $columns, array $candidates, string $pattern = '', array $exclude = []): ?string
{
    $map = [];
    foreach ($columns as $c) {
        $map[strtolower((string)$c)] = $c;
    }

    foreach ($candidates as $cand) {
        if (isset($map[$cand]) && !in_array($map[$cand], $exclude, true)) {
            return $map[$cand];
        }
    }

    if ($pattern !== '') {
        foreach ($columns as $c) {
            if (!in_array($c, $exclude, true) && preg_match($pattern, (string)$c)) {
                return $c;
            }
        }
    }

    return null;
}

function formatCoord($value): string
{
    if ($value === null || $value === '' || !is_numeric($value)) {
        return '';
    }

    $text = number_format((float)$value, 8, '.', '');
    return rtrim(rtrim($text, '0'), '.');
}

$loc = ['lat' => null, 'lng' => null, 'radius' => null, 'name' => null, 'pk' => null];
$locColumns = [];
$locRow = null;
$locError = '';
$locErrors = [];

try {
    $locColumns = $pdo->query("SHOW COLUMNS FROM system_settings")->fetchAll(PDO::FETCH_COLUMN);

    $loc['lat'] = pickColumn(
        $locColumns,
        ['latitude', 'work_latitude', 'office_latitude', 'workplace_latitude', 'work_lat', 'office_lat', 'lat'],
        '/(^|_)lat(itude)?($|_)/i'
    );
    $loc['lng'] = pickColumn(
        $locColumns,
        ['longitude', 'work_longitude', 'office_longitude', 'workplace_longitude', 'work_lng', 'office_lng', 'lng', 'lon', 'long'],
        '/(^|_)(lng|lon|long|longitude)($|_)/i',
        [$loc['lat']]
    );
    $loc['radius'] = pickColumn(
        $locColumns,
        ['radius', 'allowed_radius', 'work_radius', 'gps_radius', 'checkin_radius', 'radius_meter', 'radius_meters'],
        '/radius/i',
        [$loc['lat'], $loc['lng']]
    );
    $loc['name'] = pickColumn(
        $locColumns,
        ['location_name', 'work_location_name', 'workplace_name', 'office_name', 'place_name', 'work_location', 'workplace'],
        '/(location|place|office|workplace).*name|name.*(location|place)/i',
        [$loc['lat'], $loc['lng'], $loc['radius']]
    );

    $pkRows = $pdo->query("SHOW KEYS FROM system_settings WHERE Key_name = 'PRIMARY'")->fetchAll();
    if (count($pkRows) === 1) {
        $loc['pk'] = $pkRows[0]['Column_name'];
    }

    $locRow = $pdo->query("SELECT * FROM system_settings LIMIT 1")->fetch() ?: null;
} catch (PDOException $e) {
    error_log($e->getMessage());
    $locError = 'ไม่สามารถอ่านตาราง system_settings ได้';
}

$locReady = $locError === '' && $loc['lat'] !== null && $loc['lng'] !== null;

$locForm = ['name' => '', 'lat' => '', 'lng' => '', 'radius' => ''];

if ($locReady && $locRow) {
    $locForm['lat'] = formatCoord($locRow[$loc['lat']] ?? '');
    $locForm['lng'] = formatCoord($locRow[$loc['lng']] ?? '');

    if ($loc['radius'] !== null) {
        $locForm['radius'] = (string)($locRow[$loc['radius']] ?? '');
    }

    if ($loc['name'] !== null) {
        $locForm['name'] = (string)($locRow[$loc['name']] ?? '');
    }
}

if (
    $locReady
    && $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['form_action'] ?? '') === 'save_location'
) {
    if (!hash_equals($csrf, (string)($_POST['csrf_token'] ?? ''))) {
        redirectSettings('คำขอไม่ถูกต้อง กรุณาลองใหม่', 'error', 'location');
    }

    $activeTab = 'location';

    $locForm = [
        'name'   => trim((string)($_POST['loc_name'] ?? '')),
        'lat'    => trim((string)($_POST['loc_lat'] ?? '')),
        'lng'    => trim((string)($_POST['loc_lng'] ?? '')),
        'radius' => trim((string)($_POST['loc_radius'] ?? '')),
    ];

    if ($locForm['lat'] === '' || !is_numeric($locForm['lat']) || (float)$locForm['lat'] < -90 || (float)$locForm['lat'] > 90) {
        $locErrors[] = 'ละติจูดต้องเป็นตัวเลขระหว่าง -90 ถึง 90';
    }

    if ($locForm['lng'] === '' || !is_numeric($locForm['lng']) || (float)$locForm['lng'] < -180 || (float)$locForm['lng'] > 180) {
        $locErrors[] = 'ลองจิจูดต้องเป็นตัวเลขระหว่าง -180 ถึง 180';
    }

    if ($loc['radius'] !== null) {
        if (!ctype_digit($locForm['radius']) || (int)$locForm['radius'] < 10 || (int)$locForm['radius'] > 10000) {
            $locErrors[] = 'รัศมีต้องเป็นจำนวนเต็ม 10 - 10,000 เมตร';
        }
    }

    if ($loc['name'] !== null && mb_strlen($locForm['name'], 'UTF-8') > 150) {
        $locErrors[] = 'ชื่อสถานที่ต้องไม่เกิน 150 ตัวอักษร';
    }

    if (!$locErrors) {
        $cols = [$loc['lat'] => number_format((float)$locForm['lat'], 7, '.', ''),
                 $loc['lng'] => number_format((float)$locForm['lng'], 7, '.', '')];

        if ($loc['radius'] !== null) {
            $cols[$loc['radius']] = (int)$locForm['radius'];
        }

        if ($loc['name'] !== null) {
            $cols[$loc['name']] = $locForm['name'];
        }

        try {
            $params = [];
            $i = 0;

            if ($locRow) {
                $sets = [];
                foreach ($cols as $col => $val) {
                    $sets[] = "`$col` = :v$i";
                    $params["v$i"] = $val;
                    $i++;
                }

                $sql = 'UPDATE system_settings SET ' . implode(', ', $sets);

                if ($loc['pk'] !== null) {
                    $sql .= " WHERE `{$loc['pk']}` = :pk";
                    $params['pk'] = $locRow[$loc['pk']];
                } else {
                    $sql .= ' LIMIT 1';
                }
            } else {
                $names = [];
                $marks = [];
                foreach ($cols as $col => $val) {
                    $names[] = "`$col`";
                    $marks[] = ":v$i";
                    $params["v$i"] = $val;
                    $i++;
                }

                $sql = 'INSERT INTO system_settings (' . implode(', ', $names) . ') VALUES (' . implode(', ', $marks) . ')';
            }

            $pdo->prepare($sql)->execute($params);

            redirectSettings('บันทึกตำแหน่งที่ทำงานเรียบร้อยแล้ว', 'success', 'location');
        } catch (PDOException $e) {
            error_log($e->getMessage());
            $locErrors[] = 'ไม่สามารถบันทึกตำแหน่งที่ทำงานได้ กรุณาลองใหม่';
        }
    }
}

/* =====================================================
   สถานะฟอร์ม popup
===================================================== */
$modal = null;          // 'add' | 'edit' | null
$formErrors = [];
$form = [
    'user_id'       => '',
    'fullname'      => '',
    'username'      => '',
    'department_id' => '',
    'status'        => '1',
];

/* =====================================================
   จัดการ POST
===================================================== */
if ($schemaReady && $_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals($csrf, (string)($_POST['csrf_token'] ?? ''))) {
        redirectSettings('คำขอไม่ถูกต้อง กรุณาลองใหม่', 'error');
    }

    $formAction = $_POST['form_action'] ?? '';

    /* ---------------- เพิ่ม / แก้ไข ---------------- */
    if ($formAction === 'add' || $formAction === 'edit') {

        $isEdit = $formAction === 'edit';
        $modal = $isEdit ? 'edit' : 'add';

        $form['user_id']       = (string)($_POST['user_id'] ?? '');
        $form['fullname']      = trim((string)($_POST['fullname'] ?? ''));
        $form['username']      = trim((string)($_POST['username'] ?? ''));
        $form['department_id'] = (string)($_POST['department_id'] ?? '');
        $form['status']        = ($_POST['status'] ?? '1') === '0' ? '0' : '1';

        $password = (string)($_POST['password'] ?? '');
        $confirm  = (string)($_POST['confirm_password'] ?? '');

        $targetId = (int)$form['user_id'];
        $deptId   = (int)$form['department_id'];

        if ($form['fullname'] === '') {
            $formErrors[] = 'กรุณากรอกชื่อ-นามสกุล';
        } elseif (mb_strlen($form['fullname'], 'UTF-8') > 150) {
            $formErrors[] = 'ชื่อ-นามสกุลต้องไม่เกิน 150 ตัวอักษร';
        }

        if (!in_array($deptId, $departmentIds, true)) {
            $formErrors[] = 'กรุณาเลือกแผนกที่รับผิดชอบ';
        }

        if (!$isEdit) {
            if (
                strlen($form['username']) < 4 ||
                strlen($form['username']) > 50 ||
                !preg_match('/^[a-zA-Z0-9_.-]+$/', $form['username'])
            ) {
                $formErrors[] = 'ชื่อผู้ใช้ต้องมี 4-50 ตัวอักษร ใช้ภาษาอังกฤษ ตัวเลข . _ -';
            }

            if ($password === '') {
                $formErrors[] = 'กรุณากำหนดรหัสผ่าน';
            }
        }

        if ($password !== '') {
            if (strlen($password) < 8) {
                $formErrors[] = 'รหัสผ่านต้องมีอย่างน้อย 8 ตัวอักษร';
            } elseif ($password !== $confirm) {
                $formErrors[] = 'รหัสผ่านทั้งสองช่องไม่ตรงกัน';
            }
        }

        if ($isEdit && $targetId <= 0) {
            $formErrors[] = 'ไม่พบบัญชีที่ต้องการแก้ไข';
        }

        if (!$formErrors) {
            try {
                if ($isEdit) {

                    // แก้ได้เฉพาะบัญชี role = Staff เท่านั้น
                    $exists = $pdo->prepare("
                        SELECT user_id FROM users
                        WHERE user_id = :id AND role = 'Staff'
                        LIMIT 1
                    ");
                    $exists->execute(['id' => $targetId]);

                    if (!$exists->fetch()) {
                        redirectSettings('ไม่พบบัญชีเจ้าหน้าที่ที่ต้องการแก้ไข', 'error');
                    }

                    $sql = "
                        UPDATE users
                        SET fullname = :fullname,
                            department_id = :dept,
                            status = :status
                    ";
                    $params = [
                        'fullname' => $form['fullname'],
                        'dept'     => $deptId,
                        'status'   => (int)$form['status'],
                        'id'       => $targetId,
                    ];

                    if ($password !== '') {
                        $sql .= ",
                            password = :password,
                            remember_token_hash = NULL,
                            remember_token_expires_at = NULL,
                            reset_token_hash = NULL,
                            reset_token_expires_at = NULL
                        ";
                        $params['password'] = password_hash($password, PASSWORD_DEFAULT);
                    } elseif ($form['status'] === '0') {
                        $sql .= ",
                            remember_token_hash = NULL,
                            remember_token_expires_at = NULL
                        ";
                    }

                    $sql .= " WHERE user_id = :id AND role = 'Staff'";

                    $pdo->prepare($sql)->execute($params);

                    redirectSettings('บันทึกข้อมูลเจ้าหน้าที่เรียบร้อยแล้ว');

                } else {

                    $check = $pdo->prepare("
                        SELECT user_id FROM users
                        WHERE username = :username
                        LIMIT 1
                    ");
                    $check->execute(['username' => $form['username']]);

                    if ($check->fetch()) {
                        $formErrors[] = 'ชื่อผู้ใช้นี้ถูกใช้งานแล้ว';
                    } else {
                        $pdo->prepare("
                            INSERT INTO users
                                (username, password, fullname, role, department_id, status)
                            VALUES
                                (:username, :password, :fullname, 'Staff', :dept, 1)
                        ")->execute([
                            'username' => $form['username'],
                            'password' => password_hash($password, PASSWORD_DEFAULT),
                            'fullname' => $form['fullname'],
                            'dept'     => $deptId,
                        ]);

                        redirectSettings('เพิ่มบัญชีเจ้าหน้าที่เรียบร้อยแล้ว');
                    }
                }
            } catch (PDOException $e) {
                error_log($e->getMessage());

                $formErrors[] = $e->getCode() === '23000'
                    ? 'ชื่อผู้ใช้นี้ถูกใช้งานแล้ว'
                    : 'ไม่สามารถบันทึกข้อมูลได้ กรุณาลองใหม่';
            }
        }
    }

    /* ---------------- เปิด/ปิดการใช้งาน ---------------- */
    elseif ($formAction === 'toggle') {

        $targetId = (int)($_POST['user_id'] ?? 0);
        $newStatus = ($_POST['new_status'] ?? '') === '1' ? 1 : 0;

        try {
            $sql = "UPDATE users SET status = :status";

            if ($newStatus === 0) {
                $sql .= ", remember_token_hash = NULL, remember_token_expires_at = NULL";
            }

            $sql .= " WHERE user_id = :id AND role = 'Staff'";

            $stmt = $pdo->prepare($sql);
            $stmt->execute(['status' => $newStatus, 'id' => $targetId]);

            redirectSettings(
                $newStatus === 1
                    ? 'เปิดใช้งานบัญชีเรียบร้อยแล้ว'
                    : 'ปิดใช้งานบัญชีเรียบร้อยแล้ว'
            );
        } catch (PDOException $e) {
            error_log($e->getMessage());
            redirectSettings('ไม่สามารถเปลี่ยนสถานะบัญชีได้', 'error');
        }
    }

    /* ---------------- ลบบัญชี ---------------- */
    elseif ($formAction === 'delete') {

        $targetId = (int)($_POST['user_id'] ?? 0);

        try {
            $stmt = $pdo->prepare("
                DELETE FROM users
                WHERE user_id = :id AND role = 'Staff'
            ");
            $stmt->execute(['id' => $targetId]);

            if ($stmt->rowCount() === 0) {
                redirectSettings('ไม่พบบัญชีเจ้าหน้าที่ที่ต้องการลบ', 'error');
            }

            redirectSettings('ลบบัญชีเจ้าหน้าที่เรียบร้อยแล้ว');

        } catch (PDOException $e) {
            error_log($e->getMessage());

            // ติด foreign key (เช่น มีประวัติการตรวจบันทึก)
            if ($e->getCode() === '23000') {
                redirectSettings(
                    'ไม่สามารถลบได้ เพราะบัญชีนี้มีประวัติการใช้งานในระบบ แนะนำให้ปิดใช้งานแทน',
                    'error'
                );
            }

            redirectSettings('ไม่สามารถลบบัญชีได้', 'error');
        }
    }
}

/* =====================================================
   ตัวกรอง + ข้อมูลรายการ
===================================================== */
$search = trim((string)($_GET['q'] ?? ''));
$filterDept = (int)($_GET['department'] ?? 0);
$filterStatus = $_GET['status'] ?? '';
$filterStatus = in_array($filterStatus, ['0', '1'], true) ? $filterStatus : '';

$perPage = 500; // ไม่แสดงตัวแบ่งหน้า จึงดึงรายการทั้งหมดในหน้าเดียว
$page = max(1, (int)($_GET['page'] ?? 1));

$stats = ['total' => 0, 'active' => 0, 'inactive' => 0, 'depts' => 0];
$staffList = [];
$totalRows = 0;
$totalPages = 1;

if ($schemaReady) {
    try {
        $stats = $pdo->query("
            SELECT
                COUNT(*) AS total,
                COALESCE(SUM(status = 1), 0) AS active,
                COALESCE(SUM(status = 0), 0) AS inactive,
                COUNT(DISTINCT CASE WHEN status = 1 THEN department_id END) AS depts
            FROM users
            WHERE role = 'Staff'
        ")->fetch();

        $where = ["u.role IN ('Admin', 'Staff')"];
        $params = [];

        if ($search !== '') {
            $where[] = "(u.fullname LIKE :q1 OR u.username LIKE :q2 OR d.department_name LIKE :q3)";
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $params['q1'] = $like;
            $params['q2'] = $like;
            $params['q3'] = $like;
        }

        if ($filterDept > 0) {
            $where[] = "u.department_id = :dept";
            $params['dept'] = $filterDept;
        }

        if ($filterStatus !== '') {
            $where[] = "u.status = :status";
            $params['status'] = (int)$filterStatus;
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM users u LEFT JOIN departments d ON d.department_id = u.department_id WHERE $whereSql");
        $countStmt->execute($params);
        $totalRows = (int)$countStmt->fetchColumn();

        $totalPages = max(1, (int)ceil($totalRows / $perPage));
        $page = min($page, $totalPages);
        $offset = ($page - 1) * $perPage;

        $listStmt = $pdo->prepare("
            SELECT
                u.user_id, u.username, u.fullname, u.status, u.role,
                u.department_id, u.created_at,
                d.department_name,
                (
                    SELECT COUNT(*) FROM students s
                    WHERE s.department_id = u.department_id
                      AND s.status = 'กำลังฝึกงาน'
                ) AS student_count
            FROM users u
            LEFT JOIN departments d ON d.department_id = u.department_id
            WHERE $whereSql
            ORDER BY FIELD(u.role, 'Admin', 'Staff'), u.status DESC, d.department_name ASC, u.fullname ASC
            LIMIT $perPage OFFSET $offset
        ");
        $listStmt->execute($params);
        $staffList = $listStmt->fetchAll();

    } catch (PDOException $e) {
        error_log($e->getMessage());
        exit('ไม่สามารถโหลดข้อมูลเจ้าหน้าที่ได้');
    }
}

function settingsUrl(array $params, int $page): string
{
    $params['page'] = $page;
    return 'settings.php?' . http_build_query(array_filter(
        $params,
        static fn($v) => $v !== '' && $v !== 0 && $v !== null
    ));
}

$queryParams = ['q' => $search, 'department' => $filterDept, 'status' => $filterStatus];

$adminName = $_SESSION['fullname'] ?? $_SESSION['username'] ?? 'ผู้ดูแลระบบ';

try {
    $uStmt = $pdo->prepare("SELECT fullname FROM users WHERE user_id = :id LIMIT 1");
    $uStmt->execute(['id' => $adminId]);
    $adminName = $uStmt->fetchColumn() ?: $adminName;
} catch (Throwable $e) {
}

$showFrom = $totalRows === 0 ? 0 : (($page - 1) * $perPage) + 1;
$showTo = min($page * $perPage, $totalRows);
?>
<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>ตั้งค่าระบบ</title>

<link rel="stylesheet" href="style.css?v=31">

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Prompt:wght@300;400;500;600;700&display=swap" rel="stylesheet">

<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.css">
<script src="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.js"></script>

<style>
/* พื้นหลังเดียวกับหน้าอื่น */
body { background: #f7f8fa; }

.dashboard-content,
.set-modal-backdrop {
    --ink: #1f2937; --ink-2: #4b5563; --ink-3: #8a93a3;
    --line: #eceef2; --line-2: #f2f4f7; --bg: #f7f8fa;
    --ac: #2877b9; --ac-hover: #1f6aa8; --ac-soft: #eaf3fc;
    --ok: #2f9e6b; --bad: #d1453b; --idle: #b7bdc8;
}

.settings-content { width: 100%; min-width: 0; }

.dashboard-stats .stat-card,
.dashboard-content .dashboard-section,
.set-modal {
    font-family: 'Prompt', sans-serif;
    font-size: 14px; line-height: 1.6; color: var(--ink);
    font-variant-numeric: tabular-nums;
}

/* ===== การ์ดสรุป (เหมือนแดชบอร์ด) ===== */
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
.dashboard-stats .stat-icon.blue   { background: #eaf3fc; color: #2877b9; }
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
    flex-wrap: wrap; gap: 12px; min-height: 0; margin-bottom: 18px;
}
.dashboard-content .section-header h2 {
    margin: 0; color: var(--ink); font-size: 16px; font-weight: 600; line-height: 1.5;
}
.dashboard-content .section-header p {
    margin: 3px 0 0; color: var(--ink-3); font-size: 13px;
}

/* ===== ตาราง ===== */
.dashboard-content .table-responsive { width: 100%; overflow-x: auto; border: 0; border-radius: 0; }
.dashboard-content .dashboard-table { width: 100%; min-width: 900px; border-collapse: collapse; }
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
.dashboard-content .dashboard-table .cell-sub {
    display: block; margin-top: 1px; color: var(--ink-3); font-size: 12.5px;
}
.dashboard-content .dashboard-table .cell-name { color: var(--ink); font-weight: 500; }

/* สถานะ: จุดสี + ข้อความ */
.dashboard-content .status-badge {
    display: inline-flex; align-items: center; gap: 8px;
    padding: 0; background: none; border-radius: 0;
    color: var(--ink-2); font-size: 14px; font-weight: 400;
}
.dashboard-content .status-badge::before {
    content: ""; width: 7px; height: 7px; flex: 0 0 7px;
    border-radius: 50%; background: var(--idle);
}
.dashboard-content .status-badge.status-active::before { background: var(--ok); }

/* ===== ปุ่ม (โทนเดียวกับ btn-light / btn ในแดชบอร์ด) ===== */
.set-btn {
    display: inline-flex; justify-content: center; align-items: center; gap: 7px;
    height: 40px; padding: 0 18px; margin: 0; width: auto;
    border-radius: 10px; font-family: 'Prompt', sans-serif;
    font-size: 14px; font-weight: 500; white-space: nowrap;
    cursor: pointer; transition: .15s; text-decoration: none;
}
.set-btn-primary { background: var(--ac); color: #fff; border: 1px solid var(--ac); }
.set-btn-primary:hover { background: var(--ac-hover); border-color: var(--ac-hover); color: #fff; }
.set-btn-outline { background: #fff; color: var(--ink-2); border: 1px solid #e1e4ea; }
.set-btn-outline:hover { background: #f7f8fa; }
.set-btn-danger { background: var(--bad); color: #fff; border: 1px solid var(--bad); }
.set-btn-danger:hover { background: #b93a31; border-color: #b93a31; }
/* ปุ่มในหน้าต่าง: แพทเทินเดียวกับทั้งระบบ (บันทึก = เขียว, ยกเลิก = เทา) */
.set-modal-footer .set-btn-outline { background: #e5e7eb; border-color: #e5e7eb; color: #4b5563; }
.set-modal-footer .set-btn-outline:hover { background: #d1d5db; border-color: #d1d5db; }
.set-modal-footer .set-btn-primary { background: #16834a; border-color: #16834a; color: #fff; box-shadow: 0 3px 8px rgba(22,131,74,.28); }
.set-modal-footer .set-btn-primary:hover { background: #126c3d; border-color: #126c3d; }

/* ===== ฟอร์ม ===== */
.field { display: flex; flex-direction: column; gap: 6px; min-width: 0; }
.field label { font-size: 13px; color: var(--ink-2); font-weight: 500; }
.field input, .field select {
    width: 100%; height: 42px; padding: 8px 13px;
    border: 1px solid #e1e4ea; border-radius: 10px; background: #fff;
    color: var(--ink); font-family: 'Prompt', sans-serif; font-size: 14px; outline: none;
}
.field input::placeholder { color: #a8afbb; }
.field input:focus, .field select:focus {
    border-color: var(--ac); box-shadow: 0 0 0 3px rgba(40,119,185, .12);
}
.field input[readonly] { background: var(--bg); color: var(--ink-3); cursor: not-allowed; }
.field-hint { display: block; color: var(--ink-3); font-size: 12px; line-height: 1.5; }
.required { color: #dc4545; }

.search-top-row { display: grid; grid-template-columns: minmax(0, 1fr) auto auto; gap: 10px; align-items: center; margin-bottom: 14px; }
.search-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; align-items: end; }
.search-grid .field label { font-size: 12.5px; color: var(--ink-3); font-weight: 500; }

/* ===== ข้อความแจ้งเตือน ===== */
.set-alert {
    padding: 12px 15px; margin-bottom: 20px; border-radius: 10px;
    font-family: 'Prompt', sans-serif; font-size: 13.5px;
    background: #fef4f3; color: #b23a31; border: 1px solid #f6d9d6;
}
.set-alert.success { background: #f0faf5; color: #1f7a50; border-color: #d5efe2; }
.set-alert code { background: rgba(0,0,0,.06); padding: 1px 6px; border-radius: 5px; font-size: 12.5px; }

/* ===== จำนวนที่พบ (จุดสี + ข้อความ) ===== */
.set-count { display: inline-flex; align-items: center; gap: 7px; font-size: 13px; color: var(--ink-3); }
.set-count::before { content: ""; width: 7px; height: 7px; border-radius: 50%; background: var(--ac); flex: 0 0 7px; }
.set-count strong { font-size: 15px; font-weight: 600; color: var(--ink); }

/* ===== ปุ่มจัดการในตาราง ===== */
.set-action-group { display: flex; gap: 8px; justify-content: center; white-space: nowrap; }
.set-action-group form { margin: 0; }
.set-icon {
    width: 36px; height: 36px; border: 1px solid transparent; border-radius: 10px;
    display: inline-flex; align-items: center; justify-content: center;
    cursor: pointer; font-size: 14px; transition: .15s;
}
.set-icon-edit { background: var(--ac-soft); color: var(--ac); border-color: #d9e1ff; }
.set-icon-edit:hover { background: var(--ac); color: #fff; border-color: var(--ac); }
.set-icon-toggle { background: #fdf3e3; color: #a56a12; border-color: #f6e3c2; }
.set-icon-toggle:hover { background: #c98216; color: #fff; border-color: #c98216; }
.set-icon-toggle.on { background: #e9f7f0; color: #1f7a50; border-color: #d5efe2; }
.set-icon-toggle.on:hover { background: var(--ok); color: #fff; border-color: var(--ok); }
.set-icon-delete { background: #fef1f0; color: var(--bad); border-color: #f8d7d3; }
.set-icon-delete:hover { background: var(--bad); color: #fff; border-color: var(--bad); }

/* ===== แบ่งหน้า ===== */
.set-pagination {
    display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap;
    gap: 12px; border-top: 1px solid var(--line-2); margin-top: 18px; padding-top: 16px;
}
.set-pagination-info { font-size: 13px; color: var(--ink-3); }
.set-pagination-links { display: flex; gap: 5px; align-items: center; }
.set-pagination-links a, .set-pagination-links span {
    min-width: 33px; height: 33px; padding: 0 9px;
    display: inline-flex; justify-content: center; align-items: center;
    border: 1px solid #e1e4ea; border-radius: 8px; color: var(--ink-2); font-size: 13px;
}
.set-pagination-links .current { background: var(--ac); border-color: var(--ac); color: #fff; }
.set-pagination-links .disabled { opacity: .4; pointer-events: none; }

/* ===== Popup ===== */
.set-modal-backdrop {
    position: fixed; inset: 0; z-index: 9998; display: none;
    align-items: center; justify-content: center; padding: 18px;
    background: rgba(15, 23, 42, .52); backdrop-filter: blur(3px);
}
.set-modal-backdrop.show { display: flex; }
.set-modal {
    width: min(620px, 100%); max-height: 90vh; overflow-y: auto;
    background: #fff; border-radius: 16px; box-shadow: 0 24px 70px rgba(0,0,0,.22);
    animation: setModalIn .2s ease;
}
@keyframes setModalIn {
    from { opacity: 0; transform: translateY(12px) scale(.985); }
    to   { opacity: 1; transform: translateY(0) scale(1); }
}
.set-modal-head {
    display: flex; align-items: center; justify-content: space-between;
    padding: 19px 22px; border-bottom: 1px solid var(--line);
    position: sticky; top: 0; background: #fff; z-index: 2;
}
.set-modal-head h3 { margin: 0; font-size: 16px; font-weight: 600; color: var(--ink); }
.set-modal-head p { margin: 4px 0 0; font-size: 12.5px; color: var(--ink-3); }
.set-modal-close { width: 34px; height: 34px; border: 0; border-radius: 9px; background: var(--bg); color: var(--ink-3); cursor: pointer; }
.set-modal-body { padding: 21px 22px; }
.set-modal-footer { display: flex; justify-content: flex-end; gap: 9px; padding: 15px 22px; border-top: 1px solid var(--line); }
.set-modal-footer form { margin: 0; }
.set-modal-footer .set-btn { min-width: 110px; }
.set-modal .set-alert { margin-bottom: 16px; }

.set-form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 17px; }
.set-form-grid .full { grid-column: 1 / -1; }
.set-section-title {
    grid-column: 1 / -1; margin-top: 6px; padding-bottom: 9px;
    font-size: 15px; font-weight: 600; color: var(--ink); border-bottom: 1px solid var(--line);
}
.set-section-title:first-child { margin-top: 0; }

.set-confirm { width: min(420px, 100%); }
.set-warning-icon {
    width: 54px; height: 54px; margin: 4px auto 14px; border-radius: 50%;
    display: flex; align-items: center; justify-content: center;
    background: #fff0f0; color: #d04444; font-size: 22px;
}
.set-confirm-title { text-align: center; font-size: 17px; font-weight: 600; color: var(--ink); }
.set-confirm-text { margin-top: 8px; text-align: center; font-size: 13px; line-height: 1.8; color: #748094; }

/* ===== Responsive ===== */
@media (max-width: 850px) {
    .search-top-row { grid-template-columns: 1fr 1fr; }
    .search-top-row .field { grid-column: 1 / -1; }
}
@media (max-width: 600px) {
    .dashboard-content .dashboard-section { padding: 18px 14px; }
    .search-grid, .set-form-grid { grid-template-columns: 1fr; }
    .set-modal-head, .set-modal-footer { padding-left: 16px; padding-right: 16px; }
    .set-modal-body { padding: 18px 16px; }
}

/* ===== รายการผู้ใช้งาน (สไตล์ใหม่) ===== */
.usr-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 14px; margin-bottom: 18px; }
.usr-head-left { display: flex; align-items: center; gap: 14px; }
.usr-head-icon {
    width: 44px; height: 44px; border-radius: 12px;
    background: linear-gradient(100deg, #2d83bf 0%, #2478b5 100%);
    color: #fff; border: 1px solid rgba(255,255,255,.18);
    box-shadow: 0 4px 12px rgba(20, 105, 165, .22);
    display: flex; align-items: center; justify-content: center; font-size: 18px;
}
.usr-head h2 { margin: 0; font-size: 18px; font-weight: 600; color: var(--ink); line-height: 1.4; }
.usr-count { margin-left: 4px; color: var(--ink-3); font-weight: 500; font-size: 15px; }
.usr-head p { margin: 1px 0 0; font-size: 13px; color: var(--ink-3); }
.usr-head-right { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }

.usr-search { position: relative; margin: 0; }
.usr-search i { position: absolute; left: 14px; top: 50%; transform: translateY(-50%); color: #a8afbb; font-size: 13px; pointer-events: none; }
.usr-search input {
    width: 260px; height: 42px; padding: 0 14px 0 38px; border: 1px solid #e1e4ea; border-radius: 10px;
    background: #f7f9fd; color: var(--ink); font-family: 'Prompt', sans-serif; font-size: 14px; outline: none;
}
.usr-search input::placeholder { color: #a8afbb; }
.usr-search input:focus { border-color: var(--ac); background: #fff; box-shadow: 0 0 0 3px rgba(40,119,185, .12); }

.usr-table-wrap { overflow-x: auto; border: 1px solid #dbe2f3; border-radius: 12px; }
.usr-table { width: 100%; min-width: 900px; border-collapse: collapse; font-family: 'Prompt', sans-serif; }
.usr-table th {
    padding: 13px 16px; background: #e8eefc; color: var(--ink); font-size: 14px; font-weight: 600;
    text-align: left; white-space: nowrap; border-bottom: 1px solid #dbe2f3;
}
.usr-table td { padding: 13px 16px; color: var(--ink-2); font-size: 14px; border-bottom: 1px solid var(--line-2); vertical-align: middle; }
.usr-table tbody tr:nth-child(even) { background: #fafbfe; }
.usr-table tbody tr:hover { background: #f3f6fd; }
.usr-table tbody tr:last-child td { border-bottom: 0; }
.usr-num { color: var(--ink-2); }
.usr-muted { color: var(--ink-3); }
.usr-empty { padding: 40px 16px !important; text-align: center; color: var(--ink-3) !important; }

.usr-user { display: flex; align-items: center; }
.usr-user strong { display: block; color: #1e2a55; font-weight: 600; line-height: 1.35; }
.usr-user small { display: block; color: var(--ink-3); font-size: 12px; line-height: 1.3; }

.usr-role { display: inline-flex; align-items: center; gap: 6px; padding: 4px 12px; border-radius: 8px; font-size: 13px; font-weight: 500; }
.usr-role-admin { background: #e8eefc; color: #2f54c4; }
.usr-role-staff { background: #e6f6ee; color: #1f7a50; }

.usr-state { display: inline-block; padding: 3px 12px; border-radius: 8px; font-size: 13px; font-weight: 500; }
.usr-state.on  { background: #e6f6ee; color: #1f7a50; border: 1px solid #cfeadc; }
.usr-state.off { background: #f1f2f5; color: #7a8294; border: 1px solid #e3e6eb; }

.usr-actions { display: flex; gap: 8px; justify-content: flex-end; }
.usr-actions form { margin: 0; }
.usr-icon {
    width: 38px; height: 38px; border: 1px solid transparent; border-radius: 10px;
    display: inline-flex; align-items: center; justify-content: center; cursor: pointer; font-size: 14px; transition: .2s;
}
.usr-icon svg { width: 18px; height: 18px; fill: none; stroke: currentColor; stroke-width: 2.1; stroke-linecap: round; stroke-linejoin: round; }
.usr-icon-edit { background: linear-gradient(135deg,#ff9f1c,#f07a0a); color: #fff; border-color: transparent; box-shadow: 0 3px 8px rgba(240,122,10,.38); }
.usr-icon-edit:hover { background: linear-gradient(135deg,#f58f0c,#d96a00); color: #fff; transform: translateY(-1px); box-shadow: 0 5px 12px rgba(240,122,10,.5); }
.usr-icon-off { background: #fef1f0; color: var(--bad); border-color: #f8d7d3; }
.usr-icon-off:hover { background: var(--bad); color: #fff; border-color: var(--bad); }
.usr-icon-on { background: #e9f7f0; color: #1f7a50; border-color: #d5efe2; }
.usr-icon-on:hover { background: var(--ok); color: #fff; border-color: var(--ok); }

@media (max-width: 600px) {
    .usr-search, .usr-search input { width: 100%; }
    .usr-head-right { width: 100%; }
}
/* ===== แท็บ ===== */
.set-tabs {
    display: flex; gap: 6px; margin-bottom: 20px; padding: 5px;
    background: #fff; border: 1px solid var(--line); border-radius: 12px;
    width: fit-content; max-width: 100%; overflow-x: auto;
}
.set-tab {
    display: inline-flex; align-items: center; gap: 8px; height: 40px; padding: 0 18px;
    border: 0; border-radius: 9px; background: transparent; color: var(--ink-2);
    font-family: 'Prompt', sans-serif; font-size: 14px; font-weight: 500;
    cursor: pointer; white-space: nowrap; transition: .15s;
}
.set-tab:hover { background: var(--bg); }
.set-tab.active { background: var(--ac); color: #fff; }
.set-tabpanel[hidden] { display: none; }

/* ===== ตำแหน่งที่ทำงาน ===== */
.loc-layout { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); grid-template-rows: auto 1fr; gap: 16px 24px; align-items: stretch; }
.loc-fields { grid-column: 1; grid-row: 1; }
.loc-map-wrap { grid-column: 2; grid-row: 1 / span 2; }
.loc-fields { grid-template-columns: repeat(2, minmax(0, 1fr)); }
.loc-tools { grid-column: 1 / -1; display: flex; flex-wrap: wrap; gap: 8px; }
.loc-tools .set-btn { height: 36px; padding: 0 14px; font-size: 13px; }
.loc-fields { align-content: start; }
.loc-fields .field { min-width: 0; }
.loc-fields input { width: 100%; min-width: 0; box-sizing: border-box; }
.loc-map-wrap { min-width: 0; display: flex; flex-direction: column; }
#locMap { flex: 1 1 auto; width: 100%; min-height: clamp(300px, calc(100vh - 430px), 420px); height: auto; border: 1px solid var(--line); border-radius: 12px; background: #eef1f6; z-index: 0; }
.loc-map-note { display: block; margin-top: 8px; color: var(--ink-3); font-size: 12.5px; }
/* ปุ่มบันทึกอยู่ใต้ช่องกรอก (คอลัมน์ซ้าย) เพื่อไม่ต้องเลื่อนหน้าจอ */
.loc-actions { grid-column: 1; grid-row: 2; align-self: start; display: flex; justify-content: flex-start; }
.loc-actions .set-btn { min-width: 150px; }
.loc-actions .set-btn-primary { background: #16834a; border-color: #16834a; color: #fff; box-shadow: 0 3px 8px rgba(22,131,74,.28); }
.loc-actions .set-btn-primary:hover { background: #126c3d; border-color: #126c3d; }
@media (max-width: 850px) {
    .loc-layout { grid-template-columns: 1fr; grid-template-rows: none; }
    .loc-fields, .loc-map-wrap, .loc-actions { grid-column: auto; grid-row: auto; }
    #locMap { min-height: 320px; }
}
@media (max-width: 600px) {
    .loc-fields { grid-template-columns: 1fr; }
    .set-tabs { width: 100%; }
    .set-tab { flex: 1; justify-content: center; padding: 0 10px; }
}

/* ===== สีแท็บตั้งค่าให้ตรงกับเมนูที่เลือกด้านซ้าย ===== */
.set-tab.active {
    background: linear-gradient(100deg, #2d83bf 0%, #2478b5 100%) !important;
    color: #ffffff !important;
    box-shadow: 0 4px 12px rgba(20, 105, 165, .22) !important;
}
.set-tab.active:hover {
    background: linear-gradient(100deg, #2d83bf 0%, #2478b5 100%) !important;
    color: #ffffff !important;
}

</style>
</head>

<body>

<div class="layout">

    <?php include 'sidebar.php'; ?>

    <main class="main">

        <div class="dashboard-content settings-content">

            <header class="dashboard-header">

                <div class="dashboard-heading">
                    <h1>ตั้งค่าระบบ</h1>
                    <p>จัดการบัญชีผู้ใช้งานและตำแหน่งที่ทำงานสำหรับตรวจสอบ GPS</p>
                </div>

                <div class="dashboard-user">
                    <div class="dashboard-user-icon">
                        <?= h(mb_substr((string)$adminName, 0, 1, 'UTF-8')) ?>
                    </div>

                    <div class="dashboard-user-info">
                        <strong><?= h($adminName) ?></strong>
                        <span>ผู้ดูแลระบบ</span>
                    </div>
                </div>

            </header>

<?php if ($flash): $__tt = ($flash['type'] === 'success' ? 'success' : 'error'); $__ms = $__tt === 'success' ? 5000 : 7000; ?>
<div class="app-toast-wrap" aria-live="polite">
    <div class="app-toast <?= $__tt ?>" role="<?= $__tt === 'success' ? 'status' : 'alert' ?>" data-ms="<?= $__ms ?>">
        <div class="app-toast-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><?php if ($__tt === 'success'): ?><path d="M5 12.5l4.5 4.5L19 7.5"/><?php else: ?><path d="M12 8v5"/><path d="M12 16.5v.01"/><circle cx="12" cy="12" r="9"/><?php endif; ?></svg></div>
        <div class="app-toast-text"><?= h($flash['text']) ?></div>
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

            <nav class="set-tabs" role="tablist">
                <button type="button" class="set-tab <?= $activeTab === 'users' ? 'active' : '' ?>" data-tab="users" role="tab">
                    <i class="fa-solid fa-users"></i> บัญชีผู้ใช้งาน
                </button>
                <button type="button" class="set-tab <?= $activeTab === 'location' ? 'active' : '' ?>" data-tab="location" role="tab">
                    <i class="fa-solid fa-location-dot"></i> ตำแหน่งที่ทำงาน
                </button>
            </nav>

            <div class="set-tabpanel" id="tab-users" <?= $activeTab === 'users' ? '' : 'hidden' ?>>

            <?php if (!$schemaReady): ?>

                <div class="set-alert">
                    ยังไม่ได้ปรับโครงสร้างฐานข้อมูลสำหรับบัญชีเจ้าหน้าที่
                    กรุณารันไฟล์ <code>staff_migration.sql</code> ใน phpMyAdmin
                    (เพิ่มบทบาท <code>Staff</code> และคอลัมน์ <code>users.department_id</code>)
                    แล้วโหลดหน้านี้ใหม่
                </div>

            <?php else: ?>

            <!-- รายการเจ้าหน้าที่ -->
            <section class="dashboard-section">

                <div class="usr-head">

                    <div class="usr-head-left">
                        <div class="usr-head-icon"><i class="fa-solid fa-users"></i></div>
                        <div>
                            <h2>ผู้ใช้งาน <span class="usr-count" id="usrCount"><?= number_format($totalRows) ?></span></h2>
                            <p>จัดการบัญชี Admin และเจ้าหน้าที่</p>
                        </div>
                    </div>

                    <div class="usr-head-right">
                        <form method="GET" action="settings.php" class="usr-search">
                            <i class="fa-solid fa-magnifying-glass"></i>
                            <input type="text" id="usrSearchInput" name="q" value="<?= h($search) ?>" placeholder="ค้นหาผู้ใช้งาน..." aria-label="ค้นหาผู้ใช้งาน" autocomplete="off">
                        </form>

                        <button type="button" class="set-btn set-btn-primary" id="openAddBtn">
                            <i class="fa-solid fa-plus"></i> เพิ่มผู้ใช้งาน
                        </button>
                    </div>

                </div>

                <div class="usr-table-wrap">

                    <table class="usr-table">

                        <thead>
                            <tr>
                                <th style="width:80px">ลำดับ</th>
                                <th>ชื่อผู้ใช้งาน</th>
                                <th>ชื่อ - สกุล</th>
                                <th>แผนก</th>
                                <th>สิทธิ์</th>
                                <th>สถานะ</th>
                                <th>วันที่สร้าง</th>
                                <th style="text-align:right">จัดการ</th>
                            </tr>
                        </thead>

                        <tbody>

                        <?php if (!$staffList): ?>

                            <tr>
                                <td colspan="8" class="usr-empty">
                                    <?= $search !== ''
                                        ? 'ไม่พบผู้ใช้งานที่ตรงกับคำค้นหา'
                                        : 'ยังไม่มีผู้ใช้งาน กด “เพิ่มผู้ใช้งาน” เพื่อเริ่มต้น' ?>
                                </td>
                            </tr>

                        <?php else: ?>

                            <?php foreach ($staffList as $i => $row): ?>

                                <?php
                                $isActive = (int)$row['status'] === 1;
                                $isAdminRow = $row['role'] === 'Admin';
                                $isSelf = (int)$row['user_id'] === $adminId;

                                $payload = json_encode([
                                    'user_id'       => (int)$row['user_id'],
                                    'fullname'      => $row['fullname'],
                                    'username'      => $row['username'],
                                    'department_id' => (int)$row['department_id'],
                                    'status'        => (string)(int)$row['status'],
                                ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
                                ?>

                                <tr data-search="<?= h(mb_strtolower($row['username'] . ' ' . $row['fullname'] . ' ' . ($isAdminRow ? 'admin' : 'staff ' . ($row['department_name'] ?? '')), 'UTF-8')) ?>">
                                    <td class="usr-num"><?= $showFrom + $i ?></td>

                                    <td>
                                        <div class="usr-user">
                                            <div>
                                                <strong><?= h($row['username']) ?></strong>
                                                <?php if ($isSelf): ?>
                                                    <small>บัญชีปัจจุบัน</small>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </td>

                                    <td><?= h($row['fullname']) ?></td>

                                    <td>
                                        <?php if ($isAdminRow): ?>
                                            <span class="usr-muted">-</span>
                                        <?php else: ?>
                                            <?= h($row['department_name'] ?? 'ยังไม่ระบุแผนก') ?>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <?php if ($isAdminRow): ?>
                                            <span class="usr-role usr-role-admin"><i class="fa-solid fa-shield-halved"></i> Admin</span>
                                        <?php else: ?>
                                            <span class="usr-role usr-role-staff"><i class="fa-solid fa-user"></i> Staff</span>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <span class="usr-state <?= $isActive ? 'on' : 'off' ?>">
                                            <?= $isActive ? 'เปิดใช้งาน' : 'ปิดใช้งาน' ?>
                                        </span>
                                    </td>

                                    <td><?= h(thaiDateTime($row['created_at'])) ?></td>

                                    <td>
                                        <div class="usr-actions">
                                        <?php if (!$isAdminRow): ?>

                                            <button
                                                type="button"
                                                class="usr-icon usr-icon-edit js-edit"
                                                title="แก้ไข"
                                                data-user="<?= h($payload) ?>"
                                            >
                                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>
                                            </button>

                                            <form
                                                method="POST"
                                                action="settings.php"
                                                onsubmit="return confirm('<?= $isActive ? 'ปิดใช้งานบัญชีนี้ใช่หรือไม่?' : 'เปิดใช้งานบัญชีนี้ใช่หรือไม่?' ?>');"
                                            >
                                                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                                                <input type="hidden" name="form_action" value="toggle">
                                                <input type="hidden" name="user_id" value="<?= (int)$row['user_id'] ?>">
                                                <input type="hidden" name="new_status" value="<?= $isActive ? '0' : '1' ?>">

                                                <button
                                                    type="submit"
                                                    class="usr-icon <?= $isActive ? 'usr-icon-off' : 'usr-icon-on' ?>"
                                                    title="<?= $isActive ? 'ปิดใช้งาน' : 'เปิดใช้งาน' ?>"
                                                >
                                                    <i class="fa-solid <?= $isActive ? 'fa-user-slash' : 'fa-user-check' ?>"></i>
                                                </button>
                                            </form>

                                        <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>

                            <?php endforeach; ?>

                        <?php endif; ?>

                            <tr id="usrNoMatch" style="display:none">
                                <td colspan="8" class="usr-empty">ไม่พบผู้ใช้งานที่ตรงกับคำค้นหา</td>
                            </tr>

                        </tbody>

                    </table>

                </div>

            </section>

            <?php endif; ?>

            </div><!-- /#tab-users -->

            <!-- ตำแหน่งที่ทำงาน -->
            <div class="set-tabpanel" id="tab-location" <?= $activeTab === 'location' ? '' : 'hidden' ?>>

                <section class="dashboard-section">

                    <div class="usr-head">
                        <div class="usr-head-left">
                            <div class="usr-head-icon"><i class="fa-solid fa-location-dot"></i></div>
                            <div>
                                <h2>ตำแหน่งที่ทำงาน</h2>
                                <p>พิกัดศูนย์ฯ ที่ใช้ตรวจสอบระยะเมื่อนักศึกษาลงเวลาเข้า-ออกงานด้วย GPS</p>
                            </div>
                        </div>
                    </div>

                    <?php if ($locError !== ''): ?>

                        <div class="set-alert"><?= h($locError) ?></div>

                    <?php elseif (!$locReady): ?>

                        <div class="set-alert">
                            ไม่พบคอลัมน์ละติจูด/ลองจิจูดในตาราง <code>system_settings</code><br>
                            คอลัมน์ที่พบ: <code><?= h(implode(', ', $locColumns)) ?></code>
                        </div>

                    <?php else: ?>

                        <?php if ($locErrors): ?>
                            <div class="set-alert">
                                <?php foreach ($locErrors as $error): ?>
                                    <div>• <?= h($error) ?></div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                        <form method="POST" action="settings.php?tab=location" autocomplete="off" id="locForm">

                            <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                            <input type="hidden" name="form_action" value="save_location">

                            <div class="loc-layout">

                                <div class="set-form-grid loc-fields">

                                    <?php if ($loc['name'] !== null): ?>
                                        <div class="field full">
                                            <label for="locName">ชื่อสถานที่ / ตำแหน่งที่ทำงาน</label>
                                            <input type="text" id="locName" name="loc_name" maxlength="150"
                                                   value="<?= h($locForm['name']) ?>" placeholder="เช่น ศูนย์พิสูจน์หลักฐาน 3">
                                        </div>
                                    <?php endif; ?>

                                    <div class="field">
                                        <label for="locLat">ละติจูด (Latitude) <span class="required">*</span></label>
                                        <input type="text" id="locLat" name="loc_lat" inputmode="decimal"
                                               value="<?= h($locForm['lat']) ?>" placeholder="เช่น 13.7563" required>
                                    </div>

                                    <div class="field">
                                        <label for="locLng">ลองจิจูด (Longitude) <span class="required">*</span></label>
                                        <input type="text" id="locLng" name="loc_lng" inputmode="decimal"
                                               value="<?= h($locForm['lng']) ?>" placeholder="เช่น 100.5018" required>
                                    </div>

                                    <?php if ($loc['radius'] !== null): ?>
                                        <div class="field full">
                                            <label for="locRadius">รัศมีที่อนุญาตให้ลงเวลา (เมตร) <span class="required">*</span></label>
                                            <input type="text" id="locRadius" name="loc_radius" inputmode="numeric"
                                                   value="<?= h($locForm['radius']) ?>" placeholder="เช่น 200" required>
                                            <small class="field-hint">นักศึกษาต้องอยู่ในรัศมีนี้จึงจะลงเวลาได้</small>
                                        </div>
                                    <?php endif; ?>

                                    <div class="loc-tools">
                                        <button type="button" class="set-btn set-btn-outline" id="locUseMe">
                                            <i class="fa-solid fa-crosshairs"></i> ใช้ตำแหน่งปัจจุบันของฉัน
                                        </button>
                                        <a class="set-btn set-btn-outline" id="locOpenMaps" href="#" target="_blank" rel="noopener">
                                            <i class="fa-solid fa-map"></i> เปิดใน Google Maps
                                        </a>
                                    </div>

                                </div>

                                <div class="loc-map-wrap">
                                    <div id="locMap"></div>
                                    <small class="loc-map-note" id="locMapNote">คลิกบนแผนที่หรือลากหมุดเพื่อเลือกตำแหน่ง</small>
                                </div>

                                <div class="loc-actions">
                                    <button type="submit" class="set-btn set-btn-primary">
                                        <i class="fa-solid fa-floppy-disk"></i> บันทึกตำแหน่ง
                                    </button>
                                </div>

                            </div>

                        </form>

                    <?php endif; ?>

                </section>

            </div><!-- /#tab-location -->

        </div>

    </main>

</div>

<?php if ($schemaReady): ?>

<!-- Popup เพิ่ม / แก้ไข -->
<div
    class="set-modal-backdrop <?= $modal ? 'show' : '' ?>"
    id="userBackdrop"
    aria-hidden="<?= $modal ? 'false' : 'true' ?>"
>
    <section class="set-modal" role="dialog" aria-modal="true" aria-labelledby="userModalTitle">

        <form method="POST" action="settings.php" autocomplete="off" id="userForm">

            <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
            <input type="hidden" name="form_action" id="formAction" value="<?= $modal === 'edit' ? 'edit' : 'add' ?>">
            <input type="hidden" name="user_id" id="formUserId" value="<?= h($form['user_id']) ?>">

            <div class="set-modal-head">
                <div>
                    <h3 id="userModalTitle"><?= $modal === 'edit' ? 'แก้ไขบัญชีเจ้าหน้าที่' : 'เพิ่มบัญชีเจ้าหน้าที่' ?></h3>
                    <p id="userModalSub">
                        <?= $modal === 'edit'
                            ? 'ปรับแผนก สถานะ หรือรีเซ็ตรหัสผ่าน'
                            : 'สร้างบัญชีให้เจ้าหน้าที่หรือพี่เลี้ยงประจำแผนก' ?>
                    </p>
                </div>

                <button type="button" class="set-modal-close" data-close aria-label="ปิด">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>

            <div class="set-modal-body">

                <?php if ($formErrors): ?>
                    <div class="set-alert">
                        <?php foreach ($formErrors as $error): ?>
                            <div>• <?= h($error) ?></div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <div class="set-form-grid">

                    <div class="set-section-title">ข้อมูลบัญชี</div>

                    <div class="field">
                        <label for="fFullname">ชื่อ - นามสกุล <span class="required">*</span></label>
                        <input type="text" id="fFullname" name="fullname" maxlength="150"
                               value="<?= h($form['fullname']) ?>" placeholder="กรอกชื่อและนามสกุล" required>
                    </div>

                    <div class="field">
                        <label for="fUsername">ชื่อผู้ใช้ <span class="required">*</span></label>
                        <input type="text" id="fUsername" name="username" maxlength="50" minlength="4"
                               value="<?= h($form['username']) ?>" placeholder="ตั้งชื่อผู้ใช้"
                               autocomplete="off" <?= $modal === 'edit' ? 'readonly' : '' ?> required>
                        <small class="field-hint" id="usernameHint">
                            ภาษาอังกฤษ ตัวเลข และ . _ - ความยาว 4-50 ตัวอักษร
                        </small>
                    </div>

                    <div class="field full">
                        <label for="fDept">แผนกที่รับผิดชอบ <span class="required">*</span></label>
                        <select id="fDept" name="department_id" required>
                            <option value="">เลือกแผนก</option>
                            <?php foreach ($departments as $dept): ?>
                                <option
                                    value="<?= (int)$dept['department_id'] ?>"
                                    <?= (string)$form['department_id'] === (string)$dept['department_id'] ? 'selected' : '' ?>
                                >
                                    <?= h($dept['department_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <small class="field-hint">เจ้าหน้าที่จะเข้าดูได้เฉพาะนักศึกษาในแผนกนี้</small>
                    </div>

                    <div class="field full" id="statusField" style="<?= $modal === 'edit' ? '' : 'display:none' ?>">
                        <label for="fStatus">สถานะบัญชี</label>
                        <select id="fStatus" name="status">
                            <option value="1" <?= $form['status'] === '1' ? 'selected' : '' ?>>เปิดใช้งาน</option>
                            <option value="0" <?= $form['status'] === '0' ? 'selected' : '' ?>>ปิดใช้งาน (เข้าสู่ระบบไม่ได้)</option>
                        </select>
                    </div>

                    <div class="set-section-title" id="passwordTitle">
                        <?= $modal === 'edit' ? 'รีเซ็ตรหัสผ่าน (ไม่บังคับ)' : 'รหัสผ่าน' ?>
                    </div>

                    <div class="field">
                        <label for="fPassword">
                            <span id="passwordLabel"><?= $modal === 'edit' ? 'รหัสผ่านใหม่' : 'รหัสผ่าน' ?></span>
                            <span class="required" id="passwordReq" style="<?= $modal === 'edit' ? 'display:none' : '' ?>">*</span>
                        </label>
                        <input type="password" id="fPassword" name="password" minlength="8"
                               autocomplete="new-password"
                               placeholder="อย่างน้อย 8 ตัวอักษร" <?= $modal === 'edit' ? '' : 'required' ?>>
                        <small class="field-hint" id="passwordHint" style="<?= $modal === 'edit' ? '' : 'display:none' ?>">
                            เว้นว่างไว้หากไม่ต้องการเปลี่ยนรหัสผ่าน
                        </small>
                    </div>

                    <div class="field">
                        <label for="fConfirm">ยืนยันรหัสผ่าน</label>
                        <input type="password" id="fConfirm" name="confirm_password" minlength="8"
                               autocomplete="new-password" placeholder="กรอกรหัสผ่านอีกครั้ง">
                    </div>

                </div>

            </div>

            <div class="set-modal-footer">
                <button type="button" class="set-btn set-btn-outline" data-close>ยกเลิก</button>
                <button type="submit" class="set-btn set-btn-primary">
                    <i class="fa-solid fa-floppy-disk"></i> <span id="userSaveLabel"><?= $modal === 'edit' ? 'บันทึกการแก้ไข' : 'บันทึก' ?></span>
                </button>
            </div>

        </form>

    </section>
</div>

<!-- Popup ยืนยันลบ -->
<div class="set-modal-backdrop" id="deleteBackdrop" aria-hidden="true">
    <section class="set-modal set-confirm" role="dialog" aria-modal="true" aria-labelledby="deleteTitle">

        <div class="set-modal-body">

            <div class="set-warning-icon"><i class="fa-solid fa-trash-can"></i></div>

            <div class="set-confirm-title" id="deleteTitle">ยืนยันการลบบัญชี?</div>

            <div class="set-confirm-text">
                คุณกำลังจะลบบัญชีเจ้าหน้าที่<br>
                <strong id="deleteName"></strong><br><br>
                หากต้องการเก็บประวัติไว้ แนะนำให้ “ปิดใช้งาน” แทนการลบ<br>
                <strong style="color:#c24141">การดำเนินการนี้ไม่สามารถย้อนกลับได้</strong>
            </div>

        </div>

        <div class="set-modal-footer">

            <button type="button" class="set-btn set-btn-outline" data-close>ยกเลิก</button>

            <form method="POST" action="settings.php">
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="form_action" value="delete">
                <input type="hidden" name="user_id" id="deleteUserId">

                <button type="submit" class="set-btn set-btn-danger">
                    <i class="fa-solid fa-trash-can"></i> ยืนยันลบ
                </button>
            </form>

        </div>

    </section>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {

    const userBackdrop = document.getElementById('userBackdrop');
    const deleteBackdrop = document.getElementById('deleteBackdrop');

    function openModal(el) {
        el.classList.add('show');
        el.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';
    }

    function closeModal(el) {
        el.classList.remove('show');
        el.setAttribute('aria-hidden', 'true');

        if (!document.querySelector('.set-modal-backdrop.show')) {
            document.body.style.overflow = '';
        }
    }

    // ถ้ามี error จากเซิร์ฟเวอร์ popup จะเปิดค้างไว้
    if (userBackdrop.classList.contains('show')) {
        document.body.style.overflow = 'hidden';
    }

    const el = {
        action: document.getElementById('formAction'),
        userId: document.getElementById('formUserId'),
        title: document.getElementById('userModalTitle'),
        sub: document.getElementById('userModalSub'),
        fullname: document.getElementById('fFullname'),
        username: document.getElementById('fUsername'),
        usernameHint: document.getElementById('usernameHint'),
        dept: document.getElementById('fDept'),
        statusField: document.getElementById('statusField'),
        status: document.getElementById('fStatus'),
        passwordTitle: document.getElementById('passwordTitle'),
        passwordLabel: document.getElementById('passwordLabel'),
        passwordReq: document.getElementById('passwordReq'),
        passwordHint: document.getElementById('passwordHint'),
        password: document.getElementById('fPassword'),
        confirm: document.getElementById('fConfirm')
    };

    function setMode(mode) {
        const edit = mode === 'edit';

        el.action.value = edit ? 'edit' : 'add';
        document.getElementById('userSaveLabel').textContent = edit ? 'บันทึกการแก้ไข' : 'บันทึก';
        el.title.textContent = edit ? 'แก้ไขบัญชีเจ้าหน้าที่' : 'เพิ่มบัญชีเจ้าหน้าที่';
        el.sub.textContent = edit
            ? 'ปรับแผนก สถานะ หรือรีเซ็ตรหัสผ่าน'
            : 'สร้างบัญชีให้เจ้าหน้าที่หรือพี่เลี้ยงประจำแผนก';

        el.username.readOnly = edit;
        el.usernameHint.style.display = edit ? 'none' : '';
        el.statusField.style.display = edit ? '' : 'none';

        el.passwordTitle.textContent = edit ? 'รีเซ็ตรหัสผ่าน (ไม่บังคับ)' : 'รหัสผ่าน';
        el.passwordLabel.textContent = edit ? 'รหัสผ่านใหม่' : 'รหัสผ่าน';
        el.passwordReq.style.display = edit ? 'none' : '';
        el.passwordHint.style.display = edit ? '' : 'none';
        el.password.required = !edit;
    }

    // เพิ่มใหม่
    document.getElementById('openAddBtn').addEventListener('click', function () {
        setMode('add');
        el.userId.value = '';
        el.fullname.value = '';
        el.username.value = '';
        el.dept.value = '';
        el.status.value = '1';
        el.password.value = '';
        el.confirm.value = '';
        userBackdrop.querySelectorAll('.set-alert').forEach(function (a) { a.remove(); });
        openModal(userBackdrop);
        el.fullname.focus();
    });

    // แก้ไข
    document.querySelectorAll('.js-edit').forEach(function (btn) {
        btn.addEventListener('click', function () {
            let data;

            try {
                data = JSON.parse(this.dataset.user);
            } catch (e) {
                alert('ไม่สามารถอ่านข้อมูลบัญชีได้');
                return;
            }

            setMode('edit');
            el.userId.value = data.user_id;
            el.fullname.value = data.fullname || '';
            el.username.value = data.username || '';
            el.dept.value = data.department_id || '';
            el.status.value = data.status === '0' ? '0' : '1';
            el.password.value = '';
            el.confirm.value = '';
            userBackdrop.querySelectorAll('.set-alert').forEach(function (a) { a.remove(); });
            openModal(userBackdrop);
            el.fullname.focus();
        });
    });

    // ลบ
    document.querySelectorAll('.js-delete').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('deleteUserId').value = this.dataset.id;
            document.getElementById('deleteName').textContent = this.dataset.name;
            openModal(deleteBackdrop);
        });
    });

    // ปิด popup
    document.querySelectorAll('[data-close]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            closeModal(this.closest('.set-modal-backdrop'));
        });
    });

    [userBackdrop, deleteBackdrop].forEach(function (backdrop) {
        backdrop.addEventListener('click', function (e) {
            if (e.target === backdrop) {
                closeModal(backdrop);
            }
        });
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            closeModal(userBackdrop);
            closeModal(deleteBackdrop);
        }
    });

    // ค้นหาทันทีขณะพิมพ์ (ชื่อผู้ใช้ ชื่อ-สกุล แผนก สิทธิ์)
    (function () {
        const input = document.getElementById('usrSearchInput');
        if (!input) { return; }

        const rows = Array.from(document.querySelectorAll('.usr-table tbody tr[data-search]'));
        const noMatch = document.getElementById('usrNoMatch');
        const count = document.getElementById('usrCount');

        function applyFilter() {
            const q = input.value.trim().toLowerCase();
            let shown = 0;

            rows.forEach(function (row) {
                const hit = q === '' || row.dataset.search.indexOf(q) !== -1;
                row.style.display = hit ? '' : 'none';
                if (hit) {
                    shown++;
                    const num = row.querySelector('.usr-num');
                    if (num) { num.textContent = shown; }
                }
            });

            if (noMatch) { noMatch.style.display = (rows.length && shown === 0) ? '' : 'none'; }
            if (count) { count.textContent = shown.toLocaleString('en-US'); }
        }

        input.addEventListener('input', applyFilter);
        input.closest('form').addEventListener('submit', function (e) { e.preventDefault(); applyFilter(); });
        applyFilter();
    })();

});
</script>

<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function () {

    /* ---------- แท็บ ---------- */
    const tabs = document.querySelectorAll('.set-tab');
    const panels = { users: document.getElementById('tab-users'), location: document.getElementById('tab-location') };

    function showTab(name) {
        tabs.forEach(function (t) { t.classList.toggle('active', t.dataset.tab === name); });
        Object.keys(panels).forEach(function (k) { panels[k].hidden = (k !== name); });

        const url = new URL(window.location.href);
        if (name === 'location') { url.searchParams.set('tab', 'location'); } else { url.searchParams.delete('tab'); }
        history.replaceState(null, '', url);

        if (name === 'location' && window.refreshLocMap) { window.refreshLocMap(); }
    }

    tabs.forEach(function (t) {
        t.addEventListener('click', function () { showTab(this.dataset.tab); });
    });

    /* ---------- แผนที่ตำแหน่งที่ทำงาน ---------- */
    const latIn = document.getElementById('locLat');
    const lngIn = document.getElementById('locLng');
    const radIn = document.getElementById('locRadius');
    const mapEl = document.getElementById('locMap');
    if (!latIn || !lngIn || !mapEl) { return; }

    const openMaps = document.getElementById('locOpenMaps');
    const note = document.getElementById('locMapNote');
    let map = null, marker = null, circle = null;

    function readPoint() {
        const lat = parseFloat(latIn.value.replace(',', '.'));
        const lng = parseFloat(lngIn.value.replace(',', '.'));
        if (isNaN(lat) || isNaN(lng) || Math.abs(lat) > 90 || Math.abs(lng) > 180) { return null; }
        return [lat, lng];
    }

    function radiusMeters() {
        const r = radIn ? parseInt(radIn.value, 10) : 0;
        return isNaN(r) || r <= 0 ? 0 : r;
    }

    function updateLink() {
        const p = readPoint();
        openMaps.href = p ? 'https://www.google.com/maps?q=' + p[0] + ',' + p[1] : '#';
        openMaps.style.opacity = p ? '' : '.5';
        openMaps.style.pointerEvents = p ? '' : 'none';
    }

    function drawFromInputs(recenter) {
        updateLink();
        if (!map) { return; }

        const p = readPoint();
        if (!p) {
            if (marker) { map.removeLayer(marker); marker = null; }
            if (circle) { map.removeLayer(circle); circle = null; }
            return;
        }

        if (!marker) {
            marker = L.marker(p, { draggable: true }).addTo(map);
            marker.on('dragend', function () {
                const ll = marker.getLatLng();
                setPoint(ll.lat, ll.lng, false);
            });
        } else {
            marker.setLatLng(p);
        }

        const r = radiusMeters();
        if (r > 0) {
            if (!circle) {
                circle = L.circle(p, { radius: r, color: '#2877b9', weight: 2, fillOpacity: .12 }).addTo(map);
            } else {
                circle.setLatLng(p); circle.setRadius(r);
            }
        } else if (circle) {
            map.removeLayer(circle); circle = null;
        }

        if (recenter) { map.setView(p, Math.max(map.getZoom(), 16)); }
    }

    function setPoint(lat, lng, recenter) {
        latIn.value = lat.toFixed(7).replace(/0+$/, '').replace(/\.$/, '');
        lngIn.value = lng.toFixed(7).replace(/0+$/, '').replace(/\.$/, '');
        drawFromInputs(recenter);
    }

    if (window.L) {
        const start = readPoint();
        map = L.map(mapEl).setView(start || [15.87, 100.99], start ? 16 : 6);
        L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; OpenStreetMap'
        }).addTo(map);

        map.on('click', function (e) { setPoint(e.latlng.lat, e.latlng.lng, false); });
        drawFromInputs(false);
    } else {
        mapEl.style.display = 'none';
        note.textContent = 'โหลดแผนที่ไม่ได้ (ต้องเชื่อมต่ออินเทอร์เน็ต) แต่ยังกรอกพิกัดเองได้';
        updateLink();
    }

    window.refreshLocMap = function () {
        if (map) { setTimeout(function () { map.invalidateSize(); }, 50); }
    };
    window.refreshLocMap();

    [latIn, lngIn, radIn].forEach(function (el) {
        if (el) { el.addEventListener('input', function () { drawFromInputs(el !== radIn); }); }
    });

    document.getElementById('locUseMe').addEventListener('click', function () {
        if (!navigator.geolocation) {
            alert('เบราว์เซอร์นี้ไม่รองรับการระบุตำแหน่ง');
            return;
        }
        navigator.geolocation.getCurrentPosition(
            function (pos) { setPoint(pos.coords.latitude, pos.coords.longitude, true); },
            function () { alert('ไม่สามารถระบุตำแหน่งได้ กรุณาอนุญาตการเข้าถึงตำแหน่ง (ต้องเปิดผ่าน localhost หรือ HTTPS)'); },
            { enableHighAccuracy: true, timeout: 10000 }
        );
    });
});
</script>

</body>
</html>