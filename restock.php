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
$quantity = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT);
if ($product_id === false || $product_id === null || $product_id < 1
    || $quantity === false || $quantity === null || $quantity < 1 || $quantity > 2147483647) {
    $_SESSION['stock_message'] = 'Choose a product and enter a positive restock quantity.';
    $_SESSION['stock_message_type'] = 'error';
    header('Location: stocks.php');
    exit();
}

require 'db.php';
require 'inventory_helpers.php';
$owner_id = (int) $_SESSION['owner_id'];
$conn->begin_transaction();
try {
    $stmt = $conn->prepare('SELECT quantity FROM products WHERE product_id = ? AND owner_id = ? AND is_active = 1 FOR UPDATE');
    $stmt->bind_param('ii', $product_id, $owner_id);
    $stmt->execute();
    $product = $stmt->get_result()->fetch_assoc();
    if (!$product || (int) $product['quantity'] > 2147483647 - $quantity) {
        $conn->rollback();
        $_SESSION['stock_message'] = 'Product was not found or the resulting quantity would exceed the allowed stock limit.';
        $_SESSION['stock_message_type'] = 'error';
        header('Location: stocks.php');
        exit();
    }

    $quantity_after = (int) $product['quantity'] + $quantity;
    $stmt = $conn->prepare('UPDATE products SET quantity = ? WHERE product_id = ? AND owner_id = ?');
    $stmt->bind_param('iii', $quantity_after, $product_id, $owner_id);
    $stmt->execute();

    $movement_type = 'adjustment';
    $reason = 'Manual stock-in';
    recordStockMovement($conn, $owner_id, $product_id, $movement_type, $quantity, $quantity_after, null, 'adjustment', null, null, $reason, $owner_id);
    $conn->commit();
} catch (mysqli_sql_exception $exception) {
    $conn->rollback();
    throw $exception;
}

$_SESSION['stock_message'] = 'Stock-in movement recorded.';
$_SESSION['stock_message_type'] = 'success';
header('Location: stocks.php');
exit();
