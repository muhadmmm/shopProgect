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

$success = $_SESSION['success'] ?? '';
unset($_SESSION['success']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Profile | Groches</title>
    <link rel="stylesheet" href="styles.css">
</head>
<body class="container profile-page">
    <nav class="sidebar" aria-label="Main navigation">
        <h2>Menu</h2>
        <ul>
            <li><a href="dashboard.php">Dashboard</a></li>
            <li><a href="stocks.php">Inventory</a></li>
            <li><a href="categories.php">Categories</a></li>
            <li><a href="suppliers.php">Suppliers</a></li>
            <li><a href="purchases.php">Purchases</a></li>
            <li><a href="adjustments.php">Stock adjustments</a></li>
            <li><a href="stock_returns.php">Returns</a></li>
            <li><a href="stock_history.php">Movement history</a></li>
            <li><a href="billing.php">Billing</a></li>
            <li><a href="customer.php">Customers</a></li>
            <li><a href="report.php">Reports</a></li>
            <li><a href="profile.php" aria-current="page">Profile</a></li>
            <li><a href="logout.php">Logout</a></li>
        </ul>
    </nav>
    <main class="main-content">
        <header class="header">
            <div class="logo">
                <img src="images/logo.jpg" alt="Groches logo">
                <h1>Groches</h1>
            </div>
            <h1>Profile</h1>
            <p>Welcome, <strong><?= htmlspecialchars($owner['name'], ENT_QUOTES, 'UTF-8') ?></strong></p>
        </header>

        <?php if ($success !== ''): ?>
            <p class="success" role="status"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>

        <section class="profile-container">
            <img src="images/profile.png" alt="" class="profile-image">
            <div class="profile-details">
                <h2><?= htmlspecialchars($owner['name'], ENT_QUOTES, 'UTF-8') ?></h2>
                <p><strong>Email:</strong> <?= htmlspecialchars($owner['email'], ENT_QUOTES, 'UTF-8') ?></p>
                <p><strong>Phone:</strong> <?= htmlspecialchars($owner['phone'], ENT_QUOTES, 'UTF-8') ?></p>
                <a href="edit_profile.php" class="button">Edit profile</a>
            </div>
        </section>

        <section class="settings">
            <h2>Account settings</h2>
            <p>Update your password or sign out of your account.</p>
            <a href="change_password.php" class="button secondary">Change password</a>
            <a href="logout.php" class="button logout-btn">Log out</a>
        </section>
    </main>
</body>
</html>
