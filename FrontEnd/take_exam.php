<?php
require_once __DIR__ . '/includes/forms.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'student') {
    header('Location: index.php');
    exit;
}

if (!empty($_SESSION['initial_login'])) {
    header('Location: student_dashboard.php');
    exit;
}

require_once __DIR__ . '/includes/db.php';
header('Cache-Control: no-store');

function examText(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$examId = filter_input(INPUT_GET, 'exam_id', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1]
]);

if (!$examId) {
    http_response_code(400);
    exit('Invalid exam ID.');
}

$studentId = (int) $_SESSION['user_id'];
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$error = '';
$answers = [];

if ($isPost) {
    verifyForm();
}

try {
    // Use the same eligibility checks when opening and submitting the exam.
    $eligible = "
        FROM exam_assignments a
        JOIN exams e ON e.id = a.exam_id
        JOIN users u ON u.id = a.student_user_id
        WHERE a.exam_id = ? AND a.student_user_id = ?
          AND u.role = 'student' AND u.must_change_password = 0
          AND e.status = 'published' AND a.started_at IS NOT NULL
          AND a.submitted_at IS NULL AND a.deadline_at > UTC_TIMESTAMP()
    ";

    
    if ($isPost && ($_POST['action'] ?? '') === 'page_hidden') {
        $log = $pdo->prepare(
            "INSERT INTO exam_visibility_events
                 (exam_id, student_user_id, received_at_utc)
             SELECT a.exam_id, a.student_user_id, UTC_TIMESTAMP()
             $eligible
               AND e.monitor_page_hidden = 1"
        );
        $log->execute([$examId, $studentId]);

        http_response_code(204);
        exit;
    }
    $stmt = $pdo->prepare("SELECT e.title, e.description, e.monitor_page_hidden $eligible");
    $stmt->execute([$examId, $studentId]);
    $exam = $stmt->fetch();

    if (!$exam) {
        header('Location: student_dashboard.php');
        exit;
    }

    $stmt = $pdo->prepare(
        'SELECT id, question_text, option_a, option_b, option_c, option_d
         FROM questions
         WHERE exam_id = ?
         ORDER BY question_order, id'
    );
    $stmt->execute([$examId]);
    $questions = $stmt->fetchAll();

    if ($isPost && $questions) {
        $posted = $_POST['answers'] ?? [];
        $posted = is_array($posted) ? $posted : [];

        foreach ($questions as $question) {
            $id = (int) $question['id'];
            $choice = $posted[$id] ?? null;

            if (in_array($choice, ['A', 'B', 'C', 'D'], true)) {
                $answers[$id] = $choice;
            }
        }

        if (count($answers) !== count($questions)) {
            $error = 'Choose one answer for every question.';
        } else {
            $save = $pdo->prepare(
                "UPDATE exam_assignments a
                 JOIN exams e ON e.id = a.exam_id
                 JOIN users u ON u.id = a.student_user_id
                 SET a.answers_json = ?, a.submitted_at = UTC_TIMESTAMP()
                 WHERE a.exam_id = ? AND a.student_user_id = ?
                   AND u.role = 'student' AND u.must_change_password = 0
                   AND e.status = 'published' AND a.started_at IS NOT NULL
                   AND a.submitted_at IS NULL AND a.deadline_at > UTC_TIMESTAMP()"
            );
            $save->execute([
                json_encode((object) $answers, JSON_THROW_ON_ERROR),
                $examId,
                $studentId
            ]);

            if ($save->rowCount() === 1) {
                header('Location: student_dashboard.php', true, 303);
                exit;
            }

            // The exam may have closed, expired, or been submitted in another tab.
            $exam = false;
            $error = 'This attempt is no longer open. Check its status on your dashboard.';
        }
    }
} catch (PDOException $exception) {
    error_log($exception->getMessage());
    http_response_code(500);
    exit('Could not load or save the exam. Please try again.');
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Take exam | Exam Monitor</title>
    <link rel="stylesheet" href="css/teacher-dashboard.css">
</head>

<body>
    <main class="wrap">
        <p><a href="student_dashboard.php">← Student dashboard</a></p>

        <?php if ($error !== ''): ?>
        <p class="status error" role="alert"><?= examText($error) ?></p>
        <?php endif; ?>

        <?php if ($exam): ?>
        <h1><?= examText($exam['title']) ?></h1>
        <?php if (($exam['description'] ?? '') !== ''): ?>
        <p class="welcome preserve-lines"><?= examText($exam['description']) ?></p>
        <?php endif; ?>

        <?php if ($questions): ?>
        <?php if ($exam['monitor_page_hidden']): ?>
        <p class="status">
            Monitoring is on. Your teacher can see when this exam page becomes hidden.
        </p>
        <?php endif; ?>

        <form method="post" id="exam-answers">
            <?= csrfField() ?>

            <?php foreach ($questions as $index => $question): ?>
            <?php $id = (int) $question['id']; ?>
            <fieldset class="question-review">
                <legend>
                    <?= $index + 1 ?>. <?= examText($question['question_text']) ?>
                </legend>

                <?php foreach (['A', 'B', 'C', 'D'] as $letter): ?>
                <p>
                    <label>
                        <input type="radio" name="answers[<?= $id ?>]" value="<?= $letter ?>" required
                            <?= ($answers[$id] ?? '') === $letter ? 'checked' : '' ?>>
                        <?= $letter ?>.
                        <?= examText($question['option_' . strtolower($letter)]) ?>
                    </label>
                </p>
                <?php endforeach; ?>
            </fieldset>
            <?php endforeach; ?>

            <p>Your answers are final when you submit.</p>
            <button class="primary" type="submit">Submit exam</button>
        </form>
        <?php else: ?>
        <p>This exam has no questions available.</p>
        <?php endif; ?>
        <?php endif; ?>
    </main>
    <?php if ($exam && $questions && $exam['monitor_page_hidden']): ?>
    <script>
    const answerForm = document.getElementById('exam-answers');
    let submitting = false;

    answerForm.addEventListener('submit', () => {
        submitting = true;
    });

    window.addEventListener('pageshow', () => {
        submitting = false;
    });

    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState !== 'hidden' || submitting) {
            return;
        }

        const eventData = new URLSearchParams({
            action: 'page_hidden',
            csrf_token: answerForm.elements.namedItem('csrf_token').value
        });

        navigator.sendBeacon(answerForm.action, eventData);
    });
    </script>
    <?php endif; ?>
</body>

</html>