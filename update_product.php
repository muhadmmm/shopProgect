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

$owner_id = (int) $_SESSION['owner_id'];
$product_id = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT);
$name = trim((string) ($_POST['name'] ?? ''));
$category = trim((string) ($_POST['category'] ?? ''));
$sku = strtoupper(trim((string) ($_POST['sku'] ?? '')));
$barcode = trim((string) ($_POST['barcode'] ?? ''));
$description = trim((string) ($_POST['description'] ?? ''));
$unit = trim((string) ($_POST['unit'] ?? 'piece'));
$price_input = $_POST['price'] ?? null;
$cost_input = $_POST['cost_price'] ?? null;
$reorder_input = $_POST['reorder_level'] ?? '5';
$supplier_input = $_POST['supplier_id'] ?? '';
$manufactured = trim((string) ($_POST['manufactured_on'] ?? ''));
$expires = trim((string) ($_POST['expires_on'] ?? ''));
$is_valid_date = static function (string $value): bool {
    if ($value === '') {
        return true;
    }
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
};

if ($product_id === false || $product_id === null || $product_id < 1
    || $name === '' || strlen($name) > 255 || $category === '' || strlen($category) > 100
    || strlen($sku) > 64 || strlen($barcode) > 100 || strlen($description) > 60000
    || $unit === '' || strlen($unit) > 30
    || !is_numeric($price_input) || (float) $price_input <= 0 || (float) $price_input > 99999999.99
    || !is_numeric($cost_input) || (float) $cost_input < 0 || (float) $cost_input > 99999999.99
    || filter_var($reorder_input, FILTER_VALIDATE_INT) === false
    || (int) $reorder_input < 0 || (int) $reorder_input > 2147483647
    || !$is_valid_date($manufactured) || !$is_valid_date($expires)
    || ($manufactured !== '' && $expires !== '' && $manufactured > $expires)) {
    $_SESSION['stock_message'] = 'Enter valid product details, prices, reorder level, and dates.';
    $_SESSION['stock_message_type'] = 'error';
    header('Location: stocks.php');
    exit();
}

require 'db.php';
$supplier_id = $supplier_input === '' ? null : filter_var($supplier_input, FILTER_VALIDATE_INT);
if ($supplier_id === false || ($supplier_id !== null && $supplier_id < 1)) {
    $_SESSION['stock_message'] = 'Choose a valid supplier.';
    $_SESSION['stock_message_type'] = 'error';
    header('Location: stocks.php');
    exit();
}
if ($supplier_id !== null) {
    $stmt = $conn->prepare('SELECT supplier_id FROM suppliers WHERE supplier_id = ? AND owner_id = ?');
    $stmt->bind_param('ii', $supplier_id, $owner_id);
    $stmt->execute();
    if (!$stmt->get_result()->fetch_assoc()) {
        $_SESSION['stock_message'] = 'That supplier was not found in your account.';
        $_SESSION['stock_message_type'] = 'error';
        header('Location: stocks.php');
        exit();
    }
}

$price = (float) $price_input;
$cost_price = (float) $cost_input;
$reorder_level = (int) $reorder_input;
$conn->begin_transaction();
try {
    $stmt = $conn->prepare('SELECT sku FROM products WHERE product_id = ? AND owner_id = ? FOR UPDATE');
    $stmt->bind_param('ii', $product_id, $owner_id);
    $stmt->execute();
    $existing = $stmt->get_result()->fetch_assoc();
    if (!$existing) {
        $conn->rollback();
        $_SESSION['stock_message'] = 'Product was not found in your inventory.';
        $_SESSION['stock_message_type'] = 'error';
        header('Location: stocks.php');
        exit();
    }
    if ($sku === '') {
        $sku = $existing['sku'];
    }

    $stmt = $conn->prepare('SELECT product_id FROM products WHERE owner_id = ? AND product_id <> ? AND (sku = ? OR (? <> \'\' AND barcode = ?))');
    $stmt->bind_param('iisss', $owner_id, $product_id, $sku, $barcode, $barcode);
    $stmt->execute();
    if ($stmt->get_result()->fetch_assoc()) {
        $conn->rollback();
        $_SESSION['stock_message'] = 'That SKU or barcode is already assigned to another product.';
        $_SESSION['stock_message_type'] = 'error';
        header('Location: stocks.php');
        exit();
    }

    $stmt = $conn->prepare('SELECT category_id FROM categories WHERE owner_id = ? AND name = ?');
    $stmt->bind_param('is', $owner_id, $category);
    $stmt->execute();
    $category_row = $stmt->get_result()->fetch_assoc();
    if (!$category_row) {
        $stmt = $conn->prepare('INSERT INTO categories (owner_id, name) VALUES (?, ?)');
        $stmt->bind_param('is', $owner_id, $category);
        $stmt->execute();
        $category_id = $conn->insert_id;
    } else {
        $category_id = (int) $category_row['category_id'];
    }

    $stmt = $conn->prepare('UPDATE products SET name = ?, category = ?, category_id = ?, supplier_id = ?, sku = ?, barcode = NULLIF(?, \'\'), description = ?, unit = ?, price = ?, cost_price = ?, reorder_level = ?, manufactured_on = NULLIF(?, \'\'), expires_on = NULLIF(?, \'\') WHERE product_id = ? AND owner_id = ?');
    $stmt->bind_param('ssiissssddissii', $name, $category, $category_id, $supplier_id, $sku, $barcode, $description, $unit, $price, $cost_price, $reorder_level, $manufactured, $expires, $product_id, $owner_id);
    $stmt->execute();
    $conn->commit();
} catch (mysqli_sql_exception $exception) {
    $conn->rollback();
    throw $exception;
}

$_SESSION['stock_message'] = 'Product details updated. Stock quantity was not changed.';
$_SESSION['stock_message_type'] = 'success';
header('Location: stocks.php');
exit();
