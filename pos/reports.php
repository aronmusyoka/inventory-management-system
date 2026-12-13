<?php
require_once "../auth/check_auth.php";
require_once "../config/database.php";

$role = $_SESSION["role"] ?? "";
$userId = (int)($_SESSION["user_id"] ?? 0);

if (!in_array($role, ["admin", "cashier"], true)) {
    http_response_code(403);
    exit("Access denied.");
}

/*
|--------------------------------------------------------------------------
| Initialize report data
|--------------------------------------------------------------------------
*/
$sales = [];
$cashiers = [];
$paymentTotals = [];
$reportError = "";

$summary = [
    "transaction_count" => 0,
    "total_sales"      => 0,
    "total_paid"       => 0,
    "total_balance"    => 0,
    "total_discount"   => 0,
    "total_tax"        => 0,
];

/*
|--------------------------------------------------------------------------
| Helper functions
|--------------------------------------------------------------------------
*/
function reportMoney($value): string
{
    return number_format((float)($value ?? 0), 2);
}

function reportDate($value): string
{
    if (empty($value)) {
        return "-";
    }

    $timestamp = strtotime($value);

    return $timestamp ? date("d M Y, H:i", $timestamp) : "-";
}

function reportStatusClass($status): string
{
    $status = strtoupper((string)$status);

    switch ($status) {
        case "PAID":
            return "paid";

        case "PARTIAL":
        case "PARTIALLY_PAID":
            return "partial";

        case "UNPAID":
            return "unpaid";

        case "VOIDED":
            return "voided";

        default:
            return "neutral";
    }
}

function reportCsvCell($value): string
{
    $value = (string)$value;

    // Protect spreadsheet users from formula injection.
    if (preg_match('/^[\s]*[=+\-@]/', $value)) {
        $value = "'" . $value;
    }

    return $value;
}

/*
|--------------------------------------------------------------------------
| Read and validate filters
|--------------------------------------------------------------------------
*/
$startDate = $_GET["start_date"] ?? date("Y-m-01");
$endDate = $_GET["end_date"] ?? date("Y-m-d");
$status = $_GET["status"] ?? "all";
$cashierFilter = isset($_GET["cashier_id"])
    ? (int)$_GET["cashier_id"]
    : 0;

$validDate = static function ($date): bool {
    if (!is_string($date)) {
        return false;
    }

    $parsed = DateTime::createFromFormat("!Y-m-d", $date);

    return $parsed && $parsed->format("Y-m-d") === $date;
};

if (
    !$validDate($startDate) ||
    !$validDate($endDate) ||
    $startDate > $endDate
) {
    $startDate = date("Y-m-01");
    $endDate = date("Y-m-d");
}

$allowedStatuses = [
    "all",
    "paid",
    "partial",
    "unpaid",
    "voided"
];

if (!in_array($status, $allowedStatuses, true)) {
    $status = "all";
}

/*
|--------------------------------------------------------------------------
| Build sales filters
|--------------------------------------------------------------------------
*/
$where = [
    "s.sale_date >= :start_datetime",
    "s.sale_date < :end_datetime"
];

$params = [
    ":start_datetime" => $startDate . " 00:00:00",
    ":end_datetime"   => date(
        "Y-m-d 00:00:00",
        strtotime($endDate . " +1 day")
    ),
];

/*
 * Cashiers can only see their own sales.
 * Administrators can view all cashiers or filter by one cashier.
 */
if ($role === "cashier") {
    $where[] = "s.cashier_id = :user_id";
    $params[":user_id"] = $userId;
} elseif ($cashierFilter > 0) {
    $where[] = "s.cashier_id = :cashier_id";
    $params[":cashier_id"] = $cashierFilter;
}

if ($status === "voided") {
    $where[] = "s.sale_status = 'VOIDED'";
} else {
    $where[] = "(s.sale_status IS NULL OR s.sale_status <> 'VOIDED')";

    if ($status === "paid") {
        $where[] = "s.payment_status = 'PAID'";
    } elseif ($status === "partial") {
        $where[] = "s.payment_status IN ('PARTIAL', 'PARTIALLY_PAID')";
    } elseif ($status === "unpaid") {
        $where[] = "s.payment_status = 'UNPAID'";
    }
}

$whereSql = implode(" AND ", $where);

/*
|--------------------------------------------------------------------------
| Load report data
|--------------------------------------------------------------------------
*/
try {
    /*
     * Summary cards.
     */
    $summarySql = "
        SELECT
            COUNT(*) AS transaction_count,
            COALESCE(SUM(s.total_amount), 0) AS total_sales,
            COALESCE(SUM(s.amount_paid), 0) AS total_paid,
            COALESCE(SUM(s.balance_due), 0) AS total_balance,
            COALESCE(SUM(s.discount_amount), 0) AS total_discount,
            COALESCE(SUM(s.tax_amount), 0) AS total_tax
        FROM sales s
        WHERE $whereSql
    ";

    $stmt = $pdo->prepare($summarySql);
    $stmt->execute($params);

    $result = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($result) {
        $summary = array_merge($summary, $result);
    }

    /*
     * Detailed sales transactions.
     *
     * customers.full_name is the customer name column.
     */
    $salesSql = "
        SELECT
            s.id,
            s.sale_number,
            s.sale_date,
            s.subtotal,
            s.discount_amount,
            s.tax_amount,
            s.total_amount,
            s.amount_paid,
            s.change_amount,
            s.balance_due,
            s.payment_status,
            s.sale_status,
            u.full_name AS cashier_name,
            u.username AS cashier_username,
            c.full_name AS customer_name
        FROM sales s
        LEFT JOIN users u
            ON u.id = s.cashier_id
        LEFT JOIN customers c
            ON c.id = s.customer_id
        WHERE $whereSql
        ORDER BY s.sale_date DESC, s.id DESC
    ";

    $stmt = $pdo->prepare($salesSql);
    $stmt->execute($params);

    $sales = $stmt->fetchAll(PDO::FETCH_ASSOC);

    /*
     * Cashier dropdown: administrators only.
     */
    if ($role === "admin") {
        $cashierSql = "
            SELECT id, full_name, username
            FROM users
            WHERE role = 'cashier'
            ORDER BY full_name
        ";

        $stmt = $pdo->query($cashierSql);
        $cashiers = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /*
     * Payment method totals for non-voided sales created during
     * the selected period and matching the selected cashier.
     *
     * These totals use sale_payments, so they include recorded
     * payments against credit sales, including later repayments.
     */
    $paymentWhere = [
        "s.sale_date >= :payment_start_datetime",
        "s.sale_date < :payment_end_datetime",
        "(s.sale_status IS NULL OR s.sale_status <> 'VOIDED')"
    ];

    $paymentParams = [
        ":payment_start_datetime" => $startDate . " 00:00:00",
        ":payment_end_datetime" => date(
            "Y-m-d 00:00:00",
            strtotime($endDate . " +1 day")
        ),
    ];

    if ($role === "cashier") {
        $paymentWhere[] = "s.cashier_id = :payment_user_id";
        $paymentParams[":payment_user_id"] = $userId;
    } elseif ($cashierFilter > 0) {
        $paymentWhere[] = "s.cashier_id = :payment_cashier_id";
        $paymentParams[":payment_cashier_id"] = $cashierFilter;
    }

    $paymentSql = "
        SELECT
            sp.payment_method,
            COALESCE(SUM(sp.amount), 0) AS method_total,
            COUNT(*) AS payment_count
        FROM sale_payments sp
        INNER JOIN sales s
            ON s.id = sp.sale_id
        WHERE " . implode(" AND ", $paymentWhere) . "
        GROUP BY sp.payment_method
        ORDER BY method_total DESC
    ";

    $stmt = $pdo->prepare($paymentSql);
    $stmt->execute($paymentParams);

    $paymentTotals = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {
    error_log("Sales report error: " . $e->getMessage());

    // Show the actual error during local development to help debugging.
    // Remove the exception details before deploying the system publicly.
    $reportError = "Unable to load the sales report: " . $e->getMessage();
}

/*
|--------------------------------------------------------------------------
| Export CSV
|--------------------------------------------------------------------------
*/
if (
    isset($_GET["export"]) &&
    $_GET["export"] === "csv" &&
    $reportError === ""
) {
    header("Content-Type: text/csv; charset=UTF-8");

    header(
        'Content-Disposition: attachment; filename="sales_report_' .
        $startDate . '_to_' . $endDate . '.csv"'
    );

    $output = fopen("php://output", "w");

    // Excel UTF-8 support.
    fwrite($output, "\xEF\xBB\xBF");

    fputcsv($output, [
        "Receipt Number",
        "Date",
        "Cashier",
        "Customer",
        "Subtotal",
        "Discount",
        "Tax",
        "Total",
        "Amount Paid",
        "Change",
        "Balance Due",
        "Payment Status",
        "Sale Status"
    ]);

    foreach ($sales as $sale) {
        fputcsv($output, array_map("reportCsvCell", [
            $sale["sale_number"] ?? "",
            $sale["sale_date"] ?? "",
            $sale["cashier_name"] ?: ($sale["cashier_username"] ?? ""),
            $sale["customer_name"] ?? "Walk-in customer",
            $sale["subtotal"] ?? 0,
            $sale["discount_amount"] ?? 0,
            $sale["tax_amount"] ?? 0,
            $sale["total_amount"] ?? 0,
            $sale["amount_paid"] ?? 0,
            $sale["change_amount"] ?? 0,
            $sale["balance_due"] ?? 0,
            $sale["payment_status"] ?? "",
            $sale["sale_status"] ?? ""
        ]));
    }

    fclose($output);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sales Report</title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 24px;
            background: #f4f6f9;
            color: #202938;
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
            gap: 16px;
            flex-wrap: wrap;
            margin-bottom: 22px;
        }

        h1 {
            margin: 0 0 6px;
        }

        .muted {
            color: #697586;
            font-size: 13px;
        }

        .report-error {
            background: #fee4e2;
            color: #b42318;
            border: 1px solid #fda29b;
            padding: 12px 16px;
            border-radius: 8px;
            margin-bottom: 18px;
            overflow-wrap: anywhere;
        }

        .filters,
        .panel,
        .stat {
            background: #fff;
            border: 1px solid #e1e6ed;
            border-radius: 10px;
        }

        .filters {
            padding: 18px;
            margin-bottom: 20px;
        }

        .filter-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
            gap: 14px;
            align-items: end;
        }

        label {
            display: block;
            margin-bottom: 7px;
            font-size: 13px;
            font-weight: bold;
        }

        input,
        select {
            width: 100%;
            min-height: 40px;
            padding: 9px;
            border: 1px solid #ccd3dc;
            border-radius: 6px;
            background: #fff;
        }

        button,
        .btn {
            display: inline-block;
            padding: 11px 15px;
            border: 0;
            border-radius: 6px;
            background: #155eef;
            color: #fff;
            font-weight: bold;
            text-decoration: none;
            cursor: pointer;
        }

        .btn-secondary {
            background: #475467;
        }

        .btn-light {
            background: #e9eef5;
            color: #253247;
        }

        .stats {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 15px;
            margin-bottom: 22px;
        }

        .stat {
            padding: 18px;
        }

        .stat-label {
            color: #697586;
            font-size: 13px;
        }

        .stat-value {
            margin-top: 9px;
            font-size: 23px;
            font-weight: bold;
            overflow-wrap: anywhere;
        }

        .panel {
            margin-bottom: 22px;
            overflow: hidden;
        }

        .panel-heading {
            padding: 18px;
            border-bottom: 1px solid #e1e6ed;
        }

        .panel-heading h2 {
            margin: 0;
            font-size: 18px;
        }

        .table-wrap {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 950px;
        }

        th,
        td {
            padding: 12px 14px;
            text-align: left;
            border-bottom: 1px solid #edf0f4;
            font-size: 13px;
            white-space: nowrap;
        }

        th {
            background: #f8fafc;
            color: #475467;
        }

        tbody tr:hover {
            background: #f8fafc;
        }

        .right {
            text-align: right;
        }

        .badge {
            display: inline-block;
            padding: 5px 8px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: bold;
        }

        .paid {
            background: #dcfae6;
            color: #067647;
        }

        .partial {
            background: #fef0c7;
            color: #93370d;
        }

        .unpaid {
            background: #fee4e2;
            color: #b42318;
        }

        .voided {
            background: #e4e7ec;
            color: #344054;
        }

        .neutral {
            background: #edf2f7;
            color: #344054;
        }

        .actions {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
            align-items: center;
        }

        .panel-heading .actions {
            margin-top: 12px;
        }

        @media (max-width: 600px) {
            body {
                padding: 12px;
            }

            .stat-value {
                font-size: 20px;
            }
        }

        @media print {
            body {
                background: #fff;
                padding: 0;
            }

            .no-print,
            .filters {
                display: none !important;
            }

            .panel,
            .stat {
                break-inside: avoid;
            }

            .container {
                max-width: none;
            }

            th,
            td {
                padding: 7px;
                font-size: 10px;
            }
        }
    </style>
</head>

<body>
<div class="container">

    <?php if ($reportError !== ""): ?>
        <div class="report-error" role="alert">
            <strong>Report error:</strong>
            <?= htmlspecialchars($reportError, ENT_QUOTES, "UTF-8") ?>
        </div>
    <?php endif; ?>

    <div class="header">
        <div>
            <h1>Sales Report</h1>

            <div class="muted">
                Sales from
                <?= htmlspecialchars($startDate, ENT_QUOTES, "UTF-8") ?>
                to
                <?= htmlspecialchars($endDate, ENT_QUOTES, "UTF-8") ?>
            </div>
        </div>

        <div class="actions no-print">
            <a class="btn btn-secondary" href="index.php">Back to POS</a>
            <button type="button" onclick="window.print()">Print Report</button>
        </div>
    </div>

    <form class="filters no-print" method="GET" action="reports.php">
        <div class="filter-grid">

            <div>
                <label for="start_date">Start date</label>
                <input
                    type="date"
                    id="start_date"
                    name="start_date"
                    value="<?= htmlspecialchars($startDate, ENT_QUOTES, "UTF-8") ?>"
                    required
                >
            </div>

            <div>
                <label for="end_date">End date</label>
                <input
                    type="date"
                    id="end_date"
                    name="end_date"
                    value="<?= htmlspecialchars($endDate, ENT_QUOTES, "UTF-8") ?>"
                    required
                >
            </div>

            <div>
                <label for="status">Payment status</label>
                <select id="status" name="status">
                    <option value="all" <?= $status === "all" ? "selected" : "" ?>>
                        All active sales
                    </option>

                    <option value="paid" <?= $status === "paid" ? "selected" : "" ?>>
                        Paid
                    </option>

                    <option value="partial" <?= $status === "partial" ? "selected" : "" ?>>
                        Partially paid
                    </option>

                    <option value="unpaid" <?= $status === "unpaid" ? "selected" : "" ?>>
                        Unpaid
                    </option>

                    <option value="voided" <?= $status === "voided" ? "selected" : "" ?>>
                        Voided
                    </option>
                </select>
            </div>

            <?php if ($role === "admin"): ?>
                <div>
                    <label for="cashier_id">Cashier</label>
                    <select id="cashier_id" name="cashier_id">
                        <option value="0">All cashiers</option>

                        <?php foreach ($cashiers as $cashier): ?>
                            <option
                                value="<?= (int)$cashier["id"] ?>"
                                <?= $cashierFilter === (int)$cashier["id"] ? "selected" : "" ?>
                            >
                                <?= htmlspecialchars(
                                    $cashier["full_name"] ?? $cashier["username"],
                                    ENT_QUOTES,
                                    "UTF-8"
                                ) ?>
                                (<?= htmlspecialchars(
                                    $cashier["username"],
                                    ENT_QUOTES,
                                    "UTF-8"
                                ) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>

            <div class="actions">
                <button type="submit">Apply Filters</button>
                <a class="btn btn-light" href="reports.php">Reset</a>
            </div>

        </div>
    </form>

    <div class="stats">

        <div class="stat">
            <div class="stat-label">Number of Transactions</div>
            <div class="stat-value">
                <?= number_format((int)($summary["transaction_count"] ?? 0)) ?>
            </div>
        </div>

        <div class="stat">
            <div class="stat-label">Total Sales</div>
            <div class="stat-value">
                KES <?= reportMoney($summary["total_sales"] ?? 0) ?>
            </div>
        </div>

        <div class="stat">
            <div class="stat-label">Amount Paid</div>
            <div class="stat-value">
                KES <?= reportMoney($summary["total_paid"] ?? 0) ?>
            </div>
        </div>

        <div class="stat">
            <div class="stat-label">Outstanding Balance</div>
            <div class="stat-value">
                KES <?= reportMoney($summary["total_balance"] ?? 0) ?>
            </div>
        </div>

        <div class="stat">
            <div class="stat-label">Discounts</div>
            <div class="stat-value">
                KES <?= reportMoney($summary["total_discount"] ?? 0) ?>
            </div>
        </div>

        <div class="stat">
            <div class="stat-label">Tax on Sales</div>
            <div class="stat-value">
                KES <?= reportMoney($summary["total_tax"] ?? 0) ?>
            </div>
        </div>

    </div>

    <section class="panel">
        <div class="panel-heading">
            <h2>Payment Method Breakdown</h2>
            <p class="muted">
                Totals are based on recorded payments against non-voided sales
                made during the selected period.
            </p>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>Payment Method</th>
                    <th class="right">Number of Payments</th>
                    <th class="right">Amount (KES)</th>
                </tr>
                </thead>

                <tbody>
                <?php if (empty($paymentTotals)): ?>
                    <tr>
                        <td colspan="3">No payment records for this period.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($paymentTotals as $payment): ?>
                        <tr>
                            <td>
                                <?= htmlspecialchars(
                                    $payment["payment_method"] ?? "Other",
                                    ENT_QUOTES,
                                    "UTF-8"
                                ) ?>
                            </td>

                            <td class="right">
                                <?= number_format((int)($payment["payment_count"] ?? 0)) ?>
                            </td>

                            <td class="right">
                                <?= reportMoney($payment["method_total"] ?? 0) ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-heading">
            <h2>Sales Transactions</h2>

            <p class="muted">
                <?= count($sales) ?> transaction(s) shown for the selected filters.
            </p>

            <div class="actions no-print">
                <a
                    class="btn"
                    href="?<?= htmlspecialchars(
                        http_build_query(array_merge($_GET, ["export" => "csv"])),
                        ENT_QUOTES,
                        "UTF-8"
                    ) ?>"
                >
                    Export CSV
                </a>
            </div>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>Receipt No.</th>
                    <th>Date</th>
                    <th>Cashier</th>
                    <th>Customer</th>
                    <th class="right">Subtotal</th>
                    <th class="right">Discount</th>
                    <th class="right">Tax</th>
                    <th class="right">Total</th>
                    <th class="right">Paid</th>
                    <th class="right">Change</th>
                    <th class="right">Balance</th>
                    <th>Payment Status</th>
                    <th>Sale Status</th>
                    <th class="no-print">Receipt</th>
                </tr>
                </thead>

                <tbody>
                <?php if (empty($sales)): ?>
                    <tr>
                        <td colspan="14">
                            No sales found for the selected filters.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($sales as $sale): ?>
                        <tr>
                            <td>
                                <?= htmlspecialchars(
                                    $sale["sale_number"] ?? "-",
                                    ENT_QUOTES,
                                    "UTF-8"
                                ) ?>
                            </td>

                            <td>
                                <?= htmlspecialchars(
                                    reportDate($sale["sale_date"] ?? null),
                                    ENT_QUOTES,
                                    "UTF-8"
                                ) ?>
                            </td>

                            <td>
                                <?= htmlspecialchars(
                                    $sale["cashier_name"]
                                        ?: ($sale["cashier_username"] ?? "-"),
                                    ENT_QUOTES,
                                    "UTF-8"
                                ) ?>
                            </td>

                            <td>
                                <?= htmlspecialchars(
                                    $sale["customer_name"] ?? "Walk-in customer",
                                    ENT_QUOTES,
                                    "UTF-8"
                                ) ?>
                            </td>

                            <td class="right">
                                <?= reportMoney($sale["subtotal"] ?? 0) ?>
                            </td>

                            <td class="right">
                                <?= reportMoney($sale["discount_amount"] ?? 0) ?>
                            </td>

                            <td class="right">
                                <?= reportMoney($sale["tax_amount"] ?? 0) ?>
                            </td>

                            <td class="right">
                                <strong>
                                    <?= reportMoney($sale["total_amount"] ?? 0) ?>
                                </strong>
                            </td>

                            <td class="right">
                                <?= reportMoney($sale["amount_paid"] ?? 0) ?>
                            </td>

                            <td class="right">
                                <?= reportMoney($sale["change_amount"] ?? 0) ?>
                            </td>

                            <td class="right">
                                <?= reportMoney($sale["balance_due"] ?? 0) ?>
                            </td>

                            <td>
                                <span class="badge <?= reportStatusClass($sale["payment_status"] ?? "") ?>">
                                    <?= htmlspecialchars(
                                        $sale["payment_status"] ?? "UNKNOWN",
                                        ENT_QUOTES,
                                        "UTF-8"
                                    ) ?>
                                </span>
                            </td>

                            <td>
                                <span class="badge <?= reportStatusClass($sale["sale_status"] ?? "") ?>">
                                    <?= htmlspecialchars(
                                        $sale["sale_status"] ?? "UNKNOWN",
                                        ENT_QUOTES,
                                        "UTF-8"
                                    ) ?>
                                </span>
                            </td>

                            <td class="no-print">
                                <a
                                    href="receipt.php?sale_id=<?= (int)$sale["id"] ?>"
                                    target="_blank"
                                    rel="noopener"
                                >
                                    View
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

</div>
</body>
</html>