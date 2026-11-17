<?php
require_once __DIR__ . '/includes/forms.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'teacher') {
    header('Location: index.php');
    exit;
}

require_once __DIR__ . '/includes/db.php';

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$teacherId = (int) $_SESSION['user_id'];
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';

if ($isPost) {
    verifyForm();
}

$examId = (int) filter_input(
    $isPost ? INPUT_POST : INPUT_GET,
    'exam_id',
    FILTER_VALIDATE_INT
);

$question = '';
$options = ['A' => '', 'B' => '', 'C' => '', 'D' => ''];
$correct = '';
$points = '1';
$error = '';
$drafts = [];

try {
    $stmt = $pdo->prepare(
        "SELECT id, title FROM exams
         WHERE teacher_id = ? AND status = 'draft'
         ORDER BY created_at DESC, id DESC"
    );
    $stmt->execute([$teacherId]);
    $drafts = $stmt->fetchAll();

    if ($isPost) {
        $question = trim((string) filter_input(INPUT_POST, 'question_text'));
        foreach (array_keys($options) as $letter) {
            $options[$letter] = trim((string) filter_input(INPUT_POST, 'option_' . $letter));
        }
        $correct = (string) filter_input(INPUT_POST, 'correct_option');
        $points = trim((string) filter_input(INPUT_POST, 'points'));
        $pointValue = filter_var($points, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 2147483647]
        ]);

        if ($examId < 1) {
            $error = 'Choose a draft exam.';
        } elseif ($question === '' || in_array('', $options, true)) {
            $error = 'Enter the question and all four answer choices.';
        } elseif (max(array_map('strlen', [$question, ...array_values($options)])) > 65535) {
            $error = 'The question or one of its answer choices is too long.';
        } elseif (!array_key_exists($correct, $options) || $pointValue === false) {
            $error = 'Choose the correct answer and enter a positive whole number of points.';
        } else {
            $pdo->beginTransaction();

            // Lock this exam so two saves cannot receive the same question number.
            $stmt = $pdo->prepare(
                "SELECT id FROM exams
                 WHERE id = ? AND teacher_id = ? AND status = 'draft'
                 FOR UPDATE"
            );
            $stmt->execute([$examId, $teacherId]);

            if (!$stmt->fetchColumn()) {
                $pdo->rollBack();
                $error = 'This exam is no longer available as a draft.';
            } else {
                $stmt = $pdo->prepare(
                    'SELECT COALESCE(MAX(question_order), 0) + 1
                     FROM questions WHERE exam_id = ?'
                );
                $stmt->execute([$examId]);
                $order = (int) $stmt->fetchColumn();

                $stmt = $pdo->prepare(
                    'INSERT INTO questions
                     (exam_id, question_text, option_a, option_b, option_c, option_d,
                      correct_option, points, question_order)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $stmt->execute([
                    $examId, $question, $options['A'], $options['B'],
                    $options['C'], $options['D'], $correct, $pointValue, $order
                ]);
                $pdo->commit();

                $_SESSION['question_notice'] = "Question $order saved.";
                header('Location: add_question.php?exam_id=' . $examId, true, 303);
                exit;
            }
        }
    }
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($e->getMessage());
    $error = 'Could not load or save the question. Check the Apache error log for details.';
}

$notice = $_SESSION['question_notice'] ?? '';
unset($_SESSION['question_notice']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Add questions | Exam Monitor</title>
    <link rel="stylesheet" href="css/teacher-dashboard.css">
</head>
<body>
<main class="wrap">
    <p><a href="teacher_dashboard.php">← Teacher dashboard</a></p>
    <h1>Add questions</h1>

    <?php if ($notice !== ''): ?>
        <p class="exam-notice" role="status"><?= h($notice) ?></p>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
        <p class="status error" role="alert"><?= h($error) ?></p>
    <?php endif; ?>

    <?php if ($drafts): ?>
        <section aria-label="New question">
            <form method="post" class="exam-form">
                <?= csrfField() ?>

                <label for="exam_id">Draft exam</label>
                <select id="exam_id" name="exam_id" required>
                    <option value="">Choose an exam</option>
                    <?php foreach ($drafts as $exam): ?>
                        <option value="<?= (int) $exam['id'] ?>"
                            <?= (int) $exam['id'] === $examId ? 'selected' : '' ?>>
                            <?= h($exam['title']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <label for="question_text">Question</label>
                <textarea id="question_text" name="question_text"
                          rows="3" required><?= h($question) ?></textarea>

                <?php foreach ($options as $letter => $answer): ?>
                    <label for="option_<?= $letter ?>">Choice <?= $letter ?></label>
                    <input id="option_<?= $letter ?>" name="option_<?= $letter ?>"
                           value="<?= h($answer) ?>" required>
                <?php endforeach; ?>

                <label for="correct_option">Correct answer</label>
                <select id="correct_option" name="correct_option" required>
                    <option value="">Choose the correct letter</option>
                    <?php foreach (array_keys($options) as $letter): ?>
                        <option value="<?= $letter ?>" <?= $correct === $letter ? 'selected' : '' ?>>
                            <?= $letter ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <label for="points">Points</label>
                <input id="points" name="points" type="number" min="1"
                       step="1" value="<?= h($points) ?>" required>

                <button type="submit" class="primary">Save question</button>
            </form>
        </section>
    <?php elseif ($error === ''): ?>
        <p>You need a draft exam first. <a href="create_exam.php">Create exam</a></p>
    <?php endif; ?>
</main>
</body>
</html>