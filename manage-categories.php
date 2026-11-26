
<?php

session_start();

require_once "db.php";

// Prevent browser caching of this protected page.
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

function h($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, "UTF-8");
}

// Login check.
if (!isset($_SESSION["student_id"])) {
    header("Location: login.html");
    exit;
}

// Verify the current role directly from the database.
try {
    $userStmt = $pdo->prepare(
        "SELECT id, name, role
         FROM students
         WHERE id = ?
         LIMIT 1"
    );

    $userStmt->execute([(int) $_SESSION["student_id"]]);
    $currentUser = $userStmt->fetch(PDO::FETCH_ASSOC);

    if (!$currentUser) {
        $_SESSION = [];
        session_destroy();

        header("Location: login.html");
        exit;
    }

    $_SESSION["student_name"] = $currentUser["name"];
    $_SESSION["student_role"] = $currentUser["role"];

    if ($currentUser["role"] !== "main_coordinator") {
        http_response_code(403);
        exit("Access Denied. Only the Main Coordinator can manage categories.");
    }

} catch (PDOException $e) {
    error_log("Category authentication error: " . $e->getMessage());
    http_response_code(500);
    exit("Unable to verify account.");
}

// Create CSRF token.
if (empty($_SESSION["category_csrf_token"])) {
    $_SESSION["category_csrf_token"] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION["category_csrf_token"];

$message = "";
$messageType = "success";

// Handle category actions.
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $postedToken = $_POST["csrf_token"] ?? "";

    if (
        !is_string($postedToken) ||
        !hash_equals($csrfToken, $postedToken)
    ) {
        http_response_code(403);
        exit("Invalid security token. Please refresh the page and try again.");
    }

    $action = $_POST["action"] ?? "";

    try {

        // ADD CATEGORY
        if ($action === "add") {

            $categoryName = trim($_POST["category_name"] ?? "");

            if ($categoryName === "") {
                throw new RuntimeException("Please enter a category name.");
            }

            if (mb_strlen($categoryName) > 100) {
                throw new RuntimeException("Category name cannot exceed 100 characters.");
            }

            $duplicateStmt = $pdo->prepare(
                "SELECT id
                 FROM categories
                 WHERE LOWER(TRIM(name)) = LOWER(TRIM(?))
                 LIMIT 1"
            );

            $duplicateStmt->execute([$categoryName]);

            if ($duplicateStmt->fetch()) {
                throw new RuntimeException("This category already exists.");
            }

            $insertStmt = $pdo->prepare(
                "INSERT INTO categories (name)
                 VALUES (?)"
            );

            $insertStmt->execute([$categoryName]);

            $message = "Category added successfully.";
        }

        // EDIT CATEGORY
        elseif ($action === "edit") {

            $categoryId = filter_var(
                $_POST["category_id"] ?? null,
                FILTER_VALIDATE_INT
            );

            $categoryName = trim($_POST["category_name"] ?? "");

            if (!$categoryId || $categoryId < 1) {
                throw new RuntimeException("Invalid category selected.");
            }

            if ($categoryName === "") {
                throw new RuntimeException("Please enter a category name.");
            }

            if (mb_strlen($categoryName) > 100) {
                throw new RuntimeException("Category name cannot exceed 100 characters.");
            }

            $pdo->beginTransaction();

            $oldStmt = $pdo->prepare(
                "SELECT id, name
                 FROM categories
                 WHERE id = ?
                 FOR UPDATE"
            );

            $oldStmt->execute([$categoryId]);
            $oldCategory = $oldStmt->fetch(PDO::FETCH_ASSOC);

            if (!$oldCategory) {
                throw new RuntimeException("Category not found.");
            }

            $duplicateStmt = $pdo->prepare(
                "SELECT id
                 FROM categories
                 WHERE LOWER(TRIM(name)) = LOWER(TRIM(?))
                   AND id <> ?
                 LIMIT 1"
            );

            $duplicateStmt->execute([
                $categoryName,
                $categoryId
            ]);

            if ($duplicateStmt->fetch()) {
                throw new RuntimeException("Another category already uses this name.");
            }

            // Update the category name.
            $updateCategory = $pdo->prepare(
                "UPDATE categories
                 SET name = ?
                 WHERE id = ?"
            );

            $updateCategory->execute([
                $categoryName,
                $categoryId
            ]);

            // Keep the old events.category column synchronized.
            // Also migrate any matching legacy events without category_id.
            $updateEvents = $pdo->prepare(
                "UPDATE events
                 SET category = ?,
                     category_id = ?
                 WHERE category_id = ?
                    OR (
                        category_id IS NULL
                        AND LOWER(TRIM(category)) = LOWER(TRIM(?))
                    )"
            );

            $updateEvents->execute([
                $categoryName,
                $categoryId,
                $categoryId,
                $oldCategory["name"]
            ]);

            $pdo->commit();

            $message = "Category updated successfully.";
        }

        // DELETE CATEGORY
        elseif ($action === "delete") {

            $categoryId = filter_var(
                $_POST["category_id"] ?? null,
                FILTER_VALIDATE_INT
            );

            if (!$categoryId || $categoryId < 1) {
                throw new RuntimeException("Invalid category selected.");
            }

            $pdo->beginTransaction();

            $categoryStmt = $pdo->prepare(
                "SELECT id, name
                 FROM categories
                 WHERE id = ?
                 FOR UPDATE"
            );

            $categoryStmt->execute([$categoryId]);
            $category = $categoryStmt->fetch(PDO::FETCH_ASSOC);

            if (!$category) {
                throw new RuntimeException("Category not found.");
            }

            // Check linked events before deleting.
            $countStmt = $pdo->prepare(
                "SELECT COUNT(*)
                 FROM events
                 WHERE category_id = ?
                    OR (
                        category_id IS NULL
                        AND LOWER(TRIM(category)) = LOWER(TRIM(?))
                    )"
            );

            $countStmt->execute([
                $categoryId,
                $category["name"]
            ]);

            $eventCount = (int) $countStmt->fetchColumn();

            if ($eventCount > 0) {
                throw new RuntimeException(
                    "Cannot delete this category because " .
                    $eventCount .
                    " event(s) are using it. Edit those events and move them to another category first."
                );
            }

            $deleteStmt = $pdo->prepare(
                "DELETE FROM categories
                 WHERE id = ?"
            );

            $deleteStmt->execute([$categoryId]);

            $pdo->commit();

            $message = "Category deleted successfully.";
        }

        else {
            throw new RuntimeException("Invalid action.");
        }

        // Rotate token after a successful action.
        $_SESSION["category_csrf_token"] = bin2hex(random_bytes(32));
        $csrfToken = $_SESSION["category_csrf_token"];

    } catch (RuntimeException $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $message = $e->getMessage();
        $messageType = "error";

    } catch (PDOException $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log("Category management error: " . $e->getMessage());

        if ($e->getCode() === "23000") {
            $message = "This category cannot be changed or deleted because it conflicts with existing records.";
        } else {
            $message = "A database error occurred. Please try again.";
        }

        $messageType = "error";
    }
}

// Load categories and count their linked events.
try {

    $categoryStmt = $pdo->query(
        "SELECT
            c.id,
            c.name,
            c.created_at,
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
         ORDER BY c.name ASC"
    );

    $categories = $categoryStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {

    error_log("Category listing error: " . $e->getMessage());
    http_response_code(500);
    exit("Unable to load categories.");
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Manage Categories | CampusSphere</title>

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
            max-width: 850px;
            margin: 35px auto;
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
            padding: 25px;
            margin-bottom: 22px;
        }

        h1 {
            font-size: 23px;
            margin-bottom: 12px;
        }

        h2 {
            font-size: 20px;
            margin-bottom: 18px;
        }

        p {
            color: #b7c6dc;
            line-height: 1.7;
            margin-bottom: 16px;
        }

        label {
            display: block;
            margin-bottom: 9px;
            color: #dceaff;
            font-weight: bold;
        }

        input {
            width: 100%;
            padding: 13px;
            border-radius: 7px;
            border: 1px solid #344d6d;
            background: #0a1424;
            color: white;
            outline: none;
            font-size: 15px;
            margin-bottom: 14px;
        }

        input:focus {
            border-color: #56b6ff;
        }

        .button {
            display: inline-block;
            border: none;
            cursor: pointer;
            text-decoration: none;
            background: #1678d3;
            color: white;
            padding: 11px 16px;
            border-radius: 7px;
            font-weight: bold;
            font-size: 14px;
            margin: 3px;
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

        .edit-button {
            background: #8a641c;
        }

        .edit-button:hover {
            background: #a77a24;
        }

        .delete-button {
            background: #a83243;
        }

        .delete-button:hover {
            background: #c23d50;
        }

        .category-item {
            background: #142943;
            border: 1px solid #2a405f;
            border-radius: 10px;
            padding: 17px;
            margin-bottom: 13px;
        }

        .category-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
        }

        .category-name {
            font-size: 17px;
            font-weight: bold;
            color: #eef4ff;
        }

        .event-count {
            display: inline-block;
            color: #a9d9ff;
            background: #193b5a;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 12px;
            margin-top: 9px;
        }

        .actions {
            display: flex;
            gap: 5px;
            flex-wrap: wrap;
        }

        .message {
            padding: 14px;
            border-radius: 8px;
            margin-bottom: 20px;
            line-height: 1.6;
        }

        .success-message {
            background: #193b35;
            color: #a8f0d4;
            border: 1px solid #286451;
        }

        .error-message {
            background: #422a1c;
            color: #ffdbb9;
            border: 1px solid #80502e;
        }

        .empty {
            text-align: center;
            padding: 25px;
            color: #a9bad3;
            background: #142943;
            border-radius: 9px;
        }

        .note {
            color: #a9bad3;
            font-size: 13px;
            margin-top: 12px;
            margin-bottom: 0;
        }

        .footer-links {
            text-align: center;
            margin-top: 22px;
        }

        @media (max-width: 550px) {
            .card {
                padding: 19px;
            }

            .category-top {
                align-items: flex-start;
                flex-direction: column;
            }

            .actions {
                width: 100%;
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
        Main Coordinator Portal<br>
        Manage all event categories from one place.
    </div>

    <?php if ($message !== ""): ?>
        <div class="message <?= $messageType === "error" ? "error-message" : "success-message" ?>">
            <?= h($message) ?>
        </div>
    <?php endif; ?>

    <section class="card">

        <h1>Add New Category</h1>

        <p>
            Create a category that can be selected while creating or editing an event.
        </p>

        <form method="POST" action="manage-categories.php">

            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
            <input type="hidden" name="action" value="add">

            <label for="category_name">Category Name</label>

            <input
                type="text"
                id="category_name"
                name="category_name"
                maxlength="100"
                placeholder="Example: Gaming, Workshop, Music"
                required
            >

            <button type="submit" class="button">
                Add Category
            </button>

        </form>

    </section>

    <section class="card">

        <h2>All Categories</h2>

        <p>
            View, edit, and delete the categories available in CampusSphere.
        </p>

        <?php if (count($categories) > 0): ?>

            <?php foreach ($categories as $category): ?>

                <div class="category-item">

                    <div class="category-top">

                        <div>
                            <div class="category-name">
                                <?= h($category["name"]) ?>
                            </div>

                            <span class="event-count">
                                <?= (int) $category["event_count"] ?>
                                Event(s)
                            </span>
                        </div>

                        <div class="actions">

                            <button
                                type="button"
                                class="button edit-button"
                                onclick="editCategory(
                                    <?= (int) $category["id"] ?>,
                                    <?= h(json_encode(
                                        $category["name"],
                                        JSON_HEX_TAG |
                                        JSON_HEX_APOS |
                                        JSON_HEX_QUOT |
                                        JSON_HEX_AMP
                                    )) ?>
                                )"
                            >
                                Edit
                            </button>

                            <form
                                method="POST"
                                action="manage-categories.php"
                                onsubmit="return confirm('Are you sure you want to delete this category?');"
                            >

                                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="category_id" value="<?= (int) $category["id"] ?>">

                                <button type="submit" class="button delete-button">
                                    Delete
                                </button>

                            </form>

                        </div>

                    </div>

                </div>

            <?php endforeach; ?>

        <?php else: ?>

            <div class="empty">
                No categories found. Add your first category above.
            </div>

        <?php endif; ?>

        <p class="note">
            Categories linked to events cannot be deleted. First edit those events
            and assign them to another category. Their registrations and event
            records will not be deleted.
        </p>

    </section>

    <div class="footer-links">

        <a href="coordinator.php" class="button secondary">
            Coordinator Management
        </a>

        <a href="coordinator-dashboard.php" class="button secondary">
            Event Dashboard
        </a>

        <a href="index.php" class="button secondary">
            Back to Home
        </a>

    </div>

</div>

<script>
function editCategory(categoryId, currentName) {

    const newName = prompt(
        "Enter the new category name:",
        currentName
    );

    if (newName === null) {
        return;
    }

    if (newName.trim() === "") {
        alert("Category name cannot be empty.");
        return;
    }

    const form = document.createElement("form");

    form.method = "POST";
    form.action = "manage-categories.php";

    const fields = {
        csrf_token: <?= json_encode($csrfToken) ?>,
        action: "edit",
        category_id: categoryId,
        category_name: newName.trim()
    };

    for (const key in fields) {

        const input = document.createElement("input");

        input.type = "hidden";
        input.name = key;
        input.value = fields[key];

        form.appendChild(input);
    }

    document.body.appendChild(form);
    form.submit();
}
</script>

</body>
</html>
