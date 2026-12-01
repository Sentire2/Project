<?php
require_once __DIR__ . '/includes/forms.php';

if (
    !isset($_SESSION['user_id']) ||
    ($_SESSION['role'] ?? '') !== 'student'
) {
    header('Location: index.php');
    exit;
}

require_once __DIR__ . '/includes/db.php';

$stmt = $pdo->prepare(
    "SELECT name, must_change_password
     FROM users
     WHERE id = ? AND role = 'student'"
);
$stmt->execute([$_SESSION['user_id']]);
$student = $stmt->fetch();

if (!$student) {
    $_SESSION = [];
    session_destroy();
    header('Location: index.php');
    exit;
}

if (!empty($_SESSION['initial_login']) && !$student['must_change_password']) {
    $_SESSION = [];
    session_destroy();
    header('Location: index.php');
    exit;
}

if ($student['must_change_password']) {
    header('Location: change_password.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyForm();

    $examId = filter_input(INPUT_POST, 'exam_id', FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1]
    ]);

    if (!$examId) {
        http_response_code(400);
        exit('Invalid exam ID.');
    }

    try {
        $start = $pdo->prepare(
            "UPDATE exam_assignments a
             JOIN exams e ON e.id = a.exam_id
             SET a.started_at = UTC_TIMESTAMP(),
                 a.deadline_at = TIMESTAMPADD(MINUTE, e.duration_minutes, UTC_TIMESTAMP())
             WHERE a.exam_id = ?
               AND a.student_user_id = ?
               AND e.status = 'published'
               AND a.started_at IS NULL
               AND a.submitted_at IS NULL"
        );
        $start->execute([$examId, $_SESSION['user_id']]);
    } catch (PDOException $exception) {
        error_log($exception->getMessage());
        http_response_code(500);
        exit('Could not start the exam. Please return to the dashboard and try again.');
    }

    header('Location: take_exam.php?exam_id=' . $examId, true, 303);
    exit;
}

$assignedExams = [];
$assignmentError = '';

try {
    $stmt = $pdo->prepare(
        "SELECT e.id, e.title, e.duration_minutes,
                a.started_at, a.submitted_at,
                TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), a.deadline_at) AS seconds_left
         FROM exam_assignments a
         JOIN exams e ON e.id = a.exam_id
         WHERE a.student_user_id = ? AND e.status = 'published'
         ORDER BY a.assigned_at DESC, e.id DESC"
    );
    $stmt->execute([$_SESSION['user_id']]);
    $assignedExams = $stmt->fetchAll();
} catch (PDOException $exception) {
    error_log($exception->getMessage());
    $assignmentError = 'Could not load your assigned exams.';
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student Dashboard</title>
    <link rel="stylesheet" href="css/style.css">
</head>

<body>
    <main class="login-container">
        <h1>Student Dashboard</h1>

        <p>Welcome, <?= htmlspecialchars($student['name'], ENT_QUOTES, 'UTF-8') ?>!</p>
        <p>You are logged in successfully.</p>

        <section aria-labelledby="camera-heading">
            <h2 id="camera-heading">Camera check</h2>
            <p>Check that your face is visible before starting the exam.</p>

            <button type="button" id="camera-toggle">Test camera</button>
            <p id="camera-status" role="status"></p>

            <video id="camera-preview" muted playsinline hidden
                style="width: 100%; max-width: 320px; border-radius: 8px;"></video>
        </section>

        <script>
        {
            const preview = document.getElementById('camera-preview');
            const button = document.getElementById('camera-toggle');
            const status = document.getElementById('camera-status');
            let request = 0;

            function stopPreview(message = '') {
                request++;
                preview.srcObject?.getTracks().forEach(track => track.stop());
                preview.srcObject = null;
                preview.hidden = true;
                button.disabled = false;
                button.textContent = 'Test camera';
                status.textContent = message;
            }

            button.addEventListener('click', async () => {
                if (preview.srcObject) {
                    stopPreview('Camera stopped.');
                    return;
                }

                if (!navigator.mediaDevices?.getUserMedia) {
                    status.textContent =
                        'Camera access requires a supported browser and HTTPS or localhost.';
                    return;
                }

                const current = ++request;
                button.disabled = true;
                status.textContent = 'Waiting for camera permission…';

                try {
                    const stream = await navigator.mediaDevices.getUserMedia({
                        video: {
                            facingMode: {
                                ideal: 'user'
                            }
                        },
                        audio: false
                    });

                    // The student may have left while the permission prompt was open.
                    if (current !== request) {
                        stream.getTracks().forEach(track => track.stop());
                        return;
                    }

                    preview.srcObject = stream;
                    preview.hidden = false;

                    stream.getVideoTracks()[0].addEventListener('ended', () => {
                        if (current === request) {
                            stopPreview('Camera disconnected.');
                        }
                    }, {
                        once: true
                    });

                    await preview.play();
                    if (current !== request) return;

                    button.disabled = false;
                    button.textContent = 'Stop camera';
                    status.textContent = 'Can you see your face clearly?';
                } catch (error) {
                    if (current !== request) return;

                    const messages = {
                        NotAllowedError: 'Allow camera access in your browser settings, then try again.',
                        NotFoundError: 'No camera was found on this device.'
                    };

                    stopPreview(messages[error.name] ?? 'Could not open the camera. Please try again.');
                }
            });

            window.addEventListener('pagehide', () => stopPreview());
        }
        </script>

        <section aria-labelledby="assigned-heading">
            <h2 id="assigned-heading">My assigned exams</h2>

            <?php if ($assignmentError !== ''): ?>
            <p role="alert"><?= htmlspecialchars($assignmentError, ENT_QUOTES, 'UTF-8') ?></p>
            <?php elseif (!$assignedExams): ?>
            <p>You have no exams available right now.</p>
            <?php else: ?>
            <ul>
                <?php foreach ($assignedExams as $exam): ?>
                <li>
                    <strong><?= htmlspecialchars($exam['title'], ENT_QUOTES, 'UTF-8') ?></strong>
                    · <?= (int) $exam['duration_minutes'] ?> minutes

                    <?php if ($exam['submitted_at'] !== null): ?>
                    <p><strong>Submitted</strong></p>

                    <?php elseif ($exam['started_at'] === null): ?>
                    <form method="post" action="student_dashboard.php">
                        <?= csrfField() ?>
                        <input type="hidden" name="exam_id" value="<?= (int) $exam['id'] ?>">
                        <button type="submit">Start exam</button>
                    </form>

                    <?php elseif ((int) $exam['seconds_left'] > 0): ?>
                    <p>
                        <?= (int) ceil((int) $exam['seconds_left'] / 60) ?> min remaining ·
                        <a href="take_exam.php?exam_id=<?= (int) $exam['id'] ?>">Continue exam</a>
                    </p>

                    <?php else: ?>
                    <p>Time is up.</p>
                    <?php endif; ?>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </section>

        <form action="logout.php" method="POST">
            <?= csrfField() ?>
            <button type="submit">Log out</button>
        </form>
    </main>
</body>

</html>