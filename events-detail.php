
<?php
session_start();

require_once __DIR__ . "/db.php";

// Escape output safely
function h($value): string {
    return htmlspecialchars(
        (string)($value ?? ""),
        ENT_QUOTES,
        "UTF-8"
    );
}

// Format date
function formatEventDate($date): string {
    if (empty($date)) {
        return "To be announced";
    }

    $timestamp = strtotime($date);

    return $timestamp
        ? date("d M Y", $timestamp)
        : "To be announced";
}

// Format time
function formatEventTime($time): string {
    if (empty($time)) {
        return "To be announced";
    }

    $timestamp = strtotime($time);

    return $timestamp
        ? date("h:i A", $timestamp)
        : "To be announced";
}

$event = null;

$eventStats = [
    "total_registered" => 0,
    "approved" => 0,
    "waiting" => 0
];

$myRegistration = null;

// Current login information
$isLoggedIn = isset($_SESSION["student_id"]);
$userRole = "";

// Dashboard URL and label
$dashboardUrl = "";
$dashboardNote = "Check your registration status and event updates through your Student Dashboard.";

// Get current role from database
if ($isLoggedIn) {

    try {

        $roleStmt = $pdo->prepare("
            SELECT role
            FROM students
            WHERE id = ?
            LIMIT 1
        ");

        $roleStmt->execute([
            (int)$_SESSION["student_id"]
        ]);

        $userRole = $roleStmt->fetchColumn() ?: "";
        

    } catch (PDOException $e) {

        error_log(
            "Navbar role error: " . $e->getMessage()
        );

        $userRole = "";
    }

}

// Set dashboard according to logged-in user's role
if ($userRole === "student") {

    $dashboardUrl = "students-dashboard.php";

    $dashboardNote = "Check your registration status and event updates through your Student Dashboard.";

} elseif (
    $userRole === "coordinator" ||
    $userRole === "main_coordinator"
) {

    $dashboardUrl = "coordinator-dashboard.php";

    $dashboardNote = "You can access your event coordination activities through your Coordinator Dashboard.";

}

// Event ID
$eventId = filter_input(
    INPUT_GET,
    "id",
    FILTER_VALIDATE_INT
);

// Fetch Event
if ($eventId && $eventId > 0) {

    try {

        $stmt = $pdo->prepare("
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
            WHERE id = ?
            LIMIT 1
        ");

        $stmt->execute([$eventId]);

        $event = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($event) {

            // Fetch registration statistics
            $statsStmt = $pdo->prepare("
                SELECT
                    COUNT(
                        CASE
                            WHEN status NOT IN ('Rejected', 'Cancelled')
                            THEN 1
                        END
                    ) AS total_registered,

                    COUNT(
                        CASE
                            WHEN status = 'Approved'
                            THEN 1
                        END
                    ) AS approved,

                    COUNT(
                        CASE
                            WHEN status = 'Waiting List'
                            THEN 1
                        END
                    ) AS waiting

                FROM event_registrations
                WHERE event_id = ?
            ");

            $statsStmt->execute([$eventId]);

            $eventStats = $statsStmt->fetch(PDO::FETCH_ASSOC);

            // Check current user's registration
            if ($isLoggedIn) {

                $registrationStmt = $pdo->prepare("
                    SELECT id, status
                    FROM event_registrations
                    WHERE event_id = ?
                    AND student_id = ?
                    LIMIT 1
                ");

                $registrationStmt->execute([
                    $eventId,
                    (int)$_SESSION["student_id"]
                ]);

                $myRegistration = $registrationStmt->fetch(
                    PDO::FETCH_ASSOC
                );
            }
        }

    } catch (PDOException $e) {

        error_log(
            "Event details error: " . $e->getMessage()
        );

        http_response_code(500);
    }
}

// Event not found
if (!$event) {
    http_response_code(404);
}

// Event details
$eventName = $event["name"] ?? "";
$eventCategory = $event["category"] ?? "";

$eventDate = formatEventDate(
    $event["event_date"] ?? null
);

$eventVenue = $event["venue"] ?? "To be announced";

$startTime = formatEventTime(
    $event["start_time"] ?? null
);

$endTime = formatEventTime(
    $event["end_time"] ?? null
);

$totalSeats = isset($event["total_seats"])
    ? (int)$event["total_seats"]
    : 0;

$approvedSeats = (int)($eventStats["approved"] ?? 0);

$totalRegistered = (int)(
    $eventStats["total_registered"] ?? 0
);

$waitingList = (int)(
    $eventStats["waiting"] ?? 0
);

$availableSeats = $totalSeats > 0
    ? max(0, $totalSeats - $approvedSeats)
    : null;

$registrationOpen = (
    isset($event["registration_open"])
    && (int)$event["registration_open"] === 1
);

// Page title
$pageTitle = $event
    ? $eventName . " | CampusSphere"
    : "Event Not Found | CampusSphere";

// Registration status
$myStatus = $myRegistration["status"] ?? "";

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title><?= h($pageTitle) ?></title>

    <link rel="preconnect" href="https://fonts.googleapis.com">

    <link
        href="https://fonts.gstatic.com"
        rel="preconnect"
        crossorigin
    >

    <link
        href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap"
        rel="stylesheet"
    >

    <link rel="stylesheet" href="style.css">

    <style>

        body {
            background: #101720;
            color: #E8EDF3;
            font-family: 'Inter', sans-serif;
        }

        /* Navbar Logo Alignment */

        .navbar .logo {
            margin-left: 0 !important;
            margin-right: auto !important;
        }

        .detail-page {
            max-width: 1100px;
            margin: auto;
            padding: 45px 24px 70px;
        }

        .back-link {
            display: inline-block;
            color: #B6C5D5;
            text-decoration: none;
            margin-bottom: 28px;
        }

        .back-link:hover {
            color: #FFFFFF;
        }

        /* Hero */

        .detail-hero {
            padding: 48px 35px;
            border: 1px solid #344454;
            border-radius: 16px;
            background: linear-gradient(
                135deg,
                #263C51,
                #1A2532 70%
            );
        }

        .detail-category {
            display: inline-block;
            padding: 7px 12px;
            border-radius: 5px;
            background: #3B4E61;
            color: #E1EAF3;
            font-size: 12px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 1px;
        }

        .detail-hero h1 {
            font-size: clamp(30px, 5vw, 48px);
            margin: 20px 0 15px;
            line-height: 1.2;
        }

        .detail-hero p {
            color: #C0CDD9;
            line-height: 1.8;
            max-width: 650px;
        }

        .detail-meta {
            display: flex;
            flex-wrap: wrap;
            gap: 22px;
            margin-top: 28px;
            color: #E0E8F0;
            font-size: 14px;
        }

        /* Layout */

        .detail-layout {
            display: grid;
            grid-template-columns:
                minmax(0, 1.6fr)
                minmax(250px, 0.8fr);

            gap: 25px;
            margin-top: 28px;
        }

        .detail-section,
        .register-card {
            padding: 26px;
            background: #1A2530;
            border: 1px solid #303E4C;
            border-radius: 12px;
        }

        .detail-section h2,
        .register-card h2 {
            margin-bottom: 16px;
            font-size: 22px;
        }

        .detail-section p {
            color: #B6C4D2;
            line-height: 1.9;
            margin-bottom: 14px;
        }

        .detail-section ul {
            padding-left: 22px;
            color: #B6C4D2;
            line-height: 2;
        }

        /* Event Information */

        .event-information {
            margin-top: 28px;
            padding: 26px;
            background: #1A2530;
            border: 1px solid #303E4C;
            border-radius: 12px;
        }

        .event-information h2 {
            font-size: 22px;
            margin-bottom: 22px;
        }

        .information-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 15px;
        }

        .information-item {
            background: #222F3B;
            border: 1px solid #344454;
            padding: 17px;
            border-radius: 9px;
        }

        .information-label {
            color: #9EAFBF;
            font-size: 12px;
            margin-bottom: 8px;
        }

        .information-value {
            color: #F0F4F8;
            font-size: 16px;
            font-weight: 700;
        }

        /* Registration Status */

        .registration-status {
            display: inline-block;
            padding: 7px 12px;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 700;
        }

        .status-open {
            color: #8CE0B0;
            background: #173B2B;
        }

        .status-closed {
            color: #FFAAAA;
            background: #482727;
        }

        /* Registration Card */

        .register-card p {
            color: #B6C4D2;
            line-height: 1.8;
            font-size: 14px;
            margin-bottom: 20px;
        }

        .register-button {
            display: block;
            width: 100%;
            padding: 13px 16px;
            text-align: center;
            border: none;
            border-radius: 7px;
            background: #D6E0EA;
            color: #182431;
            font-size: 15px;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
            box-sizing: border-box;
        }

        .register-button:hover {
            background: #FFFFFF;
        }

        .register-button.disabled {
            background: #394653;
            color: #C0CDD9;
            cursor: not-allowed;
        }

        .register-note {
            margin-top: 13px;
            font-size: 12px !important;
        }

        /* Student / Coordinator Registration Status */

        .my-registration-status {
            padding: 14px;
            background: #222F3B;
            border: 1px solid #405365;
            border-radius: 8px;
            margin-bottom: 18px;
        }

        .my-registration-status p {
            margin: 0;
        }

        .my-registration-status strong {
            color: #FFFFFF;
        }

        .detail-not-found {
            display: block;
            padding: 40px 20px;
            text-align: center;
            background: #1A2530;
            border: 1px solid #303E4C;
            border-radius: 12px;
        }

        .detail-not-found a {
            color: #D6E0EA;
        }

        /* Responsive */

        @media (max-width: 700px) {

            .detail-layout {
                grid-template-columns: 1fr;
            }

            .information-grid {
                grid-template-columns: 1fr;
            }

            .detail-hero {
                padding: 32px 22px;
            }

            .detail-page {
                padding: 30px 16px 50px;
            }

        }

    </style>

</head>

<body>

    <!-- Dynamic Navbar -->

    <header class="navbar">

        <a href="index.php" class="logo">
            Campus<span>Sphere</span>
        </a>

        <nav class="nav-links">

            <a href="index.php">Home</a>

            <a href="events.php">Events</a>

            <?php if ($isLoggedIn): ?>

                <?php if ($userRole === "student"): ?>

                    <a href="students-dashboard.php">
                        Student Dashboard
                    </a>

                <?php elseif (
                    $userRole === "coordinator" ||
                    $userRole === "main_coordinator"
                ): ?>

                    <a href="coordinator-dashboard.php">
                        Coordinator Dashboard
                    </a>

                    <?php if ($userRole === "main_coordinator"): ?>

                        <a href="role-management.php">
                            Role Management
                        </a>

                    <?php endif; ?>

                <?php endif; ?>

            <?php else: ?>

                <a href="login.html">Login</a>

            <?php endif; ?>

        </nav>

        <div class="nav-actions">

            <?php if ($isLoggedIn): ?>

                <a href="logout.php" class="btn btn-primary">
                    Logout
                </a>

            <?php else: ?>

                <a href="signup.html" class="btn btn-primary">
                    Sign Up
                </a>

            <?php endif; ?>

        </div>

    </header>


    <!-- Main Event Details -->

    <main class="detail-page">

        <a href="events.php" class="back-link">
            ← Back to Events
        </a>


        <?php if ($event): ?>

            <div id="eventContent">

                <!-- Event Hero -->

                <section class="detail-hero">

                    <span class="detail-category">
                        <?= h($eventCategory) ?>
                    </span>

                    <h1>
                        <?= h($eventName) ?>
                    </h1>

                    <p>
                        Discover new ideas, collaborate with fellow
                        students and participate in exciting campus
                        activities.
                    </p>

                    <div class="detail-meta">

                        <span>
                            📅 <?= h($eventDate) ?>
                        </span>

                        <span>
                            📍 <?= h($eventVenue) ?>
                        </span>

                    </div>

                </section>


                <!-- Event Information -->

                <section class="event-information">

                    <h2>Event Information</h2>

                    <div class="information-grid">

                        <div class="information-item">

                            <div class="information-label">
                                Event Date
                            </div>

                            <div class="information-value">
                                <?= h($eventDate) ?>
                            </div>

                        </div>


                        <div class="information-item">

                            <div class="information-label">
                                Event Venue
                            </div>

                            <div class="information-value">
                                <?= h($eventVenue) ?>
                            </div>

                        </div>


                        <div class="information-item">

                            <div class="information-label">
                                Start Time
                            </div>

                            <div class="information-value">
                                <?= h($startTime) ?>
                            </div>

                        </div>


                        <div class="information-item">

                            <div class="information-label">
                                End Time
                            </div>

                            <div class="information-value">
                                <?= h($endTime) ?>
                            </div>

                        </div>


                        <div class="information-item">

                            <div class="information-label">
                                Total Seats
                            </div>

                            <div class="information-value">
                                <?= $totalSeats > 0
                                    ? h($totalSeats)
                                    : "Not specified"
                                ?>
                            </div>

                        </div>


                        <div class="information-item">

                            <div class="information-label">
                                Approved Participants
                            </div>

                            <div class="information-value">
                                <?= h($approvedSeats) ?>
                            </div>

                        </div>


                        <div class="information-item">

                            <div class="information-label">
                                Available Seats
                            </div>

                            <div class="information-value">
                                <?= $availableSeats !== null
                                    ? h($availableSeats)
                                    : "Not specified"
                                ?>
                            </div>

                        </div>


                        <div class="information-item">

                            <div class="information-label">
                                Registration Status
                            </div>

                            <div class="information-value">

                                <?php if ($registrationOpen): ?>

                                    <span class="registration-status status-open">
                                        Registration Open
                                    </span>

                                <?php else: ?>

                                    <span class="registration-status status-closed">
                                        Registration Closed
                                    </span>

                                <?php endif; ?>

                            </div>

                        </div>

                    </div>

                </section>


                <!-- Main Layout -->

                <div class="detail-layout">

                    <!-- About Event -->

                    <section class="detail-section">

                        <h2>About This Event</h2>

                        <p>
                            This event gives students an opportunity
                            to explore their interests, learn new
                            skills and participate in a campus activity.
                        </p>

                        <h2>What to Expect</h2>

                        <ul>

                            <li>
                                Learn and explore new ideas
                            </li>

                            <li>
                                Collaborate with fellow students
                            </li>

                            <li>
                                Showcase your skills and creativity
                            </li>

                        </ul>

                    </section>


                    <!-- Registration Card -->

                    <aside class="register-card">

                        <h2>Join This Event</h2>

                        <p>
                            Interested in participating? Check your
                            registration eligibility and register
                            through CampusSphere.
                        </p>


                        <?php if ($myRegistration): ?>

                            <div class="my-registration-status">

                                <p>
                                    Your Registration Status:
                                    <strong>
                                        <?= h($myStatus) ?>
                                    </strong>
                                </p>

                            </div>

                            <?php if ($dashboardUrl !== ""): ?>

                                <a
                                    href="<?= h($dashboardUrl) ?>"
                                    class="register-button"
                                >
                                    View My Dashboard
                                </a>

                            <?php else: ?>

                                <span class="register-button disabled">
                                    Dashboard Unavailable
                                </span>

                            <?php endif; ?>


                        <?php elseif (!$isLoggedIn): ?>

                            <a
                                href="login.html"
                                class="register-button"
                            >
                                Login to Register
                            </a>


                        <?php elseif ($userRole === "student" && $registrationOpen): ?>

                            <a
                                href="event-registration.php?id=<?= (int)$event["id"] ?>"
                                class="register-button"
                            >
                                Register Now
                            </a>


                        <?php elseif (!$registrationOpen): ?>

                            <span class="register-button disabled">
                                Registration Closed
                            </span>


                        <?php else: ?>

                            <span class="register-button disabled">
                                Student Registration Only
                            </span>

                        <?php endif; ?>


                        <p class="register-note">
                            <?= h($dashboardNote) ?>
                        </p>

                    </aside>

                </div>

            </div>


        <?php else: ?>

            <!-- Event Not Found -->

            <section class="detail-not-found">

                <h2>Event Not Found</h2>

                <p>
                    We could not find this event.
                    It may have been deleted or the link may be invalid.
                </p>

                <br>

                <a href="events.php">
                    Explore all events
                </a>

            </section>

        <?php endif; ?>

    </main>


    <!-- Footer -->

    <footer class="footer">

        <p>
            © <?= date("Y") ?> CampusSphere. All rights reserved.
        </p>

    </footer>

</body>

</html>
