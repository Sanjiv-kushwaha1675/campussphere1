<?php

// Enable stronger session protection before starting session.
ini_set("session.use_strict_mode", "1");
ini_set("session.use_only_cookies", "1");

$isHttps = (
    isset($_SERVER["HTTPS"]) &&
    $_SERVER["HTTPS"] !== "off"
);

session_set_cookie_params([
    "lifetime" => 0,
    "path" => "/",
    "secure" => $isHttps,
    "httponly" => true,
    "samesite" => "Lax"
]);

session_start();

header("Content-Type: application/json; charset=UTF-8");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

require_once __DIR__ . "/db.php";

// Allow only POST requests.
if ($_SERVER["REQUEST_METHOD"] !== "POST") {

    http_response_code(405);

    echo json_encode([
        "success" => false,
        "message" => "Invalid request method."
    ]);

    exit;
}

// Get login details.
$email = trim($_POST["email"] ?? "");
$password = $_POST["password"] ?? "";

if ($email === "" || $password === "") {

    http_response_code(400);

    echo json_encode([
        "success" => false,
        "message" => "Please enter your email and password."
    ]);

    exit;
}

try {

    // Find account using the submitted email.
    $sql = "
        SELECT id, name, roll_number, email, password, role
        FROM students
        WHERE email = :email
        LIMIT 1
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        "email" => $email
    ]);

    $student = $stmt->fetch(PDO::FETCH_ASSOC);

    // Verify account and password.
    if (
        !$student ||
        !password_verify($password, $student["password"])
    ) {

        http_response_code(401);

        echo json_encode([
            "success" => false,
            "message" => "Invalid email or password."
        ]);

        exit;
    }

    // Verify current account role from database.
    $allowedRoles = [
        "student",
        "coordinator",
        "main_coordinator"
    ];

    $role = strtolower(trim($student["role"] ?? ""));

    if (!in_array($role, $allowedRoles, true)) {

        http_response_code(403);

        echo json_encode([
            "success" => false,
            "message" => "This account is not permitted to log in."
        ]);

        exit;
    }

    // Regenerate session ID after successful authentication.
    session_regenerate_id(true);
    // Clear old session-specific CSRF tokens after login.
unset(
    $_SESSION["student_registration_csrf"],
    $_SESSION["registration_csrf"],
    $_SESSION["delete_event_csrf"]
);
    // Store authenticated user's information.
    $_SESSION["student_id"] = $student["id"];
    $_SESSION["student_name"] = $student["name"];
    $_SESSION["student_roll"] = $student["roll_number"];
    $_SESSION["student_email"] = $student["email"];
    $_SESSION["student_role"] = $role;

    echo json_encode([
        "success" => true,
        "message" => "Login successful!",
        "role" => $role
    ]);

    exit;

} catch (PDOException $e) {

    error_log("Login database error: " . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        "success" => false,
        "message" => "A server error occurred. Please try again."
    ]);

    exit;
}
?>