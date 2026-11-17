<?php
require_once __DIR__ . '/includes/forms.php';

if(
    !isset($_SESSION['user_id'])||
    ($_SESSION['role'] ?? '') !== 'student'
) {
    header('Location: index.php');
    exit;
}
require_once __DIR__ . '/includes/db.php';
$stmt = $pdo->prepare("SELECT name, must_change_password FROM users WHERE id = ? AND role = 'student'");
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

        <p>
            Welcome,
            <?=  htmlspecialchars($student['name'], ENT_QUOTES, 'UTF-8') ?>!
        </p>

        <p> You are logged in successfully.</p>

        <p>Your exams will appear here when they are assigned.</p>

        <form action="logout.php" method="POST">
            <?= csrfField() ?>
            <button type="submit">Log out</button>
        </form>
    </main>

</body>

</html>
