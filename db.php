<?php
date_default_timezone_set('Asia/Bangkok');

$host = "localhost";
$dbname = "internship_db";
$username = "root";
$password = "";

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

    /*
     * เปลี่ยนสถานะนักศึกษาที่พ้นวันสิ้นสุดการฝึกงานแล้วให้เป็น "สิ้นสุดการฝึกงาน" อัตโนมัติ
     * - วันสุดท้ายของการฝึกงานยังนับเป็นกำลังฝึกงาน (ใช้ < ไม่ใช่ <=)
     * - ไม่แตะสถานะ "ยกเลิก"
     * - ถ้าอัปเดตไม่สำเร็จ ให้บันทึก log แล้วทำงานต่อ ไม่ให้ทั้งระบบล่ม
     */
    try {
        $autoEnd = $pdo->prepare("
            UPDATE students
            SET status = 'สิ้นสุดการฝึกงาน'
            WHERE status = 'กำลังฝึกงาน'
              AND end_date < :today
        ");
        $autoEnd->execute(['today' => date('Y-m-d')]);
    } catch (Throwable $e) {
        error_log('Auto end internship error: ' . $e->getMessage());
    }

} catch (PDOException $e) {

    error_log($e->getMessage());

    die("ไม่สามารถเชื่อมต่อฐานข้อมูลได้");

}