
<?php
session_start();

require_once __DIR__ . "/db.php";

function h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

$isLoggedIn = isset($_SESSION["student_id"]);

$userName = "";
$userRole = "";
$profilePhoto = "";

$allowedRoles = [
    "student",
    "coordinator",
    "main_coordinator"
];

if ($isLoggedIn) {

    try {

        $stmt = $pdo->prepare("
            SELECT *
            FROM students
            WHERE id = ?
            LIMIT 1
        ");

        $stmt->execute([$_SESSION["student_id"]]);

        $currentUser = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($currentUser) {

            $userRole = strtolower(trim($currentUser["role"] ?? ""));

            if (!in_array($userRole, $allowedRoles, true)) {

                session_unset();
                session_destroy();

                $isLoggedIn = false;

            } else {

                $userName = $currentUser["name"] ?? "User";
                $profilePhoto = $currentUser["profile_photo"] ?? "";

                $_SESSION["student_name"] = $userName;
                $_SESSION["student_role"] = $userRole;

            }

        } else {

            session_unset();
            session_destroy();

            $isLoggedIn = false;
        }

    } catch (PDOException $e) {

        error_log("Homepage authentication error: " . $e->getMessage());

        http_response_code(500);
        exit("Something went wrong. Please try again later.");
    }
}

$profileInitial = $userName !== ""
    ? strtoupper(substr($userName, 0, 1))
    : "U";


/* =====================================
   LOAD CATEGORIES FROM DATABASE
===================================== */

$categories = [];

try {

    $categoryStmt = $pdo->query("
        SELECT id, name
        FROM categories
        ORDER BY
            CASE LOWER(name)
                WHEN 'sports' THEN 1
                WHEN 'cultural' THEN 2
                WHEN 'technical' THEN 3
                WHEN 'gaming' THEN 4
                ELSE 5
            END,
            name ASC
    ");

    $categories = $categoryStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {

    error_log("Homepage category loading error: " . $e->getMessage());
}


/* =====================================
   CATEGORY ICONS AND DESCRIPTIONS
===================================== */

$categoryIcons = [
    "sports" => "🏆",
    "cultural" => "🎭",
    "technical" => "💻",
    "gaming" => "🎮",
    "music" => "🎵",
    "workshop" => "🛠️",
    "dance" => "💃",
    "art" => "🎨",
    "literature" => "📚",
    "photography" => "📸",
    "quiz" => "🧠",
    "business" => "💼"
];

$categoryDescriptions = [
    "sports" => "Compete. Play. Win.",
    "cultural" => "Celebrate creativity.",
    "technical" => "Build. Innovate. Learn.",
    "gaming" => "Play your way.",
    "music" => "Feel the rhythm.",
    "workshop" => "Learn something new.",
    "dance" => "Express yourself.",
    "art" => "Show your creativity.",
    "literature" => "Explore the world of words.",
    "photography" => "Capture special moments.",
    "quiz" => "Challenge your knowledge.",
    "business" => "Ideas. Innovation. Growth."
];

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>CampusSphere | Discover Campus Events</title>

    <meta name="description"
        content="Discover college events, explore campus activities, and register for exciting experiences with CampusSphere.">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link
        href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap"
        rel="stylesheet">

    <link rel="stylesheet" href="style.css">

    <style>
        /* ================= PROFILE MENU ================= */

        .profile-area {
            position: relative;
            display: flex;
            align-items: center;
        }

        .profile-trigger {
            width: 44px;
            height: 44px;
            border-radius: 50%;
            border: 2px solid rgba(255,255,255,0.25);
            background: #263c59;
            color: #ffffff;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            overflow: hidden;
            font-size: 18px;
            font-weight: 700;
            padding: 0;
            flex-shrink: 0;
        }

        .profile-trigger img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            border-radius: 50%;
        }

        .profile-dropdown {
            position: absolute;
            top: calc(100% + 12px);
            right: 0;
            width: 245px;
            box-sizing: border-box;
            background: #ffffff;
            color: #172033;
            border: 1px solid #e5e7eb;
            border-radius: 13px;
            padding: 10px;
            box-shadow: 0 12px 35px rgba(0,0,0,0.18);
            z-index: 99999;
            display: none;
        }

        .profile-dropdown.show {
            display: block;
        }

        .profile-user-info {
            padding: 12px 10px;
            border-bottom: 1px solid #e5e7eb;
            margin-bottom: 7px;
        }

        .profile-user-info strong {
            display: block;
            font-size: 14px;
            color: #172033;
            overflow-wrap: anywhere;
        }

        .profile-user-info span {
            display: block;
            font-size: 12px;
            color: #64748b;
            margin-top: 4px;
            text-transform: capitalize;
        }

        .profile-dropdown a {
            display: block;
            padding: 10px;
            border-radius: 8px;
            color: #263449;
            text-decoration: none;
            font-size: 13px;
            transition: background 0.2s ease;
            box-sizing: border-box;
        }

        .profile-dropdown a:hover {
            background: #f1f5f9;
        }

        .profile-dropdown .logout-link {
            color: #dc2626;
            border-top: 1px solid #e5e7eb;
            margin-top: 6px;
            padding-top: 12px;
        }

        /* ================= MOBILE PROFILE FIX ================= */

        @media (max-width: 768px) {

            .nav-actions {
                position: relative;
            }

            .profile-area {
                position: static;
            }

            .profile-dropdown {
                position: absolute;
                top: calc(100% + 10px);
                right: 0;

                width: min(260px, calc(100vw - 32px));
                max-width: calc(100vw - 32px);

                box-sizing: border-box;
                padding: 12px;

                background: #ffffff;
                color: #172033;

                border: 1px solid #e5e7eb;
                border-radius: 13px;

                box-shadow: 0 12px 35px rgba(0, 0, 0, 0.25);

                z-index: 99999;
            }

            .profile-dropdown.show {
                display: block;
            }

            .profile-user-info,
            .profile-dropdown a {
                width: 100%;
                box-sizing: border-box;
            }

        }
    </style>

    <script src="script.js" defer></script>
    <script src="event.js" defer></script>
</head>

<body>

    <!-- ================= NAVIGATION ================= -->

    <header class="site-header">
        <nav class="navbar container" aria-label="Main navigation">

            <a href="index.php" class="logo">
                Campus<span>Sphere</span>
            </a>

            <button
                class="menu-toggle"
                id="menuToggle"
                type="button"
                aria-label="Open navigation menu"
                aria-expanded="false"
                aria-controls="navLinks">
                ☰
            </button>

            <div class="nav-links" id="navLinks">

                <a href="index.php" class="active">Home</a>

                <a href="events.php">Explore Events</a>

                <a href="#categories">Categories</a>

                <a href="#about">About Us</a>

                <?php if ($isLoggedIn && $userRole === "student"): ?>

                    <a href="students-dashboard.php">
                        Student Dashboard
                    </a>

                <?php elseif ($isLoggedIn && $userRole === "coordinator"): ?>

                    <a href="coordinator-dashboard.php">
                        Coordinator Dashboard
                    </a>

                <?php elseif ($isLoggedIn && $userRole === "main_coordinator"): ?>

                    <a href="coordinator-dashboard.php">
                        Event Dashboard
                    </a>

                    <a href="coordinator.php">
                        Manage Coordinators
                    </a>

                    <a href="role-management.php">
                        Role Management
                    </a>

                <?php endif; ?>

            </div>

            <div class="nav-actions">

                <?php if (!$isLoggedIn): ?>

                    <a href="login.html" class="btn btn-secondary">
                        Login
                    </a>

                    <a href="signup.html" class="btn btn-primary">
                        Join Now
                    </a>

                <?php else: ?>

                    <div class="profile-area">

                        <button
                            type="button"
                            class="profile-trigger"
                            id="profileTrigger"
                            aria-label="Open profile menu"
                            aria-expanded="false"
                            aria-controls="profileDropdown">

                            <?php if (!empty($profilePhoto)): ?>

                                <img
                                    src="<?= h($profilePhoto) ?>"
                                    alt="Profile Photo">

                            <?php else: ?>

                                <?= h($profileInitial) ?>

                            <?php endif; ?>

                        </button>

                        <div class="profile-dropdown" id="profileDropdown">

                            <div class="profile-user-info">

                                <strong><?= h($userName) ?></strong>

                                <span>
                                    <?= h(str_replace("_", " ", $userRole)) ?>
                                </span>

                            </div>

                            <a href="profile.php">
                                My Profile
                            </a>

                            <?php if ($userRole === "student"): ?>

                                <a href="students-dashboard.php">
                                    Student Dashboard
                                </a>

                                <a href="students-dashboard.php#registered">
                                    My Registrations
                                </a>

                            <?php elseif ($userRole === "coordinator"): ?>

                                <a href="coordinator-dashboard.php">
                                    Coordinator Dashboard
                                </a>

                            <?php elseif ($userRole === "main_coordinator"): ?>

                                <a href="coordinator-dashboard.php">
                                    Event Dashboard
                                </a>

                                <a href="coordinator.php">
                                    Manage Coordinators
                                </a>

                                <a href="role-management.php">
                                    Role Management
                                </a>

                                <a href="manage-categories.php">
                                    Category Management
                                </a>

                            <?php endif; ?>

                            <a href="logout.php" class="logout-link">
                                Logout
                            </a>

                        </div>
                    </div>

                <?php endif; ?>

            </div>

        </nav>
    </header>


    <main>

        <!-- ================= HERO SECTION ================= -->

        <section class="hero container">

            <div class="hero-content">

                <span class="eyebrow">
                    YOUR CAMPUS. YOUR COMMUNITY.
                </span>

                <h1>
                    Make Your Campus
                    <span>Unforgettable.</span>
                </h1>

                <p>
                    Discover exciting college events, connect with
                    talented students, and turn your campus life into
                    something extraordinary.
                </p>

                <div class="hero-buttons">

                    <a href="events.php" class="btn btn-primary">
                        Explore Events <span aria-hidden="true">→</span>
                    </a>

                    <a href="#about" class="btn btn-secondary">
                        Learn More
                    </a>

                </div>

                <div class="hero-stats">

                    <div>
                        <strong>Explore</strong>
                        <span>Campus Events</span>
                    </div>

                    <div>
                        <strong>Connect</strong>
                        <span>With Students</span>
                    </div>

                    <div>
                        <strong>Experience</strong>
                        <span>Something New</span>
                    </div>

                </div>

            </div>

            <div class="hero-visual">

                <div class="hero-image-placeholder">

                    <span class="hero-image-icon" aria-hidden="true">🎓</span>

                    <p>Where Campus Life Comes Alive</p>

                    <span class="hero-image-caption">
                        Events · Ideas · Community
                    </span>

                </div>

                <div class="floating-card">

                    <span aria-hidden="true">✦</span>

                    <div>
                        <strong>Your Next Experience</strong>
                        <p>Discover something exciting.</p>
                    </div>

                </div>

            </div>

        </section>


        <!-- ================= CATEGORIES ================= -->

        <section class="categories-section container" id="categories">

            <div class="section-heading">

                <div>

                    <span class="eyebrow">FIND YOUR INTEREST</span>

                    <h2>Explore by Category</h2>

                    <p>
                        Find activities that match your interests
                        and discover your campus community.
                    </p>

                </div>

                <a href="events.php" class="text-link">
                    View All Events →
                </a>

            </div>

            <div class="category-grid">

                <?php if (!empty($categories)): ?>

                    <?php foreach ($categories as $category): ?>

                        <?php

                            $categoryName = trim($category["name"]);

                            $categoryKey = strtolower($categoryName);

                            $categoryIcon = $categoryIcons[$categoryKey] ?? "✨";

                            $categoryDescription =
                                $categoryDescriptions[$categoryKey]
                                ?? "Discover exciting campus experiences.";

                            $categoryUrl = "events.php?category="
                                . rawurlencode($categoryName);

                        ?>

                        <a
                            href="<?= h($categoryUrl) ?>"
                            class="category-card">

                            <span class="category-icon" aria-hidden="true">
                                <?= h($categoryIcon) ?>
                            </span>

                            <h3><?= h($categoryName) ?></h3>

                            <p><?= h($categoryDescription) ?></p>

                            <span class="category-arrow" aria-hidden="true">
                                ↗
                            </span>

                        </a>

                    <?php endforeach; ?>

                <?php else: ?>

                    <p>
                        No categories are available right now.
                        Please check again later.
                    </p>

                <?php endif; ?>

            </div>

        </section>


        <!-- ================= FEATURED EVENTS ================= -->

        <section class="featured-section container" id="featured">

            <div class="section-heading">

                <div>

                    <span class="eyebrow">DON'T MISS OUT</span>

                    <h2>Featured Events</h2>

                    <p>
                        Take a look at some exciting experiences
                        waiting to be explored.
                    </p>

                </div>

                <a href="events.php" class="text-link">
                    Explore All →
                </a>

            </div>

            <div class="events-grid" id="featuredEvents">

                <!-- Event 1 -->

                <article class="event-card">

                    <a href="events-detail.php?id=1"
                        class="event-image event-image-tech"
                        aria-label="View TechNova Hackathon details">

                        <span class="event-image-symbol"
                            aria-hidden="true">⌘</span>

                        <span class="event-tag">Technical</span>

                    </a>

                    <div class="event-card-content">

                        <span class="event-status">Featured Event</span>

                        <h3>
                            <a href="events-detail.php?id=1">
                                TechNova Hackathon
                            </a>
                        </h3>

                        <p>
                            Turn your ideas into solutions and
                            collaborate with creative minds.
                        </p>

                        <div class="event-meta">
                            <span>📅 Date to be announced</span>
                            <span>📍 Campus Venue</span>
                        </div>

                        <a href="events-detail.php?id=1"
                            class="event-link">
                            View Details →
                        </a>

                    </div>

                </article>


                <!-- Event 2 -->

                <article class="event-card">

                    <a href="events-detail.php?id=2"
                        class="event-image event-image-culture"
                        aria-label="View Rhythm Fest details">

                        <span class="event-image-symbol"
                            aria-hidden="true">♫</span>

                        <span class="event-tag">Cultural</span>

                    </a>

                    <div class="event-card-content">

                        <span class="event-status">Campus Favourite</span>

                        <h3>
                            <a href="events-detail.php?id=2">
                                Rhythm Fest
                            </a>
                        </h3>

                        <p>
                            Celebrate music, dance, creativity,
                            and the spirit of campus life.
                        </p>

                        <div class="event-meta">
                            <span>📅 Date to be announced</span>
                            <span>📍 Campus Venue</span>
                        </div>

                        <a href="events-detail.php?id=2"
                            class="event-link">
                            View Details →
                        </a>

                    </div>

                </article>


                <!-- Event 3 -->

                <article class="event-card">

                    <a href="events-detail.php?id=3"
                        class="event-image event-image-sports"
                        aria-label="View Campus Sports Cup details">

                        <span class="event-image-symbol"
                            aria-hidden="true">🏆</span>

                        <span class="event-tag">Sports</span>

                    </a>

                    <div class="event-card-content">

                        <span class="event-status">Get Involved</span>

                        <h3>
                            <a href="events-detail.php?id=3">
                                Campus Sports Cup
                            </a>
                        </h3>

                        <p>
                            Bring your team together and experience
                            the thrill of friendly competition.
                        </p>

                        <div class="event-meta">
                            <span>📅 Date to be announced</span>
                            <span>📍 Campus Ground</span>
                        </div>

                        <a href="events-detail.php?id=3"
                            class="event-link">
                            View Details →
                        </a>

                    </div>

                </article>

            </div>

            <p class="demo-note">
                These are sample events for the frontend preview.
                Actual schedules and registrations will be connected
                to the database later.
            </p>

        </section>


        <!-- ================= ABOUT ================= -->

        <section class="about-section container" id="about">

            <div class="about-content">

                <span class="eyebrow">ABOUT CAMPUSSPHERE</span>

                <h2>One Campus. Endless Possibilities.</h2>

                <p>
                    CampusSphere brings campus activities into one
                    convenient place. Discover events, find your
                    interests, and stay connected with college life.
                </p>

                <a href="events.php" class="btn btn-primary">
                    Discover Events →
                </a>

            </div>

            <div class="about-highlight">

                <span aria-hidden="true">✦</span>

                <h3>Make Every Moment Count</h3>

                <p>
                    Explore opportunities beyond the classroom
                    and create memorable campus experiences.
                </p>

            </div>

        </section>


        <!-- ================= CALL TO ACTION ================= -->

        <section class="cta-section container">

            <span class="eyebrow">YOUR NEXT CHAPTER STARTS HERE</span>

            <h2>Ready to Be Part of Something Bigger?</h2>

            <p>
                Discover campus events and find your next
                favourite experience.
            </p>

            <div class="hero-buttons">

                <a href="events.php" class="btn btn-primary">
                    Explore Events →
                </a>

                <?php if (!$isLoggedIn): ?>

                    <a href="signup.html" class="btn btn-secondary">
                        Create Account
                    </a>

                <?php endif; ?>

            </div>

        </section>

    </main>


    <!-- ================= FOOTER ================= -->

    <footer class="site-footer">

        <div class="footer-content container">

            <div class="footer-brand">

                <a href="index.php" class="logo">
                    Campus<span>Sphere</span>
                </a>

                <p>
                    Connecting students through campus events.
                </p>

            </div>

            <div class="footer-links">

                <a href="index.php">Home</a>

                <a href="events.php">Events</a>

                <?php if (!$isLoggedIn): ?>

                    <a href="login.html">Login</a>

                    <a href="signup.html">Sign Up</a>

                <?php else: ?>

                    <a href="profile.php">My Profile</a>

                    <a href="logout.php">Logout</a>

                <?php endif; ?>

            </div>

        </div>

        <div class="footer-bottom container">

            <p>
                &copy; <span id="currentYear">2026</span>
                CampusSphere. All rights reserved.
            </p>

            <p>Built for campus communities.</p>

        </div>

    </footer>


    <!-- ================= PROFILE MENU JAVASCRIPT ================= -->

    <script>
        document.addEventListener("DOMContentLoaded", function () {

            const profileTrigger = document.getElementById("profileTrigger");
            const profileDropdown = document.getElementById("profileDropdown");

            if (profileTrigger && profileDropdown) {

                profileTrigger.addEventListener("click", function (event) {

                    event.stopPropagation();

                    const isOpen = profileDropdown.classList.toggle("show");

                    profileTrigger.setAttribute(
                        "aria-expanded",
                        isOpen ? "true" : "false"
                    );

                });

                document.addEventListener("click", function (event) {

                    if (
                        !profileDropdown.contains(event.target) &&
                        !profileTrigger.contains(event.target)
                    ) {

                        profileDropdown.classList.remove("show");

                        profileTrigger.setAttribute("aria-expanded", "false");

                    }

                });

                document.addEventListener("keydown", function (event) {

                    if (event.key === "Escape") {

                        profileDropdown.classList.remove("show");

                        profileTrigger.setAttribute("aria-expanded", "false");

                        profileTrigger.focus();

                    }

                });

            }

        });
    </script>

</body>
</html>
