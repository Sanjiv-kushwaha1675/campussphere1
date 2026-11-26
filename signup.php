
<?php

header("Content-Type: application/json; charset=UTF-8");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

require_once __DIR__ . "/db.php";

// Only POST requests are allowed.
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);

    echo json_encode([
        "success" => false,
        "message" => "Invalid request method."
    ]);

    exit;
}

// Read form data.
$name = trim($_POST["fullName"] ?? "");
$rollNumber = trim($_POST["studentId"] ?? "");
$email = trim($_POST["email"] ?? "");
$department = trim($_POST["department"] ?? "");
$password = $_POST["password"] ?? "";
$confirmPassword = $_POST["confirmPassword"] ?? "";

// Validate required fields.
if (
    $name === "" ||
    $rollNumber === "" ||
    $email === "" ||
    $department === "" ||
    $password === "" ||
    $confirmPassword === ""
) {
    http_response_code(400);

    echo json_encode([
        "success" => false,
        "message" => "Please fill in all required fields."
    ]);

    exit;
}

// Validate text lengths.
if (
    strlen($name) > 150 ||
    strlen($rollNumber) > 50 ||
    strlen($email) > 254 ||
    strlen($department) > 100
) {
    http_response_code(400);

    echo json_encode([
        "success" => false,
        "message" => "One or more fields exceed the allowed length."
    ]);

    exit;
}

// Validate email.
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);

    echo json_encode([
        "success" => false,
        "message" => "Please enter a valid email address."
    ]);

    exit;
}

// Validate password confirmation.
if ($password !== $confirmPassword) {
    http_response_code(400);

    echo json_encode([
        "success" => false,
        "message" => "The passwords do not match."
    ]);

    exit;
}

// Validate password length.
$passwordLength = strlen($password);

if ($passwordLength < 8 || $passwordLength > 72) {
    http_response_code(400);

    echo json_encode([
        "success" => false,
        "message" => "Password must be between 8 and 72 bytes."
    ]);

    exit;
}

// Hash password before saving.
$hashedPassword = password_hash(
    $password,
    PASSWORD_DEFAULT
);

try {

    // Every public signup creates a Student account.
    $sql = "INSERT INTO students
            (name, roll_number, email, department, password, role)
            VALUES
            (:name, :roll_number, :email, :department, :password, 'student')";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        ":name" => $name,
        ":roll_number" => $rollNumber,
        ":email" => $email,
        ":department" => $department,
        ":password" => $hashedPassword
    ]);

    http_response_code(201);

    echo json_encode([
        "success" => true,
        "message" => "Account created successfully!"
    ]);

} catch (PDOException $e) {

    // Duplicate email or roll number.
    if ($e->getCode() === "23000") {

        http_response_code(409);

        echo json_encode([
            "success" => false,
            "message" => "This email or college roll number is already registered."
        ]);

    } else {

        // Keep database details in server logs only.
        error_log("Signup error: " . $e->getMessage());

        http_response_code(500);

        echo json_encode([
            "success" => false,
            "message" => "Unable to create account. Please try again."
        ]);
    }
}

?>
