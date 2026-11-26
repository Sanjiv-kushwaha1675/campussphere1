
<?php
session_start();

require_once __DIR__ . "/db.php";

header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

// Login check.
if (!isset($_SESSION["student_id"])) {
    header("Location: login.html");
    exit;
}

$studentId = (int) $_SESSION["student_id"];

try {

    // Always verify current role from database.
    $userStmt = $pdo->prepare("
        SELECT id, name, role
        FROM students
        WHERE id = ?
        LIMIT 1
    ");

    $userStmt->execute([$studentId]);
    $currentUser = $userStmt->fetch(PDO::FETCH_ASSOC);

    if (!$currentUser) {
        session_unset();
        session_destroy();

        header("Location: login.html");
        exit;
    }

    $role = strtolower(trim($currentUser["role"] ?? ""));

    if (!in_array($role, ["main_coordinator", "coordinator"], true)) {
        http_response_code(403);
        exit("Access Denied: Coordinator access required.");
    }

    $_SESSION["student_name"] = $currentUser["name"];
    $_SESSION["student_role"] = $role;

    $isMainCoordinator = ($role === "main_coordinator");

    // CSRF tokens.
    if (empty($_SESSION["registration_csrf"])) {
        $_SESSION["registration_csrf"] = bin2hex(random_bytes(32));
    }

    if (empty($_SESSION["delete_event_csrf"])) {
        $_SESSION["delete_event_csrf"] = bin2hex(random_bytes(32));
    }

    if (empty($_SESSION["event_capacity_csrf"])) {
        $_SESSION["event_capacity_csrf"] = bin2hex(random_bytes(32));
    }

    // Default permissions.
    $permissions = [
        "can_create_events" => false,
        "can_edit_events" => false,
        "can_delete_events" => false,
        "can_view_registrations" => false,
        "can_manage_registrations" => false
    ];

    if ($isMainCoordinator) {

        foreach ($permissions as $key => $value) {
            $permissions[$key] = true;
        }

    } else {

        $permissionStmt = $pdo->prepare("
            SELECT
                can_create_events,
                can_edit_events,
                can_delete_events,
                can_view_registrations,
                can_manage_registrations
            FROM coordinator_permissions
            WHERE coordinator_id = ?
            LIMIT 1
        ");

        $permissionStmt->execute([$studentId]);
        $permissionRow = $permissionStmt->fetch(PDO::FETCH_ASSOC);

        if ($permissionRow) {
            foreach ($permissions as $key => $value) {
                $permissions[$key] =
                    isset($permissionRow[$key]) &&
                    (int) $permissionRow[$key] === 1;
            }
        }
    }

    if (
        !$isMainCoordinator &&
        !in_array(true, $permissions, true)
    ) {
        http_response_code(403);
        exit("Access Denied: No Coordinator permissions have been granted.");
    }

    // Only Main Coordinator or Coordinator with Edit Events permission
    // can manage event capacity and registration opening/closing.
    $canManageSeats =
        $isMainCoordinator ||
        $permissions["can_edit_events"];

    // Load events.
    if ($isMainCoordinator) {

        $eventStmt = $pdo->query("
            SELECT
                id,
                name,
                category,
                event_date,
                venue,
                start_time,
                end_time,
                total_seats,
                registration_open
            FROM events
            ORDER BY event_date DESC, id DESC
        ");

        $events = $eventStmt->fetchAll(PDO::FETCH_ASSOC);

    } else {

        $eventStmt = $pdo->prepare("
            SELECT
                e.id,
                e.name,
                e.category,
                e.event_date,
                e.venue,
                e.start_time,
                e.end_time,
                e.total_seats,
                e.registration_open
            FROM coordinator_event_assignments AS cea
            INNER JOIN events AS e
                ON e.id = cea.event_id
            WHERE cea.coordinator_id = ?
            ORDER BY e.event_date DESC, e.id DESC
        ");

        $eventStmt->execute([$studentId]);
        $events = $eventStmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // Load registration statistics for visible events.
    $eventStats = [];

    if (!empty($events)) {

        $eventIds = array_map(
            "intval",
            array_column($events, "id")
        );

        $placeholders = implode(
            ",",
            array_fill(0, count($eventIds), "?")
        );

        $statsStmt = $pdo->prepare("
            SELECT
                event_id,
                SUM(CASE WHEN status = 'Approved' THEN 1 ELSE 0 END)
                    AS approved_count,
                SUM(CASE WHEN status = 'Waiting List' THEN 1 ELSE 0 END)
                    AS waiting_count
            FROM event_registrations
            WHERE event_id IN ($placeholders)
            GROUP BY event_id
        ");

        $statsStmt->execute($eventIds);

        foreach ($statsStmt->fetchAll(PDO::FETCH_ASSOC) as $stat) {
            $eventStats[(int) $stat["event_id"]] = [
                "approved" => (int) $stat["approved_count"],
                "waiting" => (int) $stat["waiting_count"]
            ];
        }
    }

    // Load registrations only when viewing is permitted.
    $registrations = [];

    if ($permissions["can_view_registrations"]) {

        if ($isMainCoordinator) {

            $registrationStmt = $pdo->query("
                SELECT
                    er.id AS id,
                    s.name AS student_name,
                    s.roll_number,
                    s.email,
                    s.department AS branch,
                    e.name AS event_name,
                    e.category AS event_category,
                    er.status,
                    er.registration_date
                FROM event_registrations AS er
                INNER JOIN students AS s
                    ON er.student_id = s.id
                INNER JOIN events AS e
                    ON er.event_id = e.id
                WHERE er.status != 'Rejected'
                ORDER BY er.registration_date ASC, er.id ASC
            ");

        } else {

            $registrationStmt = $pdo->prepare("
                SELECT
                    er.id AS id,
                    s.name AS student_name,
                    s.roll_number,
                    s.email,
                    s.department AS branch,
                    e.name AS event_name,
                    e.category AS event_category,
                    er.status,
                    er.registration_date
                FROM coordinator_event_assignments AS cea
                INNER JOIN event_registrations AS er
                    ON er.event_id = cea.event_id
                INNER JOIN students AS s
                    ON er.student_id = s.id
                INNER JOIN events AS e
                    ON er.event_id = e.id
                WHERE cea.coordinator_id = ?
                ORDER BY er.registration_date ASC, er.id ASC
            ");

            $registrationStmt->execute([$studentId]);
        }

        $registrations = $registrationStmt->fetchAll(PDO::FETCH_ASSOC);
    }

} catch (PDOException $e) {

    error_log("Coordinator dashboard error: " . $e->getMessage());

    http_response_code(500);
    exit("Unable to load dashboard data. Please try again later.");
}

function h($value): string
{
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

    <title>Coordinator Dashboard | CampusSphere</title>

    <style>

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: Arial, sans-serif;
            background: #0a1424;
            color: #eaf1ff;
            min-height: 100vh;
        }

        header {
            background: #101f35;
            border-bottom: 1px solid #263b59;
            padding: 20px 5%;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            flex-wrap: wrap;
        }

        header h1 {
            font-size: 25px;
            color: #fff;
        }

        header p {
            color: #a9bad3;
            margin-top: 7px;
            font-size: 14px;
        }

        .role-badge {
            display: inline-block;
            margin-top: 10px;
            padding: 6px 12px;
            background: #193d60;
            border: 1px solid #2e628d;
            border-radius: 20px;
            font-size: 12px;
            color: #bde5ff;
        }

        .header-actions {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }

        .header-actions a {
            text-decoration: none;
            color: white;
            background: #203754;
            padding: 10px 14px;
            border-radius: 6px;
            font-size: 14px;
        }

        .header-actions a:hover {
            background: #2b496c;
        }

        .container {
            width: 90%;
            max-width: 1400px;
            margin: 30px auto;
        }

        .welcome {
            margin-bottom: 25px;
        }

        .welcome h2 {
            font-size: 25px;
            margin-bottom: 8px;
        }

        .welcome p {
            color: #a9bad3;
            line-height: 1.6;
        }

        .notice {
            padding: 13px 16px;
            border-radius: 7px;
            margin-bottom: 18px;
            background: #143b31;
            border: 1px solid #26745c;
            color: #b7f5dc;
            line-height: 1.6;
        }

        .notice.error {
            background: #431e29;
            border-color: #87394a;
            color: #ffd0d8;
        }

        .section {
            background: #101f35;
            border: 1px solid #263b59;
            border-radius: 12px;
            padding: 22px;
            margin-bottom: 28px;
            overflow: hidden;
        }

        .section-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            flex-wrap: wrap;
            margin-bottom: 20px;
        }

        .section-heading h2 {
            font-size: 21px;
        }

        .section-description {
            color: #a9bad3;
            font-size: 14px;
            line-height: 1.6;
            margin-top: 7px;
        }

        .button {
            display: inline-block;
            border: none;
            border-radius: 6px;
            padding: 10px 14px;
            font-size: 13px;
            font-weight: bold;
            text-decoration: none;
            cursor: pointer;
            color: white;
            font-family: inherit;
        }

        .button-create {
            background: #087f65;
        }

        .button-create:hover {
            background: #099879;
        }

        .button-edit {
            background: #245ca8;
        }

        .button-edit:hover {
            background: #3274cc;
        }

        .button-delete {
            background: #a52d40;
        }

        .button-delete:hover {
            background: #c43a50;
        }

        .button-open {
            background: #087f65;
        }

        .button-close {
            background: #a52d40;
        }

        .button-save {
            background: #245ca8;
        }

        .button-open:hover,
        .button-save:hover {
            filter: brightness(1.15);
        }

        .button-close:hover,
        .button-delete:hover {
            filter: brightness(1.15);
        }

        .button:disabled {
            opacity: 0.55;
            cursor: not-allowed;
        }

        .event-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
            gap: 18px;
        }

        .event-card {
            background: #0c192b;
            border: 1px solid #2b405e;
            border-radius: 10px;
            padding: 19px;
            min-width: 0;
        }

        .event-card h3 {
            font-size: 18px;
            line-height: 1.5;
            margin-bottom: 7px;
            color: #fff;
            overflow-wrap: anywhere;
        }

        .event-category {
            display: inline-block;
            padding: 5px 10px;
            border-radius: 20px;
            background: #193d60;
            color: #bde5ff;
            font-size: 12px;
            margin-bottom: 15px;
        }

        .event-info {
            color: #a9bad3;
            font-size: 13px;
            line-height: 1.8;
            margin-bottom: 16px;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 9px;
            margin: 16px 0;
        }

        .stat-box {
            background: #172a44;
            padding: 12px 7px;
            border-radius: 7px;
            text-align: center;
            border: 1px solid #263b59;
        }

        .stat-box strong {
            display: block;
            font-size: 21px;
            margin-bottom: 5px;
            color: #fff;
        }

        .stat-box span {
            color: #a9bad3;
            font-size: 11px;
            line-height: 1.4;
        }

        .capacity-form {
            margin-top: 15px;
            padding-top: 15px;
            border-top: 1px solid #263b59;
        }

        .capacity-form label {
            display: block;
            font-size: 13px;
            color: #c7ddff;
            margin-bottom: 8px;
        }

        .capacity-controls {
            display: flex;
            gap: 8px;
        }

        .capacity-controls input {
            width: 100%;
            min-width: 0;
            background: #172a44;
            border: 1px solid #3b5271;
            color: white;
            border-radius: 6px;
            padding: 10px;
            font-size: 14px;
        }

        .capacity-controls input:focus {
            outline: 2px solid #3274cc;
        }

        .registration-controls {
            display: flex;
            gap: 9px;
            margin-top: 13px;
            flex-wrap: wrap;
        }

        .registration-state {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
            margin-top: 5px;
        }

        .state-open {
            background: #143b31;
            color: #b7f5dc;
            border: 1px solid #26745c;
        }

        .state-closed {
            background: #431e29;
            color: #ffd0d8;
            border: 1px solid #87394a;
        }

        .event-actions {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
            margin-top: 17px;
            padding-top: 15px;
            border-top: 1px solid #263b59;
        }

        .readonly-note {
            color: #a9bad3;
            font-size: 12px;
            line-height: 1.6;
            margin-top: 12px;
        }

        .table-wrap {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            min-width: 850px;
            border-collapse: collapse;
        }

        th,
        td {
            padding: 13px 12px;
            border-bottom: 1px solid #263b59;
            text-align: left;
            font-size: 13px;
            line-height: 1.5;
            vertical-align: middle;
        }

        th {
            background: #172a44;
            color: #c7ddff;
            font-weight: bold;
            white-space: nowrap;
        }

        td {
            color: #e1eaff;
        }

        tr:hover td {
            background: #14253d;
        }

        .status {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 20px;
            background: #203754;
            color: #c7ddff;
            font-size: 12px;
            white-space: nowrap;
        }

        .status-approved {
            background: #143b31;
            color: #b7f5dc;
        }

        .status-waiting {
            background: #4a3820;
            color: #ffe0a6;
        }

        .status-cancelled {
            background: #431e29;
            color: #ffd0d8;
        }

        .status-registered {
            background: #203754;
            color: #c7ddff;
        }

        .empty {
            padding: 22px;
            text-align: center;
            color: #a9bad3;
            background: #0c192b;
            border: 1px dashed #344c6c;
            border-radius: 8px;
            line-height: 1.7;
        }

        footer {
            text-align: center;
            padding: 22px;
            color: #8297b5;
            font-size: 13px;
        }

        @media (max-width: 600px) {

            header {
                padding: 18px 5%;
            }

            header h1 {
                font-size: 21px;
            }

            .container {
                width: 94%;
                margin: 20px auto;
            }

            .section {
                padding: 15px;
            }

            .welcome h2 {
                font-size: 21px;
            }

            .capacity-controls {
                flex-direction: column;
            }

            .capacity-controls button {
                width: 100%;
            }

            .stats-grid {
                gap: 6px;
            }

            .stat-box strong {
                font-size: 18px;
            }
        }

    </style>

</head>

<body>

<header>

    <div>
        <h1>CampusSphere</h1>
        <p>College Event Registration and Coordination Portal</p>

        <span class="role-badge">
            <?= $isMainCoordinator ? "Main Coordinator" : "Coordinator" ?>
        </span>
    </div>

    <div class="header-actions">

        <?php if ($isMainCoordinator): ?>
            <a href="role-management.php">Role Management</a>
        <?php endif; ?>

        <a href="index.php">Home</a>
        <a href="logout.php">Logout</a>

    </div>

</header>

<main class="container">

    <div class="welcome">

        <h2>
            Welcome, <?= h($_SESSION["student_name"] ?? "Coordinator") ?>!
        </h2>

        <p>
            Manage your events, seat capacity and registrations according to your permissions.
        </p>

    </div>

    <?php if (isset($_GET["event_created"])): ?>
        <div class="notice">Event created successfully.</div>
    <?php endif; ?>

    <?php if (isset($_GET["event_updated"])): ?>
        <div class="notice">Event updated successfully.</div>
    <?php endif; ?>

    <?php if (isset($_GET["event_deleted"])): ?>
        <div class="notice">Event deleted successfully.</div>
    <?php endif; ?>

    <?php if (isset($_GET["capacity_updated"])): ?>
        <div class="notice">
            <?= h($_GET["capacity_updated"]) ?>
        </div>
    <?php endif; ?>

    <?php if (isset($_GET["registration_message"])): ?>
        <div class="notice">
            <?= h($_GET["registration_message"]) ?>
        </div>
    <?php endif; ?>

    <?php if (isset($_GET["error"])): ?>
        <div class="notice error">
            <?= h($_GET["error"]) ?>
        </div>
    <?php endif; ?>


    <!-- EVENT MANAGEMENT -->

    <?php
    $canManageAnyEvent =
        $permissions["can_create_events"] ||
        $permissions["can_edit_events"] ||
        $permissions["can_delete_events"];
    ?>

    <?php if ($canManageAnyEvent || !empty($events)): ?>

        <section class="section">

            <div class="section-heading">

                <div>
                    <h2>Event Management</h2>

                    <p class="section-description">
                        Manage event details, seat capacity and registration status.
                    </p>
                </div>

                <?php if ($permissions["can_create_events"]): ?>

                    <a class="button button-create" href="create-event.php">
                        + Create Event
                    </a>

                <?php endif; ?>

            </div>

            <?php if (empty($events)): ?>

                <div class="empty">
                    No events are currently available to you.

                    <?php if (!$isMainCoordinator): ?>
                        Ask the Main Coordinator to assign an event to your account.
                    <?php endif; ?>
                </div>

            <?php else: ?>

                <div class="event-grid">

                    <?php foreach ($events as $event): ?>

                        <?php
                        $eventId = (int) $event["id"];

                        $approvedCount =
                            $eventStats[$eventId]["approved"] ?? 0;

                        $waitingCount =
                            $eventStats[$eventId]["waiting"] ?? 0;

                        $capacity = $event["total_seats"] === null
                            ? null
                            : (int) $event["total_seats"];

                        $availableSeats = $capacity === null
                            ? null
                            : max(0, $capacity - $approvedCount);

                        $registrationOpen =
                            (int) $event["registration_open"] === 1;
                        ?>

                        <div class="event-card">

                            <h3><?= h($event["name"]) ?></h3>

                            <span class="event-category">
                                <?= h($event["category"]) ?>
                            </span>

                            <div class="event-info">

                                <div>
                                    <strong>Event Date:</strong>
                                    <?= h($event["event_date"] ?: "To be announced") ?>
                                </div>

                                <div>
                                    <strong>Venue:</strong>
                                    <?= h($event["venue"] ?: "To be announced") ?>
                                </div>

                                <?php if (!empty($event["start_time"])): ?>
                                    <div>
                                        <strong>Start Time:</strong>
                                        <?= h($event["start_time"]) ?>
                                    </div>
                                <?php endif; ?>

                                <?php if (!empty($event["end_time"])): ?>
                                    <div>
                                        <strong>End Time:</strong>
                                        <?= h($event["end_time"]) ?>
                                    </div>
                                <?php endif; ?>

                            </div>

                            <div>
                                <strong>Registration Status:</strong>

                                <?php if ($registrationOpen): ?>

                                    <span class="registration-state state-open">
                                        Registration Open
                                    </span>

                                <?php else: ?>

                                    <span class="registration-state state-closed">
                                        Registration Closed
                                    </span>

                                <?php endif; ?>

                            </div>

                            <div class="stats-grid">

                                <div class="stat-box">
                                    <strong>
                                        <?= $capacity === null ? "—" : $capacity ?>
                                    </strong>
                                    <span>Total Seats</span>
                                </div>

                                <div class="stat-box">
                                    <strong><?= $approvedCount ?></strong>
                                    <span>Approved / Filled</span>
                                </div>

                                <div class="stat-box">
                                    <strong>
                                        <?= $availableSeats === null ? "—" : $availableSeats ?>
                                    </strong>
                                    <span>Available</span>
                                </div>

                            </div>

                            <div class="stat-box">
                                <strong><?= $waitingCount ?></strong>
                                <span>Students in Waiting List</span>
                            </div>

                            <?php if ($canManageSeats): ?>

                                <form
                                    class="capacity-form"
                                    method="POST"
                                    action="update-event-capacity.php"
                                >

                                    <input
                                        type="hidden"
                                        name="event_id"
                                        value="<?= $eventId ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="csrf_token"
                                        value="<?= h($_SESSION["event_capacity_csrf"]) ?>"
                                    >

                                    <label for="capacity-<?= $eventId ?>">
                                        Set / Update Total Seats
                                    </label>

                                    <div class="capacity-controls">

                                        <input
                                            type="number"
                                            id="capacity-<?= $eventId ?>"
                                            name="total_seats"
                                            min="1"
                                            step="1"
                                            max="4294967295"
                                            value="<?= $capacity === null ? "" : $capacity ?>"
                                            placeholder="Enter total seats"
                                            required
                                        >

                                        <button
                                            type="submit"
                                            class="button button-save"
                                        >
                                            Save Seats
                                        </button>

                                    </div>

                                </form>

                                <div class="registration-controls">

                                    <?php if (!$registrationOpen): ?>

                                        <form
                                            method="POST"
                                            action="toggle-event-registration.php"
                                            onsubmit="return confirm('Are you sure you want to open registration for this event?');"
                                        >

                                            <input
                                                type="hidden"
                                                name="event_id"
                                                value="<?= $eventId ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="open"
                                            >

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= h($_SESSION["event_capacity_csrf"]) ?>"
                                            >

                                            <button
                                                type="submit"
                                                class="button button-open"
                                                <?= ($capacity === null || $capacity < 1) ? "disabled" : "" ?>
                                            >
                                                Open Registration
                                            </button>

                                        </form>

                                    <?php else: ?>

                                        <form
                                            method="POST"
                                            action="toggle-event-registration.php"
                                            onsubmit="return confirm('Closing registration will finalize the waiting list. Continue?');"
                                        >

                                            <input
                                                type="hidden"
                                                name="event_id"
                                                value="<?= $eventId ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="close"
                                            >

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= h($_SESSION["event_capacity_csrf"]) ?>"
                                            >

                                            <button
                                                type="submit"
                                                class="button button-close"
                                            >
                                                Close Registration
                                            </button>

                                        </form>

                                    <?php endif; ?>

                                </div>

                            <?php else: ?>

                                <p class="readonly-note">
                                    You can view event seat information, but you do not have permission to manage capacity or registration.
                                </p>

                            <?php endif; ?>

                            <div class="event-actions">

                                <?php if ($permissions["can_edit_events"]): ?>

                                    <a
                                        class="button button-edit"
                                        href="edit-event.php?id=<?= $eventId ?>"
                                    >
                                        Edit Event
                                    </a>

                                <?php endif; ?>

                                <?php if ($permissions["can_delete_events"]): ?>

                                    <form
                                        method="POST"
                                        action="delete-event.php"
                                        onsubmit="return confirm('Are you sure you want to delete this event?');"
                                    >

                                        <input
                                            type="hidden"
                                            name="id"
                                            value="<?= $eventId ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= h($_SESSION["delete_event_csrf"]) ?>"
                                        >

                                        <button
                                            type="submit"
                                            class="button button-delete"
                                        >
                                            Delete Event
                                        </button>

                                    </form>

                                <?php endif; ?>

                            </div>

                        </div>

                    <?php endforeach; ?>

                </div>

            <?php endif; ?>

        </section>

    <?php endif; ?>


    <!-- EVENT REGISTRATIONS -->

    <?php if ($permissions["can_view_registrations"]): ?>

        <section class="section">

            <div class="section-heading">

                <div>
                    <h2>Event Registrations</h2>

                    <p class="section-description">

                        <?php if ($isMainCoordinator): ?>

                            Registrations across all events.

                        <?php else: ?>

                            Registrations for events assigned to you.

                        <?php endif; ?>

                    </p>
                </div>

            </div>

            <?php if (empty($registrations)): ?>

                <div class="empty">
                    No registrations found.
                </div>

            <?php else: ?>

                <div class="table-wrap">

                    <table>

                        <thead>
                            <tr>
                                <th>Student Name</th>
                                <th>Roll Number</th>
                                <th>Email</th>
                                <th>Department</th>
                                <th>Event Name</th>
                                <th>Category</th>
                                <th>Status</th>
                                <th>Registration Date</th>
                            </tr>
                        </thead>

                        <tbody>

                            <?php foreach ($registrations as $registration): ?>

                                <?php
                                $status = $registration["status"];

                                $statusClass = "";

                                if ($status === "Approved") {
                                    $statusClass = "status-approved";
                                } elseif ($status === "Waiting List") {
                                    $statusClass = "status-waiting";
                                } elseif ($status === "Cancelled") {
                                    $statusClass = "status-cancelled";
                                } elseif ($status === "Registered") {
                                    $statusClass = "status-registered";
                                }
                                ?>

                                <tr>

                                    <td>
                                        <?= h($registration["student_name"]) ?>
                                    </td>

                                    <td>
                                        <?= h($registration["roll_number"]) ?>
                                    </td>

                                    <td>
                                        <?= h($registration["email"]) ?>
                                    </td>

                                    <td>
                                        <?= h($registration["branch"]) ?>
                                    </td>

                                    <td>
                                        <?= h($registration["event_name"]) ?>
                                    </td>

                                    <td>
                                        <?= h($registration["event_category"]) ?>
                                    </td>

                                    <td>
                                        <span class="status <?= h($statusClass) ?>">
                                            <?= h($status) ?>
                                        </span>
                                    </td>

                                    <td>
                                        <?= h($registration["registration_date"]) ?>
                                    </td>

                                </tr>

                            <?php endforeach; ?>

                        </tbody>

                    </table>

                </div>

            <?php endif; ?>

        </section>

    <?php endif; ?>


    <?php if (!$permissions["can_view_registrations"]): ?>

        <section class="section">

            <h2>Registration Access</h2>

            <p class="section-description">
                You do not currently have permission to view registrations.
            </p>

        </section>

    <?php endif; ?>

</main>

<footer>
    CampusSphere &copy; <?= date("Y") ?> | College Event Portal
</footer>

</body>
</html>
