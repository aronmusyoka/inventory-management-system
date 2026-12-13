<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";

$isAdmin = ($_SESSION["role"] ?? "") === "admin";

$message = "";
$error = "";

/*
|--------------------------------------------------------------------------
| Search and Filters
|--------------------------------------------------------------------------
*/

$search = trim($_GET["search"] ?? "");
$status = trim($_GET["status"] ?? "");

$allowed_statuses = [
    "DRAFT",
    "PENDING",
    "APPROVED",
    "PARTIALLY_RECEIVED",
    "RECEIVED",
    "CANCELLED"
];

if ($status !== "" && !in_array($status, $allowed_statuses, true)) {
    $status = "";
}

/*
|--------------------------------------------------------------------------
| Load Purchase Orders
|--------------------------------------------------------------------------
*/

try {

    $sql = "
        SELECT
            po.id,
            po.po_number,
            po.order_date,
            po.expected_date,
            po.currency,
            po.total_amount,
            po.status,
            po.created_at,
            s.supplier_name,
            u.full_name AS created_by_name
        FROM purchase_orders po

        INNER JOIN suppliers s
            ON s.id = po.supplier_id

        INNER JOIN users u
            ON u.id = po.created_by

        WHERE 1 = 1
    ";

    $params = [];

    /*
    |--------------------------------------------------------------------------
    | Search
    |--------------------------------------------------------------------------
    */

    if ($search !== "") {

        $sql .= "
            AND (
                po.po_number LIKE :search
                OR s.supplier_name LIKE :search
                OR po.reference_number LIKE :search
            )
        ";

        $params[":search"] = "%" . $search . "%";
    }

    /*
    |--------------------------------------------------------------------------
    | Status Filter
    |--------------------------------------------------------------------------
    */

    if ($status !== "") {

        $sql .= "
            AND po.status = :status
        ";

        $params[":status"] = $status;
    }

    $sql .= "
        ORDER BY po.id DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $purchase_orders = $stmt->fetchAll();

} catch (Exception $e) {

    $error = "Unable to load purchase orders.";
    $purchase_orders = [];
}

/*
|--------------------------------------------------------------------------
| Summary Counts
|--------------------------------------------------------------------------
*/

try {

    $summary_stmt = $pdo->query("
        SELECT

            COUNT(*) AS total_orders,

            SUM(
                CASE
                    WHEN status = 'DRAFT'
                    THEN 1
                    ELSE 0
                END
            ) AS draft_orders,

            SUM(
                CASE
                    WHEN status = 'PENDING'
                    THEN 1
                    ELSE 0
                END
            ) AS pending_orders,

            SUM(
                CASE
                    WHEN status = 'APPROVED'
                    THEN 1
                    ELSE 0
                END
            ) AS approved_orders,

            SUM(
                CASE
                    WHEN status = 'PARTIALLY_RECEIVED'
                    THEN 1
                    ELSE 0
                END
            ) AS partially_received_orders,

            SUM(
                CASE
                    WHEN status = 'RECEIVED'
                    THEN 1
                    ELSE 0
                END
            ) AS received_orders,

            SUM(
                CASE
                    WHEN status = 'CANCELLED'
                    THEN 1
                    ELSE 0
                END
            ) AS cancelled_orders

        FROM purchase_orders
    ");

    $summary = $summary_stmt->fetch();

} catch (Exception $e) {

    $summary = [
        "total_orders" => 0,
        "draft_orders" => 0,
        "pending_orders" => 0,
        "approved_orders" => 0,
        "partially_received_orders" => 0,
        "received_orders" => 0,
        "cancelled_orders" => 0
    ];
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>
        Purchase Orders - Inventory Management System
    </title>

    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, sans-serif;
            background: #f4f6f9;
            color: #222;
        }

        /*
        |--------------------------------------------------------------------------
        | Header
        |--------------------------------------------------------------------------
        */

        .header {
            background: #1f2937;
            color: white;
            padding: 18px 30px;
        }

        .header h1 {
            margin: 0;
            font-size: 24px;
        }

        .header p {
            margin: 5px 0 0;
            color: #d1d5db;
        }

        /*
        |--------------------------------------------------------------------------
        | Container
        |--------------------------------------------------------------------------
        */

        .container {
            max-width: 1200px;
            margin: 30px auto;
            padding: 0 20px;
        }

        /*
        |--------------------------------------------------------------------------
        | Back Link
        |--------------------------------------------------------------------------
        */

        .back-link {
            display: inline-block;
            margin-bottom: 20px;
            text-decoration: none;
            color: #2563eb;
            font-weight: bold;
        }

        /*
        |--------------------------------------------------------------------------
        | Top Row
        |--------------------------------------------------------------------------
        */

        .top-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            margin-bottom: 20px;
        }

        .top-row h2 {
            margin: 0;
        }

        /*
        |--------------------------------------------------------------------------
        | Buttons
        |--------------------------------------------------------------------------
        */

        .btn {
            border: none;
            border-radius: 6px;
            padding: 11px 17px;
            font-size: 14px;
            cursor: pointer;
            text-decoration: none;
            display: inline-block;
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

        /*
        |--------------------------------------------------------------------------
        | Purchasing Navigation
        |--------------------------------------------------------------------------
        */

        .purchasing-nav {
            background: white;
            border-radius: 10px;
            padding: 15px;
            margin-bottom: 20px;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.08);
        }

        .purchasing-nav-title {
            font-size: 14px;
            font-weight: bold;
            color: #374151;
            margin-bottom: 12px;
        }

        .purchasing-nav-buttons {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }

        .nav-btn {
            display: inline-block;
            padding: 10px 15px;
            border-radius: 6px;
            text-decoration: none;
            font-size: 14px;
            font-weight: 600;
            background: #6b7280;
            color: white;
        }

        .nav-btn:hover {
            background: #4b5563;
        }

        .nav-btn.active {
            background: #2563eb;
        }

        /*
        |--------------------------------------------------------------------------
        | Summary
        |--------------------------------------------------------------------------
        */

        .summary-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 15px;
            margin-bottom: 25px;
        }

        .summary-card {
            background: white;
            border-radius: 10px;
            padding: 18px;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.08);
        }

        .summary-label {
            color: #6b7280;
            font-size: 13px;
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
            border-radius: 10px;
            padding: 20px;
            margin-bottom: 20px;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.08);
        }

        .filter-form {
            display: grid;
            grid-template-columns: 1fr 220px auto auto;
            gap: 10px;
            align-items: end;
        }

        .form-group {
            margin-bottom: 0;
        }

        label {
            display: block;
            margin-bottom: 7px;
            font-weight: bold;
        }

        input,
        select {
            width: 100%;
            padding: 11px 12px;
            border: 1px solid #d1d5db;
            border-radius: 6px;
            font-size: 14px;
        }

        input:focus,
        select:focus {
            outline: none;
            border-color: #2563eb;
        }

        /*
        |--------------------------------------------------------------------------
        | Table
        |--------------------------------------------------------------------------
        */

        .table-card {
            background: white;
            border-radius: 10px;
            padding: 20px;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.08);
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        th,
        td {
            padding: 12px 10px;
            border-bottom: 1px solid #e5e7eb;
            text-align: left;
            white-space: nowrap;
        }

        th {
            background: #f9fafb;
            font-size: 13px;
        }

        td {
            font-size: 14px;
        }

        tr:hover td {
            background: #f9fafb;
        }

        /*
        |--------------------------------------------------------------------------
        | Status
        |--------------------------------------------------------------------------
        */

        .status {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
        }

        .status-draft {
            background: #e5e7eb;
            color: #374151;
        }

        .status-pending {
            background: #fef3c7;
            color: #92400e;
        }

        .status-approved {
            background: #dbeafe;
            color: #1e40af;
        }

        .status-partial {
            background: #ede9fe;
            color: #5b21b6;
        }

        .status-received {
            background: #dcfce7;
            color: #166534;
        }

        .status-cancelled {
            background: #fee2e2;
            color: #991b1b;
        }

        /*
        |--------------------------------------------------------------------------
        | Messages
        |--------------------------------------------------------------------------
        */

        .empty {
            text-align: center;
            padding: 40px 20px;
            color: #6b7280;
        }

        .message {
            background: #dcfce7;
            color: #166534;
            border: 1px solid #86efac;
            padding: 12px 15px;
            border-radius: 6px;
            margin-bottom: 20px;
        }

        .error {
            background: #fee2e2;
            color: #991b1b;
            border: 1px solid #fca5a5;
            padding: 12px 15px;
            border-radius: 6px;
            margin-bottom: 20px;
        }

        .amount {
            text-align: right;
        }

        /*
        |--------------------------------------------------------------------------
        | Responsive
        |--------------------------------------------------------------------------
        */

        @media (max-width: 900px) {

            .summary-grid {
                grid-template-columns: repeat(2, 1fr);
            }

            .filter-form {
                grid-template-columns: 1fr 1fr;
            }

        }

        @media (max-width: 600px) {

            .container {
                padding: 0 12px;
            }

            .top-row {
                flex-direction: column;
                align-items: stretch;
            }

            .summary-grid {
                grid-template-columns: 1fr;
            }

            .filter-form {
                grid-template-columns: 1fr;
            }

            .btn {
                width: 100%;
                text-align: center;
            }

            .purchasing-nav-buttons {
                flex-direction: column;
            }

            .nav-btn {
                width: 100%;
                text-align: center;
            }

        }

    </style>

</head>

<body>

<div class="header">

    <h1>
        Purchase Orders
    </h1>

    <p>
        Manage supplier purchase orders
    </p>

</div>


<div class="container">

    <!-- Back to Stock Management -->

    <a
        href="../stock/index.php"
        class="back-link"
    >
        ← Back to Stock Management
    </a>


    <!-- Messages -->

    <?php if ($message !== ""): ?>

        <div class="message">
            <?= htmlspecialchars($message) ?>
        </div>

    <?php endif; ?>


    <?php if ($error !== ""): ?>

        <div class="error">
            <?= htmlspecialchars($error) ?>
        </div>

    <?php endif; ?>


    <!-- Page Heading -->

    <div class="top-row">

        <h2>
            Purchase Orders
        </h2>


        <?php if ($isAdmin): ?>

            <a
                href="purchase_order_create.php"
                class="btn btn-primary"
            >
                + Create Purchase Order
            </a>

        <?php endif; ?>

    </div>


    <!-- Purchasing Navigation -->

    <div class="purchasing-nav">

        <div class="purchasing-nav-title">
            Purchasing
        </div>

        <div class="purchasing-nav-buttons">

            <a
                href="purchase_orders.php"
                class="nav-btn active"
            >
                📋 Purchase Orders
            </a>


            <a
                href="goods_received.php"
                class="nav-btn"
            >
                📦 Goods Received
            </a>


            <a
                href="purchase_invoices.php"
                class="nav-btn"
            >
                🧾 Purchase Invoices
            </a>


            <a
                href="purchase_returns.php"
                class="nav-btn"
            >
                ↩️ Purchase Returns
            </a>


            <!-- NEW: Purchase Audit Trail -->

            <a
                href="purchase_audit_log.php"
                class="nav-btn"
            >
                📝 Purchase Audit Trail
            </a>

        </div>

    </div>


    <!-- Summary -->

    <div class="summary-grid">

        <div class="summary-card">

            <div class="summary-label">
                Total Orders
            </div>

            <div class="summary-value">
                <?= (int)($summary["total_orders"] ?? 0) ?>
            </div>

        </div>


        <div class="summary-card">

            <div class="summary-label">
                Draft
            </div>

            <div class="summary-value">
                <?= (int)($summary["draft_orders"] ?? 0) ?>
            </div>

        </div>


        <div class="summary-card">

            <div class="summary-label">
                Pending
            </div>

            <div class="summary-value">
                <?= (int)($summary["pending_orders"] ?? 0) ?>
            </div>

        </div>


        <div class="summary-card">

            <div class="summary-label">
                Approved
            </div>

            <div class="summary-value">
                <?= (int)($summary["approved_orders"] ?? 0) ?>
            </div>

        </div>


        <div class="summary-card">

            <div class="summary-label">
                Partially Received
            </div>

            <div class="summary-value">
                <?= (int)($summary["partially_received_orders"] ?? 0) ?>
            </div>

        </div>


        <div class="summary-card">

            <div class="summary-label">
                Received
            </div>

            <div class="summary-value">
                <?= (int)($summary["received_orders"] ?? 0) ?>
            </div>

        </div>


        <div class="summary-card">

            <div class="summary-label">
                Cancelled
            </div>

            <div class="summary-value">
                <?= (int)($summary["cancelled_orders"] ?? 0) ?>
            </div>

        </div>

    </div>


    <!-- Filters -->

    <div class="filters">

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
                    name="search"
                    id="search"
                    value="<?= htmlspecialchars($search) ?>"
                    placeholder="PO number, supplier or reference"
                >

            </div>


            <div class="form-group">

                <label for="status">
                    Status
                </label>

                <select
                    name="status"
                    id="status"
                >

                    <option value="">
                        All Statuses
                    </option>

                    <?php foreach ($allowed_statuses as $status_option): ?>

                        <option
                            value="<?= htmlspecialchars($status_option) ?>"
                            <?= $status === $status_option ? "selected" : "" ?>
                        >
                            <?= htmlspecialchars(
                                str_replace("_", " ", $status_option)
                            ) ?>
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
                href="purchase_orders.php"
                class="btn btn-secondary"
            >
                Reset
            </a>

        </form>

    </div>


    <!-- Purchase Order Table -->

    <div class="table-card">

        <?php if (empty($purchase_orders)): ?>

            <div class="empty">

                <strong>
                    No purchase orders found.
                </strong>

                <p>
                    Create your first purchase order to get started.
                </p>

            </div>

        <?php else: ?>

            <table>

                <thead>

                    <tr>

                        <th>
                            PO Number
                        </th>

                        <th>
                            Supplier
                        </th>

                        <th>
                            Order Date
                        </th>

                        <th>
                            Expected Date
                        </th>

                        <th>
                            Total
                        </th>

                        <th>
                            Status
                        </th>

                        <th>
                            Created By
                        </th>

                        <th>
                            Action
                        </th>

                    </tr>

                </thead>


                <tbody>

                <?php foreach ($purchase_orders as $po): ?>

                    <?php

                    $status_class = "status-draft";

                    switch ($po["status"]) {

                        case "PENDING":
                            $status_class = "status-pending";
                            break;

                        case "APPROVED":
                            $status_class = "status-approved";
                            break;

                        case "PARTIALLY_RECEIVED":
                            $status_class = "status-partial";
                            break;

                        case "RECEIVED":
                            $status_class = "status-received";
                            break;

                        case "CANCELLED":
                            $status_class = "status-cancelled";
                            break;
                    }

                    ?>

                    <tr>

                        <td>

                            <strong>
                                <?= htmlspecialchars(
                                    $po["po_number"]
                                ) ?>
                            </strong>

                        </td>


                        <td>
                            <?= htmlspecialchars(
                                $po["supplier_name"]
                            ) ?>
                        </td>


                        <td>
                            <?= htmlspecialchars(
                                $po["order_date"]
                            ) ?>
                        </td>


                        <td>

                            <?= $po["expected_date"]
                                ? htmlspecialchars(
                                    $po["expected_date"]
                                )
                                : "—"
                            ?>

                        </td>


                        <td class="amount">

                            <?= htmlspecialchars(
                                $po["currency"]
                            ) ?>

                            <?= number_format(
                                (float)$po["total_amount"],
                                2
                            ) ?>

                        </td>


                        <td>

                            <span
                                class="status <?= $status_class ?>"
                            >

                                <?= htmlspecialchars(
                                    str_replace(
                                        "_",
                                        " ",
                                        $po["status"]
                                    )
                                ) ?>

                            </span>

                        </td>


                        <td>

                            <?= htmlspecialchars(
                                $po["created_by_name"]
                            ) ?>

                        </td>


                        <td>

                            <a
                                href="purchase_order_view.php?id=<?= (int)$po["id"] ?>"
                                class="btn btn-secondary"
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

</body>

</html>