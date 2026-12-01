<?php
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: login.html');
    exit();
}

$email = trim((string) ($_POST['email'] ?? ''));
$password = (string) ($_POST['password'] ?? '');
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
    header('Location: login.html?error=invalid_login');
    exit();
}

require 'db.php';
$stmt = $conn->prepare('SELECT owner_id, name, password FROM owners WHERE email = ?');
$stmt->bind_param('s', $email);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();

if (!$user || !password_verify($password, $user['password'])) {
    header('Location: login.html?error=invalid_login');
    exit();
}

session_start();
session_regenerate_id(true);
$_SESSION['user'] = $user['name'];
$_SESSION['owner_id'] = (int) $user['owner_id'];
header('Location: dashboard.php');
exit();
