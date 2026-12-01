<?php
session_start();
if (!isset($_SESSION['owner_id'])) {
    header('Location: login.html');
    exit();
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: stocks.php');
    exit();
}

$product_id = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT);
$action = (string) ($_POST['action'] ?? '');
if ($product_id === false || $product_id === null || $product_id < 1 || !in_array($action, ['archive', 'restore'], true)) {
    $_SESSION['stock_message'] = 'Choose a valid product action.';
    $_SESSION['stock_message_type'] = 'error';
    header('Location: stocks.php');
    exit();
}

require 'db.php';
$owner_id = (int) $_SESSION['owner_id'];
if ($action === 'archive') {
    $stmt = $conn->prepare('UPDATE products SET is_active = 0 WHERE product_id = ? AND owner_id = ? AND quantity = 0');
} else {
    $stmt = $conn->prepare('UPDATE products SET is_active = 1 WHERE product_id = ? AND owner_id = ?');
}
$stmt->bind_param('ii', $product_id, $owner_id);
$stmt->execute();

if ($action === 'archive' && $stmt->affected_rows !== 1) {
    $_SESSION['stock_message'] = 'Only products with zero stock can be archived. Record an adjustment first if appropriate.';
    $_SESSION['stock_message_type'] = 'error';
} else {
    $_SESSION['stock_message'] = $action === 'archive' ? 'Product archived. Its history has been retained.' : 'Product restored to active inventory.';
    $_SESSION['stock_message_type'] = 'success';
}
header('Location: stocks.php');
exit();
