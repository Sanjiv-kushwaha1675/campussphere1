<?php
session_start();

require "db.php";

$mainCoordinatorExists = false;

try {
    $stmt = $pdo->query(
        "SELECT id
         FROM students
         WHERE role = 'main_coordinator'
         LIMIT 1"
    );

    $mainCoordinatorExists = (bool) $stmt->fetch();

} catch (PDOException $e) {
    error_log("Coordinator page error: " . $e->getMessage());
    http_response_code(500);
    exit("Unable to load Coordinator Management.");
}

$isLoggedIn = isset($_SESSION["student_id"]);
$isMainCoordinator =
    $isLoggedIn &&
    (($_SESSION["student_role"] ?? "") === "main_coordinator");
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
            color: #eef4ff;
            min-height: 100vh;
            padding: 25px 16px;
        }

        .container {
            max-width: 760px;
            margin: 45px auto;
        }

        .brand {
            text-align: center;
            font-size: 28px;
            font-weight: bold;
            margin-bottom: 12px;
        }

        .brand span {
            color: #56b6ff;
        }

        .subtitle {
            text-align: center;
            color: #a9bad3;
            line-height: 1.7;
            margin-bottom: 30px;
        }

        .card {
            background: #101f35;
            border: 1px solid #2a405f;
            border-radius: 14px;
            padding: 28px;
            margin-bottom: 20px;
        }

        h1 {
            font-size: 24px;
            margin-bottom: 12px;
        }

        p {
            color: #b7c6dc;
            line-height: 1.7;
            margin-bottom: 18px;
        }

        .button {
            display: inline-block;
            text-decoration: none;
            background: #1678d3;
            color: white;
            padding: 12px 17px;
            border-radius: 7px;
            font-weight: bold;
            margin: 5px 6px 5px 0;
        }

        .button:hover {
            background: #258ce9;
        }

        .secondary {
            background: #263c59;
        }

        .secondary:hover {
            background: #344f70;
        }

        .status {
            display: inline-block;
            padding: 7px 11px;
            background: #193b35;
            color: #a8f0d4;
            border-radius: 20px;
            font-size: 13px;
            margin-bottom: 16px;
        }

        .warning {
            background: #422a1c;
            color: #ffdbb9;
            padding: 13px;
            border-radius: 7px;
            margin-bottom: 18px;
            line-height: 1.6;
        }

        .center {
            text-align: center;
        }

        @media (max-width: 500px) {
            .card {
                padding: 20px;
            }

            h1 {
                font-size: 21px;
            }
        }
    </style>
</head>

<body>

<div class="container">

    <div class="brand">
        Campus<span>Sphere</span>
    </div>

    <div class="subtitle">
        Coordinator Management Portal<br>
        Manage event coordination and permissions.
    </div>

    <?php if (!$mainCoordinatorExists): ?>

        <section class="card">
            <span class="status">Initial Setup Required</span>

            <h1>Appoint Main Coordinator</h1>

            <p>
                No Main Coordinator has been appointed yet.
                Begin the secure initial setup to select an existing
                registered account.
            </p>

            <div class="warning">
                Only a verified, registered account should be appointed.
                The appointment process must be completed through the
                secure setup page.
            </div>

            <a class="button" href="initial-setup.php">
                Open Main Coordinator Setup
            </a>

            <a class="button secondary" href="index.html">
                Back to Home
            </a>
        </section>

    <?php else: ?>

        <section class="card">
            <span class="status">Main Coordinator Appointed</span>

            <h1>Coordinator Management</h1>

            <p>
                The portal already has a Main Coordinator.
                Sign in with that account to manage Coordinators,
                permissions, and event assignments.
            </p>

            <?php if (!$isLoggedIn): ?>

                <a class="button" href="login.html">
                    Login
                </a>

            <?php elseif ($isMainCoordinator): ?>

                <a class="button" href="role-management.php">
                    Manage Coordinators
                </a>
                <a class="button" href="manage-categories.php">
    Manage Categories
</a>

                <a class="button secondary" href="coordinator-dashboard.php">
                    Event Dashboard
                </a>

            <?php else: ?>

                <div class="warning">
                    You are logged in with a non-Main-Coordinator account.
                    Coordinator appointments can only be managed by the
                    Main Coordinator.
                </div>

                <a class="button secondary" href="logout.php">
                    Logout
                </a>

            <?php endif; ?>

            <a class="button secondary" href="index.html">
                Back to Home
            </a>
        </section>

    <?php endif; ?>

</div>

</body>
</html>