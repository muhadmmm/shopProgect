<?php
session_start();

if (!isset($_SESSION['owner_id'])) {
    header('Location: login.html');
    exit();
}

require 'inventory_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: stocks.php');
    exit();
}

$owner_id = (int) $_SESSION['owner_id'];
$name = trim((string) ($_POST['name'] ?? ''));
$category = trim((string) ($_POST['category'] ?? ''));
$sku = strtoupper(trim((string) ($_POST['sku'] ?? '')));
$barcode = trim((string) ($_POST['barcode'] ?? ''));
$description = trim((string) ($_POST['description'] ?? ''));
$unit = trim((string) ($_POST['unit'] ?? 'piece'));
$price_input = $_POST['price'] ?? null;
$cost_input = $_POST['cost_price'] ?? null;
$quantity_input = $_POST['quantity'] ?? null;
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

if ($name === '' || strlen($name) > 255 || $category === '' || strlen($category) > 100
    || strlen($sku) > 64 || strlen($barcode) > 100 || strlen($unit) > 30 || $unit === ''
    || strlen($description) > 60000
    || !is_numeric($price_input) || (float) $price_input <= 0 || (float) $price_input > 99999999.99
    || !is_numeric($cost_input) || (float) $cost_input < 0 || (float) $cost_input > 99999999.99
    || filter_var($quantity_input, FILTER_VALIDATE_INT) === false
    || (int) $quantity_input < 0 || (int) $quantity_input > 2147483647
    || filter_var($reorder_input, FILTER_VALIDATE_INT) === false
    || (int) $reorder_input < 0 || (int) $reorder_input > 2147483647
    || !$is_valid_date($manufactured) || !$is_valid_date($expires)
    || ($manufactured !== '' && $expires !== '' && $manufactured > $expires)) {
    redirectStockMessage('Check the product details, prices, stock levels, unit, and dates.');
}

require 'db.php';
$price = (float) $price_input;
$cost_price = (float) $cost_input;
$quantity = (int) $quantity_input;
$reorder_level = (int) $reorder_input;
$supplier_id = $supplier_input === '' ? null : filter_var($supplier_input, FILTER_VALIDATE_INT);
if ($supplier_id === false || ($supplier_id !== null && $supplier_id < 1)) {
    redirectStockMessage('Choose a valid supplier.');
}

if ($supplier_id !== null) {
    $stmt = $conn->prepare('SELECT supplier_id FROM suppliers WHERE supplier_id = ? AND owner_id = ?');
    $stmt->bind_param('ii', $supplier_id, $owner_id);
    $stmt->execute();
    if (!$stmt->get_result()->fetch_assoc()) {
        redirectStockMessage('That supplier was not found in your account.');
    }
}

if ($sku === '') {
    $sku = 'GRC-' . $owner_id . '-' . strtoupper(bin2hex(random_bytes(5)));
}

$conn->begin_transaction();
try {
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

    $stmt = $conn->prepare('SELECT product_id FROM products WHERE owner_id = ? AND (sku = ? OR (? <> \'\' AND barcode = ?))');
    $stmt->bind_param('isss', $owner_id, $sku, $barcode, $barcode);
    $stmt->execute();
    if ($stmt->get_result()->fetch_assoc()) {
        $conn->rollback();
        stockMessage('That SKU or barcode is already assigned to one of your products.');
    }

    $stmt = $conn->prepare('INSERT INTO products (owner_id, name, category, category_id, supplier_id, sku, barcode, description, unit, price, quantity, cost_price, reorder_level, manufactured_on, expires_on) VALUES (?, ?, ?, ?, ?, ?, NULLIF(?, \'\'), NULLIF(?, \'\'), ?, ?, ?, ?, ?, NULLIF(?, \'\'), NULLIF(?, \'\'))');
    $stmt->bind_param('issiissssdidiss', $owner_id, $name, $category, $category_id, $supplier_id, $sku, $barcode, $description, $unit, $price, $quantity, $cost_price, $reorder_level, $manufactured, $expires);
    $stmt->execute();
    $product_id = $conn->insert_id;

    if ($quantity > 0) {
        $movement_reason = 'Opening stock';
        $movement_type = 'opening';
        recordStockMovement($conn, $owner_id, $product_id, $movement_type, $quantity, $quantity, $cost_price, 'product', $product_id, null, $movement_reason, $owner_id);
    }
    $conn->commit();
} catch (mysqli_sql_exception $exception) {
    $conn->rollback();
    throw $exception;
}

$_SESSION['stock_message'] = 'Product added and opening stock recorded.';
$_SESSION['stock_message_type'] = 'success';
header('Location: stocks.php');
exit();
