<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";


/*
|--------------------------------------------------------------------------
| FILTERS
|--------------------------------------------------------------------------
*/

$date_from = trim($_GET["date_from"] ?? "");
$date_to = trim($_GET["date_to"] ?? "");
$product_id = (int)($_GET["product_id"] ?? 0);
$movement_type = trim($_GET["movement_type"] ?? "");


/*
|--------------------------------------------------------------------------
| PRODUCT LIST
|--------------------------------------------------------------------------
*/

$productStmt = $pdo->query(
    "SELECT
        id,
        product_name,
        sku
     FROM products
     ORDER BY product_name ASC"
);

$products = $productStmt->fetchAll();


/*
|--------------------------------------------------------------------------
| MOVEMENT TYPES
|--------------------------------------------------------------------------
*/

$movementTypes = [
    "IN" => "Stock In",
    "OUT" => "Stock Out",
    "ADJUSTMENT" => "Stock Adjustment",
    "DAMAGED" => "Damaged Goods",
    "EXPIRED" => "Expired Goods",
    "LOST" => "Lost Goods",
    "CUSTOMER_RETURN" => "Customer Return",
    "SUPPLIER_RETURN" => "Supplier Return",
    "OPENING_STOCK" => "Opening Stock",
    "STOCK_COUNT" => "Stock Count",
    "RECONCILIATION" => "Stock Reconciliation"
];


/*
|--------------------------------------------------------------------------
| DATE CONDITIONS
|--------------------------------------------------------------------------
*/

$movementWhere = "WHERE 1 = 1";

$movementParams = [];

if ($date_from !== "") {

    $movementWhere .= " AND DATE(sm.created_at) >= :date_from";

    $movementParams[":date_from"] = $date_from;
}

if ($date_to !== "") {

    $movementWhere .= " AND DATE(sm.created_at) <= :date_to";

    $movementParams[":date_to"] = $date_to;
}

if ($product_id > 0) {

    $movementWhere .= " AND sm.product_id = :product_id";

    $movementParams[":product_id"] = $product_id;
}

if ($movement_type !== "" && isset($movementTypes[$movement_type])) {

    $movementWhere .= " AND sm.movement_type = :movement_type";

    $movementParams[":movement_type"] = $movement_type;
}


/*
|--------------------------------------------------------------------------
| MOVEMENT SUMMARY
|--------------------------------------------------------------------------
*/

$summarySql = "
    SELECT
        COUNT(*) AS total_movements,

        COALESCE(
            SUM(
                CASE
                    WHEN sm.movement_type = 'IN'
                    THEN sm.quantity
                    ELSE 0
                END
            ),
            0
        ) AS stock_in,

        COALESCE(
            SUM(
                CASE
                    WHEN sm.movement_type = 'OUT'
                    THEN sm.quantity
                    ELSE 0
                END
            ),
            0
        ) AS stock_out,

        COALESCE(
            SUM(
                CASE
                    WHEN sm.movement_type = 'ADJUSTMENT'
                    THEN sm.quantity
                    ELSE 0
                END
            ),
            0
        ) AS adjustments,

        COALESCE(
            SUM(
                CASE
                    WHEN sm.movement_type = 'DAMAGED'
                    THEN sm.quantity
                    ELSE 0
                END
            ),
            0
        ) AS damaged,

        COALESCE(
            SUM(
                CASE
                    WHEN sm.movement_type = 'EXPIRED'
                    THEN sm.quantity
                    ELSE 0
                END
            ),
            0
        ) AS expired,

        COALESCE(
            SUM(
                CASE
                    WHEN sm.movement_type = 'LOST'
                    THEN sm.quantity
                    ELSE 0
                END
            ),
            0
        ) AS lost,

        COALESCE(
            SUM(
                CASE
                    WHEN sm.movement_type = 'CUSTOMER_RETURN'
                    THEN sm.quantity
                    ELSE 0
                END
            ),
            0
        ) AS customer_returns,

        COALESCE(
            SUM(
                CASE
                    WHEN sm.movement_type = 'SUPPLIER_RETURN'
                    THEN sm.quantity
                    ELSE 0
                END
            ),
            0
        ) AS supplier_returns,

        COALESCE(
            SUM(
                CASE
                    WHEN sm.movement_type = 'OPENING_STOCK'
                    THEN sm.quantity
                    ELSE 0
                END
            ),
            0
        ) AS opening_stock,

        COALESCE(
            SUM(
                CASE
                    WHEN sm.movement_type = 'STOCK_COUNT'
                    THEN sm.quantity
                    ELSE 0
                END
            ),
            0
        ) AS stock_count,

        COALESCE(
            SUM(
                CASE
                    WHEN sm.movement_type = 'RECONCILIATION'
                    THEN sm.quantity
                    ELSE 0
                END
            ),
            0
        ) AS reconciliation

    FROM stock_movements sm

    $movementWhere
";

$summaryStmt = $pdo->prepare($summarySql);

$summaryStmt->execute($movementParams);

$summary = $summaryStmt->fetch();


/*
|--------------------------------------------------------------------------
| CURRENT STOCK SUMMARY
|--------------------------------------------------------------------------
*/

$currentStock = (float)$pdo->query(
    "SELECT
        COALESCE(SUM(current_stock), 0)
     FROM products
     WHERE status = 'active'"
)->fetchColumn();


$totalProducts = (int)$pdo->query(
    "SELECT COUNT(*)
     FROM products
     WHERE status = 'active'"
)->fetchColumn();


$lowStockProducts = (int)$pdo->query(
    "SELECT COUNT(*)
     FROM products
     WHERE status = 'active'
     AND current_stock > 0
     AND current_stock <= minimum_stock"
)->fetchColumn();


$outOfStockProducts = (int)$pdo->query(
    "SELECT COUNT(*)
     FROM products
     WHERE status = 'active'
     AND current_stock <= 0"
)->fetchColumn();


/*
|--------------------------------------------------------------------------
| EXPIRY SUMMARY
|--------------------------------------------------------------------------
*/

$expiredBatches = (int)$pdo->query(
    "SELECT COUNT(*)
     FROM product_expiry
     WHERE quantity > 0
     AND expiry_date < CURDATE()"
)->fetchColumn();


$expiringSoonBatches = (int)$pdo->query(
    "SELECT COUNT(*)
     FROM product_expiry
     WHERE quantity > 0
     AND expiry_date >= CURDATE()
     AND expiry_date <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)"
)->fetchColumn();


/*
|--------------------------------------------------------------------------
| PRODUCT STOCK REPORT
|--------------------------------------------------------------------------
*/

$productStockStmt = $pdo->query(
    "SELECT
        p.id,
        p.product_name,
        p.sku,
        p.unit,
        p.current_stock,
        p.minimum_stock

     FROM products p

     WHERE p.status = 'active'

     ORDER BY p.product_name ASC"
);

$productStock = $productStockStmt->fetchAll();


/*
|--------------------------------------------------------------------------
| MOVEMENT REPORT
|--------------------------------------------------------------------------
*/

$movementSql = "
    SELECT
        sm.created_at,
        sm.reference_number,
        p.product_name,
        p.sku,
        sm.movement_type,
        sm.quantity,
        sm.stock_before,
        sm.stock_after,
        sm.reason,
        u.full_name

    FROM stock_movements sm

    INNER JOIN products p
        ON sm.product_id = p.id

    INNER JOIN users u
        ON sm.created_by = u.id

    $movementWhere

    ORDER BY sm.id DESC
";

$movementStmt = $pdo->prepare($movementSql);

$movementStmt->execute($movementParams);

$movements = $movementStmt->fetchAll();


/*
|--------------------------------------------------------------------------
| MOVEMENT LABEL
|--------------------------------------------------------------------------
*/

function movementLabel($type)
{
    $labels = [
        "IN" => "Stock In",
        "OUT" => "Stock Out",
        "ADJUSTMENT" => "Stock Adjustment",
        "DAMAGED" => "Damaged Goods",
        "EXPIRED" => "Expired Goods",
        "LOST" => "Lost Goods",
        "CUSTOMER_RETURN" => "Customer Return",
        "SUPPLIER_RETURN" => "Supplier Return",
        "OPENING_STOCK" => "Opening Stock",
        "STOCK_COUNT" => "Stock Count",
        "RECONCILIATION" => "Stock Reconciliation"
    ];

    return $labels[$type] ?? $type;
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

    <title>Stock Reports</title>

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
            max-width: 1500px;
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
        | FILTERS
        |--------------------------------------------------------------------------
        */

        .filter-section {
            background: white;
            padding: 25px;
            border-radius: 8px;
            margin-bottom: 25px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
        }

        .filter-section h2 {
            margin-top: 0;
        }

        .filter-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 15px;
        }

        .form-group {
            display: flex;
            flex-direction: column;
        }

        .form-group label {
            margin-bottom: 7px;
            font-weight: bold;
            font-size: 14px;
        }

        .form-group input,
        .form-group select {
            padding: 10px;
            border: 1px solid #ccc;
            border-radius: 5px;
            font-size: 14px;
        }

        .filter-actions {
            margin-top: 18px;
            display: flex;
            gap: 10px;
        }

        .btn {
            display: inline-block;
            padding: 10px 18px;
            border-radius: 5px;
            border: none;
            cursor: pointer;
            text-decoration: none;
            font-size: 14px;
        }

        .btn-search {
            background: #222;
            color: white;
        }

        .btn-reset {
            background: #e9ecef;
            color: #222;
        }

        .btn-print {
            background: #198754;
            color: white;
        }

        /*
        |--------------------------------------------------------------------------
        | SUMMARY CARDS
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
            padding: 20px;
            border-radius: 8px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
        }

        .stat-card h3 {
            margin: 0 0 10px;
            font-size: 14px;
            color: #666;
        }

        .stat-card .number {
            font-size: 26px;
            font-weight: bold;
        }

        /*
        |--------------------------------------------------------------------------
        | REPORT SECTIONS
        |--------------------------------------------------------------------------
        */

        .section {
            background: white;
            padding: 25px;
            border-radius: 8px;
            margin-bottom: 25px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
        }

        .section-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 15px;
        }

        .section-header h2 {
            margin: 0;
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
        }

        th {
            background: #f7f7f7;
        }

        .status-good {
            font-weight: bold;
        }

        .status-low {
            font-weight: bold;
        }

        .status-out {
            font-weight: bold;
        }

        .movement-in {
            font-weight: bold;
        }

        .movement-out {
            font-weight: bold;
        }

        .no-records {
            text-align: center;
            padding: 25px;
            color: #666;
        }

        /*
        |--------------------------------------------------------------------------
        | PRINT
        |--------------------------------------------------------------------------
        */

        @media print {

            body {
                background: white;
            }

            .filter-section,
            .back-btn,
            .btn-print {
                display: none;
            }

            .container {
                width: 100%;
                max-width: none;
                margin: 0;
            }

            .section,
            .stat-card {
                box-shadow: none;
                border: 1px solid #ddd;
            }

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

            .filter-grid {
                grid-template-columns: repeat(2, 1fr);
            }

        }

        @media (max-width: 600px) {

            .stats {
                grid-template-columns: 1fr;
            }

            .filter-grid {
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

            <h1>Stock Reports</h1>

            <p>
                View inventory movement, stock status and expiry reports.
            </p>

        </div>

        <a
            href="index.php"
            class="back-btn"
        >
            Back to Stock Management
        </a>

    </div>


    <!-- FILTERS -->

    <div class="filter-section">

        <h2>Report Filters</h2>

        <form method="GET">

            <div class="filter-grid">


                <!-- DATE FROM -->

                <div class="form-group">

                    <label for="date_from">
                        Date From
                    </label>

                    <input
                        type="date"
                        id="date_from"
                        name="date_from"
                        value="<?= htmlspecialchars($date_from) ?>"
                    >

                </div>


                <!-- DATE TO -->

                <div class="form-group">

                    <label for="date_to">
                        Date To
                    </label>

                    <input
                        type="date"
                        id="date_to"
                        name="date_to"
                        value="<?= htmlspecialchars($date_to) ?>"
                    >

                </div>


                <!-- PRODUCT -->

                <div class="form-group">

                    <label for="product_id">
                        Product
                    </label>

                    <select
                        id="product_id"
                        name="product_id"
                    >

                        <option value="">
                            All Products
                        </option>

                        <?php foreach ($products as $product): ?>

                            <option
                                value="<?= (int)$product["id"] ?>"
                                <?= $product_id === (int)$product["id"] ? "selected" : "" ?>
                            >
                                <?= htmlspecialchars(
                                    $product["product_name"]
                                ) ?>
                                -
                                <?= htmlspecialchars(
                                    $product["sku"]
                                ) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>


                <!-- MOVEMENT -->

                <div class="form-group">

                    <label for="movement_type">
                        Movement Type
                    </label>

                    <select
                        id="movement_type"
                        name="movement_type"
                    >

                        <option value="">
                            All Movement Types
                        </option>

                        <?php foreach ($movementTypes as $key => $label): ?>

                            <option
                                value="<?= htmlspecialchars($key) ?>"
                                <?= $movement_type === $key ? "selected" : "" ?>
                            >
                                <?= htmlspecialchars($label) ?>
                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>

            </div>


            <div class="filter-actions">

                <button
                    type="submit"
                    class="btn btn-search"
                >
                    Generate Report
                </button>

                <a
                    href="stock_reports.php"
                    class="btn btn-reset"
                >
                    Reset
                </a>

                <button
                    type="button"
                    class="btn btn-print"
                    onclick="window.print()"
                >
                    Print Report
                </button>

            </div>

        </form>

    </div>


    <!-- MOVEMENT SUMMARY -->

    <div class="section">

        <div class="section-header">

            <h2>Stock Movement Summary</h2>

        </div>

        <div class="stats">

            <div class="stat-card">

                <h3>Total Movements</h3>

                <div class="number">
                    <?= number_format(
                        (int)$summary["total_movements"]
                    ) ?>
                </div>

            </div>


            <div class="stat-card">

                <h3>Stock In</h3>

                <div class="number">
                    <?= number_format(
                        (float)$summary["stock_in"],
                        2
                    ) ?>
                </div>

            </div>


            <div class="stat-card">

                <h3>Stock Out</h3>

                <div class="number">
                    <?= number_format(
                        (float)$summary["stock_out"],
                        2
                    ) ?>
                </div>

            </div>


            <div class="stat-card">

                <h3>Adjustments</h3>

                <div class="number">
                    <?= number_format(
                        (float)$summary["adjustments"],
                        2
                    ) ?>
                </div>

            </div>


            <div class="stat-card">

                <h3>Damaged Goods</h3>

                <div class="number">
                    <?= number_format(
                        (float)$summary["damaged"],
                        2
                    ) ?>
                </div>

            </div>


            <div class="stat-card">

                <h3>Expired Goods</h3>

                <div class="number">
                    <?= number_format(
                        (float)$summary["expired"],
                        2
                    ) ?>
                </div>

            </div>


            <div class="stat-card">

                <h3>Lost Goods</h3>

                <div class="number">
                    <?= number_format(
                        (float)$summary["lost"],
                        2
                    ) ?>
                </div>

            </div>


            <div class="stat-card">

                <h3>Customer Returns</h3>

                <div class="number">
                    <?= number_format(
                        (float)$summary["customer_returns"],
                        2
                    ) ?>
                </div>

            </div>


            <div class="stat-card">

                <h3>Supplier Returns</h3>

                <div class="number">
                    <?= number_format(
                        (float)$summary["supplier_returns"],
                        2
                    ) ?>
                </div>

            </div>


            <div class="stat-card">

                <h3>Opening Stock</h3>

                <div class="number">
                    <?= number_format(
                        (float)$summary["opening_stock"],
                        2
                    ) ?>
                </div>

            </div>


            <div class="stat-card">

                <h3>Stock Count</h3>

                <div class="number">
                    <?= number_format(
                        (float)$summary["stock_count"],
                        2
                    ) ?>
                </div>

            </div>


            <div class="stat-card">

                <h3>Reconciliation</h3>

                <div class="number">
                    <?= number_format(
                        (float)$summary["reconciliation"],
                        2
                    ) ?>
                </div>

            </div>

        </div>

    </div>


    <!-- CURRENT STOCK SUMMARY -->

    <div class="section">

        <div class="section-header">

            <h2>Current Stock Summary</h2>

        </div>

        <div class="stats">

            <div class="stat-card">

                <h3>Active Products</h3>

                <div class="number">
                    <?= number_format($totalProducts) ?>
                </div>

            </div>


            <div class="stat-card">

                <h3>Total Current Stock</h3>

                <div class="number">
                    <?= number_format($currentStock, 2) ?>
                </div>

            </div>


            <div class="stat-card">

                <h3>Low Stock Products</h3>

                <div class="number">
                    <?= number_format($lowStockProducts) ?>
                </div>

            </div>


            <div class="stat-card">

                <h3>Out of Stock Products</h3>

                <div class="number">
                    <?= number_format($outOfStockProducts) ?>
                </div>

            </div>

        </div>

    </div>


    <!-- EXPIRY SUMMARY -->

    <div class="section">

        <div class="section-header">

            <h2>Expiry Summary</h2>

        </div>

        <div class="stats">

            <div class="stat-card">

                <h3>Expired Batches</h3>

                <div class="number">
                    <?= number_format($expiredBatches) ?>
                </div>

            </div>


            <div class="stat-card">

                <h3>Expiring Within 30 Days</h3>

                <div class="number">
                    <?= number_format($expiringSoonBatches) ?>
                </div>

            </div>

        </div>

    </div>


    <!-- CURRENT STOCK REPORT -->

    <div class="section">

        <div class="section-header">

            <h2>Current Stock Report</h2>

        </div>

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

                <?php if ($productStock): ?>

                    <?php foreach ($productStock as $product): ?>

                        <?php

                        $current =
                            (float)$product["current_stock"];

                        $minimum =
                            (float)$product["minimum_stock"];

                        if ($current <= 0) {

                            $status = "Out of Stock";
                            $class = "status-out";

                        } elseif ($current <= $minimum) {

                            $status = "Low Stock";
                            $class = "status-low";

                        } else {

                            $status = "In Stock";
                            $class = "status-good";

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

                <?php else: ?>

                    <tr>

                        <td
                            colspan="6"
                            class="no-records"
                        >
                            No products found.
                        </td>

                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>


    <!-- MOVEMENT REPORT -->

    <div class="section">

        <div class="section-header">

            <h2>Stock Movement Report</h2>

        </div>

        <div class="table-wrapper">

            <table>

                <thead>

                    <tr>

                        <th>Date</th>

                        <th>Reference</th>

                        <th>Product</th>

                        <th>SKU</th>

                        <th>Movement</th>

                        <th>Quantity</th>

                        <th>Before</th>

                        <th>After</th>

                        <th>Reason</th>

                        <th>User</th>

                    </tr>

                </thead>

                <tbody>

                <?php if ($movements): ?>

                    <?php foreach ($movements as $row): ?>

                        <tr>

                            <td>
                                <?= htmlspecialchars(
                                    $row["created_at"]
                                ) ?>
                            </td>

                            <td>
                                <?= htmlspecialchars(
                                    $row["reference_number"] ?? ""
                                ) ?>
                            </td>

                            <td>
                                <?= htmlspecialchars(
                                    $row["product_name"]
                                ) ?>
                            </td>

                            <td>
                                <?= htmlspecialchars(
                                    $row["sku"]
                                ) ?>
                            </td>

                            <td>
                                <?= htmlspecialchars(
                                    movementLabel(
                                        $row["movement_type"]
                                    )
                                ) ?>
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
                                    $row["reason"] ?? ""
                                ) ?>
                            </td>

                            <td>
                                <?= htmlspecialchars(
                                    $row["full_name"]
                                ) ?>
                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>

                        <td
                            colspan="10"
                            class="no-records"
                        >
                            No stock movements found for the selected filters.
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