<?php
session_start();
if (!isset($_SESSION['owner_id'])) {
    header('Location: login.html');
    exit();
}

require 'db.php';
require 'inventory_helpers.php';
$owner_id = $_SESSION['owner_id'];

// Fetch owner details
$stmt = $conn->prepare("SELECT name FROM owners WHERE owner_id = ?");
$stmt->bind_param("i", $owner_id);
$stmt->execute();
$result = $stmt->get_result();
$owner = $result->fetch_assoc();

$bill_items = [];
$total_amount = 0;
$discounted_total = 0;
$discount_amount = 0;
$customer_discount = 0;
$customer_name = '';
$customer_phone = '';
$customer_id = null;
$error_message = '';
$notice_message = '';

// Save customer details
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_customer'])) {
    $customer_name = trim((string) ($_POST['customer_name'] ?? ''));
    $customer_phone = trim((string) ($_POST['customer_phone'] ?? ''));

    if ($customer_name === '' || strlen($customer_name) > 50 || $customer_phone === '' || strlen($customer_phone) > 15) {
        $error_message = 'Enter a customer name (up to 50 characters) and phone number (up to 15 characters).';
    } else {
        $stmt = $conn->prepare("SELECT customer_id FROM customers WHERE phone = ? AND owner_id = ?");
        $stmt->bind_param("si", $customer_phone, $owner_id);
        $stmt->execute();
        $customer = $stmt->get_result()->fetch_assoc();

        if (!$customer) {
            $stmt = $conn->prepare("INSERT INTO customers (name, phone, discount, owner_id) VALUES (?, ?, 1, ?)");
            $stmt->bind_param("ssi", $customer_name, $customer_phone, $owner_id);
            $stmt->execute();
            $notice_message = 'Customer saved. They are eligible for the 5% customer discount.';
        } else {
            $notice_message = 'This customer is already saved.';
        }
    }
}

// Handle billing
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bill'])) {
    $customer_name = trim((string) ($_POST['customer_name'] ?? ''));
    $customer_phone = trim((string) ($_POST['customer_phone'] ?? ''));
    $selected_products = $_POST['selected_products'] ?? [];
    $quantities = $_POST['products'] ?? [];

    if (!is_array($selected_products) || !is_array($quantities) || $selected_products === [] || count($selected_products) > 100) {
        $error_message = 'Select at least one product to create a bill.';
    } else {
        $requested = [];
        $seen_products = [];
        foreach ($selected_products as $selected_id) {
            if (!is_scalar($selected_id)) {
                $error_message = 'The selected product list is invalid.';
                break;
            }
            $product_id = filter_var($selected_id, FILTER_VALIDATE_INT);
            $quantity = filter_var($quantities[$selected_id] ?? null, FILTER_VALIDATE_INT);
            if ($product_id === false || $product_id === null || $product_id < 1
                || $quantity === false || $quantity === null || $quantity < 1) {
                $error_message = 'Enter a valid quantity for each selected product.';
                break;
            }
            if (isset($seen_products[$product_id])) {
                continue;
            }
            $seen_products[$product_id] = true;
            $requested[$product_id] = $quantity;
        }
    }

    if ($error_message === '' && $customer_phone !== '') {
        $stmt = $conn->prepare("SELECT customer_id, discount FROM customers WHERE phone = ? AND owner_id = ?");
        $stmt->bind_param("si", $customer_phone, $owner_id);
        $stmt->execute();
        $customer = $stmt->get_result()->fetch_assoc();
        if ($customer) {
            $customer_id = (int) $customer['customer_id'];
            $customer_discount = (int) $customer['discount'] === 1 ? 0.05 : 0;
        }
    }

    if ($error_message === '' && $requested !== []) {
        $sale_date = date('Y-m-d H:i:s');
        $products_to_sell = [];
        $conn->begin_transaction();
        try {
            foreach ($requested as $product_id => $quantity) {
                $stmt = $conn->prepare('SELECT name, price, cost_price, quantity, expires_on FROM products WHERE product_id = ? AND owner_id = ? AND is_active = 1 FOR UPDATE');
                $stmt->bind_param('ii', $product_id, $owner_id);
                $stmt->execute();
                $product = $stmt->get_result()->fetch_assoc();

                if (!$product) {
                    $error_message = 'One of the selected products is no longer in your active inventory.';
                    break;
                }
                if ($product['expires_on'] !== null && $product['expires_on'] <= date('Y-m-d')) {
                    $error_message = $product['name'] . ' is expired and cannot be sold.';
                    break;
                }
                if ((int) $product['quantity'] < $quantity) {
                    $error_message = 'Not enough stock for ' . $product['name'] . '. Review the available quantity and try again.';
                    break;
                }
                $product['requested_quantity'] = $quantity;
                $products_to_sell[$product_id] = $product;
            }

            if ($error_message === '') {
                foreach ($products_to_sell as $product_id => $product) {
                    $quantity = (int) $product['requested_quantity'];
                    $line_total = round((float) $product['price'] * $quantity, 2);
                    $discounted_line_total = round($line_total * (1 - $customer_discount), 2);
                    if ($line_total > 99999999.99) {
                        $error_message = 'The bill amount for ' . $product['name'] . ' exceeds the supported limit.';
                        break;
                    }
                    $line_discount = $line_total - $discounted_line_total;

                    $unit_cost = (float) $product['cost_price'];
                    $stmt = $conn->prepare('INSERT INTO sales (product_id, quantity_sold, total_price, unit_cost, discount_amount, sale_date, owner_id, customer_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
                    $stmt->bind_param('iidddsii', $product_id, $quantity, $discounted_line_total, $unit_cost, $line_discount, $sale_date, $owner_id, $customer_id);
                    $stmt->execute();
                    $sale_id = $conn->insert_id;

                    $quantity_after = (int) $product['quantity'] - $quantity;
                    $stmt = $conn->prepare('UPDATE products SET quantity = ? WHERE product_id = ? AND owner_id = ? AND quantity >= ?');
                    $stmt->bind_param('iiii', $quantity_after, $product_id, $owner_id, $quantity);
                    $stmt->execute();
                    if ($stmt->affected_rows !== 1) {
                        throw new RuntimeException('Inventory changed while this bill was being processed.');
                    }
                    recordStockMovement($conn, $owner_id, $product_id, 'sale', -$quantity, $quantity_after, $unit_cost, 'sale', $sale_id, null, 'Customer sale', $owner_id);

                    $total_amount += $line_total;
                    $discounted_total += $discounted_line_total;
                    $bill_items[] = [
                        'product_name' => $product['name'],
                        'quantity' => $quantity,
                        'price' => (float) $product['price'],
                        'total' => $line_total
                    ];
                }
            }

            if ($error_message === '') {
                $conn->commit();
                $discount_amount = $total_amount - $discounted_total;
                $notice_message = 'Bill created and stock quantities updated.';
            } else {
                $conn->rollback();
                $bill_items = [];
                $total_amount = 0;
                $discounted_total = 0;
            }
        } catch (mysqli_sql_exception | RuntimeException $exception) {
            $conn->rollback();
            throw $exception;
        }
    }
}

$stmt = $conn->prepare('SELECT product_id, name, category, price, quantity, expires_on FROM products WHERE owner_id = ? AND is_active = 1 ORDER BY name');
$stmt->bind_param('i', $owner_id);
$stmt->execute();
$products = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Billing</title>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/html2canvas/1.4.1/html2canvas.min.js"></script>
    <link rel="stylesheet" href="styles.css">
</head>
<body>
    <header class="header">
        <div class="logo">
            <img src="images/logo.jpg" alt="Groches Logo">
            <h1>Groches</h1>
        </div>
        <h1>Billing</h1>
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
                <li><a href="logout.php">Logout</a></li>
            </ul>
        </nav>
        <main class="main">
            <h1>Create a bill</h1>
            <p class="page-intro">Choose the items and quantities to record a sale and update your stock.</p>
            <?php if ($error_message !== ''): ?>
                <p class="error" role="alert"><?= htmlspecialchars($error_message, ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>
            <?php if ($notice_message !== ''): ?>
                <p class="success" role="status"><?= htmlspecialchars($notice_message, ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>
            <form method="POST" class="form-container">
                <h2>Customer details</h2>
                <div class="form-grid">
                    <div class="field">
                        <label for="customer-name">Name</label>
                        <input id="customer-name" type="text" name="customer_name" maxlength="50" placeholder="Walk-in customer" value="<?= htmlspecialchars($customer_name, ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="field">
                        <label for="customer-phone">Phone</label>
                        <input id="customer-phone" type="tel" name="customer_phone" maxlength="15" placeholder="Customer phone number" value="<?= htmlspecialchars($customer_phone, ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                </div>
                <button type="submit" name="save_customer">Save Customer</button>
            </form>
            <form method="POST" class="product-container">
                <input type="hidden" name="customer_name" value="<?= htmlspecialchars($customer_name, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="customer_phone" value="<?= htmlspecialchars($customer_phone, ENT_QUOTES, 'UTF-8') ?>">
                <div class="field">
                    <label for="product-search">Find a product</label>
                    <input class="search-input" type="search" id="product-search" placeholder="Search by product name">
                </div>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th scope="col">Select</th>
                                <th scope="col">Product name</th>
                                <th scope="col">Available</th>
                                <th scope="col">Quantity</th>
                                <th scope="col">Price</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($products === []): ?>
                                <tr><td class="empty-state" colspan="5">No inventory available. Add products before billing.</td></tr>
                            <?php else: ?>
                                <?php foreach ($products as $product): ?>
                                    <tr class="product-row">
                                        <td><input type="checkbox" name="selected_products[]" value="<?= (int) $product['product_id'] ?>" aria-label="Select <?= htmlspecialchars($product['name'], ENT_QUOTES, 'UTF-8') ?>" <?= (int) $product['quantity'] < 1 || ($product['expires_on'] !== null && $product['expires_on'] <= date('Y-m-d')) ? 'disabled' : '' ?>></td>
                                        <td>
                                            <?= htmlspecialchars($product['name'], ENT_QUOTES, 'UTF-8') ?>
                                            <?php if ($product['expires_on'] !== null && $product['expires_on'] <= date('Y-m-d')): ?>
                                                <small class="muted">Expired — cannot be sold</small>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= (int) $product['quantity'] ?></td>
                                        <td><input type="number" name="products[<?= (int) $product['product_id'] ?>]" min="1" max="<?= (int) $product['quantity'] ?>" <?= (int) $product['quantity'] < 1 ? 'disabled' : '' ?> aria-label="Quantity for <?= htmlspecialchars($product['name'], ENT_QUOTES, 'UTF-8') ?>"></td>
                                        <td>₹<?= number_format((float) $product['price'], 2) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <button type="submit" name="bill" <?= $products === [] ? 'disabled' : '' ?>>Generate bill</button>
            </form>
            <?php if ($bill_items !== []): ?>
                <div class="bill-section" id="bill-section">
                    <h3>Bill receipt</h3>
                    <p><strong>Shop:</strong> <?= htmlspecialchars($owner['name'], ENT_QUOTES, 'UTF-8') ?></p>
                    <?php if ($customer_name !== ''): ?>
                        <p><strong>Customer:</strong> <?= htmlspecialchars($customer_name, ENT_QUOTES, 'UTF-8') ?></p>
                    <?php endif; ?>
                    <p><strong>Date:</strong> <?= htmlspecialchars($sale_date, ENT_QUOTES, 'UTF-8') ?></p>
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr><th scope="col">Product</th><th scope="col">Qty</th><th scope="col">Price</th><th scope="col">Total</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($bill_items as $item): ?>
                                    <tr>
                                        <td><?= htmlspecialchars($item['product_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= $item['quantity'] ?></td>
                                        <td>₹<?= number_format($item['price'], 2) ?></td>
                                        <td>₹<?= number_format($item['total'], 2) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                <tr><td colspan="3"><strong>Subtotal</strong></td><td>₹<?= number_format($total_amount, 2) ?></td></tr>
                                <?php if ($customer_discount > 0): ?>
                                    <tr><td colspan="3"><strong>Discount (5%)</strong></td><td>-₹<?= number_format($discount_amount, 2) ?></td></tr>
                                <?php endif; ?>
                                <tr><td colspan="3"><strong>Total due</strong></td><td><strong>₹<?= number_format($discounted_total, 2) ?></strong></td></tr>
                            </tbody>
                        </table>
                    </div>
                    <p><strong>Thank you. Visit again!</strong></p>
                </div>
                <button type="button" id="download-button">Download bill image</button>
            <?php endif; ?>
        </main>
    </div>
    <script>
        document.getElementById('download-button')?.addEventListener('click', () => {
            const billSection = document.getElementById("bill-section");
            html2canvas(billSection).then(canvas => {
                const imgURL = canvas.toDataURL("image/png");
                const link = document.createElement("a");
                link.href = imgURL;
                link.download = "Bill_Receipt.png";
                link.click();
            }).catch(() => {
                window.print();
            });
        });

        document.getElementById('product-search').addEventListener('input', (event) => {
            const search = event.target.value.toLocaleLowerCase();
            document.querySelectorAll('.product-row').forEach((row) => {
                row.hidden = !row.cells[1].textContent.toLocaleLowerCase().includes(search);
            });
        });
    </script>
</body>
</html>
