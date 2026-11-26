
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

/* Verify current user and role from database */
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

    /* Verify Coordinator create permission */
    if ($role === "coordinator") {

        $permissionStmt = $pdo->prepare(
            "SELECT can_create_events
             FROM coordinator_permissions
             WHERE coordinator_id = ?
             LIMIT 1"
        );

        $permissionStmt->execute([$studentId]);
        $permission = $permissionStmt->fetch(PDO::FETCH_ASSOC);

        if (
            !$permission ||
            (int) $permission["can_create_events"] !== 1
        ) {
            http_response_code(403);
            exit("You do not have permission to create events.");
        }
    }

} catch (PDOException $e) {
    error_log("Create event authorization error: " . $e->getMessage());
    http_response_code(500);
    exit("Unable to verify your account permissions.");
}

/* Load categories from database */
try {
    $categoryStmt = $pdo->query(
        "SELECT id, name
         FROM categories
         ORDER BY name ASC"
    );

    $categories = $categoryStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    error_log("Create event category loading error: " . $e->getMessage());
    http_response_code(500);
    exit("Unable to load event categories.");
}

/* Generate CSRF token */
if (empty($_SESSION["create_event_csrf"])) {
    $_SESSION["create_event_csrf"] = bin2hex(random_bytes(32));
}

$error = "";
$success = isset($_GET["success"]) && $_GET["success"] === "1";

$name = "";
$category = "";
$categoryId = "";
$eventDate = "";
$startTime = "";
$endTime = "";
$venue = "";

/* Handle form submission */
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    /* Verify CSRF token */
    if (
        empty($_SESSION["create_event_csrf"]) ||
        empty($_POST["csrf_token"]) ||
        !hash_equals(
            $_SESSION["create_event_csrf"],
            (string) $_POST["csrf_token"]
        )
    ) {
        http_response_code(403);
        exit("Invalid security token. Reload the page and try again.");
    }

    $name = trim($_POST["name"] ?? "");
    $categoryId = trim($_POST["category_id"] ?? "");
    $eventDate = trim($_POST["event_date"] ?? "");
    $startTime = trim($_POST["start_time"] ?? "");
    $endTime = trim($_POST["end_time"] ?? "");
    $venue = trim($_POST["venue"] ?? "");

    /* Verify selected category from database */
    if (
        $categoryId !== "" &&
        ctype_digit($categoryId) &&
        (int) $categoryId > 0
    ) {
        $selectedCategoryStmt = $pdo->prepare(
            "SELECT id, name
             FROM categories
             WHERE id = ?
             LIMIT 1"
        );

        $selectedCategoryStmt->execute([(int) $categoryId]);
        $selectedCategory = $selectedCategoryStmt->fetch(PDO::FETCH_ASSOC);

        if ($selectedCategory) {
            $category = $selectedCategory["name"];
            $categoryId = (int) $selectedCategory["id"];
        } else {
            $categoryId = "";
        }
    } else {
        $categoryId = "";
    }

    if ($name === "" || $categoryId === "") {

        $error = "Event name and a valid category are required.";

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

        $error = "Please enter a valid event date.";

    } elseif (
        $eventDate !== "" &&
        !checkdate(
            (int) substr($eventDate, 5, 2),
            (int) substr($eventDate, 8, 2),
            (int) substr($eventDate, 0, 4)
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

            /* Main Coordinator has full access.
               Coordinator permission was verified above. */

            $storedDate = $eventDate !== ""
                ? $eventDate
                : "To be announced";

            $stmt = $pdo->prepare(
                "INSERT INTO events
                (name, category, category_id, event_date, start_time, end_time, venue)
                VALUES (?, ?, ?, ?, ?, ?, ?)"
            );

            $stmt->execute([
                $name,
                $category,
                $categoryId,
                $storedDate,
                $startTime !== "" ? $startTime : null,
                $endTime !== "" ? $endTime : null,
                $venue !== "" ? $venue : null
            ]);

            /* Rotate CSRF token after successful creation */
            $_SESSION["create_event_csrf"] = bin2hex(random_bytes(32));

            header("Location: create-event.php?success=1");
            exit;

        } catch (PDOException $e) {

            error_log("Create event error: " . $e->getMessage());

            $error = "Database Error: " . $e->getMessage();
        }
    }
}

function h($value): string {
    return htmlspecialchars(
        (string) ($value ?? ""),
        ENT_QUOTES,
        "UTF-8"
    );
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Create Event | CampusSphere</title>

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: Arial, sans-serif;
            background: #0a1424;
            color: #eaf0f8;
            padding: 25px;
        }

        .container {
            max-width: 650px;
            margin: 30px auto;
            background: #122138;
            border: 1px solid #263b57;
            border-radius: 12px;
            padding: 25px;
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
            border: none;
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

        <h1>Create New Event</h1>

        <p>CampusSphere — Event Management</p>

        <?php if ($success): ?>
            <div class="message">
                Event created successfully!
            </div>
        <?php endif; ?>

        <?php if ($error !== ""): ?>
            <div class="message error">
                <?= h($error) ?>
            </div>
        <?php endif; ?>

        <form method="POST" action="create-event.php">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= h($_SESSION["create_event_csrf"]) ?>"
            >

            <label for="name">Event Name *</label>

            <input
                type="text"
                id="name"
                name="name"
                maxlength="150"
                value="<?= h($name) ?>"
                required
            >

            <label for="category_id">Category *</label>

            <select id="category_id" name="category_id" required>

                <option value="">Select category</option>

                <?php foreach ($categories as $item): ?>
                    <option
                        value="<?= h($item["id"]) ?>"
                        <?= (string) $categoryId === (string) $item["id"] ? "selected" : "" ?>
                    >
                        <?= h($item["name"]) ?>
                    </option>
                <?php endforeach; ?>

            </select>

            <label for="event_date">Event Date</label>

            <input
                type="date"
                id="event_date"
                name="event_date"
                value="<?= h($eventDate) ?>"
            >

            <label for="start_time">Start Time</label>

            <input
                type="time"
                id="start_time"
                name="start_time"
                value="<?= h($startTime) ?>"
            >

            <label for="end_time">End Time</label>

            <input
                type="time"
                id="end_time"
                name="end_time"
                value="<?= h($endTime) ?>"
            >

            <label for="venue">Venue</label>

            <input
                type="text"
                id="venue"
                name="venue"
                maxlength="150"
                value="<?= h($venue) ?>"
            >

            <button type="submit">
                Create Event
            </button>

        </form>

        <a href="index.php">&larr; Back to Home</a>

    </div>

</body>
</html>
