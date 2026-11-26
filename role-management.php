
<?php

session_start();

require_once __DIR__ . "/db.php";

/* Security headers */

header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("Expires: 0");

/* Check login */

if (!isset($_SESSION["student_id"])) {
    header("Location: login.html");
    exit;
}

/* Verify Main Coordinator from database */

$authStmt = $pdo->prepare(
    "SELECT id, name, role
     FROM students
     WHERE id = ?
     LIMIT 1"
);

$authStmt->execute([(int)$_SESSION["student_id"]]);

$currentUser = $authStmt->fetch(PDO::FETCH_ASSOC);

if (!$currentUser || $currentUser["role"] !== "main_coordinator") {

    $_SESSION = [];

    if (ini_get("session.use_cookies")) {
        $cookieParams = session_get_cookie_params();

        setcookie(
            session_name(),
            "",
            [
                "expires" => time() - 42000,
                "path" => $cookieParams["path"],
                "domain" => $cookieParams["domain"],
                "secure" => $cookieParams["secure"],
                "httponly" => $cookieParams["httponly"],
                "samesite" => "Lax"
            ]
        );
    }

    session_destroy();

    http_response_code(403);
    exit("Access Denied: Main Coordinator permission required.");
}

/* Refresh session */

$_SESSION["student_role"] = $currentUser["role"];
$_SESSION["student_name"] = $currentUser["name"];

/* HTML escaping */

function h($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

/* CSRF token */

if (empty($_SESSION["role_management_csrf"])) {
    $_SESSION["role_management_csrf"] = bin2hex(random_bytes(32));
}

$message = "";
$error = "";
$verifiedCandidate = null;

$permissionColumns = [
    "can_create_events" => "Create Events",
    "can_edit_events" => "Edit Events",
    "can_delete_events" => "Delete Events",
    "can_view_registrations" => "View Registrations",
    "can_manage_registrations" => "Manage Registrations"
];

/* HANDLE FORM SUBMISSIONS */

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $token = $_POST["csrf_token"] ?? "";

    if (
        !is_string($token) ||
        !hash_equals($_SESSION["role_management_csrf"], $token)
    ) {
        $error = "Security verification failed. Please refresh the page.";

    } else {

        $action = $_POST["action"] ?? "";

        try {

            /* VERIFY STUDENT ACCOUNT */

            if ($action === "verify_candidate") {

                $name = trim($_POST["student_name"] ?? "");
                $email = trim($_POST["student_email"] ?? "");
                $roll = trim($_POST["roll_number"] ?? "");

                $eventId = filter_var(
                    $_POST["event_id"] ?? null,
                    FILTER_VALIDATE_INT
                );

                if ($name === "" || $email === "" || $roll === "") {
                    throw new RuntimeException(
                        "Please enter Name, Email ID and Roll Number."
                    );
                }

                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new RuntimeException(
                        "Please enter a valid Email ID."
                    );
                }

                if (!$eventId || $eventId < 1) {
                    throw new RuntimeException("Please select an event.");
                }

                $eventCheck = $pdo->prepare(
                    "SELECT id FROM events WHERE id = ?"
                );
                $eventCheck->execute([$eventId]);

                if (!$eventCheck->fetch()) {
                    throw new RuntimeException(
                        "Selected event does not exist."
                    );
                }

                $stmt = $pdo->prepare(
                    "SELECT id, name, email, roll_number, role
                     FROM students
                     WHERE LOWER(TRIM(name)) = LOWER(TRIM(?))
                     AND LOWER(TRIM(email)) = LOWER(TRIM(?))
                     AND LOWER(TRIM(roll_number)) = LOWER(TRIM(?))
                     LIMIT 1"
                );

                $stmt->execute([$name, $email, $roll]);

                $candidate = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$candidate) {
                    throw new RuntimeException(
                        "Please sign up your account on the website first, "
                        . "or check the Name, Email ID and Roll Number."
                    );
                }

                if ($candidate["role"] === "main_coordinator") {
                    throw new RuntimeException(
                        "Main Coordinator account cannot be appointed again."
                    );
                }

                if (!in_array(
                    $candidate["role"],
                    ["student", "coordinator"],
                    true
                )) {
                    throw new RuntimeException(
                        "This account is not eligible for Coordinator appointment."
                    );
                }

                $verifiedCandidate = $candidate;

                $message = "Eligible to be appointed as Coordinator.";
            }

            /* APPOINT COORDINATOR */

            elseif ($action === "appoint_coordinator") {

                $candidateId = filter_var(
                    $_POST["candidate_id"] ?? null,
                    FILTER_VALIDATE_INT
                );

                $eventId = filter_var(
                    $_POST["event_id"] ?? null,
                    FILTER_VALIDATE_INT
                );

                if (!$candidateId || $candidateId < 1 || !$eventId || $eventId < 1) {
                    throw new RuntimeException(
                        "Invalid student or event selection."
                    );
                }

                $pdo->beginTransaction();

                $stmt = $pdo->prepare(
                    "SELECT id, name, email, roll_number, role
                     FROM students
                     WHERE id = ?
                     FOR UPDATE"
                );

                $stmt->execute([$candidateId]);
                $candidate = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$candidate) {
                    throw new RuntimeException("Student account not found.");
                }

                if (!in_array(
                    $candidate["role"],
                    ["student", "coordinator"],
                    true
                )) {
                    throw new RuntimeException(
                        "This account cannot be appointed."
                    );
                }

                $eventCheck = $pdo->prepare(
                    "SELECT id FROM events WHERE id = ?"
                );
                $eventCheck->execute([$eventId]);

                if (!$eventCheck->fetch()) {
                    throw new RuntimeException(
                        "Selected event does not exist."
                    );
                }

                $permissions = [];

                foreach ($permissionColumns as $column => $label) {
                    $permissions[$column] = isset($_POST[$column]) ? 1 : 0;
                }

                /* Update student role */

                $updateRole = $pdo->prepare(
                    "UPDATE students
                     SET role = 'coordinator'
                     WHERE id = ?"
                );
                $updateRole->execute([$candidateId]);

                /* Save permissions */

                $permissionStmt = $pdo->prepare(
                    "INSERT INTO coordinator_permissions
                    (
                        coordinator_id,
                        can_create_events,
                        can_edit_events,
                        can_delete_events,
                        can_view_registrations,
                        can_manage_registrations
                    )
                    VALUES (?, ?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE
                    can_create_events = VALUES(can_create_events),
                    can_edit_events = VALUES(can_edit_events),
                    can_delete_events = VALUES(can_delete_events),
                    can_view_registrations = VALUES(can_view_registrations),
                    can_manage_registrations = VALUES(can_manage_registrations)"
                );

                $permissionStmt->execute([
                    $candidateId,
                    $permissions["can_create_events"],
                    $permissions["can_edit_events"],
                    $permissions["can_delete_events"],
                    $permissions["can_view_registrations"],
                    $permissions["can_manage_registrations"]
                ]);

                /* Assign event */

                $assignmentStmt = $pdo->prepare(
                    "INSERT IGNORE INTO coordinator_event_assignments
                    (coordinator_id, event_id)
                    VALUES (?, ?)"
                );

                $assignmentStmt->execute([$candidateId, $eventId]);

                /* Audit log */

                $audit = $pdo->prepare(
                    "INSERT INTO coordinator_audit_log
                    (action_by, action_type, target_user_id, details)
                    VALUES (?, ?, ?, ?)"
                );

                $audit->execute([
                    (int)$_SESSION["student_id"],
                    "appoint_coordinator",
                    $candidateId,
                    "Coordinator appointed for Event ID: " . $eventId
                ]);

                $pdo->commit();

                $_SESSION["role_management_csrf"] = bin2hex(random_bytes(32));

                header("Location: role-management.php?appointed=1");
                exit;
            }

            /* REVOKE COORDINATOR ACCESS */

            elseif ($action === "revoke_coordinator") {

                $targetId = filter_var(
                    $_POST["account_id"] ?? null,
                    FILTER_VALIDATE_INT
                );

                if (!$targetId || $targetId < 1) {
                    throw new RuntimeException("Invalid Coordinator account.");
                }

                $pdo->beginTransaction();

                $stmt = $pdo->prepare(
                    "SELECT id, role
                     FROM students
                     WHERE id = ?
                     FOR UPDATE"
                );

                $stmt->execute([$targetId]);
                $target = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$target || $target["role"] !== "coordinator") {
                    throw new RuntimeException(
                        "Coordinator account not found."
                    );
                }

                $update = $pdo->prepare(
                    "UPDATE students
                     SET role = 'student'
                     WHERE id = ?"
                );
                $update->execute([$targetId]);

                $deletePermissions = $pdo->prepare(
                    "DELETE FROM coordinator_permissions
                     WHERE coordinator_id = ?"
                );
                $deletePermissions->execute([$targetId]);

                $deleteAssignments = $pdo->prepare(
                    "DELETE FROM coordinator_event_assignments
                     WHERE coordinator_id = ?"
                );
                $deleteAssignments->execute([$targetId]);

                /* Audit log */

                $audit = $pdo->prepare(
                    "INSERT INTO coordinator_audit_log
                    (action_by, action_type, target_user_id, details)
                    VALUES (?, ?, ?, ?)"
                );

                $audit->execute([
                    (int)$_SESSION["student_id"],
                    "revoke_coordinator",
                    $targetId,
                    "Coordinator access revoked."
                ]);

                $pdo->commit();

                $_SESSION["role_management_csrf"] = bin2hex(random_bytes(32));

                header("Location: role-management.php?revoked=1");
                exit;
            }

            else {
                throw new RuntimeException("Invalid form action.");
            }

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log("Coordinator Management Error: " . $e->getMessage());

            $error = $e instanceof RuntimeException
                ? $e->getMessage()
                : "Something went wrong. Please check the server error log.";
        }
    }
}

/* SUCCESS MESSAGES */

if (isset($_GET["appointed"])) {
    $message = "Coordinator appointed successfully.";
}

if (isset($_GET["revoked"])) {
    $message = "Coordinator access revoked successfully.";
}

/* LOAD MAIN COORDINATOR */

$mainStmt = $pdo->prepare(
    "SELECT id, name, email, roll_number, role
     FROM students
     WHERE id = ?
     AND role = 'main_coordinator'"
);

$mainStmt->execute([(int)$_SESSION["student_id"]]);

$mainCoordinator = $mainStmt->fetch(PDO::FETCH_ASSOC);

if (!$mainCoordinator) {
    http_response_code(403);
    exit("Main Coordinator account not found.");
}

/* LOAD EVENTS */

$events = $pdo->query(
    "SELECT id, name, category, event_date, venue
     FROM events
     ORDER BY id DESC"
)->fetchAll(PDO::FETCH_ASSOC);

/* LOAD APPOINTED COORDINATORS */

$coordinatorStmt = $pdo->query(
    "SELECT
        s.id,
        s.name,
        s.email,
        s.roll_number,
        cp.can_create_events,
        cp.can_edit_events,
        cp.can_delete_events,
        cp.can_view_registrations,
        cp.can_manage_registrations
     FROM students s
     LEFT JOIN coordinator_permissions cp
        ON cp.coordinator_id = s.id
     WHERE s.role = 'coordinator'
     ORDER BY s.name ASC"
);

$coordinators = $coordinatorStmt->fetchAll(PDO::FETCH_ASSOC);

/* LOAD EVENT ASSIGNMENTS */

$assignmentQuery = $pdo->query(
    "SELECT
        cea.coordinator_id,
        e.id AS event_id,
        e.name AS event_name
     FROM coordinator_event_assignments cea
     INNER JOIN events e ON e.id = cea.event_id
     ORDER BY e.name ASC"
);

$assignments = [];

foreach ($assignmentQuery->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $assignments[(int)$row["coordinator_id"]][] = $row;
}

?>


<!DOCTYPE html>
<html lang="en">

<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Coordinator Management | CampusSphere</title>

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
    max-width: 1100px;
    margin: auto;
}

h1 {
    margin-bottom: 8px;
}

.subtitle {
    color: #aab8cc;
    margin-bottom: 25px;
    line-height: 1.6;
}

.card {
    background: #122138;
    border: 1px solid #263b57;
    border-radius: 12px;
    padding: 22px;
    margin-bottom: 22px;
}

.card h2 {
    margin-bottom: 12px;
    font-size: 21px;
}

.details {
    color: #bdcce0;
    line-height: 1.9;
    overflow-wrap: anywhere;
}

.role {
    color: #65e6a5;
    font-weight: bold;
}

.section-title {
    margin-bottom: 14px;
    font-size: 19px;
}

.note {
    color: #aab8cc;
    line-height: 1.6;
    margin: 10px 0 16px;
}

button,
.button {
    display: inline-block;
    padding: 12px 18px;
    border: none;
    border-radius: 7px;
    cursor: pointer;
    font-weight: bold;
    font-size: 14px;
    text-decoration: none;
    margin-top: 8px;
}

.primary {
    background: #1684e8;
    color: white;
}

.secondary {
    background: #263b57;
    color: white;
}

.danger {
    background: #b93838;
    color: white;
}

.permissions {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 14px;
    margin: 18px 0;
}

.permissions label {
    display: flex;
    align-items: center;
    gap: 10px;
    color: #eaf0f8;
}

input[type="checkbox"] {
    width: 17px;
    height: 17px;
}

input[type="text"],
input[type="email"],
select {
    width: 100%;
    padding: 12px;
    border: 1px solid #30445f;
    border-radius: 7px;
    background: #0c192b;
    color: white;
    margin-top: 7px;
    margin-bottom: 16px;
    font-size: 15px;
}

.field-label {
    display: block;
    font-weight: bold;
    margin-top: 10px;
}

.message,
.error {
    padding: 14px;
    border-radius: 8px;
    margin-bottom: 18px;
    line-height: 1.5;
}

.message {
    background: #123d30;
    color: #9ff0c8;
}

.error {
    background: #492323;
    color: #ffc0c0;
}

.coordinator-card {
    background: #0c192b;
    border: 1px solid #30445f;
    border-radius: 9px;
    padding: 17px;
    margin-top: 14px;
}

.coordinator-card h3 {
    margin-bottom: 9px;
}

.event-tag {
    display: inline-block;
    background: #203b5c;
    color: #b9dcff;
    padding: 7px 10px;
    border-radius: 6px;
    margin: 5px 5px 5px 0;
    font-size: 13px;
}

.back-link {
    display: inline-block;
    margin: 15px 0;
    color: #70b7ff;
    text-decoration: none;
}

.hidden {
    display: none;
}

button:focus-visible,
input:focus-visible,
select:focus-visible {
    outline: 2px solid #70b7ff;
    outline-offset: 3px;
}

@media(max-width: 600px) {
    body {
        padding: 14px;
    }

    .card {
        padding: 16px;
    }
}

</style>
</head>

<body>

<div class="container">

    <h1>Coordinator Management</h1>

    <p class="subtitle">
        CampusSphere — Manage Coordinator access, permissions and event assignments.
    </p>

    <?php if ($message !== ""): ?>
        <div class="message"><?= h($message) ?></div>
    <?php endif; ?>

    <?php if ($error !== ""): ?>
        <div class="error"><?= h($error) ?></div>
    <?php endif; ?>


    <!-- MAIN COORDINATOR PROFILE -->

    <section class="card">

        <h2><?= h($mainCoordinator["name"]) ?></h2>

        <p class="details">
            Account ID: <?= (int)$mainCoordinator["id"] ?><br>

            Email: <?= h($mainCoordinator["email"]) ?><br>

            Roll Number:
            <?= h($mainCoordinator["roll_number"] ?: "Not available") ?><br>

            Current Role:
            <span class="role">Main Coordinator</span>
        </p>

        <p class="note">
            Main Coordinator access cannot be changed on this page.
        </p>

    </section>


    <!-- APPOINTMENT SECTION -->

    <section class="card">

        <h2 class="section-title">
            Appoint Coordinator for a Particular Event
        </h2>

        <p class="note">
            Enter the details of a student who has already created an account
            on CampusSphere. The details must match the registered account.
        </p>

        <button
            type="button"
            class="primary"
            onclick="toggleAppointmentForm()"
        >
            + Appoint Coordinator
        </button>


        <div id="appointmentForm" class="hidden">

            <form method="POST">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= h($_SESSION["role_management_csrf"]) ?>"
                >

                <input
                    type="hidden"
                    name="action"
                    value="verify_candidate"
                >

                <label class="field-label">Student Name</label>

                <input
                    type="text"
                    name="student_name"
                    placeholder="Enter registered student name"
                    required
                >

                <label class="field-label">Email ID</label>

                <input
                    type="email"
                    name="student_email"
                    placeholder="Enter registered email ID"
                    required
                >

                <label class="field-label">Roll Number</label>

                <input
                    type="text"
                    name="roll_number"
                    placeholder="Enter registered roll number"
                    required
                >

                <label class="field-label">Select Event</label>

                <select name="event_id" required>

                    <option value="">-- Select an Event --</option>

                    <?php foreach ($events as $event): ?>

                        <option value="<?= (int)$event["id"] ?>">
                            <?= h($event["name"]) ?>
                        </option>

                    <?php endforeach; ?>

                </select>

                <button type="submit" class="primary">
                    Verify Student Account
                </button>

            </form>

        </div>

    </section>


    <!-- VERIFIED STUDENT AND PERMISSIONS -->

    <?php if ($verifiedCandidate): ?>

        <section class="card">

            <h2>Student Account Verified</h2>

            <p class="message">
                Eligible to be appointed as Coordinator.
            </p>

            <p class="details">
                Name: <?= h($verifiedCandidate["name"]) ?><br>
                Email: <?= h($verifiedCandidate["email"]) ?><br>
                Roll Number: <?= h($verifiedCandidate["roll_number"]) ?><br>
                Account ID: <?= (int)$verifiedCandidate["id"] ?>
            </p>

            <h3 class="section-title" style="margin-top:22px;">
                Select Coordinator Permissions
            </h3>

            <form method="POST">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= h($_SESSION["role_management_csrf"]) ?>"
                >

                <input
                    type="hidden"
                    name="action"
                    value="appoint_coordinator"
                >

                <input
                    type="hidden"
                    name="candidate_id"
                    value="<?= (int)$verifiedCandidate["id"] ?>"
                >

                <input
                    type="hidden"
                    name="event_id"
                    value="<?= (int)($_POST["event_id"] ?? 0) ?>"
                >

                <div class="permissions">

                    <?php foreach ($permissionColumns as $column => $label): ?>

                        <label>
                            <input
                                type="checkbox"
                                name="<?= h($column) ?>"
                                value="1"
                            >

                            <?= h($label) ?>
                        </label>

                    <?php endforeach; ?>

                </div>

                <button type="submit" class="primary">
                    Confirm Coordinator Appointment
                </button>

            </form>

        </section>

    <?php endif; ?>


    <!-- EXISTING COORDINATORS -->

    <section class="card">

        <h2 class="section-title">
            Appointed Coordinators
        </h2>

        <p class="note">
            Only students who have been appointed as Coordinators
            are displayed here.
        </p>

        <?php if (count($coordinators) > 0): ?>

            <?php foreach ($coordinators as $coordinator): ?>

                <?php
                $coordinatorId = (int)$coordinator["id"];
                $assignedEvents = $assignments[$coordinatorId] ?? [];
                ?>

                <div class="coordinator-card">

                    <h3><?= h($coordinator["name"]) ?></h3>

                    <p class="details">
                        Email: <?= h($coordinator["email"]) ?><br>

                        Roll Number:
                        <?= h($coordinator["roll_number"] ?: "Not available") ?><br>

                        Account ID: <?= $coordinatorId ?>
                    </p>

                    <h4 style="margin-top:15px;">
                        Assigned Events
                    </h4>

                    <?php if (count($assignedEvents) > 0): ?>

                        <?php foreach ($assignedEvents as $assigned): ?>

                            <span class="event-tag">
                                <?= h($assigned["event_name"]) ?>
                            </span>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <p class="note">
                            No events assigned.
                        </p>

                    <?php endif; ?>


                    <h4 style="margin-top:15px;">
                        Permissions
                    </h4>

                    <p class="details">

                        <?php
                        $activePermissions = [];

                        foreach ($permissionColumns as $column => $label) {
                            if (!empty($coordinator[$column])) {
                                $activePermissions[] = $label;
                            }
                        }

                        echo count($activePermissions) > 0
                            ? h(implode(", ", $activePermissions))
                            : "No permissions granted.";
                        ?>

                    </p>

                    <form
                        method="POST"
                        onsubmit="return confirm('Are you sure you want to revoke this Coordinator access?');"
                    >

                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= h($_SESSION["role_management_csrf"]) ?>"
                        >

                        <input
                            type="hidden"
                            name="action"
                            value="revoke_coordinator"
                        >

                        <input
                            type="hidden"
                            name="account_id"
                            value="<?= $coordinatorId ?>"
                        >

                        <button type="submit" class="danger">
                            Revoke Coordinator Access
                        </button>

                    </form>

                </div>

            <?php endforeach; ?>

        <?php else: ?>

            <p class="note">
                No Coordinators have been appointed yet.
            </p>

        <?php endif; ?>

    </section>


    <a class="back-link" href="index.php">
        &larr; Back to Home
    </a>

</div>


<script>

function toggleAppointmentForm() {

    const form = document.getElementById("appointmentForm");

    form.classList.toggle("hidden");

}

</script>

</body>
</html>