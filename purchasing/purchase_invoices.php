<?php
require_once "../auth/check_auth.php";
require_once "../config/database.php";

/*
|--------------------------------------------------------------------------
| Purchase Invoices
|--------------------------------------------------------------------------
| Displays supplier purchase invoices.
| Both admin and cashier can view invoices.
|--------------------------------------------------------------------------
*/

$search = trim($_GET["search"] ?? "");
$status = trim($_GET["status"] ?? "");

$valid_statuses = [
    "DRAFT",
    "UNPAID",
    "PARTIALLY_PAID",
    "PAID",
    "OVERDUE",
    "CANCELLED"
];

/*
|--------------------------------------------------------------------------
| Summary Statistics
|--------------------------------------------------------------------------
*/

try {

    $summary_sql = "
        SELECT
            COUNT(*) AS total_invoices,
            COALESCE(SUM(total_amount), 0) AS total_amount,
            COALESCE(SUM(amount_paid), 0) AS total_paid,
            COALESCE(SUM(balance_due), 0) AS total_balance
        FROM purchase_invoices
        WHERE status <> 'CANCELLED'
    ";

    $summary_stmt = $pdo->query($summary_sql);
    $summary = $summary_stmt->fetch(PDO::FETCH_ASSOC);

    $total_invoices = (int)($summary["total_invoices"] ?? 0);
    $total_amount   = (float)($summary["total_amount"] ?? 0);
    $total_paid     = (float)($summary["total_paid"] ?? 0);
    $total_balance  = (float)($summary["total_balance"] ?? 0);

} catch (PDOException $e) {

    $total_invoices = 0;
    $total_amount = 0;
    $total_paid = 0;
    $total_balance = 0;
}

/*
|--------------------------------------------------------------------------
| Build Search Conditions
|--------------------------------------------------------------------------
*/

$where = [];
$params = [];

if ($search !== "") {

    $where[] = "(
        pi.invoice_number LIKE :search
        OR s.supplier_name LIKE :search
        OR po.po_number LIKE :search
        OR grn.grn_number LIKE :search
    )";

    $params[":search"] = "%" . $search . "%";
}

if ($status !== "" && in_array($status, $valid_statuses, true)) {

    $where[] = "pi.status = :status";
    $params[":status"] = $status;
}

$where_sql = "";

if (!empty($where)) {
    $where_sql = "WHERE " . implode(" AND ", $where);
}

/*
|--------------------------------------------------------------------------
| Get Purchase Invoices
|--------------------------------------------------------------------------
*/

$invoices = [];

try {

    $sql = "
        SELECT
            pi.id,
            pi.invoice_number,
            pi.invoice_date,
            pi.due_date,
            pi.currency,
            pi.subtotal,
            pi.discount_amount,
            pi.tax_amount,
            pi.other_charges,
            pi.total_amount,
            pi.amount_paid,
            pi.balance_due,
            pi.status,
            pi.payment_terms,

            s.supplier_name,

            po.po_number,

            grn.grn_number

        FROM purchase_invoices pi

        INNER JOIN suppliers s
            ON s.id = pi.supplier_id

        LEFT JOIN purchase_orders po
            ON po.id = pi.purchase_order_id

        LEFT JOIN goods_received grn
            ON grn.id = pi.goods_received_id

        $where_sql

        ORDER BY pi.id DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {

    $error_message = $e->getMessage();
}

/*
|--------------------------------------------------------------------------
| Helper Functions
|--------------------------------------------------------------------------
*/

function invoice_status_class($status)
{
    switch ($status) {

        case "DRAFT":
            return "status-draft";

        case "UNPAID":
            return "status-unpaid";

        case "PARTIALLY_PAID":
            return "status-partial";

        case "PAID":
            return "status-paid";

        case "OVERDUE":
            return "status-overdue";

        case "CANCELLED":
            return "status-cancelled";

        default:
            return "status-draft";
    }
}

function money_format_invoice($amount, $currency = "KES")
{
    return htmlspecialchars($currency) . " "
        . number_format((float)$amount, 2);
}

?>
<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Purchase Invoices | Inventory Management System</title>

    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, Helvetica, sans-serif;
            background: #f4f6f9;
            color: #222;
        }

        .container {
            width: 96%;
            max-width: 1500px;
            margin: 25px auto;
        }

        .top-bar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            margin-bottom: 25px;
        }

        .title-area h1 {
            margin: 0 0 6px;
            font-size: 28px;
        }

        .title-area p {
            margin: 0;
            color: #666;
        }

        .top-actions {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }

        .btn {
            display: inline-block;
            padding: 11px 16px;
            border-radius: 6px;
            text-decoration: none;
            border: none;
            cursor: pointer;
            font-size: 14px;
            font-weight: 600;
        }

        .btn-primary {
            background: #2563eb;
            color: white;
        }

        .btn-secondary {
            background: #6b7280;
            color: white;
        }

        .btn:hover {
            opacity: .9;
        }

        .summary-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 18px;
            margin-bottom: 25px;
        }

        .summary-card {
            background: white;
            border-radius: 10px;
            padding: 20px;
            box-shadow: 0 2px 8px rgba(0,0,0,.08);
        }

        .summary-title {
            color: #666;
            font-size: 14px;
            margin-bottom: 8px;
        }

        .summary-value {
            font-size: 25px;
            font-weight: bold;
        }

        .filters {
            background: white;
            padding: 18px;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0,0,0,.08);
            margin-bottom: 20px;
        }

        .filter-form {
            display: grid;
            grid-template-columns: 1fr 220px auto auto;
            gap: 10px;
            align-items: end;
        }

        .form-group label {
            display: block;
            margin-bottom: 6px;
            font-size: 13px;
            font-weight: 600;
        }

        input,
        select {
            width: 100%;
            padding: 11px;
            border: 1px solid #d1d5db;
            border-radius: 6px;
            font-size: 14px;
            background: white;
        }

        .table-card {
            background: white;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0,0,0,.08);
            overflow: hidden;
        }

        .table-header {
            padding: 18px 20px;
            border-bottom: 1px solid #e5e7eb;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .table-header h2 {
            margin: 0;
            font-size: 20px;
        }

        .table-wrapper {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 1200px;
        }

        th {
            background: #f8fafc;
            text-align: left;
            padding: 13px;
            font-size: 13px;
            border-bottom: 1px solid #e5e7eb;
            white-space: nowrap;
        }

        td {
            padding: 13px;
            border-bottom: 1px solid #edf0f2;
            font-size: 13px;
            vertical-align: middle;
        }

        tr:hover td {
            background: #fafafa;
        }

        .invoice-number {
            font-weight: bold;
            color: #2563eb;
        }

        .amount {
            font-weight: 600;
            white-space: nowrap;
        }

        .balance {
            color: #dc2626;
            font-weight: bold;
        }

        .paid {
            color: #15803d;
            font-weight: bold;
        }

        .status {
            display: inline-block;
            padding: 6px 9px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: bold;
            white-space: nowrap;
        }

        .status-draft {
            background: #e5e7eb;
            color: #374151;
        }

        .status-unpaid {
            background: #fee2e2;
            color: #991b1b;
        }

        .status-partial {
            background: #fef3c7;
            color: #92400e;
        }

        .status-paid {
            background: #dcfce7;
            color: #166534;
        }

        .status-overdue {
            background: #fce7f3;
            color: #9d174d;
        }

        .status-cancelled {
            background: #e5e7eb;
            color: #6b7280;
        }

        .action-btn {
            display: inline-block;
            padding: 7px 10px;
            border-radius: 5px;
            background: #2563eb;
            color: white;
            text-decoration: none;
            font-size: 12px;
            font-weight: 600;
        }

        .action-btn:hover {
            opacity: .9;
        }

        .empty {
            padding: 45px;
            text-align: center;
            color: #777;
        }

        .error-box {
            background: #fee2e2;
            color: #991b1b;
            border: 1px solid #fecaca;
            padding: 15px;
            border-radius: 7px;
            margin-bottom: 20px;
        }

        @media (max-width: 1000px) {

            .summary-grid {
                grid-template-columns: repeat(2, 1fr);
            }

            .filter-form {
                grid-template-columns: 1fr 1fr;
            }

        }

        @media (max-width: 650px) {

            .summary-grid {
                grid-template-columns: 1fr;
            }

            .filter-form {
                grid-template-columns: 1fr;
            }

            .top-bar {
                flex-direction: column;
                align-items: flex-start;
            }

        }

    </style>

</head>

<body>

<div class="container">

    <!-- PAGE HEADER -->

    <div class="top-bar">

        <div class="title-area">

            <h1>Purchase Invoices</h1>

            <p>
                Manage supplier invoices, balances and accounts payable.
            </p>

        </div>

        <div class="top-actions">

            <a href="purchase_orders.php"
               class="btn btn-secondary">
                ← Purchase Orders
            </a>

        </div>

    </div>


    <?php if (!empty($error_message)): ?>

        <div class="error-box">
            Database error:
            <?= htmlspecialchars($error_message) ?>
        </div>

    <?php endif; ?>


    <!-- SUMMARY -->

    <div class="summary-grid">

        <div class="summary-card">

            <div class="summary-title">
                Total Invoices
            </div>

            <div class="summary-value">
                <?= number_format($total_invoices) ?>
            </div>

        </div>


        <div class="summary-card">

            <div class="summary-title">
                Total Invoice Value
            </div>

            <div class="summary-value">
                KES <?= number_format($total_amount, 2) ?>
            </div>

        </div>


        <div class="summary-card">

            <div class="summary-title">
                Amount Paid
            </div>

            <div class="summary-value paid">
                KES <?= number_format($total_paid, 2) ?>
            </div>

        </div>


        <div class="summary-card">

            <div class="summary-title">
                Balance Due
            </div>

            <div class="summary-value balance">
                KES <?= number_format($total_balance, 2) ?>
            </div>

        </div>

    </div>


    <!-- FILTERS -->

    <div class="filters">

        <form method="GET"
              class="filter-form">

            <div class="form-group">

                <label>
                    Search
                </label>

                <input
                    type="text"
                    name="search"
                    placeholder="Invoice, supplier, PO or GRN..."
                    value="<?= htmlspecialchars($search) ?>"
                >

            </div>


            <div class="form-group">

                <label>
                    Status
                </label>

                <select name="status">

                    <option value="">
                        All Statuses
                    </option>

                    <?php foreach ($valid_statuses as $item_status): ?>

                        <option
                            value="<?= htmlspecialchars($item_status) ?>"
                            <?= $status === $item_status ? "selected" : "" ?>
                        >
                            <?= htmlspecialchars($item_status) ?>
                        </option>

                    <?php endforeach; ?>

                </select>

            </div>


            <button
                type="submit"
                class="btn btn-primary">
                Search
            </button>


            <a
                href="purchase_invoices.php"
                class="btn btn-secondary">
                Reset
            </a>

        </form>

    </div>


    <!-- INVOICE TABLE -->

    <div class="table-card">

        <div class="table-header">

            <h2>
                Supplier Purchase Invoices
            </h2>

            <span>
                <?= number_format(count($invoices)) ?> record(s)
            </span>

        </div>


        <div class="table-wrapper">

            <?php if (empty($invoices)): ?>

                <div class="empty">

                    <h3>No purchase invoices found</h3>

                    <p>
                        Purchase invoices will appear here after they are created.
                    </p>

                </div>

            <?php else: ?>

                <table>

                    <thead>

                    <tr>

                        <th>#</th>

                        <th>Invoice Number</th>

                        <th>Supplier</th>

                        <th>PO Number</th>

                        <th>GRN Number</th>

                        <th>Invoice Date</th>

                        <th>Due Date</th>

                        <th>Total</th>

                        <th>Paid</th>

                        <th>Balance</th>

                        <th>Status</th>

                        <th>Action</th>

                    </tr>

                    </thead>


                    <tbody>

                    <?php foreach ($invoices as $invoice): ?>

                        <tr>

                            <td>
                                <?= (int)$invoice["id"] ?>
                            </td>


                            <td>

                                <span class="invoice-number">

                                    <?= htmlspecialchars(
                                        $invoice["invoice_number"]
                                    ) ?>

                                </span>

                            </td>


                            <td>

                                <?= htmlspecialchars(
                                    $invoice["supplier_name"]
                                ) ?>

                            </td>


                            <td>

                                <?= !empty($invoice["po_number"])
                                    ? htmlspecialchars($invoice["po_number"])
                                    : "—"
                                ?>

                            </td>


                            <td>

                                <?= !empty($invoice["grn_number"])
                                    ? htmlspecialchars($invoice["grn_number"])
                                    : "—"
                                ?>

                            </td>


                            <td>

                                <?= htmlspecialchars(
                                    $invoice["invoice_date"]
                                ) ?>

                            </td>


                            <td>

                                <?= !empty($invoice["due_date"])
                                    ? htmlspecialchars($invoice["due_date"])
                                    : "—"
                                ?>

                            </td>


                            <td class="amount">

                                <?= money_format_invoice(
                                    $invoice["total_amount"],
                                    $invoice["currency"]
                                ) ?>

                            </td>


                            <td class="amount paid">

                                <?= money_format_invoice(
                                    $invoice["amount_paid"],
                                    $invoice["currency"]
                                ) ?>

                            </td>


                            <td class="amount balance">

                                <?= money_format_invoice(
                                    $invoice["balance_due"],
                                    $invoice["currency"]
                                ) ?>

                            </td>


                            <td>

                                <span class="status <?= invoice_status_class(
                                    $invoice["status"]
                                ) ?>">

                                    <?= htmlspecialchars(
                                        $invoice["status"]
                                    ) ?>

                                </span>

                            </td>


                            <td>

                                <a
                                    href="purchase_invoice_view.php?id=<?= (int)$invoice["id"] ?>"
                                    class="action-btn">
                                    View
                                </a>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                    </tbody>

                </table>

            <?php endif; ?>

        </div>

    </div>

</div>

</body>
</html>