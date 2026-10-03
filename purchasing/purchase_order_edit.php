<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";

$isAdmin = ($_SESSION["role"] ?? "") === "admin";

if (!$isAdmin) {
    http_response_code(403);
    die("Access denied. Administrator privileges are required.");
}

$po_id = (int)($_GET["id"] ?? $_POST["id"] ?? 0);

if ($po_id <= 0) {
    die("Invalid Purchase Order.");
}

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$csrf_token = $_SESSION["csrf_token"];

$errors = [];
$success = "";

/*
|--------------------------------------------------------------------------
| Helper
|--------------------------------------------------------------------------
*/

function money_value($value): float
{
    return round((float)$value, 2);
}

function post_array($key): array
{
    return isset($_POST[$key]) && is_array($_POST[$key])
        ? $_POST[$key]
        : [];
}

/*
|--------------------------------------------------------------------------
| Load Suppliers
|--------------------------------------------------------------------------
*/

$suppliers = [];

try {

    $stmt = $pdo->query("
        SELECT
            id,
            supplier_name,
            payment_terms
        FROM suppliers
        WHERE status = 'active'
        ORDER BY supplier_name ASC
    ");

    $suppliers = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Exception $e) {

    $errors[] = "Unable to load suppliers.";

}

/*
|--------------------------------------------------------------------------
| Load Products
|--------------------------------------------------------------------------
*/

$products = [];

try {

    $stmt = $pdo->query("
        SELECT
            id,
            product_name,
            sku,
            unit
        FROM products
        WHERE status = 'Active'
        ORDER BY product_name ASC
    ");

    $products = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Exception $e) {

    $errors[] = "Unable to load products.";

}

/*
|--------------------------------------------------------------------------
| Load Purchase Order
|--------------------------------------------------------------------------
*/

$purchase_order = null;
$existing_items = [];

try {

    $stmt = $pdo->prepare("
        SELECT
            *
        FROM purchase_orders
        WHERE id = :id
        LIMIT 1
    ");

    $stmt->execute([
        ":id" => $po_id
    ]);

    $purchase_order = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$purchase_order) {
        die("Purchase Order not found.");
    }

    /*
    |--------------------------------------------------------------------------
    | Only DRAFT orders can be edited
    |--------------------------------------------------------------------------
    */

    if ($purchase_order["status"] !== "DRAFT") {
        die(
            "This Purchase Order can no longer be edited because its status is "
            . htmlspecialchars($purchase_order["status"])
            . "."
        );
    }

    $item_stmt = $pdo->prepare("
        SELECT
            poi.*,
            p.product_name,
            p.sku,
            p.unit
        FROM purchase_order_items poi
        INNER JOIN products p
            ON p.id = poi.product_id
        WHERE poi.purchase_order_id = :purchase_order_id
        ORDER BY poi.id ASC
    ");

    $item_stmt->execute([
        ":purchase_order_id" => $po_id
    ]);

    $existing_items = $item_stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Exception $e) {

    die("Unable to load Purchase Order.");

}

/*
|--------------------------------------------------------------------------
| Handle Update
|--------------------------------------------------------------------------
*/

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    /*
    |--------------------------------------------------------------------------
    | CSRF
    |--------------------------------------------------------------------------
    */

    $posted_token = $_POST["csrf_token"] ?? "";

    if (
        !hash_equals(
            $_SESSION["csrf_token"],
            $posted_token
        )
    ) {
        $errors[] = "Invalid security token. Please refresh the page and try again.";
    }

    /*
    |--------------------------------------------------------------------------
    | Confirm PO is still DRAFT
    |--------------------------------------------------------------------------
    */

    try {

        $lock_stmt = $pdo->prepare("
            SELECT
                id,
                status
            FROM purchase_orders
            WHERE id = :id
            FOR UPDATE
        ");

        /*
        |--------------------------------------------------------------------------
        | We only use this after starting the transaction below.
        | So don't execute it here.
        |--------------------------------------------------------------------------
        */

    } catch (Exception $e) {
        $errors[] = "Unable to verify Purchase Order status.";
    }

    /*
    |--------------------------------------------------------------------------
    | Read Form Values
    |--------------------------------------------------------------------------
    */

    $supplier_id = (int)($_POST["supplier_id"] ?? 0);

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

    $shipping_method = trim(
        $_POST["shipping_method"] ?? ""
    );

    $reference_number = trim(
        $_POST["reference_number"] ?? ""
    );

    $delivery_address = trim(
        $_POST["delivery_address"] ?? ""
    );

    $notes = trim(
        $_POST["notes"] ?? ""
    );

    /*
    |--------------------------------------------------------------------------
    | Product Arrays
    |--------------------------------------------------------------------------
    */

    $product_ids = post_array("product_id");
    $quantities = post_array("quantity");
    $unit_prices = post_array("unit_price");
    $discount_percents = post_array("discount_percent");
    $tax_percents = post_array("tax_percent");

    /*
    |--------------------------------------------------------------------------
    | Validate Supplier
    |--------------------------------------------------------------------------
    */

    if ($supplier_id <= 0) {

        $errors[] = "Please select a supplier.";

    } else {

        $supplier_check = $pdo->prepare("
            SELECT
                id,
                supplier_name,
                payment_terms
            FROM suppliers
            WHERE id = :id
              AND status = 'active'
            LIMIT 1
        ");

        $supplier_check->execute([
            ":id" => $supplier_id
        ]);

        $selected_supplier = $supplier_check->fetch(
            PDO::FETCH_ASSOC
        );

        if (!$selected_supplier) {
            $errors[] = "Selected supplier is invalid or inactive.";
        }

    }

    /*
    |--------------------------------------------------------------------------
    | Validate Dates
    |--------------------------------------------------------------------------
    */

    if ($order_date === "") {

        $errors[] = "Order date is required.";

    } else {

        $date_check = DateTime::createFromFormat(
            "Y-m-d",
            $order_date
        );

        if (
            !$date_check ||
            $date_check->format("Y-m-d") !== $order_date
        ) {
            $errors[] = "Invalid order date.";
        }

    }

    if ($expected_date !== "") {

        $expected_check = DateTime::createFromFormat(
            "Y-m-d",
            $expected_date
        );

        if (
            !$expected_check ||
            $expected_check->format("Y-m-d") !== $expected_date
        ) {
            $errors[] = "Invalid expected delivery date.";
        }

    }

    if (
        $order_date !== "" &&
        $expected_date !== ""
    ) {

        if ($expected_date < $order_date) {
            $errors[] =
                "Expected delivery date cannot be earlier than the order date.";
        }

    }

    /*
    |--------------------------------------------------------------------------
    | Validate Currency
    |--------------------------------------------------------------------------
    */

    if (
        $currency === "" ||
        !preg_match('/^[A-Z]{3,10}$/', $currency)
    ) {

        $errors[] = "Currency must contain 3 to 10 letters.";

    }

    /*
    |--------------------------------------------------------------------------
    | Validate Products
    |--------------------------------------------------------------------------
    */

    $items_to_save = [];

    if (empty($product_ids)) {

        $errors[] = "Please add at least one product.";

    } else {

        $row_count = count($product_ids);

        $seen_products = [];

        for ($i = 0; $i < $row_count; $i++) {

            $product_id = (int)($product_ids[$i] ?? 0);

            $quantity = money_value(
                $quantities[$i] ?? 0
            );

            $unit_price = money_value(
                $unit_prices[$i] ?? 0
            );

            $discount_percent = money_value(
                $discount_percents[$i] ?? 0
            );

            $tax_percent = money_value(
                $tax_percents[$i] ?? 0
            );

            /*
            |--------------------------------------------------------------------------
            | Ignore completely empty rows
            |--------------------------------------------------------------------------
            */

            if (
                $product_id <= 0 &&
                $quantity <= 0 &&
                $unit_price <= 0
            ) {
                continue;
            }

            if ($product_id <= 0) {

                $errors[] =
                    "Product is missing on line " . ($i + 1) . ".";

                continue;

            }

            if (in_array($product_id, $seen_products, true)) {

                $errors[] =
                    "The same product cannot appear more than once in the order.";

                continue;

            }

            $seen_products[] = $product_id;

            if ($quantity <= 0) {

                $errors[] =
                    "Quantity must be greater than zero on line "
                    . ($i + 1)
                    . ".";

            }

            if ($unit_price < 0) {

                $errors[] =
                    "Unit price cannot be negative on line "
                    . ($i + 1)
                    . ".";

            }

            if (
                $discount_percent < 0 ||
                $discount_percent > 100
            ) {

                $errors[] =
                    "Discount percentage must be between 0 and 100 on line "
                    . ($i + 1)
                    . ".";

            }

            if (
                $tax_percent < 0 ||
                $tax_percent > 100
            ) {

                $errors[] =
                    "Tax percentage must be between 0 and 100 on line "
                    . ($i + 1)
                    . ".";

            }

            /*
            |--------------------------------------------------------------------------
            | Calculations
            |--------------------------------------------------------------------------
            */

            $gross = money_value(
                $quantity * $unit_price
            );

            $discount_amount = money_value(
                $gross * ($discount_percent / 100)
            );

            $line_subtotal = money_value(
                $gross - $discount_amount
            );

            $tax_amount = money_value(
                $line_subtotal * ($tax_percent / 100)
            );

            $line_total = money_value(
                $line_subtotal + $tax_amount
            );

            $items_to_save[] = [

                "product_id" => $product_id,

                "quantity" => $quantity,

                "unit_price" => $unit_price,

                "discount_percent" => $discount_percent,

                "discount_amount" => $discount_amount,

                "tax_percent" => $tax_percent,

                "tax_amount" => $tax_amount,

                "line_subtotal" => $line_subtotal,

                "line_total" => $line_total

            ];

        }

        if (empty($items_to_save)) {

            $errors[] =
                "Please add at least one valid product.";

        }

    }

    /*
    |--------------------------------------------------------------------------
    | Calculate Order Totals
    |--------------------------------------------------------------------------
    */

    $subtotal = 0;
    $discount_amount_total = 0;
    $tax_amount_total = 0;
    $total_amount = 0;

    foreach ($items_to_save as $item) {

        $subtotal += $item["line_subtotal"];

        $discount_amount_total +=
            $item["discount_amount"];

        $tax_amount_total +=
            $item["tax_amount"];

        $total_amount +=
            $item["line_total"];

    }

    $subtotal = money_value($subtotal);
    $discount_amount_total = money_value(
        $discount_amount_total
    );
    $tax_amount_total = money_value(
        $tax_amount_total
    );
    $total_amount = money_value(
        $total_amount
    );

    /*
    |--------------------------------------------------------------------------
    | Preserve Existing Charges
    |--------------------------------------------------------------------------
    */

    $shipping_amount = money_value(
        $purchase_order["shipping_amount"]
    );

    $other_charges = money_value(
        $purchase_order["other_charges"]
    );

    $total_amount = money_value(
        $subtotal
        + $tax_amount_total
        + $shipping_amount
        + $other_charges
    );

    /*
    |--------------------------------------------------------------------------
    | Save
    |--------------------------------------------------------------------------
    */

    if (empty($errors)) {

        try {

            $pdo->beginTransaction();

            /*
            |--------------------------------------------------------------------------
            | Lock PO
            |--------------------------------------------------------------------------
            */

            $lock_stmt = $pdo->prepare("
                SELECT
                    *
                FROM purchase_orders
                WHERE id = :id
                FOR UPDATE
            ");

            $lock_stmt->execute([
                ":id" => $po_id
            ]);

            $locked_po = $lock_stmt->fetch(
                PDO::FETCH_ASSOC
            );

            if (!$locked_po) {

                throw new Exception(
                    "Purchase Order no longer exists."
                );

            }

            if ($locked_po["status"] !== "DRAFT") {

                throw new Exception(
                    "This Purchase Order is no longer in DRAFT status."
                );

            }

            /*
            |--------------------------------------------------------------------------
            | Update Header
            |--------------------------------------------------------------------------
            */

            $update_stmt = $pdo->prepare("
                UPDATE purchase_orders
                SET
                    supplier_id = :supplier_id,
                    order_date = :order_date,
                    expected_date = :expected_date,
                    currency = :currency,
                    payment_terms = :payment_terms,
                    shipping_method = :shipping_method,
                    reference_number = :reference_number,
                    delivery_address = :delivery_address,
                    subtotal = :subtotal,
                    discount_amount = :discount_amount,
                    tax_amount = :tax_amount,
                    shipping_amount = :shipping_amount,
                    other_charges = :other_charges,
                    total_amount = :total_amount,
                    notes = :notes
                WHERE id = :id
            ");

            $update_stmt->execute([

                ":supplier_id" => $supplier_id,

                ":order_date" => $order_date,

                ":expected_date" =>
                    $expected_date !== ""
                        ? $expected_date
                        : null,

                ":currency" => $currency,

                ":payment_terms" =>
                    $payment_terms !== ""
                        ? $payment_terms
                        : null,

                ":shipping_method" =>
                    $shipping_method !== ""
                        ? $shipping_method
                        : null,

                ":reference_number" =>
                    $reference_number !== ""
                        ? $reference_number
                        : null,

                ":delivery_address" =>
                    $delivery_address !== ""
                        ? $delivery_address
                        : null,

                ":subtotal" => $subtotal,

                ":discount_amount" =>
                    $discount_amount_total,

                ":tax_amount" =>
                    $tax_amount_total,

                ":shipping_amount" =>
                    $shipping_amount,

                ":other_charges" =>
                    $other_charges,

                ":total_amount" =>
                    $total_amount,

                ":notes" =>
                    $notes !== ""
                        ? $notes
                        : null,

                ":id" => $po_id

            ]);

            /*
            |--------------------------------------------------------------------------
            | Capture Old Items For Audit
            |--------------------------------------------------------------------------
            */

            $old_items_stmt = $pdo->prepare("
                SELECT
                    id,
                    product_id,
                    ordered_quantity,
                    unit_price,
                    discount_percent,
                    discount_amount,
                    tax_percent,
                    tax_amount,
                    line_subtotal,
                    line_total
                FROM purchase_order_items
                WHERE purchase_order_id = :id
                ORDER BY id ASC
            ");

            $old_items_stmt->execute([
                ":id" => $po_id
            ]);

            $old_items =
                $old_items_stmt->fetchAll(
                    PDO::FETCH_ASSOC
                );

            /*
            |--------------------------------------------------------------------------
            | Delete Existing Items
            |--------------------------------------------------------------------------
            */

            $delete_items = $pdo->prepare("
                DELETE FROM purchase_order_items
                WHERE purchase_order_id = :id
            ");

            $delete_items->execute([
                ":id" => $po_id
            ]);

            /*
            |--------------------------------------------------------------------------
            | Insert Updated Items
            |--------------------------------------------------------------------------
            */

            $insert_item = $pdo->prepare("
                INSERT INTO purchase_order_items (
                    purchase_order_id,
                    product_id,
                    description,
                    ordered_quantity,
                    received_quantity,
                    outstanding_quantity,
                    unit_price,
                    discount_percent,
                    discount_amount,
                    tax_percent,
                    tax_amount,
                    line_subtotal,
                    line_total,
                    notes
                )
                VALUES (
                    :purchase_order_id,
                    :product_id,
                    :description,
                    :ordered_quantity,
                    0.00,
                    :outstanding_quantity,
                    :unit_price,
                    :discount_percent,
                    :discount_amount,
                    :tax_percent,
                    :tax_amount,
                    :line_subtotal,
                    :line_total,
                    NULL
                )
            ");

            foreach ($items_to_save as $item) {

                $insert_item->execute([

                    ":purchase_order_id" =>
                        $po_id,

                    ":product_id" =>
                        $item["product_id"],

                    ":description" =>
                        null,

                    ":ordered_quantity" =>
                        $item["quantity"],

                    ":outstanding_quantity" =>
                        $item["quantity"],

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

            $old_values = [

                "supplier_id" =>
                    $locked_po["supplier_id"],

                "order_date" =>
                    $locked_po["order_date"],

                "expected_date" =>
                    $locked_po["expected_date"],

                "currency" =>
                    $locked_po["currency"],

                "payment_terms" =>
                    $locked_po["payment_terms"],

                "shipping_method" =>
                    $locked_po["shipping_method"],

                "reference_number" =>
                    $locked_po["reference_number"],

                "delivery_address" =>
                    $locked_po["delivery_address"],

                "subtotal" =>
                    $locked_po["subtotal"],

                "discount_amount" =>
                    $locked_po["discount_amount"],

                "tax_amount" =>
                    $locked_po["tax_amount"],

                "shipping_amount" =>
                    $locked_po["shipping_amount"],

                "other_charges" =>
                    $locked_po["other_charges"],

                "total_amount" =>
                    $locked_po["total_amount"],

                "notes" =>
                    $locked_po["notes"],

                "items" =>
                    $old_items

            ];

            $new_values = [

                "supplier_id" =>
                    $supplier_id,

                "order_date" =>
                    $order_date,

                "expected_date" =>
                    $expected_date !== ""
                        ? $expected_date
                        : null,

                "currency" =>
                    $currency,

                "payment_terms" =>
                    $payment_terms !== ""
                        ? $payment_terms
                        : null,

                "shipping_method" =>
                    $shipping_method !== ""
                        ? $shipping_method
                        : null,

                "reference_number" =>
                    $reference_number !== ""
                        ? $reference_number
                        : null,

                "delivery_address" =>
                    $delivery_address !== ""
                        ? $delivery_address
                        : null,

                "subtotal" =>
                    $subtotal,

                "discount_amount" =>
                    $discount_amount_total,

                "tax_amount" =>
                    $tax_amount_total,

                "shipping_amount" =>
                    $shipping_amount,

                "other_charges" =>
                    $other_charges,

                "total_amount" =>
                    $total_amount,

                "notes" =>
                    $notes !== ""
                        ? $notes
                        : null,

                "items" =>
                    $items_to_save

            ];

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
                    :entity_type,
                    :entity_id,
                    :action,
                    :description,
                    :old_values,
                    :new_values,
                    :performed_by
                )
            ");

            $audit_stmt->execute([

                ":entity_type" =>
                    "PURCHASE_ORDER",

                ":entity_id" =>
                    $po_id,

                ":action" =>
                    "UPDATED",

                ":description" =>
                    "Draft purchase order updated.",

                ":old_values" =>
                    json_encode(
                        $old_values,
                        JSON_UNESCAPED_UNICODE
                    ),

                ":new_values" =>
                    json_encode(
                        $new_values,
                        JSON_UNESCAPED_UNICODE
                    ),

                ":performed_by" =>
                    (int)$_SESSION["user_id"]

            ]);

            $pdo->commit();

            header(
                "Location: purchase_order_view.php?id="
                . $po_id
                . "&updated=1"
            );

            exit;

        } catch (Exception $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $errors[] =
                $e->getMessage();

        }

    }

    /*
    |--------------------------------------------------------------------------
    | Rebuild Form Data After Validation Error
    |--------------------------------------------------------------------------
    */

    if (!empty($errors)) {

        $purchase_order["supplier_id"] =
            $supplier_id;

        $purchase_order["order_date"] =
            $order_date;

        $purchase_order["expected_date"] =
            $expected_date;

        $purchase_order["currency"] =
            $currency;

        $purchase_order["payment_terms"] =
            $payment_terms;

        $purchase_order["shipping_method"] =
            $shipping_method;

        $purchase_order["reference_number"] =
            $reference_number;

        $purchase_order["delivery_address"] =
            $delivery_address;

        $purchase_order["notes"] =
            $notes;

        $purchase_order["subtotal"] =
            $subtotal;

        $purchase_order["discount_amount"] =
            $discount_amount_total;

        $purchase_order["tax_amount"] =
            $tax_amount_total;

        $purchase_order["total_amount"] =
            $total_amount;

        $existing_items = [];

        for ($i = 0; $i < count($product_ids); $i++) {

            $product_id =
                (int)($product_ids[$i] ?? 0);

            if ($product_id <= 0) {
                continue;
            }

            $product_name = "";
            $sku = "";
            $unit = "";

            foreach ($products as $product) {

                if (
                    (int)$product["id"] ===
                    $product_id
                ) {

                    $product_name =
                        $product["product_name"];

                    $sku =
                        $product["sku"];

                    $unit =
                        $product["unit"];

                    break;
                }

            }

            $existing_items[] = [

                "product_id" =>
                    $product_id,

                "product_name" =>
                    $product_name,

                "sku" =>
                    $sku,

                "unit" =>
                    $unit,

                "ordered_quantity" =>
                    money_value(
                        $quantities[$i] ?? 0
                    ),

                "unit_price" =>
                    money_value(
                        $unit_prices[$i] ?? 0
                    ),

                "discount_percent" =>
                    money_value(
                        $discount_percents[$i] ?? 0
                    ),

                "tax_percent" =>
                    money_value(
                        $tax_percents[$i] ?? 0
                    )

            ];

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
        Edit Purchase Order
        <?= htmlspecialchars(
            $purchase_order["po_number"]
        ) ?>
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
            color: #2563eb;
            text-decoration: none;
            font-weight: bold;
        }

        .card {
            background: white;
            border-radius: 10px;
            padding: 25px;
            margin-bottom: 20px;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.08);
        }

        .card-title {
            margin: 0 0 20px;
            font-size: 19px;
        }

        .po-title {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
        }

        .po-number {
            font-size: 25px;
            font-weight: bold;
        }

        .draft-badge {
            display: inline-block;
            padding: 7px 13px;
            border-radius: 20px;
            background: #e5e7eb;
            color: #374151;
            font-size: 13px;
            font-weight: bold;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 18px;
        }

        .form-group {
            display: flex;
            flex-direction: column;
        }

        .form-group.full {
            grid-column: 1 / -1;
        }

        label {
            font-weight: bold;
            margin-bottom: 7px;
            font-size: 14px;
        }

        input,
        select,
        textarea {
            width: 100%;
            padding: 10px 11px;
            border: 1px solid #d1d5db;
            border-radius: 6px;
            font-size: 14px;
            background: white;
        }

        input:focus,
        select:focus,
        textarea:focus {
            outline: none;
            border-color: #2563eb;
            box-shadow: 0 0 0 2px rgba(37, 99, 235, 0.1);
        }

        textarea {
            min-height: 100px;
            resize: vertical;
        }

        .table-wrapper {
            overflow-x: auto;
        }

        .items-table {
            width: 100%;
            border-collapse: collapse;
            min-width: 1050px;
        }

        .items-table th,
        .items-table td {
            padding: 10px 8px;
            border-bottom: 1px solid #e5e7eb;
            vertical-align: middle;
        }

        .items-table th {
            background: #f9fafb;
            text-align: left;
            font-size: 13px;
        }

        .items-table input,
        .items-table select {
            min-width: 90px;
        }

        .product-select {
            min-width: 240px !important;
        }

        .remove-btn {
            background: #dc2626;
            color: white;
            border: none;
            border-radius: 5px;
            padding: 8px 11px;
            cursor: pointer;
        }

        .remove-btn:hover {
            background: #b91c1c;
        }

        .add-row {
            margin-top: 15px;
            background: #16a34a;
            color: white;
            border: none;
            padding: 10px 15px;
            border-radius: 6px;
            cursor: pointer;
            font-weight: bold;
        }

        .add-row:hover {
            background: #15803d;
        }

        .totals {
            max-width: 430px;
            margin-left: auto;
            margin-top: 25px;
        }

        .total-row {
            display: flex;
            justify-content: space-between;
            padding: 9px 0;
            border-bottom: 1px solid #e5e7eb;
        }

        .grand-total {
            font-size: 20px;
            font-weight: bold;
            border-bottom: none;
            padding-top: 15px;
        }

        .form-actions {
            display: flex;
            justify-content: flex-end;
            gap: 10px;
            flex-wrap: wrap;
        }

        .btn {
            display: inline-block;
            padding: 11px 18px;
            border: none;
            border-radius: 6px;
            text-decoration: none;
            cursor: pointer;
            font-size: 14px;
            font-weight: bold;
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

        .alert {
            padding: 13px 16px;
            border-radius: 6px;
            margin-bottom: 20px;
        }

        .alert-error {
            background: #fee2e2;
            color: #991b1b;
            border: 1px solid #fca5a5;
        }

        .info {
            padding: 12px 15px;
            background: #eff6ff;
            border: 1px solid #bfdbfe;
            color: #1e40af;
            border-radius: 6px;
            margin-bottom: 20px;
            line-height: 1.5;
        }

        .muted {
            color: #6b7280;
            font-size: 13px;
        }

        @media (max-width: 750px) {

            .container {
                padding: 0 12px;
            }

            .form-grid {
                grid-template-columns: 1fr;
            }

            .form-group.full {
                grid-column: auto;
            }

            .po-title {
                flex-direction: column;
                align-items: flex-start;
            }

            .form-actions {
                flex-direction: column;
            }

            .form-actions .btn {
                width: 100%;
                text-align: center;
            }

        }

    </style>

</head>

<body>

<div class="header">

    <h1>
        Edit Purchase Order
    </h1>

    <p>
        Modify draft purchase order
    </p>

</div>

<div class="container">

    <a
        href="purchase_order_view.php?id=<?= $po_id ?>"
        class="back-link"
    >
        ← Back to Purchase Order
    </a>

    <?php if (!empty($errors)): ?>

        <div class="alert alert-error">

            <strong>
                Please correct the following:
            </strong>

            <ul>

                <?php foreach ($errors as $error): ?>

                    <li>
                        <?= htmlspecialchars($error) ?>
                    </li>

                <?php endforeach; ?>

            </ul>

        </div>

    <?php endif; ?>

    <div class="card">

        <div class="po-title">

            <div>

                <div class="po-number">

                    <?= htmlspecialchars(
                        $purchase_order["po_number"]
                    ) ?>

                </div>

                <div class="muted">
                    Draft Purchase Order
                </div>

            </div>

            <span class="draft-badge">
                DRAFT
            </span>

        </div>

    </div>

    <div class="info">

        <strong>Important:</strong>
        Editing this Purchase Order does not change product stock.
        Stock will only be affected later when goods are actually received.

    </div>

    <form
        method="POST"
        action=""
        id="purchaseOrderForm"
    >

        <input
            type="hidden"
            name="id"
            value="<?= $po_id ?>"
        >

        <input
            type="hidden"
            name="csrf_token"
            value="<?= htmlspecialchars($csrf_token) ?>"
        >

        <!-- Order Details -->

        <div class="card">

            <h2 class="card-title">
                Order Details
            </h2>

            <div class="form-grid">

                <div class="form-group">

                    <label for="supplier_id">
                        Supplier *
                    </label>

                    <select
                        name="supplier_id"
                        id="supplier_id"
                        required
                    >

                        <option value="">
                            Select Supplier
                        </option>

                        <?php foreach (
                            $suppliers as $supplier
                        ): ?>

                            <option
                                value="<?= (int)$supplier["id"] ?>"
                                data-payment-terms="<?= htmlspecialchars(
                                    $supplier["payment_terms"] ?? "",
                                    ENT_QUOTES
                                ) ?>"
                                <?= (
                                    (int)$purchase_order[
                                        "supplier_id"
                                    ] ===
                                    (int)$supplier["id"]
                                )
                                    ? "selected"
                                    : ""
                                ?>
                            >

                                <?= htmlspecialchars(
                                    $supplier["supplier_name"]
                                ) ?>

                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>

                <div class="form-group">

                    <label for="currency">
                        Currency *
                    </label>

                    <input
                        type="text"
                        name="currency"
                        id="currency"
                        value="<?= htmlspecialchars(
                            $purchase_order["currency"]
                        ) ?>"
                        maxlength="10"
                        required
                    >

                </div>

                <div class="form-group">

                    <label for="order_date">
                        Order Date *
                    </label>

                    <input
                        type="date"
                        name="order_date"
                        id="order_date"
                        value="<?= htmlspecialchars(
                            $purchase_order["order_date"]
                        ) ?>"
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
                        value="<?= htmlspecialchars(
                            $purchase_order["expected_date"] ?? ""
                        ) ?>"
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
                        value="<?= htmlspecialchars(
                            $purchase_order["payment_terms"] ?? ""
                        ) ?>"
                        maxlength="100"
                        placeholder="e.g. Cash, 30 Days"
                    >

                </div>

                <div class="form-group">

                    <label for="shipping_method">
                        Shipping Method
                    </label>

                    <input
                        type="text"
                        name="shipping_method"
                        id="shipping_method"
                        value="<?= htmlspecialchars(
                            $purchase_order["shipping_method"] ?? ""
                        ) ?>"
                        maxlength="100"
                        placeholder="e.g. Supplier Delivery"
                    >

                </div>

                <div class="form-group">

                    <label for="reference_number">
                        External Reference
                    </label>

                    <input
                        type="text"
                        name="reference_number"
                        id="reference_number"
                        value="<?= htmlspecialchars(
                            $purchase_order["reference_number"] ?? ""
                        ) ?>"
                        maxlength="100"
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
                        value="<?= htmlspecialchars(
                            $purchase_order["delivery_address"] ?? ""
                        ) ?>"
                        maxlength="255"
                    >

                </div>

                <div class="form-group full">

                    <label for="notes">
                        Notes
                    </label>

                    <textarea
                        name="notes"
                        id="notes"
                        placeholder="Additional notes..."
                    ><?= htmlspecialchars(
                        $purchase_order["notes"] ?? ""
                    ) ?></textarea>

                </div>

            </div>

        </div>

        <!-- Products -->

        <div class="card">

            <h2 class="card-title">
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

                    <?php foreach (
                        $existing_items as $item
                    ): ?>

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

                                    <?php foreach (
                                        $products as $product
                                    ): ?>

                                        <option
                                            value="<?= (int)$product["id"] ?>"
                                            <?= (
                                                (int)$product["id"] ===
                                                (int)$item["product_id"]
                                            )
                                                ? "selected"
                                                : ""
                                            ?>
                                        >

                                            <?= htmlspecialchars(
                                                $product["product_name"]
                                            ) ?>

                                            <?php if (
                                                !empty(
                                                    $product["sku"]
                                                )
                                            ): ?>

                                                —
                                                <?= htmlspecialchars(
                                                    $product["sku"]
                                                ) ?>

                                            <?php endif; ?>

                                        </option>

                                    <?php endforeach; ?>

                                </select>

                            </td>

                            <td>

                                <input
                                    type="number"
                                    name="quantity[]"
                                    class="quantity"
                                    min="0.01"
                                    step="0.01"
                                    value="<?= htmlspecialchars(
                                        $item[
                                            "ordered_quantity"
                                        ]
                                    ) ?>"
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
                                    value="<?= htmlspecialchars(
                                        $item[
                                            "unit_price"
                                        ]
                                    ) ?>"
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
                                    value="<?= htmlspecialchars(
                                        $item[
                                            "discount_percent"
                                        ]
                                    ) ?>"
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
                                    value="<?= htmlspecialchars(
                                        $item[
                                            "tax_percent"
                                        ]
                                    ) ?>"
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

                    <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

            <button
                type="button"
                class="add-row"
                onclick="addRow()"
            >
                + Add Product
            </button>

            <div class="totals">

                <div class="total-row">

                    <span>
                        Subtotal
                    </span>

                    <strong id="subtotalDisplay">
                        0.00
                    </strong>

                </div>

                <div class="total-row">

                    <span>
                        Discount
                    </span>

                    <strong id="discountDisplay">
                        0.00
                    </strong>

                </div>

                <div class="total-row">

                    <span>
                        Tax
                    </span>

                    <strong id="taxDisplay">
                        0.00
                    </strong>

                </div>

                <div class="total-row">

                    <span>
                        Shipping
                    </span>

                    <strong id="shippingDisplay">
                        <?= number_format(
                            (float)$purchase_order[
                                "shipping_amount"
                            ],
                            2
                        ) ?>
                    </strong>

                </div>

                <div class="total-row">

                    <span>
                        Other Charges
                    </span>

                    <strong id="otherChargesDisplay">
                        <?= number_format(
                            (float)$purchase_order[
                                "other_charges"
                            ],
                            2
                        ) ?>
                    </strong>

                </div>

                <div class="total-row grand-total">

                    <span>
                        Grand Total
                    </span>

                    <strong id="grandTotalDisplay">
                        0.00
                    </strong>

                </div>

            </div>

        </div>

        <!-- Actions -->

        <div class="card">

            <div class="form-actions">

                <a
                    href="purchase_order_view.php?id=<?= $po_id ?>"
                    class="btn btn-secondary"
                >
                    Cancel
                </a>

                <button
                    type="submit"
                    class="btn btn-primary"
                >
                    Save Changes
                </button>

            </div>

        </div>

    </form>

</div>

<script>

const itemsBody = document.getElementById("itemsBody");

const shippingAmount =
    <?= json_encode(
        (float)$purchase_order["shipping_amount"]
    ) ?>;

const otherCharges =
    <?= json_encode(
        (float)$purchase_order["other_charges"]
    ) ?>;

/*
|--------------------------------------------------------------------------
| Escape HTML
|--------------------------------------------------------------------------
*/

function escapeHtml(value) {

    return String(value)
        .replace(/&/g, "&amp;")
        .replace(/</g, "&lt;")
        .replace(/>/g, "&gt;")
        .replace(/"/g, "&quot;")
        .replace(/'/g, "&#039;");

}

/*
|--------------------------------------------------------------------------
| Product Options
|--------------------------------------------------------------------------
*/

const productOptions = `
    <option value="">Select Product</option>
    <?php foreach ($products as $product): ?>

        <option value="<?= (int)$product["id"] ?>">

            <?= htmlspecialchars(
                $product["product_name"],
                ENT_QUOTES
            ) ?>

            <?php if (!empty($product["sku"])): ?>

                —
                <?= htmlspecialchars(
                    $product["sku"],
                    ENT_QUOTES
                ) ?>

            <?php endif; ?>

        </option>

    <?php endforeach; ?>
`;

/*
|--------------------------------------------------------------------------
| Add Row
|--------------------------------------------------------------------------
*/

function addRow() {

    const row = document.createElement("tr");

    row.className = "item-row";

    row.innerHTML = `

        <td>

            <select
                name="product_id[]"
                class="product-select"
                required
            >

                ${productOptions}

            </select>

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

    `;

    itemsBody.appendChild(row);

    attachRowListeners(row);

    calculateTotals();

}

/*
|--------------------------------------------------------------------------
| Remove Row
|--------------------------------------------------------------------------
*/

function removeRow(button) {

    const rows =
        itemsBody.querySelectorAll(".item-row");

    if (rows.length <= 1) {

        alert(
            "A Purchase Order must contain at least one product."
        );

        return;
    }

    button
        .closest(".item-row")
        .remove();

    calculateTotals();

}

/*
|--------------------------------------------------------------------------
| Calculate Row
|--------------------------------------------------------------------------
*/

function calculateRow(row) {

    const quantity = parseFloat(
        row.querySelector(".quantity")?.value || 0
    );

    const unitPrice = parseFloat(
        row.querySelector(".unit-price")?.value || 0
    );

    const discountPercent = parseFloat(
        row.querySelector(".discount-percent")?.value || 0
    );

    const taxPercent = parseFloat(
        row.querySelector(".tax-percent")?.value || 0
    );

    const gross =
        quantity * unitPrice;

    const discount =
        gross * (discountPercent / 100);

    const subtotal =
        gross - discount;

    const tax =
        subtotal * (taxPercent / 100);

    const total =
        subtotal + tax;

    const lineTotal =
        row.querySelector(".line-total");

    if (lineTotal) {

        lineTotal.textContent =
            total.toFixed(2);

    }

    return {

        gross: gross,

        discount: discount,

        subtotal: subtotal,

        tax: tax,

        total: total

    };

}

/*
|--------------------------------------------------------------------------
| Calculate Totals
|--------------------------------------------------------------------------
*/

function calculateTotals() {

    let subtotal = 0;
    let discount = 0;
    let tax = 0;

    const rows =
        itemsBody.querySelectorAll(".item-row");

    rows.forEach(function(row) {

        const values =
            calculateRow(row);

        subtotal += values.subtotal;

        discount += values.discount;

        tax += values.tax;

    });

    const grandTotal =
        subtotal
        + tax
        + shippingAmount
        + otherCharges;

    document.getElementById(
        "subtotalDisplay"
    ).textContent =
        subtotal.toFixed(2);

    document.getElementById(
        "discountDisplay"
    ).textContent =
        discount.toFixed(2);

    document.getElementById(
        "taxDisplay"
    ).textContent =
        tax.toFixed(2);

    document.getElementById(
        "grandTotalDisplay"
    ).textContent =
        grandTotal.toFixed(2);

}

/*
|--------------------------------------------------------------------------
| Attach Row Listeners
|--------------------------------------------------------------------------
*/

function attachRowListeners(row) {

    row.querySelectorAll("input, select")
        .forEach(function(element) {

            element.addEventListener(
                "input",
                calculateTotals
            );

            element.addEventListener(
                "change",
                calculateTotals
            );

        });

}

/*
|--------------------------------------------------------------------------
| Existing Rows
|--------------------------------------------------------------------------
*/

document
    .querySelectorAll(".item-row")
    .forEach(function(row) {

        attachRowListeners(row);

    });

/*
|--------------------------------------------------------------------------
| Supplier Payment Terms
|--------------------------------------------------------------------------
*/

const supplierSelect =
    document.getElementById("supplier_id");

const paymentTerms =
    document.getElementById("payment_terms");

supplierSelect.addEventListener(
    "change",
    function() {

        const option =
            this.options[this.selectedIndex];

        if (
            option &&
            option.dataset.paymentTerms
        ) {

            paymentTerms.value =
                option.dataset.paymentTerms;

        }

    }
);

/*
|--------------------------------------------------------------------------
| Initial Calculation
|--------------------------------------------------------------------------
*/

calculateTotals();

/*
|--------------------------------------------------------------------------
| Prevent Accidental Double Submission
|--------------------------------------------------------------------------
*/

document
    .getElementById("purchaseOrderForm")
    .addEventListener(
        "submit",
        function() {

            const submitButton =
                this.querySelector(
                    'button[type="submit"]'
                );

            if (submitButton) {

                submitButton.disabled = true;

                submitButton.textContent =
                    "Saving...";

            }

        }
    );

</script>

</body>

</html>