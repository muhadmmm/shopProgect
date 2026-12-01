<?php
session_start();
if (!isset($_SESSION['owner_id'])) {
    header('Location: login.html');
    exit();
}

require 'db.php';
$owner_id = (int) $_SESSION['owner_id'];
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $supplier_id_raw = $_POST['supplier_id'] ?? null;
    $supplier_id = filter_var($supplier_id_raw, FILTER_VALIDATE_INT);
    $has_supplier_id = $supplier_id_raw !== null && $supplier_id_raw !== '';
    $name = trim((string) ($_POST['name'] ?? ''));
    $contact = trim((string) ($_POST['contact_name'] ?? ''));
    $email = trim((string) ($_POST['email'] ?? ''));
    $phone = trim((string) ($_POST['phone'] ?? ''));
    $address = trim((string) ($_POST['address'] ?? ''));

    if ($name === '' || strlen($name) > 120 || strlen($contact) > 120
        || ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150))
        || strlen($phone) > 30 || strlen($address) > 60000) {
        $error = 'Enter a supplier name and valid contact details.';
    } elseif ($has_supplier_id && ($supplier_id === false || $supplier_id < 1)) {
        $error = 'Choose a valid supplier.';
    } elseif ($has_supplier_id) {
        $stmt = $conn->prepare('SELECT supplier_id FROM suppliers WHERE supplier_id = ? AND owner_id = ?');
        $stmt->bind_param('ii', $supplier_id, $owner_id);
        $stmt->execute();
        if (!$stmt->get_result()->fetch_assoc()) {
            $error = 'The selected supplier was not found.';
        } else {
            $stmt = $conn->prepare('UPDATE suppliers SET name = ?, contact_name = NULLIF(?, \'\'), email = NULLIF(?, \'\'), phone = NULLIF(?, \'\'), address = NULLIF(?, \'\') WHERE supplier_id = ? AND owner_id = ?');
            $stmt->bind_param('sssssii', $name, $contact, $email, $phone, $address, $supplier_id, $owner_id);
            $stmt->execute();
            $_SESSION['stock_message'] = 'Supplier details saved.';
            $_SESSION['stock_message_type'] = 'success';
            header('Location: suppliers.php');
            exit();
        }
    } else {
        $stmt = $conn->prepare('INSERT INTO suppliers (owner_id, name, contact_name, email, phone, address) VALUES (?, ?, NULLIF(?, \'\'), NULLIF(?, \'\'), NULLIF(?, \'\'), NULLIF(?, \'\'))');
        $stmt->bind_param('isssss', $owner_id, $name, $contact, $email, $phone, $address);
        $stmt->execute();
        $_SESSION['stock_message'] = 'Supplier added.';
        $_SESSION['stock_message_type'] = 'success';
        header('Location: suppliers.php');
        exit();
    }
}

$stmt = $conn->prepare('SELECT s.supplier_id, s.name, s.contact_name, s.email, s.phone, s.address, COUNT(DISTINCT p.product_id) AS product_count, COUNT(DISTINCT pu.purchase_id) AS purchase_count FROM suppliers s LEFT JOIN products p ON p.supplier_id = s.supplier_id AND p.owner_id = s.owner_id LEFT JOIN purchases pu ON pu.supplier_id = s.supplier_id AND pu.owner_id = s.owner_id WHERE s.owner_id = ? GROUP BY s.supplier_id ORDER BY s.name');
$stmt->bind_param('i', $owner_id);
$stmt->execute();
$suppliers = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$message = $_SESSION['stock_message'] ?? '';
unset($_SESSION['stock_message'], $_SESSION['stock_message_type']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Suppliers | Groches</title><link rel="stylesheet" href="styles.css">
</head>
<body>
    <header class="header"><div class="logo"><img src="images/logo.jpg" alt=""><h1>Groches</h1></div><h1>Suppliers</h1></header>
    <div class="container">
        <nav class="sidebar" aria-label="Main navigation"><h2>Inventory</h2><ul>
            <li><a href="dashboard.php">Dashboard</a></li><li><a href="stocks.php">Products</a></li><li><a href="categories.php">Categories</a></li>
            <li><a href="suppliers.php" aria-current="page">Suppliers</a></li><li><a href="purchases.php">Purchases</a></li>
            <li><a href="adjustments.php">Stock adjustments</a></li><li><a href="stock_returns.php">Returns</a></li>
            <li><a href="stock_history.php">Movement history</a></li><li><a href="billing.php">Billing</a></li><li><a href="report.php">Reports</a></li>
        </ul></nav>
        <main class="main">
            <h1>Supplier directory</h1><p class="page-intro">Maintain vendor contacts and link suppliers to products and purchases.</p>
            <?php if ($message !== ''): ?><p class="success" role="status"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
            <?php if ($error !== ''): ?><p class="error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
            <form method="POST" class="form-container">
                <h2>Add supplier</h2>
                <div class="form-grid">
                    <div class="field"><label for="supplier-name">Business name</label><input id="supplier-name" name="name" maxlength="120" required></div>
                    <div class="field"><label for="supplier-contact">Contact person</label><input id="supplier-contact" name="contact_name" maxlength="120"></div>
                    <div class="field"><label for="supplier-email">Email</label><input id="supplier-email" type="email" name="email" maxlength="150"></div>
                    <div class="field"><label for="supplier-phone">Phone</label><input id="supplier-phone" name="phone" maxlength="30"></div>
                    <div class="field field-wide"><label for="supplier-address">Address</label><textarea id="supplier-address" name="address" rows="2"></textarea></div>
                </div>
                <button type="submit">Add supplier</button>
            </form>
            <section class="panel"><h2>Suppliers</h2><div class="table-wrap"><table>
                <thead><tr><th>Supplier details</th><th>Products</th><th>Purchases</th></tr></thead>
                <tbody>
                <?php if ($suppliers === []): ?><tr><td class="empty-state" colspan="3">No suppliers yet.</td></tr><?php endif; ?>
                <?php foreach ($suppliers as $supplier): ?>
                    <tr><td>
                        <form method="POST" class="supplier-edit form-grid">
                            <input type="hidden" name="supplier_id" value="<?= (int) $supplier['supplier_id'] ?>">
                            <input name="name" aria-label="Supplier name" value="<?= htmlspecialchars($supplier['name'], ENT_QUOTES, 'UTF-8') ?>" maxlength="120" required>
                            <input name="contact_name" aria-label="Supplier contact" value="<?= htmlspecialchars($supplier['contact_name'] ?? '', ENT_QUOTES, 'UTF-8') ?>" maxlength="120" placeholder="Contact person">
                            <input type="email" name="email" value="<?= htmlspecialchars($supplier['email'] ?? '', ENT_QUOTES, 'UTF-8') ?>" maxlength="150" placeholder="Email">
                            <input name="phone" value="<?= htmlspecialchars($supplier['phone'] ?? '', ENT_QUOTES, 'UTF-8') ?>" maxlength="30" placeholder="Phone">
                            <textarea name="address" aria-label="Supplier address" rows="2" placeholder="Address"><?= htmlspecialchars($supplier['address'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
                            <button type="submit">Save supplier</button>
                        </form>
                    </td><td><?= (int) $supplier['product_count'] ?></td><td><?= (int) $supplier['purchase_count'] ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div></section>
        </main>
    </div>
</body>
</html>
