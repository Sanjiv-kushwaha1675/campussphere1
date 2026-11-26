
<?php
session_start();

require_once __DIR__ . "/db.php";

header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("Expires: 0");

/* =====================================
   CHECK LOGIN
===================================== */

if (!isset($_SESSION["student_id"])) {
    header("Location: login.html");
    exit;
}

$studentId = (int) $_SESSION["student_id"];

/* =====================================
   VERIFY CURRENT ACCOUNT
===================================== */

try {

    $userStmt = $pdo->prepare(
        "SELECT id, name, roll_number, role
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

    if ($role !== "student") {
        http_response_code(403);
        exit("Access denied. This page is for students only.");
    }

    $_SESSION["student_role"] = $role;
    $_SESSION["student_name"] = $currentUser["name"];
    $_SESSION["student_roll"] = $currentUser["roll_number"];

} catch (PDOException $e) {

    error_log("Student dashboard account verification error: " . $e->getMessage());

    http_response_code(500);
    exit("Unable to verify your student account.");
}


/* =====================================
   CANCELLATION CSRF TOKEN
===================================== */

if (empty($_SESSION["student_cancellation_csrf"])) {

    $_SESSION["student_cancellation_csrf"] = bin2hex(
        random_bytes(32)
    );
}

$cancelCsrf = $_SESSION["student_cancellation_csrf"];


/* =====================================
   STUDENT DETAILS
===================================== */

$studentNameRaw = $_SESSION["student_name"] ?? "Student";
$studentRollRaw = $_SESSION["student_roll"] ?? "";

$studentName = htmlspecialchars(
    $studentNameRaw,
    ENT_QUOTES,
    "UTF-8"
);

$studentRoll = htmlspecialchars(
    $studentRollRaw,
    ENT_QUOTES,
    "UTF-8"
);


/* =====================================
   HTML ESCAPING
===================================== */

function h($value)
{
    return htmlspecialchars(
        (string) ($value ?? ""),
        ENT_QUOTES,
        "UTF-8"
    );
}


/* =====================================
   EVENT COUNTS
===================================== */

$eventCountsStmt = $pdo->query("
    SELECT
        COUNT(*) AS available_count,
        COALESCE(
            SUM(
                CASE
                    WHEN event_date IS NULL
                         OR event_date >= CURDATE()
                    THEN 1
                    ELSE 0
                END
            ),
            0
        ) AS upcoming_count
    FROM events
");

$eventCounts = $eventCountsStmt->fetch(PDO::FETCH_ASSOC);

$availableCount = (int) ($eventCounts["available_count"] ?? 0);
$upcomingCount = (int) ($eventCounts["upcoming_count"] ?? 0);


/* =====================================
   LOAD EVENTS
===================================== */

$exploreEventsStmt = $pdo->query("
    SELECT id, name, category, event_date, venue
    FROM events
    ORDER BY id DESC
");

$exploreEvents = $exploreEventsStmt->fetchAll(PDO::FETCH_ASSOC);


/* =====================================
   LOAD STUDENT REGISTRATIONS
   WITH EVENT PARTICIPATION OVERVIEW
===================================== */

$stmt = $pdo->prepare("
    SELECT
        er.id AS registration_id,

        e.id AS event_id,
        e.name AS event_name,
        e.category,
        e.event_date,
        e.start_time,
        e.end_time,
        e.venue,
        e.total_seats,
        e.registration_open,

        er.status,
        er.cancel_reason,
        er.registration_date,

        /* Total Registered = Approved + Waiting List */
        (
            SELECT COUNT(*)
            FROM event_registrations AS r
            WHERE r.event_id = e.id
              AND r.status IN ('Approved', 'Waiting List')
        ) AS total_registered,

        /* Approved / Seats Filled */
        (
            SELECT COUNT(*)
            FROM event_registrations AS r
            WHERE r.event_id = e.id
              AND r.status = 'Approved'
        ) AS approved_count,

        /* Waiting List Count */
        (
            SELECT COUNT(*)
            FROM event_registrations AS r
            WHERE r.event_id = e.id
              AND r.status = 'Waiting List'
        ) AS waiting_count,

        /* Waiting List Position */
        CASE
            WHEN er.status = 'Waiting List' THEN (
                SELECT COUNT(*)
                FROM event_registrations AS earlier
                WHERE earlier.event_id = er.event_id
                  AND earlier.status = 'Waiting List'
                  AND (
                      earlier.registration_date < er.registration_date
                      OR (
                          earlier.registration_date = er.registration_date
                          AND earlier.id <= er.id
                      )
                  )
            )
            ELSE NULL
        END AS waiting_position

    FROM event_registrations AS er

    INNER JOIN events AS e
        ON er.event_id = e.id

    WHERE er.student_id = :student_id

    ORDER BY er.registration_date DESC, er.id DESC
");

$stmt->execute([
    "student_id" => $studentId
]);

$myRegistrations = $stmt->fetchAll(PDO::FETCH_ASSOC);

$registeredCount = count($myRegistrations);


/* =====================================
   REGISTRATION STATUS STYLING
===================================== */

function statusClass($status)
{
    $normalizedStatus = strtolower(trim((string) $status));

    if ($normalizedStatus === "registered") {
        return "status-registered";
    }

    if ($normalizedStatus === "approved") {
        return "status-approved";
    }

    if ($normalizedStatus === "waiting list") {
        return "status-waiting";
    }

    if ($normalizedStatus === "rejected") {
        return "status-rejected";
    }

    if ($normalizedStatus === "cancelled") {
        return "status-cancelled";
    }

    return "status-unknown";
}


/* =====================================
   EVENT CATEGORY ICON
===================================== */

function eventIcon($category)
{
    $category = strtolower(trim((string) $category));

    $icons = [
        "technical" => "🏆",
        "cultural" => "🎨",
        "sports" => "🏅",
        "gaming" => "🎮",
        "workshop" => "🛠️",
        "music" => "🎵"
    ];

    return $icons[$category] ?? "🎯";
}

?>


<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Student Dashboard | CampusSphere</title>

    <style>

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        :root {
            --bg: #080f1d;
            --sidebar: #091426;
            --card: #101f36;
            --card-light: #1a304d;
            --border: #24466c;
            --primary: #168cff;
            --text: #f1f5ff;
            --muted: #b4c8e8;
            --green: #39e58b;
            --yellow: #ffbd32;
            --red: #ff7777;
        }

        body {
            font-family: Arial, sans-serif;
            background: var(--bg);
            color: var(--text);
            min-height: 100vh;
        }

        a {
            color: inherit;
            text-decoration: none;
        }

        button {
            font: inherit;
            cursor: pointer;
        }

        /* MAIN LAYOUT */

        .layout {
            display: flex;
            min-height: 100vh;
        }

        /* SIDEBAR */

        .sidebar {
            width: 245px;
            flex-shrink: 0;
            background: var(--sidebar);
            border-right: 1px solid var(--border);
            padding: 28px 18px;
        }

        .logo {
            font-size: 23px;
            font-weight: bold;
            color: #35aaff;
            margin: 0 0 40px 8px;
        }

        .menu-title {
            color: #46baff;
            font-size: 11px;
            letter-spacing: 1.5px;
            margin: 25px 10px 12px;
        }

        .nav-link {
            display: block;
            padding: 13px 12px;
            border-radius: 9px;
            margin-bottom: 7px;
            color: #cbdaf2;
            transition: 0.2s;
        }

        .nav-link:hover,
        .nav-link.active {
            background: #173d72;
            color: #ffffff;
        }

        /* MAIN CONTENT */

        .main {
            flex: 1;
            min-width: 0;
            padding: 30px;
        }

        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            flex-wrap: wrap;
            padding-bottom: 25px;
            border-bottom: 1px solid var(--border);
        }

        .topbar h1 {
            font-size: 27px;
            margin-bottom: 7px;
        }

        .muted {
            color: var(--muted);
            line-height: 1.6;
        }

        .profile {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .avatar {
            width: 43px;
            height: 43px;
            border-radius: 50%;
            background: #1269b9;
            color: white;
            display: grid;
            place-items: center;
            font-weight: bold;
        }

        /* WELCOME */

        .welcome {
            margin: 28px 0;
            padding: 28px;
            border-radius: 16px;
            background: linear-gradient(120deg, #103e75, #101e39);
            border: 1px solid #2867a7;
        }

        .welcome h2 {
            font-size: 25px;
            margin-bottom: 10px;
        }

        .welcome p {
            color: #d3e4f5;
            line-height: 1.7;
        }

        /* SECTION HEADINGS */

        .section-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
            margin: 30px 0 18px;
        }

        .section-heading h2 {
            font-size: 21px;
        }

        /* STATISTICS */

        .stats {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 18px;
        }

        .stat-card {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 13px;
            padding: 23px;
        }

        .stat-icon {
            font-size: 25px;
            margin-bottom: 17px;
        }

        .stat-number {
            font-size: 29px;
            font-weight: bold;
            margin: 10px 0;
        }

        .stat-label {
            color: var(--muted);
            font-size: 14px;
        }

        /* EXPLORE EVENTS */

        .event-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 18px;
        }

        .event-card {
            overflow: hidden;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 13px;
        }

        .event-banner {
            height: 125px;
            display: grid;
            place-items: center;
            font-size: 43px;
        }

        .tech {
            background: linear-gradient(120deg, #17466a, #3069a0);
        }

        .music {
            background: linear-gradient(120deg, #57326c, #9b579c);
        }

        .sports {
            background: linear-gradient(120deg, #18564d, #319b78);
        }

        .event-content {
            padding: 20px;
        }

        .tag {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 20px;
            background: #253e55;
            color: #93c5fd;
            font-size: 12px;
            margin-bottom: 12px;
        }

        .event-content h3 {
            margin-bottom: 10px;
        }

        .event-content p {
            color: var(--muted);
            font-size: 14px;
            line-height: 1.7;
        }

        .event-footer {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            margin-top: 18px;
            flex-wrap: wrap;
        }

        .btn {
            display: inline-block;
            background: var(--primary);
            color: #ffffff;
            border: none;
            border-radius: 8px;
            padding: 10px 14px;
            font-weight: bold;
        }

        .btn:hover {
            background: #45a5ff;
        }

        .btn-outline {
            background: transparent;
            color: #65baff;
            border: 1px solid #258de0;
        }

        .btn-outline:hover {
            background: #173d72;
        }

        /* =====================================
           MY REGISTRATIONS - FINAL DESIGN
        ===================================== */

        .registered-list {
            display: flex;
            flex-direction: column;
            gap: 22px;
        }

        .registration-card {
            background:
                linear-gradient(
                    135deg,
                    #10213b 0%,
                    #0c1a30 55%,
                    #102541 100%
                );

            border: 1px solid #23609a;
            border-radius: 17px;
            padding: 22px;
            box-shadow: 0 8px 25px rgba(0, 0, 0, 0.22);
            overflow: hidden;
        }

        /* EVENT HEADER */

        .registration-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 15px;
            padding-bottom: 17px;
            border-bottom: 1px solid #294564;
        }

        .registration-title-area {
            display: flex;
            align-items: flex-start;
            gap: 15px;
            min-width: 0;
        }

        .registration-event-icon {
            width: 55px;
            height: 55px;
            flex-shrink: 0;
            border-radius: 50%;
            display: grid;
            place-items: center;
            background: #1b3658;
            font-size: 27px;
        }

        .registration-event-name {
            font-size: 25px;
            margin-bottom: 7px;
            overflow-wrap: anywhere;
        }

        .registration-student-name {
            font-size: 17px;
            font-weight: bold;
            color: #ffffff;
            margin-bottom: 9px;
        }

        .registration-meta {
            color: #bdd3f3;
            font-size: 14px;
            line-height: 1.7;
        }

        /* STATUS BADGES */

        .status {
            display: inline-block;
            padding: 10px 16px;
            border-radius: 30px;
            font-size: 14px;
            font-weight: bold;
            white-space: nowrap;
            border: 1px solid transparent;
        }

        .status-registered {
            background: #173a63;
            color: #8fc5ff;
            border-color: #2877bd;
        }

        .status-approved {
            background: #073d30;
            color: #48efa0;
            border-color: #00c978;
        }

        .status-waiting {
            background: #493615;
            color: #ffc83d;
            border-color: #e5a900;
        }

        .status-rejected {
            background: #4a202b;
            color: #ff9ba8;
            border-color: #d64d65;
        }

        .status-cancelled {
            background: #303c50;
            color: #cbd5e1;
            border-color: #64748b;
        }

        .status-unknown {
            background: #374151;
            color: #e5e7eb;
            border-color: #6b7280;
        }

        /* CONFIRMED EVENT DETAILS */

        .confirmed-details {
            margin-top: 19px;
            padding: 20px;
            border-radius: 14px;
            background: rgba(26, 48, 77, 0.75);
            border: 1px solid #31577d;
        }

        .subsection-title {
            font-size: 17px;
            font-weight: bold;
            color: #80baff;
            margin-bottom: 17px;
        }

        .details-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 17px 25px;
        }

        .detail-item strong {
            display: block;
            color: #ffffff;
            font-size: 14px;
            margin-bottom: 8px;
        }

        .detail-item span {
            color: #b8d0f2;
            font-size: 15px;
            overflow-wrap: anywhere;
        }

        /* REGISTRATION MESSAGES */

        .registration-message {
            margin-top: 19px;
            line-height: 1.8;
            font-size: 15px;
        }

        .registration-message h4 {
            font-size: 20px;
            margin-bottom: 10px;
        }

        .message-approved h4 {
            color: var(--green);
        }

        .message-waiting h4 {
            color: var(--yellow);
        }

        .message-rejected h4 {
            color: #ff929e;
        }

        .message-cancelled h4 {
            color: var(--yellow);
        }

        .message-text {
            color: #ffbd32;
        }

        .waiting-position {
            display: inline-block;
            margin-top: 10px;
            padding: 8px 12px;
            background: #493615;
            border: 1px solid #b88925;
            color: #ffd45f;
            border-radius: 8px;
            font-weight: bold;
        }

        /* EVENT PARTICIPATION OVERVIEW */

        .participation-overview {
            margin-top: 22px;
            padding: 19px;
            border: 1px solid #31577d;
            border-radius: 14px;
            background: rgba(10, 27, 48, 0.85);
        }

        .overview-title {
            display: flex;
            align-items: center;
            gap: 10px;
            color: #80baff;
            font-size: 18px;
            font-weight: bold;
            margin-bottom: 17px;
        }

        .overview-grid {
            display: grid;
            grid-template-columns: repeat(5, minmax(0, 1fr));
            gap: 11px;
        }

        .overview-box {
            background: #1b3452;
            border: 1px solid #294c70;
            border-radius: 12px;
            padding: 17px 8px;
            text-align: center;
            min-width: 0;
        }

        .overview-icon {
            font-size: 23px;
            margin-bottom: 7px;
        }

        .overview-number {
            font-size: 27px;
            font-weight: bold;
            color: #ffffff;
            margin-bottom: 5px;
        }

        .overview-number.approved-number {
            color: var(--green);
        }

        .overview-number.available-number {
            color: #60a5fa;
        }

        .overview-number.waiting-number {
            color: var(--yellow);
        }

        .overview-label {
            color: #c3d8f3;
            font-size: 13px;
            line-height: 1.5;
        }

        .registration-state {
            margin-top: 15px;
            color: #bdd3f3;
            font-size: 14px;
        }

        .registration-state strong.open {
            color: var(--green);
        }

        .registration-state strong.closed {
            color: var(--yellow);
        }

        /* CANCEL BUTTON */

        .cancel-btn {
            display: inline-block;
            background: transparent;
            color: #ff9ba8;
            border: 1px solid #dc6262;
            border-radius: 8px;
            padding: 9px 13px;
            font-weight: bold;
            margin-top: 17px;
        }

        .cancel-btn:hover {
            background: #4a1f27;
        }

        .cancel-btn:disabled {
            opacity: 0.5;
            cursor: not-allowed;
        }

        /* EMPTY STATE */

        .empty-state {
            padding: 30px;
            text-align: center;
            color: var(--muted);
            line-height: 1.8;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 13px;
        }

        /* PROFILE */

        footer {
            color: var(--muted);
            text-align: center;
            padding: 30px 10px 10px;
            font-size: 13px;
        }

        /* RESPONSIVE */

        @media (max-width: 1100px) {

            .overview-grid {
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }

        }

        @media (max-width: 900px) {

            .sidebar {
                width: 205px;
            }

            .main {
                padding: 22px;
            }

            .stats {
                grid-template-columns: 1fr;
            }

            .overview-grid {
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }

        }

        @media (max-width: 650px) {

            .layout {
                display: block;
            }

            .sidebar {
                width: 100%;
                padding: 18px;
                border-right: none;
                border-bottom: 1px solid var(--border);
            }

            .logo {
                margin: 0 0 15px;
            }

            .menu-title {
                display: none;
            }

            .sidebar nav {
                display: flex;
                gap: 7px;
                flex-wrap: wrap;
            }

            .nav-link {
                padding: 10px;
                margin: 0;
                font-size: 13px;
            }

            .main {
                padding: 18px;
            }

            .topbar h1 {
                font-size: 23px;
            }

            .welcome {
                padding: 22px;
            }

            .event-grid {
                grid-template-columns: 1fr;
            }

            .registration-card {
                padding: 15px;
            }

            .registration-header {
                flex-direction: column;
            }

            .registration-event-name {
                font-size: 20px;
            }

            .registration-title-area {
                gap: 10px;
            }

            .registration-event-icon {
                width: 43px;
                height: 43px;
                font-size: 22px;
            }

            .details-grid {
                grid-template-columns: 1fr 1fr;
                gap: 15px;
            }

            .overview-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .overview-box:last-child {
                grid-column: span 2;
            }

            .overview-number {
                font-size: 23px;
            }

            .registered-item {
                align-items: flex-start;
                flex-direction: column;
            }

        }

    </style>

</head>


<body>

<div class="layout">

    <!-- SIDEBAR -->

    <aside class="sidebar">

        <div class="logo">CampusSphere</div>

        <p class="menu-title">STUDENT MENU</p>

        <nav>

            <a href="#dashboard" class="nav-link active">
                ▦ Dashboard
            </a>

            <a href="#events" class="nav-link">
                ✦ Explore Events
            </a>

            <a href="#registered" class="nav-link">
                ✓ My Registrations
            </a>

            <a href="#profile" class="nav-link">
                ♙ My Profile
            </a>

            <a href="events.php" class="nav-link">
                ⌕ All Events
            </a>

            <a href="index.php" class="nav-link">
                ⌂ Home Page
            </a>

            <a href="logout.php" class="nav-link">
                ⇥ Logout
            </a>

        </nav>

    </aside>


    <!-- MAIN CONTENT -->

    <main class="main" id="dashboard">


        <!-- TOPBAR -->

        <header class="topbar">

            <div>

                <h1>Student Dashboard</h1>

                <p class="muted">
                    Manage your campus activities in one place.
                </p>

            </div>

            <div class="profile">

                <div class="avatar">
                    <?= h(mb_substr($studentNameRaw, 0, 1)) ?>
                </div>

                <div>

                    <strong><?= $studentName ?></strong>

                    <p class="muted" style="font-size:13px;">
                        Student Account
                    </p>

                </div>

            </div>

        </header>


        <!-- WELCOME -->

        <section class="welcome">

            <h2>
                Welcome, <?= $studentName ?>! 👋
            </h2>

            <p>
                College Roll Number: <?= $studentRoll ?>
            </p>

        </section>


        <!-- DASHBOARD STATISTICS -->

        <section class="stats">

            <div class="stat-card">

                <div class="stat-icon">🎯</div>

                <p class="stat-label">Available Events</p>

                <div class="stat-number">
                    <?= $availableCount ?>
                </div>

                <p class="muted">Events to explore</p>

            </div>


            <div class="stat-card">

                <div class="stat-icon">✓</div>

                <p class="stat-label">My Registrations</p>

                <div class="stat-number">
                    <?= $registeredCount ?>
                </div>

                <p class="muted">Events you have joined</p>

            </div>


            <div class="stat-card">

                <div class="stat-icon">📅</div>

                <p class="stat-label">Upcoming Events</p>

                <div class="stat-number">
                    <?= $upcomingCount ?>
                </div>

                <p class="muted">Coming up on campus</p>

            </div>

        </section>


        <!-- EXPLORE EVENTS -->

        <section id="events">

            <div class="section-heading">

                <div>

                    <h2>Explore Campus Events</h2>

                    <p class="muted">
                        Find something exciting to participate in.
                    </p>

                </div>

                <a href="events.php" class="btn">
                    View All Events →
                </a>

            </div>


            <div class="event-grid">

                <?php if (count($exploreEvents) > 0): ?>

                    <?php foreach ($exploreEvents as $event): ?>

                        <?php

                        $category = strtolower(
                            trim($event["category"] ?? "")
                        );

                        $eventIcons = [
                            "technical" => "💻",
                            "cultural" => "🎭",
                            "sports" => "🏆",
                            "gaming" => "🎮",
                            "workshop" => "🛠️",
                            "music" => "🎵"
                        ];

                        $eventThemes = [
                            "technical" => "tech",
                            "cultural" => "music",
                            "sports" => "sports",
                            "gaming" => "tech",
                            "workshop" => "tech",
                            "music" => "music"
                        ];

                        $icon = $eventIcons[$category] ?? "🎯";
                        $theme = $eventThemes[$category] ?? "tech";

                        ?>

                        <article class="event-card">

                            <div class="event-banner <?= h($theme) ?>">
                                <?= $icon ?>
                            </div>

                            <div class="event-content">

                                <span class="tag">
                                    <?= h($event["category"]) ?>
                                </span>

                                <h3>
                                    <?= h($event["name"]) ?>
                                </h3>

                                <p>
                                    Explore this event and participate in campus activities.
                                </p>

                                <div class="event-footer">

                                    <span class="muted">
                                        📅
                                        <?= h(
                                            $event["event_date"]
                                            ?: "Date to be announced"
                                        ) ?>
                                    </span>

                                    <a
                                        href="events-detail.php?id=<?= (int) $event["id"] ?>"
                                        class="btn btn-outline"
                                    >
                                        Details
                                    </a>

                                </div>

                            </div>

                        </article>

                    <?php endforeach; ?>

                <?php else: ?>

                    <div class="empty-state">
                        No events are currently available.
                    </div>

                <?php endif; ?>

            </div>

        </section>


        <!-- =====================================
             MY REGISTRATIONS
        ====================================== -->

        <section id="registered">

            <div class="section-heading">

                <div>

                    <h2>My Registrations</h2>

                    <p class="muted">
                        Your event registration status.
                    </p>

                </div>

            </div>


            <div class="registered-list" id="registeredList">

                <?php if ($registeredCount > 0): ?>

                    <?php foreach ($myRegistrations as $registration): ?>

                        <?php

                        $status = $registration["status"];

                        $cancelReason = $registration["cancel_reason"] ?? "";

                        $totalSeats = $registration["total_seats"];

                        $totalRegistered = (int) $registration["total_registered"];

                        $approvedCount = (int) $registration["approved_count"];

                        $waitingCount = (int) $registration["waiting_count"];

                        if ($totalSeats !== null) {
                            $availableSeats = max(
                                0,
                                (int) $totalSeats - $approvedCount
                            );
                        } else {
                            $availableSeats = null;
                        }

                        $registrationIsOpen =
                            (int) $registration["registration_open"] === 1;

                        $canCancel = (
                            $registrationIsOpen &&
                            in_array(
                                $status,
                                ["Approved", "Waiting List"],
                                true
                            )
                        );

                        $icon = eventIcon($registration["category"]);

                        ?>


                        <!-- REGISTRATION CARD -->

                        <article class="registration-card">


                            <!-- EVENT HEADER -->

                            <div class="registration-header">

                                <div class="registration-title-area">

                                    <div class="registration-event-icon">
                                        <?= $icon ?>
                                    </div>

                                    <div>

                                        <h3 class="registration-event-name">
                                            <?= h($registration["event_name"]) ?>
                                        </h3>

                                        <p class="registration-student-name">
                                            👤 Student: <?= $studentName ?>
                                        </p>

                                        <p class="registration-meta">
                                            <?= h($registration["category"]) ?>

                                            &nbsp; • &nbsp;

                                            Registered On:
                                            <?= h($registration["registration_date"]) ?>
                                        </p>

                                    </div>

                                </div>


                                <span class="status <?= h(statusClass($status)) ?>">
                                    <?= h($status) ?>
                                </span>

                            </div>


                            <!-- CONFIRMED EVENT DETAILS -->

                            <?php if ($status === "Approved"): ?>

                                <div class="confirmed-details">

                                    <h4 class="subsection-title">
                                        📍 Confirmed Event Details
                                    </h4>

                                    <div class="details-grid">

                                        <div class="detail-item">

                                            <strong>Event Date</strong>

                                            <span>
                                                <?= h(
                                                    $registration["event_date"]
                                                    ?: "To be announced"
                                                ) ?>
                                            </span>

                                        </div>


                                        <div class="detail-item">

                                            <strong>Start Time</strong>

                                            <span>
                                                <?= h(
                                                    $registration["start_time"]
                                                    ?: "To be announced"
                                                ) ?>
                                            </span>

                                        </div>


                                        <div class="detail-item">

                                            <strong>End Time</strong>

                                            <span>
                                                <?= h(
                                                    $registration["end_time"]
                                                    ?: "To be announced"
                                                ) ?>
                                            </span>

                                        </div>


                                        <div class="detail-item">

                                            <strong>Venue</strong>

                                            <span>
                                                <?= h(
                                                    $registration["venue"]
                                                    ?: "To be announced"
                                                ) ?>
                                            </span>

                                        </div>

                                    </div>

                                </div>

                            <?php endif; ?>


                            <!-- REGISTRATION STATUS MESSAGE -->

                            <?php if ($status === "Approved"): ?>

                                <div class="registration-message message-approved">

                                    <h4>
                                        Congratulations! Your Registration Is Confirmed!
                                    </h4>

                                    <p class="message-text">
                                        Your registration has been successfully approved.
                                        We are excited to have you participate in this event.
                                        Please make sure to check the event date, time and venue.
                                        We look forward to seeing you there!
                                    </p>

                                </div>


                            <?php elseif ($status === "Waiting List"): ?>

                                <div class="registration-message message-waiting">

                                    <h4>
                                        You're on Our Waiting List!
                                    </h4>

                                    <p class="message-text">
                                        Thank you for registering for this event.
                                        Currently, all available seats have been filled,
                                        but your registration has been placed on our waiting list.
                                        If a seat becomes available, your registration may be
                                        confirmed automatically. Thank you for your patience!
                                    </p>

                                    <div class="waiting-position">

                                        Waiting List Position:
                                        <?= (int) $registration["waiting_position"] ?>

                                    </div>

                                </div>


                            <?php elseif ($status === "Rejected"): ?>

                                <div class="registration-message message-rejected">

                                    <h4>
                                        Registration Not Approved
                                    </h4>

                                    <p class="message-text">
                                        Unfortunately, your registration for this event
                                        was not approved by the event management team.
                                        Thank you for your interest in this event.
                                    </p>

                                </div>


                            <?php elseif ($status === "Cancelled"): ?>

                                <div class="registration-message message-cancelled">

                                    <?php if ($cancelReason === "registration_closed"): ?>

                                        <h4>
                                            Thank You for Your Interest!
                                        </h4>

                                        <p class="message-text">
                                            Thank you for showing interest in participating
                                            in this event. We truly appreciate your enthusiasm
                                            and effort.
                                        </p>

                                        <p class="message-text" style="margin-top:10px;">
                                            Unfortunately, due to limited seat availability,
                                            we are unable to confirm your participation.
                                            Your waiting-list registration has therefore been
                                            cancelled after the registration period closed.
                                        </p>

                                        <p class="message-text" style="margin-top:10px;">
                                            We hope to see you participate in our future events.
                                            Best wishes!
                                        </p>

                                    <?php elseif ($cancelReason === "student"): ?>

                                        <h4>
                                            Your Registration Has Been Cancelled
                                        </h4>

                                        <p class="message-text">
                                            Your registration cancellation has been completed
                                            successfully. Thank you for your interest in this event.
                                            We hope to welcome you to another CampusSphere event soon!
                                        </p>

                                    <?php else: ?>

                                        <h4>
                                            Your Registration Has Been Cancelled
                                        </h4>

                                        <p class="message-text">
                                            Your registration has been cancelled.
                                            Thank you for your interest in this event.
                                        </p>

                                    <?php endif; ?>

                                </div>


                            <?php elseif ($status === "Registered"): ?>

                                <div class="registration-message">

                                    <h4>
                                        Registration Under Process
                                    </h4>

                                    <p class="message-text">
                                        Your registration is being processed.
                                        Please check again later for the latest status.
                                    </p>

                                </div>

                            <?php endif; ?>


                            <!-- CANCEL REGISTRATION BUTTON -->

                            <?php if ($canCancel): ?>

                                <button
                                    type="button"
                                    class="cancel-btn"
                                    data-registration-id="<?= (int) $registration["registration_id"] ?>"
                                >
                                    Cancel Registration
                                </button>

                            <?php endif; ?>


                            <!-- =====================================
                                 EVENT PARTICIPATION OVERVIEW
                                 ALWAYS AT THE BOTTOM
                            ====================================== -->

                            <div class="participation-overview">

                                <h4 class="overview-title">
                                    📊 Event Participation Overview
                                </h4>


                                <div class="overview-grid">


                                    <!-- TOTAL SEATS -->

                                    <div class="overview-box">

                                        <div class="overview-icon">
                                            👥
                                        </div>

                                        <div class="overview-number">
                                            <?= $totalSeats !== null
                                                ? (int) $totalSeats
                                                : "—" ?>
                                        </div>

                                        <div class="overview-label">
                                            Total Seats
                                        </div>

                                    </div>


                                    <!-- TOTAL REGISTERED -->

                                    <div class="overview-box">

                                        <div class="overview-icon">
                                            👥
                                        </div>

                                        <div class="overview-number">
                                            <?= $totalRegistered ?>
                                        </div>

                                        <div class="overview-label">
                                            Total Registered
                                        </div>

                                    </div>


                                    <!-- APPROVED -->

                                    <div class="overview-box">

                                        <div class="overview-icon">
                                            <span style="color:#39e58b;">☑</span>
                                        </div>

                                        <div class="overview-number approved-number">
                                            <?= $approvedCount ?>
                                        </div>

                                        <div class="overview-label">
                                            Approved
                                        </div>

                                    </div>


                                    <!-- AVAILABLE SEATS -->

                                    <div class="overview-box">

                                        <div class="overview-icon">
                                            <span style="color:#60a5fa;">▣</span>
                                        </div>

                                        <div class="overview-number available-number">
                                            <?= $availableSeats !== null
                                                ? $availableSeats
                                                : "—" ?>
                                        </div>

                                        <div class="overview-label">
                                            Available Seats
                                        </div>

                                    </div>


                                    <!-- WAITING LIST -->

                                    <div class="overview-box">

                                        <div class="overview-icon">
                                            <span style="color:#ffbd32;">⌛</span>
                                        </div>

                                        <div class="overview-number waiting-number">
                                            <?= $waitingCount ?>
                                        </div>

                                        <div class="overview-label">
                                            Waiting List
                                        </div>

                                    </div>


                                </div>


                                <!-- REGISTRATION OPEN / CLOSED -->

                                <p class="registration-state">

                                    Registration Status:

                                    <?php if ($registrationIsOpen): ?>

                                        <strong class="open">
                                            OPEN
                                        </strong>

                                    <?php else: ?>

                                        <strong class="closed">
                                            CLOSED
                                        </strong>

                                    <?php endif; ?>

                                </p>

                            </div>


                        </article>

                    <?php endforeach; ?>

                <?php else: ?>

                    <div class="empty-state">

                        <p style="font-size:30px;">📋</p>

                        <strong>No registrations yet</strong>

                        <p>
                            Explore events and use Register Now to join an event.
                        </p>

                        <a
                            href="events.php"
                            class="btn"
                            style="margin-top:14px;"
                        >
                            Explore Events
                        </a>

                    </div>

                <?php endif; ?>

            </div>

        </section>


        <!-- MY PROFILE -->

        <section id="profile">

            <div class="section-heading">

                <div>

                    <h2>My Profile</h2>

                    <p class="muted">
                        Your student account overview.
                    </p>

                </div>

            </div>


            <div class="stat-card">

                <p class="muted">Full Name</p>

                <p style="margin:7px 0 18px;">
                    <?= $studentName ?>
                </p>


                <p class="muted">College Roll Number</p>

                <p style="margin:7px 0 18px;">
                    <?= $studentRoll ?>
                </p>


                <p class="muted">Account Type</p>

                <p style="margin-top:7px;">
                    Student
                </p>

            </div>

        </section>


        <!-- FOOTER -->

        <footer>

            © <?= date("Y") ?>
            CampusSphere. All rights reserved.

        </footer>


    </main>

</div>


<script>

/* =====================================
   NAVIGATION ACTIVE STATE
===================================== */

const navLinks = document.querySelectorAll(".nav-link[href^='#']");

navLinks.forEach(function(link) {

    link.addEventListener("click", function() {

        navLinks.forEach(function(item) {
            item.classList.remove("active");
        });

        link.classList.add("active");

    });

});


/* =====================================
   STUDENT REGISTRATION CANCELLATION
===================================== */

document.querySelectorAll(".cancel-btn").forEach(function(button) {

    button.addEventListener("click", async function() {

        const registrationId = button.dataset.registrationId;

        if (!registrationId) {
            alert("Invalid registration.");
            return;
        }

        const confirmed = confirm(
            "Are you sure you want to cancel this registration?"
        );

        if (!confirmed) {
            return;
        }

        button.disabled = true;

        button.textContent = "Cancelling...";

        try {

            const formData = new FormData();

            formData.append(
                "registrationId",
                registrationId
            );

            formData.append(
                "csrfToken",
                <?= json_encode($cancelCsrf) ?>
            );


            const response = await fetch(
                "cancel-registration.php",
                {
                    method: "POST",
                    body: formData,
                    credentials: "same-origin"
                }
            );


            const result = await response.json();

            alert(result.message);


            if (result.success) {

                window.location.reload();

            } else {

                button.disabled = false;

                button.textContent = "Cancel Registration";

            }

        } catch (error) {

            alert(
                "Unable to cancel registration. Please try again."
            );

            button.disabled = false;

            button.textContent = "Cancel Registration";

        }

    });

});

</script>

</body>
</html>
