
<?php
session_start();

header("Content-Type: application/json; charset=UTF-8");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

if (!isset($_SESSION["student_id"])) {
    http_response_code(401);

    echo json_encode([
        "success" => false,
        "message" => "Please log in with your student account."
    ]);
    exit;
}

require_once __DIR__ . "/db.php";

try {
    $sql = "SELECT id, name, roll_number, email, department, role
            FROM students
            WHERE id = :id
            LIMIT 1";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        "id" => (int) $_SESSION["student_id"]
    ]);

    $student = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$student || $student["role"] !== "student") {
        http_response_code(401);

        echo json_encode([
            "success" => false,
            "message" => "Student account not found or student access is no longer available. Please log in again."
        ]);
        exit;
    }

    $_SESSION["student_name"] = $student["name"];
    $_SESSION["student_roll"] = $student["roll_number"];
    $_SESSION["student_email"] = $student["email"];
    $_SESSION["student_role"] = $student["role"];

    echo json_encode([
        "success" => true,
        "student" => [
            "name" => $student["name"],
            "rollNumber" => $student["roll_number"],
            "email" => $student["email"],
            "department" => $student["department"]
        ]
    ], JSON_UNESCAPED_UNICODE);

} catch (PDOException $e) {
    error_log("Student details error: " . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        "success" => false,
        "message" => "Unable to load student details. Please try again."
    ], JSON_UNESCAPED_UNICODE);
}
