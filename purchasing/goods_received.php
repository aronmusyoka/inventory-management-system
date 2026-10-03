<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";

$user_id = (int)($_SESSION["user_id"] ?? 0);
$is_admin = isset($_SESSION["role"]) && $_SESSION["role"] === "admin";

/*
|--------------------------------------------------------------------------
| Search & Filters
|--------------------------------------------------------------------------
*/

$search = trim($_GET["search"] ?? "");
$status = trim($_GET["status"] ?? "");

/*
|--------------------------------------------------------------------------
| Validate Status
|--------------------------------------------------------------------------
*/

$allowed_statuses = [
    "DRAFT",
    "RECEIVED",
    "PARTIALLY_ACCEPTED",
    "COMPLETED",
    "CANCELLED"
];

if ($status !== "" && !in_array($status, $allowed_statuses, true)) {
    $status = "";
}

/*
|--------------------------------------------------------------------------
| Build Query
|--------------------------------------------------------------------------
*/

$where = [];
$params = [];

if ($search !== "") {
    $where[] = "(
        gr.grn_number LIKE :search
        OR po.po_number LIKE :search
        OR s.supplier_name LIKE :search
        OR s.contact_person LIKE :search
        OR gr.supplier_delivery_note LIKE :search
        OR gr.supplier_invoice_number LIKE :search
    )";

    $params[":search"] = "%" . $search . "%";
}

if ($status !== "") {
    $where[] = "gr.status = :status";
    $params[":status"] = $status;
}

$where_sql = "";

if (!empty($where)) {
    $where_sql = "WHERE " . implode(" AND ", $where);
}

/*
|--------------------------------------------------------------------------
| Fetch GRNs
|--------------------------------------------------------------------------
*/

$sql = "
    SELECT
        gr.id,
        gr.grn_number,
        gr.received_date,
        gr.supplier_delivery_note,
        gr.supplier_invoice_number,
        gr.status,
        gr.total_amount,
        gr.created_at,

        po.po_number,

        s.supplier_name,

        u.full_name AS received_by_name

    FROM goods_received gr

    INNER JOIN purchase_orders po
        ON po.id = gr.purchase_order_id

    INNER JOIN suppliers s
        ON s.id = gr.supplier_id

    INNER JOIN users u
        ON u.id = gr.received_by

    $where_sql

    ORDER BY gr.id DESC
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$grns = $stmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| Summary Counts
|--------------------------------------------------------------------------
*/

$count_stmt = $pdo->query("
    SELECT
        COUNT(*) AS total_grns,

        SUM(status = 'DRAFT') AS draft_grns,

        SUM(status = 'RECEIVED') AS received_grns,

        SUM(status = 'PARTIALLY_ACCEPTED') AS partial_grns,

        SUM(status = 'COMPLETED') AS completed_grns,

        SUM(status = 'CANCELLED') AS cancelled_grns

    FROM goods_received
");

$counts = $count_stmt->fetch(PDO::FETCH_ASSOC);

$total_grns = (int)($counts["total_grns"] ?? 0);
$draft_grns = (int)($counts["draft_grns"] ?? 0);
$received_grns = (int)($counts["received_grns"] ?? 0);
$partial_grns = (int)($counts["partial_grns"] ?? 0);
$completed_grns = (int)($counts["completed_grns"] ?? 0);
$cancelled_grns = (int)($counts["cancelled_grns"] ?? 0);

?>
<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Goods Received</title>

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
            width: 95%;
            max-width: 1400px;
            margin: 30px auto;
        }

        .page-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            margin-bottom: 25px;
        }

        .page-header h1 {
            margin: 0;
            font-size: 28px;
        }

        .page-header p {
            margin: 7px 0 0;
            color: #666;
        }

        .btn {
            display: inline-block;
            padding: 10px 16px;
            border-radius: 6px;
            text-decoration: none;
            border: none;
            cursor: pointer;
            font-size: 14px;
        }

        .btn-primary {
            background: #2563eb;
            color: white;
        }

        .btn-primary:hover {
            background: #1d4ed8;
        }

        .btn-secondary {
            background: #6b7280;
            color: white;
        }

        .btn-secondary:hover {
            background: #4b5563;
        }

        .btn-view {
            background: #0f766e;
            color: white;
            padding: 7px 12px;
        }

        .btn-view:hover {
            background: #115e59;
        }

        .summary-grid {
            display: grid;
            grid-template-columns: repeat(6, 1fr);
            gap: 15px;
            margin-bottom: 25px;
        }

        .summary-card {
            background: white;
            border-radius: 8px;
            padding: 18px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.06);
        }

        .summary-card .label {
            color: #666;
            font-size: 13px;
            margin-bottom: 8px;
        }

        .summary-card .value {
            font-size: 25px;
            font-weight: bold;
        }

        .filter-card {
            background: white;
            padding: 20px;
            border-radius: 8px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.06);
            margin-bottom: 20px;
        }

        .filter-form {
            display: grid;
            grid-template-columns: 1fr 220px auto auto;
            gap: 12px;
            align-items: end;
        }

        .form-group label {
            display: block;
            font-size: 13px;
            font-weight: bold;
            margin-bottom: 6px;
        }

        input,
        select {
            width: 100%;
            padding: 10px 11px;
            border: 1px solid #d1d5db;
            border-radius: 6px;
            font-size: 14px;
        }

        input:focus,
        select:focus {
            outline: none;
            border-color: #2563eb;
        }

        .table-card {
            background: white;
            border-radius: 8px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.06);
            overflow: hidden;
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
            padding: 13px 12px;
            border-bottom: 1px solid #e5e7eb;
            text-align: left;
            font-size: 14px;
            white-space: nowrap;
        }

        th {
            background: #f8fafc;
            font-size: 13px;
            color: #374151;
        }

        tbody tr:hover {
            background: #f9fafb;
        }

        .status {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
        }

        .status-draft {
            background: #fef3c7;
            color: #92400e;
        }

        .status-received {
            background: #dbeafe;
            color: #1e40af;
        }

        .status-partial {
            background: #ffedd5;
            color: #9a3412;
        }

        .status-completed {
            background: #dcfce7;
            color: #166534;
        }

        .status-cancelled {
            background: #fee2e2;
            color: #991b1b;
        }

        .empty {
            text-align: center;
            padding: 50px 20px;
            color: #6b7280;
        }

        .amount {
            text-align: right;
            font-weight: bold;
        }

        @media (max-width: 1100px) {

            .summary-grid {
                grid-template-columns: repeat(3, 1fr);
            }

            .filter-form {
                grid-template-columns: 1fr 1fr;
            }

        }

        @media (max-width: 650px) {

            .page-header {
                flex-direction: column;
                align-items: flex-start;
            }

            .summary-grid {
                grid-template-columns: 1fr 1fr;
            }

            .filter-form {
                grid-template-columns: 1fr;
            }

        }

    </style>

</head>

<body>

<div class="container">

    <div class="page-header">

        <div>

            <h1>Goods Received</h1>

            <p>
                Manage goods received against approved purchase orders.
            </p>

        </div>

        <?php if ($is_admin): ?>

            <a
                href="purchase_orders.php"
                class="btn btn-primary"
            >
                + Create GRN from Purchase Order
            </a>

        <?php endif; ?>

    </div>


    <!-- SUMMARY -->

    <div class="summary-grid">

        <div class="summary-card">

            <div class="label">
                Total GRNs
            </div>

            <div class="value">
                <?= $total_grns ?>
            </div>

        </div>


        <div class="summary-card">

            <div class="label">
                Draft
            </div>

            <div class="value">
                <?= $draft_grns ?>
            </div>

        </div>


        <div class="summary-card">

            <div class="label">
                Received
            </div>

            <div class="value">
                <?= $received_grns ?>
            </div>

        </div>


        <div class="summary-card">

            <div class="label">
                Partially Accepted
            </div>

            <div class="value">
                <?= $partial_grns ?>
            </div>

        </div>


        <div class="summary-card">

            <div class="label">
                Completed
            </div>

            <div class="value">
                <?= $completed_grns ?>
            </div>

        </div>


        <div class="summary-card">

            <div class="label">
                Cancelled
            </div>

            <div class="value">
                <?= $cancelled_grns ?>
            </div>

        </div>

    </div>


    <!-- FILTERS -->

    <div class="filter-card">

        <form
            method="GET"
            class="filter-form"
        >

            <div class="form-group">

                <label for="search">
                    Search
                </label>

                <input
                    type="text"
                    id="search"
                    name="search"
                    value="<?= htmlspecialchars($search) ?>"
                    placeholder="GRN, PO, supplier, delivery note..."
                >

            </div>


            <div class="form-group">

                <label for="status">
                    Status
                </label>

                <select
                    id="status"
                    name="status"
                >

                    <option value="">
                        All Statuses
                    </option>

                    <?php foreach ($allowed_statuses as $item_status): ?>

                        <option
                            value="<?= htmlspecialchars($item_status) ?>"
                            <?= $status === $item_status ? "selected" : "" ?>
                        >
                            <?= htmlspecialchars(str_replace("_", " ", $item_status)) ?>
                        </option>

                    <?php endforeach; ?>

                </select>

            </div>


            <button
                type="submit"
                class="btn btn-primary"
            >
                Search
            </button>


            <a
                href="goods_received.php"
                class="btn btn-secondary"
            >
                Reset
            </a>

        </form>

    </div>


    <!-- GRN TABLE -->

    <div class="table-card">

        <div class="table-wrapper">

            <?php if (empty($grns)): ?>

                <div class="empty">

                    <h3>No Goods Received Notes Found</h3>

                    <p>
                        There are currently no GRNs matching your search.
                    </p>

                </div>

            <?php else: ?>

                <table>

                    <thead>

                    <tr>

                        <th>GRN Number</th>

                        <th>PO Number</th>

                        <th>Supplier</th>

                        <th>Received Date</th>

                        <th>Delivery Note</th>

                        <th>Invoice Number</th>

                        <th>Status</th>

                        <th>Total</th>

                        <th>Received By</th>

                        <th>Action</th>

                    </tr>

                    </thead>

                    <tbody>

                    <?php foreach ($grns as $grn): ?>

                        <?php

                        $status_class = "status-draft";

                        switch ($grn["status"]) {

                            case "RECEIVED":
                                $status_class = "status-received";
                                break;

                            case "PARTIALLY_ACCEPTED":
                                $status_class = "status-partial";
                                break;

                            case "COMPLETED":
                                $status_class = "status-completed";
                                break;

                            case "CANCELLED":
                                $status_class = "status-cancelled";
                                break;

                        }

                        ?>

                        <tr>

                            <td>
                                <strong>
                                    <?= htmlspecialchars($grn["grn_number"]) ?>
                                </strong>
                            </td>

                            <td>
                                <?= htmlspecialchars($grn["po_number"]) ?>
                            </td>

                            <td>
                                <?= htmlspecialchars($grn["supplier_name"]) ?>
                            </td>

                            <td>
                                <?= htmlspecialchars($grn["received_date"]) ?>
                            </td>

                            <td>
                                <?= htmlspecialchars(
                                    $grn["supplier_delivery_note"] ?: "-"
                                ) ?>
                            </td>

                            <td>
                                <?= htmlspecialchars(
                                    $grn["supplier_invoice_number"] ?: "-"
                                ) ?>
                            </td>

                            <td>

                                <span class="status <?= $status_class ?>">

                                    <?= htmlspecialchars(
                                        str_replace("_", " ", $grn["status"])
                                    ) ?>

                                </span>

                            </td>

                            <td class="amount">

                                KES
                                <?= number_format(
                                    (float)$grn["total_amount"],
                                    2
                                ) ?>

                            </td>

                            <td>
                                <?= htmlspecialchars($grn["received_by_name"]) ?>
                            </td>

                            <td>

                                <a
                                    href="goods_received_view.php?id=<?= (int)$grn["id"] ?>"
                                    class="btn btn-view"
                                >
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