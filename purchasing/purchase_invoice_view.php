<?php
require_once "../auth/check_auth.php";
require_once "../config/database.php";

$invoice_id = isset($_GET["id"]) ? (int)$_GET["id"] : 0;

if ($invoice_id <= 0) {
    die("Invalid purchase invoice ID.");
}

/*
|--------------------------------------------------------------------------
| Load Purchase Invoice
|--------------------------------------------------------------------------
*/
$stmt = $pdo->prepare("
    SELECT
        pi.*,
        s.supplier_name,
        s.contact_person,
        s.phone,
        s.email,
        s.address,
        po.po_number,
        grn.grn_number
    FROM purchase_invoices pi
    INNER JOIN suppliers s
        ON s.id = pi.supplier_id
    LEFT JOIN purchase_orders po
        ON po.id = pi.purchase_order_id
    LEFT JOIN goods_received grn
        ON grn.id = pi.goods_received_id
    WHERE pi.id = ?
    LIMIT 1
");

$stmt->execute([$invoice_id]);
$invoice = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$invoice) {
    die("Purchase invoice not found.");
}

/*
|--------------------------------------------------------------------------
| Load Invoice Items
|--------------------------------------------------------------------------
*/
$item_stmt = $pdo->prepare("
    SELECT
        pii.*,
        p.product_name,
        p.sku
    FROM purchase_invoice_items pii
    INNER JOIN products p
        ON p.id = pii.product_id
    WHERE pii.purchase_invoice_id = ?
    ORDER BY pii.id ASC
");

$item_stmt->execute([$invoice_id]);
$items = $item_stmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| Status Class
|--------------------------------------------------------------------------
*/
$status = strtoupper($invoice["status"] ?? "DRAFT");

$status_class = "status-default";

if ($status === "PAID") {
    $status_class = "status-paid";
} elseif ($status === "PARTIALLY_PAID") {
    $status_class = "status-partial";
} elseif ($status === "UNPAID") {
    $status_class = "status-unpaid";
} elseif ($status === "OVERDUE") {
    $status_class = "status-overdue";
} elseif ($status === "CANCELLED") {
    $status_class = "status-cancelled";
}

/*
|--------------------------------------------------------------------------
| Formatting
|--------------------------------------------------------------------------
*/
function money($amount)
{
    return "KES " . number_format((float)$amount, 2);
}

function e($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

$created_message = isset($_GET["created"]) && $_GET["created"] == "1";
$payment_created_message = isset($_GET["payment_created"]) && $_GET["payment_created"] == "1";

$balance_due = (float)$invoice["balance_due"];

$is_admin = isset($_SESSION["role"]) && $_SESSION["role"] === "admin";

/*
|--------------------------------------------------------------------------
| Payment Button
|--------------------------------------------------------------------------
| Show payment button only when:
| - user is admin
| - invoice is not cancelled
| - invoice still has an outstanding balance
|--------------------------------------------------------------------------
*/
$can_record_payment = (
    $is_admin &&
    $status !== "CANCELLED" &&
    $status !== "PAID" &&
    $balance_due > 0
);
?>

<!DOCTYPE html>
<html lang="en">
<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>
        Purchase Invoice <?= e($invoice["invoice_number"]) ?>
    </title>

    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, Helvetica, sans-serif;
            background: #f4f6f8;
            color: #1f2937;
        }

        .container {
            width: 94%;
            max-width: 1200px;
            margin: 30px auto;
        }

        .page-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            margin-bottom: 20px;
        }

        .page-header h1 {
            margin: 0;
            font-size: 28px;
            color: #111827;
        }

        .subtitle {
            margin-top: 5px;
            color: #6b7280;
            font-size: 14px;
        }

        .actions {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
        }

        .btn {
            display: inline-block;
            padding: 10px 15px;
            border-radius: 5px;
            text-decoration: none;
            border: none;
            cursor: pointer;
            font-size: 14px;
            font-weight: 600;
        }

        .btn-secondary {
            background: #6b7280;
            color: white;
        }

        .btn-primary {
            background: #2563eb;
            color: white;
        }

        .btn-success {
            background: #16a34a;
            color: white;
        }

        .btn-warning {
            background: #d97706;
            color: white;
        }

        .btn:hover {
            opacity: 0.9;
        }

        .card {
            background: white;
            border-radius: 8px;
            padding: 20px;
            margin-bottom: 20px;
            box-shadow: 0 1px 4px rgba(0,0,0,0.08);
        }

        .card h2 {
            margin-top: 0;
            margin-bottom: 18px;
            font-size: 18px;
            color: #111827;
        }

        .success-message {
            background: #dcfce7;
            color: #166534;
            border: 1px solid #86efac;
            padding: 12px 15px;
            border-radius: 6px;
            margin-bottom: 20px;
            font-weight: 600;
        }

        .info-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 15px;
        }

        .info-box {
            background: #f8fafc;
            padding: 13px;
            border-radius: 6px;
        }

        .info-label {
            display: block;
            font-size: 12px;
            color: #6b7280;
            margin-bottom: 5px;
        }

        .info-value {
            font-size: 15px;
            font-weight: 600;
            color: #111827;
        }

        .status {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 700;
        }

        .status-paid {
            background: #dcfce7;
            color: #166534;
        }

        .status-partial {
            background: #fef3c7;
            color: #92400e;
        }

        .status-unpaid {
            background: #fee2e2;
            color: #991b1b;
        }

        .status-overdue {
            background: #fce7f3;
            color: #9d174d;
        }

        .status-cancelled {
            background: #e5e7eb;
            color: #374151;
        }

        .status-default {
            background: #e5e7eb;
            color: #374151;
        }

        .supplier-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 15px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        th {
            background: #f1f5f9;
            color: #374151;
            text-align: left;
            padding: 12px;
            font-size: 13px;
            border-bottom: 1px solid #d1d5db;
        }

        td {
            padding: 12px;
            border-bottom: 1px solid #e5e7eb;
            font-size: 14px;
        }

        .text-right {
            text-align: right;
        }

        .totals-wrapper {
            display: flex;
            justify-content: flex-end;
        }

        .totals {
            width: 380px;
        }

        .total-row {
            display: flex;
            justify-content: space-between;
            padding: 9px 0;
            border-bottom: 1px solid #e5e7eb;
        }

        .total-row.grand-total {
            font-size: 18px;
            font-weight: 700;
            border-top: 2px solid #111827;
            border-bottom: 0;
            margin-top: 5px;
            padding-top: 13px;
        }

        .balance {
            color: #b91c1c;
            font-weight: 700;
        }

        .notes {
            white-space: pre-wrap;
            background: #f8fafc;
            padding: 15px;
            border-radius: 6px;
            min-height: 60px;
        }

        .payment-box {
            background: #f0fdf4;
            border: 1px solid #86efac;
            border-radius: 8px;
            padding: 18px;
        }

        .payment-box h2 {
            margin-bottom: 10px;
        }

        .payment-summary {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            flex-wrap: wrap;
        }

        .payment-balance {
            font-size: 22px;
            font-weight: 700;
            color: #b91c1c;
        }

        @media (max-width: 800px) {

            .info-grid,
            .supplier-grid {
                grid-template-columns: 1fr;
            }

            .page-header {
                flex-direction: column;
                align-items: flex-start;
            }

            .totals {
                width: 100%;
            }

            table {
                display: block;
                overflow-x: auto;
            }

        }

        @media print {

            body {
                background: white;
            }

            .actions,
            .success-message,
            .payment-box {
                display: none;
            }

            .container {
                width: 100%;
                margin: 0;
                max-width: none;
            }

            .card {
                box-shadow: none;
                border: 1px solid #ddd;
            }

        }

    </style>

</head>

<body>

<div class="container">

    <!-- HEADER -->

    <div class="page-header">

        <div>

            <h1>Purchase Invoice</h1>

            <div class="subtitle">
                <?= e($invoice["invoice_number"]) ?>
            </div>

        </div>

        <div class="actions">

            <a href="purchase_invoices.php"
               class="btn btn-secondary">
                ← Purchase Invoices
            </a>

            <?php if (!empty($invoice["goods_received_id"])): ?>

                <a href="goods_received_view.php?id=<?= (int)$invoice["goods_received_id"] ?>"
                   class="btn btn-secondary">
                    ← Back to GRN
                </a>

            <?php endif; ?>

            <?php if ($can_record_payment): ?>

                <a href="purchase_payment_create.php?invoice_id=<?= (int)$invoice["id"] ?>"
                   class="btn btn-success">
                    💰 Record Supplier Payment
                </a>

            <?php endif; ?>

            <button type="button"
                    onclick="window.print()"
                    class="btn btn-primary">
                🖨 Print
            </button>

        </div>

    </div>


    <!-- SUCCESS MESSAGES -->

    <?php if ($created_message): ?>

        <div class="success-message">
            ✓ Purchase invoice created successfully.
        </div>

    <?php endif; ?>


    <?php if ($payment_created_message): ?>

        <div class="success-message">
            ✓ Supplier payment recorded successfully.
        </div>

    <?php endif; ?>


    <!-- PAYMENT ACTION -->

    <?php if ($can_record_payment): ?>

        <div class="card">

            <div class="payment-box">

                <h2>Supplier Payment</h2>

                <div class="payment-summary">

                    <div>

                        <div class="info-label">
                            Outstanding Balance
                        </div>

                        <div class="payment-balance">
                            <?= money($invoice["balance_due"]) ?>
                        </div>

                    </div>

                    <div>

                        <a href="purchase_payment_create.php?invoice_id=<?= (int)$invoice["id"] ?>"
                           class="btn btn-success">
                            💰 Record Supplier Payment
                        </a>

                    </div>

                </div>

            </div>

        </div>

    <?php elseif ($status === "PAID"): ?>

        <div class="card">

            <div class="payment-box">

                <h2>Supplier Payment</h2>

                <strong style="color:#166534;">
                    ✓ This invoice has been fully paid.
                </strong>

                <p>
                    Amount Paid:
                    <strong>
                        <?= money($invoice["amount_paid"]) ?>
                    </strong>
                </p>

                <p>
                    Balance Due:
                    <strong>
                        <?= money($invoice["balance_due"]) ?>
                    </strong>
                </p>

            </div>

        </div>

    <?php endif; ?>


    <!-- INVOICE INFORMATION -->

    <div class="card">

        <h2>Invoice Information</h2>

        <div class="info-grid">

            <div class="info-box">

                <span class="info-label">
                    Invoice Number
                </span>

                <span class="info-value">
                    <?= e($invoice["invoice_number"]) ?>
                </span>

            </div>


            <div class="info-box">

                <span class="info-label">
                    Invoice Date
                </span>

                <span class="info-value">
                    <?= e($invoice["invoice_date"]) ?>
                </span>

            </div>


            <div class="info-box">

                <span class="info-label">
                    Due Date
                </span>

                <span class="info-value">

                    <?= !empty($invoice["due_date"])
                        ? e($invoice["due_date"])
                        : "—" ?>

                </span>

            </div>


            <div class="info-box">

                <span class="info-label">
                    Status
                </span>

                <span class="status <?= e($status_class) ?>">
                    <?= e($status) ?>
                </span>

            </div>


            <div class="info-box">

                <span class="info-label">
                    Currency
                </span>

                <span class="info-value">
                    <?= e($invoice["currency"]) ?>
                </span>

            </div>


            <div class="info-box">

                <span class="info-label">
                    Payment Terms
                </span>

                <span class="info-value">

                    <?= !empty($invoice["payment_terms"])
                        ? e($invoice["payment_terms"])
                        : "—" ?>

                </span>

            </div>


            <div class="info-box">

                <span class="info-label">
                    Purchase Order
                </span>

                <span class="info-value">

                    <?= !empty($invoice["po_number"])
                        ? e($invoice["po_number"])
                        : "—" ?>

                </span>

            </div>


            <div class="info-box">

                <span class="info-label">
                    Goods Received Note
                </span>

                <span class="info-value">

                    <?= !empty($invoice["grn_number"])
                        ? e($invoice["grn_number"])
                        : "—" ?>

                </span>

            </div>


            <div class="info-box">

                <span class="info-label">
                    Invoice ID
                </span>

                <span class="info-value">
                    <?= (int)$invoice["id"] ?>
                </span>

            </div>

        </div>

    </div>


    <!-- SUPPLIER INFORMATION -->

    <div class="card">

        <h2>Supplier Information</h2>

        <div class="supplier-grid">

            <div class="info-box">

                <span class="info-label">
                    Supplier
                </span>

                <span class="info-value">
                    <?= e($invoice["supplier_name"]) ?>
                </span>

            </div>


            <div class="info-box">

                <span class="info-label">
                    Contact Person
                </span>

                <span class="info-value">

                    <?= !empty($invoice["contact_person"])
                        ? e($invoice["contact_person"])
                        : "—" ?>

                </span>

            </div>


            <div class="info-box">

                <span class="info-label">
                    Phone
                </span>

                <span class="info-value">

                    <?= !empty($invoice["phone"])
                        ? e($invoice["phone"])
                        : "—" ?>

                </span>

            </div>


            <div class="info-box">

                <span class="info-label">
                    Email
                </span>

                <span class="info-value">

                    <?= !empty($invoice["email"])
                        ? e($invoice["email"])
                        : "—" ?>

                </span>

            </div>


            <div class="info-box"
                 style="grid-column: 1 / -1;">

                <span class="info-label">
                    Address
                </span>

                <span class="info-value">

                    <?= !empty($invoice["address"])
                        ? e($invoice["address"])
                        : "—" ?>

                </span>

            </div>

        </div>

    </div>


    <!-- INVOICE ITEMS -->

    <div class="card">

        <h2>Invoice Items</h2>

        <?php if (empty($items)): ?>

            <p>
                No invoice items found.
            </p>

        <?php else: ?>

            <table>

                <thead>

                    <tr>

                        <th>#</th>
                        <th>Product</th>
                        <th>SKU</th>
                        <th>Description</th>
                        <th class="text-right">Quantity</th>
                        <th class="text-right">Unit Price</th>
                        <th class="text-right">Line Total</th>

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
                                <?= e($item["product_name"]) ?>
                            </strong>
                        </td>

                        <td>
                            <?= e($item["sku"]) ?>
                        </td>

                        <td>

                            <?= !empty($item["description"])
                                ? e($item["description"])
                                : "—" ?>

                        </td>

                        <td class="text-right">

                            <?= number_format(
                                (float)$item["quantity"],
                                2
                            ) ?>

                        </td>

                        <td class="text-right">

                            <?= money($item["unit_price"]) ?>

                        </td>

                        <td class="text-right">

                            <?= money($item["line_total"]) ?>

                        </td>

                    </tr>

                <?php endforeach; ?>

                </tbody>

            </table>

        <?php endif; ?>

    </div>


    <!-- TOTALS -->

    <div class="card">

        <div class="totals-wrapper">

            <div class="totals">

                <div class="total-row">

                    <span>
                        Subtotal
                    </span>

                    <strong>
                        <?= money($invoice["subtotal"]) ?>
                    </strong>

                </div>


                <div class="total-row">

                    <span>
                        Discount
                    </span>

                    <strong>
                        <?= money($invoice["discount_amount"]) ?>
                    </strong>

                </div>


                <div class="total-row">

                    <span>
                        Tax
                    </span>

                    <strong>
                        <?= money($invoice["tax_amount"]) ?>
                    </strong>

                </div>


                <div class="total-row">

                    <span>
                        Other Charges
                    </span>

                    <strong>
                        <?= money($invoice["other_charges"]) ?>
                    </strong>

                </div>


                <div class="total-row grand-total">

                    <span>
                        Total Amount
                    </span>

                    <strong>
                        <?= money($invoice["total_amount"]) ?>
                    </strong>

                </div>


                <div class="total-row">

                    <span>
                        Amount Paid
                    </span>

                    <strong>
                        <?= money($invoice["amount_paid"]) ?>
                    </strong>

                </div>


                <div class="total-row">

                    <span>
                        Balance Due
                    </span>

                    <strong class="balance">
                        <?= money($invoice["balance_due"]) ?>
                    </strong>

                </div>

            </div>

        </div>

    </div>


    <!-- NOTES -->

    <?php if (!empty($invoice["notes"])): ?>

        <div class="card">

            <h2>
                Notes
            </h2>

            <div class="notes">

                <?= e($invoice["notes"]) ?>

            </div>

        </div>

    <?php endif; ?>


</div>

</body>
</html>