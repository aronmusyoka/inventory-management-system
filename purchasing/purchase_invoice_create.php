<?php
require_once "../auth/check_auth.php";
require_once "../config/database.php";

/*
|--------------------------------------------------------------------------
| Purchase Invoice Creation
|--------------------------------------------------------------------------
| Creates a supplier invoice from a COMPLETED GRN.
| Stock is NOT changed here. Stock was already updated when the GRN
| was completed.
|
| Audit Trail:
| Records PURCHASE_INVOICE / CREATED after the invoice and its items
| are successfully inserted.
|--------------------------------------------------------------------------
*/

$is_admin = isset($_SESSION["role"]) && $_SESSION["role"] === "admin";

if (!$is_admin) {
    die("Access denied. Only administrators can create purchase invoices.");
}

$grn_id = filter_input(INPUT_GET, "grn_id", FILTER_VALIDATE_INT);

if (!$grn_id) {
    die("Invalid Goods Received ID.");
}

$error = "";
$success = "";


/*
|--------------------------------------------------------------------------
| LOAD GRN
|--------------------------------------------------------------------------
*/

$stmt = $pdo->prepare("
    SELECT
        gr.*,
        po.po_number,
        po.order_date,
        s.supplier_name,
        s.contact_person,
        s.phone,
        s.email
    FROM goods_received gr
    INNER JOIN purchase_orders po
        ON po.id = gr.purchase_order_id
    INNER JOIN suppliers s
        ON s.id = gr.supplier_id
    WHERE gr.id = ?
    LIMIT 1
");

$stmt->execute([$grn_id]);

$grn = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$grn) {
    die("Goods Received Note not found.");
}


/*
|--------------------------------------------------------------------------
| GRN MUST BE COMPLETED
|--------------------------------------------------------------------------
*/

if ($grn["status"] !== "COMPLETED") {
    die(
        "This GRN is not completed. " .
        "A purchase invoice can only be created from a completed GRN."
    );
}


/*
|--------------------------------------------------------------------------
| CHECK EXISTING INVOICE
|--------------------------------------------------------------------------
*/

$stmt = $pdo->prepare("
    SELECT
        id,
        invoice_number,
        status
    FROM purchase_invoices
    WHERE goods_received_id = ?
      AND status <> 'CANCELLED'
    ORDER BY id DESC
    LIMIT 1
");

$stmt->execute([$grn_id]);

$existing_invoice = $stmt->fetch(PDO::FETCH_ASSOC);

if ($existing_invoice) {

    header(
        "Location: purchase_invoice_view.php?id=" .
        (int)$existing_invoice["id"]
    );

    exit;
}


/*
|--------------------------------------------------------------------------
| LOAD GRN ITEMS
|--------------------------------------------------------------------------
*/

$stmt = $pdo->prepare("
    SELECT
        gri.*,
        p.product_name,
        p.sku,
        p.unit
    FROM goods_received_items gri
    INNER JOIN products p
        ON p.id = gri.product_id
    WHERE gri.goods_received_id = ?
    ORDER BY gri.id ASC
");

$stmt->execute([$grn_id]);

$items = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (!$items) {
    die("This GRN has no received items.");
}


/*
|--------------------------------------------------------------------------
| DEFAULT VALUES
|--------------------------------------------------------------------------
*/

$invoice_date = date("Y-m-d");

$due_date = "";

$payment_terms = "";

$discount_amount = 0;

$other_charges = 0;

$tax_amount = 0;

$notes = "";

$invoice_number = "";


/*
|--------------------------------------------------------------------------
| CALCULATE DEFAULT SUBTOTAL
|--------------------------------------------------------------------------
*/

$subtotal = 0;

foreach ($items as $item) {

    $accepted_quantity = (float)$item["accepted_quantity"];

    $unit_cost = (float)$item["unit_cost"];

    $subtotal += $accepted_quantity * $unit_cost;
}


/*
|--------------------------------------------------------------------------
| POST - CREATE INVOICE
|--------------------------------------------------------------------------
*/

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $invoice_number = trim(
        $_POST["invoice_number"] ?? ""
    );

    $invoice_date = trim(
        $_POST["invoice_date"] ?? ""
    );

    $due_date = trim(
        $_POST["due_date"] ?? ""
    );

    $payment_terms = trim(
        $_POST["payment_terms"] ?? ""
    );

    $discount_amount = (float)(
        $_POST["discount_amount"] ?? 0
    );

    $other_charges = (float)(
        $_POST["other_charges"] ?? 0
    );

    $tax_amount = (float)(
        $_POST["tax_amount"] ?? 0
    );

    $notes = trim(
        $_POST["notes"] ?? ""
    );


    /*
    |--------------------------------------------------------------------------
    | VALIDATION
    |--------------------------------------------------------------------------
    */

    if ($invoice_number === "") {

        $error = "Supplier invoice number is required.";

    } elseif ($invoice_date === "") {

        $error = "Invoice date is required.";

    } elseif ($discount_amount < 0) {

        $error = "Discount cannot be negative.";

    } elseif ($other_charges < 0) {

        $error = "Other charges cannot be negative.";

    } elseif ($tax_amount < 0) {

        $error = "Tax amount cannot be negative.";
    }


    /*
    |--------------------------------------------------------------------------
    | CHECK DUPLICATE INVOICE NUMBER
    |--------------------------------------------------------------------------
    */

    if ($error === "") {

        $stmt = $pdo->prepare("
            SELECT id
            FROM purchase_invoices
            WHERE invoice_number = ?
            LIMIT 1
        ");

        $stmt->execute([
            $invoice_number
        ]);

        if ($stmt->fetch()) {

            $error =
                "An invoice with this invoice number already exists.";
        }
    }


    /*
    |--------------------------------------------------------------------------
    | CREATE INVOICE
    |--------------------------------------------------------------------------
    */

    if ($error === "") {

        try {

            $pdo->beginTransaction();


            /*
            |--------------------------------------------------------------------------
            | LOCK GRN
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                SELECT
                    id,
                    grn_number,
                    status,
                    supplier_id,
                    purchase_order_id
                FROM goods_received
                WHERE id = ?
                FOR UPDATE
            ");

            $stmt->execute([$grn_id]);

            $locked_grn = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$locked_grn) {

                throw new Exception(
                    "Goods Received Note not found."
                );
            }


            if ($locked_grn["status"] !== "COMPLETED") {

                throw new Exception(
                    "This GRN is no longer completed."
                );
            }


            /*
            |--------------------------------------------------------------------------
            | CHECK FOR EXISTING INVOICE AGAIN
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                SELECT id
                FROM purchase_invoices
                WHERE goods_received_id = ?
                  AND status <> 'CANCELLED'
                LIMIT 1
                FOR UPDATE
            ");

            $stmt->execute([$grn_id]);

            if ($stmt->fetch()) {

                throw new Exception(
                    "A purchase invoice already exists for this GRN."
                );
            }


            /*
            |--------------------------------------------------------------------------
            | FINAL TOTAL
            |--------------------------------------------------------------------------
            */

            $total_amount =
                $subtotal
                - $discount_amount
                + $tax_amount
                + $other_charges;


            if ($total_amount < 0) {

                throw new Exception(
                    "Invoice total cannot be negative."
                );
            }


            /*
            |--------------------------------------------------------------------------
            | INSERT INVOICE
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                INSERT INTO purchase_invoices
                (
                    invoice_number,
                    supplier_id,
                    purchase_order_id,
                    goods_received_id,
                    invoice_date,
                    due_date,
                    currency,
                    subtotal,
                    discount_amount,
                    tax_amount,
                    other_charges,
                    total_amount,
                    amount_paid,
                    balance_due,
                    status,
                    payment_terms,
                    notes,
                    created_by
                )
                VALUES
                (
                    ?, ?, ?, ?, ?, ?, 'KES',
                    ?, ?, ?, ?, ?,
                    0,
                    ?,
                    'UNPAID',
                    ?, ?, ?
                )
            ");

            $stmt->execute([

                $invoice_number,

                $locked_grn["supplier_id"],

                $locked_grn["purchase_order_id"],

                $grn_id,

                $invoice_date,

                $due_date !== ""
                    ? $due_date
                    : null,

                $subtotal,

                $discount_amount,

                $tax_amount,

                $other_charges,

                $total_amount,

                $total_amount,

                $payment_terms !== ""
                    ? $payment_terms
                    : null,

                $notes !== ""
                    ? $notes
                    : null,

                $_SESSION["user_id"]

            ]);


            $invoice_id = (int)$pdo->lastInsertId();


            /*
            |--------------------------------------------------------------------------
            | INSERT INVOICE ITEMS
            |--------------------------------------------------------------------------
            */

            $item_stmt = $pdo->prepare("
                INSERT INTO purchase_invoice_items
                (
                    purchase_invoice_id,
                    purchase_order_item_id,
                    goods_received_item_id,
                    product_id,
                    description,
                    quantity,
                    unit_price,
                    discount_percent,
                    discount_amount,
                    tax_percent,
                    tax_amount,
                    line_total,
                    notes
                )
                VALUES
                (
                    ?, ?, ?, ?, ?, ?, ?,
                    0,
                    0,
                    0,
                    0,
                    ?,
                    ?
                )
            ");


            foreach ($items as $item) {

                $quantity =
                    (float)$item["accepted_quantity"];

                $unit_price =
                    (float)$item["unit_cost"];

                $line_total =
                    $quantity * $unit_price;


                $description =
                    $item["product_name"];

                if (!empty($item["sku"])) {

                    $description .=
                        " - SKU: " .
                        $item["sku"];
                }


                $item_stmt->execute([

                    $invoice_id,

                    $item["purchase_order_item_id"]
                        ?? null,

                    $item["id"],

                    $item["product_id"],

                    $description,

                    $quantity,

                    $unit_price,

                    $line_total,

                    $item["notes"] ?? null

                ]);
            }


            /*
            |--------------------------------------------------------------------------
            | PURCHASE AUDIT TRAIL
            |--------------------------------------------------------------------------
            */

            $audit_description =
                "Purchase invoice " .
                $invoice_number .
                " created for GRN " .
                $locked_grn["grn_number"] .
                ". Total amount: KES " .
                number_format($total_amount, 2) .
                ".";


            $old_values = json_encode(
                [
                    "status" => null,
                    "amount_paid" => 0,
                    "balance_due" => 0
                ],
                JSON_UNESCAPED_UNICODE
            );


            $new_values = json_encode(
                [
                    "invoice_number" => $invoice_number,
                    "supplier_id" =>
                        (int)$locked_grn["supplier_id"],
                    "purchase_order_id" =>
                        (int)$locked_grn["purchase_order_id"],
                    "goods_received_id" =>
                        $grn_id,
                    "subtotal" =>
                        $subtotal,
                    "discount_amount" =>
                        $discount_amount,
                    "tax_amount" =>
                        $tax_amount,
                    "other_charges" =>
                        $other_charges,
                    "total_amount" =>
                        $total_amount,
                    "amount_paid" =>
                        0,
                    "balance_due" =>
                        $total_amount,
                    "status" =>
                        "UNPAID"
                ],
                JSON_UNESCAPED_UNICODE
            );


            $audit_stmt = $pdo->prepare("
                INSERT INTO purchase_audit_log
                (
                    entity_type,
                    entity_id,
                    action,
                    description,
                    old_values,
                    new_values,
                    performed_by
                )
                VALUES
                (
                    'PURCHASE_INVOICE',
                    ?,
                    'CREATED',
                    ?,
                    ?,
                    ?,
                    ?
                )
            ");


            $audit_stmt->execute(
                [
                    $invoice_id,
                    $audit_description,
                    $old_values,
                    $new_values,
                    $_SESSION["user_id"]
                ]
            );


            /*
            |--------------------------------------------------------------------------
            | COMMIT
            |--------------------------------------------------------------------------
            */

            $pdo->commit();


            /*
            |--------------------------------------------------------------------------
            | REDIRECT TO INVOICE
            |--------------------------------------------------------------------------
            */

            header(
                "Location: purchase_invoice_view.php?id=" .
                $invoice_id .
                "&created=1"
            );

            exit;

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {

                $pdo->rollBack();
            }

            $error =
                "Unable to create purchase invoice: " .
                $e->getMessage();
        }
    }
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
    Create Purchase Invoice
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

.container {
    width: 95%;
    max-width: 1400px;
    margin: 30px auto;
}

.header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 25px;
}

.header h1 {
    margin: 0 0 6px;
}

.header p {
    margin: 0;
    color: #666;
}

.buttons {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
}

.btn {
    display: inline-block;
    padding: 10px 16px;
    border-radius: 5px;
    text-decoration: none;
    border: none;
    cursor: pointer;
    font-size: 14px;
    font-weight: 600;
}

.btn-back {
    background: #6c757d;
    color: white;
}

.btn-save {
    background: #198754;
    color: white;
}

.btn-save:hover {
    background: #157347;
}

.card {
    background: white;
    border-radius: 8px;
    padding: 22px;
    margin-bottom: 20px;
    box-shadow: 0 2px 8px rgba(0,0,0,0.08);
}

.card h2 {
    margin-top: 0;
    margin-bottom: 18px;
    font-size: 20px;
}

.info-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 15px;
}

.info-item {
    background: #f8f9fa;
    padding: 13px;
    border-radius: 5px;
}

.info-label {
    color: #666;
    font-size: 12px;
    margin-bottom: 5px;
}

.info-value {
    font-weight: bold;
}

.form-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 18px;
}

.form-group {
    margin-bottom: 5px;
}

.form-group label {
    display: block;
    margin-bottom: 7px;
    font-size: 13px;
    font-weight: bold;
}

input,
textarea {
    width: 100%;
    padding: 11px;
    border: 1px solid #ced4da;
    border-radius: 5px;
    font-size: 14px;
    background: white;
}

textarea {
    min-height: 100px;
    resize: vertical;
}

.full-width {
    grid-column: 1 / -1;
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
    padding: 11px;
    border-bottom: 1px solid #ddd;
    text-align: left;
}

th {
    background: #f1f3f5;
}

.text-right {
    text-align: right;
}

.total-box {
    max-width: 500px;
    margin-left: auto;
}

.total-row {
    display: flex;
    justify-content: space-between;
    padding: 10px 0;
    border-bottom: 1px solid #ddd;
}

.total-row.final {
    font-size: 20px;
    font-weight: bold;
    border-bottom: none;
    padding-top: 15px;
}

.error {
    background: #f8d7da;
    color: #842029;
    border: 1px solid #f1aeb5;
    padding: 14px;
    border-radius: 5px;
    margin-bottom: 20px;
}

.notice {
    background: #cff4fc;
    color: #055160;
    border: 1px solid #b6effb;
    padding: 14px;
    border-radius: 5px;
    margin-bottom: 20px;
}

@media (max-width: 900px) {

    .info-grid,
    .form-grid {
        grid-template-columns: 1fr;
    }

    .header {
        flex-direction: column;
        align-items: flex-start;
        gap: 15px;
    }

}

</style>

</head>

<body>

<div class="container">

    <!-- HEADER -->

    <div class="header">

        <div>

            <h1>
                Create Purchase Invoice
            </h1>

            <p>
                Create supplier invoice from completed GRN.
            </p>

        </div>

        <div class="buttons">

            <a
                href="goods_received_view.php?id=<?= (int)$grn_id ?>"
                class="btn btn-back"
            >
                ← Back to GRN
            </a>

        </div>

    </div>


    <?php if ($error): ?>

        <div class="error">
            <?= htmlspecialchars($error) ?>
        </div>

    <?php endif; ?>


    <!-- GRN / SUPPLIER -->

    <div class="card">

        <h2>
            GRN and Supplier Information
        </h2>

        <div class="info-grid">

            <div class="info-item">

                <div class="info-label">
                    GRN Number
                </div>

                <div class="info-value">

                    <?= htmlspecialchars(
                        $grn["grn_number"]
                    ) ?>

                </div>

            </div>


            <div class="info-item">

                <div class="info-label">
                    Purchase Order
                </div>

                <div class="info-value">

                    <?= htmlspecialchars(
                        $grn["po_number"]
                    ) ?>

                </div>

            </div>


            <div class="info-item">

                <div class="info-label">
                    Supplier
                </div>

                <div class="info-value">

                    <?= htmlspecialchars(
                        $grn["supplier_name"]
                    ) ?>

                </div>

            </div>


            <div class="info-item">

                <div class="info-label">
                    Supplier Contact
                </div>

                <div class="info-value">

                    <?= htmlspecialchars(
                        $grn["contact_person"] ?: "—"
                    ) ?>

                </div>

            </div>


            <div class="info-item">

                <div class="info-label">
                    Phone
                </div>

                <div class="info-value">

                    <?= htmlspecialchars(
                        $grn["phone"] ?: "—"
                    ) ?>

                </div>

            </div>


            <div class="info-item">

                <div class="info-label">
                    GRN Status
                </div>

                <div class="info-value">

                    <?= htmlspecialchars(
                        $grn["status"]
                    ) ?>

                </div>

            </div>

        </div>

    </div>


    <!-- INVOICE FORM -->

    <form method="POST">

        <div class="card">

            <h2>
                Invoice Details
            </h2>

            <div class="form-grid">


                <div class="form-group">

                    <label>
                        Supplier Invoice Number *
                    </label>

                    <input
                        type="text"
                        name="invoice_number"
                        value="<?= htmlspecialchars(
                            $invoice_number
                        ) ?>"
                        placeholder="e.g. INV-10025"
                        required
                    >

                </div>


                <div class="form-group">

                    <label>
                        Invoice Date *
                    </label>

                    <input
                        type="date"
                        name="invoice_date"
                        value="<?= htmlspecialchars(
                            $invoice_date
                        ) ?>"
                        required
                    >

                </div>


                <div class="form-group">

                    <label>
                        Due Date
                    </label>

                    <input
                        type="date"
                        name="due_date"
                        value="<?= htmlspecialchars(
                            $due_date
                        ) ?>"
                    >

                </div>


                <div class="form-group">

                    <label>
                        Payment Terms
                    </label>

                    <input
                        type="text"
                        name="payment_terms"
                        value="<?= htmlspecialchars(
                            $payment_terms
                        ) ?>"
                        placeholder="e.g. 30 Days"
                    >

                </div>


                <div class="form-group">

                    <label>
                        Discount Amount
                    </label>

                    <input
                        type="number"
                        name="discount_amount"
                        value="<?= htmlspecialchars(
                            $discount_amount
                        ) ?>"
                        min="0"
                        step="0.01"
                    >

                </div>


                <div class="form-group">

                    <label>
                        Tax Amount
                    </label>

                    <input
                        type="number"
                        name="tax_amount"
                        value="<?= htmlspecialchars(
                            $tax_amount
                        ) ?>"
                        min="0"
                        step="0.01"
                    >

                </div>


                <div class="form-group">

                    <label>
                        Other Charges
                    </label>

                    <input
                        type="number"
                        name="other_charges"
                        value="<?= htmlspecialchars(
                            $other_charges
                        ) ?>"
                        min="0"
                        step="0.01"
                    >

                </div>


                <div class="form-group full-width">

                    <label>
                        Notes
                    </label>

                    <textarea
                        name="notes"
                        placeholder="Additional invoice notes..."
                    ><?= htmlspecialchars($notes) ?></textarea>

                </div>

            </div>

        </div>


        <!-- ITEMS -->

        <div class="card">

            <h2>
                Invoice Items
            </h2>

            <div class="table-wrapper">

                <table>

                    <thead>

                        <tr>

                            <th>
                                #
                            </th>

                            <th>
                                Product
                            </th>

                            <th>
                                SKU
                            </th>

                            <th>
                                Batch
                            </th>

                            <th class="text-right">
                                Accepted Qty
                            </th>

                            <th class="text-right">
                                Unit Cost
                            </th>

                            <th class="text-right">
                                Line Total
                            </th>

                        </tr>

                    </thead>

                    <tbody>

                    <?php foreach (
                        $items as $index => $item
                    ): ?>

                        <?php

                        $quantity =
                            (float)$item["accepted_quantity"];

                        $unit_price =
                            (float)$item["unit_cost"];

                        $line_total =
                            $quantity * $unit_price;

                        ?>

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

                                <?= htmlspecialchars(
                                    $item["batch_number"]
                                ) ?>

                            </td>

                            <td class="text-right">

                                <?= number_format(
                                    $quantity,
                                    2
                                ) ?>

                            </td>

                            <td class="text-right">

                                KES
                                <?= number_format(
                                    $unit_price,
                                    2
                                ) ?>

                            </td>

                            <td class="text-right">

                                KES
                                <?= number_format(
                                    $line_total,
                                    2
                                ) ?>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

        </div>


        <!-- TOTALS -->

        <div class="card">

            <div class="total-box">

                <div class="total-row">

                    <span>
                        Subtotal
                    </span>

                    <strong>
                        KES
                        <?= number_format(
                            $subtotal,
                            2
                        ) ?>
                    </strong>

                </div>


                <div class="total-row">

                    <span>
                        Discount
                    </span>

                    <strong>
                        KES
                        <?= number_format(
                            $discount_amount,
                            2
                        ) ?>
                    </strong>

                </div>


                <div class="total-row">

                    <span>
                        Tax
                    </span>

                    <strong>
                        KES
                        <?= number_format(
                            $tax_amount,
                            2
                        ) ?>
                    </strong>

                </div>


                <div class="total-row">

                    <span>
                        Other Charges
                    </span>

                    <strong>
                        KES
                        <?= number_format(
                            $other_charges,
                            2
                        ) ?>
                    </strong>

                </div>


                <div class="total-row final">

                    <span>
                        Invoice Total
                    </span>

                    <strong>

                        KES

                        <?= number_format(
                            $subtotal
                            - $discount_amount
                            + $tax_amount
                            + $other_charges,
                            2
                        ) ?>

                    </strong>

                </div>

            </div>

        </div>


        <!-- SAVE -->

        <div
            style="
                display:flex;
                justify-content:flex-end;
                gap:10px;
                margin-bottom:30px;
            "
        >

            <a
                href="goods_received_view.php?id=<?= (int)$grn_id ?>"
                class="btn btn-back"
            >
                Cancel
            </a>

            <button
                type="submit"
                class="btn btn-save"
                onclick="
                    return confirm(
                        'Create this purchase invoice?'
                    );
                "
            >
                Create Purchase Invoice
            </button>

        </div>

    </form>

</div>

</body>
</html>