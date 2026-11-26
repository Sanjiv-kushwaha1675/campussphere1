
<?php

session_start();

require_once __DIR__ . "/db.php";


function h($value): string {

    return htmlspecialchars(
        (string)($value ?? ""),
        ENT_QUOTES,
        "UTF-8"
    );

}


/* =====================================
   CURRENT USER / DYNAMIC NAVBAR
===================================== */

$isLoggedIn = isset($_SESSION["student_id"]);
$userRole = "";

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

        error_log("Explore navbar role error: " . $e->getMessage());

        $userRole = "";
    }

}


/* =====================================
   LOAD ALL CATEGORIES FROM DATABASE
===================================== */

try {

    $categoryStmt = $pdo->query("

        SELECT
            c.id,
            TRIM(c.name) AS name,

            (
                SELECT COUNT(*)
                FROM events e
                WHERE e.category_id = c.id
                   OR (
                        e.category_id IS NULL
                        AND LOWER(TRIM(e.category)) = LOWER(TRIM(c.name))
                   )
            ) AS event_count

        FROM categories c

        WHERE c.name IS NOT NULL
          AND TRIM(c.name) <> ''

        ORDER BY

            CASE LOWER(TRIM(c.name))

                WHEN 'technical' THEN 1
                WHEN 'cultural' THEN 2
                WHEN 'sports' THEN 3
                WHEN 'workshop' THEN 4
                WHEN 'gaming' THEN 5
                WHEN 'music' THEN 6

                ELSE 7

            END,

            c.name ASC

    ");

    $categories = $categoryStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {

    error_log("Explore categories error: " . $e->getMessage());

    http_response_code(500);

    exit("Unable to load categories. Please try again later.");

}


/* =====================================
   LOAD EVENTS FROM DATABASE
===================================== */

try {

    $stmt = $pdo->query("

        SELECT

            e.id,
            e.name,
            e.category,
            e.category_id,
            e.event_date,
            e.venue,

            COALESCE(
                NULLIF(TRIM(c.name), ''),
                e.category
            ) AS category_name

        FROM events e

        LEFT JOIN categories c

            ON e.category_id = c.id

        ORDER BY e.id DESC

    ");

    $events = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {

    error_log("Explore events error: " . $e->getMessage());

    http_response_code(500);

    exit("Unable to load events. Please try again later.");

}


/* =====================================
   CATEGORY VISUALS
===================================== */

$visuals = [

    "technical" => ["💻", "visual-tech"],

    "cultural"  => ["🎭", "visual-culture"],

    "sports"    => ["🏆", "visual-sports"],

    "gaming"    => ["🎮", "visual-gaming"],

    "workshop"  => ["🛠️", "visual-workshop"],

    "music"     => ["🎵", "visual-music"]

];


/* =====================================
   SELECT CATEGORY FROM URL
===================================== */

$selectedCategory = strtolower(

    trim((string)($_GET["category"] ?? ""))

);

?>

<!DOCTYPE html>

<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Explore Events | CampusSphere</title>

    <meta
        name="description"
        content="Explore and discover exciting college events on CampusSphere."
    >

    <link rel="preconnect" href="https://fonts.googleapis.com">

    <link
        rel="preconnect"
        href="https://fonts.gstatic.com"
        crossorigin
    >

    <link
        href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap"
        rel="stylesheet"
    >

    <link rel="stylesheet" href="style.css">

    <script src="script.js" defer></script>

    <script src="event.js" defer></script>


    <style>

        body {

            background: #111820;

            color: #E8EDF3;

        }


        .events-page {

            min-height: 75vh;

            padding: 55px 7%;

        }


        .events-heading {

            margin-bottom: 32px;

        }


        .events-heading .eyebrow {

            color: #91A4BA;

            font-size: 12px;

            font-weight: 700;

            letter-spacing: 2px;

            text-transform: uppercase;

            margin-bottom: 12px;

        }


        .events-heading h1 {

            font-size: clamp(30px, 5vw, 46px);

            margin-bottom: 12px;

            color: #F4F7FA;

        }


        .events-heading p {

            color: #A9B6C5;

            line-height: 1.7;

            max-width: 620px;

        }


        .events-toolbar {

            display: flex;

            gap: 14px;

            flex-wrap: wrap;

            margin: 30px 0 22px;

        }


        .events-search {

            flex: 1 1 260px;

        }


        .events-search input,

        .events-toolbar select {

            width: 100%;

            padding: 14px 16px;

            background: #1C2733;

            border: 1px solid #344454;

            border-radius: 8px;

            color: #F4F7FA;

            font: inherit;

            outline: none;

        }


        .events-search input:focus,

        .events-toolbar select:focus {

            border-color: #8CA9C5;

        }


        .events-toolbar select {

            flex: 0 1 200px;

        }


        .events-count {

            color: #A9B6C5;

            font-size: 14px;

            margin-bottom: 20px;

        }


        .events-grid {

            display: grid;

            grid-template-columns: repeat(3, minmax(0, 1fr));

            gap: 22px;

        }


        .explore-card {

            background: #1A2530;

            border: 1px solid #303E4C;

            border-radius: 13px;

            overflow: hidden;

            transition: transform 0.2s, border-color 0.2s;

        }


        .explore-card:hover {

            transform: translateY(-4px);

            border-color: #8299B0;

        }


        /* CATEGORY SHOWCASE */

        .category-showcase {

            margin: 28px 0 42px;

        }


        .category-showcase .events-heading {

            margin-bottom: 22px;

        }


        .category-showcase .events-heading h2 {

            color: #F4F7FA;

            font-size: clamp(22px, 3vw, 30px);

            margin-bottom: 8px;

        }


        .category-showcase .events-heading p {

            color: #A9B6C5;

        }


        .category-card {

            display: block;

            color: inherit;

            text-decoration: none;

        }


        .category-card .event-meta {

            margin-bottom: 18px;

        }


        .explore-visual {

            min-height: 170px;

            display: flex;

            align-items: center;

            justify-content: center;

            font-size: 48px;

        }


        .visual-tech {

            background: linear-gradient(135deg, #263D55, #3D5369);

        }


        .visual-culture {

            background: linear-gradient(135deg, #51404D, #786174);

        }


        .visual-sports {

            background: linear-gradient(135deg, #354D48, #52756A);

        }


        .visual-gaming {

            background: linear-gradient(135deg, #3D3F5C, #5D6084);

        }


        .visual-workshop {

            background: linear-gradient(135deg, #574C3D, #85775D);

        }


        .visual-music {

            background: linear-gradient(135deg, #4D405B, #77628A);

        }


        .explore-card-content {

            padding: 21px;

        }


        .event-category {

            display: inline-block;

            color: #C1CFDD;

            background: #2B3948;

            border-radius: 5px;

            padding: 6px 9px;

            font-size: 11px;

            font-weight: 700;

            text-transform: uppercase;

            letter-spacing: 0.5px;

            margin-bottom: 13px;

        }


        .explore-card h2 {

            color: #F3F6F9;

            font-size: 20px;

            margin-bottom: 11px;

        }


        .explore-card p {

            color: #A9B6C5;

            font-size: 14px;

            line-height: 1.7;

            margin-bottom: 17px;

        }


        .event-meta {

            color: #C2CCD7;

            font-size: 13px;

            line-height: 1.9;

            margin-bottom: 18px;

        }


        .event-details-link {

            display: inline-block;

            padding: 10px 15px;

            border: 1px solid #73879B;

            border-radius: 7px;

            color: #F4F7FA;

            text-decoration: none;

            font-size: 13px;

            font-weight: 600;

            transition: background 0.2s;

        }


        .event-details-link:hover {

            background: #344454;

        }


        .no-events {

            display: none;

            padding: 35px 15px;

            color: #B8C5D2;

            text-align: center;

            background: #1A2530;

            border: 1px solid #303E4C;

            border-radius: 10px;

        }


        .events-back {

            margin-top: 35px;

        }


        .events-back a {

            color: #C3D0DE;

            text-decoration: none;

        }


        .events-back a:hover {

            text-decoration: underline;

        }


        @media (max-width: 950px) {

            .events-grid {

                grid-template-columns: repeat(2, minmax(0, 1fr));

            }


            .events-page {

                padding: 45px 5%;

            }

        }


        @media (max-width: 600px) {

            .events-grid {

                grid-template-columns: 1fr;

            }


            .events-page {

                padding: 35px 5%;

            }


            .events-toolbar select {

                flex-basis: 100%;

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


        <button

            class="menu-toggle"

            id="menuToggle"

            aria-label="Open navigation menu"

            aria-expanded="false"

            aria-controls="navLinks"

            type="button"

        >☰</button>


        <nav class="nav-links" id="navLinks">

            <a href="index.php">Home</a>

            <a href="events.php" aria-current="page">Events</a>

            <a href="index.php#categories">Categories</a>

            <a href="index.php#about">About</a>

            <?php if ($isLoggedIn && $userRole === "student"): ?>

                <a href="students-dashboard.php">
                    Student Dashboard
                </a>

            <?php elseif (
                $isLoggedIn &&
                in_array($userRole, ["coordinator", "main_coordinator"], true)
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

        </nav>


        <div class="nav-actions">

            <?php if ($isLoggedIn): ?>

                <a href="logout.php" class="btn btn-primary">
                    Logout
                </a>

            <?php else: ?>

                <a href="login.html" class="btn btn-outline">
                    Login
                </a>

                <a href="signup.html" class="btn btn-primary">
                    Sign Up
                </a>

            <?php endif; ?>

        </div>

    </header>


    <main class="events-page">


        <section class="events-heading">

            <div class="eyebrow">CampusSphere / Discover</div>

            <h1>Explore Campus Events</h1>

            <p>

                Discover hackathons, cultural festivals, sports competitions

                and workshops happening across your campus.

                Find an event that matches your interests.

            </p>

        </section>


        <!-- SEARCH AND FILTER -->

        <section aria-label="Search and filter events">

            <div class="events-toolbar">

                <div class="events-search">

                    <input

                        type="search"

                        id="eventSearch"

                        placeholder="Search events..."

                        aria-label="Search events by name or description"

                    >

                </div>


                <select id="categoryFilter" aria-label="Filter by category">

                    <option value="all">All Categories</option>

                    <?php foreach ($categories as $category): ?>

                        <?php

                            $categoryValue = strtolower(

                                trim($category["name"])

                            );

                        ?>

                        <option

                            value="<?= h($categoryValue) ?>"

                            <?= $selectedCategory === $categoryValue ? "selected" : "" ?>

                        >

                            <?= h($category["name"]) ?>

                        </option>

                    <?php endforeach; ?>

                </select>


                <select id="sortEvents" aria-label="Sort events">

                    <option value="default">Default Order</option>

                    <option value="name">Name: A to Z</option>

                </select>

            </div>

        </section>


        <!-- ALL CATEGORY CARDS -->

        <section class="category-showcase" aria-label="Explore event categories">

            <div class="events-heading">

                <h2>Explore by Category</h2>

                <p>Select a category to view the events available in it.</p>

            </div>


            <div class="events-grid" id="categoriesGrid">

                <?php foreach ($categories as $categoryItem): ?>

                    <?php

                        $categoryName = trim(

                            (string)$categoryItem["name"]

                        );

                        $categoryKey = strtolower($categoryName);

                        $visual = $visuals[$categoryKey] ?? ["🎓", "visual-tech"];

                        $categoryUrl = "events.php?category="

                            . rawurlencode($categoryName)

                            . "#eventsGrid";

                        $categoryEventCount = (int)$categoryItem["event_count"];

                    ?>


                    <a

                        class="explore-card category-card"

                        href="<?= h($categoryUrl) ?>"

                        aria-label="Explore <?= h($categoryName) ?> events"

                    >

                        <div

                            class="explore-visual <?= h($visual[1]) ?>"

                            aria-hidden="true"

                        >

                            <?= h($visual[0]) ?>

                        </div>


                        <div class="explore-card-content">

                            <span class="event-category">CATEGORY</span>

                            <h2><?= h($categoryName) ?></h2>

                            <p>

                                Explore <?= h($categoryName) ?> events happening across your campus.

                            </p>


                            <div class="event-meta">

                                <?= $categoryEventCount ?>

                                <?= $categoryEventCount === 1 ? "Event" : "Events" ?>

                                available

                            </div>


                            <span class="event-details-link">

                                Explore Category →

                            </span>

                        </div>

                    </a>

                <?php endforeach; ?>

            </div>

        </section>


        <!-- EVENTS COUNT -->

        <section aria-label="Available events">

            <p class="events-count" id="eventsCount" aria-live="polite">

                Showing <?= count($events) ?> events

            </p>

        </section>


        <!-- EVENT CARDS -->

        <section

            class="events-grid"

            id="eventsGrid"

            aria-label="Available events"

        >

            <?php foreach ($events as $event): ?>

                <?php

                    $categoryName = trim(

                        (string)($event["category_name"] ?? "")

                    );

                    $category = strtolower($categoryName);

                    $visual = $visuals[$category] ?? ["🎓", "visual-tech"];

                ?>


                <article

                    class="explore-card"

                    data-category="<?= h($category) ?>"

                    data-name="<?= h(strtolower($event["name"])) ?>"

                >

                    <div

                        class="explore-visual <?= h($visual[1]) ?>"

                        aria-hidden="true"

                    >

                        <?= h($visual[0]) ?>

                    </div>


                    <div class="explore-card-content">

                        <span class="event-category">

                            <?= h($categoryName) ?>

                        </span>


                        <h2><?= h($event["name"]) ?></h2>


                        <p>

                            Explore event details and registration information.

                        </p>


                        <div class="event-meta">

                            📅 Date:

                            <?= h($event["event_date"] ?: "To be announced") ?>

                            <br>

                            📍 Venue:

                            <?= h($event["venue"] ?: "To be announced") ?>

                        </div>


                        <a

                            class="event-details-link"

                            href="events-detail.php?id=<?= (int)$event["id"] ?>"

                        >

                            View Details →

                        </a>

                    </div>

                </article>

            <?php endforeach; ?>

        </section>


        <div class="no-events" id="noEvents">

            <h2>No events found</h2>

            <p>

                Try a different search term or select another category.

            </p>

        </div>


        <div class="events-back">

            <a href="index.php">← Back to Home</a>

        </div>


    </main>


    <footer class="footer">

        <p>

            © <span id="currentYear">2026</span> CampusSphere. All rights reserved.

        </p>

        <p>Sample events for project demonstration.</p>

    </footer>


</body>

</html>
