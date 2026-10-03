```php
<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";

$isAdmin = ($_SESSION["role"] ?? "") === "admin";

if (!$isAdmin) {
    die("Access denied. Only administrators can perform Stock Out.");
}

$message = "";
$error = "";

/*
|--------------------------------------------------------------------------
| Mark expired batches
|--------------------------------------------------------------------------
|
| This only changes the batch STATUS.
| It does NOT reduce products.current_stock.
|
*/
try {

    $pdo->exec(
        "UPDATE product_expiry
         SET status = 'EXPIRED'
         WHERE quantity > 0
         AND expiry_date IS NOT NULL
         AND expiry_date < CURDATE()
         AND status = 'ACTIVE'"
    );

} catch (Exception $e) {

    // Do not stop the page if expiry status update fails.
}


/*
|--------------------------------------------------------------------------
| Process Stock Out
|--------------------------------------------------------------------------
*/

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $product_id = (int)($_POST["product_id"] ?? 0);
    $batch_id   = (int)($_POST["batch_id"] ?? 0);
    $quantity   = (float)($_POST["quantity"] ?? 0);
    $reason     = trim($_POST["reason"] ?? "");
    $notes      = trim($_POST["notes"] ?? "");

    if ($product_id <= 0) {

        $error = "Please select a product.";

    } elseif ($batch_id <= 0) {

        $error = "Please select a batch.";

    } elseif ($quantity <= 0) {

        $error = "Quantity must be greater than zero.";

    } else {

        try {

            /*
            |--------------------------------------------------------------------------
            | Begin Transaction
            |--------------------------------------------------------------------------
            */

            $pdo->beginTransaction();


            /*
            |--------------------------------------------------------------------------
            | Lock Product Row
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


            $stock_before =
                (float)$product["current_stock"];


            /*
            |--------------------------------------------------------------------------
            | Prevent Negative Product Stock
            |--------------------------------------------------------------------------
            */

            if ($quantity > $stock_before) {

                throw new Exception(
                    "Insufficient product stock. Available stock is " .
                    number_format($stock_before, 2) .
                    " " .
                    $product["unit"] .
                    "."
                );
            }


            /*
            |--------------------------------------------------------------------------
            | Lock Selected Batch
            |--------------------------------------------------------------------------
            */

            $batch_stmt = $pdo->prepare(
                "SELECT
                    id,
                    product_id,
                    batch_number,
                    expiry_date,
                    quantity,
                    status
                 FROM product_expiry
                 WHERE id = :batch_id
                 AND product_id = :product_id
                 FOR UPDATE"
            );

            $batch_stmt->execute([
                ":batch_id"   => $batch_id,
                ":product_id" => $product_id
            ]);

            $batch = $batch_stmt->fetch();

            if (!$batch) {

                throw new Exception(
                    "Selected batch was not found for this product."
                );
            }


            /*
            |--------------------------------------------------------------------------
            | Batch Quantity
            |--------------------------------------------------------------------------
            */

            $batch_before =
                (float)$batch["quantity"];


            if ($batch_before <= 0) {

                throw new Exception(
                    "The selected batch has no available stock."
                );
            }


            /*
            |--------------------------------------------------------------------------
            | Prevent Stock Out From Expired Batch
            |--------------------------------------------------------------------------
            */

            if (
                $batch["expiry_date"] !== null &&
                $batch["expiry_date"] !== "" &&
                $batch["expiry_date"] < date("Y-m-d")
            ) {

                throw new Exception(
                    "Batch " .
                    htmlspecialchars($batch["batch_number"]) .
                    " has expired and cannot be issued."
                );
            }


            /*
            |--------------------------------------------------------------------------
            | Prevent Stock Out From Invalid Batch Status
            |--------------------------------------------------------------------------
            */

            if ($batch["status"] !== "ACTIVE") {

                throw new Exception(
                    "The selected batch is not available for Stock Out."
                );
            }


            /*
            |--------------------------------------------------------------------------
            | Prevent Negative Batch Quantity
            |--------------------------------------------------------------------------
            */

            if ($quantity > $batch_before) {

                throw new Exception(
                    "Insufficient stock in batch " .
                    htmlspecialchars($batch["batch_number"]) .
                    ". Available batch stock is " .
                    number_format($batch_before, 2) .
                    " " .
                    $product["unit"] .
                    "."
                );
            }


            /*
            |--------------------------------------------------------------------------
            | Calculate New Stock Values
            |--------------------------------------------------------------------------
            */

            $stock_after =
                $stock_before - $quantity;

            $batch_after =
                $batch_before - $quantity;


            /*
            |--------------------------------------------------------------------------
            | Determine New Batch Status
            |--------------------------------------------------------------------------
            */

            if ($batch_after <= 0) {

                $batch_status = "DEPLETED";

            } else {

                $batch_status = "ACTIVE";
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
            | Update Batch Quantity
            |--------------------------------------------------------------------------
            */

            $update_batch = $pdo->prepare(
                "UPDATE product_expiry
                 SET
                    quantity = :quantity,
                    status = :status
                 WHERE id = :id"
            );

            $update_batch->execute([
                ":quantity" => $batch_after,
                ":status"   => $batch_status,
                ":id"       => $batch_id
            ]);


            /*
            |--------------------------------------------------------------------------
            | Record Stock Movement
            |--------------------------------------------------------------------------
            */

            $insert = $pdo->prepare(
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
                    'OUT',
                    :quantity,
                    :stock_before,
                    :stock_after,
                    :reason,
                    :notes,
                    :created_by
                )"
            );

            $insert->execute([
                ":product_id"   => $product_id,
                ":batch_id"     => $batch_id,
                ":quantity"     => $quantity,
                ":stock_before" => $stock_before,
                ":stock_after"  => $stock_after,
                ":reason"       =>
                    $reason !== ""
                        ? $reason
                        : null,
                ":notes"        =>
                    $notes !== ""
                        ? $notes
                        : null,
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
                "SOUT-" .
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


            /*
            |--------------------------------------------------------------------------
            | Success Message
            |--------------------------------------------------------------------------
            */

            $message =
                "Stock Out completed successfully. " .
                htmlspecialchars(
                    $product["product_name"]
                ) .
                " — Batch: " .
                htmlspecialchars(
                    $batch["batch_number"]
                ) .
                " — Batch stock reduced from " .
                number_format(
                    $batch_before,
                    2
                ) .
                " to " .
                number_format(
                    $batch_after,
                    2
                ) .
                ". Product stock reduced from " .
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
| Get Available Batches
|--------------------------------------------------------------------------
|
| Only batches with stock greater than zero and ACTIVE status
| can be selected for Stock Out.
|
*/

$batch_stmt = $pdo->query(
    "SELECT
        pe.id,
        pe.product_id,
        pe.batch_number,
        pe.expiry_date,
        pe.quantity,
        pe.status
     FROM product_expiry pe
     INNER JOIN products p
        ON p.id = pe.product_id
     WHERE p.status = 'active'
     AND pe.quantity > 0
     AND pe.status = 'ACTIVE'
     AND (
        pe.expiry_date IS NULL
        OR pe.expiry_date >= CURDATE()
     )
     ORDER BY
        pe.product_id ASC,
        CASE
            WHEN pe.expiry_date IS NULL THEN 1
            ELSE 0
        END ASC,
        pe.expiry_date ASC,
        pe.batch_number ASC"
);

$batches = $batch_stmt->fetchAll();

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
        Stock Out - Inventory Management System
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

        .batch-info {
            display: none;
            background: #f0fdf4;
            border: 1px solid #bbf7d0;
            border-radius: 8px;
            padding: 15px;
            margin-bottom: 20px;
        }

        .batch-info strong {
            color: #166534;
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

        .warning {
            display: none;
            background: #fff7ed;
            color: #9a3412;
            border: 1px solid #fdba74;
            border-radius: 8px;
            padding: 12px 15px;
            margin-bottom: 20px;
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
            background: #dc2626;
            color: white;
        }

        .btn-primary:hover {
            background: #b91c1c;
        }

        .btn-primary:disabled {
            background: #9ca3af;
            cursor: not-allowed;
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

    <h1>Stock Out</h1>

    <p>
        Record goods issued from inventory
    </p>

</div>

<div class="container">

    <a
        href="index.php"
        class="back-link"
    >
        ← Back to Stock Management
    </a>

    <div class="card">

        <h2>Record Stock Out</h2>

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
                    onchange="updateProductInfo()"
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


            <!-- Product Stock -->

            <div
                id="stockInfo"
                class="stock-info"
            >

                Product Current Stock:

                <strong id="currentStock">
                    0
                </strong>

                <span id="currentUnit">
                    Piece
                </span>

            </div>


            <!-- Batch -->

            <div class="form-group">

                <label for="batch_id">
                    Batch
                </label>

                <select
                    name="batch_id"
                    id="batch_id"
                    required
                    onchange="updateBatchInfo()"
                    disabled
                >

                    <option value="">
                        -- Select Product First --
                    </option>

                    <?php foreach ($batches as $batch): ?>

                        <option
                            value="<?= (int)$batch["id"] ?>"
                            data-product-id="<?= (int)$batch["product_id"] ?>"
                            data-quantity="<?= htmlspecialchars($batch["quantity"]) ?>"
                            data-expiry="<?= htmlspecialchars($batch["expiry_date"] ?? "") ?>"
                        >

                            Batch:
                            <?= htmlspecialchars($batch["batch_number"]) ?>

                            —
                            Qty:
                            <?= number_format((float)$batch["quantity"], 2) ?>

                            <?php if ($batch["expiry_date"]): ?>

                                —
                                Exp:
                                <?= htmlspecialchars($batch["expiry_date"]) ?>

                            <?php else: ?>

                                —
                                No Expiry

                            <?php endif; ?>

                        </option>

                    <?php endforeach; ?>

                </select>

                <small class="help-text">
                    Only active batches with available stock are shown.
                </small>

            </div>


            <!-- Batch Information -->

            <div
                id="batchInfo"
                class="batch-info"
            >

                <div>
                    Batch Number:
                    <strong id="selectedBatchNumber">
                        -
                    </strong>
                </div>

                <div>
                    Batch Available Stock:
                    <strong id="selectedBatchQuantity">
                        0
                    </strong>

                    <span id="batchUnit">
                        Piece
                    </span>
                </div>

                <div>
                    Expiry Date:
                    <strong id="selectedBatchExpiry">
                        -
                    </strong>
                </div>

            </div>


            <!-- Quantity -->

            <div class="form-group">

                <label for="quantity">
                    Quantity Issued
                </label>

                <input
                    type="number"
                    name="quantity"
                    id="quantity"
                    min="0.01"
                    step="0.01"
                    placeholder="Enter quantity issued"
                    required
                    oninput="updatePreview()"
                >

            </div>


            <!-- Warning -->

            <div
                id="warning"
                class="warning"
            >
                The quantity entered is greater than the available stock.
            </div>


            <!-- Preview -->

            <div
                id="preview"
                class="preview"
            >

                <div class="preview-row">

                    <span>
                        Product Stock Before:
                    </span>

                    <strong id="previewBefore">
                        0
                    </strong>

                </div>


                <div class="preview-row">

                    <span>
                        Quantity Issued:
                    </span>

                    <strong id="previewQuantity">
                        0
                    </strong>

                </div>


                <div class="preview-row">

                    <span>
                        Product Stock After:
                    </span>

                    <strong id="previewAfter">
                        0
                    </strong>

                </div>


                <div class="preview-row">

                    <span>
                        Batch Stock Before:
                    </span>

                    <strong id="previewBatchBefore">
                        0
                    </strong>

                </div>


                <div class="preview-row">

                    <span>
                        Batch Stock After:
                    </span>

                    <strong id="previewBatchAfter">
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

                    <option value="Sale">
                        Sale
                    </option>

                    <option value="Internal Use">
                        Internal Use
                    </option>

                    <option value="Production">
                        Production
                    </option>

                    <option value="Damaged">
                        Damaged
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
                    id="saveButton"
                    disabled
                >
                    Save Stock Out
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

/*
|--------------------------------------------------------------------------
| Store batch information in JavaScript
|--------------------------------------------------------------------------
*/

const batches = <?= json_encode($batches, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;


/*
|--------------------------------------------------------------------------
| Update Product Information
|--------------------------------------------------------------------------
*/

function updateProductInfo() {

    const productSelect =
        document.getElementById("product_id");

    const selected =
        productSelect.options[
            productSelect.selectedIndex
        ];

    const stockInfo =
        document.getElementById("stockInfo");

    const currentStock =
        document.getElementById("currentStock");

    const currentUnit =
        document.getElementById("currentUnit");

    const batchSelect =
        document.getElementById("batch_id");


    /*
    |--------------------------------------------------------------------------
    | Reset Batch Selection
    |--------------------------------------------------------------------------
    */

    batchSelect.innerHTML = "";


    if (!productSelect.value) {

        stockInfo.style.display = "none";

        batchSelect.disabled = true;

        const option =
            document.createElement("option");

        option.value = "";

        option.textContent =
            "-- Select Product First --";

        batchSelect.appendChild(option);

        updateBatchInfo();

        return;
    }


    /*
    |--------------------------------------------------------------------------
    | Display Product Stock
    |--------------------------------------------------------------------------
    */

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


    /*
    |--------------------------------------------------------------------------
    | Add Product Batches
    |--------------------------------------------------------------------------
    */

    const defaultOption =
        document.createElement("option");

    defaultOption.value = "";

    defaultOption.textContent =
        "-- Select Batch --";

    batchSelect.appendChild(
        defaultOption
    );


    const productId =
        parseInt(productSelect.value);


    let batchCount = 0;


    batches.forEach(function(batch) {

        if (
            parseInt(batch.product_id) !==
            productId
        ) {
            return;
        }


        const option =
            document.createElement("option");

        option.value =
            batch.id;

        option.dataset.quantity =
            batch.quantity;

        option.dataset.expiry =
            batch.expiry_date || "";


        let text =
            "Batch: " +
            batch.batch_number +
            " — Qty: " +
            parseFloat(
                batch.quantity
            ).toFixed(2);


        if (
            batch.expiry_date
        ) {

            text +=
                " — Exp: " +
                batch.expiry_date;

        } else {

            text +=
                " — No Expiry";
        }


        option.textContent =
            text;


        batchSelect.appendChild(
            option
        );

        batchCount++;

    });


    batchSelect.disabled =
        batchCount === 0;


    if (batchCount === 0) {

        const noBatchOption =
            document.createElement("option");

        noBatchOption.value = "";

        noBatchOption.textContent =
            "-- No Available Batches --";

        batchSelect.appendChild(
            noBatchOption
        );
    }


    updateBatchInfo();
}


/*
|--------------------------------------------------------------------------
| Update Batch Information
|--------------------------------------------------------------------------
*/

function updateBatchInfo() {

    const batchSelect =
        document.getElementById("batch_id");

    const batchInfo =
        document.getElementById("batchInfo");

    const selected =
        batchSelect.options[
            batchSelect.selectedIndex
        ];


    if (
        !batchSelect.value ||
        !selected
    ) {

        batchInfo.style.display =
            "none";

        updatePreview();

        return;
    }


    const batchText =
        selected.textContent;


    const quantity =
        parseFloat(
            selected.dataset.quantity || 0
        );


    const expiry =
        selected.dataset.expiry || "";


    /*
    |--------------------------------------------------------------------------
    | Extract Batch Number From Text
    |--------------------------------------------------------------------------
    */

    let batchNumber =
        batchText;

    batchNumber =
        batchNumber
            .replace(/^Batch:\s*/, "")
            .split(" — Qty:")[0];


    document.getElementById(
        "selectedBatchNumber"
    ).textContent =
        batchNumber;


    document.getElementById(
        "selectedBatchQuantity"
    ).textContent =
        quantity.toFixed(2);


    const productSelect =
        document.getElementById("product_id");

    const productOption =
        productSelect.options[
            productSelect.selectedIndex
        ];


    const unit =
        productOption.dataset.unit ||
        "Piece";


    document.getElementById(
        "batchUnit"
    ).textContent =
        unit;


    document.getElementById(
        "selectedBatchExpiry"
    ).textContent =
        expiry !== ""
            ? expiry
            : "No Expiry";


    batchInfo.style.display =
        "block";


    updatePreview();
}


/*
|--------------------------------------------------------------------------
| Update Preview
|--------------------------------------------------------------------------
*/

function updatePreview() {

    const productSelect =
        document.getElementById("product_id");

    const batchSelect =
        document.getElementById("batch_id");

    const quantityInput =
        document.getElementById("quantity");

    const preview =
        document.getElementById("preview");

    const warning =
        document.getElementById("warning");

    const saveButton =
        document.getElementById("saveButton");


    if (
        !productSelect.value ||
        !batchSelect.value
    ) {

        preview.style.display =
            "none";

        warning.style.display =
            "none";

        saveButton.disabled =
            true;

        return;
    }


    const productOption =
        productSelect.options[
            productSelect.selectedIndex
        ];


    const stock =
        parseFloat(
            productOption.dataset.stock || 0
        );


    const batchOption =
        batchSelect.options[
            batchSelect.selectedIndex
        ];


    const batchStock =
        parseFloat(
            batchOption.dataset.quantity || 0
        );


    const quantity =
        parseFloat(
            quantityInput.value || 0
        );


    const productAfter =
        stock - quantity;


    const batchAfter =
        batchStock - quantity;


    /*
    |--------------------------------------------------------------------------
    | Product Preview
    |--------------------------------------------------------------------------
    */

    document.getElementById(
        "previewBefore"
    ).textContent =
        stock.toFixed(2);


    document.getElementById(
        "previewQuantity"
    ).textContent =
        quantity.toFixed(2);


    document.getElementById(
        "previewAfter"
    ).textContent =
        productAfter.toFixed(2);


    /*
    |--------------------------------------------------------------------------
    | Batch Preview
    |--------------------------------------------------------------------------
    */

    document.getElementById(
        "previewBatchBefore"
    ).textContent =
        batchStock.toFixed(2);


    document.getElementById(
        "previewBatchAfter"
    ).textContent =
        batchAfter.toFixed(2);


    preview.style.display =
        "block";


    /*
    |--------------------------------------------------------------------------
    | Validate Quantity
    |--------------------------------------------------------------------------
    */

    if (
        quantity <= 0 ||
        quantity > stock ||
        quantity > batchStock
    ) {

        warning.textContent =
            quantity > batchStock
                ? "The quantity entered is greater than the available stock in the selected batch."
                : "The quantity entered is greater than the available product stock.";

        warning.style.display =
            "block";

        saveButton.disabled =
            true;

    } else {

        warning.style.display =
            "none";

        saveButton.disabled =
            false;
    }

}

</script>

</body>

</html>
```
