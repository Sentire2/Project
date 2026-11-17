<?php
require_once __DIR__ . '/includes/forms.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'teacher') {
    header('Location: index.php');
    exit;
}

require_once __DIR__ . '/includes/db.php';

$title = '';
$description = '';
$duration = '60';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyForm();

    $title = trim((string) filter_input(INPUT_POST, 'title', FILTER_UNSAFE_RAW));
    $description = trim((string) filter_input(INPUT_POST, 'description', FILTER_UNSAFE_RAW));
    $duration = trim((string) filter_input(INPUT_POST, 'duration_minutes', FILTER_UNSAFE_RAW));

    $minutes = filter_var($duration, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1, 'max_range' => 2147483647]
    ]);

    if ($title === '' || !preg_match('/\A.{1,255}\z/us', $title)) {
        $error = 'Enter an exam title of 1 to 255 characters.';
    } elseif ($minutes === false) {
        $error = 'Enter a positive whole number for the duration.';
    } elseif (strlen($description) > 65535) {
        $error = 'The description is too long. Please shorten it.';
    } else {
        try {
            $stmt = $pdo->prepare(
                "INSERT INTO exams (teacher_id, title, description, duration_minutes, status)
                 VALUES (?, ?, ?, ?, 'draft')"
            );
            $stmt->execute([
                $_SESSION['user_id'],
                $title,
                $description === '' ? null : $description,
                $minutes
            ]);

            $_SESSION['exam_notice'] = 'Draft exam created: ' . $title;
            header('Location: teacher_dashboard.php', true, 303);
            exit;
        } catch (PDOException $e) {
            error_log($e->getMessage());
            $error = 'Could not save the exam. Your entries are still below.';
        }
    }
}

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Create exam | Exam Monitor</title>
    <link rel="stylesheet" href="css/teacher-dashboard.css">
</head>
<body>
<header>
    <div class="wrap"><span class="brand">Exam Monitor</span></div>
</header>

<main class="wrap">
    <p><a href="teacher_dashboard.php">← Teacher dashboard</a></p>
    <h1>Create exam</h1>
    <p class="welcome">Save a draft, then add your questions.</p>

    <section aria-label="Exam details">
        <form method="post" class="exam-form">
            <?= csrfField() ?>

            <?php if ($error !== ''): ?>
                <p class="error" role="alert"><?= e($error) ?></p>
            <?php endif; ?>

            <label for="title">Exam title</label>
            <input id="title" name="title" type="text" maxlength="255"
                   value="<?= e($title) ?>" required>

            <label for="duration">Duration (minutes)</label>
            <input id="duration" name="duration_minutes" type="number"
                   min="1" step="1" value="<?= e($duration) ?>" required>

            <label for="description">Instructions for students (optional)</label>
            <textarea id="description" name="description"
                      rows="4"><?= e($description) ?></textarea>

            <button class="primary" type="submit">Save draft</button>
        </form>
    </section>
</main>
</body>
</html>