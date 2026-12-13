
<?php
require_once "../auth/check_auth.php";
require_once "../config/database.php";

date_default_timezone_set('Africa/Nairobi');

function h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function money($value): string
{
    return 'KSh ' . number_format((float)$value, 2);
}

/* DATE FILTERS */
$today = date('Y-m-d');
$defaultStart = date('Y-m-01');

$startDate = $_GET['start_date'] ?? $defaultStart;
$endDate = $_GET['end_date'] ?? $today;

if (
    !is_string($startDate) ||
    !is_string($endDate) ||
    !preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) ||
    !preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate) ||
    !checkdate(
        (int)substr($startDate, 5, 2),
        (int)substr($startDate, 8, 2),
        (int)substr($startDate, 0, 4)
    ) ||
    !checkdate(
        (int)substr($endDate, 5, 2),
        (int)substr($endDate, 8, 2),
        (int)substr($endDate, 0, 4)
    ) ||
    $startDate > $endDate
) {
    $startDate = $defaultStart;
    $endDate = $today;
}

$startDateTime = $startDate . ' 00:00:00';
$endDateTime = date('Y-m-d H:i:s', strtotime($endDate . ' +1 day'));

$error = '';

$summary = [
    'sales_count' => 0,
    'gross_sales' => 0,
    'discounts' => 0,
    'tax' => 0,
    'net_sales' => 0,
    'paid' => 0,
    'outstanding' => 0
];

$paymentMethods = [];
$recentSales = [];

$inventory = [
    'products' => 0,
    'units' => 0,
    'low_stock' => 0,
    'out_of_stock' => 0
];

$stockMovements = [];
$creditCustomers = [];
$bestSellingItems = [];
$poorSellingItems = [];

try {
    /* SALES SUMMARY */
    $sql = "
        SELECT
            COUNT(*) AS sales_count,
            COALESCE(SUM(subtotal), 0) AS gross_sales,
            COALESCE(SUM(discount_amount), 0) AS discounts,
            COALESCE(SUM(tax_amount), 0) AS tax,
            COALESCE(SUM(total_amount), 0) AS net_sales,
            COALESCE(SUM(amount_paid), 0) AS paid,
            COALESCE(SUM(balance_due), 0) AS outstanding
        FROM sales
        WHERE sale_status = 'COMPLETED'
          AND sale_date >= :start_date
          AND sale_date < :end_date
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':start_date' => $startDateTime,
        ':end_date' => $endDateTime
    ]);
    $summary = $stmt->fetch(PDO::FETCH_ASSOC) ?: $summary;

    /* PAYMENT METHODS */
    $sql = "
        SELECT
            sp.payment_method,
            COUNT(sp.id) AS payment_count,
            COALESCE(SUM(sp.amount), 0) AS total_amount
        FROM sale_payments sp
        INNER JOIN sales s ON s.id = sp.sale_id
        WHERE s.sale_status = 'COMPLETED'
          AND sp.payment_date >= :start_date
          AND sp.payment_date < :end_date
        GROUP BY sp.payment_method
        ORDER BY total_amount DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':start_date' => $startDateTime,
        ':end_date' => $endDateTime
    ]);
    $paymentMethods = $stmt->fetchAll(PDO::FETCH_ASSOC);

    /* RECENT SALES */
    $sql = "
        SELECT
            s.sale_number,
            s.sale_date,
            s.total_amount,
            s.amount_paid,
            s.balance_due,
            s.payment_status,
            s.sale_status,
            c.full_name AS customer_name,
            u.full_name AS cashier_name
        FROM sales s
        LEFT JOIN customers c ON c.id = s.customer_id
        LEFT JOIN users u ON u.id = s.cashier_id
        WHERE s.sale_date >= :start_date
          AND s.sale_date < :end_date
        ORDER BY s.sale_date DESC, s.id DESC
        LIMIT 100
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':start_date' => $startDateTime,
        ':end_date' => $endDateTime
    ]);
    $recentSales = $stmt->fetchAll(PDO::FETCH_ASSOC);

    /* INVENTORY SUMMARY */
    $sql = "
        SELECT
            COUNT(*) AS products,
            COALESCE(SUM(current_stock), 0) AS units,
            COALESCE(SUM(
                CASE
                    WHEN current_stock > 0
                     AND current_stock <= minimum_stock
                    THEN 1 ELSE 0
                END
            ), 0) AS low_stock,
            COALESCE(SUM(
                CASE
                    WHEN current_stock <= 0
                    THEN 1 ELSE 0
                END
            ), 0) AS out_of_stock
        FROM products
        WHERE status = 'active'
    ";

    $inventory = $pdo->query($sql)->fetch(PDO::FETCH_ASSOC) ?: $inventory;

    /* STOCK MOVEMENT HISTORY */
    $sql = "
        SELECT
            sm.created_at,
            sm.movement_type,
            sm.quantity,
            sm.stock_before,
            sm.stock_after,
            sm.reason,
            sm.reference_number,
            p.product_name,
            p.sku,
            u.full_name AS recorded_by
        FROM stock_movements sm
        INNER JOIN products p ON p.id = sm.product_id
        LEFT JOIN users u ON u.id = sm.created_by
        WHERE sm.created_at >= :start_date
          AND sm.created_at < :end_date
        ORDER BY sm.created_at DESC, sm.id DESC
        LIMIT 100
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':start_date' => $startDateTime,
        ':end_date' => $endDateTime
    ]);
    $stockMovements = $stmt->fetchAll(PDO::FETCH_ASSOC);

    
/* UNPAID CREDIT SALES */
$sql = "
    SELECT
        s.id AS sale_id,
        s.sale_number,
        s.sale_date,
        c.full_name AS customer_name,
        COALESCE(
            NULLIF(si.product_name, ''),
            p.product_name
        ) AS product_name,
        si.quantity,
        si.unit_price,
        s.total_amount AS sale_total,
        s.amount_paid,
        s.balance_due AS amount_unpaid
    FROM sales s
    INNER JOIN customers c ON c.id = s.customer_id
    INNER JOIN sale_items si ON si.sale_id = s.id
    LEFT JOIN products p ON p.id = si.product_id
    WHERE s.balance_due > 0
      AND s.sale_status = 'COMPLETED'
      AND s.sale_date >= :start_date
      AND s.sale_date < :end_date
    ORDER BY s.sale_date DESC, s.id DESC
";

$stmt = $pdo->prepare($sql);
$stmt->execute([
    ':start_date' => $startDateTime,
    ':end_date' => $endDateTime
]);
$creditCustomers = $stmt->fetchAll(PDO::FETCH_ASSOC);


    /*
     * BEST-SELLING ITEMS BY CATEGORY
     * Quantity sold is ranked highest first.
     */
    $sql = "
        SELECT
            COALESCE(c.name, 'Uncategorised') AS category_name,
            p.id AS product_id,
            p.product_name,
            p.sku,
            sold.quantity_sold,
            sold.sales_value
        FROM (
            SELECT
                si.product_id,
                SUM(
                    CASE
                        WHEN si.base_quantity > 0 THEN si.base_quantity
                        ELSE si.quantity
                    END
                ) AS quantity_sold,
                COALESCE(SUM(si.line_total), 0) AS sales_value
            FROM sale_items si
            INNER JOIN sales s ON s.id = si.sale_id
            WHERE s.sale_status = 'COMPLETED'
              AND s.sale_date >= :best_start_date
              AND s.sale_date < :best_end_date
            GROUP BY si.product_id
        ) sold
        INNER JOIN products p ON p.id = sold.product_id
        LEFT JOIN categories c ON c.id = p.category_id
        WHERE sold.quantity_sold > 0
        ORDER BY
            category_name ASC,
            sold.quantity_sold DESC,
            sold.sales_value DESC,
            p.product_name ASC
        LIMIT 100
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':best_start_date' => $startDateTime,
        ':best_end_date' => $endDateTime
    ]);
    $bestSellingItems = $stmt->fetchAll(PDO::FETCH_ASSOC);

    /*
     * POORLY-SELLING ITEMS
     * Includes active products with zero sales.
     */
    $sql = "
        SELECT
            COALESCE(c.name, 'Uncategorised') AS category_name,
            p.product_name,
            p.sku,
            COALESCE(sold.quantity_sold, 0) AS quantity_sold,
            COALESCE(sold.sales_value, 0) AS sales_value
        FROM products p
        LEFT JOIN categories c ON c.id = p.category_id
        LEFT JOIN (
            SELECT
                si.product_id,
                SUM(
                    CASE
                        WHEN si.base_quantity > 0 THEN si.base_quantity
                        ELSE si.quantity
                    END
                ) AS quantity_sold,
                COALESCE(SUM(si.line_total), 0) AS sales_value
            FROM sale_items si
            INNER JOIN sales s ON s.id = si.sale_id
            WHERE s.sale_status = 'COMPLETED'
              AND s.sale_date >= :poor_start_date
              AND s.sale_date < :poor_end_date
            GROUP BY si.product_id
        ) sold ON sold.product_id = p.id
        WHERE p.status = 'active'
        ORDER BY
            quantity_sold ASC,
            sales_value ASC,
            p.product_name ASC
        LIMIT 20
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':poor_start_date' => $startDateTime,
        ':poor_end_date' => $endDateTime
    ]);
    $poorSellingItems = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    
   
    error_log('Reports module error: ' . $e->getMessage());

    $error = 'Database error: ' . $e->getMessage();
}


?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Reports | Inventory Management System</title>

<style>
* {
    box-sizing: border-box;
}

body {
    margin: 0;
    font-family: Arial, sans-serif;
    background: #f4f6f9;
    color: #263445;
}

.container {
    max-width: 1500px;
    margin: auto;
    padding: 24px;
}

.header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 16px;
    flex-wrap: wrap;
    margin-bottom: 22px;
}

.header h1 {
    margin: 0 0 6px;
}

.muted {
    color: #697586;
    font-size: 14px;
}

.filter,
.panel {
    background: white;
    border-radius: 10px;
    padding: 20px;
    margin-bottom: 22px;
    box-shadow: 0 2px 8px rgba(0,0,0,.05);
}

.filter form {
    display: flex;
    gap: 14px;
    align-items: end;
    flex-wrap: wrap;
}

.field {
    display: flex;
    flex-direction: column;
    gap: 7px;
}

input,
button,
.button {
    font: inherit;
    padding: 10px 13px;
    border-radius: 6px;
}

input {
    border: 1px solid #ccd3dc;
}

button,
.button {
    background: #175cd3;
    color: white;
    border: 0;
    cursor: pointer;
    text-decoration: none;
    display: inline-block;
}

.secondary {
    background: #475467;
}

.cards {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 16px;
    margin-bottom: 22px;
}

.card {
    background: white;
    padding: 20px;
    border-radius: 10px;
    box-shadow: 0 2px 8px rgba(0,0,0,.05);
    min-width: 0;
}

.card span {
    display: block;
    color: #697586;
    font-size: 14px;
    margin-bottom: 10px;
}

.card strong {
    font-size: 22px;
    overflow-wrap: anywhere;
}

.grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 22px;
}

.panel h2 {
    margin-top: 0;
    font-size: 19px;
}

.table-wrap {
    overflow-x: auto;
}

table {
    border-collapse: collapse;
    width: 100%;
    font-size: 14px;
}

th,
td {
    padding: 11px 10px;
    text-align: left;
    border-bottom: 1px solid #e7eaf0;
    white-space: nowrap;
}

th {
    background: #f8fafc;
}

.alert {
    padding: 14px;
    border-radius: 7px;
    margin-bottom: 18px;
    background: #fee4e2;
    color: #912018;
}

.badge {
    display: inline-block;
    padding: 4px 8px;
    border-radius: 5px;
    background: #eaecf0;
    font-size: 12px;
}

.category-heading {
    background: #eaf1ff;
    font-weight: bold;
}

@media (max-width: 1000px) {
    .cards {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

@media (max-width: 650px) {
    .container {
        padding: 12px;
    }

    .cards,
    .grid {
        grid-template-columns: 1fr;
    }

    .filter form,
    .field {
        width: 100%;
    }

    .field input,
    .filter button,
    .filter .button {
        width: 100%;
    }
}

@media print {
    .filter,
    .no-print {
        display: none !important;
    }

    body {
        background: white;
    }

    .container {
        max-width: none;
        padding: 0;
    }

    .panel,
    .card {
        box-shadow: none;
        border: 1px solid #ddd;
        break-inside: avoid;
    }
}
</style>
</head>

<body>
<div class="container">

    <div class="header">
        <div>
            <h1>Reports</h1>
            <div class="muted">
                Sales, inventory, stock movements and customer credit
            </div>
        </div>

        <button type="button" class="secondary no-print"
                onclick="window.print()">Print Reports</button>
    </div>

    <?php if ($error !== ''): ?>
        <div class="alert"><?= h($error) ?></div>
    <?php else: ?>

    <section class="filter">
        <form method="get">
            <div class="field">
                <label for="start_date">Start date</label>
                <input type="date" id="start_date" name="start_date"
                       value="<?= h($startDate) ?>" required>
            </div>

            <div class="field">
                <label for="end_date">End date</label>
                <input type="date" id="end_date" name="end_date"
                       value="<?= h($endDate) ?>" required>
            </div>

            <button type="submit">Generate Reports</button>

            <a class="button secondary" href="index.php">This Month</a>
        </form>
    </section>

    <!-- SUMMARY CARDS -->
    <section class="cards">
        <div class="card">
            <span>Completed Sales</span>
            <strong><?= number_format((int)$summary['sales_count']) ?></strong>
        </div>

        <div class="card">
            <span>Net Sales</span>
            <strong><?= money($summary['net_sales']) ?></strong>
        </div>

        <div class="card">
            <span>Discounts</span>
            <strong><?= money($summary['discounts']) ?></strong>
        </div>

        <div class="card">
            <span>Tax Recorded</span>
            <strong><?= money($summary['tax']) ?></strong>
        </div>

        <div class="card">
            <span>Amount Paid on Completed Sales</span>
            <strong><?= money($summary['paid']) ?></strong>
        </div>

        <div class="card">
            <span>Outstanding on Completed Sales</span>
            <strong><?= money($summary['outstanding']) ?></strong>
        </div>

        <div class="card">
            <span>Active Products</span>
            <strong><?= number_format((int)$inventory['products']) ?></strong>
        </div>

        <div class="card">
            <span>Stock Units Recorded</span>
            <strong><?= number_format((float)$inventory['units'], 2) ?></strong>
        </div>

        <div class="card">
            <span>Low-Stock Products</span>
            <strong><?= number_format((int)$inventory['low_stock']) ?></strong>
        </div>

        <div class="card">
            <span>Out-of-Stock Products</span>
            <strong><?= number_format((int)$inventory['out_of_stock']) ?></strong>
        </div>
    </section>

    <!-- BEST-SELLING ITEMS -->
    <section class="panel">
        <h2>Best-Selling Items by Category</h2>
        <p class="muted">
            Products are grouped by category and ranked by quantity sold,
            with sales value used to break ties.
        </p>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Category</th>
                        <th>Product</th>
                        <th>SKU</th>
                        <th>Quantity Sold</th>
                        <th>Sales Value</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$bestSellingItems): ?>
                    <tr>
                        <td colspan="5">
                            No completed item sales found for this period.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php
                    $currentCategory = null;
                    foreach ($bestSellingItems as $item):
                        $category = $item['category_name'];
                        if ($category !== $currentCategory):
                            $currentCategory = $category;
                    ?>
                        <tr class="category-heading">
                            <td colspan="5"><?= h($currentCategory) ?></td>
                        </tr>
                    <?php endif; ?>

                    <tr>
                        <td><?= h($item['category_name']) ?></td>
                        <td><?= h($item['product_name']) ?></td>
                        <td><?= h($item['sku']) ?></td>
                        <td><?= number_format((float)$item['quantity_sold'], 2) ?></td>
                        <td><?= money($item['sales_value']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- POORLY-SELLING ITEMS -->
    <section class="panel">
        <h2>Poorly-Selling Items</h2>
        <p class="muted">
            Active products with the lowest sales first, including products
            that have not sold during the selected period.
        </p>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Category</th>
                        <th>Product</th>
                        <th>SKU</th>
                        <th>Quantity Sold</th>
                        <th>Sales Value</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$poorSellingItems): ?>
                    <tr>
                        <td colspan="5">No active products found.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($poorSellingItems as $item): ?>
                    <tr>
                        <td><?= h($item['category_name']) ?></td>
                        <td><?= h($item['product_name']) ?></td>
                        <td><?= h($item['sku']) ?></td>
                        <td><?= number_format((float)$item['quantity_sold'], 2) ?></td>
                        <td><?= money($item['sales_value']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- PAYMENTS AND CUSTOMER CREDIT -->
    <div class="grid">

        <section class="panel">
            <h2>Payments by Method</h2>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Method</th>
                            <th>Payments</th>
                            <th>Total</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (!$paymentMethods): ?>
                        <tr>
                            <td colspan="3">No payments in this period.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($paymentMethods as $payment): ?>
                        <tr>
                            <td><?= h($payment['payment_method']) ?></td>
                            <td><?= number_format((int)$payment['payment_count']) ?></td>
                            <td><?= money($payment['total_amount']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        

<section class="panel">
    <h2>Unpaid Credit Sales</h2>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Sale Number</th>
                    <th>Customer</th>
                    <th>Item Purchased</th>
                    <th>Quantity</th>
                    <th>Unit Price</th>
                    <th>Sale Total</th>
                    <th>Amount Paid</th>
                    <th>Amount Unpaid</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$creditCustomers): ?>
                    <tr>
                        <td colspan="9">No unpaid credit sales in this period.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($creditCustomers as $sale): ?>
                        <tr>
                            <td><?= h($sale['sale_date']) ?></td>
                            <td><?= h($sale['sale_number']) ?></td>
                            <td><?= h($sale['customer_name']) ?></td>
                            <td><?= h($sale['product_name']) ?></td>
                            <td><?= number_format((float)$sale['quantity'], 2) ?></td>
                            <td><?= money($sale['unit_price']) ?></td>
                            <td><?= money($sale['sale_total']) ?></td>
                            <td><?= money($sale['amount_paid']) ?></td>
                            <td><strong><?= money($sale['amount_unpaid']) ?></strong></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>



    </div>

    <!-- SALES TRANSACTIONS -->
    <section class="panel">
        <h2>Sales Transactions</h2>
        <p class="muted">Up to 100 transactions in the selected date range.</p>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Sale Number</th>
                        <th>Customer</th>
                        <th>Cashier</th>
                        <th>Total</th>
                        <th>Paid</th>
                        <th>Balance</th>
                        <th>Payment Status</th>
                        <th>Sale Status</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$recentSales): ?>
                    <tr>
                        <td colspan="9">No transactions found for this period.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($recentSales as $sale): ?>
                    <tr>
                        <td><?= h($sale['sale_date']) ?></td>
                        <td><?= h($sale['sale_number']) ?></td>
                        <td><?= h($sale['customer_name'] ?: 'Walk-in Customer') ?></td>
                        <td><?= h($sale['cashier_name'] ?: 'Unknown') ?></td>
                        <td><?= money($sale['total_amount']) ?></td>
                        <td><?= money($sale['amount_paid']) ?></td>
                        <td><?= money($sale['balance_due']) ?></td>
                        <td><span class="badge"><?= h($sale['payment_status']) ?></span></td>
                        <td><span class="badge"><?= h($sale['sale_status']) ?></span></td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- STOCK MOVEMENT HISTORY -->
    <section class="panel">
        <h2>Stock Movement History</h2>
        <p class="muted">Up to 100 movements in the selected date range.</p>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Product</th>
                        <th>SKU</th>
                        <th>Movement</th>
                        <th>Quantity</th>
                        <th>Before</th>
                        <th>After</th>
                        <th>Reason</th>
                        <th>Recorded By</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$stockMovements): ?>
                    <tr>
                        <td colspan="9">No stock movements found for this period.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($stockMovements as $movement): ?>
                    <tr>
                        <td><?= h($movement['created_at']) ?></td>
                        <td><?= h($movement['product_name']) ?></td>
                        <td><?= h($movement['sku']) ?></td>
                        <td><?= h($movement['movement_type']) ?></td>
                        <td><?= number_format((float)$movement['quantity'], 2) ?></td>
                        <td><?= number_format((float)$movement['stock_before'], 2) ?></td>
                        <td><?= number_format((float)$movement['stock_after'], 2) ?></td>
                        <td><?= h($movement['reason']) ?></td>
                        <td><?= h($movement['recorded_by'] ?: 'Unknown') ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <?php endif; ?>

    <p class="muted">Inventory Management System — Reports</p>
</div>
</body>
</html>
