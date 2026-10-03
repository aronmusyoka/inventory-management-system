```php
<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";

$is_admin = isset($_SESSION["role"]) && $_SESSION["role"] === "admin";

/*
|--------------------------------------------------------------------------
| Validate Purchase Order ID
|--------------------------------------------------------------------------
*/

$po_id = filter_input(
    INPUT_GET,
    "id",
    FILTER_VALIDATE_INT
);

if (!$po_id) {

    header("Location: purchase_orders.php?error=invalid_po");
    exit;
}


/*
|--------------------------------------------------------------------------
| Messages
|--------------------------------------------------------------------------
*/

$success = trim($_GET["created"] ?? "") !== ""
    || trim($_GET["submitted"] ?? "") !== ""
    || trim($_GET["approved"] ?? "") !== ""
    || trim($_GET["completed"] ?? "") !== "";

$error = trim($_GET["error"] ?? "");


/*
|--------------------------------------------------------------------------
| Load Purchase Order
|--------------------------------------------------------------------------
*/

$stmt = $pdo->prepare("
    SELECT
        po.*,

        s.supplier_name,
        s.contact_person,
        s.phone AS supplier_phone,
        s.email AS supplier_email,
        s.address AS supplier_address,
        s.tax_pin,

        creator.full_name AS created_by_name,

        approver.full_name AS approved_by_name,

        canceller.full_name AS cancelled_by_name

    FROM purchase_orders po

    INNER JOIN suppliers s
        ON s.id = po.supplier_id

    LEFT JOIN users creator
        ON creator.id = po.created_by

    LEFT JOIN users approver
        ON approver.id = po.approved_by

    LEFT JOIN users canceller
        ON canceller.id = po.cancelled_by

    WHERE po.id = ?

    LIMIT 1
");

$stmt->execute([$po_id]);

$po = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$po) {

    header("Location: purchase_orders.php?error=po_not_found");
    exit;
}


/*
|--------------------------------------------------------------------------
| Load Purchase Order Items
|--------------------------------------------------------------------------
*/

$item_stmt = $pdo->prepare("
    SELECT
        poi.*,

        p.product_name,
        p.sku,
        p.unit

    FROM purchase_order_items poi

    INNER JOIN products p
        ON p.id = poi.product_id

    WHERE poi.purchase_order_id = ?

    ORDER BY poi.id ASC
");

$item_stmt->execute([$po_id]);

$items = $item_stmt->fetchAll(PDO::FETCH_ASSOC);


/*
|--------------------------------------------------------------------------
| Status Display
|--------------------------------------------------------------------------
*/

$status_class = "status-default";

switch ($po["status"]) {

    case "DRAFT":
        $status_class = "status-draft";
        break;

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

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>
        Purchase Order <?= htmlspecialchars($po["po_number"]) ?>
    </title>


    <style>

        * {
            box-sizing: border-box;
        }

        body {

            margin: 0;

            font-family:
                Arial,
                Helvetica,
                sans-serif;

            background: #f4f6f9;

            color: #222;
        }


        .container {

            width: 95%;

            max-width: 1400px;

            margin: 30px auto;
        }


        .top-bar {

            background: #ffffff;

            padding: 20px;

            border-radius: 10px;

            margin-bottom: 20px;

            display: flex;

            justify-content: space-between;

            align-items: center;

            gap: 20px;

            flex-wrap: wrap;

            box-shadow:
                0 2px 8px rgba(0,0,0,0.05);
        }


        .top-bar h1 {

            margin: 0;

            font-size: 28px;
        }


        .top-bar p {

            margin: 6px 0 0;

            color: #6b7280;
        }


        .back-link {

            display: inline-block;

            text-decoration: none;

            background: #374151;

            color: #ffffff;

            padding: 10px 15px;

            border-radius: 6px;
        }


        .back-link:hover {

            background: #1f2937;
        }


        .message {

            padding: 14px 16px;

            border-radius: 7px;

            margin-bottom: 20px;

            font-weight: 600;
        }


        .success {

            background: #d1e7dd;

            color: #0f5132;

            border: 1px solid #badbcc;
        }


        .error {

            background: #f8d7da;

            color: #842029;

            border: 1px solid #f5c2c7;
        }


        .card {

            background: #ffffff;

            border-radius: 10px;

            padding: 22px;

            margin-bottom: 20px;

            box-shadow:
                0 2px 8px rgba(0,0,0,0.05);
        }


        .card h2 {

            margin-top: 0;

            margin-bottom: 18px;

            font-size: 21px;
        }


        .po-header {

            display: grid;

            grid-template-columns:
                repeat(4, 1fr);

            gap: 18px;
        }


        .detail-box {

            background: #f8f9fa;

            border-radius: 7px;

            padding: 14px;
        }


        .detail-label {

            display: block;

            font-size: 12px;

            color: #6b7280;

            margin-bottom: 5px;

            text-transform: uppercase;

            font-weight: bold;
        }


        .detail-value {

            font-size: 15px;

            font-weight: 600;
        }


        .status {

            display: inline-block;

            padding: 6px 11px;

            border-radius: 20px;

            font-size: 12px;

            font-weight: bold;
        }


        .status-draft {

            background: #e5e7eb;

            color: #374151;
        }


        .status-pending {

            background: #fff3cd;

            color: #664d03;
        }


        .status-approved {

            background: #d1e7dd;

            color: #0f5132;
        }


        .status-partial {

            background: #cff4fc;

            color: #055160;
        }


        .status-received {

            background: #d1e7dd;

            color: #0f5132;
        }


        .status-cancelled {

            background: #f8d7da;

            color: #842029;
        }


        .status-default {

            background: #e5e7eb;

            color: #374151;
        }


        .supplier-grid {

            display: grid;

            grid-template-columns:
                repeat(2, 1fr);

            gap: 15px;
        }


        .supplier-detail {

            padding: 8px 0;
        }


        .supplier-detail strong {

            display: inline-block;

            min-width: 130px;
        }


        .table-wrapper {

            overflow-x: auto;
        }


        table {

            width: 100%;

            border-collapse: collapse;

            min-width: 950px;
        }


        th,
        td {

            padding: 11px 10px;

            border-bottom: 1px solid #e5e7eb;

            text-align: left;

            vertical-align: middle;
        }


        th {

            background: #f8f9fa;

            font-size: 13px;

            font-weight: bold;
        }


        td {

            font-size: 14px;
        }


        .text-right {

            text-align: right;
        }


        .totals {

            max-width: 500px;

            margin-left: auto;

            margin-top: 20px;
        }


        .total-row {

            display: flex;

            justify-content: space-between;

            padding: 9px 0;

            border-bottom: 1px solid #e5e7eb;
        }


        .total-row.grand-total {

            font-size: 20px;

            font-weight: bold;

            border-bottom: none;

            padding-top: 15px;
        }


        .notes {

            background: #f8f9fa;

            border-radius: 7px;

            padding: 15px;

            white-space: pre-wrap;

            line-height: 1.6;
        }


        .audit-info {

            display: grid;

            grid-template-columns:
                repeat(3, 1fr);

            gap: 15px;
        }


        .action-bar {

            display: flex;

            gap: 10px;

            flex-wrap: wrap;

            margin-top: 20px;
        }


        .btn {

            display: inline-block;

            border: none;

            border-radius: 6px;

            padding: 11px 17px;

            font-size: 14px;

            font-weight: 600;

            text-decoration: none;

            cursor: pointer;

            transition: 0.2s;
        }


        .btn-primary {

            background: #2563eb;

            color: #ffffff;
        }


        .btn-primary:hover {

            background: #1d4ed8;
        }


        .btn-warning {

            background: #f59e0b;

            color: #ffffff;
        }


        .btn-warning:hover {

            background: #d97706;
        }


        .btn-success {

            background: #198754;

            color: #ffffff;
        }


        .btn-success:hover {

            background: #157347;
        }


        .btn-secondary {

            background: #6b7280;

            color: #ffffff;
        }


        .btn-secondary:hover {

            background: #4b5563;
        }


        .btn-danger {

            background: #dc3545;

            color: #ffffff;
        }


        .btn-danger:hover {

            background: #bb2d3b;
        }


        .empty {

            padding: 25px;

            text-align: center;

            color: #6b7280;
        }


        @media (max-width: 900px) {

            .po-header {

                grid-template-columns:
                    repeat(2, 1fr);
            }

            .audit-info {

                grid-template-columns:
                    repeat(2, 1fr);
            }
        }


        @media (max-width: 600px) {

            .container {

                width: 94%;
            }

            .po-header,
            .supplier-grid,
            .audit-info {

                grid-template-columns: 1fr;
            }

            .top-bar {

                align-items: flex-start;
            }

            .action-bar {

                flex-direction: column;
            }

            .btn {

                width: 100%;

                text-align: center;
            }
        }

    </style>

</head>


<body>

<div class="container">


    <!-- =====================================================
         HEADER
    ====================================================== -->

    <div class="top-bar">

        <div>

            <h1>
                Purchase Order
            </h1>

            <p>
                <?= htmlspecialchars($po["po_number"]) ?>
            </p>

        </div>


        <a
            href="purchase_orders.php"
            class="back-link"
        >
            ← Back to Purchase Orders
        </a>

    </div>


    <!-- =====================================================
         MESSAGES
    ====================================================== -->

    <?php if ($success): ?>

        <div class="message success">

            <?php if (isset($_GET["created"])): ?>

                Purchase order created successfully.

            <?php elseif (isset($_GET["submitted"])): ?>

                Purchase order submitted for approval successfully.

            <?php elseif (isset($_GET["approved"])): ?>

                Purchase order approved successfully.

            <?php elseif (isset($_GET["completed"])): ?>

                Goods Received completed successfully.

            <?php endif; ?>

        </div>

    <?php endif; ?>


    <?php if ($error !== ""): ?>

        <div class="message error">

            <?= htmlspecialchars($error) ?>

        </div>

    <?php endif; ?>


    <!-- =====================================================
         PURCHASE ORDER SUMMARY
    ====================================================== -->

    <div class="card">

        <h2>
            Purchase Order Details
        </h2>


        <div class="po-header">


            <div class="detail-box">

                <span class="detail-label">
                    PO Number
                </span>

                <span class="detail-value">
                    <?= htmlspecialchars($po["po_number"]) ?>
                </span>

            </div>


            <div class="detail-box">

                <span class="detail-label">
                    Order Date
                </span>

                <span class="detail-value">
                    <?= htmlspecialchars($po["order_date"]) ?>
                </span>

            </div>


            <div class="detail-box">

                <span class="detail-label">
                    Expected Date
                </span>

                <span class="detail-value">

                    <?= $po["expected_date"]
                        ? htmlspecialchars($po["expected_date"])
                        : "Not specified"
                    ?>

                </span>

            </div>


            <div class="detail-box">

                <span class="detail-label">
                    Status
                </span>

                <span class="status <?= $status_class ?>">

                    <?= htmlspecialchars($po["status"]) ?>

                </span>

            </div>


            <div class="detail-box">

                <span class="detail-label">
                    Currency
                </span>

                <span class="detail-value">
                    <?= htmlspecialchars($po["currency"]) ?>
                </span>

            </div>


            <div class="detail-box">

                <span class="detail-label">
                    Payment Terms
                </span>

                <span class="detail-value">

                    <?= $po["payment_terms"]
                        ? htmlspecialchars($po["payment_terms"])
                        : "Not specified"
                    ?>

                </span>

            </div>


            <div class="detail-box">

                <span class="detail-label">
                    Shipping Method
                </span>

                <span class="detail-value">

                    <?= $po["shipping_method"]
                        ? htmlspecialchars($po["shipping_method"])
                        : "Not specified"
                    ?>

                </span>

            </div>


            <div class="detail-box">

                <span class="detail-label">
                    Reference Number
                </span>

                <span class="detail-value">

                    <?= $po["reference_number"]
                        ? htmlspecialchars($po["reference_number"])
                        : "None"
                    ?>

                </span>

            </div>

        </div>


        <!-- =================================================
             ACTION BUTTONS
        ================================================== -->

        <div class="action-bar">


            <?php if ($is_admin && $po["status"] === "DRAFT"): ?>

                <a
                    href="purchase_order_edit.php?id=<?= (int)$po["id"] ?>"
                    class="btn btn-primary"
                >
                    Edit Purchase Order
                </a>


                <a
                    href="purchase_order_submit.php?id=<?= (int)$po["id"] ?>"
                    class="btn btn-warning"
                >
                    Submit for Approval
                </a>

            <?php endif; ?>


            <?php if ($is_admin && $po["status"] === "PENDING"): ?>

                <a
                    href="purchase_order_approve.php?id=<?= (int)$po["id"] ?>"
                    class="btn btn-success"
                >
                    Approve Purchase Order
                </a>

            <?php endif; ?>


            <?php if (
                $is_admin &&
                in_array(
                    $po["status"],
                    ["APPROVED", "PARTIALLY_RECEIVED"],
                    true
                )
            ): ?>

                <a
                    href="goods_received_create.php?po_id=<?= (int)$po["id"] ?>"
                    class="btn btn-primary"
                >
                    📦 Create Goods Received
                </a>

            <?php endif; ?>


            <button
                type="button"
                class="btn btn-secondary"
                onclick="window.print()"
            >
                Print Purchase Order
            </button>


        </div>

    </div>


    <!-- =====================================================
         SUPPLIER
    ====================================================== -->

    <div class="card">

        <h2>
            Supplier Information
        </h2>


        <div class="supplier-grid">


            <div>

                <div class="supplier-detail">

                    <strong>
                        Supplier:
                    </strong>

                    <?= htmlspecialchars($po["supplier_name"]) ?>

                </div>


                <div class="supplier-detail">

                    <strong>
                        Contact Person:
                    </strong>

                    <?= $po["contact_person"]
                        ? htmlspecialchars($po["contact_person"])
                        : "Not provided"
                    ?>

                </div>


                <div class="supplier-detail">

                    <strong>
                        Phone:
                    </strong>

                    <?= $po["supplier_phone"]
                        ? htmlspecialchars($po["supplier_phone"])
                        : "Not provided"
                    ?>

                </div>

            </div>


            <div>

                <div class="supplier-detail">

                    <strong>
                        Email:
                    </strong>

                    <?= $po["supplier_email"]
                        ? htmlspecialchars($po["supplier_email"])
                        : "Not provided"
                    ?>

                </div>


                <div class="supplier-detail">

                    <strong>
                        Address:
                    </strong>

                    <?= $po["supplier_address"]
                        ? htmlspecialchars($po["supplier_address"])
                        : "Not provided"
                    ?>

                </div>


                <div class="supplier-detail">

                    <strong>
                        Tax PIN:
                    </strong>

                    <?= $po["tax_pin"]
                        ? htmlspecialchars($po["tax_pin"])
                        : "Not provided"
                    ?>

                </div>

            </div>

        </div>

    </div>


    <!-- =====================================================
         DELIVERY INFORMATION
    ====================================================== -->

    <div class="card">

        <h2>
            Delivery Information
        </h2>


        <div class="supplier-grid">


            <div class="supplier-detail">

                <strong>
                    Delivery Address:
                </strong>

                <?= $po["delivery_address"]
                    ? htmlspecialchars($po["delivery_address"])
                    : "Not specified"
                ?>

            </div>


            <div class="supplier-detail">

                <strong>
                    Shipping Method:
                </strong>

                <?= $po["shipping_method"]
                    ? htmlspecialchars($po["shipping_method"])
                    : "Not specified"
                ?>

            </div>

        </div>

    </div>


    <!-- =====================================================
         ORDER ITEMS
    ====================================================== -->

    <div class="card">

        <h2>
            Order Items
        </h2>


        <?php if (count($items) > 0): ?>

            <div class="table-wrapper">

                <table>

                    <thead>

                        <tr>

                            <th>#</th>

                            <th>Product</th>

                            <th>SKU</th>

                            <th>Description</th>

                            <th class="text-right">
                                Ordered
                            </th>

                            <th class="text-right">
                                Received
                            </th>

                            <th class="text-right">
                                Outstanding
                            </th>

                            <th class="text-right">
                                Unit Price
                            </th>

                            <th class="text-right">
                                Discount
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

                        <?php foreach ($items as $index => $item): ?>

                            <tr>

                                <td>
                                    <?= $index + 1 ?>
                                </td>


                                <td>

                                    <strong>
                                        <?= htmlspecialchars(
                                            $item["product_name"]
                                        ) ?>
                                    </strong>

                                </td>


                                <td>
                                    <?= htmlspecialchars(
                                        $item["sku"]
                                    ) ?>
                                </td>


                                <td>

                                    <?= $item["description"]
                                        ? htmlspecialchars(
                                            $item["description"]
                                        )
                                        : "-"
                                    ?>

                                </td>


                                <td class="text-right">

                                    <?= number_format(
                                        (float)$item["ordered_quantity"],
                                        2
                                    ) ?>

                                    <?= htmlspecialchars(
                                        $item["unit"]
                                    ) ?>

                                </td>


                                <td class="text-right">

                                    <?= number_format(
                                        (float)$item["received_quantity"],
                                        2
                                    ) ?>

                                </td>


                                <td class="text-right">

                                    <?= number_format(
                                        (float)$item["outstanding_quantity"],
                                        2
                                    ) ?>

                                </td>


                                <td class="text-right">

                                    <?= number_format(
                                        (float)$item["unit_price"],
                                        2
                                    ) ?>

                                </td>


                                <td class="text-right">

                                    <?= number_format(
                                        (float)$item["discount_amount"],
                                        2
                                    ) ?>

                                </td>


                                <td class="text-right">

                                    <?= number_format(
                                        (float)$item["tax_amount"],
                                        2
                                    ) ?>

                                </td>


                                <td class="text-right">

                                    <strong>

                                        <?= number_format(
                                            (float)$item["line_total"],
                                            2
                                        ) ?>

                                    </strong>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    </tbody>

                </table>

            </div>


        <?php else: ?>

            <div class="empty">

                No items found on this purchase order.

            </div>

        <?php endif; ?>


        <!-- =================================================
             TOTALS
        ================================================== -->

        <div class="totals">


            <div class="total-row">

                <span>
                    Subtotal
                </span>

                <strong>

                    <?= number_format(
                        (float)$po["subtotal"],
                        2
                    ) ?>

                </strong>

            </div>


            <div class="total-row">

                <span>
                    Discount
                </span>

                <strong>

                    <?= number_format(
                        (float)$po["discount_amount"],
                        2
                    ) ?>

                </strong>

            </div>


            <div class="total-row">

                <span>
                    Tax
                </span>

                <strong>

                    <?= number_format(
                        (float)$po["tax_amount"],
                        2
                    ) ?>

                </strong>

            </div>


            <div class="total-row">

                <span>
                    Shipping
                </span>

                <strong>

                    <?= number_format(
                        (float)$po["shipping_amount"],
                        2
                    ) ?>

                </strong>

            </div>


            <div class="total-row">

                <span>
                    Other Charges
                </span>

                <strong>

                    <?= number_format(
                        (float)$po["other_charges"],
                        2
                    ) ?>

                </strong>

            </div>


            <div class="total-row grand-total">

                <span>
                    Grand Total
                </span>

                <strong>

                    <?= htmlspecialchars(
                        $po["currency"]
                    ) ?>

                    <?= number_format(
                        (float)$po["total_amount"],
                        2
                    ) ?>

                </strong>

            </div>

        </div>

    </div>


    <!-- =====================================================
         NOTES
    ====================================================== -->

    <?php if (trim((string)$po["notes"]) !== ""): ?>

        <div class="card">

            <h2>
                Notes
            </h2>

            <div class="notes">

                <?= htmlspecialchars(
                    $po["notes"]
                ) ?>

            </div>

        </div>

    <?php endif; ?>


    <!-- =====================================================
         AUDIT / APPROVAL INFORMATION
    ====================================================== -->

    <div class="card">

        <h2>
            Purchase Order History
        </h2>


        <div class="audit-info">


            <div class="detail-box">

                <span class="detail-label">
                    Created By
                </span>

                <span class="detail-value">

                    <?= htmlspecialchars(
                        $po["created_by_name"] ?? "Unknown"
                    ) ?>

                </span>

            </div>


            <div class="detail-box">

                <span class="detail-label">
                    Created At
                </span>

                <span class="detail-value">

                    <?= htmlspecialchars(
                        $po["created_at"]
                    ) ?>

                </span>

            </div>


            <div class="detail-box">

                <span class="detail-label">
                    Approved By
                </span>

                <span class="detail-value">

                    <?= $po["approved_by_name"]
                        ? htmlspecialchars(
                            $po["approved_by_name"]
                        )
                        : "Not approved"
                    ?>

                </span>

            </div>


            <div class="detail-box">

                <span class="detail-label">
                    Approved At
                </span>

                <span class="detail-value">

                    <?= $po["approved_at"]
                        ? htmlspecialchars(
                            $po["approved_at"]
                        )
                        : "Not approved"
                    ?>

                </span>

            </div>


            <?php if ($po["status"] === "CANCELLED"): ?>

                <div class="detail-box">

                    <span class="detail-label">
                        Cancelled By
                    </span>

                    <span class="detail-value">

                        <?= $po["cancelled_by_name"]
                            ? htmlspecialchars(
                                $po["cancelled_by_name"]
                            )
                            : "Unknown"
                        ?>

                    </span>

                </div>


                <div class="detail-box">

                    <span class="detail-label">
                        Cancelled At
                    </span>

                    <span class="detail-value">

                        <?= $po["cancelled_at"]
                            ? htmlspecialchars(
                                $po["cancelled_at"]
                            )
                            : "-"
                        ?>

                    </span>

                </div>

            <?php endif; ?>


        </div>

    </div>


</div>


</body>

</html>
```
