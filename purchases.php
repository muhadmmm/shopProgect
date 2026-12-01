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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['receive_purchase'])) {
    $supplier_raw = $_POST['supplier_id'] ?? '';
    $supplier_id = $supplier_raw === '' ? null : filter_var($supplier_raw, FILTER_VALIDATE_INT);
    $reference = trim((string) ($_POST['reference_no'] ?? ''));
    $notes = trim((string) ($_POST['notes'] ?? ''));
    $date_raw = trim((string) ($_POST['purchase_date'] ?? ''));
    $purchase_date = $date_raw === '' ? date('Y-m-d H:i:s') : str_replace('T', ' ', $date_raw) . ':00';
    $parsed_purchase_date = $date_raw === '' ? true : DateTime::createFromFormat('!Y-m-d\TH:i', $date_raw);
    $selected = $_POST['product_ids'] ?? [];
    $quantities = $_POST['quantities'] ?? [];
    $costs = $_POST['unit_costs'] ?? [];
    $requested = [];
    $requested_total = 0.0;

    if ($supplier_id === false || ($supplier_id !== null && $supplier_id < 1)
        || strlen($reference) > 100 || strlen($notes) > 60000
        || ($date_raw !== '' && ($parsed_purchase_date === false || $parsed_purchase_date->format('Y-m-d\TH:i') !== $date_raw))
        || !is_array($selected) || !is_array($quantities) || !is_array($costs)
        || $selected === [] || count($selected) > 100) {
        $error = 'Choose products and enter valid purchase details.';
    } elseif ($supplier_id !== null) {
        $stmt = $conn->prepare('SELECT supplier_id FROM suppliers WHERE supplier_id = ? AND owner_id = ?');
        $stmt->bind_param('ii', $supplier_id, $owner_id);
        $stmt->execute();
        if (!$stmt->get_result()->fetch_assoc()) {
            $error = 'The selected supplier was not found.';
        }
    }

    if ($error === '') {
        foreach ($selected as $raw_id) {
            if (!is_scalar($raw_id)) {
                $error = 'The selected product list is invalid.';
                break;
            }
            $product_id = filter_var($raw_id, FILTER_VALIDATE_INT);
            $quantity = filter_var($quantities[$raw_id] ?? null, FILTER_VALIDATE_INT);
            $unit_cost = $costs[$raw_id] ?? null;
            if ($product_id === false || $product_id === null || $product_id < 1
                || $quantity === false || $quantity === null || $quantity < 1 || $quantity > 2147483647
                || !is_numeric($unit_cost) || (float) $unit_cost < 0 || (float) $unit_cost > 99999999.99) {
                $error = 'Each selected product needs a positive quantity and a valid purchase cost.';
                break;
            }
            if (isset($requested[$product_id])) {
                continue;
            }
            $line_total = $quantity * (float) $unit_cost;
            $requested_total += $line_total;
            if ($line_total > 9999999999.99 || $requested_total > 9999999999.99) {
                $error = 'The purchase total exceeds the supported amount.';
                break;
            }
            $requested[$product_id] = ['quantity' => $quantity, 'unit_cost' => (float) $unit_cost];
        }
    }

    if ($error === '' && $requested !== []) {
        $conn->begin_transaction();
        try {
            $locked_products = [];
            foreach ($requested as $product_id => $line) {
                $stmt = $conn->prepare('SELECT quantity, cost_price FROM products WHERE product_id = ? AND owner_id = ? AND is_active = 1 FOR UPDATE');
                $stmt->bind_param('ii', $product_id, $owner_id);
                $stmt->execute();
                $product = $stmt->get_result()->fetch_assoc();
                if (!$product || (int) $product['quantity'] > 2147483647 - $line['quantity']) {
                    $error = 'A selected product is unavailable or its stock would exceed the allowed limit.';
                    break;
                }
                $locked_products[$product_id] = $product;
            }

            if ($error === '') {
                $stmt = $conn->prepare('INSERT INTO purchases (owner_id, supplier_id, purchase_date, reference_no, notes) VALUES (?, ?, ?, NULLIF(?, \'\'), NULLIF(?, \'\'))');
                $stmt->bind_param('iisss', $owner_id, $supplier_id, $purchase_date, $reference, $notes);
                $stmt->execute();
                $purchase_id = $conn->insert_id;
                $purchase_total = 0.0;

                foreach ($requested as $product_id => $line) {
                    $quantity = (int) $line['quantity'];
                    $unit_cost = (float) $line['unit_cost'];
                    $line_total = round($quantity * $unit_cost, 2);
                    $quantity_after = (int) $locked_products[$product_id]['quantity'] + $quantity;
                    $old_quantity = (int) $locked_products[$product_id]['quantity'];
                    $old_cost = (float) $locked_products[$product_id]['cost_price'];
                    $new_cost = $quantity_after > 0
                        ? round((($old_quantity * $old_cost) + ($quantity * $unit_cost)) / $quantity_after, 2)
                        : $unit_cost;

                    $stmt = $conn->prepare('INSERT INTO purchase_items (purchase_id, product_id, quantity, unit_cost, line_total) VALUES (?, ?, ?, ?, ?)');
                    $stmt->bind_param('iiidd', $purchase_id, $product_id, $quantity, $unit_cost, $line_total);
                    $stmt->execute();
                    $purchase_item_id = $conn->insert_id;

                    $stmt = $conn->prepare('UPDATE products SET quantity = ?, cost_price = ?, supplier_id = COALESCE(?, supplier_id) WHERE product_id = ? AND owner_id = ?');
                    $stmt->bind_param('idiii', $quantity_after, $new_cost, $supplier_id, $product_id, $owner_id);
                    $stmt->execute();
                    recordStockMovement($conn, $owner_id, $product_id, 'purchase', $quantity, $quantity_after, $unit_cost, 'purchase', $purchase_id, null, 'Purchase received (item ' . $purchase_item_id . ')', $owner_id);
                    $purchase_total += $line_total;
                }

                $stmt = $conn->prepare('UPDATE purchases SET total_cost = ? WHERE purchase_id = ? AND owner_id = ?');
                $stmt->bind_param('dii', $purchase_total, $purchase_id, $owner_id);
                $stmt->execute();
                $conn->commit();
                $_SESSION['stock_message'] = 'Purchase received and inventory updated.';
                $_SESSION['stock_message_type'] = 'success';
                header('Location: purchases.php');
                exit();
            }
            $conn->rollback();
        } catch (mysqli_sql_exception $exception) {
            $conn->rollback();
            throw $exception;
        }
    }
}

$stmt = $conn->prepare('SELECT product_id, name, sku, quantity, cost_price, unit FROM products WHERE owner_id = ? AND is_active = 1 ORDER BY name');
$stmt->bind_param('i', $owner_id);
$stmt->execute();
$products = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt = $conn->prepare('SELECT supplier_id, name FROM suppliers WHERE owner_id = ? ORDER BY name');
$stmt->bind_param('i', $owner_id);
$stmt->execute();
$suppliers = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt = $conn->prepare('SELECT pu.purchase_id, pu.purchase_date, pu.reference_no, pu.total_cost, s.name AS supplier_name, COUNT(pi.purchase_item_id) AS line_count FROM purchases pu LEFT JOIN suppliers s ON s.supplier_id = pu.supplier_id LEFT JOIN purchase_items pi ON pi.purchase_id = pu.purchase_id WHERE pu.owner_id = ? GROUP BY pu.purchase_id ORDER BY pu.purchase_date DESC LIMIT 50');
$stmt->bind_param('i', $owner_id);
$stmt->execute();
$purchase_history = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$message = $_SESSION['stock_message'] ?? '';
unset($_SESSION['stock_message'], $_SESSION['stock_message_type']);
?>
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Purchases | Groches</title><link rel="stylesheet" href="styles.css"></head>
<body>
<header class="header"><div class="logo"><img src="images/logo.jpg" alt=""><h1>Groches</h1></div><h1>Purchases</h1></header>
<div class="container">
    <nav class="sidebar" aria-label="Main navigation"><h2>Inventory</h2><ul>
        <li><a href="dashboard.php">Dashboard</a></li><li><a href="stocks.php">Products</a></li><li><a href="categories.php">Categories</a></li>
        <li><a href="suppliers.php">Suppliers</a></li><li><a href="purchases.php" aria-current="page">Purchases</a></li>
        <li><a href="adjustments.php">Stock adjustments</a></li><li><a href="stock_returns.php">Returns</a></li>
        <li><a href="stock_history.php">Movement history</a></li><li><a href="billing.php">Billing</a></li><li><a href="report.php">Reports</a></li>
    </ul></nav>
    <main class="main">
        <h1>Receive a purchase</h1><p class="page-intro">Record supplier deliveries. Receiving a purchase increases stock and updates weighted-average cost.</p>
        <?php if ($message !== ''): ?><p class="success" role="status"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
        <?php if ($error !== ''): ?><p class="error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
        <?php if ($suppliers === []): ?><p class="notice">Add a supplier before recording a purchase. <a href="suppliers.php">Manage suppliers</a></p><?php endif; ?>
        <form method="POST" class="form-container">
            <h2>Purchase details</h2>
            <div class="form-grid">
                <div class="field"><label for="purchase-supplier">Supplier</label><select id="purchase-supplier" name="supplier_id"><option value="">Unspecified supplier</option><?php foreach ($suppliers as $supplier): ?><option value="<?= (int) $supplier['supplier_id'] ?>"><?= htmlspecialchars($supplier['name'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></div>
                <div class="field"><label for="purchase-reference">Invoice / reference</label><input id="purchase-reference" name="reference_no" maxlength="100"></div>
                <div class="field"><label for="purchase-date">Received at</label><input id="purchase-date" type="datetime-local" name="purchase_date"></div>
                <div class="field"><label for="purchase-notes">Notes</label><input id="purchase-notes" name="notes" maxlength="1000"></div>
            </div>
            <h2>Received items</h2>
            <div class="table-wrap"><table>
                <thead><tr><th>Select</th><th>Product / SKU</th><th>Current stock</th><th>Quantity received</th><th>Unit cost</th></tr></thead>
                <tbody>
                <?php if ($products === []): ?><tr><td class="empty-state" colspan="5">Add active products before receiving purchases.</td></tr><?php endif; ?>
                <?php foreach ($products as $product): $pid = (int) $product['product_id']; ?>
                    <tr>
                        <td><input type="checkbox" name="product_ids[]" value="<?= $pid ?>" aria-label="Select <?= htmlspecialchars($product['name'], ENT_QUOTES, 'UTF-8') ?>"></td>
                        <td><strong><?= htmlspecialchars($product['name'], ENT_QUOTES, 'UTF-8') ?></strong><br><small><?= htmlspecialchars($product['sku'], ENT_QUOTES, 'UTF-8') ?></small></td>
                        <td><?= number_format((int) $product['quantity']) ?> <?= htmlspecialchars($product['unit'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><input type="number" name="quantities[<?= $pid ?>]" min="1" step="1" aria-label="Received quantity for <?= htmlspecialchars($product['name'], ENT_QUOTES, 'UTF-8') ?>"></td>
                        <td><input type="number" name="unit_costs[<?= $pid ?>]" min="0" step="0.01" value="<?= htmlspecialchars((string) $product['cost_price'], ENT_QUOTES, 'UTF-8') ?>" aria-label="Unit cost for <?= htmlspecialchars($product['name'], ENT_QUOTES, 'UTF-8') ?>"></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <button type="submit" name="receive_purchase" value="1" <?= $products === [] ? 'disabled' : '' ?>>Receive purchase</button>
        </form>
        <section class="panel"><h2>Recent purchases</h2><div class="table-wrap"><table>
            <thead><tr><th>Date</th><th>Reference</th><th>Supplier</th><th>Items</th><th>Total cost</th></tr></thead>
            <tbody><?php if ($purchase_history === []): ?><tr><td class="empty-state" colspan="5">Purchase history will appear here.</td></tr><?php endif; ?>
            <?php foreach ($purchase_history as $purchase): ?><tr>
                <td><?= htmlspecialchars($purchase['purchase_date'], ENT_QUOTES, 'UTF-8') ?></td><td><?= htmlspecialchars($purchase['reference_no'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                <td><?= htmlspecialchars($purchase['supplier_name'] ?? 'Unspecified', ENT_QUOTES, 'UTF-8') ?></td><td><?= (int) $purchase['line_count'] ?></td><td>₹<?= number_format((float) $purchase['total_cost'], 2) ?></td>
            </tr><?php endforeach; ?></tbody>
        </table></div></section>
    </main>
</div>
</body>
</html>
