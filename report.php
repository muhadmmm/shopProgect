<?php
session_start();
if (!isset($_SESSION['owner_id'])) {
    header('Location: login.html');
    exit();
}

require 'db.php';
$owner_id = $_SESSION['owner_id'];

// Fetch sales data grouped by date
$stmt = $conn->prepare("SELECT DATE(s.sale_date) AS sale_day, SUM(s.total_price - COALESCE(r.refund_total, 0)) AS total_sales FROM sales s LEFT JOIN (SELECT sale_id, owner_id, SUM(refund_amount) AS refund_total FROM stock_returns WHERE owner_id = ? AND return_type = 'sale' GROUP BY sale_id, owner_id) r ON r.sale_id = s.sale_id AND r.owner_id = s.owner_id WHERE s.owner_id = ? GROUP BY sale_day ORDER BY sale_day ASC");
$stmt->bind_param("ii", $owner_id, $owner_id);
$stmt->execute();
$sales = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$max_daily_sales = $sales === [] ? 0 : max(array_map(static fn($sale) => (float) $sale['total_sales'], $sales));

// Fetch most sold products
$stmt = $conn->prepare("SELECT p.name, SUM(s.quantity_sold - COALESCE(r.returned_quantity, 0)) AS total_sold FROM sales s JOIN products p ON s.product_id = p.product_id LEFT JOIN (SELECT sale_id, owner_id, SUM(quantity) AS returned_quantity FROM stock_returns WHERE owner_id = ? AND return_type = 'sale' GROUP BY sale_id, owner_id) r ON r.sale_id = s.sale_id AND r.owner_id = s.owner_id WHERE s.owner_id = ? GROUP BY s.product_id ORDER BY total_sold DESC LIMIT 5");
$stmt->bind_param("ii", $owner_id, $owner_id);
$stmt->execute();
$products = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$max_product_sales = $products === [] ? 0 : max(array_map(static fn($product) => (int) $product['total_sold'], $products));

// Fetch profit & loss report
$stmt = $conn->prepare("SELECT p.name, (s.total_price - COALESCE(r.refund_total, 0) - (COALESCE(s.unit_cost, p.cost_price) * (s.quantity_sold - COALESCE(r.returned_quantity, 0)))) AS profit FROM sales s JOIN products p ON s.product_id = p.product_id LEFT JOIN (SELECT sale_id, owner_id, SUM(quantity) AS returned_quantity, SUM(refund_amount) AS refund_total FROM stock_returns WHERE owner_id = ? AND return_type = 'sale' GROUP BY sale_id, owner_id) r ON r.sale_id = s.sale_id AND r.owner_id = s.owner_id WHERE s.owner_id = ?");
$stmt->bind_param("ii", $owner_id, $owner_id);
$stmt->execute();
$profits = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$stmt = $conn->prepare("SELECT name FROM owners WHERE owner_id = ?");
$stmt->bind_param("i", $owner_id);
$stmt->execute();
$result = $stmt->get_result();
$owner = $result->fetch_assoc();

$stmt = $conn->prepare("SELECT COUNT(*) AS product_count, COALESCE(SUM(quantity * cost_price), 0) AS stock_value, COALESCE(SUM(quantity <= reorder_level), 0) AS low_stock, COALESCE(SUM(quantity = 0), 0) AS out_of_stock FROM products WHERE owner_id = ? AND is_active = 1");
$stmt->bind_param("i", $owner_id);
$stmt->execute();
$inventory_summary = $stmt->get_result()->fetch_assoc();

$stmt = $conn->prepare("SELECT COUNT(*) AS purchase_count, COALESCE(SUM(total_cost), 0) AS purchase_total FROM purchases WHERE owner_id = ? AND purchase_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)");
$stmt->bind_param("i", $owner_id);
$stmt->execute();
$purchase_summary = $stmt->get_result()->fetch_assoc();

$stmt = $conn->prepare("SELECT pu.purchase_date, pu.reference_no, pu.total_cost, s.name AS supplier_name FROM purchases pu LEFT JOIN suppliers s ON s.supplier_id = pu.supplier_id WHERE pu.owner_id = ? ORDER BY pu.purchase_date DESC LIMIT 10");
$stmt->bind_param("i", $owner_id);
$stmt->execute();
$recent_purchases = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sales Report</title>
    <link rel="stylesheet" href="styles.css">
    <link rel="stylesheet" href="report.css">
</head>
<body>
    <header class="header">
    <div class="logo">
            <img src="images/logo.jpg" alt="Groches Logo">
            <h1>Groches</h1>
        </div>
        <h1>Sales Report</h1>
        <p><strong><?php echo htmlspecialchars($owner['name']); ?></strong></p>
    </header>
    <div class="container">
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
                <li><a href="customer.php">Customer Management</a></li>
                <li><a href="report.php">Reports</a></li>
                <li><a href="profile.php">Profile</a></li>
                <li><a href="logout.php">Logout</a></li>
            </ul>
        </nav>
        <main class="main">
            <h1>Sales report</h1>
            <p class="page-intro">Review sales trends, popular products, and estimated profit.</p>
            <section class="summary-grid" aria-label="Inventory and purchasing overview">
                <article class="summary-card card"><h3>Active products</h3><strong><?= number_format((int) $inventory_summary['product_count']) ?></strong></article>
                <article class="summary-card card"><h3>Stock value at cost</h3><strong>₹<?= number_format((float) $inventory_summary['stock_value'], 2) ?></strong></article>
                <article class="summary-card card"><h3>Low stock</h3><strong><?= number_format((int) $inventory_summary['low_stock']) ?></strong></article>
                <article class="summary-card card"><h3>Out of stock</h3><strong><?= number_format((int) $inventory_summary['out_of_stock']) ?></strong></article>
                <article class="summary-card card"><h3>Purchases (30 days)</h3><strong>₹<?= number_format((float) $purchase_summary['purchase_total'], 2) ?></strong><p class="muted"><?= (int) $purchase_summary['purchase_count'] ?> purchase(s)</p></article>
            </section>
            <h2>Sales Trend</h2>
            <div class="graph">
                <?php if ($sales === []): ?>
                    <p class="empty-state">Sales trends will appear here after your first sale.</p>
                <?php endif; ?>
                <?php foreach ($sales as $sale): ?>
                    <?php $width = $max_daily_sales > 0 ? max(3, (float) $sale['total_sales'] / $max_daily_sales * 100) : 0; ?>
                    <div class="graph-bar">
                        <span><?= htmlspecialchars($sale['sale_day'], ENT_QUOTES, 'UTF-8') ?></span>
                        <div class="graph-track"><div class="graph-fill" style="width: <?= $width ?>%"></div></div>
                        <strong>₹<?= number_format((float) $sale['total_sales'], 2) ?></strong>
                    </div>
                <?php endforeach; ?>
            </div>
            
            <h2>Most Sold Products</h2>
            <div class="graph">
                <?php if ($products === []): ?>
                    <p class="empty-state">Product sales rankings will appear after your first sale.</p>
                <?php endif; ?>
                <?php foreach ($products as $product): ?>
                    <?php $width = $max_product_sales > 0 ? max(3, (int) $product['total_sold'] / $max_product_sales * 100) : 0; ?>
                    <div class="graph-bar">
                        <span><?= htmlspecialchars($product['name'], ENT_QUOTES, 'UTF-8') ?></span>
                        <div class="graph-track"><div class="graph-fill" style="width: <?= $width ?>%"></div></div>
                        <strong><?= number_format((int) $product['total_sold']) ?> units</strong>
                    </div>
                <?php endforeach; ?>
            </div>
            
            <h2>Profit & Loss</h2>
            <table>
                <thead>
                    <tr>
                        <th>Product</th>
                        <th>Profit (₹)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($profits as $profit): ?>
                        <tr>
                            <td><?php echo htmlspecialchars($profit['name'], ENT_QUOTES, 'UTF-8'); ?></td>
                            <td><?php echo number_format((float) $profit['profit'], 2); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <h2>Recent purchases</h2>
            <div class="table-wrap"><table>
                <thead><tr><th>Date</th><th>Reference</th><th>Supplier</th><th>Total cost</th></tr></thead>
                <tbody>
                    <?php if ($recent_purchases === []): ?><tr><td class="empty-state" colspan="4">Supplier purchases will appear here.</td></tr><?php endif; ?>
                    <?php foreach ($recent_purchases as $purchase): ?>
                        <tr>
                            <td><?= htmlspecialchars($purchase['purchase_date'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($purchase['reference_no'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($purchase['supplier_name'] ?? 'Unspecified', ENT_QUOTES, 'UTF-8') ?></td>
                            <td>₹<?= number_format((float) $purchase['total_cost'], 2) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table></div>
        </main>
    </div>
</body>
</html>
