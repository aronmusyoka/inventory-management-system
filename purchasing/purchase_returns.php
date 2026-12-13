<?php
require_once "../auth/check_auth.php";
require_once "../config/database.php";

$is_admin = isset($_SESSION["role"]) && $_SESSION["role"] === "admin";

$search = trim($_GET["search"] ?? "");
$status = trim($_GET["status"] ?? "");

$valid_statuses = [
    "DRAFT",
    "PENDING",
    "APPROVED",
    "COMPLETED",
    "CANCELLED"
];

$where = [];
$params = [];

if ($search !== "") {
    $where[] = "(
        pr.return_number LIKE :search
        OR s.supplier_name LIKE :search
    )";

    $params[":search"] = "%" . $search . "%";
}

if ($status !== "" && in_array($status, $valid_statuses, true)) {
    $where[] = "pr.status = :status";
    $params[":status"] = $status;
}

$where_sql = "";

if (!empty($where)) {
    $where_sql = "WHERE " . implode(" AND ", $where);
}

/*
|--------------------------------------------------------------------------
| Summary counts
|--------------------------------------------------------------------------
*/

$total_returns = 0;
$pending_returns = 0;
$approved_returns = 0;
$completed_returns = 0;
$cancelled_returns = 0;

try {
    $stmt = $pdo->query("
        SELECT
            COUNT(*) AS total_returns,
            SUM(status = 'PENDING') AS pending_returns,
            SUM(status = 'APPROVED') AS approved_returns,
            SUM(status = 'COMPLETED') AS completed_returns,
            SUM(status = 'CANCELLED') AS cancelled_returns
        FROM purchase_returns
    ");

    $summary = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($summary) {
        $total_returns = (int)($summary["total_returns"] ?? 0);
        $pending_returns = (int)($summary["pending_returns"] ?? 0);
        $approved_returns = (int)($summary["approved_returns"] ?? 0);
        $completed_returns = (int)($summary["completed_returns"] ?? 0);
        $cancelled_returns = (int)($summary["cancelled_returns"] ?? 0);
    }
} catch (PDOException $e) {
    $summary_error = $e->getMessage();
}

/*
|--------------------------------------------------------------------------
| Purchase returns
|--------------------------------------------------------------------------
*/

$sql = "
    SELECT
        pr.id,
        pr.return_number,
        pr.return_date,
        pr.reason,
        pr.status,
        pr.subtotal,
        pr.tax_amount,
        pr.total_amount,
        pr.notes,
        s.supplier_name,
        po.po_number,
        gr.grn_number,
        COUNT(pri.id) AS item_count
    FROM purchase_returns pr

    INNER JOIN suppliers s
        ON s.id = pr.supplier_id

    LEFT JOIN purchase_orders po
        ON po.id = pr.purchase_order_id

    LEFT JOIN goods_received gr
        ON gr.id = pr.goods_received_id

    LEFT JOIN purchase_return_items pri
        ON pri.purchase_return_id = pr.id

    $where_sql

    GROUP BY
        pr.id,
        pr.return_number,
        pr.return_date,
        pr.reason,
        pr.status,
        pr.subtotal,
        pr.tax_amount,
        pr.total_amount,
        pr.notes,
        s.supplier_name,
        po.po_number,
        gr.grn_number

    ORDER BY pr.id DESC
";

try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $returns = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    die(
        "<h3 style='font-family:Arial;color:#b00020;'>"
        . "Error loading purchase returns: "
        . htmlspecialchars($e->getMessage())
        . "</h3>"
    );
}

function statusClass($status)
{
    switch ($status) {
        case "DRAFT":
            return "status-draft";

        case "PENDING":
            return "status-pending";

        case "APPROVED":
            return "status-approved";

        case "COMPLETED":
            return "status-completed";

        case "CANCELLED":
            return "status-cancelled";

        default:
            return "";
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Purchase Returns</title>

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

        .page {
            padding: 25px;
        }

        .header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            margin-bottom: 25px;
        }

        .header h1 {
            margin: 0;
            font-size: 28px;
        }

        .header p {
            margin: 6px 0 0;
            color: #666;
        }

        .btn {
            display: inline-block;
            padding: 11px 17px;
            border-radius: 6px;
            text-decoration: none;
            border: none;
            cursor: pointer;
            font-size: 14px;
            font-weight: 600;
        }

        .btn-primary {
            background: #0d6efd;
            color: white;
        }

        .btn-primary:hover {
            background: #0b5ed7;
        }

        .btn-view {
            background: #198754;
            color: white;
            padding: 8px 12px;
            font-size: 13px;
        }

        .btn-view:hover {
            background: #157347;
        }

        /*
        |--------------------------------------------------------------------------
        | Summary cards
        |--------------------------------------------------------------------------
        */

        .summary-grid {
            display: grid;
            grid-template-columns: repeat(5, 1fr);
            gap: 15px;
            margin-bottom: 25px;
        }

        .summary-card {
            background: white;
            border-radius: 8px;
            padding: 18px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.06);
        }

        .summary-label {
            font-size: 13px;
            color: #777;
            margin-bottom: 8px;
        }

        .summary-value {
            font-size: 25px;
            font-weight: bold;
        }

        /*
        |--------------------------------------------------------------------------
        | Filters
        |--------------------------------------------------------------------------
        */

        .filters {
            background: white;
            padding: 18px;
            border-radius: 8px;
            margin-bottom: 20px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.06);
        }

        .filter-form {
            display: flex;
            gap: 10px;
            align-items: center;
            flex-wrap: wrap;
        }

        .filter-form input,
        .filter-form select {
            padding: 10px 12px;
            border: 1px solid #ccc;
            border-radius: 6px;
            font-size: 14px;
        }

        .filter-form input {
            min-width: 280px;
        }

        .btn-search {
            background: #343a40;
            color: white;
        }

        .btn-reset {
            background: #6c757d;
            color: white;
        }

        /*
        |--------------------------------------------------------------------------
        | Table
        |--------------------------------------------------------------------------
        */

        .table-container {
            background: white;
            border-radius: 8px;
            overflow-x: auto;
            box-shadow: 0 2px 8px rgba(0,0,0,0.06);
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 1100px;
        }

        thead {
            background: #212529;
            color: white;
        }

        th,
        td {
            padding: 13px 12px;
            border-bottom: 1px solid #eee;
            text-align: left;
            font-size: 14px;
            vertical-align: middle;
        }

        th {
            font-size: 13px;
            white-space: nowrap;
        }

        tbody tr:hover {
            background: #f8f9fa;
        }

        .amount {
            text-align: right;
            white-space: nowrap;
        }

        .center {
            text-align: center;
        }

        /*
        |--------------------------------------------------------------------------
        | Status badges
        |--------------------------------------------------------------------------
        */

        .status {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: bold;
            white-space: nowrap;
        }

        .status-draft {
            background: #e9ecef;
            color: #495057;
        }

        .status-pending {
            background: #fff3cd;
            color: #856404;
        }

        .status-approved {
            background: #cfe2ff;
            color: #084298;
        }

        .status-completed {
            background: #d1e7dd;
            color: #0f5132;
        }

        .status-cancelled {
            background: #f8d7da;
            color: #842029;
        }

        .empty {
            padding: 45px;
            text-align: center;
            color: #777;
        }

        /*
        |--------------------------------------------------------------------------
        | Responsive
        |--------------------------------------------------------------------------
        */

        @media (max-width: 1100px) {

            .summary-grid {
                grid-template-columns: repeat(2, 1fr);
            }

        }

        @media (max-width: 700px) {

            .page {
                padding: 15px;
            }

            .header {
                flex-direction: column;
                align-items: flex-start;
            }

            .summary-grid {
                grid-template-columns: 1fr;
            }

            .filter-form {
                flex-direction: column;
                align-items: stretch;
            }

            .filter-form input {
                min-width: 100%;
            }

            .filter-form select {
                width: 100%;
            }

            .filter-form .btn {
                width: 100%;
            }

        }

    </style>
</head>

<body>

<div class="page">

    <!-- Header -->

    <div class="header">

        <div>
            <h1>Purchase Returns</h1>

            <p>
                Manage goods returned to suppliers.
            </p>
        </div>

        <?php if ($is_admin): ?>

            <a href="purchase_return_create.php"
               class="btn btn-primary">
                + Create Purchase Return
            </a>

        <?php endif; ?>

    </div>


    <!-- Summary -->

    <div class="summary-grid">

        <div class="summary-card">
            <div class="summary-label">
                Total Returns
            </div>

            <div class="summary-value">
                <?= number_format($total_returns) ?>
            </div>
        </div>


        <div class="summary-card">
            <div class="summary-label">
                Pending
            </div>

            <div class="summary-value">
                <?= number_format($pending_returns) ?>
            </div>
        </div>


        <div class="summary-card">
            <div class="summary-label">
                Approved
            </div>

            <div class="summary-value">
                <?= number_format($approved_returns) ?>
            </div>
        </div>


        <div class="summary-card">
            <div class="summary-label">
                Completed
            </div>

            <div class="summary-value">
                <?= number_format($completed_returns) ?>
            </div>
        </div>


        <div class="summary-card">
            <div class="summary-label">
                Cancelled
            </div>

            <div class="summary-value">
                <?= number_format($cancelled_returns) ?>
            </div>
        </div>

    </div>


    <!-- Filters -->

    <div class="filters">

        <form method="get"
              class="filter-form">

            <input
                type="text"
                name="search"
                value="<?= htmlspecialchars($search) ?>"
                placeholder="Search return number or supplier..."
            >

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


            <button
                type="submit"
                class="btn btn-search">
                Search
            </button>


            <a
                href="purchase_returns.php"
                class="btn btn-reset">
                Reset
            </a>

        </form>

    </div>


    <!-- Returns Table -->

    <div class="table-container">

        <?php if (empty($returns)): ?>

            <div class="empty">

                <h3>No Purchase Returns Found</h3>

                <p>
                    There are currently no purchase returns matching your search.
                </p>

            </div>

        <?php else: ?>

            <table>

                <thead>

                <tr>

                    <th>#</th>

                    <th>Return Number</th>

                    <th>Date</th>

                    <th>Supplier</th>

                    <th>PO Number</th>

                    <th>GRN Number</th>

                    <th>Items</th>

                    <th>Reason</th>

                    <th>Total</th>

                    <th>Status</th>

                    <th>Action</th>

                </tr>

                </thead>


                <tbody>

                <?php foreach ($returns as $index => $return): ?>

                    <tr>

                        <td>
                            <?= $index + 1 ?>
                        </td>


                        <td>
                            <strong>
                                <?= htmlspecialchars($return["return_number"]) ?>
                            </strong>
                        </td>


                        <td>
                            <?= htmlspecialchars($return["return_date"]) ?>
                        </td>


                        <td>
                            <?= htmlspecialchars($return["supplier_name"]) ?>
                        </td>


                        <td>
                            <?= htmlspecialchars($return["po_number"] ?? "-") ?>
                        </td>


                        <td>
                            <?= htmlspecialchars($return["grn_number"] ?? "-") ?>
                        </td>


                        <td class="center">
                            <?= number_format((int)$return["item_count"]) ?>
                        </td>


                        <td>
                            <?= htmlspecialchars($return["reason"]) ?>
                        </td>


                        <td class="amount">
                            <?= htmlspecialchars(
                                "KES " . number_format(
                                    (float)$return["total_amount"],
                                    2
                                )
                            ) ?>
                        </td>


                        <td>

                            <span class="status <?= statusClass($return["status"]) ?>">
                                <?= htmlspecialchars($return["status"]) ?>
                            </span>

                        </td>


                        <td>

                            <a
                                href="purchase_return_view.php?id=<?= (int)$return["id"] ?>"
                                class="btn btn-view">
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

</body>

</html>