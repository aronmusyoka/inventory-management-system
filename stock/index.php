```php
<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";

$isAdmin = ($_SESSION["role"] ?? "") === "admin";


/*
|--------------------------------------------------------------------------
| DASHBOARD STATISTICS
|--------------------------------------------------------------------------
*/

/*
| Active products
*/

$total_products = (int)$pdo->query(
    "SELECT COUNT(*)
     FROM products
     WHERE status = 'active'"
)->fetchColumn();


/*
| Total product stock
*/

$total_stock = (float)$pdo->query(
    "SELECT COALESCE(SUM(current_stock), 0)
     FROM products
     WHERE status = 'active'"
)->fetchColumn();


/*
| Low stock
*/

$low_stock = (int)$pdo->query(
    "SELECT COUNT(*)
     FROM products
     WHERE status = 'active'
     AND current_stock > 0
     AND current_stock <= minimum_stock"
)->fetchColumn();


/*
| Out of stock
*/

$out_of_stock = (int)$pdo->query(
    "SELECT COUNT(*)
     FROM products
     WHERE status = 'active'
     AND current_stock <= 0"
)->fetchColumn();


/*
|--------------------------------------------------------------------------
| BATCH STATISTICS
|--------------------------------------------------------------------------
*/

/*
| Active batches containing stock
*/

$active_batches = (int)$pdo->query(
    "SELECT COUNT(*)
     FROM product_expiry
     WHERE quantity > 0
     AND status = 'ACTIVE'
     AND (
         expiry_date IS NULL
         OR expiry_date >= CURDATE()
     )"
)->fetchColumn();


/*
| Expiring within 30 days
*/

$expiringSoonCount = (int)$pdo->query(
    "SELECT COUNT(*)
     FROM product_expiry
     WHERE quantity > 0
     AND expiry_date IS NOT NULL
     AND expiry_date >= CURDATE()
     AND expiry_date <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)"
)->fetchColumn();


/*
| Expired batches containing stock
*/

$expiredCount = (int)$pdo->query(
    "SELECT COUNT(*)
     FROM product_expiry
     WHERE quantity > 0
     AND expiry_date IS NOT NULL
     AND expiry_date < CURDATE()"
)->fetchColumn();


/*
| Total quantity currently sitting in expired batches
*/

$expired_stock_quantity = (float)$pdo->query(
    "SELECT COALESCE(SUM(quantity), 0)
     FROM product_expiry
     WHERE quantity > 0
     AND expiry_date IS NOT NULL
     AND expiry_date < CURDATE()"
)->fetchColumn();


/*
|--------------------------------------------------------------------------
| BATCH / PRODUCT STOCK RECONCILIATION CHECK
|--------------------------------------------------------------------------
|
| Product current_stock should equal the total quantity of its batches.
|
| This is READ-ONLY.
| It does not change any stock.
|
*/

$stockMismatchCount = (int)$pdo->query(
    "SELECT COUNT(*)
     FROM (
         SELECT
             p.id,
             p.current_stock,
             COALESCE(SUM(pe.quantity), 0) AS batch_stock

         FROM products p

         LEFT JOIN product_expiry pe
             ON pe.product_id = p.id

         WHERE p.status = 'active'

         GROUP BY
             p.id,
             p.current_stock

         HAVING
             ABS(
                 p.current_stock
                 -
                 COALESCE(SUM(pe.quantity), 0)
             ) > 0.001
     ) AS mismatches"
)->fetchColumn();


/*
|--------------------------------------------------------------------------
| TOTAL BATCH QUANTITY
|--------------------------------------------------------------------------
*/

$total_batch_stock = (float)$pdo->query(
    "SELECT COALESCE(SUM(quantity), 0)
     FROM product_expiry
     WHERE quantity > 0"
)->fetchColumn();


/*
|--------------------------------------------------------------------------
| RECENT STOCK MOVEMENTS
|--------------------------------------------------------------------------
*/

$history = $pdo->query(
    "SELECT
        sm.id,
        sm.movement_type,
        sm.quantity,
        sm.stock_before,
        sm.stock_after,
        sm.reason,
        sm.reference_number,
        sm.created_at,

        p.product_name,
        p.sku,

        pe.batch_number,

        u.full_name

     FROM stock_movements sm

     INNER JOIN products p
        ON sm.product_id = p.id

     LEFT JOIN product_expiry pe
        ON sm.batch_id = pe.id

     INNER JOIN users u
        ON sm.created_by = u.id

     ORDER BY sm.id DESC

     LIMIT 20"
)->fetchAll();


/*
|--------------------------------------------------------------------------
| CURRENT STOCK
|--------------------------------------------------------------------------
*/

$products = $pdo->query(
    "SELECT
        id,
        sku,
        product_name,
        unit,
        current_stock,
        minimum_stock

     FROM products

     WHERE status = 'active'

     ORDER BY product_name ASC"
)->fetchAll();


/*
|--------------------------------------------------------------------------
| MOVEMENT LABEL
|--------------------------------------------------------------------------
*/

function movementLabel($type)
{
    $labels = [
        "IN"              => "Stock In",
        "OUT"             => "Stock Out",
        "ADJUSTMENT"      => "Stock Adjustment",
        "DAMAGED"         => "Damaged Goods",
        "EXPIRED"         => "Expired Goods",
        "LOST"            => "Lost Goods",
        "CUSTOMER_RETURN" => "Customer Return",
        "SUPPLIER_RETURN" => "Supplier Return",
        "OPENING_STOCK"   => "Opening Stock",
        "STOCK_COUNT"     => "Stock Count",
        "RECONCILIATION"  => "Stock Reconciliation"
    ];

    return $labels[$type] ?? $type;
}


/*
|--------------------------------------------------------------------------
| MOVEMENT CLASS
|--------------------------------------------------------------------------
*/

function movementClass($type)
{
    $classes = [
        "IN"              => "movement-in",
        "OUT"             => "movement-out",
        "ADJUSTMENT"      => "movement-adjustment",
        "DAMAGED"         => "movement-danger",
        "EXPIRED"         => "movement-danger",
        "LOST"            => "movement-danger",
        "CUSTOMER_RETURN" => "movement-return",
        "SUPPLIER_RETURN" => "movement-return",
        "OPENING_STOCK"   => "movement-opening",
        "STOCK_COUNT"     => "movement-count",
        "RECONCILIATION"  => "movement-reconciliation"
    ];

    return $classes[$type] ?? "";
}

?>

<!DOCTYPE html>

<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Stock Management</title>


    <style>

        * {
            box-sizing: border-box;
        }


        body {
            margin: 0;
            font-family: Arial, Helvetica, sans-serif;
            background: #f4f6f8;
            color: #222;
        }


        .container {
            width: 95%;
            max-width: 1600px;
            margin: 30px auto;
        }


        /*
        |--------------------------------------------------------------------------
        | HEADER
        |--------------------------------------------------------------------------
        */

        .header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 25px;
        }


        .header h1 {
            margin: 0;
        }


        .header p {
            margin-top: 8px;
            color: #666;
        }


        .back-btn {
            text-decoration: none;
            background: #222;
            color: white;
            padding: 10px 18px;
            border-radius: 5px;
        }


        /*
        |--------------------------------------------------------------------------
        | STAT CARDS
        |--------------------------------------------------------------------------
        */

        .stats {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 18px;
            margin-bottom: 25px;
        }


        .stat-card {
            background: white;
            padding: 22px;
            border-radius: 8px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
        }


        .stat-card h3 {
            margin: 0 0 10px;
            font-size: 14px;
            color: #666;
        }


        .stat-card .number {
            font-size: 28px;
            font-weight: bold;
        }


        .stat-card p {
            margin: 8px 0 0;
            color: #666;
            font-size: 13px;
        }


        .stat-card.alert .number {
            color: #b02a37;
        }


        .stat-card.warning .number {
            color: #856404;
        }


        .stat-card.success .number {
            color: #155724;
        }


        /*
        |--------------------------------------------------------------------------
        | STOCK SYNC PANEL
        |--------------------------------------------------------------------------
        */

        .sync-panel {
            background: white;
            padding: 20px 25px;
            border-radius: 8px;
            margin-bottom: 25px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
        }


        .sync-panel h2 {
            margin-top: 0;
        }


        .sync-status {
            display: inline-block;
            padding: 8px 14px;
            border-radius: 20px;
            font-weight: bold;
            font-size: 13px;
        }


        .sync-ok {
            background: #d4edda;
            color: #155724;
        }


        .sync-warning {
            background: #fff3cd;
            color: #856404;
        }


        .sync-details {
            margin-top: 12px;
            color: #666;
            font-size: 14px;
        }


        /*
        |--------------------------------------------------------------------------
        | MODULE BUTTONS
        |--------------------------------------------------------------------------
        */

        .module-section {
            background: white;
            padding: 25px;
            border-radius: 8px;
            margin-bottom: 25px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
        }


        .module-section h2 {
            margin-top: 0;
        }


        .module-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 12px;
        }


        .module-button {
            display: block;
            text-decoration: none;
            background: #f1f3f5;
            color: #222;
            padding: 15px;
            border-radius: 6px;
            font-weight: bold;
            text-align: center;
        }


        .module-button:hover {
            background: #e4e7ea;
        }


        /*
        |--------------------------------------------------------------------------
        | TABLE SECTIONS
        |--------------------------------------------------------------------------
        */

        .section {
            background: white;
            padding: 25px;
            border-radius: 8px;
            margin-bottom: 25px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
        }


        .section h2 {
            margin-top: 0;
        }


        .table-wrapper {
            overflow-x: auto;
        }


        table {
            width: 100%;
            border-collapse: collapse;
        }


        th,
        td {
            padding: 12px;
            border-bottom: 1px solid #eee;
            text-align: left;
            vertical-align: top;
        }


        th {
            background: #f7f7f7;
            white-space: nowrap;
        }


        .low-stock {
            font-weight: bold;
            color: #856404;
        }


        .out-stock {
            font-weight: bold;
            color: #721c24;
        }


        .in-stock {
            color: #155724;
            font-weight: bold;
        }


        /*
        |--------------------------------------------------------------------------
        | MOVEMENT BADGES
        |--------------------------------------------------------------------------
        */

        .movement-badge {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: bold;
            white-space: nowrap;
        }


        .movement-in {
            background: #d4edda;
            color: #155724;
        }


        .movement-out {
            background: #f8d7da;
            color: #721c24;
        }


        .movement-adjustment {
            background: #fff3cd;
            color: #856404;
        }


        .movement-danger {
            background: #f5c6cb;
            color: #721c24;
        }


        .movement-return {
            background: #d1ecf1;
            color: #0c5460;
        }


        .movement-opening {
            background: #e2e3e5;
            color: #383d41;
        }


        .movement-count {
            background: #cce5ff;
            color: #004085;
        }


        .movement-reconciliation {
            background: #d6d8db;
            color: #343a40;
        }


        .batch {
            font-weight: bold;
            white-space: nowrap;
        }


        .reference {
            font-weight: bold;
            white-space: nowrap;
        }


        .empty-message {
            text-align: center;
            padding: 25px;
            color: #666;
        }


        /*
        |--------------------------------------------------------------------------
        | RESPONSIVE
        |--------------------------------------------------------------------------
        */

        @media (max-width: 1100px) {

            .stats {
                grid-template-columns: repeat(2, 1fr);
            }


            .module-grid {
                grid-template-columns: repeat(2, 1fr);
            }

        }


        @media (max-width: 600px) {

            .stats {
                grid-template-columns: 1fr;
            }


            .module-grid {
                grid-template-columns: 1fr;
            }


            .header {
                flex-direction: column;
                align-items: flex-start;
                gap: 15px;
            }

        }

    </style>

</head>


<body>


<div class="container">


    <!-- HEADER -->

    <div class="header">

        <div>

            <h1>Stock Management</h1>

            <p>
                Manage and monitor your inventory stock.
            </p>

        </div>


        <a
            href="../dashboard/index.php"
            class="back-btn"
        >
            Dashboard
        </a>

    </div>


    <!-- STATISTICS -->

    <div class="stats">


        <div class="stat-card">

            <h3>Active Products</h3>

            <div class="number">
                <?= number_format($total_products) ?>
            </div>

            <p>
                Products currently active
            </p>

        </div>


        <div class="stat-card">

            <h3>Total Stock</h3>

            <div class="number">
                <?= number_format($total_stock, 2) ?>
            </div>

            <p>
                Total product stock
            </p>

        </div>


        <div class="stat-card warning">

            <h3>Low Stock</h3>

            <div class="number">
                <?= number_format($low_stock) ?>
            </div>

            <p>
                Products at or below minimum
            </p>

        </div>


        <div class="stat-card alert">

            <h3>Out of Stock</h3>

            <div class="number">
                <?= number_format($out_of_stock) ?>
            </div>

            <p>
                Products with zero stock
            </p>

        </div>


        <div class="stat-card success">

            <h3>Active Batches</h3>

            <div class="number">
                <?= number_format($active_batches) ?>
            </div>

            <p>
                Batches currently holding usable stock
            </p>

        </div>


        <div class="stat-card warning">

            <h3>Expiring Soon</h3>

            <div class="number">
                <?= number_format($expiringSoonCount) ?>
            </div>

            <p>
                Batches expiring within 30 days
            </p>

        </div>


        <div class="stat-card alert">

            <h3>Expired Batches</h3>

            <div class="number">
                <?= number_format($expiredCount) ?>
            </div>

            <p>
                <?= number_format(
                    $expired_stock_quantity,
                    2
                ) ?>
                units still recorded
            </p>

        </div>


        <div class="stat-card">

            <h3>Total Batch Stock</h3>

            <div class="number">
                <?= number_format(
                    $total_batch_stock,
                    2
                ) ?>
            </div>

            <p>
                Quantity recorded across batches
            </p>

        </div>

    </div>


    <!-- STOCK SYNCHRONIZATION -->

    <div class="sync-panel">

        <h2>Inventory Synchronization</h2>


        <?php if ($stockMismatchCount === 0): ?>

            <span class="sync-status sync-ok">
                ✓ Stock Synchronized
            </span>


            <div class="sync-details">

                Product stock totals currently match
                the quantities recorded in their batches.

            </div>


        <?php else: ?>

            <span class="sync-status sync-warning">
                ⚠ <?= number_format($stockMismatchCount) ?>
                Product(s) Need Reconciliation
            </span>


            <div class="sync-details">

                Some product totals do not match the
                sum of their batch quantities.

                <?php if ($isAdmin): ?>

                    <br><br>

                    <a href="stock_reconciliation.php">
                        Open Stock Reconciliation
                    </a>

                <?php endif; ?>

            </div>

        <?php endif; ?>

    </div>


    <!-- STOCK OPERATIONS -->

    <div class="module-section">

        <h2>Stock Operations</h2>


        <div class="module-grid">


            <?php if ($isAdmin): ?>


                <a
                    href="stock_in.php"
                    class="module-button"
                >
                    Stock In
                </a>


                <a
                    href="stock_out.php"
                    class="module-button"
                >
                    Stock Out
                </a>


                <a
                    href="stock_adjustment.php"
                    class="module-button"
                >
                    Stock Adjustment
                </a>


                <a
                    href="damaged_goods.php"
                    class="module-button"
                >
                    Damaged Goods
                </a>


                <a
                    href="expired_goods.php"
                    class="module-button"
                >
                    Expired Goods
                </a>


                <a
                    href="lost_goods.php"
                    class="module-button"
                >
                    Lost Goods
                </a>


                <a
                    href="customer_return.php"
                    class="module-button"
                >
                    Customer Returns
                </a>


                <a
                    href="supplier_return.php"
                    class="module-button"
                >
                    Supplier Returns
                </a>


                <a
                    href="opening_stock.php"
                    class="module-button"
                >
                    Opening Stock
                </a>


                <a
                    href="stock_count.php"
                    class="module-button"
                >
                    Stock Count
                </a>


                <a
                    href="stock_reconciliation.php"
                    class="module-button"
                >
                    Stock Reconciliation
                </a>


            <?php endif; ?>


            <a
                href="low_stock.php"
                class="module-button"
            >
                Low Stock
            </a>


            <a
                href="out_of_stock.php"
                class="module-button"
            >
                Out of Stock
            </a>


            <a
                href="expiry_tracking.php"
                class="module-button"
            >
                Expiry Tracking
            </a>


            <a
                href="stock_history.php"
                class="module-button"
            >
                Stock History
            </a>


            <a
                href="stock_reports.php"
                class="module-button"
            >
                Stock Reports
            </a>

        </div>

    </div>


    <!-- CURRENT STOCK -->

    <div class="section">

        <h2>Current Stock</h2>


        <div class="table-wrapper">

            <table>

                <thead>

                    <tr>

                        <th>SKU</th>

                        <th>Product</th>

                        <th>Unit</th>

                        <th>Current Stock</th>

                        <th>Minimum Stock</th>

                        <th>Status</th>

                    </tr>

                </thead>


                <tbody>


                <?php foreach ($products as $product): ?>


                    <?php

                    $current =
                        (float)$product["current_stock"];

                    $minimum =
                        (float)$product["minimum_stock"];


                    if ($current <= 0) {

                        $status = "Out of Stock";
                        $class = "out-stock";

                    } elseif ($current <= $minimum) {

                        $status = "Low Stock";
                        $class = "low-stock";

                    } else {

                        $status = "In Stock";
                        $class = "in-stock";

                    }

                    ?>


                    <tr>


                        <td>

                            <?= htmlspecialchars(
                                $product["sku"]
                            ) ?>

                        </td>


                        <td>

                            <?= htmlspecialchars(
                                $product["product_name"]
                            ) ?>

                        </td>


                        <td>

                            <?= htmlspecialchars(
                                $product["unit"]
                            ) ?>

                        </td>


                        <td>

                            <?= number_format(
                                $current,
                                2
                            ) ?>

                        </td>


                        <td>

                            <?= number_format(
                                $minimum,
                                2
                            ) ?>

                        </td>


                        <td class="<?= $class ?>">

                            <?= $status ?>

                        </td>

                    </tr>


                <?php endforeach; ?>


                <?php if (!$products): ?>


                    <tr>

                        <td
                            colspan="6"
                            class="empty-message"
                        >

                            No active products found.

                        </td>

                    </tr>


                <?php endif; ?>


                </tbody>

            </table>

        </div>

    </div>


    <!-- RECENT STOCK HISTORY -->

    <div class="section">

        <h2>Recent Stock History</h2>


        <div class="table-wrapper">

            <table>

                <thead>

                    <tr>

                        <th>Date</th>

                        <th>Reference</th>

                        <th>Product</th>

                        <th>Batch</th>

                        <th>Type</th>

                        <th>Quantity</th>

                        <th>Before</th>

                        <th>After</th>

                        <th>User</th>

                    </tr>

                </thead>


                <tbody>


                <?php foreach ($history as $row): ?>


                    <tr>


                        <td>

                            <?= htmlspecialchars(
                                $row["created_at"]
                            ) ?>

                        </td>


                        <td class="reference">

                            <?= htmlspecialchars(
                                $row["reference_number"] ?? ""
                            ) ?>

                        </td>


                        <td>

                            <?= htmlspecialchars(
                                $row["product_name"]
                            ) ?>

                            <br>

                            <small>

                                <?= htmlspecialchars(
                                    $row["sku"]
                                ) ?>

                            </small>

                        </td>


                        <td class="batch">

                            <?php if (!empty($row["batch_number"])): ?>

                                <?= htmlspecialchars(
                                    $row["batch_number"]
                                ) ?>

                            <?php else: ?>

                                <span style="color:#999;">
                                    No batch
                                </span>

                            <?php endif; ?>

                        </td>


                        <td>

                            <span
                                class="movement-badge <?= htmlspecialchars(
                                    movementClass(
                                        $row["movement_type"]
                                    )
                                ) ?>"
                            >

                                <?= htmlspecialchars(
                                    movementLabel(
                                        $row["movement_type"]
                                    )
                                ) ?>

                            </span>

                        </td>


                        <td>

                            <?= number_format(
                                (float)$row["quantity"],
                                2
                            ) ?>

                        </td>


                        <td>

                            <?= number_format(
                                (float)$row["stock_before"],
                                2
                            ) ?>

                        </td>


                        <td>

                            <?= number_format(
                                (float)$row["stock_after"],
                                2
                            ) ?>

                        </td>


                        <td>

                            <?= htmlspecialchars(
                                $row["full_name"]
                            ) ?>

                        </td>

                    </tr>


                <?php endforeach; ?>


                <?php if (!$history): ?>


                    <tr>

                        <td
                            colspan="9"
                            class="empty-message"
                        >

                            No stock movements recorded yet.

                        </td>

                    </tr>


                <?php endif; ?>


                </tbody>

            </table>

        </div>

    </div>


</div>

</body>

</html>
```
