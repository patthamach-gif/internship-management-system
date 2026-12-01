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
                ระบบบันทึกการปฏิบัติงานของนักศึกษาฝึกงาน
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
                <span class="nav-text">หน้าหลัก</span>
            </a>

            <a
                href="students.php"
                class="sidebar-link <?= sidebarActive('students.php', $currentPage) ?>"
            >
                <span class="nav-text">ข้อมูลนักศึกษาฝึกงาน</span>
            </a>

            <a
                href="attendance.php"
                class="sidebar-link <?= sidebarActive('attendance.php', $currentPage) ?>"
            >
                <span class="nav-text">บันทึกเวลาเข้า-ออก</span>
            </a>

            <a
                href="daily_logs.php"
                class="sidebar-link <?= sidebarActive('daily_logs.php', $currentPage) ?>"
            >
                <span class="nav-text">บันทึกการปฏิบัติงาน</span>
            </a>

            <a
                href="leave_records.php"
                class="sidebar-link <?= sidebarActive('leave_records.php', $currentPage) ?>"
            >
                <span class="nav-text">ข้อมูลการลา</span>
            </a>

            <a
                href="settings.php"
                class="sidebar-link <?= sidebarActive('settings.php', $currentPage) ?>"
            >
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
                <span class="nav-text">หน้าหลัก</span>
            </a>

            <a
                href="students.php"
                class="sidebar-link <?= sidebarActive('students.php', $currentPage) ?>"
            >
                <span class="nav-text">ข้อมูลนักศึกษาฝึกงาน</span>
            </a>

            <a
                href="attendance.php"
                class="sidebar-link <?= sidebarActive('attendance.php', $currentPage) ?>"
            >
                <span class="nav-text">บันทึกเวลาเข้า-ออก</span>
            </a>

            <a
                href="daily_logs.php"
                class="sidebar-link <?= sidebarActive('daily_logs.php', $currentPage) ?>"
            >
                <span class="nav-text">บันทึกการปฏิบัติงาน</span>
            </a>

            <a
                href="leave_records.php"
                class="sidebar-link <?= sidebarActive('leave_records.php', $currentPage) ?>"
            >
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
                <span class="nav-text">หน้าหลัก</span>
            </a>

            <a
                href="attendance.php"
                class="sidebar-link <?= sidebarActive('attendance.php', $currentPage) ?>"
            >
                <span class="nav-text">บันทึกเวลาเข้า-ออก</span>
            </a>

            <a
                href="daily_logs.php"
                class="sidebar-link <?= sidebarActive('daily_logs.php', $currentPage) ?>"
            >
                <span class="nav-text">บันทึกการปฏิบัติงาน</span>
            </a>

            <a
                href="leave_records.php"
                class="sidebar-link <?= sidebarActive('leave_records.php', $currentPage) ?>"
            >
                <span class="nav-text">บันทึกการลา</span>
            </a>

            <a
                href="internship_history.php"
                class="sidebar-link <?= sidebarActive('internship_history.php', $currentPage) ?>"
            >
                <span class="nav-text">ประวัติการฝึกงาน</span>
            </a>

            <a
                href="profile.php"
                class="sidebar-link <?= sidebarActive('profile.php', $currentPage) ?>"
            >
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