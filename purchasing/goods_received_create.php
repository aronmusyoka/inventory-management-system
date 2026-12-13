<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";

$user_id = (int)($_SESSION["user_id"] ?? 0);

if ($user_id <= 0) {
    die("User session is missing. Please log out and log in again.");
}

/*
|--------------------------------------------------------------------------
| CSRF TOKEN
|--------------------------------------------------------------------------
*/

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$csrf_token = $_SESSION["csrf_token"];

/*
|--------------------------------------------------------------------------
| GET PURCHASE ORDER ID
|--------------------------------------------------------------------------
*/

$po_id = filter_input(INPUT_GET, "po_id", FILTER_VALIDATE_INT);

if (!$po_id || $po_id <= 0) {
    die("Invalid Purchase Order ID.");
}

/*
|--------------------------------------------------------------------------
| LOAD PURCHASE ORDER
|--------------------------------------------------------------------------
*/

$stmt = $pdo->prepare("
    SELECT
        po.id,
        po.po_number,
        po.order_date,
        po.expected_date,
        po.status,
        po.currency,
        s.id AS supplier_id,
        s.supplier_name
    FROM purchase_orders po

    INNER JOIN suppliers s
        ON s.id = po.supplier_id

    WHERE po.id = :po_id

    LIMIT 1
");

$stmt->execute([
    ":po_id" => $po_id
]);

$po = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$po) {
    die("Purchase Order not found.");
}

if (
    $po["status"] !== "APPROVED" &&
    $po["status"] !== "PARTIALLY_RECEIVED"
) {
    die(
        "This Purchase Order cannot be used to create a GRN. " .
        "Only APPROVED or PARTIALLY_RECEIVED Purchase Orders can be used."
    );
}

/*
|--------------------------------------------------------------------------
| LOAD PURCHASE ORDER ITEMS
|--------------------------------------------------------------------------
|
| IMPORTANT:
| The conversion factor is loaded from the PO item.
| We do NOT read the current product_units conversion factor.
| This protects historical purchasing transactions.
|
*/

$item_stmt = $pdo->prepare("
    SELECT
        poi.id,
        poi.product_id,

        poi.unit_id,
        poi.unit_name,
        poi.conversion_factor,

        poi.description,

        poi.ordered_quantity,
        poi.ordered_base_quantity,

        poi.received_quantity,
        poi.outstanding_quantity,

        poi.unit_price,
        poi.discount_percent,
        poi.tax_percent,
        poi.line_total,

        p.product_name,
        p.sku,
        p.unit AS base_unit

    FROM purchase_order_items poi

    INNER JOIN products p
        ON p.id = poi.product_id

    WHERE poi.purchase_order_id = :po_id

    ORDER BY poi.id ASC
");

$item_stmt->execute([
    ":po_id" => $po_id
]);

$items = $item_stmt->fetchAll(PDO::FETCH_ASSOC);

if (empty($items)) {
    die("This Purchase Order has no items.");
}

/*
|--------------------------------------------------------------------------
| FORM PROCESSING
|--------------------------------------------------------------------------
*/

$error = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    try {

        /*
        |--------------------------------------------------------------------------
        | CSRF CHECK
        |--------------------------------------------------------------------------
        */

        $posted_csrf = $_POST["csrf_token"] ?? "";

        if (
            !hash_equals(
                $_SESSION["csrf_token"],
                $posted_csrf
            )
        ) {
            throw new Exception(
                "Invalid security token. Please refresh the page and try again."
            );
        }

        /*
        |--------------------------------------------------------------------------
        | POSTED PO ID
        |--------------------------------------------------------------------------
        */

        $posted_po_id = filter_input(
            INPUT_POST,
            "po_id",
            FILTER_VALIDATE_INT
        );

        if (!$posted_po_id || $posted_po_id !== (int)$po_id) {
            throw new Exception("Invalid Purchase Order.");
        }

        /*
        |--------------------------------------------------------------------------
        | HEADER FIELDS
        |--------------------------------------------------------------------------
        */

        $received_date = trim(
            $_POST["received_date"] ?? ""
        );

        $supplier_delivery_note = trim(
            $_POST["supplier_delivery_note"] ?? ""
        );

        $supplier_invoice_number = trim(
            $_POST["supplier_invoice_number"] ?? ""
        );

        $delivery_method = trim(
            $_POST["delivery_method"] ?? ""
        );

        $notes = trim(
            $_POST["notes"] ?? ""
        );

        if ($received_date === "") {
            throw new Exception("Received date is required.");
        }

        /*
        |--------------------------------------------------------------------------
        | DATE VALIDATION
        |--------------------------------------------------------------------------
        */

        $date_object = DateTime::createFromFormat(
            "Y-m-d",
            $received_date
        );

        if (
            !$date_object ||
            $date_object->format("Y-m-d") !== $received_date
        ) {
            throw new Exception("Invalid received date.");
        }

        /*
        |--------------------------------------------------------------------------
        | POSTED ITEMS
        |--------------------------------------------------------------------------
        */

        $posted_items = $_POST["items"] ?? [];

        if (!is_array($posted_items) || empty($posted_items)) {
            throw new Exception("No GRN items were submitted.");
        }

        /*
        |--------------------------------------------------------------------------
        | START TRANSACTION
        |--------------------------------------------------------------------------
        */

        $pdo->beginTransaction();

        /*
        |--------------------------------------------------------------------------
        | LOCK PURCHASE ORDER
        |--------------------------------------------------------------------------
        */

        $lock_po = $pdo->prepare("
            SELECT
                id,
                supplier_id,
                po_number,
                status,
                currency
            FROM purchase_orders
            WHERE id = :id
            FOR UPDATE
        ");

        $lock_po->execute([
            ":id" => $po_id
        ]);

        $locked_po = $lock_po->fetch(PDO::FETCH_ASSOC);

        if (!$locked_po) {
            throw new Exception("Purchase Order not found.");
        }

        /*
        |--------------------------------------------------------------------------
        | ALLOWED PO STATUS
        |--------------------------------------------------------------------------
        */

        if (
            $locked_po["status"] !== "APPROVED" &&
            $locked_po["status"] !== "PARTIALLY_RECEIVED"
        ) {
            throw new Exception(
                "This Purchase Order is no longer available for receiving."
            );
        }

        /*
        |--------------------------------------------------------------------------
        | LOCK PO ITEMS
        |--------------------------------------------------------------------------
        */

        $lock_items = $pdo->prepare("
            SELECT
                poi.id,
                poi.purchase_order_id,
                poi.product_id,

                poi.unit_id,
                poi.unit_name,
                poi.conversion_factor,

                poi.ordered_quantity,
                poi.ordered_base_quantity,

                poi.received_quantity,
                poi.outstanding_quantity,

                poi.unit_price,
                poi.discount_percent,
                poi.tax_percent

            FROM purchase_order_items poi

            WHERE poi.purchase_order_id = :po_id

            FOR UPDATE
        ");

        $lock_items->execute([
            ":po_id" => $po_id
        ]);

        $db_items = [];

        while ($row = $lock_items->fetch(PDO::FETCH_ASSOC)) {

            $db_items[(int)$row["id"]] = $row;
        }

        if (empty($db_items)) {
            throw new Exception(
                "This Purchase Order has no items."
            );
        }

        /*
        |--------------------------------------------------------------------------
        | VALIDATE & PREPARE GRN ITEMS
        |--------------------------------------------------------------------------
        */

        $grn_items = [];

        $total_subtotal = 0.00;
        $total_tax = 0.00;
        $total_amount = 0.00;

        $has_received_quantity = false;
        $has_rejection_or_damage = false;

        foreach ($posted_items as $item_id => $posted) {

            $item_id = (int)$item_id;

            if (!isset($db_items[$item_id])) {
                throw new Exception(
                    "Invalid Purchase Order item submitted."
                );
            }

            if (!is_array($posted)) {
                throw new Exception(
                    "Invalid item data submitted."
                );
            }

            $db_item = $db_items[$item_id];

            /*
            |--------------------------------------------------------------------------
            | PURCHASE UNIT & CONVERSION
            |--------------------------------------------------------------------------
            */

            $unit_id = !empty($db_item["unit_id"])
                ? (int)$db_item["unit_id"]
                : null;

            $unit_name = trim(
                (string)($db_item["unit_name"] ?? "")
            );

            $conversion_factor = (float)(
                $db_item["conversion_factor"] ?? 1
            );

            /*
            | A valid conversion factor must always be positive.
            */

            if ($conversion_factor <= 0) {
                throw new Exception(
                    "Invalid conversion factor for Purchase Order item #" .
                    $item_id .
                    "."
                );
            }

            /*
            |--------------------------------------------------------------------------
            | QUANTITIES
            |--------------------------------------------------------------------------
            */

            $received_quantity = (float)(
                $posted["received_quantity"] ?? 0
            );

            $accepted_quantity = (float)(
                $posted["accepted_quantity"] ?? 0
            );

            $rejected_quantity = (float)(
                $posted["rejected_quantity"] ?? 0
            );

            $damaged_quantity = (float)(
                $posted["damaged_quantity"] ?? 0
            );

            if (
                $received_quantity < 0 ||
                $accepted_quantity < 0 ||
                $rejected_quantity < 0 ||
                $damaged_quantity < 0
            ) {
                throw new Exception(
                    "Quantities cannot be negative."
                );
            }

            /*
            |--------------------------------------------------------------------------
            | OUTSTANDING LIMIT
            |--------------------------------------------------------------------------
            */

            $outstanding_quantity = (float)(
                $db_item["outstanding_quantity"]
            );

            if (
                $received_quantity >
                $outstanding_quantity + 0.0001
            ) {
                throw new Exception(
                    "Received quantity for item #" .
                    $item_id .
                    " cannot exceed the outstanding quantity."
                );
            }

            /*
            |--------------------------------------------------------------------------
            | RECEIVED = ACCEPTED + REJECTED + DAMAGED
            |--------------------------------------------------------------------------
            */

            $quantity_check =
                $accepted_quantity +
                $rejected_quantity +
                $damaged_quantity;

            if (
                abs(
                    $quantity_check -
                    $received_quantity
                ) > 0.0001
            ) {
                throw new Exception(
                    "For item #" .
                    $item_id .
                    ", Accepted + Rejected + Damaged must equal Received Quantity."
                );
            }

            /*
            |--------------------------------------------------------------------------
            | SKIP EMPTY ITEMS
            |--------------------------------------------------------------------------
            */

            if ($received_quantity <= 0) {

                if (
                    $accepted_quantity > 0 ||
                    $rejected_quantity > 0 ||
                    $damaged_quantity > 0
                ) {
                    throw new Exception(
                        "Item #" .
                        $item_id .
                        " has accepted, rejected or damaged quantity but received quantity is zero."
                    );
                }

                continue;
            }

            $has_received_quantity = true;

            /*
            |--------------------------------------------------------------------------
            | BASE QUANTITY CALCULATIONS
            |--------------------------------------------------------------------------
            |
            | Example:
            |
            | Crate = 24 Bottles
            |
            | Received = 2 Crates
            |
            | Base received = 2 × 24 = 48 Bottles
            |
            */

            $received_base_quantity =
                $received_quantity *
                $conversion_factor;

            $accepted_base_quantity =
                $accepted_quantity *
                $conversion_factor;

            $rejected_base_quantity =
                $rejected_quantity *
                $conversion_factor;

            $damaged_base_quantity =
                $damaged_quantity *
                $conversion_factor;

            /*
            |--------------------------------------------------------------------------
            | BATCH
            |--------------------------------------------------------------------------
            */

            $batch_number = trim(
                $posted["batch_number"] ?? ""
            );

            $expiry_date = trim(
                $posted["expiry_date"] ?? ""
            );

            /*
            |--------------------------------------------------------------------------
            | ACCEPTED GOODS REQUIRE BATCH
            |--------------------------------------------------------------------------
            */

            if (
                $accepted_quantity > 0 &&
                $batch_number === ""
            ) {
                throw new Exception(
                    "Batch number is required for accepted goods for item #" .
                    $item_id .
                    "."
                );
            }

            /*
            |--------------------------------------------------------------------------
            | EXPIRY DATE
            |--------------------------------------------------------------------------
            */

            if ($expiry_date !== "") {

                $expiry_object = DateTime::createFromFormat(
                    "Y-m-d",
                    $expiry_date
                );

                if (
                    !$expiry_object ||
                    $expiry_object->format("Y-m-d") !== $expiry_date
                ) {
                    throw new Exception(
                        "Invalid expiry date for item #" .
                        $item_id .
                        "."
                    );
                }

            } else {

                $expiry_date = null;
            }

            /*
            |--------------------------------------------------------------------------
            | UNIT COST
            |--------------------------------------------------------------------------
            |
            | Unit cost remains the cost of the PURCHASE UNIT.
            |
            | Example:
            |
            | 1 Crate = KES 1,850
            | 2 Crates = KES 3,700
            |
            */

            $unit_cost = (float)(
                $posted["unit_cost"] ??
                $db_item["unit_price"]
            );

            if ($unit_cost < 0) {
                throw new Exception(
                    "Unit cost cannot be negative for item #" .
                    $item_id .
                    "."
                );
            }

            /*
            |--------------------------------------------------------------------------
            | TAX
            |--------------------------------------------------------------------------
            */

            $tax_percent = (float)(
                $posted["tax_percent"] ??
                $db_item["tax_percent"]
            );

            if (
                $tax_percent < 0 ||
                $tax_percent > 100
            ) {
                throw new Exception(
                    "Tax percentage for item #" .
                    $item_id .
                    " must be between 0 and 100."
                );
            }

            /*
            |--------------------------------------------------------------------------
            | REJECTION REASON
            |--------------------------------------------------------------------------
            */

            $rejection_reason = trim(
                $posted["rejection_reason"] ?? ""
            );

            if (
                (
                    $rejected_quantity > 0 ||
                    $damaged_quantity > 0
                ) &&
                $rejection_reason === ""
            ) {
                throw new Exception(
                    "A rejection/damage reason is required for item #" .
                    $item_id .
                    "."
                );
            }

            if (
                $rejected_quantity > 0 ||
                $damaged_quantity > 0
            ) {
                $has_rejection_or_damage = true;
            }

            /*
            |--------------------------------------------------------------------------
            | NOTES
            |--------------------------------------------------------------------------
            */

            $item_notes = trim(
                $posted["notes"] ?? ""
            );

            /*
            |--------------------------------------------------------------------------
            | FINANCIAL CALCULATION
            |--------------------------------------------------------------------------
            */

            $line_subtotal =
                $received_quantity *
                $unit_cost;

            $tax_amount =
                $line_subtotal *
                ($tax_percent / 100);

            $line_total =
                $line_subtotal +
                $tax_amount;

            $total_subtotal += $line_subtotal;

            $total_tax += $tax_amount;

            $total_amount += $line_total;

            /*
            |--------------------------------------------------------------------------
            | STORE PREPARED ITEM
            |--------------------------------------------------------------------------
            */

            $grn_items[] = [

                "purchase_order_item_id" =>
                    $item_id,

                "product_id" =>
                    (int)$db_item["product_id"],

                "unit_id" =>
                    $unit_id,

                "unit_name" =>
                    $unit_name !== ""
                    ? $unit_name
                    : null,

                "conversion_factor" =>
                    $conversion_factor,

                "batch_number" =>
                    $batch_number !== ""
                    ? $batch_number
                    : "N/A",

                "expiry_date" =>
                    $expiry_date,

                "ordered_quantity" =>
                    (float)$db_item["ordered_quantity"],

                "received_quantity" =>
                    $received_quantity,

                "received_base_quantity" =>
                    $received_base_quantity,

                "accepted_quantity" =>
                    $accepted_quantity,

                "accepted_base_quantity" =>
                    $accepted_base_quantity,

                "rejected_quantity" =>
                    $rejected_quantity,

                "rejected_base_quantity" =>
                    $rejected_base_quantity,

                "damaged_quantity" =>
                    $damaged_quantity,

                "damaged_base_quantity" =>
                    $damaged_base_quantity,

                "unit_cost" =>
                    $unit_cost,

                "tax_percent" =>
                    $tax_percent,

                "tax_amount" =>
                    $tax_amount,

                "line_total" =>
                    $line_total,

                "rejection_reason" =>
                    $rejection_reason !== ""
                    ? $rejection_reason
                    : null,

                "notes" =>
                    $item_notes !== ""
                    ? $item_notes
                    : null
            ];
        }

        if (!$has_received_quantity) {
            throw new Exception(
                "Enter at least one received quantity."
            );
        }

        /*
        |--------------------------------------------------------------------------
        | DETERMINE GRN STATUS
        |--------------------------------------------------------------------------
        */

        $grn_status = $has_rejection_or_damage
            ? "PARTIALLY_ACCEPTED"
            : "RECEIVED";

        /*
        |--------------------------------------------------------------------------
        | GENERATE GRN NUMBER
        |--------------------------------------------------------------------------
        */

        $grn_number = "";

        for ($attempt = 1; $attempt <= 10; $attempt++) {

            $candidate =
                "GRN-" .
                date("Ymd") .
                "-" .
                str_pad(
                    (string)random_int(1, 999999),
                    6,
                    "0",
                    STR_PAD_LEFT
                );

            $check_grn = $pdo->prepare("
                SELECT id
                FROM goods_received
                WHERE grn_number = :grn_number
                LIMIT 1
            ");

            $check_grn->execute([
                ":grn_number" => $candidate
            ]);

            if (!$check_grn->fetch()) {

                $grn_number = $candidate;

                break;
            }
        }

        if ($grn_number === "") {
            throw new Exception(
                "Unable to generate a unique GRN number. Please try again."
            );
        }

        /*
        |--------------------------------------------------------------------------
        | INSERT GOODS RECEIVED HEADER
        |--------------------------------------------------------------------------
        */

        $insert_grn = $pdo->prepare("
            INSERT INTO goods_received (
                grn_number,
                purchase_order_id,
                supplier_id,
                received_date,
                supplier_delivery_note,
                supplier_invoice_number,
                delivery_method,
                received_by,
                status,
                subtotal,
                tax_amount,
                total_amount,
                notes
            )
            VALUES (
                :grn_number,
                :purchase_order_id,
                :supplier_id,
                :received_date,
                :supplier_delivery_note,
                :supplier_invoice_number,
                :delivery_method,
                :received_by,
                :status,
                :subtotal,
                :tax_amount,
                :total_amount,
                :notes
            )
        ");

        $insert_grn->execute([

            ":grn_number" =>
                $grn_number,

            ":purchase_order_id" =>
                $po_id,

            ":supplier_id" =>
                (int)$locked_po["supplier_id"],

            ":received_date" =>
                $received_date,

            ":supplier_delivery_note" =>
                $supplier_delivery_note !== ""
                ? $supplier_delivery_note
                : null,

            ":supplier_invoice_number" =>
                $supplier_invoice_number !== ""
                ? $supplier_invoice_number
                : null,

            ":delivery_method" =>
                $delivery_method !== ""
                ? $delivery_method
                : null,

            ":received_by" =>
                $user_id,

            ":status" =>
                $grn_status,

            ":subtotal" =>
                $total_subtotal,

            ":tax_amount" =>
                $total_tax,

            ":total_amount" =>
                $total_amount,

            ":notes" =>
                $notes !== ""
                ? $notes
                : null
        ]);

        $grn_id = (int)$pdo->lastInsertId();

        /*
        |--------------------------------------------------------------------------
        | INSERT GRN ITEMS
        |--------------------------------------------------------------------------
        */

        $insert_item = $pdo->prepare("
            INSERT INTO goods_received_items (

                goods_received_id,
                purchase_order_item_id,
                product_id,

                unit_id,
                unit_name,
                conversion_factor,

                batch_number,
                expiry_date,

                ordered_quantity,

                received_quantity,
                received_base_quantity,

                accepted_quantity,
                accepted_base_quantity,

                rejected_quantity,
                rejected_base_quantity,

                damaged_quantity,
                damaged_base_quantity,

                unit_cost,
                tax_percent,
                tax_amount,
                line_total,

                rejection_reason,
                notes
            )

            VALUES (

                :goods_received_id,
                :purchase_order_item_id,
                :product_id,

                :unit_id,
                :unit_name,
                :conversion_factor,

                :batch_number,
                :expiry_date,

                :ordered_quantity,

                :received_quantity,
                :received_base_quantity,

                :accepted_quantity,
                :accepted_base_quantity,

                :rejected_quantity,
                :rejected_base_quantity,

                :damaged_quantity,
                :damaged_base_quantity,

                :unit_cost,
                :tax_percent,
                :tax_amount,
                :line_total,

                :rejection_reason,
                :notes
            )
        ");

        foreach ($grn_items as $item) {

            $insert_item->execute([

                ":goods_received_id" =>
                    $grn_id,

                ":purchase_order_item_id" =>
                    $item["purchase_order_item_id"],

                ":product_id" =>
                    $item["product_id"],

                ":unit_id" =>
                    $item["unit_id"],

                ":unit_name" =>
                    $item["unit_name"],

                ":conversion_factor" =>
                    $item["conversion_factor"],

                ":batch_number" =>
                    $item["batch_number"],

                ":expiry_date" =>
                    $item["expiry_date"],

                ":ordered_quantity" =>
                    $item["ordered_quantity"],

                ":received_quantity" =>
                    $item["received_quantity"],

                ":received_base_quantity" =>
                    $item["received_base_quantity"],

                ":accepted_quantity" =>
                    $item["accepted_quantity"],

                ":accepted_base_quantity" =>
                    $item["accepted_base_quantity"],

                ":rejected_quantity" =>
                    $item["rejected_quantity"],

                ":rejected_base_quantity" =>
                    $item["rejected_base_quantity"],

                ":damaged_quantity" =>
                    $item["damaged_quantity"],

                ":damaged_base_quantity" =>
                    $item["damaged_base_quantity"],

                ":unit_cost" =>
                    $item["unit_cost"],

                ":tax_percent" =>
                    $item["tax_percent"],

                ":tax_amount" =>
                    $item["tax_amount"],

                ":line_total" =>
                    $item["line_total"],

                ":rejection_reason" =>
                    $item["rejection_reason"],

                ":notes" =>
                    $item["notes"]
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | AUDIT LOG
        |--------------------------------------------------------------------------
        */

        $audit_old = json_encode([
            "status" => null
        ], JSON_UNESCAPED_UNICODE);

        $audit_item_summary = [];

        foreach ($grn_items as $item) {

            $audit_item_summary[] = [

                "purchase_order_item_id" =>
                    $item["purchase_order_item_id"],

                "product_id" =>
                    $item["product_id"],

                "unit_id" =>
                    $item["unit_id"],

                "unit_name" =>
                    $item["unit_name"],

                "conversion_factor" =>
                    $item["conversion_factor"],

                "received_quantity" =>
                    $item["received_quantity"],

                "received_base_quantity" =>
                    $item["received_base_quantity"],

                "accepted_quantity" =>
                    $item["accepted_quantity"],

                "accepted_base_quantity" =>
                    $item["accepted_base_quantity"],

                "rejected_quantity" =>
                    $item["rejected_quantity"],

                "rejected_base_quantity" =>
                    $item["rejected_base_quantity"],

                "damaged_quantity" =>
                    $item["damaged_quantity"],

                "damaged_base_quantity" =>
                    $item["damaged_base_quantity"]
            ];
        }

        $audit_new = json_encode([

            "grn_number" =>
                $grn_number,

            "purchase_order_id" =>
                $po_id,

            "status" =>
                $grn_status,

            "subtotal" =>
                $total_subtotal,

            "tax_amount" =>
                $total_tax,

            "total_amount" =>
                $total_amount,

            "items_count" =>
                count($grn_items),

            "unit_conversion_items" =>
                $audit_item_summary

        ], JSON_UNESCAPED_UNICODE);

        $audit = $pdo->prepare("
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

        $audit->execute([

            ":entity_type" =>
                "GOODS_RECEIVED",

            ":entity_id" =>
                $grn_id,

            ":action" =>
                "CREATED",

            ":description" =>
                "Goods Received Note " .
                $grn_number .
                " created against Purchase Order " .
                $locked_po["po_number"] .
                ". Unit conversion quantities were recorded. Stock was not updated.",

            ":old_values" =>
                $audit_old,

            ":new_values" =>
                $audit_new,

            ":performed_by" =>
                $user_id
        ]);

        /*
        |--------------------------------------------------------------------------
        | COMMIT
        |--------------------------------------------------------------------------
        */

        $pdo->commit();

        /*
        |--------------------------------------------------------------------------
        | REDIRECT
        |--------------------------------------------------------------------------
        */

        header(
            "Location: goods_received_view.php?id=" .
            $grn_id .
            "&created=1"
        );

        exit;

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $error = $e->getMessage();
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

    <title>Create Goods Received Note</title>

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
            margin: 30px auto;
        }

        .header,
        .card {
            background: #fff;
            border-radius: 8px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.06);
        }

        .header {
            padding: 25px;
            margin-bottom: 20px;
        }

        .header h1 {
            margin: 0 0 8px;
            font-size: 28px;
        }

        .header p {
            margin: 0;
            color: #666;
        }

        .info-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 15px;
            margin-top: 20px;
        }

        .info-box {
            background: #f8fafc;
            padding: 15px;
            border-radius: 6px;
        }

        .info-label {
            font-size: 12px;
            color: #666;
            margin-bottom: 6px;
        }

        .info-value {
            font-weight: bold;
        }

        .card {
            padding: 20px;
            margin-bottom: 20px;
        }

        .card h2 {
            margin: 0 0 18px;
            font-size: 20px;
        }

        .notice {
            background: #eff6ff;
            border: 1px solid #bfdbfe;
            color: #1e40af;
            padding: 15px;
            border-radius: 6px;
            margin-bottom: 20px;
        }

        .error {
            background: #fee2e2;
            border: 1px solid #fecaca;
            color: #991b1b;
            padding: 15px;
            border-radius: 6px;
            margin-bottom: 20px;
        }

        .table-wrapper {
            overflow-x: auto;
        }

        table {
            width: 100%;
            min-width: 1750px;
            border-collapse: collapse;
        }

        th,
        td {
            padding: 10px;
            border-bottom: 1px solid #e5e7eb;
            text-align: left;
            vertical-align: top;
            font-size: 13px;
        }

        th {
            background: #f8fafc;
            font-size: 12px;
            white-space: nowrap;
        }

        .number {
            text-align: right;
        }

        .product-name {
            font-weight: bold;
        }

        .outstanding {
            color: #2563eb;
            font-weight: bold;
        }

        .conversion {
            color: #7c3aed;
            font-weight: bold;
        }

        .base-preview {
            margin-top: 4px;
            color: #059669;
            font-size: 11px;
            font-weight: bold;
        }

        input,
        textarea {
            width: 100%;
            padding: 8px 9px;
            border: 1px solid #d1d5db;
            border-radius: 5px;
            font-size: 13px;
        }

        input:focus,
        textarea:focus {
            outline: none;
            border-color: #2563eb;
        }

        input[type="number"] {
            text-align: right;
        }

        textarea {
            min-height: 55px;
            resize: vertical;
        }

        .required {
            color: #dc2626;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 18px;
        }

        .form-group label {
            display: block;
            margin-bottom: 6px;
            font-size: 13px;
            font-weight: bold;
        }

        .actions {
            display: flex;
            justify-content: space-between;
            gap: 12px;
            margin-top: 20px;
        }

        .btn {
            display: inline-block;
            padding: 11px 18px;
            border-radius: 6px;
            border: none;
            cursor: pointer;
            text-decoration: none;
            font-size: 14px;
        }

        .btn-primary {
            background: #2563eb;
            color: #fff;
        }

        .btn-secondary {
            background: #6b7280;
            color: #fff;
        }

        .btn-primary:hover {
            background: #1d4ed8;
        }

        .btn-secondary:hover {
            background: #4b5563;
        }

        .small {
            color: #6b7280;
            font-size: 11px;
        }

        @media (max-width: 900px) {

            .info-grid,
            .form-grid {
                grid-template-columns: repeat(2, 1fr);
            }

        }

        @media (max-width: 600px) {

            .info-grid,
            .form-grid {
                grid-template-columns: 1fr;
            }

            .actions {
                flex-direction: column;
            }

        }

    </style>

</head>

<body>

<div class="container">

    <div class="header">

        <h1>
            Create Goods Received Note
        </h1>

        <p>
            Record goods physically received against this purchase order.
        </p>

        <div class="info-grid">

            <div class="info-box">

                <div class="info-label">
                    Purchase Order
                </div>

                <div class="info-value">
                    <?= htmlspecialchars($po["po_number"]) ?>
                </div>

            </div>

            <div class="info-box">

                <div class="info-label">
                    Supplier
                </div>

                <div class="info-value">
                    <?= htmlspecialchars($po["supplier_name"]) ?>
                </div>

            </div>

            <div class="info-box">

                <div class="info-label">
                    Order Date
                </div>

                <div class="info-value">
                    <?= htmlspecialchars($po["order_date"]) ?>
                </div>

            </div>

            <div class="info-box">

                <div class="info-label">
                    Purchase Order Status
                </div>

                <div class="info-value">
                    <?= htmlspecialchars($po["status"]) ?>
                </div>

            </div>

        </div>

    </div>


    <?php if ($error !== ""): ?>

        <div class="error">

            <strong>Unable to save GRN:</strong>

            <?= htmlspecialchars($error) ?>

        </div>

    <?php endif; ?>


    <div class="notice">

        <strong>Unit conversion is preserved from the Purchase Order.</strong>

        <br>

        Received quantities are entered in the purchase unit.
        The system automatically calculates the equivalent base-stock quantity.

        <br><br>

        <strong>Important:</strong>
        Creating the GRN does not update inventory yet.
        Stock will be updated when the GRN is completed.

    </div>


    <form method="POST">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= htmlspecialchars($csrf_token) ?>"
        >

        <input
            type="hidden"
            name="po_id"
            value="<?= (int)$po_id ?>"
        >


        <!-- GRN DETAILS -->

        <div class="card">

            <h2>GRN Details</h2>

            <div class="form-grid">

                <div class="form-group">

                    <label>
                        GRN Number
                    </label>

                    <input
                        type="text"
                        value="Generated automatically when saved"
                        readonly
                    >

                </div>


                <div class="form-group">

                    <label>
                        Received Date
                        <span class="required">*</span>
                    </label>

                    <input
                        type="date"
                        name="received_date"
                        value="<?= htmlspecialchars(
                            $_POST["received_date"] ??
                            date("Y-m-d")
                        ) ?>"
                        required
                    >

                </div>


                <div class="form-group">

                    <label>
                        Supplier Delivery Note
                    </label>

                    <input
                        type="text"
                        name="supplier_delivery_note"
                        maxlength="100"
                        value="<?= htmlspecialchars(
                            $_POST["supplier_delivery_note"] ?? ""
                        ) ?>"
                        placeholder="e.g. DN-00125"
                    >

                </div>


                <div class="form-group">

                    <label>
                        Supplier Invoice Number
                    </label>

                    <input
                        type="text"
                        name="supplier_invoice_number"
                        maxlength="100"
                        value="<?= htmlspecialchars(
                            $_POST["supplier_invoice_number"] ?? ""
                        ) ?>"
                        placeholder="e.g. INV-00451"
                    >

                </div>


                <div class="form-group">

                    <label>
                        Delivery Method
                    </label>

                    <input
                        type="text"
                        name="delivery_method"
                        maxlength="100"
                        value="<?= htmlspecialchars(
                            $_POST["delivery_method"] ?? ""
                        ) ?>"
                        placeholder="e.g. Supplier delivery"
                    >

                </div>

            </div>

        </div>


        <!-- ITEMS -->

        <div class="card">

            <h2>Goods Received Items</h2>

            <div class="table-wrapper">

                <table>

                    <thead>

                    <tr>

                        <th>#</th>

                        <th>Product</th>

                        <th>SKU</th>

                        <th>Purchase Unit</th>

                        <th>Conversion</th>

                        <th>Ordered</th>

                        <th>Already Received</th>

                        <th>Outstanding</th>

                        <th>Received Qty</th>

                        <th>Base Qty</th>

                        <th>Accepted Qty</th>

                        <th>Accepted Base</th>

                        <th>Rejected Qty</th>

                        <th>Damaged Qty</th>

                        <th>Batch Number</th>

                        <th>Expiry Date</th>

                        <th>Unit Cost</th>

                        <th>Tax %</th>

                        <th>Rejection Reason</th>

                        <th>Notes</th>

                    </tr>

                    </thead>

                    <tbody>

                    <?php foreach ($items as $index => $item): ?>

                        <?php

                        $item_id = (int)$item["id"];

                        $posted_item =
                            $_POST["items"][$item_id] ??
                            [];

                        $conversion_factor =
                            (float)($item["conversion_factor"] ?? 1);

                        if ($conversion_factor <= 0) {
                            $conversion_factor = 1;
                        }

                        $unit_name =
                            trim((string)($item["unit_name"] ?? ""));

                        if ($unit_name === "") {
                            $unit_name = $item["base_unit"];
                        }

                        $posted_received =
                            (float)(
                                $posted_item["received_quantity"] ?? 0
                            );

                        $posted_accepted =
                            (float)(
                                $posted_item["accepted_quantity"] ?? 0
                            );

                        $received_base_preview =
                            $posted_received *
                            $conversion_factor;

                        $accepted_base_preview =
                            $posted_accepted *
                            $conversion_factor;

                        ?>

                        <tr>

                            <td>

                                <?= $index + 1 ?>

                                <input
                                    type="hidden"
                                    name="items[<?= $item_id ?>][purchase_order_item_id]"
                                    value="<?= $item_id ?>"
                                >

                                <input
                                    type="hidden"
                                    name="items[<?= $item_id ?>][product_id]"
                                    value="<?= (int)$item["product_id"] ?>"
                                >

                            </td>


                            <td>

                                <div class="product-name">

                                    <?= htmlspecialchars(
                                        $item["product_name"]
                                    ) ?>

                                </div>

                                <?php if (!empty($item["description"])): ?>

                                    <div class="small">

                                        <?= htmlspecialchars(
                                            $item["description"]
                                        ) ?>

                                    </div>

                                <?php endif; ?>

                            </td>


                            <td>
                                <?= htmlspecialchars($item["sku"]) ?>
                            </td>


                            <td>

                                <strong>
                                    <?= htmlspecialchars($unit_name) ?>
                                </strong>

                                <div class="small">

                                    Base:
                                    <?= htmlspecialchars(
                                        $item["base_unit"]
                                    ) ?>

                                </div>

                            </td>


                            <td>

                                <span class="conversion">

                                    1
                                    <?= htmlspecialchars($unit_name) ?>

                                    =

                                    <?= number_format(
                                        $conversion_factor,
                                        4
                                    ) ?>

                                    <?= htmlspecialchars(
                                        $item["base_unit"]
                                    ) ?>

                                </span>

                            </td>


                            <td class="number">

                                <?= number_format(
                                    (float)$item["ordered_quantity"],
                                    2
                                ) ?>

                                <div class="small">
                                    <?= htmlspecialchars($unit_name) ?>
                                </div>

                            </td>


                            <td class="number">

                                <?= number_format(
                                    (float)$item["received_quantity"],
                                    2
                                ) ?>

                                <div class="small">
                                    <?= htmlspecialchars($unit_name) ?>
                                </div>

                            </td>


                            <td class="number outstanding">

                                <?= number_format(
                                    (float)$item["outstanding_quantity"],
                                    2
                                ) ?>

                                <div class="small">
                                    <?= htmlspecialchars($unit_name) ?>
                                </div>

                            </td>


                            <td>

                                <input
                                    type="number"
                                    name="items[<?= $item_id ?>][received_quantity]"
                                    min="0"
                                    max="<?= htmlspecialchars(
                                        $item["outstanding_quantity"]
                                    ) ?>"
                                    step="0.01"
                                    value="<?= htmlspecialchars(
                                        $posted_item["received_quantity"] ?? "0"
                                    ) ?>"
                                    class="received-input"
                                    data-item-id="<?= $item_id ?>"
                                    data-factor="<?= htmlspecialchars(
                                        $conversion_factor
                                    ) ?>"
                                >

                            </td>


                            <td>

                                <div
                                    class="base-preview"
                                    id="received-base-<?= $item_id ?>"
                                >
                                    <?= number_format(
                                        $received_base_preview,
                                        4
                                    ) ?>
                                    <?= htmlspecialchars(
                                        $item["base_unit"]
                                    ) ?>
                                </div>

                            </td>


                            <td>

                                <input
                                    type="number"
                                    name="items[<?= $item_id ?>][accepted_quantity]"
                                    min="0"
                                    step="0.01"
                                    value="<?= htmlspecialchars(
                                        $posted_item["accepted_quantity"] ?? "0"
                                    ) ?>"
                                    class="accepted-input"
                                    data-item-id="<?= $item_id ?>"
                                    data-factor="<?= htmlspecialchars(
                                        $conversion_factor
                                    ) ?>"
                                >

                            </td>


                            <td>

                                <div
                                    class="base-preview"
                                    id="accepted-base-<?= $item_id ?>"
                                >
                                    <?= number_format(
                                        $accepted_base_preview,
                                        4
                                    ) ?>
                                    <?= htmlspecialchars(
                                        $item["base_unit"]
                                    ) ?>
                                </div>

                            </td>


                            <td>

                                <input
                                    type="number"
                                    name="items[<?= $item_id ?>][rejected_quantity]"
                                    min="0"
                                    step="0.01"
                                    value="<?= htmlspecialchars(
                                        $posted_item["rejected_quantity"] ?? "0"
                                    ) ?>"
                                >

                            </td>


                            <td>

                                <input
                                    type="number"
                                    name="items[<?= $item_id ?>][damaged_quantity]"
                                    min="0"
                                    step="0.01"
                                    value="<?= htmlspecialchars(
                                        $posted_item["damaged_quantity"] ?? "0"
                                    ) ?>"
                                >

                            </td>


                            <td>

                                <input
                                    type="text"
                                    name="items[<?= $item_id ?>][batch_number]"
                                    maxlength="100"
                                    value="<?= htmlspecialchars(
                                        $posted_item["batch_number"] ?? ""
                                    ) ?>"
                                    placeholder="Batch"
                                >

                            </td>


                            <td>

                                <input
                                    type="date"
                                    name="items[<?= $item_id ?>][expiry_date]"
                                    value="<?= htmlspecialchars(
                                        $posted_item["expiry_date"] ?? ""
                                    ) ?>"
                                >

                            </td>


                            <td>

                                <input
                                    type="number"
                                    name="items[<?= $item_id ?>][unit_cost]"
                                    min="0"
                                    step="0.01"
                                    value="<?= htmlspecialchars(
                                        $posted_item["unit_cost"] ??
                                        $item["unit_price"]
                                    ) ?>"
                                >

                                <div class="small">
                                    Per <?= htmlspecialchars($unit_name) ?>
                                </div>

                            </td>


                            <td>

                                <input
                                    type="number"
                                    name="items[<?= $item_id ?>][tax_percent]"
                                    min="0"
                                    max="100"
                                    step="0.01"
                                    value="<?= htmlspecialchars(
                                        $posted_item["tax_percent"] ??
                                        $item["tax_percent"]
                                    ) ?>"
                                >

                            </td>


                            <td>

                                <input
                                    type="text"
                                    name="items[<?= $item_id ?>][rejection_reason]"
                                    maxlength="255"
                                    value="<?= htmlspecialchars(
                                        $posted_item["rejection_reason"] ?? ""
                                    ) ?>"
                                    placeholder="If rejected/damaged"
                                >

                            </td>


                            <td>

                                <textarea
                                    name="items[<?= $item_id ?>][notes]"
                                    placeholder="Notes"
                                ><?= htmlspecialchars(
                                    $posted_item["notes"] ?? ""
                                ) ?></textarea>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                    </tbody>

                </table>

            </div>

        </div>


        <!-- NOTES -->

        <div class="card">

            <h2>GRN Notes</h2>

            <textarea
                name="notes"
                style="width:100%; min-height:100px;"
                placeholder="General notes about this delivery..."
            ><?= htmlspecialchars(
                $_POST["notes"] ?? ""
            ) ?></textarea>

        </div>


        <!-- ACTIONS -->

        <div class="actions">

            <a
                href="goods_received.php"
                class="btn btn-secondary"
            >
                ← Cancel
            </a>

            <button
                type="submit"
                class="btn btn-primary"
            >
                Save GRN
            </button>

        </div>

    </form>

</div>


<script>

/*
|--------------------------------------------------------------------------
| LIVE BASE QUANTITY PREVIEW
|--------------------------------------------------------------------------
|
| This is only a visual preview.
| The server independently recalculates the quantities.
|
*/

function updateBasePreview(input, targetId) {

    const quantity =
        parseFloat(input.value) || 0;

    const factor =
        parseFloat(input.dataset.factor) || 1;

    const baseQuantity =
        quantity * factor;

    const target =
        document.getElementById(targetId);

    if (!target) {
        return;
    }

    target.textContent =
        baseQuantity.toFixed(4);
}


document.querySelectorAll(".received-input").forEach(function(input) {

    input.addEventListener("input", function() {

        const itemId =
            this.dataset.itemId;

        updateBasePreview(
            this,
            "received-base-" + itemId
        );

    });

});


document.querySelectorAll(".accepted-input").forEach(function(input) {

    input.addEventListener("input", function() {

        const itemId =
            this.dataset.itemId;

        updateBasePreview(
            this,
            "accepted-base-" + itemId
        );

    });

});

</script>

</body>

</html>