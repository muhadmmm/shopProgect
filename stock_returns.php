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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['record_return'])) {
    $return_type = (string) ($_POST['return_type'] ?? '');
    $quantity = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT);
    $reason = trim((string) ($_POST['reason'] ?? ''));
    $sale_id = filter_var($_POST['sale_id'] ?? null, FILTER_VALIDATE_INT);
    $purchase_item_id = filter_var($_POST['purchase_item_id'] ?? null, FILTER_VALIDATE_INT);

    if (!in_array($return_type, ['sale', 'purchase'], true)
        || $quantity === false || $quantity === null || $quantity < 1
        || $reason === '' || strlen($reason) > 255) {
        $error = 'Choose a return type, valid source, quantity, and reason.';
    } else {
        $conn->begin_transaction();
        try {
            if ($return_type === 'sale' && $sale_id !== false && $sale_id !== null && $sale_id > 0) {
                $stmt = $conn->prepare('SELECT s.product_id, s.quantity_sold, s.total_price, s.unit_cost, p.quantity AS stock_quantity FROM sales s JOIN products p ON p.product_id = s.product_id WHERE s.sale_id = ? AND s.owner_id = ? AND p.owner_id = ? FOR UPDATE');
                $stmt->bind_param('iii', $sale_id, $owner_id, $owner_id);
                $stmt->execute();
                $source = $stmt->get_result()->fetch_assoc();
                if (!$source) {
                    $error = 'The selected sale was not found.';
                } else {
                    $stmt = $conn->prepare('SELECT COALESCE(SUM(quantity), 0) AS already_returned FROM stock_returns WHERE sale_id = ? AND owner_id = ?');
                    $stmt->bind_param('ii', $sale_id, $owner_id);
                    $stmt->execute();
                    $returned = (int) $stmt->get_result()->fetch_assoc()['already_returned'];
                    if ($quantity > (int) $source['quantity_sold'] - $returned) {
                        $error = 'Return quantity exceeds the unreturned quantity on this sale.';
                    } elseif ((int) $source['stock_quantity'] > 2147483647 - $quantity) {
                        $error = 'The returned quantity would exceed the allowed stock limit.';
                    } else {
                        $per_unit_total = (float) $source['total_price'] / (int) $source['quantity_sold'];
                        $refund_amount = round($per_unit_total * $quantity, 2);
                        $quantity_after = (int) $source['stock_quantity'] + $quantity;
                        $product_id = (int) $source['product_id'];
                        $unit_cost = $source['unit_cost'] === null ? null : (float) $source['unit_cost'];
                        $stmt = $conn->prepare('INSERT INTO stock_returns (owner_id, product_id, return_type, sale_id, quantity, refund_amount, reason, created_by) VALUES (?, ?, \'sale\', ?, ?, ?, ?, ?)');
                        $stmt->bind_param('iiiidsi', $owner_id, $product_id, $sale_id, $quantity, $refund_amount, $reason, $owner_id);
                        $stmt->execute();
                        $return_id = $conn->insert_id;
                        $stmt = $conn->prepare('UPDATE products SET quantity = ? WHERE product_id = ? AND owner_id = ?');
                        $stmt->bind_param('iii', $quantity_after, $product_id, $owner_id);
                        $stmt->execute();
                        recordStockMovement($conn, $owner_id, $product_id, 'sale_return', $quantity, $quantity_after, $unit_cost, 'return', $return_id, null, $reason, $owner_id);
                    }
                }
            } elseif ($return_type === 'purchase' && $purchase_item_id !== false && $purchase_item_id !== null && $purchase_item_id > 0) {
                $stmt = $conn->prepare('SELECT pi.product_id, pi.quantity AS purchased_quantity, pi.unit_cost, p.quantity AS stock_quantity FROM purchase_items pi JOIN purchases pu ON pu.purchase_id = pi.purchase_id JOIN products p ON p.product_id = pi.product_id WHERE pi.purchase_item_id = ? AND pu.owner_id = ? AND p.owner_id = ? FOR UPDATE');
                $stmt->bind_param('iii', $purchase_item_id, $owner_id, $owner_id);
                $stmt->execute();
                $source = $stmt->get_result()->fetch_assoc();
                if (!$source) {
                    $error = 'The selected purchase item was not found.';
                } else {
                    $stmt = $conn->prepare('SELECT COALESCE(SUM(quantity), 0) AS already_returned FROM stock_returns WHERE purchase_item_id = ? AND owner_id = ?');
                    $stmt->bind_param('ii', $purchase_item_id, $owner_id);
                    $stmt->execute();
                    $returned = (int) $stmt->get_result()->fetch_assoc()['already_returned'];
                    if ($quantity > (int) $source['purchased_quantity'] - $returned) {
                        $error = 'Return quantity exceeds the unreturned quantity on this purchase.';
                    } elseif ($quantity > (int) $source['stock_quantity']) {
                        $error = 'There is not enough stock to return this quantity to the supplier.';
                    } else {
                        $unit_cost = (float) $source['unit_cost'];
                        $refund_amount = round($unit_cost * $quantity, 2);
                        $quantity_after = (int) $source['stock_quantity'] - $quantity;
                        $product_id = (int) $source['product_id'];
                        $stmt = $conn->prepare('INSERT INTO stock_returns (owner_id, product_id, return_type, purchase_item_id, quantity, refund_amount, reason, created_by) VALUES (?, ?, \'purchase\', ?, ?, ?, ?, ?)');
                        $stmt->bind_param('iiiidsi', $owner_id, $product_id, $purchase_item_id, $quantity, $refund_amount, $reason, $owner_id);
                        $stmt->execute();
                        $return_id = $conn->insert_id;
                        $stmt = $conn->prepare('UPDATE products SET quantity = ? WHERE product_id = ? AND owner_id = ? AND quantity >= ?');
                        $stmt->bind_param('iiii', $quantity_after, $product_id, $owner_id, $quantity);
                        $stmt->execute();
                        if ($stmt->affected_rows !== 1) {
                            throw new RuntimeException('Inventory changed while processing the return.');
                        }
                        recordStockMovement($conn, $owner_id, $product_id, 'purchase_return', -$quantity, $quantity_after, $unit_cost, 'return', $return_id, null, $reason, $owner_id);
                    }
                }
            } else {
                $error = 'Choose a valid sale or purchase item.';
            }

            if ($error === '') {
                $conn->commit();
                $_SESSION['stock_message'] = 'Return recorded and inventory movement saved.';
                $_SESSION['stock_message_type'] = 'success';
                header('Location: stock_returns.php');
                exit();
            }
            $conn->rollback();
        } catch (mysqli_sql_exception | RuntimeException $exception) {
            $conn->rollback();
            throw $exception;
        }
    }
}

$stmt = $conn->prepare('SELECT s.sale_id, s.sale_date, s.quantity_sold, COALESCE(SUM(r.quantity), 0) AS returned, p.name, p.unit FROM sales s JOIN products p ON p.product_id = s.product_id LEFT JOIN stock_returns r ON r.sale_id = s.sale_id AND r.owner_id = s.owner_id WHERE s.owner_id = ? GROUP BY s.sale_id ORDER BY s.sale_date DESC LIMIT 100');
$stmt->bind_param('i', $owner_id);
$stmt->execute();
$sales = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt = $conn->prepare('SELECT pi.purchase_item_id, pi.quantity, pi.unit_cost, pu.purchase_date, pu.reference_no, COALESCE(SUM(r.quantity), 0) AS returned, p.name, p.unit FROM purchase_items pi JOIN purchases pu ON pu.purchase_id = pi.purchase_id JOIN products p ON p.product_id = pi.product_id LEFT JOIN stock_returns r ON r.purchase_item_id = pi.purchase_item_id AND r.owner_id = pu.owner_id WHERE pu.owner_id = ? GROUP BY pi.purchase_item_id ORDER BY pu.purchase_date DESC LIMIT 100');
$stmt->bind_param('i', $owner_id);
$stmt->execute();
$purchase_items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt = $conn->prepare('SELECT r.return_id, r.return_type, r.quantity, r.refund_amount, r.reason, r.created_at, p.name, p.unit FROM stock_returns r JOIN products p ON p.product_id = r.product_id WHERE r.owner_id = ? ORDER BY r.created_at DESC LIMIT 50');
$stmt->bind_param('i', $owner_id);
$stmt->execute();
$returns = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$message = $_SESSION['stock_message'] ?? '';
unset($_SESSION['stock_message'], $_SESSION['stock_message_type']);
?>
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Returns | Groches</title><link rel="stylesheet" href="styles.css"></head>
<body>
<header class="header"><div class="logo"><img src="images/logo.jpg" alt=""><h1>Groches</h1></div><h1>Returns</h1></header>
<div class="container">
    <nav class="sidebar" aria-label="Main navigation"><h2>Inventory</h2><ul>
        <li><a href="dashboard.php">Dashboard</a></li><li><a href="stocks.php">Products</a></li><li><a href="categories.php">Categories</a></li>
        <li><a href="suppliers.php">Suppliers</a></li><li><a href="purchases.php">Purchases</a></li>
        <li><a href="adjustments.php">Stock adjustments</a></li><li><a href="stock_returns.php" aria-current="page">Returns</a></li>
        <li><a href="stock_history.php">Movement history</a></li><li><a href="billing.php">Billing</a></li><li><a href="report.php">Reports</a></li>
    </ul></nav>
    <main class="main">
        <h1>Process a return</h1><p class="page-intro">Record returned customer goods or send purchased items back to a supplier.</p>
        <?php if ($message !== ''): ?><p class="success" role="status"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
        <?php if ($error !== ''): ?><p class="error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
        <div class="inventory-forms">
            <form method="POST" class="form-container">
                <h2>Customer sale return</h2><input type="hidden" name="return_type" value="sale">
                <div class="field"><label for="sale-source">Sale item</label><select id="sale-source" name="sale_id" required><option value="">Select sale</option>
                    <?php foreach ($sales as $sale): $remaining = (int) $sale['quantity_sold'] - (int) $sale['returned']; if ($remaining < 1) continue; ?>
                    <option value="<?= (int) $sale['sale_id'] ?>">#<?= (int) $sale['sale_id'] ?> · <?= htmlspecialchars($sale['name'], ENT_QUOTES, 'UTF-8') ?> · <?= $remaining ?> <?= htmlspecialchars($sale['unit'], ENT_QUOTES, 'UTF-8') ?> returnable · <?= htmlspecialchars($sale['sale_date'], ENT_QUOTES, 'UTF-8') ?></option>
                    <?php endforeach; ?>
                </select></div>
                <div class="field"><label for="sale-return-qty">Quantity</label><input id="sale-return-qty" type="number" name="quantity" min="1" required></div>
                <div class="field"><label for="sale-return-reason">Reason</label><input id="sale-return-reason" name="reason" maxlength="255" required></div>
                <button type="submit" name="record_return" value="1">Record sale return</button>
            </form>
            <form method="POST" class="form-container">
                <h2>Supplier purchase return</h2><input type="hidden" name="return_type" value="purchase">
                <div class="field"><label for="purchase-source">Purchase item</label><select id="purchase-source" name="purchase_item_id" required><option value="">Select received item</option>
                    <?php foreach ($purchase_items as $item): $remaining = (int) $item['quantity'] - (int) $item['returned']; if ($remaining < 1) continue; ?>
                    <option value="<?= (int) $item['purchase_item_id'] ?>">#<?= (int) $item['purchase_item_id'] ?> · <?= htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8') ?> · <?= $remaining ?> <?= htmlspecialchars($item['unit'], ENT_QUOTES, 'UTF-8') ?> returnable · <?= htmlspecialchars($item['purchase_date'], ENT_QUOTES, 'UTF-8') ?></option>
                    <?php endforeach; ?>
                </select></div>
                <div class="field"><label for="purchase-return-qty">Quantity</label><input id="purchase-return-qty" type="number" name="quantity" min="1" required></div>
                <div class="field"><label for="purchase-return-reason">Reason</label><input id="purchase-return-reason" name="reason" maxlength="255" required></div>
                <button type="submit" name="record_return" value="1">Record supplier return</button>
            </form>
        </div>
        <section class="panel"><h2>Recent returns</h2><div class="table-wrap"><table>
            <thead><tr><th>Date</th><th>Type</th><th>Product</th><th>Quantity</th><th>Refund / credit</th><th>Reason</th></tr></thead>
            <tbody><?php if ($returns === []): ?><tr><td class="empty-state" colspan="6">Return history will appear here.</td></tr><?php endif; ?>
            <?php foreach ($returns as $return): ?><tr>
                <td><?= htmlspecialchars($return['created_at'], ENT_QUOTES, 'UTF-8') ?></td><td><?= $return['return_type'] === 'sale' ? 'Customer return' : 'Supplier return' ?></td>
                <td><?= htmlspecialchars($return['name'], ENT_QUOTES, 'UTF-8') ?></td><td><?= (int) $return['quantity'] ?> <?= htmlspecialchars($return['unit'], ENT_QUOTES, 'UTF-8') ?></td>
                <td>₹<?= number_format((float) $return['refund_amount'], 2) ?></td><td><?= htmlspecialchars($return['reason'], ENT_QUOTES, 'UTF-8') ?></td>
            </tr><?php endforeach; ?></tbody>
        </table></div></section>
    </main>
</div>
</body>
</html>
