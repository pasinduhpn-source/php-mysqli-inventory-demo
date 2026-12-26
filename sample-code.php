<?php
declare(strict_types=1);

/**
 * Minimal plain PHP + mysqli inventory sync.
 * Shows prepared statements, transaction safety, and strict JSON responses.
 */
function syncSkuQuantity(mysqli $db, string $sku, int $delta, string $source): array
{
    if ($sku === '' || $delta === 0) {
        throw new InvalidArgumentException('SKU and non-zero delta are required.');
    }

    $db->begin_transaction();

    try {
        $select = $db->prepare(
            'SELECT id, quantity FROM inventory_items WHERE sku = ? FOR UPDATE'
        );
        if (!$select) {
            throw new RuntimeException('Failed to prepare inventory lookup.');
        }

        $select->bind_param('s', $sku);
        $select->execute();
        $result = $select->get_result();
        $row = $result ? $result->fetch_assoc() : null;
        $select->close();

        if (!$row) {
            throw new RuntimeException("Unknown SKU: {$sku}");
        }

        $nextQty = (int) $row['quantity'] + $delta;
        if ($nextQty < 0) {
            throw new RuntimeException("Insufficient stock for SKU: {$sku}");
        }

        $update = $db->prepare(
            'UPDATE inventory_items SET quantity = ?, updated_at = NOW() WHERE id = ?'
        );
        if (!$update) {
            throw new RuntimeException('Failed to prepare inventory update.');
        }

        $itemId = (int) $row['id'];
        $update->bind_param('ii', $nextQty, $itemId);
        $update->execute();
        $update->close();

        $audit = $db->prepare(
            'INSERT INTO inventory_ledger (item_id, delta, source, created_at) VALUES (?, ?, ?, NOW())'
        );
        if (!$audit) {
            throw new RuntimeException('Failed to prepare ledger insert.');
        }

        $audit->bind_param('iis', $itemId, $delta, $source);
        $audit->execute();
        $audit->close();

        $db->commit();

        return ['sku' => $sku, 'quantity' => $nextQty, 'source' => $source];
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}