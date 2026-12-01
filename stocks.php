<?php
session_start();
if (!isset($_SESSION['owner_id'])) {
    header('Location: login.html');
    exit();
}

require 'db.php';
$owner_id = (int) $_SESSION['owner_id'];
$show_archived = ($_GET['archived'] ?? '') === '1';

$stmt = $conn->prepare('SELECT name FROM owners WHERE owner_id = ?');
$stmt->bind_param('i', $owner_id);
$stmt->execute();
$owner = $stmt->get_result()->fetch_assoc();
if (!$owner) {
    session_destroy();
    header('Location: login.html');
    exit();
}

$stmt = $conn->prepare('SELECT p.product_id, p.name, p.category, p.category_id, p.supplier_id, p.sku, p.barcode, p.description, p.unit, p.price, p.cost_price, p.quantity, p.reorder_level, p.manufactured_on, p.expires_on, p.is_active, s.name AS supplier_name FROM products p LEFT JOIN suppliers s ON s.supplier_id = p.supplier_id WHERE p.owner_id = ? AND p.is_active = ? ORDER BY p.name');
$active_filter = $show_archived ? 0 : 1;
$stmt->bind_param('ii', $owner_id, $active_filter);
$stmt->execute();
$products = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$stmt = $conn->prepare('SELECT category_id, name FROM categories WHERE owner_id = ? ORDER BY name');
$stmt->bind_param('i', $owner_id);
$stmt->execute();
$categories = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$stmt = $conn->prepare('SELECT supplier_id, name FROM suppliers WHERE owner_id = ? ORDER BY name');
$stmt->bind_param('i', $owner_id);
$stmt->execute();
$suppliers = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$stmt = $conn->prepare('SELECT COUNT(*) AS product_count, COALESCE(SUM(quantity), 0) AS total_units, COALESCE(SUM(quantity * cost_price), 0) AS stock_value, COALESCE(SUM(quantity <= reorder_level), 0) AS low_stock, COALESCE(SUM(quantity = 0), 0) AS out_of_stock FROM products WHERE owner_id = ? AND is_active = 1');
$stmt->bind_param('i', $owner_id);
$stmt->execute();
$summary = $stmt->get_result()->fetch_assoc();

$message = $_SESSION['stock_message'] ?? '';
$message_type = $_SESSION['stock_message_type'] ?? 'success';
unset($_SESSION['stock_message'], $_SESSION['stock_message_type']);
$h = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Inventory | Groches</title><link rel="stylesheet" href="styles.css">
</head>
<body>
<header class="header">
    <div class="logo"><img src="images/logo.jpg" alt="Groches logo"><h1>Groches</h1></div>
    <h1>Inventory</h1><p>Welcome, <strong><?= $h($owner['name']) ?></strong></p>
</header>
<div class="container">
    <nav class="sidebar" aria-label="Main navigation"><h2>Inventory</h2><ul>
        <li><a href="dashboard.php">Dashboard</a></li><li><a href="stocks.php" aria-current="page">Products</a></li>
        <li><a href="categories.php">Categories</a></li><li><a href="suppliers.php">Suppliers</a></li>
        <li><a href="purchases.php">Purchases</a></li><li><a href="adjustments.php">Stock adjustments</a></li>
        <li><a href="stock_returns.php">Returns</a></li><li><a href="stock_history.php">Movement history</a></li>
        <li><a href="billing.php">Billing</a></li><li><a href="customer.php">Customers</a></li>
        <li><a href="report.php">Reports</a></li><li><a href="profile.php">Profile</a></li><li><a href="logout.php">Logout</a></li>
    </ul></nav>
    <main class="main">
        <h1><?= $show_archived ? 'Archived products' : 'Product inventory' ?></h1>
        <p class="page-intro">Every stock change is recorded. Archive products instead of deleting their transaction history.</p>
        <?php if ($message !== ''): ?><p class="<?= $message_type === 'error' ? 'error' : 'success' ?>" role="status"><?= $h($message) ?></p><?php endif; ?>

        <?php if (!$show_archived): ?>
        <section class="summary-grid" aria-label="Inventory overview">
            <article class="summary-card card"><h3>Active products</h3><strong><?= number_format((int) $summary['product_count']) ?></strong></article>
            <article class="summary-card card"><h3>Units in stock</h3><strong><?= number_format((int) $summary['total_units']) ?></strong></article>
            <article class="summary-card card"><h3>Low stock</h3><strong><?= number_format((int) $summary['low_stock']) ?></strong></article>
            <article class="summary-card card"><h3>Out of stock</h3><strong><?= number_format((int) $summary['out_of_stock']) ?></strong></article>
            <article class="summary-card card"><h3>Stock value at cost</h3><strong>₹<?= number_format((float) $summary['stock_value'], 2) ?></strong></article>
        </section>

        <section class="inventory-forms" aria-label="Inventory actions">
            <form action="add_product.php" method="POST" class="form-container">
                <h2>Add product</h2>
                <div class="form-grid">
                    <div class="field"><label for="product-name">Product name</label><input id="product-name" name="name" maxlength="255" required></div>
                    <div class="field"><label for="product-sku">SKU <span class="muted">(generated if blank)</span></label><input id="product-sku" name="sku" maxlength="64"></div>
                    <div class="field"><label for="product-barcode">Barcode</label><input id="product-barcode" name="barcode" maxlength="100"></div>
                    <div class="field"><label for="product-category">Category</label><input id="product-category" name="category" list="category-options" maxlength="100" required><datalist id="category-options"><?php foreach ($categories as $category): ?><option value="<?= $h($category['name']) ?>"><?php endforeach; ?></datalist></div>
                    <div class="field"><label for="product-unit">Unit (piece, kg, L…)</label><input id="product-unit" name="unit" maxlength="30" value="piece" required></div>
                    <div class="field"><label for="product-supplier">Preferred supplier</label><select id="product-supplier" name="supplier_id"><option value="">Not specified</option><?php foreach ($suppliers as $supplier): ?><option value="<?= (int) $supplier['supplier_id'] ?>"><?= $h($supplier['name']) ?></option><?php endforeach; ?></select></div>
                    <div class="field"><label for="product-cost">Purchase price / unit (₹)</label><input id="product-cost" type="number" name="cost_price" min="0" step="0.01" value="0.00" required></div>
                    <div class="field"><label for="product-price">Selling price / unit (₹)</label><input id="product-price" type="number" name="price" min="0.01" step="0.01" required></div>
                    <div class="field"><label for="product-quantity">Opening quantity</label><input id="product-quantity" type="number" name="quantity" min="0" step="1" value="0" required></div>
                    <div class="field"><label for="product-reorder">Reorder level</label><input id="product-reorder" type="number" name="reorder_level" min="0" step="1" value="5" required></div>
                    <div class="field"><label for="product-manufacture">Manufactured on</label><input id="product-manufacture" type="date" name="manufactured_on"></div>
                    <div class="field"><label for="product-expiry">Expires on</label><input id="product-expiry" type="date" name="expires_on"></div>
                    <div class="field field-wide"><label for="product-description">Description</label><textarea id="product-description" name="description" rows="2"></textarea></div>
                </div>
                <button type="submit">Add product</button>
            </form>

            <form action="restock.php" method="POST" class="form-container">
                <h2>Quick stock-in</h2>
                <p class="muted">For deliveries without an invoice. Use Purchases to record supplier invoices and unit costs.</p>
                <div class="field"><label for="restock-product">Product</label><select id="restock-product" name="product_id" required><option value="">Choose product</option><?php foreach ($products as $product): if (!(int) $product['is_active']) continue; ?><option value="<?= (int) $product['product_id'] ?>"><?= $h($product['name']) ?> (<?= (int) $product['quantity'] ?> <?= $h($product['unit']) ?>)</option><?php endforeach; ?></select></div>
                <div class="field"><label for="restock-quantity">Quantity received</label><input id="restock-quantity" type="number" name="quantity" min="1" step="1" required></div>
                <button type="submit">Record stock-in</button>
                <a class="button secondary" href="purchases.php">Receive supplier purchase</a>
                <a class="button secondary" href="adjustments.php">Record a correction</a>
            </form>
        </section>
        <?php endif; ?>

        <section class="panel">
            <div class="panel-heading">
                <h2><?= $show_archived ? 'Archived products' : 'Products' ?></h2>
                <a class="button secondary" href="stocks.php<?= $show_archived ? '' : '?archived=1' ?>"><?= $show_archived ? 'View active products' : 'View archived' ?></a>
            </div>
            <div class="search-row">
                <input class="search-input" type="search" id="inventory-search" placeholder="Search name, SKU, barcode, category, or supplier" aria-label="Search inventory">
                <select id="category-filter" aria-label="Filter by category"><option value="">All categories</option><?php foreach ($categories as $category): ?><option value="<?= $h(strtolower($category['name'])) ?>"><?= $h($category['name']) ?></option><?php endforeach; ?></select>
                <select id="stock-filter" aria-label="Filter by stock status"><option value="">All stock levels</option><option value="low">At or below reorder level</option><option value="out">Out of stock</option></select>
            </div>
            <div class="table-wrap"><table>
                <thead><tr><th>Product / SKU</th><th>Category</th><th>Supplier</th><th>Cost</th><th>Price</th><th>On hand</th><th>Reorder</th><th>Expiry</th><th>Status</th><th>Actions</th></tr></thead>
                <tbody>
                <?php if ($products === []): ?><tr><td class="empty-state" colspan="10"><?= $show_archived ? 'No archived products.' : 'No products yet. Add your first product above.' ?></td></tr><?php endif; ?>
                <?php foreach ($products as $product):
                    $quantity = (int) $product['quantity'];
                    $reorder = (int) $product['reorder_level'];
                    $stock_class = $quantity === 0 ? 'out' : ($quantity <= $reorder ? 'low' : '');
                    $stock_status = $quantity === 0 ? 'out' : ($quantity <= $reorder ? 'low' : 'ok');
                    $today = new DateTimeImmutable('today');
                    $expiry = $product['expires_on'] ? new DateTimeImmutable($product['expires_on']) : null;
                    $expiry_soon = $expiry !== null && $expiry >= $today && $expiry <= $today->modify('+30 days');
                    $search_blob = strtolower(implode(' ', [$product['name'], $product['sku'], $product['barcode'] ?? '', $product['category'], $product['supplier_name'] ?? '']));
                ?>
                    <tr class="inventory-row" data-search="<?= $h($search_blob) ?>" data-category="<?= $h(strtolower($product['category'])) ?>" data-stock="<?= $stock_status ?>">
                        <td><strong><?= $h($product['name']) ?></strong><br><small><?= $h($product['sku']) ?><?= $product['barcode'] ? ' · ' . $h($product['barcode']) : '' ?></small></td>
                        <td><?= $h($product['category']) ?></td><td><?= $h($product['supplier_name'] ?? '—') ?></td>
                        <td>₹<?= number_format((float) $product['cost_price'], 2) ?>/<?= $h($product['unit']) ?></td>
                        <td>₹<?= number_format((float) $product['price'], 2) ?>/<?= $h($product['unit']) ?></td>
                        <td><?= number_format($quantity) ?> <?= $h($product['unit']) ?></td>
                        <td><?= number_format($reorder) ?></td>
                        <td><?= $product['expires_on'] ? $h($product['expires_on']) . ($expiry !== null && $expiry < $today ? ' · expired' : ($expiry_soon ? ' · soon' : '')) : '—' ?></td>
                        <td><?php if (!(int) $product['is_active']): ?><span class="badge">Archived</span><?php else: ?><span class="badge <?= $stock_class ?>"><?= $quantity === 0 ? 'Out of stock' : ($quantity <= $reorder ? 'Low stock' : 'In stock') ?></span><?php endif; ?></td>
                        <td class="action-cell">
                            <?php if ((int) $product['is_active']): ?>
                            <button type="button" class="secondary edit-product"
                                data-id="<?= (int) $product['product_id'] ?>" data-name="<?= $h($product['name']) ?>"
                                data-category="<?= $h($product['category']) ?>" data-sku="<?= $h($product['sku']) ?>"
                                data-barcode="<?= $h($product['barcode'] ?? '') ?>" data-description="<?= $h($product['description'] ?? '') ?>"
                                data-unit="<?= $h($product['unit']) ?>" data-price="<?= $h($product['price']) ?>"
                                data-cost="<?= $h($product['cost_price']) ?>" data-reorder="<?= (int) $product['reorder_level'] ?>"
                                data-supplier="<?= (int) ($product['supplier_id'] ?? 0) ?>"
                                data-manufactured="<?= $h($product['manufactured_on'] ?? '') ?>" data-expires="<?= $h($product['expires_on'] ?? '') ?>">Edit</button>
                            <?php endif; ?>
                            <form action="archive_product.php" method="POST" onsubmit="return confirm('<?= (int) $product['is_active'] ? 'Archive this product? Past sales and stock movements will be kept.' : 'Restore this product?' ?>')">
                                <input type="hidden" name="product_id" value="<?= (int) $product['product_id'] ?>">
                                <input type="hidden" name="action" value="<?= (int) $product['is_active'] ? 'archive' : 'restore' ?>">
                                <?php if ((int) $product['is_active']): ?><button class="danger-button" type="submit" <?= $quantity !== 0 ? 'disabled title="Stock must be zero before archiving"' : '' ?>>Archive</button><?php else: ?><button type="submit">Restore</button><?php endif; ?>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <p id="no-matches" class="empty-state" hidden>No products match those filters.</p>
            <p class="muted">Products with stock or transaction history cannot be deleted. Archive products after stock reaches zero to preserve the audit trail.</p>
        </section>
    </main>
</div>
<?php if (!$show_archived): ?>
<dialog id="edit-dialog" aria-labelledby="edit-title">
    <form action="update_product.php" method="POST" class="form-container">
        <h2 id="edit-title">Edit product details</h2><input type="hidden" name="product_id" id="edit-product-id">
        <div class="form-grid">
            <div class="field"><label for="edit-product-name">Name</label><input id="edit-product-name" name="name" maxlength="255" required></div>
            <div class="field"><label for="edit-product-sku">SKU</label><input id="edit-product-sku" name="sku" maxlength="64" required></div>
            <div class="field"><label for="edit-product-barcode">Barcode</label><input id="edit-product-barcode" name="barcode" maxlength="100"></div>
            <div class="field"><label for="edit-product-category">Category</label><input id="edit-product-category" name="category" list="category-options" maxlength="100" required></div>
            <div class="field"><label for="edit-product-unit">Unit</label><input id="edit-product-unit" name="unit" maxlength="30" required></div>
            <div class="field"><label for="edit-product-supplier">Supplier</label><select id="edit-product-supplier" name="supplier_id"><option value="">Not specified</option><?php foreach ($suppliers as $supplier): ?><option value="<?= (int) $supplier['supplier_id'] ?>"><?= $h($supplier['name']) ?></option><?php endforeach; ?></select></div>
            <div class="field"><label for="edit-product-cost">Purchase price / unit</label><input id="edit-product-cost" type="number" name="cost_price" min="0" step="0.01" required></div>
            <div class="field"><label for="edit-product-price">Selling price / unit</label><input id="edit-product-price" type="number" name="price" min="0.01" step="0.01" required></div>
            <div class="field"><label for="edit-product-reorder">Reorder level</label><input id="edit-product-reorder" type="number" name="reorder_level" min="0" step="1" required></div>
            <div class="field"><label for="edit-product-manufacture">Manufactured on</label><input id="edit-product-manufacture" type="date" name="manufactured_on"></div>
            <div class="field"><label for="edit-product-expiry">Expires on</label><input id="edit-product-expiry" type="date" name="expires_on"></div>
            <div class="field field-wide"><label for="edit-product-description">Description</label><textarea id="edit-product-description" name="description" rows="2"></textarea></div>
        </div>
        <p class="muted">Quantity is changed only through stock-in, purchases, sales, returns, or adjustments.</p>
        <div class="form-actions"><button type="submit">Save details</button><button type="button" class="secondary" id="cancel-edit">Cancel</button></div>
    </form>
</dialog>
<?php endif; ?>
<script>
    const searchInput = document.getElementById('inventory-search');
    const categoryFilter = document.getElementById('category-filter');
    const stockFilter = document.getElementById('stock-filter');
    const rows = [...document.querySelectorAll('.inventory-row')];
    const noMatches = document.getElementById('no-matches');
    function filterInventory() {
        const search = searchInput.value.trim().toLocaleLowerCase();
        let visible = 0;
        rows.forEach((row) => {
            const matches = row.dataset.search.includes(search)
                && (!categoryFilter.value || row.dataset.category === categoryFilter.value)
                && (!stockFilter.value || (stockFilter.value === 'out' ? row.dataset.stock === 'out' : ['low', 'out'].includes(row.dataset.stock)));
            row.hidden = !matches;
            visible += matches ? 1 : 0;
        });
        noMatches.hidden = rows.length === 0 || visible !== 0;
    }
    searchInput.addEventListener('input', filterInventory);
    categoryFilter.addEventListener('change', filterInventory);
    stockFilter.addEventListener('change', filterInventory);

    const editDialog = document.getElementById('edit-dialog');
    document.querySelectorAll('.edit-product').forEach((button) => button.addEventListener('click', () => {
        const fields = {
            'edit-product-id': 'id', 'edit-product-name': 'name', 'edit-product-category': 'category',
            'edit-product-sku': 'sku', 'edit-product-barcode': 'barcode', 'edit-product-description': 'description',
            'edit-product-unit': 'unit', 'edit-product-price': 'price', 'edit-product-cost': 'cost',
            'edit-product-reorder': 'reorder', 'edit-product-supplier': 'supplier',
            'edit-product-manufacture': 'manufactured', 'edit-product-expiry': 'expires'
        };
        Object.entries(fields).forEach(([id, key]) => {
            document.getElementById(id).value = button.dataset[key] || '';
        });
        editDialog.showModal();
    }));
    document.getElementById('cancel-edit')?.addEventListener('click', () => editDialog.close());
</script>
</body>
</html>
