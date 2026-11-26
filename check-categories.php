
<?php

require_once __DIR__ . "/db.php";

echo "<h2>CampusSphere Database Check</h2>";

echo "<p><b>Connected Database:</b> ";

echo htmlspecialchars($pdo->query("SELECT DATABASE()")->fetchColumn());

echo "</p>";

echo "<h3>Categories found through PHP:</h3>";

$stmt = $pdo->query("
    SELECT id, name
    FROM categories
    ORDER BY id ASC
");

$categories = $stmt->fetchAll(PDO::FETCH_ASSOC);

echo "<p>Total Categories: " . count($categories) . "</p>";

echo "<table border='1' cellpadding='10'>";

echo "<tr><th>ID</th><th>Category Name</th></tr>";

foreach ($categories as $category) {

    echo "<tr>";

    echo "<td>" . (int)$category["id"] . "</td>";

    echo "<td>" . htmlspecialchars($category["name"]) . "</td>";

    echo "</tr>";

}

echo "</table>";

?>
