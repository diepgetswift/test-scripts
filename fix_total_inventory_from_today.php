<?php
/**
 * Rebuild total inventory (products.avail / adv_options.avail_total) from today inventory (inventory.avail),
 * for turning "X days inventory" (General > frontend_inv_days) off.
 *
 *   total = today - sum(amount in orders from tomorrow on, any date, status != I)
 *
 * Same math as func_update_product_inventory($productid, 0, true, true) with X days = 0:
 * same store only, the main product (option 0) leaves out the orders of its advanced options,
 * each advanced option counts its own orders.
 *
 * Usage (from scripts/):
 *   php fix_total_inventory_from_today.php            dry run: prints the changes and the negative totals
 *   php fix_total_inventory_from_today.php --apply    writes them (backup CSV of the old totals first)
 *
 * Turn the X days setting off right before --apply, so no order moves stock between the two.
 */
require "../auth.php";

global $config, $sql_tbl;

$apply = in_array('--apply', $argv, true);

if ($config['General']['unlimited_products'] == 'Y') {
    exit("Unlimited products is on: inventory is not tracked, nothing to do.\n");
}
if ((int)$config['General']['frontend_inv_days'] > 0) {
    echo "WARNING: X days inventory (frontend_inv_days) is still {$config['General']['frontend_inv_days']} in the DB.\n";
    echo "         Turn it off before --apply, otherwise new orders keep using the X days rule.\n";
    if ($apply) {
        exit("Stopped.\n");
    }
}
echo "ao_link_qty = " . ($config['Module_Settings']['ao_link_qty'] ?? '') . "\n\n";

$tomorrow = strtotime('Tomorrow 00:00');

$products = db_query_builder()
    ->select('productid, productcode, product, forsale, store_id, avail')
    ->from('products')
    ->where('no_inv_track != "Y"')
    ->orderBy('productid')
    ->fetchHash('productid');

// Advanced options of those products: productid => option_id => row
$options = [];
foreach (db_query_builder()->select('productid, option_id, option_name, productcode, avail_total')->from('adv_options')->fetchAll() as $row) {
    if (isset($products[$row['productid']])) {
        $options[$row['productid']][$row['option_id']] = $row;
    }
}

// Today inventory: "productid|option_id" => avail
$today = [];
foreach (db_query_builder()->select('productid, option_id, avail')->from('inventory')->fetchAll() as $row) {
    $today[$row['productid'] . '|' . $row['option_id']] = (float)$row['avail'];
}

// Future orders: productid => [[advanced_option_id, store_id, amount], ...]
$ordered = [];
$rows = db_query_builder()
    ->select('od.productid, od.advanced_option_id, o.store_id, SUM(od.amount) AS amount')
    ->from('order_details', 'od')
    ->innerJoin('od', 'orders', 'o', 'od.orderid = o.orderid')
    ->where('o.date >= :date AND o.status != "I"')
    ->setParameter('date', $tomorrow)
    ->groupBy('od.productid, od.advanced_option_id, o.store_id')
    ->fetchAll();
foreach ($rows as $row) {
    $ordered[$row['productid']][] = [(int)$row['advanced_option_id'], (int)$row['store_id'], (float)$row['amount']];
}

/**
 * Amount of a product (option) in the future orders, as func_update_product_inventory() counts it
 */
$sumOrdered = function ($productId, $optionId, $storeId, array $productOptionIds) use ($ordered) {
    $sum = 0;
    foreach ($ordered[$productId] ?? [] as [$oid, $sid, $amount]) {
        if ($storeId > 0 && $sid != $storeId) {
            continue;
        }
        if ($optionId ? $oid == $optionId : !in_array($oid, $productOptionIds)) {
            $sum += $amount;
        }
    }
    return $sum;
};

$changes = [];
$negatives = [];
$noTodayRow = [];

foreach ($products as $productId => $product) {
    $productOptions = $options[$productId] ?? [];
    $optionIds = array_keys($productOptions);

    foreach (array_merge([0], $optionIds) as $optionId) {
        $key = $productId . '|' . $optionId;
        $label = $optionId ? "{$product['product']} / {$productOptions[$optionId]['option_name']}" : $product['product'];
        $sku = $optionId ? ($productOptions[$optionId]['productcode'] ?: $product['productcode']) : $product['productcode'];
        $old = (float)($optionId ? $productOptions[$optionId]['avail_total'] : $product['avail']);

        if (!array_key_exists($key, $today)) {
            // No today row: get_today_inventory() would read 0, keep the total as it is
            $noTodayRow[] = [$productId, $optionId, $sku, $label, $old];
            continue;
        }

        $inOrders = $sumOrdered($productId, $optionId, (int)$product['store_id'], $optionIds);
        $new = round($today[$key] - $inOrders, 2);

        $row = [
            'productid' => $productId,
            'option_id' => $optionId,
            'sku'       => $sku,
            'name'      => $label,
            'forsale'   => $product['forsale'],
            'today'     => $today[$key],
            'ordered'   => $inOrders,
            'old_total' => $old,
            'new_total' => $new,
        ];
        if (abs($new - $old) >= 0.005) {
            $changes[] = $row;
        }
        if ($new < 0) {
            $negatives[] = $row;
        }
    }
}

$printTable = function (array $rows) {
    printf("%-9s %-7s %-16s %-7s %10s %10s %10s %10s  %s\n", 'product', 'option', 'sku', 'forsale', 'today', 'ordered', 'old total', 'new total', 'name');
    foreach ($rows as $r) {
        printf("%-9s %-7s %-16s %-7s %10.2f %10.2f %10.2f %10.2f  %s\n",
            $r['productid'], $r['option_id'], mb_substr((string)$r['sku'], 0, 16), $r['forsale'],
            $r['today'], $r['ordered'], $r['old_total'], $r['new_total'], $r['name']);
    }
};

echo "== Total inventory changes (" . count($changes) . ") ==\n";
$printTable($changes);

echo "\n== Negative total inventory after the fix (" . count($negatives) . ") ==\n";
$printTable($negatives);

if ($noTodayRow) {
    echo "\n== Skipped, no today inventory row (" . count($noTodayRow) . ") ==\n";
    foreach ($noTodayRow as [$productId, $optionId, $sku, $label, $old]) {
        printf("%-9s %-7s %-16s total %10.2f  %s\n", $productId, $optionId, mb_substr((string)$sku, 0, 16), $old, $label);
    }
}

$csv = function ($file, array $rows) {
    $fd = fopen($file, 'w');
    fputcsv($fd, ['productid', 'option_id', 'sku', 'name', 'forsale', 'today', 'ordered', 'old_total', 'new_total']);
    foreach ($rows as $r) {
        fputcsv($fd, array_values($r));
    }
    fclose($fd);
};
$stamp = date('Ymd_His');
$csv(__DIR__ . "/inventory_negative_$stamp.csv", $negatives);
echo "\nNegative list: " . __DIR__ . "/inventory_negative_$stamp.csv\n";

if (!$apply) {
    echo "Dry run, nothing written. Run with --apply to write the totals.\n";
    exit;
}

$backup = __DIR__ . "/inventory_total_backup_$stamp.csv";
$csv($backup, $changes);
echo "Backup of the old totals: $backup\n";

foreach ($changes as $r) {
    Products::get_instance()->set_total_inventory($r['productid'], $r['option_id'], $r['new_total']);
}
echo "Updated " . count($changes) . " totals.\n";
