
<?php
date_default_timezone_set('Asia/Bangkok');

$host = "sql111.infinityfree.com";
$dbname = "if0_43582716_internship_db";
$username = "if0_43582716";
$password = "1TPmMYCkQxbM8";

try {
    $pdo = new PDO(
        "mysql:host=$host;dbname=$dbname;charset=utf8mb4",
        $username,
        $password
    );

    $pdo->setAttribute(
        PDO::ATTR_ERRMODE,
        PDO::ERRMODE_EXCEPTION
    );

    $pdo->setAttribute(
        PDO::ATTR_DEFAULT_FETCH_MODE,
        PDO::FETCH_ASSOC
    );

    $pdo->setAttribute(
        PDO::ATTR_EMULATE_PREPARES,
        false
    );

    try {
        $autoEnd = $pdo->prepare("
            UPDATE students
            SET status = 'สิ้นสุดการฝึกงาน'
            WHERE status = 'กำลังฝึกงาน'
              AND end_date < :today
        ");

        $autoEnd->execute([
            'today' => date('Y-m-d')
        ]);

    } catch (Throwable $e) {
        error_log('Auto end internship error: ' . $e->getMessage());
    }

} catch (PDOException $e) {
    error_log($e->getMessage());
    die("ไม่สามารถเชื่อมต่อฐานข้อมูลได้");
}
