<?php
session_start();

require_once __DIR__ . "/db.php";

header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

/* Check login */
if (!isset($_SESSION["student_id"])) {
    header("Location: login.html");
    exit;
}

$studentId = (int) $_SESSION["student_id"];

/* Verify current role directly from database */
try {
    $userStmt = $pdo->prepare(
        "SELECT id, role
         FROM students
         WHERE id = ?
         LIMIT 1"
    );

    $userStmt->execute([$studentId]);
    $currentUser = $userStmt->fetch(PDO::FETCH_ASSOC);

    if (!$currentUser) {
        $_SESSION = [];
        session_destroy();

        header("Location: login.html");
        exit;
    }

    $role = strtolower(trim($currentUser["role"] ?? ""));

    if (!in_array($role, ["coordinator", "main_coordinator"], true)) {
        http_response_code(403);
        exit("Access Denied: Coordinator permission required.");
    }

    /* Refresh session role */
    $_SESSION["student_role"] = $role;

} catch (PDOException $e) {
    error_log("User role verification error: " . $e->getMessage());
    http_response_code(500);
    exit("Unable to verify your account.");
}

/* Only POST requests allowed */
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    exit("Method Not Allowed");
}

/* Verify CSRF token */
if (
    empty($_SESSION["registration_csrf"]) ||
    empty($_POST["csrf_token"]) ||
    !hash_equals(
        $_SESSION["registration_csrf"],
        (string) $_POST["csrf_token"]
    )
) {
    http_response_code(403);
    exit("Invalid security token. Reload the page and try again.");
}

/* Validate registration ID and requested status */
$registrationId = filter_input(
    INPUT_POST,
    "registration_id",
    FILTER_VALIDATE_INT
);

$status = $_POST["status"] ?? "";

$allowedStatuses = ["Registered", "Approved", "Rejected"];

if (!$registrationId || $registrationId < 1) {
    http_response_code(400);
    exit("Invalid registration ID.");
}

if (!in_array($status, $allowedStatuses, true)) {
    http_response_code(400);
    exit("Invalid registration status.");
}

try {
    $pdo->beginTransaction();

    /* Lock and retrieve the registration */
    $registrationStmt = $pdo->prepare(
        "SELECT id, event_id
         FROM event_registrations
         WHERE id = ?
         FOR UPDATE"
    );

    $registrationStmt->execute([$registrationId]);

    $registration = $registrationStmt->fetch(PDO::FETCH_ASSOC);

    if (!$registration) {
        $pdo->rollBack();
        http_response_code(404);
        exit("Registration not found.");
    }

    /* Coordinator-specific permission checks */
    if ($role === "coordinator") {

        /* Check registration management permission */
        $permissionStmt = $pdo->prepare(
            "SELECT can_manage_registrations
             FROM coordinator_permissions
             WHERE coordinator_id = ?
             LIMIT 1"
        );

        $permissionStmt->execute([$studentId]);

        $permission = $permissionStmt->fetch(PDO::FETCH_ASSOC);

        if (
            !$permission ||
            (int) $permission["can_manage_registrations"] !== 1
        ) {
            $pdo->rollBack();
            http_response_code(403);
            exit("You do not have permission to manage registrations.");
        }

        /* Verify that this event is assigned to the Coordinator */
        $assignmentStmt = $pdo->prepare(
            "SELECT id
             FROM coordinator_event_assignments
             WHERE coordinator_id = ?
               AND event_id = ?
             LIMIT 1"
        );

        $assignmentStmt->execute([
            $studentId,
            (int) $registration["event_id"]
        ]);

        if (!$assignmentStmt->fetch()) {
            $pdo->rollBack();
            http_response_code(403);
            exit("This event is not assigned to your account.");
        }
    }

    /* Main Coordinator can manage all registrations */

    /* Update selected registration */
    $updateStmt = $pdo->prepare(
        "UPDATE event_registrations
         SET status = ?
         WHERE id = ?"
    );

    $updateStmt->execute([
        $status,
        $registrationId
    ]);

    $pdo->commit();

    /* Generate a fresh CSRF token on the next dashboard load */
    unset($_SESSION["registration_csrf"]);

    header("Location: coordinator-dashboard.php?registration_updated=1");
    exit;

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log("Registration management error: " . $e->getMessage());

    http_response_code(500);
    exit("Unable to update the registration status.");
}