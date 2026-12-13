
<?php
require_once "../auth/check_auth.php";
require_once "../config/database.php";

$role = $_SESSION["role"] ?? "";

if (!in_array($role, ["admin", "cashier"], true)) {
    http_response_code(403);
    exit("Access denied.");
}

$userId = (int)($_SESSION["user_id"] ?? 0);

$search = trim($_GET["search"] ?? "");
$status = strtoupper(trim($_GET["status"] ?? "ALL"));

$allowedStatuses = ["ALL", "UNPAID", "PARTIALLY_PAID"];

if (!in_array($status, $allowedStatuses, true)) {
    $status = "ALL";
}

$params = [];
$where = "
    s.sale_status = 'COMPLETED'
    AND s.balance_due > 0
    AND UPPER(s.payment_status) IN ('UNPAID', 'PARTIALLY_PAID')
";

if ($role !== "admin") {
    $where .= " AND s.cashier_id = :cashier_id";
    $params[":cashier_id"] = $userId;
}

if ($status !== "ALL") {
    $where .= " AND UPPER(s.payment_status) = :payment_status";
    $params[":payment_status"] = $status;
}

if ($search !== "") {
    $where .= "
        AND (
            s.sale_number LIKE :search_sale
            OR c.full_name LIKE :search_customer
            OR c.phone LIKE :search_phone
            OR c.customer_code LIKE :search_code
        )
    ";

    $searchValue = "%" . $search . "%";

    $params[":search_sale"] = $searchValue;
    $params[":search_customer"] = $searchValue;
    $params[":search_phone"] = $searchValue;
    $params[":search_code"] = $searchValue;
}

$error = "";
$sales = [];
$totalOutstanding = 0.00;
$totalUnpaid = 0.00;
$totalPartial = 0.00;

try {
    $summaryWhere = "
        s.sale_status = 'COMPLETED'
        AND s.balance_due > 0
        AND UPPER(s.payment_status) IN ('UNPAID', 'PARTIALLY_PAID')
    ";

    $summaryParams = [];

    if ($role !== "admin") {
        $summaryWhere .= " AND s.cashier_id = :cashier_id";
        $summaryParams[":cashier_id"] = $userId;
    }

    $summaryStmt = $pdo->prepare("
        SELECT
            COALESCE(SUM(s.balance_due), 0) AS outstanding,
            COALESCE(SUM(
                CASE
                    WHEN UPPER(s.payment_status) = 'UNPAID'
                    THEN s.balance_due ELSE 0
                END
            ), 0) AS unpaid,
            COALESCE(SUM(
                CASE
                    WHEN UPPER(s.payment_status) = 'PARTIALLY_PAID'
                    THEN s.balance_due ELSE 0
                END
            ), 0) AS partial
        FROM sales s
        WHERE $summaryWhere
    ");

    $summaryStmt->execute($summaryParams);
    $summary = $summaryStmt->fetch(PDO::FETCH_ASSOC);

    $totalOutstanding = (float)($summary["outstanding"] ?? 0);
    $totalUnpaid = (float)($summary["unpaid"] ?? 0);
    $totalPartial = (float)($summary["partial"] ?? 0);

    $salesStmt = $pdo->prepare("
        SELECT
            s.id,
            s.sale_number,
            s.sale_date,
            s.total_amount,
            s.amount_paid,
            s.balance_due,
            s.payment_status,
            c.customer_code,
            c.full_name,
            c.phone
        FROM sales s
        LEFT JOIN customers c ON c.id = s.customer_id
        WHERE $where
        ORDER BY s.sale_date DESC, s.id DESC
        LIMIT 500
    ");

    $salesStmt->execute($params);
    $sales = $salesStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {
    error_log("Credit sales page error: " . $e->getMessage());
    $error = "Unable to load credit sales. Please check the database configuration.";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Credit Sales | Inventory Management System</title>

    <style>
        * { box-sizing: border-box; }

        body {
            margin: 0;
            padding: 24px;
            background: #f4f6f9;
            color: #263238;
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
            gap: 15px;
            flex-wrap: wrap;
            margin-bottom: 22px;
        }

        h1 { margin: 0 0 6px; }
        .subtitle { color: #607080; }

        .button {
            display: inline-block;
            padding: 10px 14px;
            background: #1769aa;
            color: #fff;
            text-decoration: none;
            border-radius: 5px;
            border: none;
            cursor: pointer;
        }

        .button.secondary { background: #546e7a; }

        .summary {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 16px;
            margin-bottom: 22px;
        }

        .card {
            background: #fff;
            padding: 20px;
            border-radius: 8px;
            box-shadow: 0 2px 7px rgba(0,0,0,.06);
        }

        .card .label {
            color: #607080;
            font-size: 14px;
        }

        .card .value {
            margin-top: 10px;
            font-size: 25px;
            font-weight: bold;
        }

        .filters {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
            margin-bottom: 18px;
        }

        input, select {
            padding: 10px;
            border: 1px solid #ccd3da;
            border-radius: 5px;
            min-width: 180px;
        }

        .table-wrap {
            background: #fff;
            border-radius: 8px;
            overflow-x: auto;
            box-shadow: 0 2px 7px rgba(0,0,0,.06);
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 1050px;
        }

        th, td {
            padding: 13px 12px;
            text-align: left;
            border-bottom: 1px solid #e7ebef;
        }

        th {
            background: #edf2f7;
            font-size: 13px;
        }

        .money { text-align: right; white-space: nowrap; }

        .badge {
            display: inline-block;
            padding: 5px 8px;
            border-radius: 12px;
            font-size: 12px;
            font-weight: bold;
        }

        .badge.unpaid { background: #fde8e7; color: #a12622; }
        .badge.partial { background: #fff0cf; color: #875900; }

        .alert {
            padding: 13px;
            background: #fde8e7;
            color: #a12622;
            border-radius: 5px;
            margin-bottom: 16px;
        }

        .muted { color: #718096; }
        .empty { padding: 28px; text-align: center; }

        @media (max-width: 600px) {
            body { padding: 12px; }
            .card .value { font-size: 21px; }
        }
    </style>
</head>
<body>
<div class="container">

    <div class="header">
        <div>
            <h1>Credit Sales</h1>
            <div class="subtitle">
                Unpaid and partially paid completed sales
            </div>
        </div>

        <div>
            <a class="button" href="payment_history.php">Payment History</a>
            <a class="button" href="receive_payment.php">Receive Payment</a>
            <a class="button secondary" href="../pos/index.php">Back to POS</a>
        </div>
    </div>

    <?php if ($error !== ""): ?>
        <div class="alert">
            <?= htmlspecialchars($error, ENT_QUOTES, "UTF-8") ?>
        </div>
    <?php else: ?>

        <div class="summary">
            <div class="card">
                <div class="label">Total Outstanding</div>
                <div class="value">
                    KSh <?= number_format($totalOutstanding, 2) ?>
                </div>
            </div>

            <div class="card">
                <div class="label">Unpaid Sales</div>
                <div class="value">
                    KSh <?= number_format($totalUnpaid, 2) ?>
                </div>
            </div>

            <div class="card">
                <div class="label">Partially Paid Sales</div>
                <div class="value">
                    KSh <?= number_format($totalPartial, 2) ?>
                </div>
            </div>
        </div>

        <form method="GET" class="filters">
            <input
                type="text"
                name="search"
                placeholder="Search sale, customer, phone..."
                value="<?= htmlspecialchars($search, ENT_QUOTES, "UTF-8") ?>"
            >

            <select name="status">
                <option value="ALL" <?= $status === "ALL" ? "selected" : "" ?>>
                    All outstanding sales
                </option>
                <option value="UNPAID" <?= $status === "UNPAID" ? "selected" : "" ?>>
                    Unpaid
                </option>
                <option value="PARTIALLY_PAID" <?= $status === "PARTIALLY_PAID" ? "selected" : "" ?>>
                    Partially paid
                </option>
            </select>

            <button class="button" type="submit">Search</button>
            <a class="button secondary" href="index.php">Reset</a>
        </form>

        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>Sale Number</th>
                    <th>Date</th>
                    <th>Customer</th>
                    <th>Phone</th>
                    <th>Status</th>
                    <th class="money">Sale Total</th>
                    <th class="money">Paid</th>
                    <th class="money">Balance Due</th>
                </tr>
                </thead>

                <tbody>
                <?php if (!$sales): ?>
                    <tr>
                        <td colspan="8" class="empty">
                            No outstanding credit sales found.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($sales as $sale): ?>
                        <?php
                        $paymentStatus = strtoupper(
                            (string)$sale["payment_status"]
                        );

                        $badgeClass = $paymentStatus === "UNPAID"
                            ? "unpaid"
                            : "partial";
                        ?>
                        <tr>
                            <td>
                                <?= htmlspecialchars(
                                    $sale["sale_number"],
                                    ENT_QUOTES,
                                    "UTF-8"
                                ) ?>
                            </td>
                            <td>
                                <?= htmlspecialchars(
                                    $sale["sale_date"],
                                    ENT_QUOTES,
                                    "UTF-8"
                                ) ?>
                            </td>
                            <td>
                                <?= htmlspecialchars(
                                    $sale["full_name"] ?? "Walk-in Customer",
                                    ENT_QUOTES,
                                    "UTF-8"
                                ) ?>
                                <?php if (!empty($sale["customer_code"])): ?>
                                    <div class="muted">
                                        <?= htmlspecialchars(
                                            $sale["customer_code"],
                                            ENT_QUOTES,
                                            "UTF-8"
                                        ) ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?= htmlspecialchars(
                                    $sale["phone"] ?? "—",
                                    ENT_QUOTES,
                                    "UTF-8"
                                ) ?>
                            </td>
                            <td>
                                <span class="badge <?= $badgeClass ?>">
                                    <?= htmlspecialchars(
                                        $paymentStatus,
                                        ENT_QUOTES,
                                        "UTF-8"
                                    ) ?>
                                </span>
                            </td>
                            <td class="money">
                                <?= number_format((float)$sale["total_amount"], 2) ?>
                            </td>
                            <td class="money">
                                <?= number_format((float)$sale["amount_paid"], 2) ?>
                            </td>
                            <td class="money">
                                <strong>
                                    <?= number_format((float)$sale["balance_due"], 2) ?>
                                </strong>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

        <p class="muted">
            Showing up to 500 outstanding sales. Customer repayments will be
            added in the next step.
        </p>

    <?php endif; ?>

</div>
</body>
</html>
