<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";


/*
|--------------------------------------------------------------------------
| Load Low Stock Products
|--------------------------------------------------------------------------
|
| Low Stock:
| current_stock > 0 AND current_stock <= minimum_stock
|
| Out of Stock:
| current_stock <= 0
|
*/

$stmt = $pdo->query("
      SELECT
        id,
        product_name,
        sku,
        current_stock,
        minimum_stock,
        unit
    FROM products
    WHERE status = 'active'
      AND current_stock <= CASE
          WHEN minimum_stock > 0 THEN minimum_stock
          ELSE COALESCE(
              (
                  SELECT low_stock_threshold
                  FROM system_settings
                  ORDER BY id ASC
                  LIMIT 1
              ),
              5
          )
      END
    ORDER BY
        current_stock ASC,
        product_name ASC
");

    
$products = $stmt->fetchAll(PDO::FETCH_ASSOC);


/*
|--------------------------------------------------------------------------
| Separate Low Stock and Out of Stock
|--------------------------------------------------------------------------
*/


$outOfStock = [];
$lowStock = [];

// Read the saved low-stock alert preference.
$stmtSettings = $pdo->query("
    SELECT low_stock_alerts
    FROM system_settings
    ORDER BY id ASC
    LIMIT 1
");

$lowStockAlertsEnabled = (int)$stmtSettings->fetchColumn() === 1;

foreach ($products as $product) {
    if ((float)$product["current_stock"] <= 0) {
        // Always show products that are out of stock.
        $outOfStock[] = $product;
    } elseif ($lowStockAlertsEnabled) {
        // Show low-stock warnings only when enabled.
        $lowStock[] = $product;
    }
}


/*
|--------------------------------------------------------------------------
| Totals
|--------------------------------------------------------------------------
*/

$outOfStockCount = count($outOfStock);
$lowStockCount = count($lowStock);
$totalAlerts = $outOfStockCount + $lowStockCount;

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Low Stock</title>


    <style>

        * {
            box-sizing: border-box;
        }


        body {
            margin: 0;
            padding: 0;
            font-family: Arial, sans-serif;
            background: #f4f6f9;
            color: #222;
        }


        .container {
            width: 100%;
            max-width: 1200px;
            margin: 30px auto;
            padding: 20px;
        }


        .back-link {
            display: inline-block;
            margin-bottom: 20px;
            color: #007bff;
            text-decoration: none;
        }


        .back-link:hover {
            text-decoration: underline;
        }


        .page-header {
            background: #ffffff;
            padding: 25px;
            border-radius: 10px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.08);
            margin-bottom: 20px;
        }


        .page-header h1 {
            margin: 0 0 8px;
        }


        .page-header p {
            margin: 0;
            color: #666;
        }


        .summary {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 15px;
            margin-bottom: 20px;
        }


        .summary-card {
            background: #ffffff;
            padding: 20px;
            border-radius: 10px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.08);
        }


        .summary-title {
            color: #666;
            font-size: 14px;
            margin-bottom: 8px;
        }


        .summary-number {
            font-size: 28px;
            font-weight: bold;
        }


        .summary-danger {
            color: #dc3545;
        }


        .summary-warning {
            color: #f0ad4e;
        }


        .summary-total {
            color: #007bff;
        }


        .section {
            background: #ffffff;
            border-radius: 10px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.08);
            margin-bottom: 20px;
            overflow: hidden;
        }


        .section-header {
            padding: 18px 20px;
            border-bottom: 1px solid #eee;
        }


        .section-header h2 {
            margin: 0;
            font-size: 19px;
        }


        .section-header p {
            margin: 6px 0 0;
            color: #777;
            font-size: 14px;
        }


        .table-container {
            width: 100%;
            overflow-x: auto;
        }


        table {
            width: 100%;
            border-collapse: collapse;
        }


        th,
        td {
            padding: 13px 15px;
            text-align: left;
            border-bottom: 1px solid #eee;
        }


        th {
            background: #f8f9fa;
            font-size: 13px;
            color: #555;
        }


        td {
            font-size: 14px;
        }


        tbody tr:hover {
            background: #fafafa;
        }


        .badge {
            display: inline-block;
            padding: 5px 10px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
        }


        .badge-danger {
            background: #f8d7da;
            color: #721c24;
        }


        .badge-warning {
            background: #fff3cd;
            color: #856404;
        }


        .stock-number {
            font-weight: bold;
        }


        .needed {
            font-weight: bold;
        }


        .empty {
            padding: 30px;
            text-align: center;
            color: #666;
        }


        .empty-icon {
            font-size: 35px;
            margin-bottom: 10px;
        }


        @media (max-width: 700px) {

            .container {
                padding: 10px;
                margin: 20px auto;
            }


            .summary {
                grid-template-columns: 1fr;
            }


            .page-header {
                padding: 20px;
            }

        }

    </style>

</head>


<body>


<div class="container">


    <a href="index.php" class="back-link">
        ← Back to Stock Management
    </a>


    <!-- Page Header -->

    <div class="page-header">

        <h1>
            Low Stock
        </h1>

        <p>
            Products that have reached or fallen below their minimum stock level.
        </p>

    </div>


    <!-- Summary -->

    <div class="summary">


        <div class="summary-card">

            <div class="summary-title">
                Total Stock Alerts
            </div>

            <div class="summary-number summary-total">
                <?= $totalAlerts ?>
            </div>

        </div>


        <div class="summary-card">

            <div class="summary-title">
                Out of Stock
            </div>

            <div class="summary-number summary-danger">
                <?= $outOfStockCount ?>
            </div>

        </div>


        <div class="summary-card">

            <div class="summary-title">
                Low Stock
            </div>

            <div class="summary-number summary-warning">
                <?= $lowStockCount ?>
            </div>

        </div>


    </div>


    <!-- Out of Stock -->

    <div class="section">


        <div class="section-header">

            <h2>
                Out of Stock
            </h2>

            <p>
                Products with zero stock available.
            </p>

        </div>


        <?php if (empty($outOfStock)): ?>

            <div class="empty">

                <div class="empty-icon">
                    ✓
                </div>

                No products are currently out of stock.

            </div>

        <?php else: ?>


            <div class="table-container">

                <table>

                    <thead>

                        <tr>

                            <th>
                                Product
                            </th>

                            <th>
                                SKU
                            </th>

                            <th>
                                Current Stock
                            </th>

                            <th>
                                Minimum Stock
                            </th>

                            <th>
                                Reorder Needed
                            </th>

                            <th>
                                Status
                            </th>

                        </tr>

                    </thead>


                    <tbody>

                    <?php foreach ($outOfStock as $product): ?>

                        <?php

                        $currentStock =
                            (int)$product["current_stock"];

                        $minimumStock =
                            (int)$product["minimum_stock"];

                        $needed =
                            max(
                                0,
                                $minimumStock - $currentStock
                            );

                        ?>

                        <tr>

                            <td>
                                <?= htmlspecialchars(
                                    $product["product_name"]
                                ) ?>
                            </td>


                            <td>
                                <?= htmlspecialchars(
                                    $product["sku"]
                                ) ?>
                            </td>


                            <td>

                                <span class="stock-number">
                                    <?= $currentStock ?>
                                </span>

                                <?= htmlspecialchars(
                                    $product["unit"]
                                ) ?>

                            </td>


                            <td>

                                <?= $minimumStock ?>

                                <?= htmlspecialchars(
                                    $product["unit"]
                                ) ?>

                            </td>


                            <td>

                                <span class="needed">
                                    <?= $needed ?>
                                </span>

                                <?= htmlspecialchars(
                                    $product["unit"]
                                ) ?>

                            </td>


                            <td>

                                <span class="badge badge-danger">
                                    OUT OF STOCK
                                </span>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                    </tbody>

                </table>

            </div>


        <?php endif; ?>


    </div>


    <!-- Low Stock -->

    <div class="section">


        <div class="section-header">

            <h2>
                Low Stock
            </h2>

            <p>
                Products that have stock remaining but are at or below the minimum level.
            </p>

        </div>


        <?php if (empty($lowStock)): ?>

            <div class="empty">

                <div class="empty-icon">
                    ✓
                </div>

                No products are currently below the minimum stock level.

            </div>

        <?php else: ?>


            <div class="table-container">

                <table>

                    <thead>

                        <tr>

                            <th>
                                Product
                            </th>

                            <th>
                                SKU
                            </th>

                            <th>
                                Current Stock
                            </th>

                            <th>
                                Minimum Stock
                            </th>

                            <th>
                                Reorder Needed
                            </th>

                            <th>
                                Status
                            </th>

                        </tr>

                    </thead>


                    <tbody>

                    <?php foreach ($lowStock as $product): ?>

                        <?php

                        $currentStock =
                            (int)$product["current_stock"];

                        $minimumStock =
                            (int)$product["minimum_stock"];

                        $needed =
                            max(
                                0,
                                $minimumStock - $currentStock
                            );

                        ?>

                        <tr>

                            <td>
                                <?= htmlspecialchars(
                                    $product["product_name"]
                                ) ?>
                            </td>


                            <td>
                                <?= htmlspecialchars(
                                    $product["sku"]
                                ) ?>
                            </td>


                            <td>

                                <span class="stock-number">
                                    <?= $currentStock ?>
                                </span>

                                <?= htmlspecialchars(
                                    $product["unit"]
                                ) ?>

                            </td>


                            <td>

                                <?= $minimumStock ?>

                                <?= htmlspecialchars(
                                    $product["unit"]
                                ) ?>

                            </td>


                            <td>

                                <span class="needed">
                                    <?= $needed ?>
                                </span>

                                <?= htmlspecialchars(
                                    $product["unit"]
                                ) ?>

                            </td>


                            <td>

                                <span class="badge badge-warning">
                                    LOW STOCK
                                </span>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                    </tbody>

                </table>

            </div>


        <?php endif; ?>


    </div>


</div>


</body>

</html>