<?php
session_start();
if (!isset($_SESSION['owner_id'])) {
    header('Location: login.html');
    exit();
}

require 'db.php';
$owner_id = (int) $_SESSION['owner_id'];
$stmt = $conn->prepare('SELECT name, email, phone FROM owners WHERE owner_id = ?');
$stmt->bind_param('i', $owner_id);
$stmt->execute();
$owner = $stmt->get_result()->fetch_assoc();

if (!$owner) {
    session_destroy();
    header('Location: login.html');
    exit();
}

$name = $owner['name'];
$email = $owner['email'];
$phone = $owner['phone'];
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = trim((string) ($_POST['name'] ?? ''));
    $email = trim((string) ($_POST['email'] ?? ''));
    $phone = trim((string) ($_POST['phone'] ?? ''));

    if ($name === '' || strlen($name) > 30 || !filter_var($email, FILTER_VALIDATE_EMAIL)
        || strlen($email) > 100 || $phone === '' || strlen($phone) > 15) {
        $error = 'Enter a valid name, email address, and phone number.';
    } else {
        $stmt = $conn->prepare('SELECT owner_id FROM owners WHERE email = ? AND owner_id <> ?');
        $stmt->bind_param('si', $email, $owner_id);
        $stmt->execute();
        if ($stmt->get_result()->fetch_assoc()) {
            $error = 'That email address is already in use.';
        } else {
            $stmt = $conn->prepare('UPDATE owners SET name = ?, email = ?, phone = ? WHERE owner_id = ?');
            $stmt->bind_param('sssi', $name, $email, $phone, $owner_id);
            $stmt->execute();
            $_SESSION['success'] = 'Profile updated successfully.';
            header('Location: profile.php');
            exit();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit profile | Groches</title>
    <link rel="stylesheet" href="styles.css">
</head>
<body class="auth-page">
    <main class="edit-container">
        <h1>Edit profile</h1>
        <p class="page-intro">Keep your shop account details up to date.</p>
        <?php if ($error !== ''): ?>
            <p class="error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>
        <form method="POST" class="form-container">
            <div class="field">
                <label for="profile-name">Full name</label>
                <input id="profile-name" type="text" name="name" maxlength="30" value="<?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>" required>
            </div>
            <div class="field">
                <label for="profile-email">Email address</label>
                <input id="profile-email" type="email" name="email" maxlength="100" value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>" required>
            </div>
            <div class="field">
                <label for="profile-phone">Phone number</label>
                <input id="profile-phone" type="tel" name="phone" maxlength="15" value="<?= htmlspecialchars($phone, ENT_QUOTES, 'UTF-8') ?>" required>
            </div>
            <div class="form-actions">
                <button type="submit">Save changes</button>
                <a href="profile.php" class="button secondary">Cancel</a>
            </div>
        </form>
    </main>
</body>
</html>
