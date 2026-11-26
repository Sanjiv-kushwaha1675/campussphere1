
<?php
session_start();

require_once __DIR__ . "/db.php";

header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");

function redirectWithMessage($message, $type = "error"): void
{
    $key = $type === "success" ? "registration_message" : "error";

    header(
        "Location: coordinator-dashboard.php?" .
        $key . "=" . urlencode($message)
    );
    exit;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    exit("Invalid request method.");
}

if (!isset($_SESSION["student_id"])) {
    header("Location: login.html");
    exit;
}

$studentId = (int) $_SESSION["student_id"];
$eventId = filter_input(INPUT_POST, "event_id", FILTER_VALIDATE_INT);
$action = $_POST["action"] ?? "";
$csrfToken = $_POST["csrf_token"] ?? "";

if (
    !$eventId ||
    $eventId < 1 ||
    !in_array($action, ["open", "close"], true)
) {
    redirectWithMessage("Invalid event request.");
}

if (
    empty($_SESSION["event_capacity_csrf"]) ||
    !is_string($csrfToken) ||
    !hash_equals($_SESSION["event_capacity_csrf"], $csrfToken)
) {
    redirectWithMessage("Security verification failed. Please refresh the page.");
}

try {

    // Verify current role from database.
    $userStmt = $pdo->prepare("
        SELECT role
        FROM students
        WHERE id = ?
        LIMIT 1
    ");

    $userStmt->execute([$studentId]);
    $role = $userStmt->fetchColumn();

    $role = strtolower(trim((string) $role));

    $isMainCoordinator = ($role === "main_coordinator");
    $isCoordinator = ($role === "coordinator");

    if (!$isMainCoordinator && !$isCoordinator) {
        redirectWithMessage("You are not authorized to manage registration.");
    }

    // Assigned coordinators need Edit Events permission.
    if ($isCoordinator) {

        $permissionStmt = $pdo->prepare("
            SELECT can_edit_events
            FROM coordinator_permissions
            WHERE coordinator_id = ?
            LIMIT 1
        ");

        $permissionStmt->execute([$studentId]);
        $canEditEvents = $permissionStmt->fetchColumn();

        if ((int) $canEditEvents !== 1) {
            redirectWithMessage(
                "You do not have permission to manage event registration."
            );
        }

        $assignmentStmt = $pdo->prepare("
            SELECT id
            FROM coordinator_event_assignments
            WHERE coordinator_id = ?
              AND event_id = ?
            LIMIT 1
        ");

        $assignmentStmt->execute([$studentId, $eventId]);

        if (!$assignmentStmt->fetchColumn()) {
            redirectWithMessage("This event is not assigned to you.");
        }
    }

    $pdo->beginTransaction();

    // Lock event first to maintain consistent locking order.
    $eventStmt = $pdo->prepare("
        SELECT id, total_seats, registration_open
        FROM events
        WHERE id = ?
        LIMIT 1
        FOR UPDATE
    ");

    $eventStmt->execute([$eventId]);
    $event = $eventStmt->fetch(PDO::FETCH_ASSOC);

    if (!$event) {
        $pdo->rollBack();
        redirectWithMessage("Event not found.");
    }

    // OPEN REGISTRATION
    if ($action === "open") {

        if (
            $event["total_seats"] === null ||
            (int) $event["total_seats"] < 1
        ) {
            $pdo->rollBack();

            redirectWithMessage(
                "Please set a valid seat capacity before opening registration."
            );
        }

        if ((int) $event["registration_open"] === 1) {
            $pdo->rollBack();
            redirectWithMessage("Registration is already open.");
        }

        $openStmt = $pdo->prepare("
            UPDATE events
            SET registration_open = 1
            WHERE id = ?
        ");

        $openStmt->execute([$eventId]);

        $pdo->commit();

        redirectWithMessage(
            "Event registration opened successfully.",
            "success"
        );
    }

    // CLOSE REGISTRATION
    if ((int) $event["registration_open"] !== 1) {
        $pdo->rollBack();
        redirectWithMessage("Registration is already closed.");
    }

    $capacity = $event["total_seats"] === null
        ? 0
        : (int) $event["total_seats"];

    // Count currently approved registrations.
    $approvedStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM event_registrations
        WHERE event_id = ?
          AND status = 'Approved'
    ");

    $approvedStmt->execute([$eventId]);
    $approvedCount = (int) $approvedStmt->fetchColumn();

    // Fill available seats from the FIFO waiting list.
    $availableSeats = max(0, $capacity - $approvedCount);

    if ($availableSeats > 0) {

        $waitingStmt = $pdo->prepare("
            SELECT id
            FROM event_registrations
            WHERE event_id = ?
              AND status = 'Waiting List'
            ORDER BY registration_date ASC, id ASC
            LIMIT " . (int) $availableSeats . "
            FOR UPDATE
        ");

        $waitingStmt->execute([$eventId]);
        $waitingIds = $waitingStmt->fetchAll(PDO::FETCH_COLUMN);

        if (!empty($waitingIds)) {

            $placeholders = implode(
                ",",
                array_fill(0, count($waitingIds), "?")
            );

            $promoteStmt = $pdo->prepare("
                UPDATE event_registrations
                SET
                    status = 'Approved',
                    cancel_reason = NULL
                WHERE event_id = ?
                  AND status = 'Waiting List'
                  AND id IN ($placeholders)
            ");

            $promoteStmt->execute(
                array_merge([$eventId], $waitingIds)
            );
        }
    }

    // Cancel all remaining waiting-list registrations.
    $cancelWaitingStmt = $pdo->prepare("
        UPDATE event_registrations
        SET
            status = 'Cancelled',
            cancel_reason = 'registration_closed'
        WHERE event_id = ?
          AND status = 'Waiting List'
    ");

    $cancelWaitingStmt->execute([$eventId]);

    // Finally close registration.
    $closeStmt = $pdo->prepare("
        UPDATE events
        SET registration_open = 0
        WHERE id = ?
    ");

    $closeStmt->execute([$eventId]);

    $pdo->commit();

    redirectWithMessage(
        "Registration closed successfully. Available seats were filled from the waiting list.",
        "success"
    );

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log("Toggle event registration error: " . $e->getMessage());

    redirectWithMessage("Something went wrong. Please try again.");
}
