<?php
session_start();
if (!isset($_SESSION['owner_id'])) {
    header('Location: login.html');
    exit();
}

require 'db.php';
$owner_id = (int) $_SESSION['owner_id'];
$stmt = $conn->prepare('SELECT password FROM owners WHERE owner_id = ?');
$stmt->bind_param('i', $owner_id);
$stmt->execute();
$owner = $stmt->get_result()->fetch_assoc();

if (!$owner) {
    session_destroy();
    header('Location: login.html');
    exit();
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $old_password = (string) ($_POST['old_password'] ?? '');
    $new_password = (string) ($_POST['new_password'] ?? '');
    $confirm_password = (string) ($_POST['confirm_password'] ?? '');

    if (!password_verify($old_password, $owner['password'])) {
        $error = 'The current password is incorrect.';
    } elseif (strlen($new_password) < 6) {
        $error = 'Your new password must be at least 6 characters.';
    } elseif ($new_password !== $confirm_password) {
        $error = 'The new passwords do not match.';
    } else {
        $hashed_password = password_hash($new_password, PASSWORD_BCRYPT);
        $stmt = $conn->prepare('UPDATE owners SET password = ? WHERE owner_id = ?');
        $stmt->bind_param('si', $hashed_password, $owner_id);
        $stmt->execute();
        $_SESSION['success'] = 'Password changed successfully.';
        header('Location: profile.php');
        exit();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Change password | Groches</title>
    <link rel="stylesheet" href="styles.css">
</head>
<body class="auth-page">
    <main class="change-container">
        <h1>Change password</h1>
        <p class="page-intro">Choose a new password to secure your account.</p>
        <?php if ($error !== ''): ?>
            <p class="error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>
        <form method="POST" class="form-container">
            <div class="field">
                <label for="old-password">Current password</label>
                <input id="old-password" type="password" name="old_password" autocomplete="current-password" required>
            </div>
            <div class="field">
                <label for="new-password">New password</label>
                <input id="new-password" type="password" name="new_password" minlength="6" autocomplete="new-password" required>
            </div>
            <div class="field">
                <label for="confirm-password">Confirm new password</label>
                <input id="confirm-password" type="password" name="confirm_password" minlength="6" autocomplete="new-password" required>
            </div>
            <div class="form-actions">
                <button type="submit">Update password</button>
                <a href="profile.php" class="button secondary">Cancel</a>
            </div>
        </form>
    </main>
</body>
</html>
