<?php
require_once __DIR__ . '/includes/forms.php';
require_once __DIR__ . '/includes/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

verifyForm();

$username = trim($_POST['username'] ?? '');
$password = $_POST['password'] ?? '';
$stmt = $pdo->prepare(
    "SELECT id, name, email, student_id, password_hash,
            role, must_change_password
     FROM users
     WHERE email = ? OR student_id = ?
     LIMIT 1"
);

$stmt->execute([$username, $username]);
$user = $stmt->fetch();

if (!$user || !password_verify($password, $user['password_hash'])) {
    header('Location: index.php?error=1', true, 303);
    exit;
}

session_regenerate_id(true);
unset($_SESSION['initial_login']);

$_SESSION['user_id'] = $user['id'];
$_SESSION['name'] = $user['name'];
$_SESSION['role'] = $user['role'];

if (
    $user['role'] === 'student' &&
    (bool) $user['must_change_password']
) {
    $_SESSION['initial_login'] = true;
    header('Location: change_password.php');
    exit;
}

if ($user['role'] === 'teacher') {
    header('Location: teacher_dashboard.php');
} else {
    header('Location: student_dashboard.php');
}

exit;
