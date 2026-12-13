<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";

$isAdmin = ($_SESSION["role"] ?? "") === "admin";

if (!$isAdmin) {
    die("Access denied. Only administrators can create Purchase Orders.");
}

/*
|--------------------------------------------------------------------------
| CSRF
|--------------------------------------------------------------------------
*/

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$csrf_token = $_SESSION["csrf_token"];

$message = "";
$error = "";

/*
|--------------------------------------------------------------------------
| Load Suppliers
|--------------------------------------------------------------------------
*/

try {

    $supplier_stmt = $pdo->query("
        SELECT
            id,
            supplier_name,
            contact_person,
            phone,
            payment_terms
        FROM suppliers
        WHERE status = 'active'
        ORDER BY supplier_name ASC
    ");

    $suppliers = $supplier_stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Exception $e) {

    $suppliers = [];
    $error = "Unable to load suppliers.";
}

/*
|--------------------------------------------------------------------------
| Load Products
|--------------------------------------------------------------------------
*/

try {

    $product_stmt = $pdo->query("
        SELECT
            id,
            product_name,
            sku,
            unit,
            current_stock
        FROM products
        WHERE status = 'Active'
        ORDER BY product_name ASC
    ");

    $products = $product_stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Exception $e) {

    $products = [];
    $error = "Unable to load products.";
}

/*
|--------------------------------------------------------------------------
| Load Purchase Units
|--------------------------------------------------------------------------
|
| Only active units configured as purchase units are loaded.
|
*/

try {

    $unit_stmt = $pdo->query("
        SELECT
            id,
            product_id,
            unit_name,
            unit_label,
            conversion_factor,
            purchase_price
        FROM product_units
        WHERE status = 'active'
          AND is_purchase_unit = 1
        ORDER BY
            product_id ASC,
            conversion_factor ASC,
            unit_name ASC
    ");

    $purchase_units = $unit_stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Exception $e) {

    $purchase_units = [];
    $error = "Unable to load product purchase units.";
}

/*
|--------------------------------------------------------------------------
| Generate PO Number
|--------------------------------------------------------------------------
*/

function generatePONumber(PDO $pdo): string
{
    $date = date("Ymd");

    $prefix = "PO-" . $date . "-";

    $stmt = $pdo->prepare("
        SELECT po_number
        FROM purchase_orders
        WHERE po_number LIKE :prefix
        ORDER BY id DESC
        LIMIT 1
    ");

    $stmt->execute([
        ":prefix" => $prefix . "%"
    ]);

    $last = $stmt->fetchColumn();

    if ($last) {

        $parts = explode("-", $last);

        $last_number = (int)end($parts);

        $next_number = $last_number + 1;

    } else {

        $next_number = 1;
    }

    return $prefix . str_pad(
        $next_number,
        6,
        "0",
        STR_PAD_LEFT
    );
}

/*
|--------------------------------------------------------------------------
| Save Purchase Order
|--------------------------------------------------------------------------
*/

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $posted_csrf = $_POST["csrf_token"] ?? "";

    if (
        !hash_equals(
            $_SESSION["csrf_token"],
            $posted_csrf
        )
    ) {

        $error =
            "Invalid security token. Please refresh the page and try again.";

    } else {

        $supplier_id = (int)(
            $_POST["supplier_id"] ?? 0
        );

        $order_date = trim(
            $_POST["order_date"] ?? ""
        );

        $expected_date = trim(
            $_POST["expected_date"] ?? ""
        );

        $currency = strtoupper(
            trim($_POST["currency"] ?? "KES")
        );

        $payment_terms = trim(
            $_POST["payment_terms"] ?? ""
        );

        $delivery_address = trim(
            $_POST["delivery_address"] ?? ""
        );

        $shipping_method = trim(
            $_POST["shipping_method"] ?? ""
        );

        $reference_number = trim(
            $_POST["reference_number"] ?? ""
        );

        $notes = trim(
            $_POST["notes"] ?? ""
        );

        $product_ids = $_POST["product_id"] ?? [];

        $unit_ids = $_POST["unit_id"] ?? [];

        $quantities = $_POST["quantity"] ?? [];

        $unit_prices = $_POST["unit_price"] ?? [];

        $discount_percentages =
            $_POST["discount_percent"] ?? [];

        $tax_percentages =
            $_POST["tax_percent"] ?? [];

        /*
        |--------------------------------------------------------------------------
        | Basic Validation
        |--------------------------------------------------------------------------
        */

        if ($supplier_id <= 0) {

            $error = "Please select a supplier.";

        } elseif ($order_date === "") {

            $error = "Please enter the order date.";

        } elseif (
            !is_array($product_ids) ||
            count($product_ids) === 0
        ) {

            $error = "Please add at least one product.";

        } elseif (!is_array($unit_ids)) {

            $error = "Invalid purchase units.";

        } elseif (!is_array($quantities)) {

            $error = "Invalid product quantities.";

        } else {

            /*
            |--------------------------------------------------------------------------
            | Validate Supplier
            |--------------------------------------------------------------------------
            */

            $supplier_check = $pdo->prepare("
                SELECT
                    id,
                    supplier_name
                FROM suppliers
                WHERE id = :id
                  AND status = 'active'
                LIMIT 1
            ");

            $supplier_check->execute([
                ":id" => $supplier_id
            ]);

            $supplier =
                $supplier_check->fetch(PDO::FETCH_ASSOC);

            if (!$supplier) {

                $error =
                    "Selected supplier does not exist or is inactive.";
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Validate Products and Units
        |--------------------------------------------------------------------------
        */

        $items = [];

        if ($error === "") {

            $product_check = $pdo->prepare("
                SELECT
                    id,
                    product_name,
                    sku,
                    unit
                FROM products
                WHERE id = :id
                  AND status = 'Active'
                LIMIT 1
            ");

            /*
            |--------------------------------------------------------------------------
            | Validate Unit
            |--------------------------------------------------------------------------
            */

            $unit_check = $pdo->prepare("
                SELECT
                    id,
                    product_id,
                    unit_name,
                    unit_label,
                    conversion_factor,
                    purchase_price
                FROM product_units
                WHERE id = :unit_id
                  AND product_id = :product_id
                  AND status = 'active'
                  AND is_purchase_unit = 1
                LIMIT 1
            ");

            foreach ($product_ids as $index => $product_id_raw) {

                $product_id =
                    (int)$product_id_raw;

                $unit_id =
                    (int)($unit_ids[$index] ?? 0);

                $quantity =
                    (float)(
                        $quantities[$index] ?? 0
                    );

                $unit_price =
                    (float)(
                        $unit_prices[$index] ?? 0
                    );

                $discount_percent =
                    (float)(
                        $discount_percentages[$index] ?? 0
                    );

                $tax_percent =
                    (float)(
                        $tax_percentages[$index] ?? 0
                    );

                /*
                |--------------------------------------------------------------------------
                | Skip Completely Empty Rows
                |--------------------------------------------------------------------------
                */

                if (
                    $product_id === 0 &&
                    $unit_id === 0 &&
                    $quantity == 0 &&
                    $unit_price == 0
                ) {
                    continue;
                }

                if ($product_id <= 0) {

                    $error =
                        "Please select a valid product.";

                    break;
                }

                if ($unit_id <= 0) {

                    $error =
                        "Please select a purchase unit for every product.";

                    break;
                }

                if ($quantity <= 0) {

                    $error =
                        "Product quantity must be greater than zero.";

                    break;
                }

                if ($unit_price < 0) {

                    $error =
                        "Unit price cannot be negative.";

                    break;
                }

                if (
                    $discount_percent < 0 ||
                    $discount_percent > 100
                ) {

                    $error =
                        "Discount percentage must be between 0 and 100.";

                    break;
                }

                if (
                    $tax_percent < 0 ||
                    $tax_percent > 100
                ) {

                    $error =
                        "Tax percentage must be between 0 and 100.";

                    break;
                }

                /*
                |--------------------------------------------------------------------------
                | Load Product
                |--------------------------------------------------------------------------
                */

                $product_check->execute([
                    ":id" => $product_id
                ]);

                $product =
                    $product_check->fetch(
                        PDO::FETCH_ASSOC
                    );

                if (!$product) {

                    $error =
                        "One of the selected products does not exist or is inactive.";

                    break;
                }

                /*
                |--------------------------------------------------------------------------
                | Load and Validate Purchase Unit
                |--------------------------------------------------------------------------
                */

                $unit_check->execute([
                    ":unit_id" => $unit_id,
                    ":product_id" => $product_id
                ]);

                $purchase_unit =
                    $unit_check->fetch(
                        PDO::FETCH_ASSOC
                    );

                if (!$purchase_unit) {

                    $error =
                        "The selected purchase unit is invalid or is not configured for this product.";

                    break;
                }

                /*
                |--------------------------------------------------------------------------
                | Conversion Factor
                |--------------------------------------------------------------------------
                */

                $conversion_factor =
                    (float)$purchase_unit["conversion_factor"];

                if ($conversion_factor <= 0) {

                    $error =
                        "Invalid conversion factor for " .
                        $purchase_unit["unit_name"] .
                        ".";

                    break;
                }

                /*
                |--------------------------------------------------------------------------
                | Calculate Base Quantity
                |--------------------------------------------------------------------------
                |
                | Example:
                |
                | 2 Crates × 24 Bottles = 48 Bottles
                |
                */

                $ordered_base_quantity =
                    $quantity * $conversion_factor;

                /*
                |--------------------------------------------------------------------------
                | Calculate Line
                |--------------------------------------------------------------------------
                */

                $gross =
                    $quantity * $unit_price;

                $discount_amount =
                    $gross *
                    ($discount_percent / 100);

                $line_subtotal =
                    $gross -
                    $discount_amount;

                $tax_amount =
                    $line_subtotal *
                    ($tax_percent / 100);

                $line_total =
                    $line_subtotal +
                    $tax_amount;

                /*
                |--------------------------------------------------------------------------
                | Save Item Data
                |--------------------------------------------------------------------------
                */

                $items[] = [

                    "product_id" =>
                        $product_id,

                    "unit_id" =>
                        $unit_id,

                    "unit_name" =>
                        $purchase_unit["unit_name"],

                    "conversion_factor" =>
                        $conversion_factor,

                    "description" =>
                        $product["product_name"],

                    "ordered_quantity" =>
                        $quantity,

                    "ordered_base_quantity" =>
                        $ordered_base_quantity,

                    "unit_price" =>
                        $unit_price,

                    "discount_percent" =>
                        $discount_percent,

                    "discount_amount" =>
                        $discount_amount,

                    "tax_percent" =>
                        $tax_percent,

                    "tax_amount" =>
                        $tax_amount,

                    "line_subtotal" =>
                        $line_subtotal,

                    "line_total" =>
                        $line_total
                ];
            }

            if (
                $error === "" &&
                count($items) === 0
            ) {

                $error =
                    "Please add at least one valid product.";
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Save
        |--------------------------------------------------------------------------
        */

        if ($error === "") {

            try {

                $pdo->beginTransaction();

                $po_number =
                    generatePONumber($pdo);

                /*
                |--------------------------------------------------------------------------
                | Calculate PO Totals
                |--------------------------------------------------------------------------
                */

                $subtotal = 0;

                $discount_amount = 0;

                $tax_amount = 0;

                $total_amount = 0;

                foreach ($items as $item) {

                    $subtotal +=
                        $item["ordered_quantity"] *
                        $item["unit_price"];

                    $discount_amount +=
                        $item["discount_amount"];

                    $tax_amount +=
                        $item["tax_amount"];

                    $total_amount +=
                        $item["line_total"];
                }

                /*
                |--------------------------------------------------------------------------
                | Insert Purchase Order
                |--------------------------------------------------------------------------
                */

                $po_stmt = $pdo->prepare("
                    INSERT INTO purchase_orders (
                        po_number,
                        supplier_id,
                        order_date,
                        expected_date,
                        currency,
                        payment_terms,
                        delivery_address,
                        shipping_method,
                        reference_number,
                        status,
                        subtotal,
                        discount_amount,
                        tax_amount,
                        shipping_amount,
                        other_charges,
                        total_amount,
                        notes,
                        created_by
                    )
                    VALUES (
                        :po_number,
                        :supplier_id,
                        :order_date,
                        :expected_date,
                        :currency,
                        :payment_terms,
                        :delivery_address,
                        :shipping_method,
                        :reference_number,
                        'DRAFT',
                        :subtotal,
                        :discount_amount,
                        :tax_amount,
                        0,
                        0,
                        :total_amount,
                        :notes,
                        :created_by
                    )
                ");

                $po_stmt->execute([

                    ":po_number" =>
                        $po_number,

                    ":supplier_id" =>
                        $supplier_id,

                    ":order_date" =>
                        $order_date,

                    ":expected_date" =>
                        $expected_date !== ""
                            ? $expected_date
                            : null,

                    ":currency" =>
                        $currency,

                    ":payment_terms" =>
                        $payment_terms !== ""
                            ? $payment_terms
                            : null,

                    ":delivery_address" =>
                        $delivery_address !== ""
                            ? $delivery_address
                            : null,

                    ":shipping_method" =>
                        $shipping_method !== ""
                            ? $shipping_method
                            : null,

                    ":reference_number" =>
                        $reference_number !== ""
                            ? $reference_number
                            : null,

                    ":subtotal" =>
                        $subtotal,

                    ":discount_amount" =>
                        $discount_amount,

                    ":tax_amount" =>
                        $tax_amount,

                    ":total_amount" =>
                        $total_amount,

                    ":notes" =>
                        $notes !== ""
                            ? $notes
                            : null,

                    ":created_by" =>
                        (int)$_SESSION["user_id"]
                ]);

                $purchase_order_id =
                    (int)$pdo->lastInsertId();

                /*
                |--------------------------------------------------------------------------
                | Insert Purchase Order Items
                |--------------------------------------------------------------------------
                */

                $item_stmt = $pdo->prepare("
                    INSERT INTO purchase_order_items (
                        purchase_order_id,
                        product_id,
                        unit_id,
                        unit_name,
                        conversion_factor,
                        description,
                        ordered_quantity,
                        ordered_base_quantity,
                        received_quantity,
                        outstanding_quantity,
                        unit_price,
                        discount_percent,
                        discount_amount,
                        tax_percent,
                        tax_amount,
                        line_subtotal,
                        line_total
                    )
                    VALUES (
                        :purchase_order_id,
                        :product_id,
                        :unit_id,
                        :unit_name,
                        :conversion_factor,
                        :description,
                        :ordered_quantity,
                        :ordered_base_quantity,
                        0,
                        :outstanding_quantity,
                        :unit_price,
                        :discount_percent,
                        :discount_amount,
                        :tax_percent,
                        :tax_amount,
                        :line_subtotal,
                        :line_total
                    )
                ");

                foreach ($items as $item) {

                    $item_stmt->execute([

                        ":purchase_order_id" =>
                            $purchase_order_id,

                        ":product_id" =>
                            $item["product_id"],

                        ":unit_id" =>
                            $item["unit_id"],

                        ":unit_name" =>
                            $item["unit_name"],

                        ":conversion_factor" =>
                            $item["conversion_factor"],

                        ":description" =>
                            $item["description"],

                        ":ordered_quantity" =>
                            $item["ordered_quantity"],

                        ":ordered_base_quantity" =>
                            $item["ordered_base_quantity"],

                        ":outstanding_quantity" =>
                            $item["ordered_quantity"],

                        ":unit_price" =>
                            $item["unit_price"],

                        ":discount_percent" =>
                            $item["discount_percent"],

                        ":discount_amount" =>
                            $item["discount_amount"],

                        ":tax_percent" =>
                            $item["tax_percent"],

                        ":tax_amount" =>
                            $item["tax_amount"],

                        ":line_subtotal" =>
                            $item["line_subtotal"],

                        ":line_total" =>
                            $item["line_total"]
                    ]);
                }

                /*
                |--------------------------------------------------------------------------
                | Audit Log
                |--------------------------------------------------------------------------
                */

                $audit_stmt = $pdo->prepare("
                    INSERT INTO purchase_audit_log (
                        entity_type,
                        entity_id,
                        action,
                        description,
                        old_values,
                        new_values,
                        performed_by
                    )
                    VALUES (
                        'PURCHASE_ORDER',
                        :entity_id,
                        'CREATED',
                        :description,
                        NULL,
                        :new_values,
                        :performed_by
                    )
                ");

                $audit_items = [];

                foreach ($items as $item) {

                    $audit_items[] = [

                        "product_id" =>
                            $item["product_id"],

                        "unit_id" =>
                            $item["unit_id"],

                        "unit_name" =>
                            $item["unit_name"],

                        "quantity" =>
                            $item["ordered_quantity"],

                        "conversion_factor" =>
                            $item["conversion_factor"],

                        "base_quantity" =>
                            $item["ordered_base_quantity"],

                        "unit_price" =>
                            $item["unit_price"],

                        "line_total" =>
                            $item["line_total"]
                    ];
                }

                $audit_data = [

                    "po_number" =>
                        $po_number,

                    "supplier_id" =>
                        $supplier_id,

                    "status" =>
                        "DRAFT",

                    "subtotal" =>
                        $subtotal,

                    "discount_amount" =>
                        $discount_amount,

                    "tax_amount" =>
                        $tax_amount,

                    "total_amount" =>
                        $total_amount,

                    "items" =>
                        $audit_items
                ];

                $audit_stmt->execute([

                    ":entity_id" =>
                        $purchase_order_id,

                    ":description" =>
                        "Purchase Order {$po_number} created as DRAFT.",

                    ":new_values" =>
                        json_encode(
                            $audit_data,
                            JSON_UNESCAPED_UNICODE
                        ),

                    ":performed_by" =>
                        (int)$_SESSION["user_id"]
                ]);

                /*
                |--------------------------------------------------------------------------
                | Commit
                |--------------------------------------------------------------------------
                */

                $pdo->commit();

                /*
                |--------------------------------------------------------------------------
                | Redirect
                |--------------------------------------------------------------------------
                */

                header(
                    "Location: purchase_orders.php?created=1"
                );

                exit;

            } catch (Exception $e) {

                if ($pdo->inTransaction()) {

                    $pdo->rollBack();
                }

                $error =
                    "Unable to create Purchase Order. " .
                    $e->getMessage();
            }
        }
    }
}

/*
|--------------------------------------------------------------------------
| Existing Form Defaults
|--------------------------------------------------------------------------
*/

$today = date("Y-m-d");

/*
|--------------------------------------------------------------------------
| Prepare Purchase Units for JavaScript
|--------------------------------------------------------------------------
*/

$purchase_units_js = [];

foreach ($purchase_units as $unit) {

    $product_id =
        (int)$unit["product_id"];

    if (!isset($purchase_units_js[$product_id])) {

        $purchase_units_js[$product_id] = [];
    }

    $purchase_units_js[$product_id][] = [

        "id" =>
            (int)$unit["id"],

        "unit_name" =>
            $unit["unit_name"],

        "unit_label" =>
            $unit["unit_label"] ?? "",

        "conversion_factor" =>
            (float)$unit["conversion_factor"],

        "purchase_price" =>
            (float)$unit["purchase_price"]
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
        Create Purchase Order - Inventory Management System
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

        .container {
            max-width: 1250px;
            margin: 30px auto;
            padding: 0 20px;
        }

        .back-link {
            display: inline-block;
            margin-bottom: 20px;
            text-decoration: none;
            color: #2563eb;
            font-weight: bold;
        }

        .card {
            background: white;
            border-radius: 10px;
            padding: 25px;
            margin-bottom: 20px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.08);
        }

        .card h2 {
            margin-top: 0;
            margin-bottom: 20px;
            font-size: 19px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 18px;
        }

        .form-group {
            margin-bottom: 0;
        }

        .full-width {
            grid-column: 1 / -1;
        }

        label {
            display: block;
            margin-bottom: 7px;
            font-weight: bold;
        }

        input,
        select,
        textarea {
            width: 100%;
            padding: 11px 12px;
            border: 1px solid #d1d5db;
            border-radius: 6px;
            font-size: 14px;
            font-family: Arial, sans-serif;
        }

        textarea {
            min-height: 90px;
            resize: vertical;
        }

        input:focus,
        select:focus,
        textarea:focus {
            outline: none;
            border-color: #2563eb;
        }

        .required {
            color: #dc2626;
        }

        .table-wrapper {
            overflow-x: auto;
        }

        .items-table {
            width: 100%;
            border-collapse: collapse;
            min-width: 1250px;
        }

        .items-table th,
        .items-table td {
            border-bottom: 1px solid #e5e7eb;
            padding: 10px;
            vertical-align: middle;
        }

        .items-table th {
            background: #f9fafb;
            font-size: 13px;
            text-align: left;
        }

        .items-table input,
        .items-table select {
            min-width: 100px;
        }

        .items-table .product-select {
            min-width: 230px;
        }

        .items-table .unit-select {
            min-width: 180px;
        }

        .line-total {
            font-weight: bold;
            white-space: nowrap;
        }

        .base-preview {
            display: block;
            margin-top: 5px;
            color: #6b7280;
            font-size: 11px;
            white-space: nowrap;
        }

        .remove-btn {
            background: #dc2626;
            color: white;
            border: none;
            border-radius: 5px;
            padding: 8px 10px;
            cursor: pointer;
        }

        .remove-btn:hover {
            background: #b91c1c;
        }

        .add-item-btn {
            margin-top: 15px;
            background: #2563eb;
            color: white;
            border: none;
            border-radius: 6px;
            padding: 10px 15px;
            cursor: pointer;
            font-weight: bold;
        }

        .add-item-btn:hover {
            background: #1d4ed8;
        }

        .totals {
            max-width: 420px;
            margin-left: auto;
            margin-top: 25px;
        }

        .total-row {
            display: flex;
            justify-content: space-between;
            padding: 9px 0;
            border-bottom: 1px solid #e5e7eb;
        }

        .total-row strong {
            font-size: 18px;
        }

        .grand-total {
            font-size: 20px;
            font-weight: bold;
            padding-top: 15px;
            border-bottom: none;
        }

        .error {
            background: #fee2e2;
            color: #991b1b;
            border: 1px solid #fca5a5;
            padding: 12px 15px;
            border-radius: 6px;
            margin-bottom: 20px;
        }

        .button-row {
            display: flex;
            justify-content: flex-end;
            gap: 10px;
            margin-top: 20px;
        }

        .btn {
            border: none;
            border-radius: 6px;
            padding: 12px 18px;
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

        .help-text {
            margin-top: 5px;
            color: #6b7280;
            font-size: 12px;
        }

        @media (max-width: 700px) {

            .container {
                padding: 0 12px;
            }

            .form-grid {
                grid-template-columns: 1fr;
            }

            .full-width {
                grid-column: auto;
            }

            .button-row {
                flex-direction: column;
            }

            .button-row .btn {
                width: 100%;
                text-align: center;
            }
        }

    </style>

</head>

<body>

<div class="header">

    <h1>Create Purchase Order</h1>

    <p>
        Create a supplier purchase order
    </p>

</div>

<div class="container">

    <a
        href="purchase_orders.php"
        class="back-link"
    >
        ← Back to Purchase Orders
    </a>

    <?php if ($error !== ""): ?>

        <div class="error">
            <?= htmlspecialchars($error) ?>
        </div>

    <?php endif; ?>

    <form
        method="POST"
        id="purchaseOrderForm"
    >

        <input
            type="hidden"
            name="csrf_token"
            value="<?= htmlspecialchars($csrf_token) ?>"
        >

        <!-- Purchase Order Details -->

        <div class="card">

            <h2>
                Purchase Order Details
            </h2>

            <div class="form-grid">

                <div class="form-group">

                    <label for="supplier_id">
                        Supplier
                        <span class="required">*</span>
                    </label>

                    <select
                        name="supplier_id"
                        id="supplier_id"
                        required
                    >

                        <option value="">
                            Select Supplier
                        </option>

                        <?php foreach ($suppliers as $supplier): ?>

                            <option
                                value="<?= (int)$supplier["id"] ?>"
                                data-payment-terms="<?= htmlspecialchars(
                                    $supplier["payment_terms"] ?? "",
                                    ENT_QUOTES
                                ) ?>"
                            >

                                <?= htmlspecialchars(
                                    $supplier["supplier_name"]
                                ) ?>

                                <?php if (!empty($supplier["phone"])): ?>

                                    -
                                    <?= htmlspecialchars(
                                        $supplier["phone"]
                                    ) ?>

                                <?php endif; ?>

                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>

                <div class="form-group">

                    <label for="currency">
                        Currency
                    </label>

                    <select
                        name="currency"
                        id="currency"
                    >

                        <option value="KES">
                            KES - Kenyan Shilling
                        </option>

                        <option value="USD">
                            USD - US Dollar
                        </option>

                        <option value="EUR">
                            EUR - Euro
                        </option>

                        <option value="GBP">
                            GBP - Pound Sterling
                        </option>

                    </select>

                </div>

                <div class="form-group">

                    <label for="order_date">
                        Order Date
                        <span class="required">*</span>
                    </label>

                    <input
                        type="date"
                        name="order_date"
                        id="order_date"
                        value="<?= htmlspecialchars($today) ?>"
                        required
                    >

                </div>

                <div class="form-group">

                    <label for="expected_date">
                        Expected Delivery Date
                    </label>

                    <input
                        type="date"
                        name="expected_date"
                        id="expected_date"
                    >

                </div>

                <div class="form-group">

                    <label for="payment_terms">
                        Payment Terms
                    </label>

                    <input
                        type="text"
                        name="payment_terms"
                        id="payment_terms"
                        maxlength="100"
                        placeholder="e.g. Cash, 30 Days"
                    >

                    <div class="help-text">
                        Automatically populated when the supplier has payment terms.
                    </div>

                </div>

                <div class="form-group">

                    <label for="shipping_method">
                        Shipping Method
                    </label>

                    <input
                        type="text"
                        name="shipping_method"
                        id="shipping_method"
                        maxlength="100"
                        placeholder="e.g. Supplier Delivery"
                    >

                </div>

                <div class="form-group">

                    <label for="reference_number">
                        Supplier / External Reference
                    </label>

                    <input
                        type="text"
                        name="reference_number"
                        id="reference_number"
                        maxlength="100"
                        placeholder="Optional reference"
                    >

                </div>

                <div class="form-group">

                    <label for="delivery_address">
                        Delivery Address
                    </label>

                    <input
                        type="text"
                        name="delivery_address"
                        id="delivery_address"
                        maxlength="255"
                        placeholder="Where the goods should be delivered"
                    >

                </div>

            </div>

        </div>

        <!-- Products -->

        <div class="card">

            <h2>
                Products
            </h2>

            <div class="table-wrapper">

                <table class="items-table">

                    <thead>

                        <tr>

                            <th>
                                Product
                            </th>

                            <th>
                                Purchase Unit
                            </th>

                            <th>
                                Quantity
                            </th>

                            <th>
                                Unit Price
                            </th>

                            <th>
                                Discount %
                            </th>

                            <th>
                                Tax %
                            </th>

                            <th>
                                Line Total
                            </th>

                            <th>
                                Action
                            </th>

                        </tr>

                    </thead>

                    <tbody id="itemsBody">

                        <tr class="item-row">

                            <td>

                                <select
                                    name="product_id[]"
                                    class="product-select"
                                    required
                                >

                                    <option value="">
                                        Select Product
                                    </option>

                                    <?php foreach ($products as $product): ?>

                                        <option
                                            value="<?= (int)$product["id"] ?>"
                                        >

                                            <?= htmlspecialchars(
                                                $product["product_name"]
                                            ) ?>

                                            <?php if (!empty($product["sku"])): ?>

                                                -
                                                <?= htmlspecialchars(
                                                    $product["sku"]
                                                ) ?>

                                            <?php endif; ?>

                                        </option>

                                    <?php endforeach; ?>

                                </select>

                            </td>

                            <td>

                                <select
                                    name="unit_id[]"
                                    class="unit-select"
                                    required
                                    disabled
                                >

                                    <option value="">
                                        Select Product First
                                    </option>

                                </select>

                                <span class="base-preview">
                                    —
                                </span>

                            </td>

                            <td>

                                <input
                                    type="number"
                                    name="quantity[]"
                                    class="quantity"
                                    min="0.01"
                                    step="0.01"
                                    value="1"
                                    required
                                >

                            </td>

                            <td>

                                <input
                                    type="number"
                                    name="unit_price[]"
                                    class="unit-price"
                                    min="0"
                                    step="0.01"
                                    value="0"
                                    required
                                >

                            </td>

                            <td>

                                <input
                                    type="number"
                                    name="discount_percent[]"
                                    class="discount-percent"
                                    min="0"
                                    max="100"
                                    step="0.01"
                                    value="0"
                                >

                            </td>

                            <td>

                                <input
                                    type="number"
                                    name="tax_percent[]"
                                    class="tax-percent"
                                    min="0"
                                    max="100"
                                    step="0.01"
                                    value="0"
                                >

                            </td>

                            <td class="line-total">
                                0.00
                            </td>

                            <td>

                                <button
                                    type="button"
                                    class="remove-btn"
                                    onclick="removeRow(this)"
                                >
                                    Remove
                                </button>

                            </td>

                        </tr>

                    </tbody>

                </table>

            </div>

            <button
                type="button"
                class="add-item-btn"
                onclick="addItem()"
            >
                + Add Product
            </button>

            <!-- Totals -->

            <div class="totals">

                <div class="total-row">

                    <span>
                        Subtotal
                    </span>

                    <span id="subtotal">
                        0.00
                    </span>

                </div>

                <div class="total-row">

                    <span>
                        Discount
                    </span>

                    <span id="discountTotal">
                        0.00
                    </span>

                </div>

                <div class="total-row">

                    <span>
                        Tax
                    </span>

                    <span id="taxTotal">
                        0.00
                    </span>

                </div>

                <div class="total-row grand-total">

                    <span>
                        Grand Total
                    </span>

                    <span id="grandTotal">
                        0.00
                    </span>

                </div>

            </div>

        </div>

        <!-- Notes -->

        <div class="card">

            <h2>
                Notes
            </h2>

            <textarea
                name="notes"
                placeholder="Additional notes about this purchase order..."
            ></textarea>

            <div class="button-row">

                <a
                    href="purchase_orders.php"
                    class="btn btn-secondary"
                >
                    Cancel
                </a>

                <button
                    type="submit"
                    class="btn btn-primary"
                >
                    Save Purchase Order
                </button>

            </div>

        </div>

    </form>

</div>

<script>

/*
|--------------------------------------------------------------------------
| Purchase Units supplied by PHP
|--------------------------------------------------------------------------
*/

const purchaseUnits =
    <?= json_encode(
        $purchase_units_js,
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES
    ) ?>;


/*
|--------------------------------------------------------------------------
| Populate Purchase Units
|--------------------------------------------------------------------------
*/

function populateUnits(row) {

    const productSelect =
        row.querySelector(".product-select");

    const unitSelect =
        row.querySelector(".unit-select");

    const unitPrice =
        row.querySelector(".unit-price");

    const basePreview =
        row.querySelector(".base-preview");

    const productId =
        productSelect.value;

    unitSelect.innerHTML = "";

    unitPrice.value = "0";

    basePreview.textContent = "—";

    if (!productId) {

        const option =
            document.createElement("option");

        option.value = "";

        option.textContent =
            "Select Product First";

        unitSelect.appendChild(option);

        unitSelect.disabled = true;

        calculateTotals();

        return;
    }

    const units =
        purchaseUnits[productId] || [];

    if (units.length === 0) {

        const option =
            document.createElement("option");

        option.value = "";

        option.textContent =
            "No Purchase Unit Configured";

        unitSelect.appendChild(option);

        unitSelect.disabled = true;

        calculateTotals();

        return;
    }

    unitSelect.disabled = false;

    units.forEach(function(unit) {

        const option =
            document.createElement("option");

        option.value =
            unit.id;

        option.textContent =
            unit.unit_label &&
            unit.unit_label !== ""
                ? unit.unit_name +
                  " - " +
                  unit.unit_label
                : unit.unit_name;

        option.dataset.conversion =
            unit.conversion_factor;

        option.dataset.purchasePrice =
            unit.purchase_price;

        unitSelect.appendChild(option);
    });

    /*
    |--------------------------------------------------------------------------
    | Prefer base unit if available
    |--------------------------------------------------------------------------
    */

    let defaultUnit =
        units.find(function(unit) {

            return (
                parseFloat(unit.conversion_factor) === 1
            );

        });

    if (!defaultUnit) {

        defaultUnit = units[0];
    }

    unitSelect.value =
        defaultUnit.id;

    unitPrice.value =
        parseFloat(
            defaultUnit.purchase_price
        ).toFixed(2);

    updateBasePreview(row);

    calculateTotals();
}


/*
|--------------------------------------------------------------------------
| Unit Changed
|--------------------------------------------------------------------------
*/

function unitChanged(row) {

    const unitSelect =
        row.querySelector(".unit-select");

    const unitPrice =
        row.querySelector(".unit-price");

    const selectedOption =
        unitSelect.options[
            unitSelect.selectedIndex
        ];

    if (!selectedOption) {

        return;
    }

    const purchasePrice =
        parseFloat(
            selectedOption.dataset.purchasePrice
        ) || 0;

    unitPrice.value =
        purchasePrice.toFixed(2);

    updateBasePreview(row);

    calculateTotals();
}


/*
|--------------------------------------------------------------------------
| Base Quantity Preview
|--------------------------------------------------------------------------
*/

function updateBasePreview(row) {

    const unitSelect =
        row.querySelector(".unit-select");

    const quantityInput =
        row.querySelector(".quantity");

    const preview =
        row.querySelector(".base-preview");

    const selectedOption =
        unitSelect.options[
            unitSelect.selectedIndex
        ];

    if (
        !selectedOption ||
        !selectedOption.value
    ) {

        preview.textContent = "—";

        return;
    }

    const quantity =
        parseFloat(
            quantityInput.value
        ) || 0;

    const conversion =
        parseFloat(
            selectedOption.dataset.conversion
        ) || 0;

    if (conversion <= 0) {

        preview.textContent = "—";

        return;
    }

    const baseQuantity =
        quantity * conversion;

    const unitText =
        selectedOption.textContent
            .split(" - ")[0];

    /*
    |--------------------------------------------------------------------------
    | Try to identify base unit from conversion = 1
    |--------------------------------------------------------------------------
    */

    const productId =
        row.querySelector(".product-select").value;

    const units =
        purchaseUnits[productId] || [];

    const baseUnit =
        units.find(function(unit) {

            return (
                parseFloat(
                    unit.conversion_factor
                ) === 1
            );

        });

    const baseUnitName =
        baseUnit
            ? baseUnit.unit_name
            : "base unit";

    preview.textContent =
        quantity +
        " " +
        unitText +
        " = " +
        baseQuantity.toFixed(4) +
        " " +
        baseUnitName;
}


/*
|--------------------------------------------------------------------------
| Add Product Row
|--------------------------------------------------------------------------
*/

function addItem() {

    const tbody =
        document.getElementById("itemsBody");

    const firstRow =
        tbody.querySelector(".item-row");

    const newRow =
        firstRow.cloneNode(true);

    newRow.querySelector(
        ".product-select"
    ).value = "";

    const unitSelect =
        newRow.querySelector(".unit-select");

    unitSelect.innerHTML =
        '<option value="">Select Product First</option>';

    unitSelect.value = "";

    unitSelect.disabled = true;

    newRow.querySelector(
        ".quantity"
    ).value = "1";

    newRow.querySelector(
        ".unit-price"
    ).value = "0";

    newRow.querySelector(
        ".discount-percent"
    ).value = "0";

    newRow.querySelector(
        ".tax-percent"
    ).value = "0";

    newRow.querySelector(
        ".line-total"
    ).textContent = "0.00";

    newRow.querySelector(
        ".base-preview"
    ).textContent = "—";

    tbody.appendChild(newRow);

    calculateTotals();
}


/*
|--------------------------------------------------------------------------
| Remove Product Row
|--------------------------------------------------------------------------
*/

function removeRow(button) {

    const tbody =
        document.getElementById("itemsBody");

    const rows =
        tbody.querySelectorAll(".item-row");

    if (rows.length === 1) {

        const row =
            button.closest(".item-row");

        row.querySelector(
            ".product-select"
        ).value = "";

        const unitSelect =
            row.querySelector(".unit-select");

        unitSelect.innerHTML =
            '<option value="">Select Product First</option>';

        unitSelect.value = "";

        unitSelect.disabled = true;

        row.querySelector(
            ".quantity"
        ).value = "1";

        row.querySelector(
            ".unit-price"
        ).value = "0";

        row.querySelector(
            ".discount-percent"
        ).value = "0";

        row.querySelector(
            ".tax-percent"
        ).value = "0";

        row.querySelector(
            ".base-preview"
        ).textContent = "—";

    } else {

        button.closest(".item-row").remove();
    }

    calculateTotals();
}


/*
|--------------------------------------------------------------------------
| Calculate Totals
|--------------------------------------------------------------------------
*/

function calculateTotals() {

    const rows =
        document.querySelectorAll(".item-row");

    let subtotal = 0;

    let discountTotal = 0;

    let taxTotal = 0;

    let grandTotal = 0;

    rows.forEach(function(row) {

        const quantity =
            parseFloat(
                row.querySelector(
                    ".quantity"
                ).value
            ) || 0;

        const unitPrice =
            parseFloat(
                row.querySelector(
                    ".unit-price"
                ).value
            ) || 0;

        const discountPercent =
            parseFloat(
                row.querySelector(
                    ".discount-percent"
                ).value
            ) || 0;

        const taxPercent =
            parseFloat(
                row.querySelector(
                    ".tax-percent"
                ).value
            ) || 0;

        const gross =
            quantity * unitPrice;

        const discount =
            gross *
            (discountPercent / 100);

        const afterDiscount =
            gross - discount;

        const tax =
            afterDiscount *
            (taxPercent / 100);

        const lineTotal =
            afterDiscount + tax;

        subtotal += gross;

        discountTotal += discount;

        taxTotal += tax;

        grandTotal += lineTotal;

        row.querySelector(
            ".line-total"
        ).textContent =
            lineTotal.toFixed(2);

        updateBasePreview(row);
    });

    document.getElementById(
        "subtotal"
    ).textContent =
        subtotal.toFixed(2);

    document.getElementById(
        "discountTotal"
    ).textContent =
        discountTotal.toFixed(2);

    document.getElementById(
        "taxTotal"
    ).textContent =
        taxTotal.toFixed(2);

    document.getElementById(
        "grandTotal"
    ).textContent =
        grandTotal.toFixed(2);
}


/*
|--------------------------------------------------------------------------
| Product Selection
|--------------------------------------------------------------------------
*/

document.addEventListener(
    "change",
    function(event) {

        if (
            event.target.classList.contains(
                "product-select"
            )
        ) {

            const row =
                event.target.closest(
                    ".item-row"
                );

            populateUnits(row);
        }

        if (
            event.target.classList.contains(
                "unit-select"
            )
        ) {

            const row =
                event.target.closest(
                    ".item-row"
                );

            unitChanged(row);
        }
    }
);


/*
|--------------------------------------------------------------------------
| Listen for Input Changes
|--------------------------------------------------------------------------
*/

document.addEventListener(
    "input",
    function(event) {

        if (
            event.target.classList.contains(
                "quantity"
            ) ||
            event.target.classList.contains(
                "unit-price"
            ) ||
            event.target.classList.contains(
                "discount-percent"
            ) ||
            event.target.classList.contains(
                "tax-percent"
            )
        ) {

            calculateTotals();
        }
    }
);


/*
|--------------------------------------------------------------------------
| Supplier Payment Terms
|--------------------------------------------------------------------------
*/

document.getElementById(
    "supplier_id"
).addEventListener(
    "change",
    function() {

        const option =
            this.options[
                this.selectedIndex
            ];

        const paymentTerms =
            option.dataset.paymentTerms || "";

        const paymentField =
            document.getElementById(
                "payment_terms"
            );

        if (
            paymentTerms !== "" &&
            paymentField.value === ""
        ) {

            paymentField.value =
                paymentTerms;
        }
    }
);


/*
|--------------------------------------------------------------------------
| Initial Calculation
|--------------------------------------------------------------------------
*/

calculateTotals();

</script>

</body>

</html>