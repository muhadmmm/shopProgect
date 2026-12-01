<?php
declare(strict_types=1);

function recordStockMovement(
    mysqli $conn,
    int $owner_id,
    int $product_id,
    string $movement_type,
    int $quantity_change,
    int $quantity_after,
    ?float $unit_cost,
    ?string $reference_type,
    ?int $reference_id,
    ?string $event_key,
    string $reason,
    int $performed_by
): void {
    $stmt = $conn->prepare(
        'INSERT INTO stock_movements (owner_id, product_id, movement_type, quantity_change, quantity_after, unit_cost, reference_type, reference_id, event_key, reason, performed_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->bind_param(
        'iisiidsissi',
        $owner_id,
        $product_id,
        $movement_type,
        $quantity_change,
        $quantity_after,
        $unit_cost,
        $reference_type,
        $reference_id,
        $event_key,
        $reason,
        $performed_by
    );
    $stmt->execute();
}

function redirectStockMessage(string $message, string $type = 'error'): never
{
    $_SESSION['stock_message'] = $message;
    $_SESSION['stock_message_type'] = $type;
    header('Location: stocks.php');
    exit();
}
