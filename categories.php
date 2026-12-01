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
    $action = (string) ($_POST['action'] ?? '');
    $name = trim((string) ($_POST['name'] ?? ''));
    $category_id = filter_var($_POST['category_id'] ?? null, FILTER_VALIDATE_INT);

    if ($action === 'save' && $name !== '' && strlen($name) <= 100) {
        if ($category_id !== false && $category_id !== null && $category_id > 0) {
            $stmt = $conn->prepare('UPDATE categories SET name = ? WHERE category_id = ? AND owner_id = ?');
            $stmt->bind_param('sii', $name, $category_id, $owner_id);
            $stmt->execute();
            if ($stmt->affected_rows > 0) {
                $stmt = $conn->prepare('UPDATE products SET category = ? WHERE category_id = ? AND owner_id = ?');
                $stmt->bind_param('sii', $name, $category_id, $owner_id);
                $stmt->execute();
            }
            $_SESSION['stock_message'] = 'Category updated.';
            $_SESSION['stock_message_type'] = 'success';
            header('Location: categories.php');
            exit();
        }

        $stmt = $conn->prepare('INSERT INTO categories (owner_id, name) VALUES (?, ?)');
        $stmt->bind_param('is', $owner_id, $name);
        $stmt->execute();
        $_SESSION['stock_message'] = 'Category added.';
        $_SESSION['stock_message_type'] = 'success';
        header('Location: categories.php');
        exit();
    }

    if ($action === 'delete' && $category_id !== false && $category_id !== null && $category_id > 0) {
        $stmt = $conn->prepare('SELECT COUNT(*) AS product_count FROM products WHERE owner_id = ? AND category_id = ?');
        $stmt->bind_param('ii', $owner_id, $category_id);
        $stmt->execute();
        $product_count = (int) $stmt->get_result()->fetch_assoc()['product_count'];
        if ($product_count > 0) {
            $error = 'This category is assigned to products. Reassign them before deleting it.';
        } else {
            $stmt = $conn->prepare('DELETE FROM categories WHERE category_id = ? AND owner_id = ?');
            $stmt->bind_param('ii', $category_id, $owner_id);
            $stmt->execute();
            $_SESSION['stock_message'] = 'Category deleted.';
            $_SESSION['stock_message_type'] = 'success';
            header('Location: categories.php');
            exit();
        }
    } else {
        $error = 'Enter a category name of 1–100 characters.';
    }
}

$stmt = $conn->prepare('SELECT c.category_id, c.name, COUNT(p.product_id) AS product_count FROM categories c LEFT JOIN products p ON p.category_id = c.category_id AND p.owner_id = c.owner_id WHERE c.owner_id = ? GROUP BY c.category_id ORDER BY c.name');
$stmt->bind_param('i', $owner_id);
$stmt->execute();
$categories = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$message = $_SESSION['stock_message'] ?? '';
unset($_SESSION['stock_message'], $_SESSION['stock_message_type']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Categories | Groches</title>
    <link rel="stylesheet" href="styles.css">
</head>
<body>
    <header class="header"><div class="logo"><img src="images/logo.jpg" alt=""><h1>Groches</h1></div><h1>Categories</h1></header>
    <div class="container">
        <nav class="sidebar" aria-label="Main navigation">
            <h2>Inventory</h2><ul>
                <li><a href="dashboard.php">Dashboard</a></li><li><a href="stocks.php">Products</a></li>
                <li><a href="categories.php" aria-current="page">Categories</a></li><li><a href="suppliers.php">Suppliers</a></li>
                <li><a href="purchases.php">Purchases</a></li><li><a href="adjustments.php">Stock adjustments</a></li>
                <li><a href="stock_returns.php">Returns</a></li><li><a href="stock_history.php">Movement history</a></li>
                <li><a href="billing.php">Billing</a></li><li><a href="report.php">Reports</a></li><li><a href="logout.php">Logout</a></li>
            </ul>
        </nav>
        <main class="main">
            <h1>Product categories</h1>
            <p class="page-intro">Keep products organized with account-specific categories.</p>
            <?php if ($message !== ''): ?><p class="success" role="status"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
            <?php if ($error !== ''): ?><p class="error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
            <form method="POST" class="form-container narrow-form">
                <h2>Add category</h2><input type="hidden" name="action" value="save">
                <div class="field"><label for="category-name">Category name</label><input id="category-name" name="name" maxlength="100" required></div>
                <button type="submit">Add category</button>
            </form>
            <section class="panel">
                <h2>Categories</h2>
                <div class="table-wrap"><table>
                    <thead><tr><th>Name</th><th>Products</th><th>Actions</th></tr></thead>
                    <tbody>
                    <?php if ($categories === []): ?><tr><td class="empty-state" colspan="3">No categories yet. Add one above.</td></tr><?php endif; ?>
                    <?php foreach ($categories as $category): ?>
                        <tr>
                            <td>
                                <form method="POST" class="inline-edit">
                                    <input type="hidden" name="action" value="save">
                                    <input type="hidden" name="category_id" value="<?= (int) $category['category_id'] ?>">
                                    <input name="name" maxlength="100" value="<?= htmlspecialchars($category['name'], ENT_QUOTES, 'UTF-8') ?>" required>
                                    <button type="submit">Rename</button>
                                </form>
                            </td>
                            <td><?= number_format((int) $category['product_count']) ?></td>
                            <td>
                                <form method="POST" onsubmit="return confirm('Delete this category?')">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="category_id" value="<?= (int) $category['category_id'] ?>">
                                    <button class="danger-button" type="submit" <?= (int) $category['product_count'] > 0 ? 'disabled title="Reassign its products first"' : '' ?>>Delete</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            </section>
        </main>
    </div>
</body>
</html>
