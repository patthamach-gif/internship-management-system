<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (empty($_SESSION['user_id'])) {
    header('Location: index.php');
    exit;
}

$role = $_SESSION['role'] ?? '';
$currentPage = basename($_SERVER['PHP_SELF']);

if (!in_array($role, ['Admin', 'Staff', 'Student'], true)) {
    header('Location: index.php');
    exit;
}

// CSRF Token สำหรับออกจากระบบ
if (empty($_SESSION['dashboard_csrf'])) {
    $_SESSION['dashboard_csrf'] = bin2hex(random_bytes(32));
}

function sidebarActive($pages, $currentPage)
{
    return in_array($currentPage, (array)$pages, true)
        ? 'active'
        : '';
}

// ไอคอนเมนู (สไตล์เส้นบาง ขนาดเท่ากันทุกอัน)
function sidebarIcon($name)
{
    $icons = [
        'dashboard'  => '<rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/>',
        'students'   => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'attendance' => '<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>',
        'logs'       => '<rect x="8" y="2" width="8" height="4" rx="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="M12 11h4M12 16h4M8 11h.01M8 16h.01"/>',
        'leave'      => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/><path d="m9.5 14 5 5M14.5 14l-5 5"/>',
        'settings'   => '<path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"/><circle cx="12" cy="12" r="3"/>',
        'history'    => '<path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l4 2"/>',
        'profile'    => '<path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
        'logout'     => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/>',
    ];

    return '<svg class="nav-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" '
         . 'stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
         . ($icons[$name] ?? '') . '</svg>';
}
?>

<!-- ปุ่มเปิด Sidebar บนมือถือ -->
<button
    type="button"
    class="mobile-menu-btn"
    id="mobileMenuBtn"
    aria-label="เปิดเมนู"
    aria-controls="sidebar"
    aria-expanded="false"
>
    <span></span>
    <span></span>
    <span></span>
</button>

<!-- พื้นหลังสำหรับปิด Sidebar บนมือถือ -->
<div class="sidebar-overlay" id="sidebarOverlay"></div>

<!-- Sidebar -->
<aside class="sidebar" id="sidebar">

    <!-- ส่วนโลโก้และชื่อระบบ -->
    <div class="sidebar-brand">

        <!-- ไอคอนเดียวกับหน้าเข้าสู่ระบบ -->
        <div class="sidebar-brand-emblem">

            <svg
                viewBox="0 0 100 100"
                fill="none"
                xmlns="http://www.w3.org/2000/svg"
                aria-hidden="true"
            >
                <path
                    d="M50 5L84 17V45C84 67 70 84 50 95C30 84 16 67 16 45V17L50 5Z"
                    stroke="#DCEEFF"
                    stroke-width="3.5"
                />

                <path
                    d="M50 14L76 23V45C76 62 66 75 50 85C34 75 24 62 24 45V23L50 14Z"
                    stroke="#8FC8FF"
                    stroke-width="1.5"
                />

                <path
                    d="M33 65V43L50 32L67 43V65"
                    stroke="#FFFFFF"
                    stroke-width="3"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                />

                <path
                    d="M28 65H72M40 65V48M50 65V48M60 65V48"
                    stroke="#FFFFFF"
                    stroke-width="3"
                    stroke-linecap="round"
                />

                <path
                    d="M45 32L50 23L55 32"
                    stroke="#8FC8FF"
                    stroke-width="2.5"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                />
            </svg>

        </div>

        <div class="sidebar-brand-text">

            <div class="sidebar-brand-title">
                ระบบบันทึกการปฏิบัติงานนักศึกษาฝึกงาน
            </div>

            <div class="sidebar-brand-subtitle">
                ศูนย์พิสูจน์หลักฐาน 3
            </div>

        </div>

    </div>

    <!-- เมนู Admin -->
    <?php if ($role === 'Admin'): ?>

        <nav class="sidebar-nav">

            <a
                href="dashboard.php"
                class="sidebar-link <?= sidebarActive('dashboard.php', $currentPage) ?>"
            >
                <?= sidebarIcon('dashboard') ?>
                <span class="nav-text">หน้าหลัก</span>
            </a>

            <a
                href="students.php"
                class="sidebar-link <?= sidebarActive('students.php', $currentPage) ?>"
            >
                <?= sidebarIcon('students') ?>
                <span class="nav-text">ข้อมูลนักศึกษาฝึกงาน</span>
            </a>

            <a
                href="attendance.php"
                class="sidebar-link <?= sidebarActive('attendance.php', $currentPage) ?>"
            >
                <?= sidebarIcon('attendance') ?>
                <span class="nav-text">บันทึกเวลาเข้า-ออก</span>
            </a>

            <a
                href="daily_logs.php"
                class="sidebar-link <?= sidebarActive('daily_logs.php', $currentPage) ?>"
            >
                <?= sidebarIcon('logs') ?>
                <span class="nav-text">บันทึกการปฏิบัติงาน</span>
            </a>

            <a
                href="leave_records.php"
                class="sidebar-link <?= sidebarActive('leave_records.php', $currentPage) ?>"
            >
                <?= sidebarIcon('leave') ?>
                <span class="nav-text">ข้อมูลการลา</span>
            </a>

            <a
                href="settings.php"
                class="sidebar-link <?= sidebarActive('settings.php', $currentPage) ?>"
            >
                <?= sidebarIcon('settings') ?>
                <span class="nav-text">ตั้งค่าระบบ</span>
            </a>

        </nav>

    <!-- เมนู Staff (เจ้าหน้าที่ / พี่เลี้ยงประจำแผนก) -->
    <?php elseif ($role === 'Staff'): ?>

        <nav class="sidebar-nav">

            <a
                href="dashboard.php"
                class="sidebar-link <?= sidebarActive('dashboard.php', $currentPage) ?>"
            >
                <?= sidebarIcon('dashboard') ?>
                <span class="nav-text">หน้าหลัก</span>
            </a>

            <a
                href="students.php"
                class="sidebar-link <?= sidebarActive('students.php', $currentPage) ?>"
            >
                <?= sidebarIcon('students') ?>
                <span class="nav-text">ข้อมูลนักศึกษาฝึกงาน</span>
            </a>

            <a
                href="attendance.php"
                class="sidebar-link <?= sidebarActive('attendance.php', $currentPage) ?>"
            >
                <?= sidebarIcon('attendance') ?>
                <span class="nav-text">บันทึกเวลาเข้า-ออก</span>
            </a>

            <a
                href="daily_logs.php"
                class="sidebar-link <?= sidebarActive('daily_logs.php', $currentPage) ?>"
            >
                <?= sidebarIcon('logs') ?>
                <span class="nav-text">บันทึกการปฏิบัติงาน</span>
            </a>

            <a
                href="leave_records.php"
                class="sidebar-link <?= sidebarActive('leave_records.php', $currentPage) ?>"
            >
                <?= sidebarIcon('leave') ?>
                <span class="nav-text">ข้อมูลการลา</span>
            </a>

        </nav>

    <!-- เมนู Student -->
    <?php elseif ($role === 'Student'): ?>

        <nav class="sidebar-nav">

            <a
                href="dashboard.php"
                class="sidebar-link <?= sidebarActive('dashboard.php', $currentPage) ?>"
            >
                <?= sidebarIcon('dashboard') ?>
                <span class="nav-text">หน้าหลัก</span>
            </a>

            <a
                href="attendance.php"
                class="sidebar-link <?= sidebarActive('attendance.php', $currentPage) ?>"
            >
                <?= sidebarIcon('attendance') ?>
                <span class="nav-text">บันทึกเวลาเข้า-ออก</span>
            </a>

            <a
                href="daily_logs.php"
                class="sidebar-link <?= sidebarActive('daily_logs.php', $currentPage) ?>"
            >
                <?= sidebarIcon('logs') ?>
                <span class="nav-text">บันทึกการปฏิบัติงาน</span>
            </a>

            <a
                href="leave_records.php"
                class="sidebar-link <?= sidebarActive('leave_records.php', $currentPage) ?>"
            >
                <?= sidebarIcon('leave') ?>
                <span class="nav-text">บันทึกการลา</span>
            </a>

            <a
                href="internship_history.php"
                class="sidebar-link <?= sidebarActive('internship_history.php', $currentPage) ?>"
            >
                <?= sidebarIcon('history') ?>
                <span class="nav-text">ประวัติการฝึกงาน</span>
            </a>

            <a
                href="profile.php"
                class="sidebar-link <?= sidebarActive('profile.php', $currentPage) ?>"
            >
                <?= sidebarIcon('profile') ?>
                <span class="nav-text">ข้อมูลส่วนตัว</span>
            </a>

        </nav>

    <?php endif; ?>

    <!-- ส่วนออกจากระบบ -->
    <div class="sidebar-footer">

        <form
            action="logout.php"
            method="POST"
            onsubmit="return confirm('คุณต้องการออกจากระบบใช่หรือไม่?');"
        >

            <input
                type="hidden"
                name="csrf_token"
                value="<?= htmlspecialchars(
                    $_SESSION['dashboard_csrf'],
                    ENT_QUOTES,
                    'UTF-8'
                ) ?>"
            >

            <button type="submit" class="sidebar-logout">
                <?= sidebarIcon('logout') ?>
                <span class="nav-text">ออกจากระบบ</span>
            </button>

        </form>

    </div>

</aside>

<script>
document.addEventListener('DOMContentLoaded', function () {

    const sidebar = document.getElementById('sidebar');
    const menuBtn = document.getElementById('mobileMenuBtn');
    const overlay = document.getElementById('sidebarOverlay');

    if (!sidebar || !menuBtn || !overlay) {
        return;
    }

    function openSidebar() {
        sidebar.classList.add('open');
        overlay.classList.add('show');
        document.body.classList.add('sidebar-open');
        menuBtn.setAttribute('aria-expanded', 'true');
    }

    function closeSidebar() {
        sidebar.classList.remove('open');
        overlay.classList.remove('show');
        document.body.classList.remove('sidebar-open');
        menuBtn.setAttribute('aria-expanded', 'false');
    }

    menuBtn.addEventListener('click', function () {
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