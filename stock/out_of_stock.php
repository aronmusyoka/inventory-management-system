<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";

/*
|--------------------------------------------------------------------------
| Get Out of Stock Products
|--------------------------------------------------------------------------
| Out of stock means current_stock is 0 or less.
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
    AND current_stock <= 0
    ORDER BY product_name ASC
");

$products = $stmt->fetchAll(PDO::FETCH_ASSOC);

$totalOutOfStock = count($products);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Out of Stock</title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, sans-serif;
            background: #f4f6f9;
            color: #333;
        }

        .container {
            width: 95%;
            max-width: 1200px;
            margin: 30px auto;
        }

        .header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 25px;
            gap: 15px;
        }

        .header h1 {
            margin: 0;
            font-size: 28px;
        }

        .back-button {
            text-decoration: none;
            background: #343a40;
            color: white;
            padding: 10px 16px;
            border-radius: 6px;
        }

        .back-button:hover {
            background: #23272b;
        }

        .summary-card {
            background: white;
            padding: 20px;
            border-radius: 8px;
            margin-bottom: 25px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.08);
        }

        .summary-card h2 {
            margin: 0 0 8px;
            font-size: 18px;
        }

        .summary-number {
            font-size: 32px;
            font-weight: bold;
            color: #dc3545;
        }

        .table-container {
            background: white;
            padding: 20px;
            border-radius: 8px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.08);
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        th,
        td {
            padding: 13px 12px;
            border-bottom: 1px solid #ddd;
            text-align: left;
        }

        th {
            background: #f8f9fa;
            font-weight: bold;
        }

        tr:hover {
            background: #f8f9fa;
        }

        .status {
            display: inline-block;
            padding: 5px 10px;
            border-radius: 15px;
            background: #dc3545;
            color: white;
            font-size: 12px;
            font-weight: bold;
        }

        .empty {
            text-align: center;
            padding: 40px 20px;
            color: #28a745;
            font-size: 18px;
        }

        .reorder {
            font-weight: bold;
            color: #dc3545;
        }

        @media (max-width: 700px) {
            .header {
                flex-direction: column;
                align-items: flex-start;
            }

            .header h1 {
                font-size: 23px;
            }

            th,
            td {
                white-space: nowrap;
            }
        }
    </style>
</head>

<body>

<div class="container">

    <div class="header">
        <h1>Out of Stock</h1>

        <a href="index.php" class="back-button">
            ← Back to Stock Management
        </a>
    </div>

    <div class="summary-card">
        <h2>Total Out of Stock Products</h2>

        <div class="summary-number">
            <?= $totalOutOfStock ?>
        </div>
    </div>

    <div class="table-container">

        <?php if (empty($products)): ?>

            <div class="empty">
                ✓ No products are currently out of stock.
            </div>

        <?php else: ?>

            <table>

                <thead>
                    <tr>
                        <th>#</th>
                        <th>Product</th>
                        <th>SKU</th>
                        <th>Current Stock</th>
                        <th>Minimum Stock</th>
                        <th>Reorder Needed</th>
                        <th>Status</th>
                    </tr>
                </thead>

                <tbody>

                <?php foreach ($products as $index => $product): ?>

                    <?php
                        $currentStock = (int)$product["current_stock"];
                        $minimumStock = (int)$product["minimum_stock"];

                        $reorderNeeded = max(
                            0,
                            $minimumStock - $currentStock
                        );
                    ?>

                    <tr>

                        <td>
                            <?= $index + 1 ?>
                        </td>

                        <td>
                            <?= htmlspecialchars($product["product_name"]) ?>
                        </td>

                        <td>
                            <?= htmlspecialchars($product["sku"]) ?>
                        </td>

                        <td>
                            <?= $currentStock ?>
                            <?= htmlspecialchars($product["unit"]) ?>
                        </td>

                        <td>
                            <?= $minimumStock ?>
                            <?= htmlspecialchars($product["unit"]) ?>
                        </td>

                        <td class="reorder">
                            <?= $reorderNeeded ?>
                            <?= htmlspecialchars($product["unit"]) ?>
                        </td>

                        <td>
                            <span class="status">
                                OUT OF STOCK
                            </span>
                        </td>

                    </tr>

                <?php endforeach; ?>

                </tbody>

            </table>

        <?php endif; ?>

    </div>

</div>

</body>
</html>