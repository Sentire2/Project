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

// HTML escaping helper
function e(string $value): string
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES,
        'UTF-8'
    );
}

// Search and pagination
$input = $_GET['search'] ?? '';
$search = '';
if (is_string($input) && preg_match('/^.{0,100}/us', trim($input), $match)) {
    $search = $match[0];
}

$perPage = 10;

$pageInput = filter_var(
    $_GET['page'] ?? 1,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

$page = $pageInput ?: 1;
$offset = 0;

$students = [];
$totalStudents = 0;
$totalPages = 1;
$error = '';

try {
    $where = "WHERE role = 'student'";
    $params = [];

    if ($search !== '') {
        $where .= " AND (
            student_id LIKE :student_search
            OR name LIKE :name_search
        )";

        $term = '%' . $search . '%';

        $params = [
            ':student_search' => $term,
            ':name_search' => $term
        ];
    }

    // Count matching students
    $countStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM users $where"
    );

    $countStmt->execute($params);

    $totalStudents = (int) $countStmt->fetchColumn();

    $totalPages = max(
        1,
        (int) ceil($totalStudents / $perPage)
    );

    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    // Fetch only students on the current page
    $sql = "
        SELECT id, student_id, name, created_at
        FROM users
        $where
        ORDER BY created_at DESC, id DESC
        LIMIT :limit OFFSET :offset
    ";

    $stmt = $pdo->prepare($sql);

    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value, PDO::PARAM_STR);
    }

    $stmt->bindValue(
        ':limit',
        $perPage,
        PDO::PARAM_INT
    );

    $stmt->bindValue(
        ':offset',
        $offset,
        PDO::PARAM_INT
    );

    $stmt->execute();

    $students = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log($e->getMessage());
    $error = 'Could not load student accounts.';
}

$exams = [];
$examError = '';

try {
    $examStmt = $pdo->prepare(
        "SELECT e.id, e.title, e.duration_minutes, e.status,
                (SELECT COUNT(*) FROM questions q WHERE q.exam_id = e.id) AS question_count
         FROM exams e
         WHERE e.teacher_id = ?
         ORDER BY e.created_at DESC, e.id DESC"
    );

    $examStmt->execute([$_SESSION['user_id']]);
    $exams = $examStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $exception) {
    error_log($exception->getMessage());
    $examError = 'Could not load your exams.';
}

// Build safe pagination links
function pageUrl(int $page, string $search): string
{
    return 'teacher_dashboard.php?' . http_build_query([
        'search' => $search,
        'page' => $page
    ]);
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Teacher Dashboard</title>

    <link rel="stylesheet" href="css/teacher-dashboard.css">
</head>

<body>

    <header>
        <div class="wrap">
            <span class="brand">Exam Monitor</span>
            <form action="logout.php" method="POST">
                <?= csrfField() ?>
                <button type="submit">Log out</button>
            </form>
        </div>
    </header>
    <main class="wrap">
        <h1>Teacher dashboard</h1>
        <p class="welcome">Welcome, <?= e($_SESSION['name'] ?? 'Teacher') ?>.</p>
        <?php if (isset($_SESSION['exam_notice'])): ?>
        <p class="exam-notice" role="status"><?= e($_SESSION['exam_notice']) ?></p>
        <?php unset($_SESSION['exam_notice']); ?>
        <?php endif; ?>
        <section aria-labelledby="exams-heading">
            <div class="section-heading">
                <h2 id="exams-heading">My exams</h2>
                <a class="button primary" href="create_exam.php">Create exam</a>
            </div>

            <?php if ($examError !== ''): ?>
            <p class="status error" role="alert"><?= e($examError) ?></p>
            <?php elseif (!$exams): ?>
            <p class="status">You haven’t created any exams yet.</p>
            <?php else: ?>
            <table aria-labelledby="exams-heading">
                <thead>
                    <tr>
                        <th scope="col">Exam</th>
                        <th scope="col">Questions</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($exams as $exam): ?>
                    <tr>
                        <td>
                            <strong><?= e($exam['title']) ?></strong>
                            <small style="display: block">
                                <?= (int) $exam['duration_minutes'] ?> min ·
                                <?= e(ucfirst($exam['status'])) ?>
                            </small>
                        </td>
                        <td><?= (int) $exam['question_count'] ?></td>
                        <td>
                            <div class="actions">
                                <a href="view_exam.php?exam_id=<?= (int) $exam['id'] ?>">
                                    View questions
                                </a>

                                <?php if ($exam['status'] === 'draft'): ?>
                                <a href="add_question.php?exam_id=<?= (int) $exam['id'] ?>">
                                    Add question
                                </a>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </section>
        <section aria-labelledby="students-heading">
            <div class="section-heading">
                <h2 id="students-heading">Student accounts</h2>
                <a class="button primary" href="create_student.php">Create student</a>
            </div>
            <form class="search" method="GET" action="teacher_dashboard.php" role="search">
                <label for="search">Search by name or student ID</label>
                <div class="search-controls">
                    <input type="search" name="search" id="search" maxlength="100" value="<?= e($search) ?>">
                    <button type="submit">Search</button>
                    <?php if ($search !== ''): ?>
                    <a href="teacher_dashboard.php">Clear</a>
                    <?php endif; ?>
                </div>
            </form>
            <?php if ($error !== ''): ?>

            <p class="status error" role="alert">
                <?= e($error) ?>
            </p>

            <?php else: ?>

            <?php if ($totalStudents === 0): ?>

            <p class="status empty">
                <?= $search !== ''
                            ? 'No students matched your search.'
                            : 'No student accounts have been created yet.'
                        ?>
            </p>

            <?php else: ?>

            <p class="count">Showing <?= $offset + 1 ?>–<?= $offset + count($students) ?> of <?= $totalStudents ?>
                students</p>
            <div>
                <table class="student-table">

                    <thead>
                        <tr>
                            <th scope="col">Student</th>
                            <th scope="col">Created</th>
                            <th scope="col">Actions</th>
                        </tr>
                    </thead>

                    <tbody>
                        <?php foreach ($students as $student): ?>
                        <tr>
                            <td>
                                <strong><?= e($student['name']) ?></strong>
                                <span class="student-id"><?= e($student['student_id'] ?? '') ?></span>
                            </td>
                            <td><?= e(substr($student['created_at'] ?? '', 0, 10)) ?></td>
                            <td>
                                <div class="actions">

                                    <a href="edit_student.php?id=<?= (int) $student['id'] ?>" class="btn-edit">
                                        Edit
                                    </a>

                                    <form action="delete_student.php" method="POST"
                                        onsubmit="return confirm('Are you sure you want to delete this student?');">
                                        <input type="hidden" name="id" value="<?= (int) $student['id'] ?>">

                                        <input type="hidden" name="csrf_token"
                                            value="<?= e($_SESSION['csrf_token']) ?>">

                                        <button type="submit" class="btn-delete">
                                            Delete
                                        </button>
                                    </form>

                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>

                </table>
            </div>

            <?php if ($totalPages > 1): ?>

            <nav class="pagination" aria-label="Student pagination">

                <?php if ($page > 1): ?>
                <a href="<?= e(pageUrl($page - 1, $search)) ?>">
                    Previous
                </a>
                <?php endif; ?>

                <span>
                    Page <?= $page ?> of <?= $totalPages ?>
                </span>

                <?php if ($page < $totalPages): ?>
                <a href="<?= e(pageUrl($page + 1, $search)) ?>">
                    Next
                </a>
                <?php endif; ?>

            </nav>

            <?php endif; ?>

            <?php endif; ?>

            <?php endif; ?>

        </section>

    </main>

</body>

</html>