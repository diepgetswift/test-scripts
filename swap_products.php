<?php
/**
 * Swap products on current orders (from --from date forward) and recurring orders, based on a swap list.
 * Same approach as UpdateUserOrdersJob::replaceOrderProducts(): change productid, recalculate, save.
 *
 * A line is swapped only when:
 *  - the old SKU price equals the new SKU price for that customer (membership, qty, date, option)
 *    and the line's current price equals it too, otherwise the line is left as is and reported
 *    with the Set Price from the swap list;
 *  - a flavor (advanced option) on the old line is found by name on the new product,
 *    otherwise the line is left as is and reported;
 *  - the new SKU is for sale (Y/H), otherwise the line is left as is and reported.
 * A recurring order that also holds a disabled (N), not-for-sale (B) or deleted product loses that
 * (already hidden, not synced) product on save: accepted, noted in the log.
 * Delivery orders keep such products; after each save the script checks no other line was lost
 * (result 'error_line_dropped').
 * Quantities are not changed.
 *
 * Skipped lines are also written to <log>_manual.csv (customer, order, products, short reason)
 * so an admin can switch them by hand.
 *
 * Usage (from scripts/):
 *   php swap_products.php --from=2026-12-14 [--skip-lines=252] [--only=C:123,R:45] [--dry-run] <swap.csv> <log.csv>
 *
 * After the swap is confirmed, disable the source (old) products:
 *   php swap_products.php --from=2026-12-14 [--skip-lines=252] --disable-source [--dry-run] <swap.csv> <log.csv>
 * This only sets products.forsale = 'N', orders are not touched. An old product is skipped (kept as is)
 * while it is still on a recurring order or a delivery order dated --from forward, i.e. it could not be swapped.
 * log.csv: one row per old product with its status before/after, for a revert if needed.
 *
 * swap.csv: column B = old SKU, column D = new SKU, column G = Set Price (header on line 1)
 * log.csv: one row per old-product line (swapped or skipped, with the reason)
 */

set_time_limit(0);
require "../auth.php";

// Act as admin, so orders past the customer cutoff can still be modified
$current_area = 'A';

$opts = getopt('', ['from:', 'skip-lines::', 'only::', 'dry-run', 'disable-source'], $restIndex);
$args = array_slice($argv, $restIndex);
// getopt() stops at the first non-option argument, so options must come first
foreach ($args as $arg) {
    if (strpos($arg, '--') === 0) {
        exit("Options must come before the file arguments: $arg\n");
    }
}
$usage = "Usage: php swap_products.php --from=YYYY-MM-DD [--skip-lines=252] [--only=C:123,R:45] [--disable-source] [--dry-run] <swap.csv> <log.csv>\n";
if (count($args) < 2 || empty($opts['from'])) {
    exit($usage);
}
$fromDate = strtotime($opts['from']);
if (!$fromDate || date('Y-m-d', $fromDate) !== $opts['from']) {
    exit("Invalid --from date: {$opts['from']}\n");
}
[$swapFile, $logFile] = $args;
$skipLines = !empty($opts['skip-lines']) ? array_map('intval', explode(',', $opts['skip-lines'])) : [];
$only = !empty($opts['only']) ? explode(',', $opts['only']) : [];
$dryRun = isset($opts['dry-run']);
$disableSource = isset($opts['disable-source']);

$skuToId = [];
$productRows = [];
foreach (func_query("SELECT * FROM $sql_tbl[products]") as $p) {
    $skuToId[$p['productcode']] = $p['productid'];
    $productRows[$p['productid']] = $p;
}

// old productid => ['new' => new productid, 'set_price' => Set Price from the list]
$map = [];
$fh = fopen($swapFile, 'r');
$line = 0;
while (($row = fgetcsv($fh)) !== false) {
    $line++;
    if ($line == 1 || in_array($line, $skipLines)) {
        continue;
    }
    $oldId = $skuToId[trim($row[1])] ?? 0;
    $newId = $skuToId[trim($row[3])] ?? 0;
    if (!$oldId || !$newId) {
        exit("Line $line: SKU not found ({$row[1]} -> {$row[3]})\n");
    }
    $map[$oldId] = ['new' => $newId, 'set_price' => trim($row[6] ?? '')];
}
fclose($fh);
$oldIds = implode(',', array_map('intval', array_keys($map)));

// Advanced options (flavors): option_id => name, productid => [lowercase name => option_id]
$optionName = [];
$optionByName = [];
foreach (func_query("SELECT option_id, productid, option_name FROM $sql_tbl[adv_options]") ?: [] as $o) {
    $optionName[$o['option_id']] = $o['option_name'];
    $optionByName[$o['productid']][strtolower(trim($o['option_name']))] = $o['option_id'];
}

$membership = [];
$customerName = [];
foreach (func_query("SELECT login, membership, firstname, lastname FROM $sql_tbl[customers]") as $c) {
    $membership[$c['login']] = $c['membership'];
    $customerName[$c['login']] = trim($c['firstname'] . ' ' . $c['lastname']);
}

$forsaleLabel = ['N' => 'is disabled', 'B' => 'is not available for sale', 'deleted' => 'was deleted'];
$productLabel = function ($productId) use ($productRows) {
    return isset($productRows[$productId])
        ? trim($productRows[$productId]['product']) . ' (' . $productRows[$productId]['productcode'] . ')'
        : "Product #$productId";
};
$okStatuses = ['Y', 'H'];

if ($disableSource) {
    // Where each old product is still used: recurring orders (stored data) and delivery orders from --from
    $inRecurring = [];
    foreach (func_query("SELECT id, login, recurring_order FROM $sql_tbl[recurring_orders]") as $r) {
        foreach (unserialize($r['recurring_order'])['products'] ?? [] as $p) {
            if (isset($map[$p['productid']])) {
                $inRecurring[$p['productid']]["#$r[id] (" . ($customerName[$r['login']] ?? $r['login']) . ')'] = true;
            }
        }
    }
    $inOrders = [];
    foreach (func_query(
        "SELECT od.productid, o.orderid FROM $sql_tbl[order_details] od
         INNER JOIN $sql_tbl[orders] o ON o.orderid = od.orderid
         WHERE o.date >= " . intval($fromDate) . " AND od.productid IN ($oldIds)"
    ) ?: [] as $d) {
        $inOrders[$d['productid']]['#' . $d['orderid']] = true;
    }
    $targets = array_flip(array_column($map, 'new'));

    $log = fopen($logFile, 'w');
    fputcsv($log, ['sku', 'product', 'status_before', 'status_after', 'result', 'reason']);
    $toDisable = [];
    $summary = [];
    foreach ($map as $oldId => $m) {
        $status = $productRows[$oldId]['forsale'];
        $reason = '';
        if (isset($targets[$oldId])) {
            $result = 'skipped';
            $reason = 'Is also a new SKU in the swap list';
        } elseif (isset($inRecurring[$oldId]) || isset($inOrders[$oldId])) {
            $result = 'skipped';
            $reason = trim((isset($inRecurring[$oldId]) ? 'Still on recurring order ' . implode(', ', array_keys($inRecurring[$oldId])) . '. ' : '')
                . (isset($inOrders[$oldId]) ? 'Still on delivery order ' . implode(', ', array_keys($inOrders[$oldId])) . '.' : ''));
        } elseif ($status == 'N') {
            $result = 'already_disabled';
        } else {
            $result = 'disabled';
            $toDisable[] = $oldId;
        }
        $summary[$result] = ($summary[$result] ?? 0) + 1;
        fputcsv($log, [$productRows[$oldId]['productcode'], trim($productRows[$oldId]['product']), $status,
            $result == 'disabled' ? 'N' : $status, $result, $reason]);
        if ($result == 'skipped') {
            echo "Skipped " . $productLabel($oldId) . ": $reason\n";
        }
    }
    fclose($log);

    if ($toDisable && !$dryRun) {
        db_query_builder()
            ->array2update('products', ['forsale' => 'N'])
            ->andWhereIn('productid', $toDisable)
            ->execute();
        \Products::invalidateCategoryProductsCache();
    }
    echo "Source products: " . json_encode($summary) . ($dryRun ? " (dry run, nothing changed)" : "") . "\nLog: $logFile\n";
    exit;
}

// Entities: ['C', orderid, login] / ['R', route_id, login, recurring id]
$entities = [];
foreach (func_query(
    "SELECT DISTINCT o.orderid, o.login FROM $sql_tbl[orders] o
     INNER JOIN $sql_tbl[order_details] od ON od.orderid = o.orderid
     WHERE o.date >= " . intval($fromDate) . " AND od.productid IN ($oldIds)
     ORDER BY o.orderid"
) ?: [] as $o) {
    $entities[] = ['C', $o['orderid'], $o['login']];
}
foreach (func_query("SELECT id, login, route_id, recurring_order FROM $sql_tbl[recurring_orders] ORDER BY id") as $r) {
    $data = unserialize($r['recurring_order']);
    foreach ($data['products'] ?? [] as $p) {
        if (isset($map[$p['productid']])) {
            $entities[] = ['R', $r['route_id'], $r['login'], $r['id']];
            break;
        }
    }
}
if ($only) {
    $entities = array_values(array_filter($entities, function ($e) use ($only) {
        return in_array($e[0] . ':' . ($e[0] == 'C' ? $e[1] : $e[3]), $only);
    }));
}

echo "From " . date('Y-m-d', $fromDate) . ", swap pairs: " . count($map) . ", orders to process: " . count($entities) . ($dryRun ? " (dry run)" : "") . "\n";

// Saving a recurring order drops products that are not for sale (N/B) or deleted.
// They are already hidden and not synced, so that is accepted; just note it in the log.
$blockers = [];
foreach ($entities as $e) {
    if ($e[0] != 'R') {
        continue;
    }
    $data = unserialize(func_query_first_cell("SELECT recurring_order FROM $sql_tbl[recurring_orders] WHERE id=" . intval($e[3])));
    foreach ($data['products'] ?? [] as $p) {
        $forsale = $productRows[$p['productid']]['forsale'] ?? 'deleted';
        if (!isset($map[$p['productid']]) && !in_array($forsale, $okStatuses)) {
            $blockers[$e[3]][] = 'Dropped hidden ' . $productLabel($p['productid']) . ' (' . $forsaleLabel[$forsale] . ')';
        }
    }
}
if ($blockers) {
    echo "Recurring orders that will lose a hidden N/B/deleted product on save: " . count($blockers) . "\n";
}


$log = fopen($logFile, 'w');
fputcsv($log, ['type', 'orderid / recurring_id', 'login', 'order_date', 'cartid', 'old_sku', 'new_sku', 'amount',
    'old_option', 'new_option_id', 'line_price', 'old_sku_price', 'new_sku_price', 'set_price', 'result', 'note']);

$manualFile = preg_replace('/\.csv$/i', '', $logFile) . '_manual.csv';
$manual = fopen($manualFile, 'w');
fputcsv($manual, ['customer', 'login', 'order', 'delivery_date', 'current_product', 'flavor', 'qty', 'switch_to', 'reason']);

$priceEq = function ($a, $b) {
    return abs((float)$a - (float)$b) < 0.005;
};

$summary = [];
$i = 0;
foreach ($entities as $e) {
    $i++;
    $id = $e[0] == 'C' ? $e[1] : $e[3];
    $login = $e[2];
    try {
        $order = $e[0] == 'C' ? new \CurrentOrder($e[1], true) : new \RecurringOrder($login, $e[1], true);
        $totalBefore = $order->get('total');
        $priceDate = $e[0] == 'R' ? time() : $order->getOrderDate();
        $orderDate = $e[0] == 'R' ? '' : date('Y-m-d', $order->getDate());
        $memb = $membership[$login] ?? '';

        $products = $order->getProducts(false);
        $rows = [];
        $swapped = [];
        foreach ($products as $key => $product) {
            if (!isset($map[$product['productid']])) {
                continue;
            }
            $oldId = $product['productid'];
            $newId = $map[$oldId]['new'];
            $amount = max(1, (float)$product['amount']);
            $oldOptId = (int)($product['options']['advanced_option_id'] ?? 0);
            $oldOptName = $oldOptId ? ($optionName[$oldOptId] ?? "#$oldOptId") : '';
            $newForsale = $productRows[$newId]['forsale'];

            $row = [
                $e[0] == 'C' ? 'order' : 'recurring', $id, $login, $orderDate, $product['cartid'],
                $productRows[$oldId]['productcode'], $productRows[$newId]['productcode'], $product['amount'],
                $oldOptName, '', $product['price'], '', '', $map[$oldId]['set_price'], '', '',
            ];

            // New SKU must be for sale, otherwise the line drops from the recurring order / stops syncing
            if (!in_array($newForsale, $okStatuses)) {
                $row[14] = 'skipped_new_sku';
                $row[15] = $productLabel($newId) . ' ' . $forsaleLabel[$newForsale];
                $rows[] = $row;
                continue;
            }

            // Flavor: find the option with the same name on the new product
            $newOptId = 0;
            if ($oldOptId) {
                $newOptId = (int)($optionByName[$newId][strtolower(trim($oldOptName))] ?? 0);
                if (!$newOptId) {
                    $row[14] = 'skipped_option';
                    $row[15] = "Flavor '$oldOptName' not found on " . $productLabel($newId);
                    $rows[] = $row;
                    continue;
                }
                $row[9] = $newOptId;
            } elseif (!empty($optionByName[$newId])) {
                $row[15] = 'Old line has no option, new product has options';
            }

            // Price: old SKU price must equal new SKU price, and the line must be at that price
            $oldPrice = \Products::getPrice($productRows[$oldId], $amount, $login, $memb, $priceDate, $oldOptId);
            $newPrice = \Products::getPrice($productRows[$newId], $amount, $login, $memb, $priceDate, $newOptId);
            $row[11] = $oldPrice;
            $row[12] = $newPrice;
            if (!$priceEq($oldPrice, $newPrice) || !$priceEq($product['price'], $newPrice)) {
                $row[14] = 'skipped_price';
                $row[15] = ($priceEq($oldPrice, $newPrice)
                        ? "Current price {$product['price']} differs from new price $newPrice"
                        : "Price changes from $oldPrice to $newPrice")
                    . ($map[$oldId]['set_price'] !== '' ? " (Set Price {$map[$oldId]['set_price']})" : '');
                $rows[] = $row;
                continue;
            }

            $products[$key]['productid'] = $newId;
            $products[$key]['options']['advanced_option_id'] = $newOptId;
            $products[$key]['options']['use_fixed_price'] = '';
            $products[$key]['options']['existing_order'] = '';
            $products[$key]['options']['recalculate'] = 'Y';
            $swapped[$product['cartid']] = true;
            $row[14] = 'swapped';
            if ($e[0] == 'R' && isset($blockers[$id])) {
                $row[15] = trim($row[15] . ' ' . implode('; ', $blockers[$id]));
            }
            $rows[] = $row;
        }

        if ($swapped && !$dryRun) {
            $order->setProducts($products, true);
            $order->calculate_and_save();

            // Post-check: the swapped lines must keep their price
            $after = [];
            foreach ($order->getProducts(false) as $p) {
                $after[$p['cartid']] = $p;
            }
            // Delivery orders must keep every other line (e.g. hidden N/B products)
            if ($e[0] == 'C') {
                foreach ($products as $p) {
                    if (!isset($after[$p['cartid']])) {
                        $rows[] = ['order', $id, $login, $orderDate, $p['cartid'], $productRows[$p['productid']]['productcode'] ?? $p['productid'],
                            '', $p['amount'], '', '', $p['price'], '', '', '', 'error_line_dropped', $productLabel($p['productid']) . ' was removed on save'];
                    }
                }
            }
            foreach ($rows as $k => $row) {
                if ($row[14] != 'swapped') {
                    continue;
                }
                $p = $after[$row[4]] ?? null;
                if (!$p) {
                    $rows[$k][14] = 'error_line_missing';
                } elseif (!$priceEq($p['price'], $row[10])) {
                    $rows[$k][14] = 'swapped_price_changed';
                    $rows[$k][15] = trim($row[15] . " Price after save {$p['price']}");
                }
            }
        }

        foreach ($rows as $row) {
            fputcsv($log, $row);
            $summary[$row[14]] = ($summary[$row[14]] ?? 0) + 1;
            if (strpos($row[14], 'skipped') === 0 || $row[14] == 'error_line_dropped') {
                $oldId = $skuToId[$row[5]] ?? 0;
                fputcsv($manual, [$customerName[$login] ?? '', $login,
                    ($e[0] == 'C' ? 'Delivery order #' : 'Recurring order (route ' . $e[1] . ') #') . $id,
                    $row[3], $productLabel($oldId), $row[8], $row[7],
                    isset($map[$oldId]) ? $productLabel($map[$oldId]['new']) : '', $row[15]]);
            }
        }
        $results = array_count_values(array_column($rows, 14));
        echo "$i. $e[0]:$id " . json_encode($results) . " total $totalBefore -> " . $order->get('total') . "\n";
    } catch (\Throwable $ex) {
        fputcsv($log, [$e[0] == 'C' ? 'order' : 'recurring', $id, $login, '', '', '', '', '', '', '', '', '', '', '', 'error', $ex->getMessage()]);
        fputcsv($manual, [$customerName[$login] ?? '', $login, ($e[0] == 'C' ? 'Delivery order #' : 'Recurring order #') . $id,
            '', '', '', '', '', 'Error: ' . $ex->getMessage()]);
        $summary['error'] = ($summary['error'] ?? 0) + 1;
        echo "$i. $e[0]:$id ERROR " . $ex->getMessage() . "\n";
    }
}
fclose($log);
fclose($manual);
echo "Manual switch list: $manualFile\n";
echo "Done: " . json_encode($summary) . ($dryRun ? " (dry run, nothing saved)" : "") . "\n";
