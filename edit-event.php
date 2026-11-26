
<?php
session_start();

require_once __DIR__ . "/db.php";

header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("Expires: 0");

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
    error_log("Edit event role verification error: " . $e->getMessage());
    http_response_code(500);
    exit("Unable to verify your account.");
}

// Load categories from database
try {
    $categoryStmt = $pdo->query(
        "SELECT id, name
         FROM categories
         ORDER BY name ASC"
    );

    $categories = $categoryStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    error_log("Edit event category loading error: " . $e->getMessage());
    http_response_code(500);
    exit("Unable to load event categories.");
}

// Initialize values
$error = "";
$success = isset($_GET["success"]);

$name = "";
$category = "";
$categoryId = "";
$eventDate = "";
$startTime = "";
$endTime = "";
$venue = "";

// Validate event ID from URL
$eventId = filter_input(INPUT_GET, "id", FILTER_VALIDATE_INT);

if (!$eventId || $eventId < 1) {
    http_response_code(400);
    exit("Invalid event ID.");
}

// Check Coordinator permission and assignment
$checkEventPermission = function ($id) use ($pdo, $role, $studentId) {

    // Main Coordinator can edit all events
    if ($role === "main_coordinator") {
        return;
    }

    // Check Coordinator permission
    $permissionStmt = $pdo->prepare(
        "SELECT can_edit_events
         FROM coordinator_permissions
         WHERE coordinator_id = ?
         LIMIT 1"
    );

    $permissionStmt->execute([$studentId]);
    $permission = $permissionStmt->fetch(PDO::FETCH_ASSOC);

    if (
        !$permission ||
        (int)$permission["can_edit_events"] !== 1
    ) {
        http_response_code(403);
        exit("You do not have permission to edit events.");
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
        http_response_code(403);
        exit("Access Denied: This event is not assigned to your account.");
    }
};

// Handle form submission
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $postedEventId = filter_input(INPUT_POST, "id", FILTER_VALIDATE_INT);

    // Ensure URL ID and submitted ID match
    if (
        !$postedEventId ||
        $postedEventId !== $eventId
    ) {
        http_response_code(400);
        exit("Invalid event ID.");
    }

    // CSRF verification
    if (
        empty($_SESSION["edit_event_csrf"]) ||
        empty($_POST["csrf_token"]) ||
        !hash_equals(
            $_SESSION["edit_event_csrf"],
            (string)$_POST["csrf_token"]
        )
    ) {
        http_response_code(403);
        exit("Invalid security token. Reload the form.");
    }

    $name = trim($_POST["name"] ?? "");
    $categoryId = trim($_POST["category_id"] ?? "");
    $eventDate = trim($_POST["event_date"] ?? "");
    $startTime = trim($_POST["start_time"] ?? "");
    $endTime = trim($_POST["end_time"] ?? "");
    $venue = trim($_POST["venue"] ?? "");

    // Verify selected category from database
    if (
        $categoryId !== "" &&
        ctype_digit($categoryId) &&
        (int)$categoryId > 0
    ) {
        $selectedCategoryStmt = $pdo->prepare(
            "SELECT id, name
             FROM categories
             WHERE id = ?
             LIMIT 1"
        );

        $selectedCategoryStmt->execute([(int)$categoryId]);
        $selectedCategory = $selectedCategoryStmt->fetch(PDO::FETCH_ASSOC);

        if ($selectedCategory) {
            $category = $selectedCategory["name"];
            $categoryId = (int)$selectedCategory["id"];
        } else {
            $categoryId = "";
        }

    } else {
        $categoryId = "";
    }

    if (
        $name === "" ||
        $categoryId === ""
    ) {
        $error = "Enter an event name and select a valid category.";

    } elseif (
        mb_strlen($name) > 150 ||
        mb_strlen($category) > 100 ||
        mb_strlen($venue) > 150
    ) {
        $error = "One or more fields are too long.";

    } elseif (
        $eventDate !== "" &&
        !preg_match('/^\d{4}-\d{2}-\d{2}$/', $eventDate)
    ) {
        $error = "Invalid event date.";

    } elseif (
        $eventDate !== "" &&
        !checkdate(
            (int)substr($eventDate, 5, 2),
            (int)substr($eventDate, 8, 2),
            (int)substr($eventDate, 0, 4)
        )
    ) {
        $error = "Please enter a valid calendar date.";

    } elseif (
        ($startTime === "") !== ($endTime === "")
    ) {
        $error = "Please enter both Start Time and End Time.";

    } elseif (
        $eventDate !== "" &&
        ($startTime === "" || $endTime === "")
    ) {
        $error = "Start Time and End Time are required when an event date is selected.";

    } elseif (
        $eventDate === "" &&
        ($startTime !== "" || $endTime !== "")
    ) {
        $error = "Please select an event date before entering its time.";

    } elseif (
        $startTime !== "" &&
        (
            !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $startTime) ||
            !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $endTime)
        )
    ) {
        $error = "Please enter valid event times.";

    } elseif (
        $startTime !== "" &&
        $endTime <= $startTime
    ) {
        $error = "End Time must be later than Start Time.";

    } else {

        try {

            // Start transaction
            $pdo->beginTransaction();

            // Lock and verify event
            $checkStmt = $pdo->prepare(
                "SELECT id
                 FROM events
                 WHERE id = ?
                 FOR UPDATE"
            );

            $checkStmt->execute([$eventId]);

            if (!$checkStmt->fetch()) {
                $pdo->rollBack();
                http_response_code(404);
                exit("Event not found.");
            }

            // Recheck permissions during POST
            $checkEventPermission($eventId);

            $storedDate = $eventDate !== ""
                ? $eventDate
                : "To be announced";

            // Update event with new category reference
            $updateStmt = $pdo->prepare(
                "UPDATE events
                 SET name = ?,
                     category = ?,
                     category_id = ?,
                     event_date = ?,
                     start_time = ?,
                     end_time = ?,
                     venue = ?
                 WHERE id = ?"
            );

            $updateStmt->execute([
                $name,
                $category,
                $categoryId,
                $storedDate,
                $startTime !== "" ? $startTime : null,
                $endTime !== "" ? $endTime : null,
                $venue !== "" ? $venue : null,
                $eventId
            ]);

            $pdo->commit();

            // Rotate CSRF token
            $_SESSION["edit_event_csrf"] = bin2hex(random_bytes(32));

            header(
                "Location: edit-event.php?id=" .
                $eventId .
                "&success=1"
            );
            exit;

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log("Edit event update error: " . $e->getMessage());

            http_response_code(500);
            exit("Unable to update the event. Please try again.");
        }
    }
}

// Generate CSRF token
if (empty($_SESSION["edit_event_csrf"])) {
    $_SESSION["edit_event_csrf"] = bin2hex(random_bytes(32));
}

// Load existing event
$event = null;

try {

    $stmt = $pdo->prepare(
        "SELECT
            id,
            name,
            category,
            category_id,
            event_date,
            start_time,
            end_time,
            venue
         FROM events
         WHERE id = ?"
    );

    $stmt->execute([$eventId]);
    $event = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$event) {
        http_response_code(404);
        exit("Event not found.");
    }

    // Check access before displaying the edit form
    $checkEventPermission($eventId);

    // Load existing values when opening the form
    if ($_SERVER["REQUEST_METHOD"] !== "POST") {

        $name = $event["name"];
        $category = $event["category"];
        $categoryId = $event["category_id"] ?? "";

        // Fallback for older events without category_id
        if (!$categoryId && $category !== "") {

            $legacyCategoryStmt = $pdo->prepare(
                "SELECT id
                 FROM categories
                 WHERE TRIM(LOWER(name)) = TRIM(LOWER(?))
                 LIMIT 1"
            );

            $legacyCategoryStmt->execute([$category]);
            $legacyCategoryId = $legacyCategoryStmt->fetchColumn();

            if ($legacyCategoryId) {
                $categoryId = $legacyCategoryId;
            }
        }

        $eventDate = (
            preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$event["event_date"])
        ) ? $event["event_date"] : "";

        $startTime = $event["start_time"]
            ? substr($event["start_time"], 0, 5)
            : "";

        $endTime = $event["end_time"]
            ? substr($event["end_time"], 0, 5)
            : "";

        $venue = $event["venue"] ?? "";
    }

} catch (Throwable $e) {

    error_log("Load event error: " . $e->getMessage());

    http_response_code(500);
    exit("Unable to load the event.");
}

function h($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}
?>


<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Edit Event | CampusSphere</title>

    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 25px;
            font-family: Arial, sans-serif;
            background: #0a1424;
            color: #eaf0f8;
        }

        .container {
            max-width: 650px;
            margin: 30px auto;
            padding: 25px;
            background: #122138;
            border: 1px solid #263b57;
            border-radius: 12px;
        }

        h1 {
            margin-bottom: 10px;
        }

        p {
            color: #aab8cc;
            margin-bottom: 20px;
        }

        label {
            display: block;
            margin: 16px 0 7px;
        }

        input, select {
            width: 100%;
            padding: 12px;
            border: 1px solid #405574;
            border-radius: 6px;
            background: #0a1424;
            color: white;
        }

        button {
            width: 100%;
            margin-top: 22px;
            padding: 13px;
            border: 0;
            border-radius: 6px;
            background: #2878e5;
            color: white;
            font-size: 16px;
            cursor: pointer;
        }

        .message {
            margin: 15px 0;
            padding: 12px;
            border-radius: 6px;
            background: #173c32;
            color: #8df0b9;
        }

        .error {
            background: #49252c;
            color: #ffb8bd;
        }

        a {
            display: inline-block;
            margin-top: 20px;
            color: #70b7ff;
            text-decoration: none;
        }

    </style>

</head>

<body>

<div class="container">

    <h1>Edit Event</h1>

    <p>CampusSphere — Event Management</p>

    <?php if ($success): ?>
        <div class="message">
            Event updated successfully.
        </div>
    <?php endif; ?>

    <?php if ($error !== ""): ?>
        <div class="message error">
            <?= h($error) ?>
        </div>
    <?php endif; ?>

    <?php if ($event): ?>

        <form method="POST" action="edit-event.php?id=<?= (int)$eventId ?>">

            <input
                type="hidden"
                name="id"
                value="<?= (int)$eventId ?>"
            >

            <input
                type="hidden"
                name="csrf_token"
                value="<?= h($_SESSION["edit_event_csrf"]) ?>"
            >

            <label for="name">Event Name *</label>

            <input
                id="name"
                name="name"
                maxlength="150"
                required
                value="<?= h($name) ?>"
            >

            <label for="category_id">Category *</label>

            <select id="category_id" name="category_id" required>

                <option value="">Select category</option>

                <?php foreach ($categories as $item): ?>

                    <option
                        value="<?= h($item["id"]) ?>"
                        <?= (string)$categoryId === (string)$item["id"] ? "selected" : "" ?>
                    >
                        <?= h($item["name"]) ?>
                    </option>

                <?php endforeach; ?>

            </select>

            <label for="event_date">Event Date</label>

            <input
                id="event_date"
                type="date"
                name="event_date"
                value="<?= h($eventDate) ?>"
            >

            <label for="start_time">Start Time</label>

            <input
                id="start_time"
                type="time"
                name="start_time"
                value="<?= h($startTime) ?>"
            >

            <label for="end_time">End Time</label>

            <input
                id="end_time"
                type="time"
                name="end_time"
                value="<?= h($endTime) ?>"
            >

            <label for="venue">Venue</label>

            <input
                id="venue"
                name="venue"
                maxlength="150"
                value="<?= h($venue) ?>"
            >

            <button type="submit">
                Save Event Changes
            </button>

        </form>

    <?php endif; ?>

    <a href="coordinator-dashboard.php">
        &larr; Back to Dashboard
    </a>

</div>

</body>
</html>
