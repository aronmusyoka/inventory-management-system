<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";

if (($_SESSION["role"] ?? "") !== "admin") {
    die("Access denied. Only administrators can view purchase returns.");
}

$return_id = isset($_GET["id"]) ? (int)$_GET["id"] : 0;

if ($return_id <= 0) {
    die("Invalid purchase return.");
}

$error = "";
$purchase_return = null;
$items = [];

try {

    /*
    |--------------------------------------------------------------------------
    | Load purchase return
    |--------------------------------------------------------------------------
    */

    $stmt = $pdo->prepare("
        SELECT
            pr.id,
            pr.return_number,
            pr.supplier_id,
            pr.purchase_order_id,
            pr.goods_received_id,
            pr.return_date,
            pr.reason,
            pr.status,
            pr.subtotal,
            pr.tax_amount,
            pr.total_amount,
            pr.notes,
            pr.created_by,
            pr.approved_by,
            pr.approved_at,
            pr.cancelled_by,
            pr.cancelled_at,
            pr.cancellation_reason,
            pr.created_at,
            pr.updated_at,

            s.supplier_name,

            po.po_number,

            gr.grn_number,

            u_created.username AS created_by_username,

            u_approved.username AS approved_by_username,

            u_cancelled.username AS cancelled_by_username

        FROM purchase_returns pr

        INNER JOIN suppliers s
            ON s.id = pr.supplier_id

        LEFT JOIN purchase_orders po
            ON po.id = pr.purchase_order_id

        LEFT JOIN goods_received gr
            ON gr.id = pr.goods_received_id

        LEFT JOIN users u_created
            ON u_created.id = pr.created_by

        LEFT JOIN users u_approved
            ON u_approved.id = pr.approved_by

        LEFT JOIN users u_cancelled
            ON u_cancelled.id = pr.cancelled_by

        WHERE pr.id = ?

        LIMIT 1
    ");

    $stmt->execute([$return_id]);

    $purchase_return = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$purchase_return) {
        die("Purchase return not found.");
    }


    /*
    |--------------------------------------------------------------------------
    | Load return items
    |--------------------------------------------------------------------------
    */

    $stmt = $pdo->prepare("
        SELECT
            pri.id,
            pri.product_id,
            pri.goods_received_item_id,
            pri.batch_id,
            pri.batch_number,
            pri.quantity,
            pri.unit_cost,
            pri.tax_percent,
            pri.tax_amount,
            pri.line_total,
            pri.reason,
            pri.notes,

            p.product_name,
            p.sku,
            p.unit

        FROM purchase_return_items pri

        INNER JOIN products p
            ON p.id = pri.product_id

        WHERE pri.purchase_return_id = ?

        ORDER BY pri.id ASC
    ");

    $stmt->execute([$return_id]);

    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {

    $error = "Unable to load purchase return.";
    $error .= " " . $e->getMessage();
}


/*
|--------------------------------------------------------------------------
| Status helpers
|--------------------------------------------------------------------------
*/

$status = $purchase_return["status"] ?? "";

$status_class = "status-default";

switch ($status) {

    case "DRAFT":
        $status_class = "status-draft";
        break;

    case "PENDING":
        $status_class = "status-pending";
        break;

    case "APPROVED":
        $status_class = "status-approved";
        break;

    case "COMPLETED":
        $status_class = "status-completed";
        break;

    case "CANCELLED":
        $status_class = "status-cancelled";
        break;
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
        Purchase Return
        <?= htmlspecialchars($purchase_return["return_number"] ?? "") ?>
    </title>

    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, Helvetica, sans-serif;
            background: #f4f6f9;
            color: #212529;
        }

        .container {
            width: 95%;
            max-width: 1250px;
            margin: 30px auto;
        }

        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            margin-bottom: 20px;
            flex-wrap: wrap;
        }

        .topbar h1 {
            margin: 0;
            font-size: 28px;
        }

        .buttons {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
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

        .btn-secondary {
            background: #6c757d;
            color: white;
        }

        .btn-primary {
            background: #0d6efd;
            color: white;
        }

        .btn-warning {
            background: #ffc107;
            color: #212529;
        }

        .btn-success {
            background: #198754;
            color: white;
        }

        .btn-danger {
            background: #dc3545;
            color: white;
        }

        .card {
            background: white;
            border-radius: 10px;
            padding: 22px;
            margin-bottom: 20px;
            box-shadow: 0 2px 8px rgba(0,0,0,.08);
        }

        .card h2 {
            margin-top: 0;
            margin-bottom: 18px;
            font-size: 20px;
        }

        .details-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 18px;
        }

        .detail {
            background: #f8f9fa;
            border-radius: 7px;
            padding: 14px;
        }

        .detail-label {
            display: block;
            font-size: 12px;
            color: #6c757d;
            font-weight: bold;
            margin-bottom: 6px;
            text-transform: uppercase;
        }

        .detail-value {
            font-size: 15px;
            font-weight: 600;
        }

        .status {
            display: inline-block;
            padding: 6px 12px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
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

        .status-default {
            background: #e9ecef;
            color: #495057;
        }

        .table-wrapper {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 900px;
        }

        th,
        td {
            padding: 12px;
            border-bottom: 1px solid #dee2e6;
            text-align: left;
            vertical-align: middle;
        }

        th {
            background: #f8f9fa;
            font-size: 13px;
        }

        td {
            font-size: 14px;
        }

        .text-right {
            text-align: right;
        }

        .text-center {
            text-align: center;
        }

        .summary {
            max-width: 450px;
            margin-left: auto;
        }

        .summary-row {
            display: flex;
            justify-content: space-between;
            padding: 11px 0;
            border-bottom: 1px solid #dee2e6;
        }

        .summary-row.total {
            font-size: 20px;
            font-weight: bold;
            border-bottom: none;
            padding-top: 16px;
        }

        .reason-box {
            background: #fff8e1;
            border: 1px solid #ffe69c;
            border-radius: 7px;
            padding: 15px;
        }

        .notes-box {
            background: #f8f9fa;
            border-radius: 7px;
            padding: 15px;
            white-space: pre-wrap;
        }

        .timeline {
            border-left: 3px solid #dee2e6;
            padding-left: 20px;
        }

        .timeline-item {
            margin-bottom: 18px;
        }

        .timeline-title {
            font-weight: bold;
        }

        .timeline-info {
            font-size: 13px;
            color: #6c757d;
            margin-top: 4px;
        }

        .alert {
            padding: 14px 16px;
            border-radius: 7px;
            margin-bottom: 20px;
        }

        .alert-success {
            background: #d1e7dd;
            color: #0f5132;
            border: 1px solid #a3cfbb;
        }

        .alert-danger {
            background: #f8d7da;
            color: #842029;
            border: 1px solid #f1aeb5;
        }

        .workflow-box {
            background: #e7f1ff;
            border: 1px solid #b6d4fe;
            color: #084298;
            padding: 15px;
            border-radius: 7px;
            margin-bottom: 20px;
        }

        .completed-box {
            background: #d1e7dd;
            border: 1px solid #a3cfbb;
            color: #0f5132;
            padding: 15px;
            border-radius: 7px;
            margin-bottom: 20px;
        }

        @media (max-width: 900px) {

            .details-grid {
                grid-template-columns: repeat(2, 1fr);
            }

        }

        @media (max-width: 600px) {

            .details-grid {
                grid-template-columns: 1fr;
            }

            .topbar h1 {
                font-size: 22px;
            }

        }

    </style>

</head>

<body>

<div class="container">


    <!-- TOP BAR -->

    <div class="topbar">

        <div>

            <h1>
                ↩️ Purchase Return
            </h1>

            <div style="margin-top:7px; color:#6c757d;">

                <?= htmlspecialchars(
                    $purchase_return["return_number"]
                ) ?>

            </div>

        </div>


        <div class="buttons">

            <a
                href="purchase_returns.php"
                class="btn btn-secondary"
            >
                ← Back to Purchase Returns
            </a>


            <?php if ($status === "DRAFT"): ?>

                <a
                    href="purchase_return_submit.php?id=<?= (int)$return_id ?>"
                    class="btn btn-primary"
                >
                    📤 Submit for Approval
                </a>


            <?php elseif ($status === "PENDING"): ?>

                <a
                    href="purchase_return_approve.php?id=<?= (int)$return_id ?>"
                    class="btn btn-success"
                    onclick="return confirm('Are you sure you want to approve this purchase return?');"
                >
                    ✅ Approve Purchase Return
                </a>


            <?php elseif ($status === "APPROVED"): ?>

                <a
                    href="purchase_return_complete.php?id=<?= (int)$return_id ?>"
                    class="btn btn-success"
                    onclick="return confirm('Are you sure you want to complete this purchase return? This will reduce product and batch stock.');"
                >
                    📦 Complete Purchase Return
                </a>

            <?php endif; ?>

        </div>

    </div>


    <?php if ($error !== ""): ?>

        <div class="alert alert-danger">

            <?= htmlspecialchars($error) ?>

        </div>

    <?php endif; ?>


    <?php if (
        isset($_GET["created"]) &&
        $_GET["created"] == "1"
    ): ?>

        <div class="alert alert-success">

            Purchase return created successfully.

        </div>

    <?php endif; ?>


    <?php if (
        isset($_GET["submitted"]) &&
        $_GET["submitted"] == "1"
    ): ?>

        <div class="alert alert-success">

            Purchase return submitted for approval successfully.

        </div>

    <?php endif; ?>


    <?php if (
        isset($_GET["approved"]) &&
        $_GET["approved"] == "1"
    ): ?>

        <div class="alert alert-success">

            Purchase return approved successfully.

        </div>

    <?php endif; ?>


    <?php if (
        isset($_GET["completed"]) &&
        $_GET["completed"] == "1"
    ): ?>

        <div class="alert alert-success">

            <strong>
                Purchase return completed successfully.
            </strong>

            <br>

            Product stock, batch stock and stock movement
            have been updated.

        </div>

    <?php endif; ?>


    <!-- WORKFLOW -->

    <?php if ($status !== "COMPLETED"): ?>

        <div class="workflow-box">

            <strong>Purchase Return Workflow:</strong>

            DRAFT
            →
            PENDING
            →
            APPROVED
            →
            COMPLETED

            <br><br>

            <strong>
                Stock is only changed when the return is COMPLETED.
            </strong>

        </div>

    <?php else: ?>

        <div class="completed-box">

            <strong>✓ Purchase Return Completed</strong>

            <br><br>

            This purchase return has been completed and the
            corresponding product and batch stock has been reduced.

        </div>

    <?php endif; ?>


    <!-- RETURN INFORMATION -->

    <div class="card">

        <h2>
            Purchase Return Information
        </h2>

        <div class="details-grid">


            <div class="detail">

                <span class="detail-label">
                    Return Number
                </span>

                <span class="detail-value">

                    <?= htmlspecialchars(
                        $purchase_return["return_number"]
                    ) ?>

                </span>

            </div>


            <div class="detail">

                <span class="detail-label">
                    Return Date
                </span>

                <span class="detail-value">

                    <?= htmlspecialchars(
                        $purchase_return["return_date"]
                    ) ?>

                </span>

            </div>


            <div class="detail">

                <span class="detail-label">
                    Status
                </span>

                <span class="status <?= htmlspecialchars(
                    $status_class
                ) ?>">

                    <?= htmlspecialchars($status) ?>

                </span>

            </div>


            <div class="detail">

                <span class="detail-label">
                    Supplier
                </span>

                <span class="detail-value">

                    <?= htmlspecialchars(
                        $purchase_return["supplier_name"]
                    ) ?>

                </span>

            </div>


            <div class="detail">

                <span class="detail-label">
                    Purchase Order
                </span>

                <span class="detail-value">

                    <?php if (
                        !empty($purchase_return["po_number"])
                    ): ?>

                        <?= htmlspecialchars(
                            $purchase_return["po_number"]
                        ) ?>

                    <?php else: ?>

                        —

                    <?php endif; ?>

                </span>

            </div>


            <div class="detail">

                <span class="detail-label">
                    Goods Received Note
                </span>

                <span class="detail-value">

                    <?php if (
                        !empty($purchase_return["grn_number"])
                    ): ?>

                        <?= htmlspecialchars(
                            $purchase_return["grn_number"]
                        ) ?>

                    <?php else: ?>

                        —

                    <?php endif; ?>

                </span>

            </div>


            <div class="detail">

                <span class="detail-label">
                    Created By
                </span>

                <span class="detail-value">

                    <?= htmlspecialchars(
                        $purchase_return["created_by_username"] ?? "—"
                    ) ?>

                </span>

            </div>


            <div class="detail">

                <span class="detail-label">
                    Created At
                </span>

                <span class="detail-value">

                    <?= htmlspecialchars(
                        $purchase_return["created_at"] ?? "—"
                    ) ?>

                </span>

            </div>


            <?php if (
                $status === "APPROVED" ||
                $status === "COMPLETED"
            ): ?>

                <div class="detail">

                    <span class="detail-label">
                        Approved By
                    </span>

                    <span class="detail-value">

                        <?= htmlspecialchars(
                            $purchase_return["approved_by_username"] ?? "—"
                        ) ?>

                    </span>

                </div>

            <?php endif; ?>


            <?php if ($status === "CANCELLED"): ?>

                <div class="detail">

                    <span class="detail-label">
                        Cancelled By
                    </span>

                    <span class="detail-value">

                        <?= htmlspecialchars(
                            $purchase_return["cancelled_by_username"] ?? "—"
                        ) ?>

                    </span>

                </div>

            <?php endif; ?>

        </div>

    </div>


    <!-- REASON -->

    <div class="card">

        <h2>
            Reason for Return
        </h2>

        <div class="reason-box">

            <?= nl2br(
                htmlspecialchars(
                    $purchase_return["reason"] ?? ""
                )
            ) ?>

        </div>

    </div>


    <!-- ITEMS -->

    <div class="card">

        <h2>
            Returned Items
        </h2>

        <div class="table-wrapper">

            <table>

                <thead>

                    <tr>

                        <th>#</th>

                        <th>Product</th>

                        <th>SKU</th>

                        <th>Batch</th>

                        <th class="text-right">
                            Quantity
                        </th>

                        <th>Unit</th>

                        <th class="text-right">
                            Unit Cost
                        </th>

                        <th class="text-right">
                            Tax %
                        </th>

                        <th class="text-right">
                            Tax
                        </th>

                        <th class="text-right">
                            Line Total
                        </th>

                    </tr>

                </thead>

                <tbody>

                <?php if (count($items) > 0): ?>

                    <?php foreach (
                        $items as $index => $item
                    ): ?>

                        <tr>

                            <td>
                                <?= $index + 1 ?>
                            </td>

                            <td>

                                <?= htmlspecialchars(
                                    $item["product_name"]
                                ) ?>

                            </td>

                            <td>

                                <?= htmlspecialchars(
                                    $item["sku"] ?? "—"
                                ) ?>

                            </td>

                            <td>

                                <?= htmlspecialchars(
                                    $item["batch_number"]
                                ) ?>

                            </td>

                            <td class="text-right">

                                <?= number_format(
                                    (float)$item["quantity"],
                                    2
                                ) ?>

                            </td>

                            <td>

                                <?= htmlspecialchars(
                                    $item["unit"] ?? "—"
                                ) ?>

                            </td>

                            <td class="text-right">

                                KES
                                <?= number_format(
                                    (float)$item["unit_cost"],
                                    2
                                ) ?>

                            </td>

                            <td class="text-right">

                                <?= number_format(
                                    (float)$item["tax_percent"],
                                    2
                                ) ?>%

                            </td>

                            <td class="text-right">

                                KES
                                <?= number_format(
                                    (float)$item["tax_amount"],
                                    2
                                ) ?>

                            </td>

                            <td class="text-right">

                                KES
                                <?= number_format(
                                    (float)$item["line_total"],
                                    2
                                ) ?>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>

                        <td
                            colspan="10"
                            class="text-center"
                        >
                            No return items found.
                        </td>

                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>


    <!-- TOTALS -->

    <div class="card">

        <h2>
            Financial Summary
        </h2>

        <div class="summary">

            <div class="summary-row">

                <span>
                    Subtotal
                </span>

                <strong>

                    KES
                    <?= number_format(
                        (float)$purchase_return["subtotal"],
                        2
                    ) ?>

                </strong>

            </div>


            <div class="summary-row">

                <span>
                    Tax
                </span>

                <strong>

                    KES
                    <?= number_format(
                        (float)$purchase_return["tax_amount"],
                        2
                    ) ?>

                </strong>

            </div>


            <div class="summary-row total">

                <span>
                    Total
                </span>

                <strong>

                    KES
                    <?= number_format(
                        (float)$purchase_return["total_amount"],
                        2
                    ) ?>

                </strong>

            </div>

        </div>

    </div>


    <!-- NOTES -->

    <?php if (
        !empty($purchase_return["notes"])
    ): ?>

        <div class="card">

            <h2>
                Notes
            </h2>

            <div class="notes-box">

                <?= nl2br(
                    htmlspecialchars(
                        $purchase_return["notes"]
                    )
                ) ?>

            </div>

        </div>

    <?php endif; ?>


    <!-- APPROVAL INFORMATION -->

    <?php if (
        $status === "APPROVED" ||
        $status === "COMPLETED"
    ): ?>

        <div class="card">

            <h2>
                Approval Information
            </h2>

            <div class="timeline">

                <div class="timeline-item">

                    <div class="timeline-title">

                        Purchase Return Approved

                    </div>

                    <div class="timeline-info">

                        Approved by:

                        <?= htmlspecialchars(
                            $purchase_return[
                                "approved_by_username"
                            ] ?? "—"
                        ) ?>

                        <br>

                        Date:

                        <?= htmlspecialchars(
                            $purchase_return[
                                "approved_at"
                            ] ?? "—"
                        ) ?>

                    </div>

                </div>

            </div>

        </div>

    <?php endif; ?>


    <!-- COMPLETION INFORMATION -->

    <?php if ($status === "COMPLETED"): ?>

        <div class="card">

            <h2>
                Completion Information
            </h2>

            <div class="timeline">

                <div class="timeline-item">

                    <div class="timeline-title">

                        Purchase Return Completed

                    </div>

                    <div class="timeline-info">

                        Stock was reduced from the
                        product and selected batch.

                        <br><br>

                        The transaction was recorded in
                        stock history.

                    </div>

                </div>

            </div>

        </div>

    <?php endif; ?>


    <!-- CANCEL INFORMATION -->

    <?php if ($status === "CANCELLED"): ?>

        <div class="card">

            <h2>
                Cancellation Information
            </h2>

            <div class="reason-box">

                <strong>
                    Cancellation Reason:
                </strong>

                <br><br>

                <?= nl2br(
                    htmlspecialchars(
                        $purchase_return[
                            "cancellation_reason"
                        ] ?? "—"
                    )
                ) ?>

                <br><br>

                <strong>
                    Cancelled By:
                </strong>

                <?= htmlspecialchars(
                    $purchase_return[
                        "cancelled_by_username"
                    ] ?? "—"
                ) ?>

                <br>

                <strong>
                    Cancelled At:
                </strong>

                <?= htmlspecialchars(
                    $purchase_return[
                        "cancelled_at"
                    ] ?? "—"
                ) ?>

            </div>

        </div>

    <?php endif; ?>


    <!-- BOTTOM ACTIONS -->

    <div class="card">

        <div class="buttons">

            <a
                href="purchase_returns.php"
                class="btn btn-secondary"
            >
                ← Back to Purchase Returns
            </a>


            <?php if ($status === "DRAFT"): ?>

                <a
                    href="purchase_return_submit.php?id=<?= (int)$return_id ?>"
                    class="btn btn-primary"
                >
                    📤 Submit for Approval
                </a>


            <?php elseif ($status === "PENDING"): ?>

                <a
                    href="purchase_return_approve.php?id=<?= (int)$return_id ?>"
                    class="btn btn-success"
                    onclick="return confirm('Are you sure you want to approve this purchase return?');"
                >
                    ✅ Approve Purchase Return
                </a>


            <?php elseif ($status === "APPROVED"): ?>

                <a
                    href="purchase_return_complete.php?id=<?= (int)$return_id ?>"
                    class="btn btn-success"
                    onclick="return confirm('Are you sure you want to complete this purchase return? This will reduce product and batch stock.');"
                >
                    📦 Complete Purchase Return
                </a>

            <?php endif; ?>

        </div>

    </div>

</div>

</body>

</html>