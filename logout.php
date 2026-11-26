
<?php

// Prevent browser from caching sensitive pages.
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("Expires: 0");

// Start the current session.
session_start();

// Clear all session variables.
$_SESSION = [];

// Expire the session cookie.
if (ini_get("session.use_cookies")) {

    $params = session_get_cookie_params();

    setcookie(
        session_name(),
        "",
        [
            "expires" => time() - 42000,
            "path" => $params["path"],
            "domain" => $params["domain"],
            "secure" => $params["secure"],
            "httponly" => $params["httponly"],
            "samesite" => "Lax"
        ]
    );
}

// Destroy the current session.
session_destroy();

// Redirect to homepage.
header("Location: index.php");
exit;

?>
