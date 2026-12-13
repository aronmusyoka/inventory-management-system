
<?php
require_once "../auth/check_auth.php";
require_once "../config/database.php";

if (strtolower($_SESSION["role"] ?? "") !== "admin") {
    http_response_code(403);
    exit("Access denied. Only administrators can view Profit Analysis.");
}

$today = date("Y-m-d");
$defaultStart = date("Y-m-01");

$startDate = $_GET["start_date"] ?? $defaultStart;
$endDate   = $_GET["end_date"] ?? $today;
$report    = $_GET["report"] ?? "category";
$search    = trim($_GET["search"] ?? "");

$errors = [];
$categoryResults = [];
$productResults = [];
$totalRevenue = 0;
$totalCost = 0;
$grossProfit = 0;
$totalExpenses = 0;
$netProfit = 0;
$itemsSold = 0;
$zeroCostItems = 0;

if (!in_array($report, ["category", "product"], true)) {
    $report = "category";
}

if (
    !preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) ||
    !preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate) ||
    $startDate > $endDate
) {
    $errors[] = "Please select a valid date range.";
    $startDate = $defaultStart;
    $endDate = $today;
}

try {
    /*
     * SALES SUMMARY
     */
    $summarySql = "
        SELECT
            COALESCE(SUM(si.line_total), 0) AS revenue,
            COALESCE(
                SUM(si.base_quantity * si.unit_cost_at_sale), 0
            ) AS cost,
            COALESCE(SUM(si.base_quantity), 0) AS items_sold,
            COALESCE(SUM(
                CASE
                    WHEN si.unit_cost_at_sale <= 0 THEN 1
                    ELSE 0
                END
            ), 0) AS zero_cost_items
        FROM sales s
        INNER JOIN sale_items si ON si.sale_id = s.id
        WHERE s.sale_status = 'COMPLETED'
          AND s.sale_date >= :start_datetime
          AND s.sale_date < :end_datetime
    ";

    $stmt = $pdo->prepare($summarySql);
    $stmt->execute([
        ":start_datetime" => $startDate . " 00:00:00",
        ":end_datetime" => date(
            "Y-m-d 00:00:00",
            strtotime($endDate . " +1 day")
        )
    ]);

    $summary = $stmt->fetch(PDO::FETCH_ASSOC);

    $totalRevenue = (float)($summary["revenue"] ?? 0);
    $totalCost = (float)($summary["cost"] ?? 0);
    $itemsSold = (float)($summary["items_sold"] ?? 0);
    $zeroCostItems = (int)($summary["zero_cost_items"] ?? 0);
    $grossProfit = $totalRevenue - $totalCost;

    /*
     * EXPENSES
     */
    $expenseSql = "
        SELECT COALESCE(SUM(amount), 0)
        FROM expenses
        WHERE expense_date >= :start_date
          AND expense_date <= :end_date
    ";

    $stmt = $pdo->prepare($expenseSql);
    $stmt->execute([
        ":start_date" => $startDate,
        ":end_date" => $endDate
    ]);

    $totalExpenses = (float)$stmt->fetchColumn();
    $netProfit = $grossProfit - $totalExpenses;

    /*
     * CATEGORY PROFIT
     *
     * Important: categories.name is the real column name.
     * LEFT JOIN ensures uncategorised products can still appear.
     */
    $categorySql = "
        SELECT
            COALESCE(c.name, 'Uncategorised') AS category_name,
            COALESCE(SUM(si.line_total), 0) AS total_revenue,
            COALESCE(
                SUM(si.base_quantity * si.unit_cost_at_sale), 0
            ) AS total_cost,
            COALESCE(SUM(si.base_quantity), 0) AS items_sold,
            COALESCE(SUM(
                CASE
                    WHEN si.unit_cost_at_sale <= 0 THEN 1
                    ELSE 0
                END
            ), 0) AS zero_cost_items
        FROM sales s
        INNER JOIN sale_items si ON si.sale_id = s.id
        INNER JOIN products p ON p.id = si.product_id
        LEFT JOIN categories c ON c.id = p.category_id
        WHERE s.sale_status = 'COMPLETED'
          AND s.sale_date >= :start_datetime
          AND s.sale_date < :end_datetime
          AND (
              :search = ''
              OR COALESCE(c.name, 'Uncategorised') LIKE :search_like
          )
        GROUP BY c.id, c.name
        ORDER BY total_revenue DESC
    ";

    $stmt = $pdo->prepare($categorySql);
    $stmt->execute([
        ":start_datetime" => $startDate . " 00:00:00",
        ":end_datetime" => date(
            "Y-m-d 00:00:00",
            strtotime($endDate . " +1 day")
        ),
        ":search" => $search,
        ":search_like" => "%" . $search . "%"
    ]);

    $categoryResults = $stmt->fetchAll(PDO::FETCH_ASSOC);

    /*
     * PRODUCT PROFIT
     */
    $productSql = "
        SELECT
            p.id AS product_id,
            p.product_name,
            p.sku,
            COALESCE(c.name, 'Uncategorised') AS category_name,
            COALESCE(SUM(si.base_quantity), 0) AS items_sold,
            COALESCE(SUM(si.line_total), 0) AS total_revenue,
            COALESCE(
                SUM(si.base_quantity * si.unit_cost_at_sale), 0
            ) AS total_cost,
            COALESCE(
                SUM(si.line_total) -
                SUM(si.base_quantity * si.unit_cost_at_sale), 0
            ) AS gross_profit,
            COALESCE(SUM(
                CASE
                    WHEN si.unit_cost_at_sale <= 0 THEN 1
                    ELSE 0
                END
            ), 0) AS zero_cost_items
        FROM sales s
        INNER JOIN sale_items si ON si.sale_id = s.id
        INNER JOIN products p ON p.id = si.product_id
        LEFT JOIN categories c ON c.id = p.category_id
        WHERE s.sale_status = 'COMPLETED'
          AND s.sale_date >= :start_datetime
          AND s.sale_date < :end_datetime
          AND (
              :search = ''
              OR p.product_name LIKE :search_name
              OR p.sku LIKE :search_sku
              OR COALESCE(c.name, 'Uncategorised') LIKE :search_category
          )
        GROUP BY
            p.id, p.product_name, p.sku, c.id, c.name
        ORDER BY gross_profit DESC
    ";

    $stmt = $pdo->prepare($productSql);
    $stmt->execute([
        ":start_datetime" => $startDate . " 00:00:00",
        ":end_datetime" => date(
            "Y-m-d 00:00:00",
            strtotime($endDate . " +1 day")
        ),
        ":search" => $search,
        ":search_name" => "%" . $search . "%",
        ":search_sku" => "%" . $search . "%",
        ":search_category" => "%" . $search . "%"
    ]);

    $productResults = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    error_log("Profit Analysis error: " . $e->getMessage());
    $errors[] = "A report could not be loaded. Check the database column names and PHP error log.";
}

function money($amount): string
{
    return "KSh " . number_format((float)$amount, 2);
}

function h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Profit Analysis | Inventory Management System</title>

    <style>
        * { box-sizing: border-box; }

        body {
            margin: 0;
            padding: 24px;
            background: #f3f6fb;
            color: #1f2937;
            font-family: Arial, sans-serif;
        }

        .container {
            max-width: 1400px;
            margin: auto;
        }

        .header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 22px;
        }

        h1 { margin: 0 0 8px; }
        h2 { margin-top: 0; }
        .muted { color: #6b7280; }

        .back, .button, .tab {
            display: inline-block;
            padding: 11px 16px;
            border: 0;
            border-radius: 7px;
            text-decoration: none;
            cursor: pointer;
            font-weight: bold;
            font-size: 14px;
        }

        .back, .button-secondary {
            background: #e5e7eb;
            color: #111827;
        }

        .button, .tab.active {
            background: #2563eb;
            color: white;
        }

        .filters, .panel, .summary-card {
            background: white;
            border-radius: 12px;
            padding: 20px;
            box-shadow: 0 2px 8px rgba(0,0,0,.05);
            margin-bottom: 20px;
        }

        .filter-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(150px, 1fr));
            gap: 15px;
            align-items: end;
        }

        label {
            display: block;
            margin-bottom: 7px;
            font-weight: bold;
            font-size: 13px;
        }

        input {
            width: 100%;
            padding: 11px;
            border: 1px solid #d1d5db;
            border-radius: 7px;
        }

        .summary-grid {
            display: grid;
            grid-template-columns: repeat(5, minmax(150px, 1fr));
            gap: 15px;
            margin-bottom: 22px;
        }

        .summary-card { margin: 0; }
        .summary-card .label { color: #6b7280; font-size: 13px; }
        .summary-card .value {
            font-size: 21px;
            font-weight: bold;
            margin-top: 10px;
            overflow-wrap: anywhere;
        }

        .positive { color: #15803d; }
        .negative { color: #b91c1c; }

        .message {
            padding: 13px 16px;
            border-radius: 8px;
            margin-bottom: 15px;
        }

        .error {
            background: #fee2e2;
            color: #991b1b;
        }

        .warning {
            background: #fff7ed;
            color: #9a3412;
            padding: 14px;
            border-radius: 8px;
            margin-bottom: 18px;
        }

        .tabs {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 18px;
        }

        .tab {
            background: #e5e7eb;
            color: #374151;
        }

        .table-wrap { overflow-x: auto; }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 850px;
        }

        th, td {
            text-align: left;
            padding: 13px 12px;
            border-bottom: 1px solid #e5e7eb;
        }

        th {
            background: #f9fafb;
            font-size: 12px;
            text-transform: uppercase;
            color: #4b5563;
        }

        td.number, th.number { text-align: right; }
        .empty { text-align: center; padding: 30px; color: #6b7280; }

        @media (max-width: 1000px) {
            .summary-grid { grid-template-columns: repeat(2, 1fr); }
            .filter-grid { grid-template-columns: repeat(2, 1fr); }
        }

        @media (max-width: 600px) {
            body { padding: 12px; }
            .summary-grid, .filter-grid { grid-template-columns: 1fr; }
            .summary-card .value { font-size: 19px; }
        }
    </style>
</head>
<body>
<div class="container">

    <div class="header">
        <div>
            <h1>Profit Analysis</h1>
            <p class="muted">Review sales revenue, product costs, category profit and business expenses.</p>
        </div>

        <a class="back" href="../dashboard/index.php">← Back to Dashboard</a>
    </div>

    <?php foreach ($errors as $error): ?>
        <div class="message error"><?= h($error) ?></div>
    <?php endforeach; ?>

    <div class="filters">
        <form method="GET" action="index.php">
            <div class="filter-grid">
                <div>
                    <label for="start_date">Start Date</label>
                    <input type="date" id="start_date" name="start_date"
                           value="<?= h($startDate) ?>" required>
                </div>

                <div>
                    <label for="end_date">End Date</label>
                    <input type="date" id="end_date" name="end_date"
                           value="<?= h($endDate) ?>" required>
                </div>

                <div>
                    <label for="search">Search Category or Product</label>
                    <input type="text" id="search" name="search"
                           value="<?= h($search) ?>"
                           placeholder="Enter name or SKU">
                </div>

                <div>
                    <input type="hidden" name="report" value="<?= h($report) ?>">
                    <button class="button" type="submit">Apply Filters</button>
                    <a class="back" href="index.php">Reset</a>
                </div>
            </div>
        </form>
    </div>

    <div class="summary-grid">
        <div class="summary-card">
            <div class="label">Sales Revenue</div>
            <div class="value"><?= money($totalRevenue) ?></div>
        </div>

        <div class="summary-card">
            <div class="label">Cost of Goods Sold</div>
            <div class="value"><?= money($totalCost) ?></div>
        </div>

        <div class="summary-card">
            <div class="label">Gross Profit</div>
            <div class="value <?= $grossProfit < 0 ? 'negative' : 'positive' ?>">
                <?= money($grossProfit) ?>
            </div>
        </div>

        <div class="summary-card">
            <div class="label">Business Expenses</div>
            <div class="value"><?= money($totalExpenses) ?></div>
        </div>

        <div class="summary-card">
            <div class="label">Estimated Net Profit</div>
            <div class="value <?= $netProfit < 0 ? 'negative' : 'positive' ?>">
                <?= money($netProfit) ?>
            </div>
        </div>
    </div>

    <div class="panel">
        <p class="muted">
            Period: <?= h($startDate) ?> to <?= h($endDate) ?> |
            Quantity sold: <?= number_format($itemsSold, 2) ?>
        </p>

        <?php if ($zeroCostItems > 0): ?>
            <div class="warning">
                <strong>Cost warning:</strong>
                <?= number_format($zeroCostItems) ?> sale-item records have a zero or missing saved cost.
                Profit figures may therefore be overstated until those historical costs are corrected.
            </div>
        <?php endif; ?>

        <div class="tabs">
            <a class="tab <?= $report === 'category' ? 'active' : '' ?>"
               href="?report=category&amp;start_date=<?= h($startDate) ?>&amp;end_date=<?= h($endDate) ?>&amp;search=<?= urlencode($search) ?>">
                Category Profit
            </a>

            <a class="tab <?= $report === 'product' ? 'active' : '' ?>"
               href="?report=product&amp;start_date=<?= h($startDate) ?>&amp;end_date=<?= h($endDate) ?>&amp;search=<?= urlencode($search) ?>">
                Product Profit
            </a>
        </div>

        <?php if ($report === "category"): ?>

            <h2>Profit by Category</h2>

            <div class="table-wrap">
                <table>
                    <thead>
                    <tr>
                        <th>Category</th>
                        <th class="number">Revenue (KSh)</th>
                        <th class="number">Cost (KSh)</th>
                        <th class="number">Gross Profit (KSh)</th>
                        <th class="number">Quantity Sold</th>
                        <th class="number">Zero-Cost Lines</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($categoryResults)): ?>
                        <tr>
                            <td colspan="6" class="empty">
                                No category sales found for the selected dates.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($categoryResults as $row): ?>
                            <?php
                            $rowProfit = (float)$row["total_revenue"]
                                       - (float)$row["total_cost"];
                            ?>
                            <tr>
                                <td><?= h($row["category_name"]) ?></td>
                                <td class="number"><?= number_format((float)$row["total_revenue"], 2) ?></td>
                                <td class="number"><?= number_format((float)$row["total_cost"], 2) ?></td>
                                <td class="number <?= $rowProfit < 0 ? 'negative' : 'positive' ?>">
                                    <?= number_format($rowProfit, 2) ?>
                                </td>
                                <td class="number"><?= number_format((float)$row["items_sold"], 2) ?></td>
                                <td class="number"><?= number_format((int)$row["zero_cost_items"]) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>

        <?php else: ?>

            <h2>Profit by Product</h2>

            <div class="table-wrap">
                <table>
                    <thead>
                    <tr>
                        <th>Product</th>
                        <th>SKU</th>
                        <th>Category</th>
                        <th class="number">Quantity Sold</th>
                        <th class="number">Revenue (KSh)</th>
                        <th class="number">Cost (KSh)</th>
                        <th class="number">Gross Profit (KSh)</th>
                        <th class="number">Zero-Cost Lines</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($productResults)): ?>
                        <tr>
                            <td colspan="8" class="empty">
                                No product sales found for the selected dates.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($productResults as $row): ?>
                            <tr>
                                <td><?= h($row["product_name"]) ?></td>
                                <td><?= h($row["sku"]) ?></td>
                                <td><?= h($row["category_name"]) ?></td>
                                <td class="number"><?= number_format((float)$row["items_sold"], 2) ?></td>
                                <td class="number"><?= number_format((float)$row["total_revenue"], 2) ?></td>
                                <td class="number"><?= number_format((float)$row["total_cost"], 2) ?></td>
                                <td class="number <?= (float)$row["gross_profit"] < 0 ? 'negative' : 'positive' ?>">
                                    <?= number_format((float)$row["gross_profit"], 2) ?>
                                </td>
                                <td class="number"><?= number_format((int)$row["zero_cost_items"]) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>

        <?php endif; ?>
    </div>

    <p class="muted">
        Gross profit = sales revenue minus saved cost of goods sold.
        Estimated net profit = gross profit minus recorded expenses.
        This report includes completed sales only.
    </p>

</div>
</body>
</html>
