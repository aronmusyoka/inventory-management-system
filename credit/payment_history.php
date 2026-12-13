
<?php
require_once "../auth/check_auth.php";
require_once "../config/database.php";

$role = $_SESSION["role"] ?? "";
$userId = (int)($_SESSION["user_id"] ?? 0);

if (!in_array($role, ["admin", "cashier"], true)) {
    http_response_code(403);
    exit("Access denied.");
}

$search = trim($_GET["search"] ?? "");
$startDate = trim($_GET["start_date"] ?? "");
$endDate = trim($_GET["end_date"] ?? "");

$error = "";
$payments = [];
$totalPayments = 0;
$totalAmount = 0.00;

try {
    $conditions = ["1=1"];
    $params = [];

    if ($role === "cashier") {
        $conditions[] = "sp.received_by = :user_id";
        $params["user_id"] = $userId;
    }

    if ($search !== "") {
        $conditions[] = "(
            sp.payment_number LIKE :search_number
            OR sp.reference LIKE :search_reference
            OR s.sale_number LIKE :search_sale
            OR c.full_name LIKE :search_customer
            OR c.customer_code LIKE :search_code
            OR u.full_name LIKE :search_user
        )";

        $searchTerm = "%" . $search . "%";
        $params["search_number"] = $searchTerm;
        $params["search_reference"] = $searchTerm;
        $params["search_sale"] = $searchTerm;
        $params["search_customer"] = $searchTerm;
        $params["search_code"] = $searchTerm;
        $params["search_user"] = $searchTerm;
    }

    if ($startDate !== "") {
        $date = DateTime::createFromFormat("!Y-m-d", $startDate);
        if (!$date || $date->format("Y-m-d") !== $startDate) {
            throw new Exception("Invalid start date.");
        }

        $conditions[] = "sp.payment_date >= :start_date";
        $params["start_date"] = $startDate . " 00:00:00";
    }

    if ($endDate !== "") {
        $date = DateTime::createFromFormat("!Y-m-d", $endDate);
        if (!$date || $date->format("Y-m-d") !== $endDate) {
            throw new Exception("Invalid end date.");
        }

        if ($startDate !== "" && $endDate < $startDate) {
            throw new Exception("End date cannot be earlier than start date.");
        }

        $conditions[] = "sp.payment_date < :end_date";
        $params["end_date"] = date(
            "Y-m-d H:i:s",
            strtotime($endDate . " +1 day")
        );
    }

    $where = implode(" AND ", $conditions);

    $summarySql = "
        SELECT
            COUNT(*) AS payment_count,
            COALESCE(SUM(sp.amount), 0) AS total_amount
        FROM sale_payments sp
        INNER JOIN sales s ON s.id = sp.sale_id
        LEFT JOIN customers c ON c.id = s.customer_id
        LEFT JOIN users u ON u.id = sp.received_by
        WHERE $where
    ";

    $summaryStmt = $pdo->prepare($summarySql);
    $summaryStmt->execute($params);
    $summary = $summaryStmt->fetch(PDO::FETCH_ASSOC);

    $totalPayments = (int)($summary["payment_count"] ?? 0);
    $totalAmount = (float)($summary["total_amount"] ?? 0);

    $sql = "
        SELECT
            sp.id,
            sp.payment_number,
            sp.payment_date,
            sp.payment_method,
            sp.amount,
            sp.reference,
            sp.notes,
            s.sale_number,
            c.customer_code,
            c.full_name AS customer_name,
            u.full_name AS received_by_name
        FROM sale_payments sp
        INNER JOIN sales s ON s.id = sp.sale_id
        LEFT JOIN customers c ON c.id = s.customer_id
        LEFT JOIN users u ON u.id = sp.received_by
        WHERE $where
        ORDER BY sp.payment_date DESC, sp.id DESC
        LIMIT 500
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $payments = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {
    error_log("Credit payment history error: " . $e->getMessage());
    $error = $e->getMessage() === "Invalid start date."
        || $e->getMessage() === "Invalid end date."
        || $e->getMessage() === "End date cannot be earlier than start date."
        ? $e->getMessage()
        : "Unable to load payment history. Check the database structure and try again.";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Credit Payment History</title>
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 24px;
            font-family: Arial, sans-serif;
            background: #f4f6f9;
            color: #222;
        }
        .container {
            max-width: 1400px;
            margin: auto;
        }
        .header, .filters, .summary, .table-wrap {
            background: #fff;
            padding: 20px;
            border-radius: 10px;
            margin-bottom: 20px;
            box-shadow: 0 2px 8px rgba(0,0,0,.06);
        }
        .header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
        }
        h1 { margin: 0 0 8px; font-size: 25px; }
        .muted { color: #666; font-size: 13px; }
        .actions { display: flex; gap: 8px; flex-wrap: wrap; }
        .btn {
            display: inline-block;
            padding: 10px 14px;
            border: 0;
            border-radius: 6px;
            text-decoration: none;
            cursor: pointer;
            font-size: 14px;
        }
        .btn-primary { background: #1769aa; color: #fff; }
        .btn-secondary { background: #e5e7eb; color: #222; }
        .filters form {
            display: grid;
            grid-template-columns: repeat(4, minmax(150px, 1fr));
            gap: 12px;
            align-items: end;
        }
        label {
            display: block;
            margin-bottom: 6px;
            font-size: 13px;
            font-weight: bold;
        }
        input {
            width: 100%;
            padding: 10px;
            border: 1px solid #ccd2d8;
            border-radius: 6px;
        }
        .summary {
            display: flex;
            gap: 35px;
            flex-wrap: wrap;
        }
        .summary-item { min-width: 160px; }
        .summary-item strong {
            display: block;
            margin-top: 8px;
            font-size: 23px;
        }
        .table-wrap { overflow-x: auto; }
        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 1050px;
        }
        th, td {
            text-align: left;
            padding: 12px 10px;
            border-bottom: 1px solid #e5e7eb;
            font-size: 13px;
        }
        th { background: #f8fafc; white-space: nowrap; }
        .amount { text-align: right; white-space: nowrap; }
        .method {
            display: inline-block;
            padding: 5px 8px;
            border-radius: 12px;
            background: #e8f2ff;
            color: #174c80;
            font-size: 12px;
        }
        .notice {
            background: #fff0f0;
            color: #9b1c1c;
            padding: 12px;
            border-radius: 6px;
            margin-bottom: 16px;
        }
        .empty {
            text-align: center;
            color: #666;
            padding: 30px;
        }
        @media (max-width: 800px) {
            body { padding: 12px; }
            .filters form { grid-template-columns: 1fr 1fr; }
        }
        @media print {
            body { background: #fff; padding: 0; }
            .header .actions, .filters { display: none; }
            .header, .summary, .table-wrap {
                box-shadow: none;
                border: 1px solid #ddd;
            }
        }
    </style>
</head>
<body>
<div class="container">

    <div class="header">
        <div>
            <h1>Credit Payment History</h1>
            <div class="muted">
                Review recorded customer payments.
                <?php if ($role === "cashier"): ?>
                    Showing payments you received.
                <?php else: ?>
                    Showing payments received by all users.
                <?php endif; ?>
            </div>
        </div>

        <div class="actions">
            <a class="btn btn-secondary" href="index.php">Back to Credit Sales</a>
            <a class="btn btn-secondary" href="receive_payment.php">Receive Payment</a>
            <button class="btn btn-primary" type="button" onclick="window.print()">Print</button>
        </div>
    </div>

    <?php if ($error !== ""): ?>
        <div class="notice">
            <?= htmlspecialchars($error, ENT_QUOTES, "UTF-8") ?>
        </div>
    <?php endif; ?>

    <div class="filters">
        <form method="GET">
            <div>
                <label for="search">Search</label>
                <input
                    type="text"
                    id="search"
                    name="search"
                    value="<?= htmlspecialchars($search, ENT_QUOTES, "UTF-8") ?>"
                    placeholder="Payment, sale, customer, reference..."
                >
            </div>

            <div>
                <label for="start_date">From date</label>
                <input
                    type="date"
                    id="start_date"
                    name="start_date"
                    value="<?= htmlspecialchars($startDate, ENT_QUOTES, "UTF-8") ?>"
                >
            </div>

            <div>
                <label for="end_date">To date</label>
                <input
                    type="date"
                    id="end_date"
                    name="end_date"
                    value="<?= htmlspecialchars($endDate, ENT_QUOTES, "UTF-8") ?>"
                >
            </div>

            <div class="actions">
                <button class="btn btn-primary" type="submit">Filter</button>
                <a class="btn btn-secondary" href="payment_history.php">Reset</a>
            </div>
        </form>
    </div>

    <div class="summary">
        <div class="summary-item">
            <span class="muted">Payments found</span>
            <strong><?= number_format($totalPayments) ?></strong>
        </div>

        <div class="summary-item">
            <span class="muted">Total amount received (KES)</span>
            <strong><?= number_format($totalAmount, 2) ?></strong>
        </div>
    </div>

    <div class="table-wrap">
        <table>
            <thead>
            <tr>
                <th>Date</th>
                <th>Payment Number</th>
                <th>Sale Number</th>
                <th>Customer</th>
                <th>Method</th>
                <th>Reference</th>
                <th>Received By</th>
                <th class="amount">Amount (KES)</th>
            </tr>
            </thead>

            <tbody>
            <?php if (empty($payments)): ?>
                <tr>
                    <td colspan="8" class="empty">
                        No payments found for the selected filters.
                    </td>
                </tr>
            <?php else: ?>
                <?php foreach ($payments as $payment): ?>
                    <tr>
                        <td>
                            <?= htmlspecialchars(
                                date("d M Y H:i", strtotime($payment["payment_date"])),
                                ENT_QUOTES,
                                "UTF-8"
                            ) ?>
                        </td>
                        <td>
                            <?= htmlspecialchars($payment["payment_number"] ?? "", ENT_QUOTES, "UTF-8") ?>
                        </td>
                        <td>
                            <?= htmlspecialchars($payment["sale_number"] ?? "", ENT_QUOTES, "UTF-8") ?>
                        </td>
                        <td>
                            <?= htmlspecialchars($payment["customer_name"] ?? "Walk-in", ENT_QUOTES, "UTF-8") ?>
                            <?php if (!empty($payment["customer_code"])): ?>
                                <div class="muted">
                                    <?= htmlspecialchars($payment["customer_code"], ENT_QUOTES, "UTF-8") ?>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="method">
                                <?= htmlspecialchars($payment["payment_method"] ?? "", ENT_QUOTES, "UTF-8") ?>
                            </span>
                        </td>
                        <td>
                            <?= htmlspecialchars($payment["reference"] ?? "—", ENT_QUOTES, "UTF-8") ?>
                        </td>
                        <td>
                            <?= htmlspecialchars($payment["received_by_name"] ?? "Unknown", ENT_QUOTES, "UTF-8") ?>
                        </td>
                        <td class="amount">
                            <?= number_format((float)$payment["amount"], 2) ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>

        <p class="muted">
            A maximum of 500 matching payment records are displayed.
            The summary counts all matching records.
        </p>
    </div>

</div>
</body>
</html>
