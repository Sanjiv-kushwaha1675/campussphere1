
<?php
session_start();

require_once __DIR__ . "/db.php";

header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");

function redirectWithError(string $message): void
{
    header("Location: coordinator-dashboard.php?error=" . urlencode($message));
    exit;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    exit("Method Not Allowed");
}

if (!isset($_SESSION["student_id"])) {
    redirectWithError("Please login first.");
}

$studentId = (int) $_SESSION["student_id"];

$eventId = filter_input(INPUT_POST, "event_id", FILTER_VALIDATE_INT);
$totalSeats = filter_input(INPUT_POST, "total_seats", FILTER_VALIDATE_INT);

$csrfToken = $_POST["csrf_token"] ?? "";

if (
    empty($_SESSION["event_capacity_csrf"]) ||
    !is_string($csrfToken) ||
    !hash_equals($_SESSION["event_capacity_csrf"], $csrfToken)
) {
    redirectWithError("Invalid security token. Please refresh the page.");
}

if (!$eventId || $eventId < 1) {
    redirectWithError("Invalid event selected.");
}

if ($totalSeats === false || $totalSeats === null || $totalSeats < 1) {
    redirectWithError("Total seats must be a positive whole number.");
}

try {

    // Verify the current role from the database.
    $userStmt = $pdo->prepare("
        SELECT role
        FROM students
        WHERE id = ?
        LIMIT 1
    ");

    $userStmt->execute([$studentId]);
    $user = $userStmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        redirectWithError("User account not found.");
    }

    $role = strtolower(trim($user["role"] ?? ""));

    if (!in_array($role, ["main_coordinator", "coordinator"], true)) {
        http_response_code(403);
        exit("Access Denied.");
    }

    $isMainCoordinator = ($role === "main_coordinator");

    // Assigned Coordinators need Edit Events permission.
    if (!$isMainCoordinator) {

        $permissionStmt = $pdo->prepare("
            SELECT can_edit_events
            FROM coordinator_permissions
            WHERE coordinator_id = ?
            LIMIT 1
        ");

        $permissionStmt->execute([$studentId]);
        $permission = $permissionStmt->fetch(PDO::FETCH_ASSOC);

        if (!$permission || (int) $permission["can_edit_events"] !== 1) {
            http_response_code(403);
            exit("Access Denied: Event editing permission required.");
        }

        $assignmentStmt = $pdo->prepare("
            SELECT id
            FROM coordinator_event_assignments
            WHERE coordinator_id = ?
              AND event_id = ?
            LIMIT 1
        ");

        $assignmentStmt->execute([$studentId, $eventId]);

        if (!$assignmentStmt->fetch()) {
            http_response_code(403);
            exit("Access Denied: This event is not assigned to you.");
        }
    }

    $pdo->beginTransaction();

    // Lock the event first to maintain a consistent locking order.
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
        redirectWithError("Event not found.");
    }

    $oldCapacity = $event["total_seats"] === null
        ? null
        : (int) $event["total_seats"];

    // Update event capacity.
    $updateStmt = $pdo->prepare("
        UPDATE events
        SET total_seats = ?
        WHERE id = ?
    ");

    $updateStmt->execute([$totalSeats, $eventId]);

    $promotedCount = 0;

    // Promote waiting students only when capacity increases
    // and registration is currently open.
    if (
        (int) $event["registration_open"] === 1 &&
        ($oldCapacity === null || $totalSeats > $oldCapacity)
    ) {

        $approvedStmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM event_registrations
            WHERE event_id = ?
              AND status = 'Approved'
        ");

        $approvedStmt->execute([$eventId]);
        $approvedCount = (int) $approvedStmt->fetchColumn();

        $availableSeats = max(0, $totalSeats - $approvedCount);

        if ($availableSeats > 0) {

            // FIFO: oldest waiting registration gets priority.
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

                $promotedCount = $promoteStmt->rowCount();
            }
        }
    }

    $pdo->commit();

    $message = "Event capacity updated successfully.";

    if ($promotedCount > 0) {
        $message .= " " . $promotedCount .
            " waiting-list student(s) automatically approved.";
    }

    header(
        "Location: coordinator-dashboard.php?capacity_updated=" .
        urlencode($message)
    );
    exit;

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log("Event capacity update error: " . $e->getMessage());

    redirectWithError("Unable to update event capacity. Please try again.");
}
