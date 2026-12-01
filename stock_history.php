<?php
session_start();
if (!isset($_SESSION['owner_id'])) {
    header('Location: login.html');
    exit();
}

require 'db.php';
$owner_id = (int) $_SESSION['owner_id'];
$movement_types = ['opening', 'purchase', 'sale', 'sale_return', 'purchase_return', 'adjustment'];
$type = (string) ($_GET['type'] ?? '');
$from = trim((string) ($_GET['from'] ?? ''));
$to = trim((string) ($_GET['to'] ?? ''));
$valid_date = static function (string $value): bool {
    if ($value === '') {
        return true;
    }
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
};
$error = '';
if ($type !== '' && !in_array($type, $movement_types, true)) {
    $type = '';
    $error = 'Unknown movement type. Showing all types.';
}
if (!$valid_date($from) || !$valid_date($to) || ($from !== '' && $to !== '' && $from > $to)) {
    $from = '';
    $to = '';
    $error = 'Choose a valid date range.';
}

$from_date = $from === '' ? '' : $from . ' 00:00:00';
$sql = 'SELECT m.movement_id, m.created_at, m.movement_type, m.quantity_change, m.quantity_after, m.unit_cost, m.reference_type, m.reference_id, m.reason, m.performed_by, p.name, p.sku, p.unit FROM stock_movements m JOIN products p ON p.product_id = m.product_id WHERE m.owner_id = ? AND (? = \'\' OR m.movement_type = ?) AND (? = \'\' OR m.created_at >= ?) AND (? = \'\' OR m.created_at < DATE_ADD(?, INTERVAL 1 DAY)) ORDER BY m.created_at DESC, m.movement_id DESC LIMIT 200';
$stmt = $conn->prepare($sql);
$stmt->bind_param('issssss', $owner_id, $type, $type, $from, $from_date, $to, $to);
$stmt->execute();
$movements = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$stmt = $conn->prepare('SELECT movement_type, COUNT(*) AS event_count, SUM(quantity_change) AS net_quantity FROM stock_movements WHERE owner_id = ? GROUP BY movement_type');
$stmt->bind_param('i', $owner_id);
$stmt->execute();
$summaries = [];
foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $summary) {
    $summaries[$summary['movement_type']] = $summary;
}
$message = $_SESSION['stock_message'] ?? '';
unset($_SESSION['stock_message'], $_SESSION['stock_message_type']);
$labels = [
    'opening' => 'Opening stock',
    'purchase' => 'Purchase received',
    'sale' => 'Sale',
    'sale_return' => 'Customer return',
    'purchase_return' => 'Supplier return',
    'adjustment' => 'Adjustment'
];
?>
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Movement history | Groches</title><link rel="stylesheet" href="styles.css"></head>
<body>
<header class="header"><div class="logo"><img src="images/logo.jpg" alt=""><h1>Groches</h1></div><h1>Stock movement history</h1></header>
<div class="container">
    <nav class="sidebar" aria-label="Main navigation"><h2>Inventory</h2><ul>
        <li><a href="dashboard.php">Dashboard</a></li><li><a href="stocks.php">Products</a></li><li><a href="categories.php">Categories</a></li>
        <li><a href="suppliers.php">Suppliers</a></li><li><a href="purchases.php">Purchases</a></li>
        <li><a href="adjustments.php">Stock adjustments</a></li><li><a href="stock_returns.php">Returns</a></li>
        <li><a href="stock_history.php" aria-current="page">Movement history</a></li><li><a href="billing.php">Billing</a></li><li><a href="report.php">Reports</a></li>
    </ul></nav>
    <main class="main">
        <h1>Inventory transaction history</h1><p class="page-intro">Every opening balance, purchase, sale, return, and adjustment is recorded with its resulting stock.</p>
        <?php if ($message !== ''): ?><p class="success" role="status"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
        <?php if ($error !== ''): ?><p class="error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
        <section class="summary-grid">
            <?php foreach (['purchase', 'sale', 'sale_return', 'purchase_return', 'adjustment'] as $summary_type): $summary = $summaries[$summary_type] ?? ['event_count' => 0, 'net_quantity' => 0]; ?>
                <article class="summary-card card"><h3><?= $labels[$summary_type] ?></h3><strong><?= number_format((int) $summary['event_count']) ?></strong><p class="muted"><?= ((int) $summary['net_quantity'] > 0 ? '+' : '') . number_format((int) $summary['net_quantity']) ?> net units</p></article>
            <?php endforeach; ?>
        </section>
        <form method="GET" class="form-container filter-form">
            <h2>Filter movements</h2><div class="form-grid">
                <div class="field"><label for="filter-type">Movement</label><select name="type" id="filter-type"><option value="">All movement types</option><?php foreach ($labels as $value => $label): ?><option value="<?= $value ?>" <?= $type === $value ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></div>
                <div class="field"><label for="filter-from">From</label><input id="filter-from" type="date" name="from" value="<?= htmlspecialchars($from, ENT_QUOTES, 'UTF-8') ?>"></div>
                <div class="field"><label for="filter-to">To</label><input id="filter-to" type="date" name="to" value="<?= htmlspecialchars($to, ENT_QUOTES, 'UTF-8') ?>"></div>
            </div><button type="submit">Apply filters</button> <a class="button secondary" href="stock_history.php">Clear</a>
        </form>
        <section class="panel"><h2>Movements (latest 200)</h2><div class="table-wrap"><table>
            <thead><tr><th>Date</th><th>Product / SKU</th><th>Type</th><th>Change</th><th>Stock after</th><th>Unit cost</th><th>Reference</th><th>Reason</th><th>Recorded by</th></tr></thead>
            <tbody><?php if ($movements === []): ?><tr><td class="empty-state" colspan="9">No movements match these filters.</td></tr><?php endif; ?>
            <?php foreach ($movements as $movement): ?><tr>
                <td><?= htmlspecialchars($movement['created_at'], ENT_QUOTES, 'UTF-8') ?></td>
                <td><strong><?= htmlspecialchars($movement['name'], ENT_QUOTES, 'UTF-8') ?></strong><br><small><?= htmlspecialchars($movement['sku'], ENT_QUOTES, 'UTF-8') ?></small></td>
                <td><?= htmlspecialchars($labels[$movement['movement_type']] ?? $movement['movement_type'], ENT_QUOTES, 'UTF-8') ?></td>
                <td class="<?= (int) $movement['quantity_change'] < 0 ? 'negative' : 'positive' ?>"><?= (int) $movement['quantity_change'] > 0 ? '+' : '' ?><?= number_format((int) $movement['quantity_change']) ?> <?= htmlspecialchars($movement['unit'], ENT_QUOTES, 'UTF-8') ?></td>
                <td><?= number_format((int) $movement['quantity_after']) ?></td>
                <td><?= $movement['unit_cost'] === null ? '—' : '₹' . number_format((float) $movement['unit_cost'], 2) ?></td>
                <td><?= htmlspecialchars(($movement['reference_type'] ?? '') . ($movement['reference_id'] ? ' #' . $movement['reference_id'] : ''), ENT_QUOTES, 'UTF-8') ?></td>
                <td><?= htmlspecialchars($movement['reason'], ENT_QUOTES, 'UTF-8') ?></td>
                <td>Owner #<?= (int) $movement['performed_by'] ?></td>
            </tr><?php endforeach; ?></tbody>
        </table></div></section>
    </main>
</div>
</body>
</html>
