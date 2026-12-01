<?php
require_once __DIR__ . '/includes/forms.php';

if (
    !isset($_SESSION['user_id']) ||
    ($_SESSION['role'] ?? '') !== 'teacher'
) {
    header('Location: index.php');
    exit;
}

require_once __DIR__ . '/includes/db.php';

function escapeExamText(string $value): string
{
    return htmlspecialchars(
        $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

$examId = filter_input(
    INPUT_GET,
    'exam_id',
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if (!$examId) {
    http_response_code(400);
    exit('Invalid exam ID.');
}

try {
    $stmt = $pdo->prepare(
        'SELECT id, title, description, duration_minutes, status, monitor_page_hidden
         FROM exams
         WHERE id = ? AND teacher_id = ?'
    );

    $stmt->execute([$examId, $_SESSION['user_id']]);
    $exam = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$exam) {
        http_response_code(404);
        exit('Exam not found.');
    }

    $visibilityEvents = [];

    if ($exam['monitor_page_hidden']) {
        $stmt = $pdo->prepare(
            "SELECT u.name, u.student_id,
                    DATE_ADD(v.received_at_utc, INTERVAL 9 HOUR) AS received_at_jst
            FROM exam_visibility_events v
            JOIN users u ON u.id = v.student_user_id
            WHERE v.exam_id = ?
            ORDER BY v.id DESC
            LIMIT 50"
        );
        $stmt->execute([$examId]);
        $visibilityEvents = $stmt->fetchAll();
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verifyForm();

        $action = $_POST['action'] ?? '';
        $params = [$examId, $_SESSION['user_id']];

        if ($action === 'publish') {
            $monitorPageHidden = ($_POST['monitor_page_hidden'] ?? '') === '1' ? 1 : 0;
            $sql = "UPDATE exams
                SET status = 'published', monitor_page_hidden = ?
                WHERE id = ? AND teacher_id = ? AND status = 'draft'
                    AND EXISTS (
                        SELECT 1 FROM questions WHERE questions.exam_id = exams.id
                    )";

        $params = [$monitorPageHidden, $examId, $_SESSION['user_id']];
            $successMessage = 'Exam published.';
            $failureMessage = 'Only a draft with at least one question can be published.';
        } elseif ($action === 'close') {
            $sql = "UPDATE exams
                    SET status = 'closed'
                    WHERE id = ? AND teacher_id = ? AND status = 'published'";
            $successMessage = 'Exam closed.';
            $failureMessage = 'Only a published exam can be closed.';
        } else {
            http_response_code(400);
            exit('Unknown exam action.');
        }

        $update = $pdo->prepare($sql);
        $update->execute($params);

        $_SESSION['exam_notice'] = $update->rowCount() === 1
            ? $successMessage
            : $failureMessage;

        header('Location: teacher_dashboard.php', true, 303);
        exit;
    }

    $stmt = $pdo->prepare(
        'SELECT id, question_text, option_a, option_b,
                option_c, option_d, correct_option, points
         FROM questions
         WHERE exam_id = ?
         ORDER BY question_order, id'
    );

    $stmt->execute([$examId]);
    $questions = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $totalPoints = array_sum(array_column($questions, 'points'));

    $stmt = $pdo->prepare(
    "SELECT u.name, u.student_id, a.answers_json
     FROM exam_assignments a
     JOIN users u ON u.id = a.student_user_id
     WHERE a.exam_id = ? AND a.submitted_at IS NOT NULL
     ORDER BY u.name, u.student_id"
);
$stmt->execute([$examId]);

$results = [];

foreach ($stmt->fetchAll() as $submission) {
    $answers = json_decode($submission['answers_json'] ?? '', true);
    $score = 0;
    $canGrade = is_array($answers)
        && count($questions) > 0
        && count($answers) === count($questions);

    if ($canGrade) {
        foreach ($questions as $question) {
            $choice = $answers[$question['id']] ?? null;

            if (!in_array($choice, ['A', 'B', 'C', 'D'], true)) {
                $canGrade = false;
                break;
            }

            if ($choice === $question['correct_option']) {
                $score += (int) $question['points'];
            }
        }
    }

    $results[] = [
        'name' => $submission['name'],
        'student_id' => $submission['student_id'],
        'score' => $canGrade ? $score : null
    ];
}
} catch (PDOException $exception) {
    error_log($exception->getMessage());
    http_response_code(500);
    exit('Could not load the exam. Please try again.');
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= escapeExamText($exam['title']) ?> | Exam Monitor</title>
    <link rel="stylesheet" href="css/teacher-dashboard.css">
</head>

<body>
    <header>
        <div class="wrap">
            <span class="brand">Exam Monitor</span>
        </div>
    </header>

    <main class="wrap">
        <p><a href="teacher_dashboard.php">← Teacher dashboard</a></p>

        <h1><?= escapeExamText($exam['title']) ?></h1>

        <p class="welcome">
            <?= escapeExamText(ucfirst($exam['status'])) ?> ·
            <?= (int) $exam['duration_minutes'] ?> minutes ·
            <?= count($questions) ?> questions ·
            <?= (int) $totalPoints ?> points
        </p>

        <?php if ($exam['status'] === 'draft' && $questions): ?>
        <form method="post" action="view_exam.php?exam_id=<?= (int) $exam['id'] ?>">
            <?= csrfField() ?>
            <label>
                <input type="checkbox" name="monitor_page_hidden" value="1">
                Record when the exam page becomes hidden
            </label>
            <button type="submit" class="primary" name="action" value="publish">
                Publish exam
            </button>
        </form>
        <?php elseif ($exam['status'] === 'draft'): ?>
        <p class="status">Add at least one question to publish this exam.</p>
        <?php elseif ($exam['status'] === 'published'): ?>
        <a class="button primary" href="assign_exam.php?exam_id=<?= (int) $exam['id'] ?>">
            Assign to student
        </a>
        <form method="post" action="view_exam.php?exam_id=<?= (int) $exam['id'] ?>"
            onsubmit="return confirm('Close this exam?');">
            <?= csrfField() ?>
            <button type="submit" name="action" value="close">
                Close exam
            </button>
        </form>
        <?php endif; ?>

        <?php if (($exam['description'] ?? '') !== ''): ?>
        <section class="exam-details">
            <h2>Instructions</h2>
            <p class="preserve-lines"><?= escapeExamText($exam['description']) ?></p>
        </section>
        <?php endif; ?>

        <section aria-labelledby="questions-heading">
            <div class="section-heading">
                <h2 id="questions-heading">Questions</h2>

                <?php if ($exam['status'] === 'draft'): ?>
                <a class="button primary" href="add_question.php?exam_id=<?= (int) $exam['id'] ?>">
                    Add question
                </a>
                <?php endif; ?>
            </div>

            <?php if (!$questions): ?>
            <p class="status">This exam has no questions yet.</p>
            <?php else: ?>
            <?php foreach ($questions as $index => $question): ?>
            <article class="question-review">
                <h3>
                    Question <?= $index + 1 ?>
                    <span class="question-points">
                        · <?= (int) $question['points'] ?> points
                    </span>
                </h3>

                <p class="preserve-lines"><?= escapeExamText($question['question_text']) ?></p>

                <ol class="answer-options" type="A">
                    <?php foreach (['A', 'B', 'C', 'D'] as $letter): ?>
                    <?php
                            $column = 'option_' . strtolower($letter);
                            $isCorrect = $question['correct_option'] === $letter;
                            ?>
                    <li class="<?= $isCorrect ? 'correct-answer' : '' ?>">
                        <span class="preserve-lines"><?= escapeExamText($question[$column]) ?></span>
                        <?php if ($isCorrect): ?>
                        <strong> — Correct answer</strong>
                        <?php endif; ?>
                    </li>
                    <?php endforeach; ?>
                </ol>
            </article>
            <?php endforeach; ?>
            <?php endif; ?>
        </section>
        <section aria-labelledby="results-heading">
            <div class="section-heading">
                <h2 id="results-heading">Student results</h2>
            </div>

            <?php if (!$results): ?>
            <p class="status">No students have submitted this exam yet.</p>
            <?php else: ?>
            <table aria-labelledby="results-heading">
                <thead>
                    <tr>
                        <th scope="col">Student</th>
                        <th scope="col">Student ID</th>
                        <th scope="col">Score</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($results as $result): ?>
                    <tr>
                        <td><?= escapeExamText($result['name']) ?></td>
                        <td><?= escapeExamText($result['student_id'] ?? '') ?></td>
                        <td>
                            <?php if ($result['score'] === null): ?>
                            Needs review
                            <?php else: ?>
                            <?= $result['score'] ?> / <?= (int) $totalPoints ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </section>
        <?php if ($exam['monitor_page_hidden']): ?>
        <section aria-labelledby="monitoring-heading">
            <div class="section-heading">
                <h2 id="monitoring-heading">Monitoring log</h2>
            </div>

            <?php if (!$visibilityEvents): ?>
            <p class="status">No page-hidden events received.</p>
            <?php else: ?>
            <table aria-labelledby="monitoring-heading">
                <caption>Latest 50 events · Japan time</caption>
                <thead>
                    <tr>
                        <th scope="col">Time received</th>
                        <th scope="col">Student</th>
                        <th scope="col">Event</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($visibilityEvents as $event): ?>
                    <tr>
                        <td><?= escapeExamText($event['received_at_jst']) ?></td>
                        <td>
                            <?= escapeExamText($event['name']) ?>
                            (<?= escapeExamText($event['student_id'] ?? '') ?>)
                        </td>
                        <td>Exam page became hidden</td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </section>
        <?php endif; ?>
    </main>
</body>

</html>