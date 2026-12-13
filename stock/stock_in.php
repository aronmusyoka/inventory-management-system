<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";

$isAdmin = ($_SESSION["role"] ?? "") === "admin";

if (!$isAdmin) {
    die("Access denied. Only administrators can perform Stock In.");
}

$message = "";
$error = "";

/*
|--------------------------------------------------------------------------
| Process Stock In
|--------------------------------------------------------------------------
*/
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $product_id  = (int)($_POST["product_id"] ?? 0);
    $unit_id      = (int)($_POST["unit_id"] ?? 0);
    $batch_number = trim($_POST["batch_number"] ?? "");
    $expiry_date = trim($_POST["expiry_date"] ?? "");
    $quantity    = (float)($_POST["quantity"] ?? 0);
    $reason      = trim($_POST["reason"] ?? "");
    $notes       = trim($_POST["notes"] ?? "");

    /*
    |--------------------------------------------------------------------------
    | Basic Validation
    |--------------------------------------------------------------------------
    */

    if ($product_id <= 0) {

        $error = "Please select a product.";

    } elseif ($unit_id <= 0) {

        $error = "Please select a purchase unit.";

    } elseif ($batch_number === "") {

        $error = "Please enter a batch number.";

    } elseif ($quantity <= 0) {

        $error = "Quantity must be greater than zero.";

    } else {

        try {

            /*
            |--------------------------------------------------------------------------
            | Validate Expiry Date
            |--------------------------------------------------------------------------
            */

            if ($expiry_date !== "") {

                $date_object = DateTime::createFromFormat(
                    "Y-m-d",
                    $expiry_date
                );

                if (
                    !$date_object ||
                    $date_object->format("Y-m-d") !== $expiry_date
                ) {
                    throw new Exception("Invalid expiry date.");
                }

                /*
                |--------------------------------------------------------------------------
                | Stock cannot be received into a batch that has already expired.
                |--------------------------------------------------------------------------
                */

                if ($expiry_date < date("Y-m-d")) {
                    throw new Exception(
                        "Cannot receive stock into an expired batch. " .
                        "Please use a new batch number."
                    );
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Begin Database Transaction
            |--------------------------------------------------------------------------
            */

            $pdo->beginTransaction();

            /*
            |--------------------------------------------------------------------------
            | Lock Product
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare(
                "SELECT
                    id,
                    product_name,
                    sku,
                    current_stock,
                    unit
                 FROM products
                 WHERE id = :id
                 AND status = 'active'
                 FOR UPDATE"
            );

            $stmt->execute([
                ":id" => $product_id
            ]);

            $product = $stmt->fetch();

            if (!$product) {
                throw new Exception(
                    "Selected product was not found or is inactive."
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Validate Purchase Unit
            |--------------------------------------------------------------------------
            | The selected unit must belong to this product and be an active
            | purchase unit. Stock is always stored in the product's base unit.
            |--------------------------------------------------------------------------
            */
            $unit_stmt = $pdo->prepare(
                "SELECT
                    id,
                    unit_name,
                    unit_label,
                    conversion_factor,
                    is_base_unit
                 FROM product_units
                 WHERE id = :unit_id
                   AND product_id = :product_id
                   AND is_purchase_unit = 1
                   AND status = 'active'
                 LIMIT 1
                 FOR UPDATE"
            );

            $unit_stmt->execute([
                ":unit_id"    => $unit_id,
                ":product_id" => $product_id
            ]);

            $selected_unit = $unit_stmt->fetch();

            if (!$selected_unit) {
                throw new Exception(
                    "The selected purchase unit is not valid for this product."
                );
            }

            $conversion_factor = (float)$selected_unit["conversion_factor"];

            if ($conversion_factor <= 0) {
                throw new Exception(
                    "The selected unit has an invalid conversion factor."
                );
            }

            $unit_name = $selected_unit["unit_name"];
            $unit_label = $selected_unit["unit_label"] ?: $unit_name;

            /*
            |--------------------------------------------------------------------------
            | Convert Received Quantity To Base Unit
            |--------------------------------------------------------------------------
            */
            $base_quantity = $quantity * $conversion_factor;

            $stock_before = (float)$product["current_stock"];
            $stock_after  = $stock_before + $base_quantity;

            /*
            |--------------------------------------------------------------------------
            | Find Existing Batch
            |--------------------------------------------------------------------------
            |
            | We reuse an existing batch with the same product and batch number.
            | DEPLETED batches can also be reused if their expiry date is valid.
            |
            */

            $batch_stmt = $pdo->prepare(
                "SELECT
                    id,
                    product_id,
                    batch_number,
                    expiry_date,
                    quantity,
                    notes,
                    status
                 FROM product_expiry
                 WHERE product_id = :product_id
                 AND batch_number = :batch_number
                 ORDER BY id DESC
                 LIMIT 1
                 FOR UPDATE"
            );

            $batch_stmt->execute([
                ":product_id"   => $product_id,
                ":batch_number" => $batch_number
            ]);

            $batch = $batch_stmt->fetch();

            $batch_id = null;

            if ($batch) {

                /*
                |--------------------------------------------------------------------------
                | Existing Batch
                |--------------------------------------------------------------------------
                */

                $batch_id = (int)$batch["id"];

                $existing_expiry =
                    $batch["expiry_date"];

                /*
                |--------------------------------------------------------------------------
                | Prevent receiving into an expired batch.
                |--------------------------------------------------------------------------
                */

                if (
                    $existing_expiry !== null &&
                    $existing_expiry !== "" &&
                    $existing_expiry < date("Y-m-d") &&
                    (float)$batch["quantity"] > 0
                ) {
                    throw new Exception(
                        "Batch " .
                        htmlspecialchars($batch_number) .
                        " has already expired. " .
                        "Please use a new batch number."
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Determine the expiry date to keep.
                |--------------------------------------------------------------------------
                |
                | If the existing batch already has an expiry date, preserve it.
                | If it does not, use the newly entered expiry date.
                |
                */

                $final_expiry_date = $existing_expiry;

                if (
                    ($final_expiry_date === null ||
                     $final_expiry_date === "") &&
                    $expiry_date !== ""
                ) {
                    $final_expiry_date = $expiry_date;
                }

                /*
                |--------------------------------------------------------------------------
                | Increase Batch Quantity
                |--------------------------------------------------------------------------
                */

                $batch_before = (float)$batch["quantity"];

                $batch_after =
                    $batch_before + $base_quantity;

                /*
                |--------------------------------------------------------------------------
                | Determine Batch Status
                |--------------------------------------------------------------------------
                */

                if ($batch_after <= 0) {

                    $batch_status = "DEPLETED";

                } elseif (
                    $final_expiry_date !== null &&
                    $final_expiry_date !== "" &&
                    $final_expiry_date < date("Y-m-d")
                ) {

                    $batch_status = "EXPIRED";

                } else {

                    $batch_status = "ACTIVE";
                }

                /*
                |--------------------------------------------------------------------------
                | Update Existing Batch
                |--------------------------------------------------------------------------
                */

                $update_batch = $pdo->prepare(
                    "UPDATE product_expiry
                     SET
                        quantity = :quantity,
                        expiry_date = :expiry_date,
                        status = :status
                     WHERE id = :id"
                );

                $update_batch->execute([
                    ":quantity"   => $batch_after,
                    ":expiry_date" =>
                        $final_expiry_date !== ""
                            ? $final_expiry_date
                            : null,
                    ":status"     => $batch_status,
                    ":id"         => $batch_id
                ]);

            } else {

                /*
                |--------------------------------------------------------------------------
                | Create New Batch
                |--------------------------------------------------------------------------
                */

                $batch_status = "ACTIVE";

                $insert_batch = $pdo->prepare(
                    "INSERT INTO product_expiry (
                        product_id,
                        batch_number,
                        expiry_date,
                        quantity,
                        notes,
                        status,
                        created_by
                    )
                    VALUES (
                        :product_id,
                        :batch_number,
                        :expiry_date,
                        :quantity,
                        :notes,
                        :status,
                        :created_by
                    )"
                );

                $insert_batch->execute([
                    ":product_id"   => $product_id,
                    ":batch_number" => $batch_number,
                    ":expiry_date"  =>
                        $expiry_date !== ""
                            ? $expiry_date
                            : null,
                    ":quantity"     => $base_quantity,
                    ":notes"        =>
                        $notes !== ""
                            ? $notes
                            : null,
                    ":status"       => $batch_status,
                    ":created_by"   => $_SESSION["user_id"]
                ]);

                $batch_id =
                    (int)$pdo->lastInsertId();
            }

            /*
            |--------------------------------------------------------------------------
            | Update Product Stock
            |--------------------------------------------------------------------------
            */

            $update_product = $pdo->prepare(
                "UPDATE products
                 SET current_stock = :stock_after
                 WHERE id = :id"
            );

            $update_product->execute([
                ":stock_after" => $stock_after,
                ":id"          => $product_id
            ]);

            /*
            |--------------------------------------------------------------------------
            | Record Stock Movement
            |--------------------------------------------------------------------------
            */

            $insert_movement = $pdo->prepare(
                "INSERT INTO stock_movements (
                    product_id,
                    batch_id,
                    movement_type,
                    quantity,
                    stock_before,
                    stock_after,
                    reason,
                    notes,
                    created_by
                )
                VALUES (
                    :product_id,
                    :batch_id,
                    'IN',
                    :quantity,
                    :stock_before,
                    :stock_after,
                    :reason,
                    :notes,
                    :created_by
                )"
            );

            $insert_movement->execute([
                ":product_id"   => $product_id,
                ":batch_id"     => $batch_id,
                ":quantity"     => $base_quantity,
                ":stock_before" => $stock_before,
                ":stock_after"  => $stock_after,
                ":reason"       =>
                    $reason !== ""
                        ? $reason
                        : null,
                ":notes"        =>
                    "Received " . rtrim(rtrim(number_format($quantity, 4, ".", ""), "0"), ".") .
                    " " . $unit_label .
                    " (base quantity: " .
                    rtrim(rtrim(number_format($base_quantity, 4, ".", ""), "0"), ".") .
                    " " . $product["unit"] . ")" .
                    ($notes !== "" ? " — " . $notes : ""),
                ":created_by"   => $_SESSION["user_id"]
            ]);

            /*
            |--------------------------------------------------------------------------
            | Generate Reference Number
            |--------------------------------------------------------------------------
            */

            $movement_id =
                $pdo->lastInsertId();

            $reference_number =
                "SIN-" .
                date("Ymd") .
                "-" .
                str_pad(
                    $movement_id,
                    6,
                    "0",
                    STR_PAD_LEFT
                );

            $reference_update = $pdo->prepare(
                "UPDATE stock_movements
                 SET reference_number = :reference_number
                 WHERE id = :id"
            );

            $reference_update->execute([
                ":reference_number" =>
                    $reference_number,
                ":id" =>
                    $movement_id
            ]);

            /*
            |--------------------------------------------------------------------------
            | Commit Transaction
            |--------------------------------------------------------------------------
            */

            $pdo->commit();

            $message =
                "Stock In completed successfully. " .
                htmlspecialchars(
                    $product["product_name"]
                ) .
                " — Received: " .
                number_format($quantity, 2) . " " .
                htmlspecialchars($unit_label) .
                " = " .
                number_format($base_quantity, 2) . " " .
                htmlspecialchars($product["unit"]) .
                " — Batch: " .
                htmlspecialchars(
                    $batch_number
                ) .
                " — Stock increased from " .
                number_format(
                    $stock_before,
                    2
                ) .
                " to " .
                number_format(
                    $stock_after,
                    2
                ) .
                ". Reference: " .
                htmlspecialchars(
                    $reference_number
                );

        } catch (Exception $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $error = $e->getMessage();
        }
    }
}

/*
|--------------------------------------------------------------------------
| Get Active Products
|--------------------------------------------------------------------------
*/

$stmt = $pdo->query(
    "SELECT
        id,
        sku,
        product_name,
        current_stock,
        unit
     FROM products
     WHERE status = 'active'
     ORDER BY product_name ASC"
);

$products = $stmt->fetchAll();

/*
|--------------------------------------------------------------------------
| Get Active Purchase Units
|--------------------------------------------------------------------------
*/
$unit_stmt = $pdo->query(
    "SELECT
        id,
        product_id,
        unit_name,
        unit_label,
        conversion_factor
     FROM product_units
     WHERE status = 'active'
       AND is_purchase_unit = 1
     ORDER BY product_id ASC, is_base_unit DESC, unit_name ASC"
);

$purchase_units = $unit_stmt->fetchAll();

$units_by_product = [];

foreach ($purchase_units as $u) {
    $pid = (int)$u["product_id"];

    if (!isset($units_by_product[$pid])) {
        $units_by_product[$pid] = [];
    }

    $units_by_product[$pid][] = [
        "id" => (int)$u["id"],
        "unit_name" => $u["unit_name"],
        "unit_label" => $u["unit_label"] ?: $u["unit_name"],
        "conversion_factor" => (float)$u["conversion_factor"]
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
        Stock In - Inventory Management System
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
            max-width: 900px;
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
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.08);
        }

        .card h2 {
            margin-top: 0;
            margin-bottom: 20px;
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

        .form-group {
            margin-bottom: 20px;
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
            font-size: 15px;
        }

        textarea {
            min-height: 100px;
            resize: vertical;
        }

        input:focus,
        select:focus,
        textarea:focus {
            outline: none;
            border-color: #2563eb;
        }

        .help-text {
            display: block;
            margin-top: 6px;
            color: #6b7280;
            font-size: 13px;
        }

        .stock-info {
            display: none;
            background: #eff6ff;
            border: 1px solid #bfdbfe;
            border-radius: 8px;
            padding: 15px;
            margin-bottom: 20px;
        }

        .stock-info strong {
            color: #1d4ed8;
        }

        .preview {
            display: none;
            background: #f9fafb;
            border: 1px solid #e5e7eb;
            border-radius: 8px;
            padding: 15px;
            margin-bottom: 20px;
        }

        .preview-row {
            display: flex;
            justify-content: space-between;
            padding: 6px 0;
        }

        .button-row {
            display: flex;
            gap: 10px;
            margin-top: 25px;
        }

        .btn {
            border: none;
            border-radius: 6px;
            padding: 12px 20px;
            font-size: 15px;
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

        @media (max-width: 600px) {

            .container {
                padding: 0 12px;
            }

            .card {
                padding: 18px;
            }

            .button-row {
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

<div class="header">

    <h1>Stock In</h1>

    <p>
        Record goods received into inventory
    </p>

</div>

<div class="container">

    <a href="index.php" class="back-link">
        ← Back to Stock Management
    </a>

    <div class="card">

        <h2>Record Stock In</h2>

        <?php if ($message !== ""): ?>

            <div class="message">
                <?= $message ?>
            </div>

        <?php endif; ?>

        <?php if ($error !== ""): ?>

            <div class="error">
                <?= htmlspecialchars($error) ?>
            </div>

        <?php endif; ?>

        <form method="POST">

            <!-- Product -->

            <div class="form-group">

                <label for="product_id">
                    Product
                </label>

                <select
                    name="product_id"
                    id="product_id"
                    required
                    onchange="updateStockInfo()"
                >

                    <option value="">
                        -- Select Product --
                    </option>

                    <?php foreach ($products as $product): ?>

                        <option
                            value="<?= (int)$product["id"] ?>"
                            data-stock="<?= htmlspecialchars($product["current_stock"]) ?>"
                            data-unit="<?= htmlspecialchars($product["unit"]) ?>"
                        >

                            <?= htmlspecialchars($product["product_name"]) ?>
                            —
                            SKU:
                            <?= htmlspecialchars($product["sku"]) ?>

                        </option>

                    <?php endforeach; ?>

                </select>

            </div>

            <!-- Purchase Unit -->

            <div class="form-group">

                <label for="unit_id">
                    Purchase Unit
                </label>

                <select
                    name="unit_id"
                    id="unit_id"
                    required
                    onchange="updateUnitInfo()"
                    disabled
                >
                    <option value="">
                        -- Select Product First --
                    </option>
                </select>

                <small class="help-text">
                    Select the unit in which the goods were received. The system will convert it to the product's base unit automatically.
                </small>

            </div>

            <div
                id="unitInfo"
                class="stock-info"
                style="display:none;"
            >
                1 selected unit =
                <strong id="conversionFactor">1.0000</strong>
                <span id="conversionBaseUnit"></span>
            </div>

            <!-- Batch Number -->

            <div class="form-group">

                <label for="batch_number">
                    Batch Number
                </label>

                <input
                    type="text"
                    name="batch_number"
                    id="batch_number"
                    maxlength="100"
                    placeholder="Enter batch number"
                    required
                >

                <small class="help-text">
                    Use the same batch number when adding more stock to an existing batch.
                </small>

            </div>

            <!-- Expiry Date -->

            <div class="form-group">

                <label for="expiry_date">
                    Expiry Date
                </label>

                <input
                    type="date"
                    name="expiry_date"
                    id="expiry_date"
                >

                <small class="help-text">
                    Leave blank if the product does not expire.
                </small>

            </div>

            <!-- Current Stock -->

            <div
                id="stockInfo"
                class="stock-info"
            >

                Current Stock:
                <strong id="currentStock">0</strong>

                <span id="currentUnit">
                    Piece
                </span>

            </div>

            <!-- Quantity -->

            <div class="form-group">

                <label for="quantity">
                    Quantity Received
                </label>

                <input
                    type="number"
                    name="quantity"
                    id="quantity"
                    min="0.01"
                    step="0.01"
                    placeholder="Enter quantity received"
                    required
                    oninput="updatePreview()"
                >

            </div>

            <!-- Preview -->

            <div
                id="preview"
                class="preview"
            >

                <div class="preview-row">

                    <span>
                        Stock Before:
                    </span>

                    <strong id="previewBefore">
                        0
                    </strong>

                </div>

                <div class="preview-row">

                    <span>
                        Quantity Received:
                    </span>

                    <strong id="previewQuantity">
                        0
                    </strong>

                </div>

                <div class="preview-row">

                    <span>
                        Stock After:
                    </span>

                    <strong id="previewAfter">
                        0
                    </strong>

                </div>

            </div>

            <!-- Reason -->

            <div class="form-group">

                <label for="reason">
                    Reason
                </label>

                <select
                    name="reason"
                    id="reason"
                >

                    <option value="">
                        -- Select Reason --
                    </option>

                    <option value="Purchase">
                        Purchase
                    </option>

                    <option value="Supplier Delivery">
                        Supplier Delivery
                    </option>

                    <option value="Customer Return">
                        Customer Return
                    </option>

                    <option value="Other">
                        Other
                    </option>

                </select>

            </div>

            <!-- Notes -->

            <div class="form-group">

                <label for="notes">
                    Notes
                </label>

                <textarea
                    name="notes"
                    id="notes"
                    placeholder="Enter any additional information..."
                ></textarea>

            </div>

            <!-- Buttons -->

            <div class="button-row">

                <button
                    type="submit"
                    class="btn btn-primary"
                >
                    Save Stock In
                </button>

                <a
                    href="index.php"
                    class="btn btn-secondary"
                >
                    Cancel
                </a>

            </div>

        </form>

    </div>

</div>

<script>

const unitsByProduct = <?php
    echo json_encode(
        $units_by_product,
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES |
        JSON_NUMERIC_CHECK
    );
?>;

let selectedConversionFactor = 1;
let selectedUnitLabel = "";
let selectedBaseUnit = "";

function updateStockInfo() {

    const select =
        document.getElementById("product_id");

    const selected =
        select.options[select.selectedIndex];

    const stockInfo =
        document.getElementById("stockInfo");

    const currentStock =
        document.getElementById("currentStock");

    const currentUnit =
        document.getElementById("currentUnit");

    const unitSelect =
        document.getElementById("unit_id");

    if (!select.value) {

        stockInfo.style.display = "none";

        unitSelect.innerHTML =
            '<option value="">-- Select Product First --</option>';

        unitSelect.disabled = true;

        selectedConversionFactor = 1;
        selectedUnitLabel = "";
        selectedBaseUnit = "";

        document.getElementById("unitInfo").style.display = "none";

        updatePreview();

        return;
    }

    const stock =
        parseFloat(
            selected.dataset.stock || 0
        );

    const unit =
        selected.dataset.unit || "Piece";

    currentStock.textContent =
        stock.toFixed(2);

    currentUnit.textContent =
        unit;

    stockInfo.style.display =
        "block";

    populatePurchaseUnits(parseInt(select.value, 10));

    updatePreview();
}

function populatePurchaseUnits(productId) {

    const unitSelect =
        document.getElementById("unit_id");

    const units =
        unitsByProduct[productId] || [];

    unitSelect.innerHTML = "";

    if (units.length === 0) {

        unitSelect.innerHTML =
            '<option value="">No purchase units configured</option>';

        unitSelect.disabled = true;

        selectedConversionFactor = 1;
        selectedUnitLabel = "";
        selectedBaseUnit = "";

        document.getElementById("unitInfo").style.display = "none";

        return;
    }

    units.forEach(function(unit) {

        const option =
            document.createElement("option");

        option.value = unit.id;

        option.textContent =
            unit.unit_label +
            " — 1 = " +
            Number(unit.conversion_factor).toFixed(4) +
            " base unit";

        option.dataset.factor =
            unit.conversion_factor;

        option.dataset.label =
            unit.unit_label;

        unitSelect.appendChild(option);
    });

    unitSelect.disabled = false;

    unitSelect.selectedIndex = 0;

    updateUnitInfo();
}

function updateUnitInfo() {

    const unitSelect =
        document.getElementById("unit_id");

    const selected =
        unitSelect.options[unitSelect.selectedIndex];

    const unitInfo =
        document.getElementById("unitInfo");

    const factorElement =
        document.getElementById("conversionFactor");

    const baseUnitElement =
        document.getElementById("conversionBaseUnit");

    if (!selected || !selected.value) {

        unitInfo.style.display = "none";

        selectedConversionFactor = 1;
        selectedUnitLabel = "";
        selectedBaseUnit = "";

        updatePreview();

        return;
    }

    selectedConversionFactor =
        parseFloat(selected.dataset.factor || 1);

    selectedUnitLabel =
        selected.dataset.label || "";

    const productSelect =
        document.getElementById("product_id");

    const productOption =
        productSelect.options[
            productSelect.selectedIndex
        ];

    selectedBaseUnit =
        productOption.dataset.unit || "Piece";

    factorElement.textContent =
        selectedConversionFactor.toFixed(4);

    baseUnitElement.textContent =
        selectedBaseUnit;

    unitInfo.style.display =
        "block";

    updatePreview();
}

function updatePreview() {

    const select =
        document.getElementById("product_id");

    const quantityInput =
        document.getElementById("quantity");

    const preview =
        document.getElementById("preview");

    if (!select.value) {

        preview.style.display =
            "none";

        return;
    }

    const selected =
        select.options[
            select.selectedIndex
        ];

    const stock =
        parseFloat(
            selected.dataset.stock || 0
        );

    const quantity =
        parseFloat(
            quantityInput.value || 0
        );

    const factor =
        selectedConversionFactor > 0
            ? selectedConversionFactor
            : 1;

    const baseQuantity =
        quantity * factor;

    const after =
        stock + baseQuantity;

    document.getElementById(
        "previewBefore"
    ).textContent =
        stock.toFixed(2);

    document.getElementById(
        "previewQuantity"
    ).textContent =
        quantity.toFixed(2) +
        (selectedUnitLabel
            ? " " + selectedUnitLabel
            : "");

    document.getElementById(
        "previewAfter"
    ).textContent =
        after.toFixed(2);

    const previewRows =
        document.querySelectorAll(
            "#preview .preview-row"
        );

    if (previewRows.length >= 3) {

        previewRows[2].querySelector("span").textContent =
            "Stock After (Base Unit):";

        previewRows[0].querySelector("span").textContent =
            "Stock Before (Base Unit):";
    }

    let conversionRow =
        document.getElementById("conversionPreviewRow");

    if (!conversionRow) {

        conversionRow =
            document.createElement("div");

        conversionRow.id =
            "conversionPreviewRow";

        conversionRow.className =
            "preview-row";

        preview.appendChild(conversionRow);
    }

    conversionRow.innerHTML =
        "<span>Converted Quantity:</span>" +
        "<strong>" +
        baseQuantity.toFixed(2) +
        (selectedBaseUnit
            ? " " + selectedBaseUnit
            : "") +
        "</strong>";

    preview.style.display =
        "block";
}

</script>

</body>

</html>
