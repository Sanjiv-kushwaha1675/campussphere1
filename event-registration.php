
<?php
session_start();

require_once __DIR__ . "/db.php";

// Prevent browser caching.
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

// Check login.
if (!isset($_SESSION["student_id"])) {
    header("Location: login.html");
    exit;
}

// Verify current account role from database.
$studentQuery = $pdo->prepare(
    "SELECT id, role
     FROM students
     WHERE id = :id
     LIMIT 1"
);

$studentQuery->execute([
    "id" => (int) $_SESSION["student_id"]
]);

$currentStudent = $studentQuery->fetch(PDO::FETCH_ASSOC);

if (!$currentStudent) {
    header("Location: login.html");
    exit;
}

// If the account is Coordinator or Main Coordinator,
// show a professional access message instead of redirecting.
if ($currentStudent["role"] !== "student") {

    $roleLabel = "User";

    if ($currentStudent["role"] === "coordinator") {
        $roleLabel = "Coordinator";
    } elseif ($currentStudent["role"] === "main_coordinator") {
        $roleLabel = "Main Coordinator";
    }

    http_response_code(403);
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Registration Not Available | CampusSphere</title>

        <style>
            * {
                margin: 0;
                padding: 0;
                box-sizing: border-box;
            }

            body {
                font-family: Arial, sans-serif;
                background: #0a1424;
                color: #f1f5f9;
                min-height: 100vh;
                display: flex;
                align-items: center;
                justify-content: center;
                padding: 20px;
            }

            .message-card {
                width: 100%;
                max-width: 520px;
                padding: 38px 30px;
                text-align: center;
                background: #14243a;
                border: 1px solid #30445d;
                border-radius: 16px;
                box-shadow: 0 12px 35px rgba(0, 0, 0, 0.25);
            }

            .icon {
                width: 65px;
                height: 65px;
                margin: 0 auto 22px;
                display: flex;
                align-items: center;
                justify-content: center;
                background: #263b55;
                border-radius: 50%;
                color: #93c5fd;
                font-size: 30px;
            }

            .logo {
                color: #93c5fd;
                font-size: 23px;
                font-weight: bold;
                margin-bottom: 28px;
            }

            h1 {
                font-size: 25px;
                margin-bottom: 15px;
            }

            .description {
                color: #b7c5d6;
                line-height: 1.7;
                margin-bottom: 15px;
            }

            .role {
                display: inline-block;
                margin: 8px 0 20px;
                padding: 8px 15px;
                border-radius: 20px;
                background: #263b55;
                color: #93c5fd;
                font-size: 14px;
                font-weight: bold;
            }

            .note {
                color: #9aabbf;
                font-size: 13px;
                line-height: 1.6;
                margin-bottom: 25px;
            }

            .button {
                display: inline-block;
                padding: 13px 22px;
                margin: 5px;
                border-radius: 8px;
                background: #60a5fa;
                color: #0a1424;
                font-weight: bold;
                text-decoration: none;
                transition: background 0.2s;
            }

            .button:hover {
                background: #93c5fd;
            }

            .secondary {
                background: #263b55;
                color: #dbeafe;
            }

            .secondary:hover {
                background: #344e6c;
            }

            @media (max-width: 480px) {
                .message-card {
                    padding: 28px 20px;
                }

                h1 {
                    font-size: 22px;
                }
            }
        </style>
    </head>

    <body>
        <main class="message-card">

            <div class="logo">CampusSphere</div>

            <div class="icon">i</div>

            <h1>Registration Not Available</h1>

            <p class="description">
                You are currently logged in as a
                <strong><?= htmlspecialchars($roleLabel, ENT_QUOTES, "UTF-8") ?></strong>.
                Event registration is available only to Student accounts.
            </p>

            <div class="role">
                <?= htmlspecialchars($roleLabel, ENT_QUOTES, "UTF-8") ?> Account
            </div>

            <p class="note">
                Your role is to organize and manage campus events.
                Thank you for helping us maintain a fair event registration process.
            </p>

            <a href="index.php" class="button">Back to Home</a>

            <a href="events.php" class="button secondary">Explore Events</a>

        </main>
    </body>
    </html>
    <?php
    exit;
}

// Refresh session role.
$_SESSION["student_role"] = $currentStudent["role"];

// Generate CSRF token for student event registration.
if (
    empty($_SESSION["student_registration_csrf"]) ||
    !is_string($_SESSION["student_registration_csrf"])
) {
    $_SESSION["student_registration_csrf"] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION["student_registration_csrf"];

// Get event ID from URL.
$eventId = filter_input(
    INPUT_GET,
    "id",
    FILTER_VALIDATE_INT
);

if (
    $eventId === false ||
    $eventId === null ||
    $eventId < 1
) {
    http_response_code(404);
    exit("Invalid event selected.");
}

// Fetch event details from database.
$eventQuery = $pdo->prepare(
    "SELECT
        id,
        name,
        category,
        event_date,
        venue,
        start_time,
        end_time
     FROM events
     WHERE id = :id
     LIMIT 1"
);

$eventQuery->execute([
    "id" => $eventId
]);

$selectedEvent = $eventQuery->fetch(PDO::FETCH_ASSOC);

if (!$selectedEvent) {
    http_response_code(404);
    exit("The selected event does not exist.");
}

// Escape output.
function h($value): string {
    return htmlspecialchars(
        (string) ($value ?? ""),
        ENT_QUOTES,
        "UTF-8"
    );
}

// Format event date.
$displayDate = "To be announced";

if (
    !empty($selectedEvent["event_date"]) &&
    preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedEvent["event_date"])
) {
    $timestamp = strtotime($selectedEvent["event_date"]);

    if ($timestamp !== false) {
        $displayDate = date("d M Y", $timestamp);
    }
} elseif (!empty($selectedEvent["event_date"])) {
    $displayDate = $selectedEvent["event_date"];
}

// Format event time.
function formatEventTime($time): string {
    if (empty($time)) {
        return "To be announced";
    }

    $timestamp = strtotime($time);

    if ($timestamp === false) {
        return "To be announced";
    }

    return date("h:i A", $timestamp);
}

$displayStartTime = formatEventTime($selectedEvent["start_time"]);
$displayEndTime = formatEventTime($selectedEvent["end_time"]);

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Event Registration | CampusSphere</title>

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: Arial, sans-serif;
            background: #0a1424;
            color: #f1f5f9;
            min-height: 100vh;
            padding: 30px 16px;
        }

        .logo {
            text-align: center;
            color: #93c5fd;
            font-size: 25px;
            font-weight: bold;
            margin-bottom: 28px;
        }

        .registration-card {
            width: 100%;
            max-width: 600px;
            margin: auto;
            padding: 30px;
            background: #14243a;
            border: 1px solid #30445d;
            border-radius: 16px;
            box-shadow: 0 12px 35px rgba(0, 0, 0, 0.2);
        }

        h1 {
            font-size: 27px;
            margin-bottom: 10px;
        }

        .intro {
            color: #aebed0;
            line-height: 1.6;
            margin-bottom: 25px;
        }

        .event-info {
            padding: 16px;
            margin-bottom: 24px;
            background: #1b304a;
            border-radius: 10px;
            line-height: 1.8;
            overflow-wrap: anywhere;
        }

        .event-info strong {
            color: #93c5fd;
        }

        .form-group {
            margin-bottom: 18px;
        }

        label {
            display: block;
            font-size: 14px;
            font-weight: bold;
            margin-bottom: 8px;
        }

        input,
        select {
            width: 100%;
            padding: 13px;
            border: 1px solid #3a5069;
            border-radius: 8px;
            background: #0e1b2b;
            color: #f1f5f9;
            outline: none;
        }

        input:focus,
        select:focus {
            border-color: #60a5fa;
        }

        input[readonly],
        select:disabled {
            opacity: 0.85;
            cursor: not-allowed;
        }

        .submit-btn {
            width: 100%;
            padding: 14px;
            border: none;
            border-radius: 8px;
            background: #60a5fa;
            color: #0a1424;
            font-size: 16px;
            font-weight: bold;
            cursor: pointer;
            transition: background 0.2s;
        }

        .submit-btn:hover:not(:disabled) {
            background: #93c5fd;
        }

        .submit-btn:disabled {
            opacity: 0.7;
            cursor: not-allowed;
        }

        .message {
            display: none;
            margin-top: 18px;
            padding: 14px;
            border-radius: 8px;
            line-height: 1.6;
            overflow-wrap: anywhere;
        }

        .success {
            display: block;
            background: #173b30;
            color: #bbf7d0;
            border: 1px solid #27664e;
        }

        .error {
            display: block;
            background: #48272c;
            color: #fecaca;
            border: 1px solid #7f343b;
        }

        .links {
            text-align: center;
            margin-top: 22px;
            line-height: 2;
        }

        a {
            color: #93c5fd;
            text-decoration: none;
        }

        a:hover {
            text-decoration: underline;
        }

        .note {
            color: #9aabbf;
            font-size: 12px;
            line-height: 1.6;
            margin-top: 20px;
        }

        @media (max-width: 480px) {
            .registration-card {
                padding: 21px;
            }

            h1 {
                font-size: 23px;
            }
        }
    </style>
</head>

<body>

    <div class="logo">CampusSphere</div>

    <main class="registration-card">

        <h1>Event Registration</h1>

        <p class="intro">
            Complete the form below to register for your selected campus event.
        </p>

        <div class="event-info">

            <div>
                <strong>Event:</strong>
                <span id="eventName"><?= h($selectedEvent["name"]) ?></span>
            </div>

            <div>
                <strong>Category:</strong>
                <span id="eventCategory"><?= h($selectedEvent["category"]) ?></span>
            </div>

            <div>
                <strong>Date:</strong>
                <span id="eventDate"><?= h($displayDate) ?></span>
            </div>

            <div>
                <strong>Venue:</strong>
                <span id="eventVenue"><?= h($selectedEvent["venue"]) ?></span>
            </div>

            <div>
                <strong>Start Time:</strong>
                <span id="eventStartTime"><?= h($displayStartTime) ?></span>
            </div>

            <div>
                <strong>End Time:</strong>
                <span id="eventEndTime"><?= h($displayEndTime) ?></span>
            </div>

        </div>

        <form id="registrationForm">

            <div class="form-group">
                <label for="studentName">Full Name</label>

                <input
                    type="text"
                    id="studentName"
                    placeholder="Your full name"
                    required
                    readonly
                >
            </div>

            <div class="form-group">
                <label for="rollNumber">Student Roll Number</label>

                <input
                    type="text"
                    id="rollNumber"
                    placeholder="Your roll number"
                    required
                    readonly
                >
            </div>

            <div class="form-group">
                <label for="studentEmail">Student Email Address</label>

                <input
                    type="email"
                    id="studentEmail"
                    placeholder="Your email address"
                    required
                    readonly
                >
            </div>

            <div class="form-group">
                <label for="department">Department</label>

                <select id="department" required disabled>
                    <option value="">Select your department</option>
                    <option value="CSE">Computer Science Engineering</option>
                    <option value="IT">Information Technology</option>
                    <option value="ECE">Electronics and Communication</option>
                    <option value="ME">Mechanical Engineering</option>
                    <option value="CE">Civil Engineering</option>
                    <option value="Other">Other</option>
                </select>
            </div>

            <button type="submit" class="submit-btn" id="submitButton" disabled>
                Loading Student Details...
            </button>

            <div
                id="registrationMessage"
                class="message"
                role="status"
                aria-live="polite"
            ></div>

        </form>

        <p class="note">
            Your registration is processed through CampusSphere.
            After registering, visit your Student Dashboard to check
            your registration status.
        </p>

        <div class="links">
            <a href="events.php">← Back to Events</a><br>
            <a href="students-dashboard.php">Student Dashboard</a><br>
            <a href="index.php">Back to Home</a>
        </div>

    </main>

    <script>
        const eventId = <?= json_encode((string) $selectedEvent["id"]) ?>;
        const csrfToken = <?= json_encode($csrfToken) ?>;

        const registrationForm =
            document.getElementById("registrationForm");

        const registrationMessage =
            document.getElementById("registrationMessage");

        const submitButton =
            document.getElementById("submitButton");

        let registrationCompleted = false;
        let studentDetailsLoaded = false;

        function showMessage(message, type) {
            registrationMessage.textContent = message;
            registrationMessage.className = "message " + type;
        }

        async function loadStudentDetails() {

            submitButton.disabled = true;
            submitButton.textContent = "Loading Student Details...";

            try {

                const response = await fetch("student-details.php", {
                    method: "GET",
                    cache: "no-store"
                });

                const result = await response.json();

                if (response.status === 401) {
                    window.location.href = "login.html";
                    return;
                }

                if (!response.ok || !result.success) {
                    throw new Error(
                        result.message || "Unable to load student details."
                    );
                }

                const student = result.student;

                document.getElementById("studentName").value =
                    student.name || "";

                document.getElementById("rollNumber").value =
                    student.rollNumber || "";

                document.getElementById("studentEmail").value =
                    student.email || "";

                document.getElementById("department").value =
                    student.department || "";

                studentDetailsLoaded = true;

                submitButton.disabled = false;
                submitButton.textContent = "Submit Registration";

            } catch (error) {

                showMessage(
                    error.message ||
                    "Unable to load your details. Please refresh the page.",
                    "error"
                );

                console.error(error);

            }
        }

        loadStudentDetails();

        registrationForm.addEventListener(
            "submit",
            async function (event) {

                event.preventDefault();

                if (registrationCompleted) {
                    return;
                }

                if (!studentDetailsLoaded) {
                    showMessage(
                        "Your student details are still loading. Please wait and try again.",
                        "error"
                    );
                    return;
                }

                submitButton.disabled = true;
                submitButton.textContent = "Submitting Registration...";

                try {

                    const response = await fetch("register-event.php", {
                        method: "POST",

                        headers: {
                            "Content-Type":
                                "application/x-www-form-urlencoded"
                        },

                        body: new URLSearchParams({
                            eventId: eventId,
                            csrfToken: csrfToken
                        })
                    });

                    const result = await response.json();

                    if (response.status === 401) {

                        showMessage(
                            "Your login session has expired. Please log in again.",
                            "error"
                        );

                        setTimeout(function () {
                            window.location.href = "login.html";
                        }, 1200);

                        return;
                    }

                    if (response.status === 409) {

                        showMessage(
                            result.message ||
                            "Registration conflict. Please check your Student Dashboard.",
                            "error"
                        );

                        return;
                    }

                    if (!response.ok || !result.success) {

                        showMessage(
                            result.message ||
                            "Registration failed. Please try again.",
                            "error"
                        );

                        return;
                    }

                    registrationCompleted = true;

                    submitButton.textContent = "Registration Successful";
                    submitButton.disabled = true;

                    showMessage(
                        result.message ||
                        "Registration successful! Check your Student Dashboard for registration status.",
                        "success"
                    );

                } catch (error) {

                    showMessage(
                        "Unable to connect to the server. Please try again.",
                        "error"
                    );

                    console.error(error);

                } finally {

                    if (!registrationCompleted) {
                        submitButton.disabled = !studentDetailsLoaded;
                        submitButton.textContent = "Submit Registration";
                    }

                }
            }
        );
    </script>

</body>
</html>
```