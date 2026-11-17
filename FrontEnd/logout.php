<?php
require_once __DIR__ . '/includes/forms.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}
verifyForm();

$_SESSION = [];

session_destroy();

header('Location: index.php');
exit;
