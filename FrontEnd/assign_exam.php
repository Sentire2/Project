<?php
require_once __DIR__ . '/includes/forms.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'teacher') {
    header('Location: index.php');
    exit;
}

require_once __DIR__ . '/includes/db.php';

function assignmentText(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$teacherId = (int) $_SESSION['user_id'];
$examId = filter_input(INPUT_GET, 'exam_id', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1]
]);

if (!$examId) {
    http_response_code(400);
    exit('Invalid exam ID.');
}

$error = '';

try {
    $stmt = $pdo->prepare(
        "SELECT title FROM exams
         WHERE id = ? AND teacher_id = ? AND status = 'published'"
    );
    $stmt->execute([$examId, $teacherId]);
    $exam = $stmt->fetch();

    if (!$exam) {
        http_response_code(404);
        exit('Published exam not found.');
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verifyForm();

        $studentUserId = filter_input(INPUT_POST, 'student_user_id', FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1]
        ]);

        if (!$studentUserId) {
            $error = 'Choose a student.';
        } else {
            // Recheck the exam status and student role when saving.
            $stmt = $pdo->prepare(
                "INSERT INTO exam_assignments (exam_id, student_user_id)
                 SELECT e.id, u.id
                 FROM exams e
                 JOIN users u ON u.id = ? AND u.role = 'student'
                 WHERE e.id = ? AND e.teacher_id = ? AND e.status = 'published'"
            );

            try {
                $stmt->execute([$studentUserId, $examId, $teacherId]);

                if ($stmt->rowCount() === 1) {
                    $_SESSION['exam_notice'] = 'Exam assigned: ' . $exam['title'];
                    header('Location: teacher_dashboard.php', true, 303);
                    exit;
                }

                $error = 'The exam or student is no longer available.';
            } catch (PDOException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) !== 1062) {
                    throw $exception;
                }
                $error = 'This student already has this exam.';
            }
        }
    }

    // Only offer students who still need this assignment.
    $stmt = $pdo->prepare(
        "SELECT u.id, u.name, u.student_id
         FROM users u
         WHERE u.role = 'student'
           AND NOT EXISTS (
               SELECT 1 FROM exam_assignments a
               WHERE a.exam_id = ? AND a.student_user_id = u.id
           )
         ORDER BY u.name, u.id"
    );
    $stmt->execute([$examId]);
    $students = $stmt->fetchAll();
} catch (PDOException $exception) {
    error_log($exception->getMessage());
    http_response_code(500);
    exit('Could not load or save the assignment.');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Assign exam | Exam Monitor</title>
    <link rel="stylesheet" href="css/teacher-dashboard.css">
</head>
<body>
<main class="wrap">
    <p><a href="view_exam.php?exam_id=<?= (int) $examId ?>">← Back to exam</a></p>
    <h1>Assign exam</h1>
    <p class="welcome"><?= assignmentText($exam['title']) ?></p>

    <?php if ($error !== ''): ?>
        <p class="status error" role="alert"><?= assignmentText($error) ?></p>
    <?php endif; ?>

    <?php if ($students): ?>
        <form method="post" class="exam-form">
            <?= csrfField() ?>

            <label for="student_user_id">Student</label>
            <select id="student_user_id" name="student_user_id" required>
                <option value="">Choose a student</option>
                <?php foreach ($students as $student): ?>
                    <option value="<?= (int) $student['id'] ?>">
                        <?= assignmentText($student['name']) ?>
                        (<?= assignmentText($student['student_id'] ?? '') ?>)
                    </option>
                <?php endforeach; ?>
            </select>

            <button class="primary" type="submit">Assign exam</button>
        </form>
    <?php else: ?>
        <p class="status">There are no students available to assign to this exam.</p>
    <?php endif; ?>
</main>
</body>
</html>