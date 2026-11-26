
<?php
session_start();

require_once __DIR__ . "/db.php";

// Only logged-in users can access their profile.
if (!isset($_SESSION["student_id"])) {
    header("Location: login.html");
    exit;
}

// Prevent browser from displaying an old cached profile.
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

function safeOutput($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

try {

    $sql = "
        SELECT id, name, roll_number, email, department, role
        FROM students
        WHERE id = :id
        LIMIT 1
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        "id" => $_SESSION["student_id"]
    ]);

    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        session_unset();
        session_destroy();

        header("Location: login.html");
        exit;
    }

    $userRole = strtolower(trim($user["role"] ?? ""));

    $allowedRoles = [
        "student",
        "coordinator",
        "main_coordinator"
    ];

    if (!in_array($userRole, $allowedRoles, true)) {
        http_response_code(403);
        exit("Access denied.");
    }

    $_SESSION["student_name"] = $user["name"];
    $_SESSION["student_role"] = $userRole;

    if ($userRole === "student") {
        $dashboardUrl = "students-dashboard.php";
        $dashboardLabel = "Student Dashboard";
    } else {
        $dashboardUrl = "coordinator-dashboard.php";
        $dashboardLabel = "Coordinator Dashboard";
    }

} catch (PDOException $e) {

    error_log("Profile error: " . $e->getMessage());

    http_response_code(500);
    exit("Something went wrong. Please try again later.");
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>My Profile | CampusSphere</title>

    <link rel="stylesheet" href="style.css">

    <style>
        /* Profile page navbar */

        .cs-profile-navbar {
            width: 100%;
            min-height: 76px;
            padding: 14px 5%;
            background: #101827;
            border-bottom: 1px solid rgba(255,255,255,0.1);
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            flex-wrap: wrap;
            box-sizing: border-box;
        }

        .cs-profile-navbar a {
            text-decoration: none;
        }

        .cs-profile-brand {
            color: #ffffff;
            font-size: 24px;
            font-weight: 700;
            white-space: nowrap;
        }

        .cs-profile-nav-links,
        .cs-profile-nav-actions {
            display: flex;
            align-items: center;
            gap: 22px;
            flex-wrap: wrap;
        }

        .cs-profile-nav-links a,
        .cs-profile-nav-actions a {
            color: #e2e8f0;
            font-size: 14px;
            transition: 0.2s ease;
        }

        .cs-profile-nav-links a:hover,
        .cs-profile-nav-actions a:hover {
            color: #38bdf8;
        }

        .cs-profile-nav-actions .cs-logout {
            background: #dc4545;
            color: #ffffff;
            padding: 11px 19px;
            border-radius: 8px;
        }

        .cs-profile-nav-actions .cs-logout:hover {
            background: #bd3030;
            color: #ffffff;
        }

        /* Main profile section */

        .cs-profile-page {
            min-height: calc(100vh - 76px);
            padding: 55px 20px;
            box-sizing: border-box;
            background: #0f172a;
        }

        .cs-profile-card {
            width: 100%;
            max-width: 750px;
            margin: 0 auto;
            padding: 38px 40px;
            background: #1e293b;
            border: 1px solid #334155;
            border-radius: 16px;
            box-sizing: border-box;
        }

        .cs-profile-title {
            margin: 0 0 30px;
            text-align: center;
            color: #38bdf8;
            font-size: 36px;
            font-weight: 700;
        }

        /* Improved information alignment */

        .cs-profile-info {
            display: flex;
            flex-direction: column;
            gap: 13px;
        }

        .cs-profile-row {
            display: grid;
            grid-template-columns: 210px minmax(0, 1fr);
            align-items: center;
            gap: 18px;

            width: 100%;
            min-height: 70px;
            padding: 15px 20px;

            background: #0f172a;
            border: 1px solid #334155;
            border-radius: 9px;

            box-sizing: border-box;
        }

        .cs-profile-label {
            color: #94a3b8;
            font-size: 15px;
            font-weight: 600;
        }

        .cs-profile-value {
            color: #f8fafc;
            font-size: 16px;
            font-weight: 500;
            text-align: left;
            overflow-wrap: anywhere;
            min-width: 0;
        }

        /* Profile buttons */

        .cs-profile-actions {
            display: flex;
            justify-content: center;
            align-items: center;
            flex-wrap: wrap;
            gap: 14px;
            margin-top: 30px;
        }

        .cs-profile-btn {
            display: inline-block;
            padding: 13px 20px;
            background: #0284c7;
            color: #ffffff;
            border-radius: 8px;
            font-size: 15px;
            font-weight: 600;
            text-decoration: none;
            text-align: center;
            transition: 0.2s ease;
        }

        .cs-profile-btn:hover {
            background: #0369a1;
            color: #ffffff;
            transform: translateY(-2px);
        }

        .cs-profile-btn.secondary {
            background: #334155;
        }

        .cs-profile-btn.secondary:hover {
            background: #475569;
        }

        /* Responsive design */

        @media (max-width: 750px) {

            .cs-profile-navbar {
                flex-direction: column;
                align-items: flex-start;
            }

            .cs-profile-nav-links,
            .cs-profile-nav-actions {
                gap: 15px;
            }

            .cs-profile-card {
                padding: 28px 20px;
            }

            .cs-profile-title {
                font-size: 29px;
            }

            .cs-profile-row {
                grid-template-columns: 1fr;
                gap: 8px;
                padding: 15px;
            }

            .cs-profile-actions {
                flex-direction: column;
            }

            .cs-profile-btn {
                width: 100%;
                box-sizing: border-box;
            }
        }
    </style>
</head>

<body>

    <!-- Navigation Bar -->

    <nav class="cs-profile-navbar">

        <a href="index.php" class="cs-profile-brand">
            CampusSphere
        </a>

        <div class="cs-profile-nav-links">

            <a href="index.php">Home</a>

            <a href="events.php">Explore Events</a>

            <?php if ($userRole === "student"): ?>

                <a href="students-dashboard.php">
                    Student Dashboard
                </a>

            <?php elseif ($userRole === "coordinator"): ?>

                <a href="coordinator-dashboard.php">
                    Coordinator Dashboard
                </a>

            <?php elseif ($userRole === "main_coordinator"): ?>

                <a href="coordinator-dashboard.php">
                    Coordinator Dashboard
                </a>

                <a href="role-management.php">
                    Role Management
                </a>

            <?php endif; ?>

        </div>

        <div class="cs-profile-nav-actions">

            <a href="profile.php">My Profile</a>

            <a href="logout.php" class="cs-logout">
                Logout
            </a>

        </div>

    </nav>

    <!-- Profile Section -->

    <main class="cs-profile-page">

        <div class="cs-profile-card">

            <h1 class="cs-profile-title">
                My Profile
            </h1>

            <div class="cs-profile-info">

                <div class="cs-profile-row">
                    <div class="cs-profile-label">
                        Full Name
                    </div>

                    <div class="cs-profile-value">
                        <?= safeOutput($user["name"]) ?>
                    </div>
                </div>

                <div class="cs-profile-row">
                    <div class="cs-profile-label">
                        College Roll Number
                    </div>

                    <div class="cs-profile-value">
                        <?= safeOutput($user["roll_number"]) ?>
                    </div>
                </div>

                <div class="cs-profile-row">
                    <div class="cs-profile-label">
                        Email Address
                    </div>

                    <div class="cs-profile-value">
                        <?= safeOutput($user["email"]) ?>
                    </div>
                </div>

                <div class="cs-profile-row">
                    <div class="cs-profile-label">
                        Department
                    </div>

                    <div class="cs-profile-value">
                        <?= safeOutput($user["department"]) ?>
                    </div>
                </div>

                <div class="cs-profile-row">
                    <div class="cs-profile-label">
                        Account Role
                    </div>

                    <div class="cs-profile-value">
                        <?= safeOutput(ucwords(str_replace("_", " ", $userRole))) ?>
                    </div>
                </div>

            </div>

            <div class="cs-profile-actions">

                <a href="<?= safeOutput($dashboardUrl) ?>" class="cs-profile-btn">
                    <?= safeOutput($dashboardLabel) ?>
                </a>

                <?php if ($userRole === "main_coordinator"): ?>

                    <a href="role-management.php" class="cs-profile-btn">
                        Manage Coordinators
                    </a>

                <?php endif; ?>

                <a href="index.php" class="cs-profile-btn secondary">
                    Back to Home
                </a>

            </div>

        </div>

    </main>

</body>
</html>
