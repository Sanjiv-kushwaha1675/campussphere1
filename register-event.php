
<?php

session_start();

header("Content-Type: application/json; charset=UTF-8");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

function sendJsonResponse(
    int $statusCode,
    bool $success,
    string $message
): void {

    http_response_code($statusCode);

    echo json_encode([
        "success" => $success,
        "message" => $message
    ], JSON_UNESCAPED_UNICODE);

    exit;
}


/* =====================================
   CHECK REQUEST METHOD
===================================== */

if ($_SERVER["REQUEST_METHOD"] !== "POST") {

    header("Allow: POST");

    sendJsonResponse(
        405,
        false,
        "Invalid request method."
    );
}


/* =====================================
   CHECK LOGIN
===================================== */

if (!isset($_SESSION["student_id"])) {

    sendJsonResponse(
        401,
        false,
        "Please log in with your student account."
    );
}


require_once __DIR__ . "/db.php";


try {

    /* =====================================
       STEP 1: VERIFY STUDENT ACCOUNT
    ===================================== */

    $studentQuery = $pdo->prepare(
        "SELECT id, name, roll_number, role
         FROM students
         WHERE id = :id
         LIMIT 1"
    );

    $studentQuery->execute([
        "id" => (int) $_SESSION["student_id"]
    ]);

    $student = $studentQuery->fetch(PDO::FETCH_ASSOC);

    if (
        !$student ||
        strtolower(trim($student["role"] ?? "")) !== "student"
    ) {

        $_SESSION = [];
        session_destroy();

        sendJsonResponse(
            401,
            false,
            "Student account not found or student access is no longer available. Please log in again."
        );
    }

    $studentId = (int) $student["id"];

    $_SESSION["student_name"] = $student["name"];
    $_SESSION["student_roll"] = $student["roll_number"];
    $_SESSION["student_role"] = "student";


    /* =====================================
       STEP 2: VERIFY CSRF TOKEN
    ===================================== */

    $submittedCsrf = $_POST["csrfToken"] ?? "";

    $sessionCsrf = $_SESSION["student_registration_csrf"] ?? "";

    if (
        !is_string($submittedCsrf) ||
        !is_string($sessionCsrf) ||
        $sessionCsrf === "" ||
        !hash_equals($sessionCsrf, $submittedCsrf)
    ) {

        sendJsonResponse(
            403,
            false,
            "Invalid or expired request. Refresh the page and try again."
        );
    }


    /* =====================================
       STEP 3: VALIDATE EVENT ID
    ===================================== */

    $eventId = filter_input(
        INPUT_POST,
        "eventId",
        FILTER_VALIDATE_INT
    );

    if (
        $eventId === false ||
        $eventId === null ||
        $eventId < 1
    ) {

        sendJsonResponse(
            400,
            false,
            "Please select a valid event."
        );
    }


    /* =====================================
       STEP 4: START TRANSACTION
    ===================================== */

    $pdo->beginTransaction();


    /* =====================================
       STEP 5: LOCK EVENT ROW
    ===================================== */

    $eventQuery = $pdo->prepare(
        "SELECT
            id,
            name,
            event_date,
            start_time,
            end_time,
            total_seats,
            registration_open
         FROM events
         WHERE id = :event_id
         LIMIT 1
         FOR UPDATE"
    );

    $eventQuery->execute([
        "event_id" => $eventId
    ]);

    $event = $eventQuery->fetch(PDO::FETCH_ASSOC);

    if (!$event) {

        $pdo->rollBack();

        sendJsonResponse(
            404,
            false,
            "This event does not exist."
        );
    }


    /* =====================================
       STEP 6: CHECK REGISTRATION OPEN
    ===================================== */

    if ((int) $event["registration_open"] !== 1) {

        $pdo->rollBack();

        sendJsonResponse(
            403,
            false,
            "Registration is closed by the event management team. New registrations are no longer being accepted."
        );
    }


    /* =====================================
       STEP 7: CHECK EVENT CAPACITY
    ===================================== */

    if (
        $event["total_seats"] === null ||
        (int) $event["total_seats"] <= 0
    ) {

        $pdo->rollBack();

        sendJsonResponse(
            409,
            false,
            "Registration is not available because the event capacity has not been configured yet."
        );
    }

    $totalSeats = (int) $event["total_seats"];


    /* =====================================
       STEP 8: CHECK EXISTING REGISTRATION
    ===================================== */

    $existingQuery = $pdo->prepare(
        "SELECT
            id,
            status,
            registration_date
         FROM event_registrations
         WHERE student_id = :student_id
           AND event_id = :event_id
         LIMIT 1
         FOR UPDATE"
    );

    $existingQuery->execute([
        "student_id" => $studentId,
        "event_id" => $eventId
    ]);

    $existingRegistration = $existingQuery->fetch(
        PDO::FETCH_ASSOC
    );


    if ($existingRegistration) {

        $existingStatus = $existingRegistration["status"];


        // Already active registration.

        if (
            in_array(
                $existingStatus,
                [
                    "Approved",
                    "Waiting List",
                    "Registered"
                ],
                true
            )
        ) {

            $pdo->rollBack();

            sendJsonResponse(
                409,
                false,
                "You already have a registration for this event. Please check your Student Dashboard."
            );
        }


        // Preserve historical rejected registration.

        if ($existingStatus === "Rejected") {

            $pdo->rollBack();

            sendJsonResponse(
                409,
                false,
                "Your previous registration for this event was rejected. Please contact the event management team if you need assistance."
            );
        }


        // Only Cancelled registrations can be reused.

        if ($existingStatus !== "Cancelled") {

            $pdo->rollBack();

            sendJsonResponse(
                409,
                false,
                "Your existing registration cannot be processed. Please contact the event management team."
            );
        }
    }


    /* =====================================
       STEP 9: VALIDATE EVENT DATE AND TIME
    ===================================== */

    $eventDate = $event["event_date"];
    $startTime = $event["start_time"];
    $endTime = $event["end_time"];

    $validDate = false;

    if (
        !empty($eventDate) &&
        preg_match('/^\d{4}-\d{2}-\d{2}$/', $eventDate)
    ) {

        $dateParts = explode("-", $eventDate);

        $validDate = checkdate(
            (int) $dateParts[1],
            (int) $dateParts[2],
            (int) $dateParts[0]
        );
    }


    $validTime = false;

    if (
        !empty($startTime) &&
        !empty($endTime)
    ) {

        $startTimestamp = strtotime($startTime);
        $endTimestamp = strtotime($endTime);

        $validTime = (
            $startTimestamp !== false &&
            $endTimestamp !== false &&
            $startTimestamp < $endTimestamp
        );
    }


    /* =====================================
       STEP 10: CHECK APPROVED EVENT TIME
       CONFLICTS
    ===================================== */

    if ($validDate && $validTime) {

        $conflictQuery = $pdo->prepare(
            "SELECT
                e.name,
                e.start_time,
                e.end_time
             FROM event_registrations er

             INNER JOIN events e
                ON er.event_id = e.id

             WHERE er.student_id = :student_id

             AND er.event_id <> :event_id

             AND er.status = 'Approved'

             AND e.event_date = :event_date

             AND e.start_time IS NOT NULL
             AND e.end_time IS NOT NULL

             AND e.start_time < :target_end_time
             AND e.end_time > :target_start_time

             LIMIT 1"
        );

        $conflictQuery->execute([
            "student_id" => $studentId,
            "event_id" => $eventId,
            "event_date" => $eventDate,
            "target_end_time" => $endTime,
            "target_start_time" => $startTime
        ]);

        $conflictingEvent = $conflictQuery->fetch(
            PDO::FETCH_ASSOC
        );


        if ($conflictingEvent) {

            $pdo->rollBack();

            sendJsonResponse(
                409,
                false,
                "Time conflict! You are already approved for " .
                $conflictingEvent["name"] .
                " during an overlapping time. Please select another event."
            );
        }
    }


    /* =====================================
       STEP 11: COUNT APPROVED REGISTRATIONS
    ===================================== */

    $approvedQuery = $pdo->prepare(
        "SELECT COUNT(*)
         FROM event_registrations
         WHERE event_id = :event_id
           AND status = 'Approved'"
    );

    $approvedQuery->execute([
        "event_id" => $eventId
    ]);

    $approvedSeats = (int) $approvedQuery->fetchColumn();


    /* =====================================
       STEP 12: DECIDE REGISTRATION STATUS
    ===================================== */

    if ($approvedSeats < $totalSeats) {

        $newStatus = "Approved";

    } else {

        $newStatus = "Waiting List";
    }


    /* =====================================
       STEP 13: SAVE REGISTRATION
    ===================================== */

    if ($existingRegistration) {

        // Reuse old Cancelled registration.
        // Reset cancellation reason and registration date.

        $registrationQuery = $pdo->prepare(
            "UPDATE event_registrations
             SET
                status = :status,
                cancel_reason = NULL,
                registration_date = CURRENT_TIMESTAMP
             WHERE id = :registration_id"
        );

        $registrationQuery->execute([
            "status" => $newStatus,
            "registration_id" => (int) $existingRegistration["id"]
        ]);

        $registrationId = (int) $existingRegistration["id"];

    } else {

        // New registration.
        // cancel_reason remains NULL by default.

        $registrationQuery = $pdo->prepare(
            "INSERT INTO event_registrations
                (
                    student_id,
                    event_id,
                    status,
                    cancel_reason
                )
             VALUES
                (
                    :student_id,
                    :event_id,
                    :status,
                    NULL
                )"
        );

        $registrationQuery->execute([
            "student_id" => $studentId,
            "event_id" => $eventId,
            "status" => $newStatus
        ]);

        $registrationId = (int) $pdo->lastInsertId();
    }


    /* =====================================
       STEP 14: CALCULATE FIFO POSITION
    ===================================== */

    $waitingPosition = null;

    if ($newStatus === "Waiting List") {

        $dateQuery = $pdo->prepare(
            "SELECT registration_date
             FROM event_registrations
             WHERE id = :id"
        );

        $dateQuery->execute([
            "id" => $registrationId
        ]);

        $registrationDate = $dateQuery->fetchColumn();


        $positionQuery = $pdo->prepare(
            "SELECT COUNT(*)
             FROM event_registrations
             WHERE event_id = :event_id
               AND status = 'Waiting List'
               AND (
                    registration_date < :registration_date
                    OR (
                        registration_date = :same_date
                        AND id <= :registration_id
                    )
               )"
        );

        $positionQuery->execute([
            "event_id" => $eventId,
            "registration_date" => $registrationDate,
            "same_date" => $registrationDate,
            "registration_id" => $registrationId
        ]);

        $waitingPosition = (int) $positionQuery->fetchColumn();
    }


    /* =====================================
       STEP 15: COMMIT TRANSACTION
    ===================================== */

    $pdo->commit();


    /* =====================================
       STEP 16: SEND RESPONSE
    ===================================== */

    if ($newStatus === "Approved") {

        sendJsonResponse(
            201,
            true,
            "Congratulations! Your registration for " .
            $event["name"] .
            " has been approved. Your seat is confirmed."
        );

    } else {

        sendJsonResponse(
            201,
            true,
            "Your registration for " .
            $event["name"] .
            " has been added to the Waiting List. Your current waiting-list position is " .
            $waitingPosition .
            ". Please check your Student Dashboard for updates."
        );
    }


} catch (PDOException $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }


    // Duplicate registration protection.

    if (
        isset($e->errorInfo[1]) &&
        (int) $e->errorInfo[1] === 1062
    ) {

        sendJsonResponse(
            409,
            false,
            "You already have a registration for this event. Please check your Student Dashboard."
        );
    }


    error_log(
        "CampusSphere registration error: " .
        $e->getMessage()
    );

    sendJsonResponse(
        500,
        false,
        "Registration could not be completed. Please try again."
    );


} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        "CampusSphere registration error: " .
        $e->getMessage()
    );

    sendJsonResponse(
        500,
        false,
        "Registration could not be completed. Please try again."
    );
}

?>
