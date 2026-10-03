```php
<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";

$isAdmin = ($_SESSION["role"] ?? "") === "admin";

if (!$isAdmin) {
    die("Access denied. Only administrators can perform Stock Adjustments.");
}

$message = "";
$error = "";

/*
|--------------------------------------------------------------------------
| PROCESS STOCK ADJUSTMENT
|--------------------------------------------------------------------------
*/

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $product_id = (int)($_POST["product_id"] ?? 0);
    $batch_id   = (int)($_POST["batch_id"] ?? 0);
    $adjustment = (float)($_POST["adjustment"] ?? 0);
    $reason     = trim($_POST["reason"] ?? "");
    $notes      = trim($_POST["notes"] ?? "");

    if ($product_id <= 0) {

        $error = "Please select a product.";

    } elseif ($batch_id <= 0) {

        $error = "Please select a batch.";

    } elseif ($adjustment == 0) {

        $error = "Adjustment quantity cannot be zero.";

    } elseif ($reason === "") {

        $error = "Please select an adjustment reason.";

    } else {

        try {

            $pdo->beginTransaction();

            /*
            |--------------------------------------------------------------------------
            | LOCK PRODUCT
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                SELECT
                    id,
                    product_name,
                    sku,
                    current_stock,
                    unit
                FROM products
                WHERE id = ?
                AND status = 'Active'
                FOR UPDATE
            ");

            $stmt->execute([
                $product_id
            ]);

            $product = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$product) {

                throw new Exception(
                    "Selected product was not found or is inactive."
                );
            }

            $stock_before =
                (float)$product["current_stock"];


            /*
            |--------------------------------------------------------------------------
            | LOCK BATCH
            |--------------------------------------------------------------------------
            */

            $batchStmt = $pdo->prepare("
                SELECT
                    id,
                    product_id,
                    batch_number,
                    expiry_date,
                    quantity,
                    status
                FROM product_expiry
                WHERE id = ?
                AND product_id = ?
                FOR UPDATE
            ");

            $batchStmt->execute([
                $batch_id,
                $product_id
            ]);

            $batch = $batchStmt->fetch(PDO::FETCH_ASSOC);

            if (!$batch) {

                throw new Exception(
                    "Selected batch was not found for this product."
                );
            }

            $batch_before =
                (float)$batch["quantity"];


            /*
            |--------------------------------------------------------------------------
            | CALCULATE NEW VALUES
            |--------------------------------------------------------------------------
            */

            $stock_after =
                round(
                    $stock_before + $adjustment,
                    2
                );

            $batch_after =
                round(
                    $batch_before + $adjustment,
                    2
                );


            /*
            |--------------------------------------------------------------------------
            | PREVENT NEGATIVE PRODUCT STOCK
            |--------------------------------------------------------------------------
            */

            if ($stock_after < 0) {

                throw new Exception(
                    "Adjustment would make product stock negative. " .
                    "Current product stock is " .
                    number_format(
                        $stock_before,
                        2
                    ) .
                    " " .
                    $product["unit"] .
                    "."
                );
            }


            /*
            |--------------------------------------------------------------------------
            | PREVENT NEGATIVE BATCH STOCK
            |--------------------------------------------------------------------------
            */

            if ($batch_after < 0) {

                throw new Exception(
                    "Adjustment would make batch stock negative. " .
                    "Available quantity in batch " .
                    $batch["batch_number"] .
                    " is " .
                    number_format(
                        $batch_before,
                        2
                    ) .
                    " " .
                    $product["unit"] .
                    "."
                );
            }


            /*
            |--------------------------------------------------------------------------
            | DETERMINE NEW BATCH STATUS
            |--------------------------------------------------------------------------
            */

            if ($batch_after <= 0) {

                $new_batch_status = "DEPLETED";

            } elseif (
                !empty($batch["expiry_date"]) &&
                $batch["expiry_date"] < date("Y-m-d")
            ) {

                $new_batch_status = "EXPIRED";

            } else {

                $new_batch_status = "ACTIVE";
            }


            /*
            |--------------------------------------------------------------------------
            | MOVEMENT QUANTITY
            |--------------------------------------------------------------------------
            */

            $movement_quantity =
                abs($adjustment);


            /*
            |--------------------------------------------------------------------------
            | UPDATE PRODUCT STOCK
            |--------------------------------------------------------------------------
            */

            $updateProduct = $pdo->prepare("
                UPDATE products
                SET current_stock = ?
                WHERE id = ?
            ");

            $updateProduct->execute([
                $stock_after,
                $product_id
            ]);


            /*
            |--------------------------------------------------------------------------
            | UPDATE BATCH STOCK
            |--------------------------------------------------------------------------
            */

            $updateBatch = $pdo->prepare("
                UPDATE product_expiry
                SET
                    quantity = ?,
                    status = ?
                WHERE id = ?
            ");

            $updateBatch->execute([
                $batch_after,
                $new_batch_status,
                $batch_id
            ]);


            /*
            |--------------------------------------------------------------------------
            | RECORD STOCK MOVEMENT
            |--------------------------------------------------------------------------
            */

            $insert = $pdo->prepare("
                INSERT INTO stock_movements
                (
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
                VALUES
                (
                    ?,
                    ?,
                    'ADJUSTMENT',
                    ?,
                    ?,
                    ?,
                    ?,
                    ?,
                    ?
                )
            ");

            $insert->execute([
                $product_id,
                $batch_id,
                $movement_quantity,
                $stock_before,
                $stock_after,
                $reason,
                $notes !== "" ? $notes : null,
                $_SESSION["user_id"]
            ]);


            /*
            |--------------------------------------------------------------------------
            | GENERATE REFERENCE NUMBER
            |--------------------------------------------------------------------------
            */

            $movement_id =
                $pdo->lastInsertId();

            $reference_number =
                "ADJ-" .
                date("Ymd") .
                "-" .
                str_pad(
                    $movement_id,
                    6,
                    "0",
                    STR_PAD_LEFT
                );


            $reference_update = $pdo->prepare("
                UPDATE stock_movements
                SET reference_number = ?
                WHERE id = ?
            ");

            $reference_update->execute([
                $reference_number,
                $movement_id
            ]);


            /*
            |--------------------------------------------------------------------------
            | COMMIT TRANSACTION
            |--------------------------------------------------------------------------
            */

            $pdo->commit();


            $direction =
                $adjustment > 0
                    ? "increased"
                    : "decreased";


            $message =
                "Stock Adjustment completed successfully. " .
                $product["product_name"] .
                " — Batch " .
                $batch["batch_number"] .
                " " .
                $direction .
                " by " .
                number_format(
                    $movement_quantity,
                    2
                ) .
                " " .
                $product["unit"] .
                ". Product stock changed from " .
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
                $reference_number;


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
| LOAD ACTIVE PRODUCTS
|--------------------------------------------------------------------------
*/

$stmt = $pdo->query("
    SELECT
        id,
        sku,
        product_name,
        current_stock,
        unit
    FROM products
    WHERE status = 'Active'
    ORDER BY product_name ASC
");

$products =
    $stmt->fetchAll(PDO::FETCH_ASSOC);


/*
|--------------------------------------------------------------------------
| LOAD BATCHES
|--------------------------------------------------------------------------
*/

$batchStmt = $pdo->query("
    SELECT
        id,
        product_id,
        batch_number,
        expiry_date,
        quantity,
        status
    FROM product_expiry
    WHERE quantity > 0
       OR status = 'DEPLETED'
    ORDER BY
        product_id ASC,
        expiry_date ASC,
        batch_number ASC
");

$batches =
    $batchStmt->fetchAll(PDO::FETCH_ASSOC);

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
        Stock Adjustment - Inventory Management System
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
            box-shadow:
                0 2px 10px rgba(0, 0, 0, 0.08);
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
            line-height: 1.6;
        }

        .error {
            background: #fee2e2;
            color: #991b1b;
            border: 1px solid #fca5a5;
            padding: 12px 15px;
            border-radius: 6px;
            margin-bottom: 20px;
            line-height: 1.6;
        }

        .info {
            background: #fff7ed;
            color: #9a3412;
            border: 1px solid #fdba74;
            border-radius: 8px;
            padding: 14px 15px;
            margin-bottom: 20px;
            line-height: 1.6;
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

        .stock-info,
        .batch-info {
            display: none;
            background: #eff6ff;
            border: 1px solid #bfdbfe;
            border-radius: 8px;
            padding: 15px;
            margin-bottom: 20px;
            line-height: 1.7;
        }

        .stock-info strong,
        .batch-info strong {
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
            padding: 7px 0;
            border-bottom: 1px solid #eee;
        }

        .preview-row:last-child {
            border-bottom: none;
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
            background: #2563eb;
            color: white;
        }

        .btn-primary:hover {
            background: #1d4ed8;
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

    <h1>
        Stock Adjustment
    </h1>

    <p>
        Correct inventory quantities when physical stock
        differs from system stock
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

        <h2>
            Record Stock Adjustment
        </h2>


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


        <div class="info">

            <strong>Important:</strong>

            <br>

            Use a positive quantity to increase stock and a
            negative quantity to decrease stock.

            <br>

            The adjustment will update both the product stock
            and the selected batch.

        </div>


        <form
            method="POST"
            id="adjustmentForm"
        >


            <!-- PRODUCT -->

            <div class="form-group">

                <label for="product_id">
                    Product
                </label>

                <select
                    name="product_id"
                    id="product_id"
                    required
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


            <!-- PRODUCT STOCK -->

            <div
                id="stockInfo"
                class="stock-info"
            >

                Current Product Stock:

                <strong id="currentStock">
                    0.00
                </strong>

                <span id="currentUnit">
                    Piece
                </span>

            </div>


            <!-- BATCH -->

            <div class="form-group">

                <label for="batch_id">
                    Batch
                </label>

                <select
                    name="batch_id"
                    id="batch_id"
                    required
                    disabled
                >

                    <option value="">
                        -- Select Product First --
                    </option>

                </select>

            </div>


            <!-- BATCH INFO -->

            <div
                id="batchInfo"
                class="batch-info"
            >

                Batch Number:

                <strong id="batchNumber">
                    -
                </strong>

                <br>

                Batch Quantity:

                <strong id="batchQuantity">
                    0.00
                </strong>

                <span id="batchUnit"></span>

                <br>

                Expiry Date:

                <strong id="batchExpiry">
                    -
                </strong>

                <br>

                Batch Status:

                <strong id="batchStatus">
                    -
                </strong>

            </div>


            <!-- ADJUSTMENT -->

            <div class="form-group">

                <label for="adjustment">
                    Adjustment Quantity
                </label>

                <input
                    type="number"
                    name="adjustment"
                    id="adjustment"
                    step="0.01"
                    placeholder="Positive to increase, negative to decrease"
                    required
                    disabled
                >

            </div>


            <!-- WARNING -->

            <div
                id="warning"
                class="warning"
            >
                Adjustment would result in negative product
                or batch stock.
            </div>


            <!-- PREVIEW -->

            <div
                id="preview"
                class="preview"
            >

                <div class="preview-row">

                    <span>
                        Product Stock Before:
                    </span>

                    <strong id="previewBefore">
                        0.00
                    </strong>

                </div>


                <div class="preview-row">

                    <span>
                        Adjustment:
                    </span>

                    <strong id="previewAdjustment">
                        0.00
                    </strong>

                </div>


                <div class="preview-row">

                    <span>
                        Product Stock After:
                    </span>

                    <strong id="previewAfter">
                        0.00
                    </strong>

                </div>


                <div class="preview-row">

                    <span>
                        Batch Stock Before:
                    </span>

                    <strong id="previewBatchBefore">
                        0.00
                    </strong>

                </div>


                <div class="preview-row">

                    <span>
                        Batch Stock After:
                    </span>

                    <strong id="previewBatchAfter">
                        0.00
                    </strong>

                </div>

            </div>


            <!-- REASON -->

            <div class="form-group">

                <label for="reason">
                    Adjustment Reason
                </label>

                <select
                    name="reason"
                    id="reason"
                    required
                >

                    <option value="">
                        -- Select Reason --
                    </option>

                    <option value="Physical Count Difference">
                        Physical Count Difference
                    </option>

                    <option value="Data Entry Correction">
                        Data Entry Correction
                    </option>

                    <option value="System Error">
                        System Error
                    </option>

                    <option value="Found Stock">
                        Found Stock
                    </option>

                    <option value="Other">
                        Other
                    </option>

                </select>

            </div>


            <!-- NOTES -->

            <div class="form-group">

                <label for="notes">
                    Notes
                </label>

                <textarea
                    name="notes"
                    id="notes"
                    placeholder="Explain why this adjustment is being made..."
                ></textarea>

            </div>


            <!-- BUTTONS -->

            <div class="button-row">

                <button
                    type="submit"
                    class="btn btn-primary"
                    id="saveButton"
                    disabled
                >
                    Save Adjustment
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
| DATA
|--------------------------------------------------------------------------
*/

const products =
    <?= json_encode(
        $products,
        JSON_HEX_TAG |
        JSON_HEX_APOS |
        JSON_HEX_QUOT |
        JSON_HEX_AMP
    ) ?>;

const batches =
    <?= json_encode(
        $batches,
        JSON_HEX_TAG |
        JSON_HEX_APOS |
        JSON_HEX_QUOT |
        JSON_HEX_AMP
    ) ?>;


/*
|--------------------------------------------------------------------------
| ELEMENTS
|--------------------------------------------------------------------------
*/

const productSelect =
    document.getElementById("product_id");

const batchSelect =
    document.getElementById("batch_id");

const adjustmentInput =
    document.getElementById("adjustment");

const stockInfo =
    document.getElementById("stockInfo");

const currentStock =
    document.getElementById("currentStock");

const currentUnit =
    document.getElementById("currentUnit");

const batchInfo =
    document.getElementById("batchInfo");

const batchNumber =
    document.getElementById("batchNumber");

const batchQuantity =
    document.getElementById("batchQuantity");

const batchUnit =
    document.getElementById("batchUnit");

const batchExpiry =
    document.getElementById("batchExpiry");

const batchStatus =
    document.getElementById("batchStatus");

const preview =
    document.getElementById("preview");

const previewBefore =
    document.getElementById("previewBefore");

const previewAdjustment =
    document.getElementById("previewAdjustment");

const previewAfter =
    document.getElementById("previewAfter");

const previewBatchBefore =
    document.getElementById("previewBatchBefore");

const previewBatchAfter =
    document.getElementById("previewBatchAfter");

const warning =
    document.getElementById("warning");

const saveButton =
    document.getElementById("saveButton");


/*
|--------------------------------------------------------------------------
| RESET BATCH
|--------------------------------------------------------------------------
*/

function resetBatch() {

    batchSelect.innerHTML = "";

    const option =
        document.createElement("option");

    option.value = "";

    option.textContent =
        "-- Select Product First --";

    batchSelect.appendChild(option);

    batchSelect.disabled = true;

    batchInfo.style.display = "none";

    adjustmentInput.disabled = true;

    adjustmentInput.value = "";

    preview.style.display = "none";

    warning.style.display = "none";

    saveButton.disabled = true;
}


/*
|--------------------------------------------------------------------------
| LOAD BATCHES
|--------------------------------------------------------------------------
*/

function loadBatches() {

    const productId =
        parseInt(productSelect.value) || 0;


    batchSelect.innerHTML = "";


    if (!productId) {

        resetBatch();

        return;
    }


    const defaultOption =
        document.createElement("option");

    defaultOption.value = "";

    defaultOption.textContent =
        "-- Select Batch --";

    batchSelect.appendChild(defaultOption);


    const productBatches =
        batches.filter(function(batch) {

            return (
                parseInt(batch.product_id) === productId
            );

        });


    productBatches.forEach(function(batch) {

        const option =
            document.createElement("option");

        option.value =
            batch.id;

        let label =
            batch.batch_number +
            " - Qty: " +
            parseFloat(batch.quantity);


        if (batch.expiry_date) {

            label +=
                " - Exp: " +
                batch.expiry_date;
        }


        label +=
            " - " +
            batch.status;


        option.textContent =
            label;

        option.dataset.quantity =
            batch.quantity;

        option.dataset.batchNumber =
            batch.batch_number;

        option.dataset.expiry =
            batch.expiry_date || "";

        option.dataset.status =
            batch.status;

        batchSelect.appendChild(option);

    });


    if (productBatches.length === 0) {

        batchSelect.innerHTML = "";

        const option =
            document.createElement("option");

        option.value = "";

        option.textContent =
            "-- No Batches Found --";

        batchSelect.appendChild(option);

        batchSelect.disabled = true;

        return;
    }


    batchSelect.disabled = false;

}


/*
|--------------------------------------------------------------------------
| UPDATE BATCH INFORMATION
|--------------------------------------------------------------------------
*/

function updateBatchInfo() {

    const selected =
        batchSelect.options[
            batchSelect.selectedIndex
        ];


    if (!batchSelect.value) {

        batchInfo.style.display = "none";

        adjustmentInput.disabled = true;

        adjustmentInput.value = "";

        preview.style.display = "none";

        warning.style.display = "none";

        saveButton.disabled = true;

        return;
    }


    const productOption =
        productSelect.options[
            productSelect.selectedIndex
        ];


    const unit =
        productOption.dataset.unit || "";


    const quantity =
        parseFloat(
            selected.dataset.quantity
        ) || 0;


    batchNumber.textContent =
        selected.dataset.batchNumber || "-";

    batchQuantity.textContent =
        quantity.toFixed(2);

    batchUnit.textContent =
        " " + unit;

    batchExpiry.textContent =
        selected.dataset.expiry ||
        "No expiry date";

    batchStatus.textContent =
        selected.dataset.status ||
        "-";


    batchInfo.style.display =
        "block";


    adjustmentInput.disabled =
        false;


    updatePreview();

}


/*
|--------------------------------------------------------------------------
| UPDATE PREVIEW
|--------------------------------------------------------------------------
*/

function updatePreview() {

    if (
        !productSelect.value ||
        !batchSelect.value
    ) {

        preview.style.display = "none";

        warning.style.display = "none";

        saveButton.disabled = true;

        return;
    }


    const productOption =
        productSelect.options[
            productSelect.selectedIndex
        ];


    const batchOption =
        batchSelect.options[
            batchSelect.selectedIndex
        ];


    const stock =
        parseFloat(
            productOption.dataset.stock
        ) || 0;


    const batchStock =
        parseFloat(
            batchOption.dataset.quantity
        ) || 0;


    const adjustment =
        parseFloat(
            adjustmentInput.value
        ) || 0;


    const productAfter =
        stock + adjustment;


    const batchAfter =
        batchStock + adjustment;


    previewBefore.textContent =
        stock.toFixed(2);

    previewAdjustment.textContent =
        adjustment.toFixed(2);

    previewAfter.textContent =
        productAfter.toFixed(2);

    previewBatchBefore.textContent =
        batchStock.toFixed(2);

    previewBatchAfter.textContent =
        batchAfter.toFixed(2);


    preview.style.display =
        adjustment !== 0
            ? "block"
            : "none";


    /*
    |--------------------------------------------------------------------------
    | VALIDATE NEGATIVE STOCK
    |--------------------------------------------------------------------------
    */

    if (
        adjustment === 0 ||
        productAfter < 0 ||
        batchAfter < 0
    ) {

        if (
            adjustment !== 0 &&
            (
                productAfter < 0 ||
                batchAfter < 0
            )
        ) {

            warning.style.display =
                "block";

        } else {

            warning.style.display =
                "none";
        }


        saveButton.disabled = true;

    } else {

        warning.style.display =
            "none";

        saveButton.disabled =
            false;
    }

}


/*
|--------------------------------------------------------------------------
| PRODUCT CHANGE
|--------------------------------------------------------------------------
*/

productSelect.addEventListener(
    "change",
    function() {

        if (!productSelect.value) {

            stockInfo.style.display =
                "none";

            resetBatch();

            return;
        }


        const selected =
            productSelect.options[
                productSelect.selectedIndex
            ];


        const stock =
            parseFloat(
                selected.dataset.stock
            ) || 0;


        const unit =
            selected.dataset.unit ||
            "Piece";


        currentStock.textContent =
            stock.toFixed(2);

        currentUnit.textContent =
            unit;


        stockInfo.style.display =
            "block";


        loadBatches();

    }
);


/*
|--------------------------------------------------------------------------
| BATCH CHANGE
|--------------------------------------------------------------------------
*/

batchSelect.addEventListener(
    "change",
    updateBatchInfo
);


/*
|--------------------------------------------------------------------------
| ADJUSTMENT CHANGE
|--------------------------------------------------------------------------
*/

adjustmentInput.addEventListener(
    "input",
    updatePreview
);

</script>

</body>

</html>
```
