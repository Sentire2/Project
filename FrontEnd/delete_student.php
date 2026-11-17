<?php
require_once __DIR__ . '/includes/forms.php';

// Only teachers can access this page.
if (
    !isset($_SESSION['user_id']) ||
    ($_SESSION['role'] ?? '') !== 'teacher'
) {
    header('Location: index.php');
    exit;
}

require_once __DIR__ . '/includes/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}
verifyForm();

// Get student database ID.
$studentId = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);

if (!$studentId || $studentId < 1) {
    header('Location: teacher_dashboard.php');
    exit;
}

try {
    // Delete only student accounts.
    $stmt = $pdo->prepare(
        "DELETE FROM users
         WHERE id = ? AND role = 'student'"
    );

    $stmt->execute([$studentId]);

    if ($stmt->rowCount() === 0) {
        die('Student account not found.');
    }

    header('Location: teacher_dashboard.php');
    exit;

} catch (PDOException $e) {
    error_log($e->getMessage());
    die('Could not delete student account.');
}
