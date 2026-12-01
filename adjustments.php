<?php
session_start();
if (!isset($_SESSION['owner_id'])) {
    header('Location: login.html');
    exit();
}

require 'db.php';
require 'inventory_helpers.php';
$owner_id = (int) $_SESSION['owner_id'];
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['record_adjustment'])) {
    $product_id = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT);
    $quantity = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT);
    $direction = (string) ($_POST['direction'] ?? '');
    $reason = trim((string) ($_POST['reason'] ?? ''));
    $details = trim((string) ($_POST['details'] ?? ''));

    if ($product_id === false || $product_id === null || $product_id < 1
        || $quantity === false || $quantity === null || $quantity < 1 || $quantity > 2147483647
        || !in_array($direction, ['in', 'out'], true)
        || !in_array($reason, ['damage', 'expiry', 'loss', 'count_correction', 'other'], true)
        || strlen($details) > 200) {
        $error = 'Choose a product, adjustment direction, quantity, and valid reason.';
    } else {
        $delta = $direction === 'in' ? $quantity : -$quantity;
        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare('SELECT quantity FROM products WHERE product_id = ? AND owner_id = ? AND is_active = 1 FOR UPDATE');
            $stmt->bind_param('ii', $product_id, $owner_id);
            $stmt->execute();
            $product = $stmt->get_result()->fetch_assoc();
            if (!$product) {
                $error = 'Product was not found or is archived.';
            } else {
                $quantity_after = (int) $product['quantity'] + $delta;
                if ($quantity_after < 0 || $quantity_after > 2147483647) {
                    $error = 'Adjustment cannot make stock negative or exceed the stock limit.';
                } else {
                    $stmt = $conn->prepare('UPDATE products SET quantity = ? WHERE product_id = ? AND owner_id = ?');
                    $stmt->bind_param('iii', $quantity_after, $product_id, $owner_id);
                    $stmt->execute();
                    $reason_labels = [
                        'damage' => 'Damaged goods',
                        'expiry' => 'Expired goods',
                        'loss' => 'Lost or missing stock',
                        'count_correction' => 'Physical count correction',
                        'other' => 'Other stock correction'
                    ];
                    $movement_reason = $reason_labels[$reason] . ($details !== '' ? ': ' . $details : '');
                    recordStockMovement($conn, $owner_id, $product_id, 'adjustment', $delta, $quantity_after, null, 'adjustment', null, null, $movement_reason, $owner_id);
                    $conn->commit();
                    $_SESSION['stock_message'] = 'Stock adjustment saved to the movement history.';
                    $_SESSION['stock_message_type'] = 'success';
                    header('Location: adjustments.php');
                    exit();
                }
            }
            $conn->rollback();
        } catch (mysqli_sql_exception $exception) {
            $conn->rollback();
            throw $exception;
        }
    }
}

$stmt = $conn->prepare('SELECT product_id, name, sku, quantity, unit FROM products WHERE owner_id = ? AND is_active = 1 ORDER BY name');
$stmt->bind_param('i', $owner_id);
$stmt->execute();
$products = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt = $conn->prepare('SELECT m.created_at, m.movement_type, m.quantity_change, m.quantity_after, m.reason, p.name, p.unit FROM stock_movements m JOIN products p ON p.product_id = m.product_id WHERE m.owner_id = ? AND m.movement_type = \'adjustment\' ORDER BY m.created_at DESC, m.movement_id DESC LIMIT 50');
$stmt->bind_param('i', $owner_id);
$stmt->execute();
$history = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$message = $_SESSION['stock_message'] ?? '';
unset($_SESSION['stock_message'], $_SESSION['stock_message_type']);
?>
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Stock adjustments | Groches</title><link rel="stylesheet" href="styles.css"></head>
<body>
<header class="header"><div class="logo"><img src="images/logo.jpg" alt=""><h1>Groches</h1></div><h1>Stock adjustments</h1></header>
<div class="container">
    <nav class="sidebar" aria-label="Main navigation"><h2>Inventory</h2><ul>
        <li><a href="dashboard.php">Dashboard</a></li><li><a href="stocks.php">Products</a></li><li><a href="categories.php">Categories</a></li>
        <li><a href="suppliers.php">Suppliers</a></li><li><a href="purchases.php">Purchases</a></li>
        <li><a href="adjustments.php" aria-current="page">Stock adjustments</a></li><li><a href="stock_returns.php">Returns</a></li>
        <li><a href="stock_history.php">Movement history</a></li><li><a href="billing.php">Billing</a></li><li><a href="report.php">Reports</a></li>
    </ul></nav>
    <main class="main">
        <h1>Correct stock levels</h1><p class="page-intro">Record damage, expiry, loss, and physical count corrections with a reason.</p>
        <?php if ($message !== ''): ?><p class="success" role="status"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
        <?php if ($error !== ''): ?><p class="error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
        <form method="POST" class="form-container narrow-form">
            <h2>New adjustment</h2>
            <div class="field"><label for="adjust-product">Product</label><select id="adjust-product" name="product_id" required><option value="">Choose product</option><?php foreach ($products as $product): ?><option value="<?= (int) $product['product_id'] ?>"><?= htmlspecialchars($product['name'], ENT_QUOTES, 'UTF-8') ?> — <?= (int) $product['quantity'] ?> <?= htmlspecialchars($product['unit'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></div>
            <div class="form-grid">
                <div class="field"><label for="adjust-direction">Stock change</label><select id="adjust-direction" name="direction" required><option value="out">Remove from stock</option><option value="in">Add to stock</option></select></div>
                <div class="field"><label for="adjust-quantity">Quantity</label><input id="adjust-quantity" type="number" name="quantity" min="1" step="1" required></div>
                <div class="field"><label for="adjust-reason">Reason</label><select id="adjust-reason" name="reason" required><option value="damage">Damaged goods</option><option value="expiry">Expired goods</option><option value="loss">Lost or missing stock</option><option value="count_correction">Physical count correction</option><option value="other">Other</option></select></div>
                <div class="field"><label for="adjust-details">Notes (optional)</label><input id="adjust-details" name="details" maxlength="200" placeholder="Add brief context"></div>
            </div>
            <button type="submit" name="record_adjustment" value="1" <?= $products === [] ? 'disabled' : '' ?>>Save adjustment</button>
        </form>
        <section class="panel"><h2>Recent adjustments</h2><div class="table-wrap"><table>
            <thead><tr><th>Date</th><th>Product</th><th>Change</th><th>New stock</th><th>Reason</th></tr></thead>
            <tbody><?php if ($history === []): ?><tr><td class="empty-state" colspan="5">Adjustment history will appear here.</td></tr><?php endif; ?>
            <?php foreach ($history as $movement): ?><tr>
                <td><?= htmlspecialchars($movement['created_at'], ENT_QUOTES, 'UTF-8') ?></td><td><?= htmlspecialchars($movement['name'], ENT_QUOTES, 'UTF-8') ?></td>
                <td><?= $movement['quantity_change'] > 0 ? '+' : '' ?><?= (int) $movement['quantity_change'] ?> <?= htmlspecialchars($movement['unit'], ENT_QUOTES, 'UTF-8') ?></td>
                <td><?= (int) $movement['quantity_after'] ?></td><td><?= htmlspecialchars($movement['reason'], ENT_QUOTES, 'UTF-8') ?></td>
            </tr><?php endforeach; ?></tbody>
        </table></div></section>
    </main>
</div>
</body>
</html>
