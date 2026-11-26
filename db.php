<?php

$host = "127.0.0.1";
$port = 3306;
$dbname = "campussphere_db";
$username = "root";
$password = "Mynewpassis1675"; // अपना MySQL password यहाँ डालना

try {
    $pdo = new PDO(
        "mysql:host=$host;port=$port;dbname=$dbname;charset=utf8mb4",
        $username,
        $password
    );

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    http_response_code(500);
    exit("Database Error:" . $e->getMessage());
}
?>