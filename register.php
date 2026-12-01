<?php
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: login.html');
    exit();
}

$name = trim((string) ($_POST['name'] ?? ''));
$email = trim((string) ($_POST['email'] ?? ''));
$phone = trim((string) ($_POST['phone'] ?? ''));
$password = (string) ($_POST['password'] ?? '');

if ($name === '' || strlen($name) > 30 || !filter_var($email, FILTER_VALIDATE_EMAIL)
    || strlen($email) > 100 || $phone === '' || strlen($phone) > 15 || strlen($password) < 6) {
    header('Location: login.html?error=invalid_registration#register');
    exit();
}

require 'db.php';
$stmt = $conn->prepare('SELECT owner_id FROM owners WHERE email = ?');
$stmt->bind_param('s', $email);
$stmt->execute();
if ($stmt->get_result()->fetch_assoc()) {
    header('Location: login.html?error=email_exists#register');
    exit();
}

$hashed_password = password_hash($password, PASSWORD_BCRYPT);
$stmt = $conn->prepare('INSERT INTO owners (name, email, password, phone) VALUES (?, ?, ?, ?)');
$stmt->bind_param('ssss', $name, $email, $hashed_password, $phone);
$stmt->execute();

header('Location: login.html?status=registered');
exit();
