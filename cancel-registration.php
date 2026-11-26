
<?php
session_start();

require_once __DIR__ . "/db.php";

header("Content-Type: application/json; charset=UTF-8");

function respond($success, $message, $extra = []) {
    echo json_encode(array_merge([
        "success" => $success,
        "message" => $message
    ], $extra));
    exit;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    respond(false, "Invalid request method.");
}

if (!isset($_SESSION["student_id"])) {
    http_response_code(401);
    respond(false, "Please login first.");
}

$studentId = (int) $_SESSION["student_id"];

$registrationId = filter_input(
    INPUT_POST,
    "registrationId",
    FILTER_VALIDATE_INT
);

$csrfToken = $_POST["csrfToken"] ?? "";

if (!$registrationId || $registrationId < 1) {
    respond(false, "Invalid registration.");
}

if (
    empty($_SESSION["student_cancellation_csrf"]) ||
    !hash_equals($_SESSION["student_cancellation_csrf"], $csrfToken)
) {
    respond(false, "Security verification failed. Refresh the page.");
}

try {

    $roleStmt = $pdo->prepare("
        SELECT role
        FROM students
        WHERE id = ?
        LIMIT 1
    ");

    $roleStmt->execute([$studentId]);
    $role = $roleStmt->fetchColumn();

    if ($role !== "student") {
        respond(false, "Only students can cancel registrations.");
    }

    $pdo->beginTransaction();

    $lookupStmt = $pdo->prepare("
        SELECT event_id
        FROM event_registrations
        WHERE id = ? AND student_id = ?
        LIMIT 1
    ");

    $lookupStmt->execute([$registrationId, $studentId]);
    $eventId = $lookupStmt->fetchColumn();

    if (!$eventId) {
        $pdo->rollBack();
        respond(false, "Registration not found.");
    }

    $eventStmt = $pdo->prepare("
        SELECT id, total_seats, registration_open
        FROM events
        WHERE id = ?
        FOR UPDATE
    ");

    $eventStmt->execute([(int) $eventId]);
    $event = $eventStmt->fetch(PDO::FETCH_ASSOC);

    if (!$event) {
        $pdo->rollBack();
        respond(false, "Event not found.");
    }

    $registrationStmt = $pdo->prepare("
        SELECT id, status
        FROM event_registrations
        WHERE id = ?
          AND student_id = ?
          AND event_id = ?
        FOR UPDATE
    ");

    $registrationStmt->execute([
        $registrationId,
        $studentId,
        (int) $eventId
    ]);

    $registration = $registrationStmt->fetch(PDO::FETCH_ASSOC);

    if (!$registration) {
        $pdo->rollBack();
        respond(false, "Registration not found.");
    }

    if ((int) $event["registration_open"] !== 1) {
        $pdo->rollBack();
        respond(false, "Registration is closed. Cancellation is not allowed.");
    }

    $oldStatus = $registration["status"];

    if (!in_array($oldStatus, ["Approved", "Waiting List"], true)) {
        $pdo->rollBack();
        respond(false, "This registration cannot be cancelled.");
    }

    $cancelStmt = $pdo->prepare("
        UPDATE event_registrations
        SET status = 'Cancelled',
            cancel_reason = 'student'
        WHERE id = ?
    ");

    $cancelStmt->execute([$registrationId]);

    $promoted = false;

    if ($oldStatus === "Approved" && $event["total_seats"] !== null) {

        $approvedCountStmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM event_registrations
            WHERE event_id = ?
              AND status = 'Approved'
        ");

        $approvedCountStmt->execute([(int) $eventId]);
        $approvedCount = (int) $approvedCountStmt->fetchColumn();

        $capacity = (int) $event["total_seats"];

        if ($approvedCount < $capacity) {

            $waitingStmt = $pdo->prepare("
                SELECT id
                FROM event_registrations
                WHERE event_id = ?
                  AND status = 'Waiting List'
                ORDER BY registration_date ASC, id ASC
                LIMIT 1
                FOR UPDATE
            ");

            $waitingStmt->execute([(int) $eventId]);
            $waitingId = $waitingStmt->fetchColumn();

            if ($waitingId) {

                $promoteStmt = $pdo->prepare("
                    UPDATE event_registrations
                    SET status = 'Approved',
                        cancel_reason = NULL
                    WHERE id = ?
                      AND status = 'Waiting List'
                ");

                $promoteStmt->execute([(int) $waitingId]);

                $promoted = $promoteStmt->rowCount() > 0;
            }
        }
    }

    $pdo->commit();

    respond(
        true,
        $promoted
            ? "Registration cancelled. The next waiting-list student has been approved."
            : "Your registration has been cancelled."
    );

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log("Registration cancellation error: " . $e->getMessage());

    http_response_code(500);
    respond(false, "Something went wrong. Please try again.");
}
