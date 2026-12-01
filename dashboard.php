<?php
session_start();
if (!isset($_SESSION['owner_id'])) {
    header('Location: login.html');
    exit();
}

require 'db.php';
$owner_id = $_SESSION['owner_id'];

// Fetch owner details  
$stmt = $conn->prepare("SELECT name FROM owners WHERE owner_id = ?");
$stmt->bind_param("i", $owner_id);
$stmt->execute();
$result = $stmt->get_result();
$owner = $result->fetch_assoc();

// Fetch sales stats
$stmt = $conn->prepare("SELECT COUNT(*) AS total_sales, COALESCE(SUM(total_price), 0) AS revenue FROM sales WHERE owner_id = ?");
$stmt->bind_param("i", $owner_id);
$stmt->execute();
$sales_query = $stmt->get_result();
$sales_data = $sales_query->fetch_assoc();
$total_sales = $sales_data['total_sales'] ?? 0;
$total_revenue = $sales_data['revenue'] ?? 0;

// Fetch top-selling products
$stmt = $conn->prepare("SELECT p.name, SUM(s.quantity_sold) as total_sold FROM sales s JOIN products p ON s.product_id = p.product_id WHERE s.owner_id = ? GROUP BY p.product_id ORDER BY total_sold DESC LIMIT 5");
$stmt->bind_param("i", $owner_id);
$stmt->execute();
$top_products = $stmt->get_result();

// Fetch stock status
$stmt = $conn->prepare("SELECT name, quantity, reorder_level FROM products WHERE quantity <= reorder_level AND owner_id = ? AND is_active = 1 ORDER BY quantity ASC LIMIT 5");
$stmt->bind_param("i", $owner_id);
$stmt->execute();
$low_stock = $stmt->get_result();

// Fetch customer insights
$stmt = $conn->prepare("SELECT COUNT(*) AS total_customers FROM customers WHERE owner_id = ?");
$stmt->bind_param("i", $owner_id);
$stmt->execute();
$customer_query = $stmt->get_result();
$customer_data = $customer_query->fetch_assoc();
$total_customers = $customer_data['total_customers'] ?? 0;

// Fetch recent transactions
$stmt = $conn->prepare("SELECT sale_date, total_price FROM sales WHERE owner_id = ? ORDER BY sale_date DESC LIMIT 5");
$stmt->bind_param("i", $owner_id);
$stmt->execute();
$recent_sales = $stmt->get_result();

$stmt = $conn->prepare("SELECT COUNT(*) AS product_count, COALESCE(SUM(quantity * cost_price), 0) AS stock_value, COALESCE(SUM(quantity <= reorder_level), 0) AS low_stock, COALESCE(SUM(quantity = 0), 0) AS out_of_stock FROM products WHERE owner_id = ? AND is_active = 1");
$stmt->bind_param("i", $owner_id);
$stmt->execute();
$inventory_summary = $stmt->get_result()->fetch_assoc();

$stmt = $conn->prepare("SELECT DAYOFWEEK(created_at) AS weekday, SUM(CASE WHEN quantity_change > 0 THEN quantity_change ELSE 0 END) AS stock_in, SUM(CASE WHEN quantity_change < 0 THEN -quantity_change ELSE 0 END) AS stock_out FROM stock_movements WHERE owner_id = ? AND created_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY) GROUP BY weekday");
$stmt->bind_param("i", $owner_id);
$stmt->execute();
$weekly_rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$weekly_movement = array_fill(1, 7, ['stock_in' => 0, 'stock_out' => 0]);
foreach ($weekly_rows as $row) {
    $weekly_movement[(int) $row['weekday']] = [
        'stock_in' => (int) $row['stock_in'],
        'stock_out' => (int) $row['stock_out']
    ];
}
$max_weekly_movement = 0;
foreach ($weekly_movement as $movement) {
    $max_weekly_movement = max($max_weekly_movement, $movement['stock_in'], $movement['stock_out']);
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard</title>
    <link rel="stylesheet" href="styles.css">
</head>
<body>
    <div class="header">
    <div class="logo">
            <img src="images/logo.jpg" alt="Groches Logo">
            <h1>Groches</h1>
        </div>
        <h1>Dashboard</h1>
        <p><strong><?php echo htmlspecialchars($owner['name']); ?></strong></p>
    </div>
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
                <li><a href="customer.php">Customers</a></li>
                <li><a href="report.php">Reports</a></li>
                <li><a href="profile.php">Profile</a></li>
                <li><a href="logout.php">Logout</a></li>
            </ul>
        </nav>
        <main class="main">
            <div class="stats">
                <div class="card">
                    <h3>Active products</h3>
                    <p><?php echo number_format((int) $inventory_summary['product_count']); ?></p>
                </div>
                <div class="card">
                    <h3>Total Sales</h3>
                    <p><?php echo $total_sales; ?></p>
                </div>
                <div class="card">
                    <h3>Total Revenue</h3>
                    <p>₹<?php echo number_format($total_revenue, 2); ?></p>
                </div>
                <div class="card">
                    <h3>Total Customers</h3>
                    <p><?php echo $total_customers; ?></p>
                </div>
                <div class="card">
                    <h3>Stock value at cost</h3>
                    <p>₹<?php echo number_format((float) $inventory_summary['stock_value'], 2); ?></p>
                </div>
                <div class="card">
                    <h3>Low-stock products</h3>
                    <p><?php echo number_format((int) $inventory_summary['low_stock']); ?></p>
                </div>
                <div class="card">
                    <h3>Out-of-stock products</h3>
                    <p><?php echo number_format((int) $inventory_summary['out_of_stock']); ?></p>
                </div>
            </div>

            <section class="table-container">
                <h2>Stock movement — last 7 days</h2>
                <div class="weekly-chart">
                    <?php
                    $weekdays = [1 => 'Sun', 2 => 'Mon', 3 => 'Tue', 4 => 'Wed', 5 => 'Thu', 6 => 'Fri', 7 => 'Sat'];
                    foreach ($weekdays as $weekday_number => $weekday_label):
                        $movement = $weekly_movement[$weekday_number];
                        $in_width = $max_weekly_movement > 0 ? $movement['stock_in'] / $max_weekly_movement * 100 : 0;
                        $out_width = $max_weekly_movement > 0 ? $movement['stock_out'] / $max_weekly_movement * 100 : 0;
                    ?>
                        <div class="weekly-row">
                            <strong><?php echo $weekday_label; ?></strong>
                            <div class="weekly-bars">
                                <span class="weekly-bar stock-in" style="width: <?php echo $in_width; ?>%" title="Stock in: <?php echo $movement['stock_in']; ?>"></span>
                                <span class="weekly-bar stock-out" style="width: <?php echo $out_width; ?>%" title="Stock out: <?php echo $movement['stock_out']; ?>"></span>
                            </div>
                            <span><?php echo number_format($movement['stock_in']); ?> in · <?php echo number_format($movement['stock_out']); ?> out</span>
                        </div>
                    <?php endforeach; ?>
                    <p class="chart-legend"><span class="legend-in"></span> Stock in <span class="legend-out"></span> Stock out</p>
                </div>
            </section>

            <div class="table-container">
                <h2>Top Selling Products</h2>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th scope="col">Product</th><th scope="col">Units sold</th></tr></thead>
                        <tbody>
                            <?php if ($top_products->num_rows > 0): ?>
                                <?php while ($product = $top_products->fetch_assoc()): ?>
                                    <tr><td><?php echo htmlspecialchars($product['name'], ENT_QUOTES, 'UTF-8'); ?></td><td><?php echo number_format((int) $product['total_sold']); ?></td></tr>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <tr><td class="empty-state" colspan="2">Your best-selling products will show here after your first sale.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="table-container">
                <h2>Low Stock Products</h2>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th scope="col">Product</th><th scope="col">Stock left</th></tr></thead>
                        <tbody>
                            <?php if ($low_stock->num_rows > 0): ?>
                                <?php while ($stock = $low_stock->fetch_assoc()): ?>
                                    <tr><td><?php echo htmlspecialchars($stock['name'], ENT_QUOTES, 'UTF-8'); ?></td><td><?php echo number_format((int) $stock['quantity']); ?></td></tr>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <tr><td class="empty-state" colspan="2">No low-stock products to report.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="table-container">
                <h2>Recent Transactions</h2>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th scope="col">Date</th><th scope="col">Amount</th></tr></thead>
                        <tbody>
                            <?php if ($recent_sales->num_rows > 0): ?>
                                <?php while ($sale = $recent_sales->fetch_assoc()): ?>
                                    <tr><td><?php echo htmlspecialchars($sale['sale_date'], ENT_QUOTES, 'UTF-8'); ?></td><td>₹<?php echo number_format((float) $sale['total_price'], 2); ?></td></tr>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <tr><td class="empty-state" colspan="2">Your recent sales will appear here.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </main>
    </div>
</body>
</html>