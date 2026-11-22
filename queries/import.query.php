<?php
// queries/import.query.php
// All SQL for upserting products and batch-inserting/updating sales rows.
// Version history (snapshots/restore) lives in queries/version.query.php.

// Returns the product id.
// Inserts if the product doesn't exist yet.
// Existing SKU fills when missing or explicitly corrected. Incoming categories
// replace existing categories when nonempty. Latest imported prices refresh orig_*;
// effective prices preserve prior manual edits unless the review explicitly corrected them.
// $corrected flags values the owner typed in the review step; those always apply.
function upsertProduct(PDO $pdo, int $userId, string $name, ?string $sku, array $categories, ?float $cost, ?float $price, array $corrected = []): int
{
    $stmt = $pdo->prepare(
        'SELECT id, sku, cost_price, selling_price,
                orig_cost_price, orig_selling_price, is_active
         FROM products WHERE user_id = ? AND name = ? LIMIT 1'
    );
    $stmt->execute([$userId, $name]);
    $existing = $stmt->fetch();

    if ($existing) {
        // SKU: keep the first value we ever saw.
        // Money attributes (cost_price, selling_price): last-write-wins, since prices
        // change over time and the canonical value is whatever the most recent import says.
        $updates = [];
        $params  = [];

        if ($sku !== null && ($existing['sku'] === null || !empty($corrected['sku']))) { $updates[] = 'sku = ?'; $params[] = $sku; }
        // Money is last-write-wins from the import, with one exception: a price the
        // owner has edited on the forecast page is theirs, and a re-upload must not
        // silently undo it. cost_price != orig_cost_price is exactly that signal —
        // orig_* holds what the last import supplied, so any divergence is a manual
        // edit. We still refresh orig_* either way, so "Reset to imported price"
        // restores what the newest file says rather than a stale value.
        if ($cost !== null) {
            $costEdited = empty($corrected['cost']) && $existing['orig_cost_price'] !== null
                          && (float) $existing['cost_price'] !== (float) $existing['orig_cost_price'];
            if (!$costEdited) { $updates[] = 'cost_price = ?'; $params[] = $cost; }
            $updates[] = 'orig_cost_price = ?'; $params[] = $cost;
        }
        if ($price !== null) {
            $priceEdited = empty($corrected['price']) && $existing['orig_selling_price'] !== null
                           && (float) $existing['selling_price'] !== (float) $existing['orig_selling_price'];
            if (!$priceEdited) { $updates[] = 'selling_price = ?'; $params[] = $price; }
            $updates[] = 'orig_selling_price = ?'; $params[] = $price;
        }

        // Present in this upload, so it's sold again — undo any earlier deactivation.
        if ((int) $existing['is_active'] !== 1) {
            $updates[] = 'is_active = 1';
            $updates[] = 'deactivated_at = NULL';
        }

        if (!empty($updates)) {
            $params[] = (int) $existing['id'];
            $pdo->prepare('UPDATE products SET ' . implode(', ', $updates) . ' WHERE id = ?')
                ->execute($params);
        }

        setProductCategories($pdo, (int) $existing['id'], $categories);
        return (int) $existing['id'];
    }

    $stmt = $pdo->prepare(
        'INSERT INTO products (user_id, name, sku,
                               cost_price, selling_price, orig_cost_price, orig_selling_price)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([$userId, $name, $sku, $cost, $price, $cost, $price]);
    $productId = (int) $pdo->lastInsertId();
    setProductCategories($pdo, $productId, $categories);
    return $productId;
}

// Replaces a product's categories. An upload without categories leaves them as
// they are. INSERT IGNORE: the column's collation treats "Piñata" and "Pinata"
// as the same value.
function setProductCategories(PDO $pdo, int $productId, array $categories): void
{
    if (empty($categories)) return;

    $pdo->prepare('DELETE FROM product_categories WHERE product_id = ?')->execute([$productId]);

    $stmt = $pdo->prepare('INSERT IGNORE INTO product_categories (product_id, category, position) VALUES (?, ?, ?)');
    foreach (array_values($categories) as $position => $category) {
        $stmt->execute([$productId, $category, $position]);
    }
}

// Deletes every sales row belonging to this user.
//
// A store has exactly one dataset, so an upload replaces it rather than merging
// into it. Callers MUST have snapshotted the outgoing state first (import.php
// does this via saveDatasetVersion) — this is the point of no return, and the
// only way back is that version.
function deleteAllUserSales(PDO $pdo, int $userId): int
{
    $stmt = $pdo->prepare(
        'DELETE s FROM sales s JOIN products p ON p.id = s.product_id WHERE p.user_id = ?'
    );
    $stmt->execute([$userId]);
    return $stmt->rowCount();
}

// Marks every product NOT in $keepIds as inactive, and returns the names of the
// ones just deactivated so the UI can say which products left the catalogue.
//
// They are kept rather than deleted: the owner's pricing edits, horizon
// overrides, shelf life and accuracy history live on the product row, and
// earlier versions' snapshots reference it by id.
function deactivateAbsentProducts(PDO $pdo, int $userId, array $keepIds): array
{
    $sql    = 'SELECT id, name FROM products WHERE user_id = ? AND is_active = 1';
    $params = [$userId];
    if (!empty($keepIds)) {
        $sql .= ' AND id NOT IN (' . implode(',', array_fill(0, count($keepIds), '?')) . ')';
        $params = array_merge($params, array_map('intval', $keepIds));
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $going = $stmt->fetchAll();

    if (empty($going)) return [];

    $ids          = array_column($going, 'id');
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $pdo->prepare(
        "UPDATE products SET is_active = 0, deactivated_at = NOW() WHERE id IN ($placeholders)"
    )->execute($ids);

    return array_column($going, 'name');
}

// Returns a set of "product_id|sale_date" keys already in the DB for this user.
// Retained lookup helper; current CSV imports replace the dataset rather than
// skipping pairs already stored.
function getExistingSalesPairs(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare(
        'SELECT s.product_id, s.sale_date
         FROM sales s
         JOIN products p ON p.id = s.product_id
         WHERE p.user_id = ?'
    );
    $stmt->execute([$userId]);

    $pairs = [];
    foreach ($stmt->fetchAll() as $row) {
        $pairs[$row['product_id'] . '|' . $row['sale_date']] = true;
    }
    return $pairs;
}

// Returns sale id + quantity by normalized product/date key for linked-sheet
// synchronization; the current CSV importer does not use overlap replacement.
function getExistingSalesWithIdsByName(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare(
        'SELECT s.id, p.name, s.sale_date, s.quantity_sold
         FROM sales s
         JOIN products p ON p.id = s.product_id
         WHERE p.user_id = ?'
    );
    $stmt->execute([$userId]);
    $out = [];
    foreach ($stmt->fetchAll() as $row) {
        $out[mb_strtolower($row['name']) . '|' . $row['sale_date']] = [
            'id'  => (int) $row['id'],
            'qty' => (int) $row['quantity_sold'],
        ];
    }
    return $out;
}

// Returns map of "<product_name>|<sale_date>" → quantity_sold for the user's
// current sales. Retained lookup helper; replacement preflight no longer compares
// incoming records with existing pairs.
function getExistingSalesByName(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare(
        'SELECT p.name, s.sale_date, s.quantity_sold
         FROM sales s
         JOIN products p ON p.id = s.product_id
         WHERE p.user_id = ?'
    );
    $stmt->execute([$userId]);
    $out = [];
    foreach ($stmt->fetchAll() as $row) {
        $out[mb_strtolower($row['name']) . '|' . $row['sale_date']] = (int) $row['quantity_sold'];
    }
    return $out;
}

// Counts the user's sales records in an inclusive date range. Retained utility;
// current CSV import uses whole-dataset replacement rather than overlap detection.
function countExistingSalesInRange(PDO $pdo, int $userId, string $dateFrom, string $dateTo): int
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM sales s
         JOIN products p ON p.id = s.product_id
         WHERE p.user_id = ? AND s.sale_date BETWEEN ? AND ?'
    );
    $stmt->execute([$userId, $dateFrom, $dateTo]);
    return (int) $stmt->fetchColumn();
}

// Retained product/date lookup mapping each pair key to its sale id; current
// CSV import no longer has a replace-overlap mode.
function getExistingSalesPairsWithIds(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare(
        'SELECT s.id, s.product_id, s.sale_date
         FROM sales s
         JOIN products p ON p.id = s.product_id
         WHERE p.user_id = ?'
    );
    $stmt->execute([$userId]);
    $pairs = [];
    foreach ($stmt->fetchAll() as $row) {
        $pairs[$row['product_id'] . '|' . $row['sale_date']] = (int) $row['id'];
    }
    return $pairs;
}

// Updates the quantity_sold for a single sale row (inline edit).
// Verifies ownership before writing. Returns true on success.
function updateSaleQty(PDO $pdo, int $saleId, int $userId, int $qty): bool
{
    // Ownership check via product join
    $stmt = $pdo->prepare(
        'SELECT s.id FROM sales s
         JOIN products p ON p.id = s.product_id
         WHERE s.id = ? AND p.user_id = ? LIMIT 1'
    );
    $stmt->execute([$saleId, $userId]);
    if (!$stmt->fetchColumn()) return false;

    $pdo->prepare('UPDATE sales SET quantity_sold = ? WHERE id = ?')
        ->execute([$qty, $saleId]);
    return true;
}

// Bulk-updates quantity_sold for many sales rows in one query per chunk,
// using a CASE WHEN id construct instead of N individual UPDATEs.
// $rows shape: [['sale_id' => int, 'qty' => int], ...]
function bulkUpdateSalesByPair(PDO $pdo, array $rows): void
{
    if (empty($rows)) return;

    $chunkSize = 500;
    foreach (array_chunk($rows, $chunkSize) as $chunk) {
        $qtyWhen  = '';
        $idPlaces = [];
        $qtyArgs  = [];
        $idArgs   = [];

        foreach ($chunk as $r) {
            $qtyWhen   .= ' WHEN ? THEN ?';
            $idPlaces[] = '?';
            $qtyArgs[]  = $r['sale_id']; $qtyArgs[] = $r['qty'];
            $idArgs[]   = $r['sale_id'];
        }

        $sql = "UPDATE sales SET quantity_sold = CASE id $qtyWhen END
                WHERE id IN (" . implode(',', $idPlaces) . ")";

        $pdo->prepare($sql)->execute(array_merge($qtyArgs, $idArgs));
    }
}

// Batch-inserts sales rows in chunks. 3 placeholders per row → 500 rows per
// chunk fits well under MySQL's 65,535 placeholder limit.
function insertSalesBatch(PDO $pdo, array $rows): void
{
    if (empty($rows)) return;

    $chunkSize = 500;
    foreach (array_chunk($rows, $chunkSize) as $chunk) {
        $placeholders = implode(', ', array_fill(0, count($chunk), '(?, ?, ?)'));
        $sql = "INSERT INTO sales (product_id, quantity_sold, sale_date) VALUES $placeholders";

        $values = [];
        foreach ($chunk as $row) {
            $values[] = $row['product_id'];
            $values[] = $row['quantity_sold'];
            $values[] = $row['sale_date'];
        }

        $pdo->prepare($sql)->execute($values);
    }
}

// Returns the user's current sales data in a flat, CSV-ready shape: one row per
// sale, with the product's metadata joined in. Column order matches the import
// format (Date, Product, Quantity, then the optional descriptive columns) so an
// exported file can be re-uploaded. Used by api/export_data.php.
function getSalesForExport(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare(
        'SELECT s.sale_date, p.name AS product_name, s.quantity_sold,
                ' . PRODUCT_CATEGORIES_SQL . ' AS category, p.sku, p.cost_price, p.selling_price
         FROM sales s
         JOIN products p ON p.id = s.product_id
         WHERE p.user_id = ?
         -- Newest sales first: an owner opening the file wants the most recent
         -- days at the top. Product name is only a tie-break within a day.
         ORDER BY s.sale_date DESC, p.name'
    );
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

// Returns total product and sales counts for this user.
// Also returns date span and visible-event count so the Prophet pipeline
// explainer can show live numbers without a second query.
function getImportSummary(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare(
        'SELECT
            (SELECT COUNT(*) FROM products WHERE user_id = ?)                                                        AS total_products,
            (SELECT COUNT(s.id) FROM sales s JOIN products p ON p.id = s.product_id WHERE p.user_id = ?)             AS total_sales,
            (SELECT COUNT(*) FROM dataset_versions WHERE user_id = ?)                                                AS total_versions,
            (SELECT MIN(s.sale_date) FROM sales s JOIN products p ON p.id = s.product_id WHERE p.user_id = ?)        AS date_from,
            (SELECT MAX(s.sale_date) FROM sales s JOIN products p ON p.id = s.product_id WHERE p.user_id = ?)        AS date_to,
            (SELECT COUNT(*) FROM seasonal_events
              WHERE (user_id IS NULL OR user_id = ?)
                AND id NOT IN (SELECT event_id FROM user_hidden_events WHERE user_id = ?))                           AS total_events'
    );
    $stmt->execute([$userId, $userId, $userId, $userId, $userId, $userId, $userId]);
    return $stmt->fetch();
}

