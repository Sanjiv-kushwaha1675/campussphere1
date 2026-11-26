
<?php
session_start();

require_once __DIR__ . "/db.php";

header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

// Check login
if (!isset($_SESSION["student_id"])) {
    header("Location: login.html");
    exit;
}

$studentId = (int) $_SESSION["student_id"];

// Verify current account and role from database
try {
    $userStmt = $pdo->prepare(
        "SELECT id, name, role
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

    $_SESSION["student_role"] = $role;
    $_SESSION["student_name"] = $currentUser["name"];

} catch (PDOException $e) {
    error_log("Delete event role verification error: " . $e->getMessage());
    http_response_code(500);
    exit("Unable to verify your account.");
}

// Only POST requests are allowed
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    exit("Method Not Allowed");
}

// CSRF security check
if (
    empty($_SESSION["delete_event_csrf"]) ||
    empty($_POST["csrf_token"]) ||
    !hash_equals(
        $_SESSION["delete_event_csrf"],
        (string) $_POST["csrf_token"]
    )
) {
    http_response_code(403);
    exit("Invalid security token. Reload the page and try again.");
}

// Validate event ID
$id = filter_input(INPUT_POST, "id", FILTER_VALIDATE_INT);

if (!$id || $id < 1) {
    http_response_code(400);
    exit("Invalid event ID.");
}

try {

    // Start transaction
    $pdo->beginTransaction();

    // Check event existence and lock row
    $checkStmt = $pdo->prepare(
        "SELECT id
         FROM events
         WHERE id = ?
         FOR UPDATE"
    );

    $checkStmt->execute([$id]);
    $event = $checkStmt->fetch(PDO::FETCH_ASSOC);

    if (!$event) {
        $pdo->rollBack();
        http_response_code(404);
        exit("Event not found.");
    }

    // Coordinator permission checks
    if ($role === "coordinator") {

        // Check delete permission
        $permissionStmt = $pdo->prepare(
            "SELECT can_delete_events
             FROM coordinator_permissions
             WHERE coordinator_id = ?
             LIMIT 1"
        );

        $permissionStmt->execute([$studentId]);
        $permission = $permissionStmt->fetch(PDO::FETCH_ASSOC);

        if (
            !$permission ||
            (int) $permission["can_delete_events"] !== 1
        ) {
            $pdo->rollBack();
            http_response_code(403);
            exit("You do not have permission to delete events.");
        }

        // Check event assignment
        $assignmentStmt = $pdo->prepare(
            "SELECT id
             FROM coordinator_event_assignments
             WHERE coordinator_id = ?
               AND event_id = ?
             LIMIT 1"
        );

        $assignmentStmt->execute([$studentId, $id]);

        if (!$assignmentStmt->fetch()) {
            $pdo->rollBack();
            http_response_code(403);
            exit("This event is not assigned to your account.");
        }
    }

    // Main Coordinator can delete any event.

    // Delete linked registrations
    $registrationDeleteStmt = $pdo->prepare(
        "DELETE FROM event_registrations
         WHERE event_id = ?"
    );

    $registrationDeleteStmt->execute([$id]);

    // Delete linked coordinator assignments
    $assignmentDeleteStmt = $pdo->prepare(
        "DELETE FROM coordinator_event_assignments
         WHERE event_id = ?"
    );

    $assignmentDeleteStmt->execute([$id]);

    // Delete event
    $deleteStmt = $pdo->prepare(
        "DELETE FROM events
         WHERE id = ?"
    );

    $deleteStmt->execute([$id]);

    // Commit transaction
    $pdo->commit();

    // Rotate CSRF token
    $_SESSION["delete_event_csrf"] = bin2hex(random_bytes(32));

    header("Location: coordinator-dashboard.php?event_deleted=1");
    exit;

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log("Delete event error: " . $e->getMessage());

    http_response_code(500);
    exit("Unable to delete this event. Please check the database constraints.");
}
