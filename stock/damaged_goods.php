```php
<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";

$isAdmin = ($_SESSION["role"] ?? "") === "admin";

if (!$isAdmin) {
    die("Access denied. Only administrators can record damaged goods.");
}

$message = "";
$error = "";

/*
|--------------------------------------------------------------------------
| PROCESS DAMAGED GOODS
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

        $error = "Damaged quantity must be greater than zero.";

    } elseif ($reason === "") {

        $error = "Please select a reason.";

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

            $stmt->execute([$product_id]);

            $product = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$product) {
                throw new Exception("Product not found or inactive.");
            }

            $stock_before = (float)$product["current_stock"];

            /*
            |--------------------------------------------------------------------------
            | CHECK PRODUCT STOCK
            |--------------------------------------------------------------------------
            */

            if ($quantity > $stock_before) {

                throw new Exception(
                    "Cannot record more damaged goods than the available product stock."
                );
            }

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

            $batch_quantity_before = (float)$batch["quantity"];

            /*
            |--------------------------------------------------------------------------
            | CHECK BATCH STATUS
            |--------------------------------------------------------------------------
            */

            if ($batch["status"] === "DEPLETED" || $batch_quantity_before <= 0) {

                throw new Exception(
                    "The selected batch has no available stock."
                );
            }

            /*
            |--------------------------------------------------------------------------
            | CHECK BATCH QUANTITY
            |--------------------------------------------------------------------------
            */

            if ($quantity > $batch_quantity_before) {

                throw new Exception(
                    "Damaged quantity cannot exceed the available quantity in the selected batch."
                );
            }

            /*
            |--------------------------------------------------------------------------
            | CALCULATE NEW STOCK
            |--------------------------------------------------------------------------
            */

            $stock_after =
                $stock_before - $quantity;

            $batch_quantity_after =
                $batch_quantity_before - $quantity;

            /*
            |--------------------------------------------------------------------------
            | DETERMINE BATCH STATUS
            |--------------------------------------------------------------------------
            */

            if ($batch_quantity_after <= 0) {

                $batch_quantity_after = 0;

                $batch_status = "DEPLETED";

            } elseif (
                $batch["expiry_date"] !== null &&
                $batch["expiry_date"] < date("Y-m-d")
            ) {

                $batch_status = "EXPIRED";

            } else {

                /*
                 * Preserve the current status.
                 * Normally this will be ACTIVE.
                 */
                $batch_status = $batch["status"];

            }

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
                $batch_quantity_after,
                $batch_status,
                $batch_id
            ]);

            /*
            |--------------------------------------------------------------------------
            | RECORD STOCK MOVEMENT
            |--------------------------------------------------------------------------
            */

            $movement = $pdo->prepare("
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
                VALUES (?, ?, 'DAMAGED', ?, ?, ?, ?, ?, ?)
            ");

            $movement->execute([
                $product_id,
                $batch_id,
                $quantity,
                $stock_before,
                $stock_after,
                $reason,
                $notes,
                $_SESSION["user_id"]
            ]);

            /*
            |--------------------------------------------------------------------------
            | GENERATE REFERENCE NUMBER
            |--------------------------------------------------------------------------
            */

            $movement_id = $pdo->lastInsertId();

            $reference_number =
                "DMG-" .
                date("Ymd") .
                "-" .
                str_pad(
                    $movement_id,
                    6,
                    "0",
                    STR_PAD_LEFT
                );

            $reference = $pdo->prepare("
                UPDATE stock_movements
                SET reference_number = ?
                WHERE id = ?
            ");

            $reference->execute([
                $reference_number,
                $movement_id
            ]);

            /*
            |--------------------------------------------------------------------------
            | COMMIT TRANSACTION
            |--------------------------------------------------------------------------
            */

            $pdo->commit();

            $message =
                "Damaged goods recorded successfully. " .
                "Reference: " .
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
        product_name,
        sku,
        current_stock,
        unit
    FROM products
    WHERE status = 'Active'
    ORDER BY product_name ASC
");

$products = $stmt->fetchAll(PDO::FETCH_ASSOC);


/*
|--------------------------------------------------------------------------
| LOAD BATCHES
|--------------------------------------------------------------------------
|
| We load batches with available quantity.
| Both ACTIVE and EXPIRED batches can be selected because damaged
| goods can still be physically removed from an expired batch.
|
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
    AND status IN ('ACTIVE', 'EXPIRED')
    ORDER BY product_id ASC, expiry_date ASC, batch_number ASC
");

$batches = $batchStmt->fetchAll(PDO::FETCH_ASSOC);

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Damaged Goods</title>

    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, sans-serif;
            background: #f4f6f9;
            color: #333;
        }

        .container {
            width: 90%;
            max-width: 900px;
            margin: 40px auto;
        }

        .header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 25px;
        }

        .header h1 {
            margin: 0;
            font-size: 28px;
        }

        .back-button {
            text-decoration: none;
            background: #555;
            color: white;
            padding: 10px 16px;
            border-radius: 6px;
        }

        .card {
            background: white;
            padding: 25px;
            border-radius: 10px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.08);
        }

        .message {
            background: #d4edda;
            color: #155724;
            padding: 14px;
            border-radius: 6px;
            margin-bottom: 20px;
        }

        .error {
            background: #f8d7da;
            color: #721c24;
            padding: 14px;
            border-radius: 6px;
            margin-bottom: 20px;
        }

        .form-group {
            margin-bottom: 20px;
        }

        label {
            display: block;
            font-weight: bold;
            margin-bottom: 7px;
        }

        select,
        input,
        textarea {
            width: 100%;
            padding: 12px;
            border: 1px solid #ccc;
            border-radius: 6px;
            font-size: 15px;
        }

        textarea {
            resize: vertical;
            min-height: 100px;
        }

        .stock-info {
            background: #f1f3f5;
            padding: 15px;
            border-radius: 6px;
            margin-bottom: 20px;
            display: none;
        }

        .stock-info strong {
            font-size: 18px;
        }

        .batch-info {
            background: #e8f4fd;
            padding: 15px;
            border-radius: 6px;
            margin-bottom: 20px;
            display: none;
        }

        .batch-info strong {
            font-size: 18px;
        }

        .preview {
            background: #fff3cd;
            color: #856404;
            padding: 15px;
            border-radius: 6px;
            margin-bottom: 20px;
            display: none;
        }

        .submit-button {
            width: 100%;
            padding: 14px;
            border: none;
            border-radius: 6px;
            background: #dc3545;
            color: white;
            font-size: 16px;
            font-weight: bold;
            cursor: pointer;
        }

        .submit-button:hover {
            background: #c82333;
        }

        .submit-button:disabled {
            background: #999;
            cursor: not-allowed;
        }

        .warning {
            color: #dc3545;
            font-weight: bold;
            margin-top: 8px;
        }

        .batch-warning {
            color: #856404;
            font-weight: bold;
            margin-top: 8px;
        }

    </style>

</head>

<body>

<div class="container">

    <div class="header">

        <h1>Damaged Goods</h1>

        <a
            href="index.php"
            class="back-button"
        >
            ← Back to Stock Management
        </a>

    </div>


    <?php if ($message): ?>

        <div class="message">
            <?= htmlspecialchars($message) ?>
        </div>

    <?php endif; ?>


    <?php if ($error): ?>

        <div class="error">
            <?= htmlspecialchars($error) ?>
        </div>

    <?php endif; ?>


    <div class="card">

        <form
            method="POST"
            id="damagedForm"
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
                            value="<?= $product["id"] ?>"
                            data-stock="<?= $product["current_stock"] ?>"
                            data-unit="<?= htmlspecialchars($product["unit"]) ?>"
                        >

                            <?= htmlspecialchars($product["product_name"]) ?>
                            -
                            <?= htmlspecialchars($product["sku"]) ?>

                        </option>

                    <?php endforeach; ?>

                </select>

            </div>


            <!-- PRODUCT STOCK -->

            <div
                class="stock-info"
                id="stockInfo"
            >

                Current Product Stock:
                <strong id="currentStock">0</strong>

                <span id="stockUnit"></span>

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

                <div
                    class="batch-warning"
                    id="batchWarning"
                    style="display:none;"
                >
                    Please select a batch with available stock.
                </div>

            </div>


            <!-- BATCH INFORMATION -->

            <div
                class="batch-info"
                id="batchInfo"
            >

                Batch:
                <strong id="batchNumber">-</strong>

                <br><br>

                Available Batch Stock:
                <strong id="batchStock">0</strong>

                <span id="batchUnit"></span>

                <br><br>

                Expiry Date:
                <strong id="batchExpiry">-</strong>

                <br><br>

                Status:
                <strong id="batchStatus">-</strong>

            </div>


            <!-- QUANTITY -->

            <div class="form-group">

                <label for="quantity">
                    Damaged Quantity
                </label>

                <input
                    type="number"
                    name="quantity"
                    id="quantity"
                    min="0.01"
                    step="0.01"
                    required
                >

                <div
                    class="warning"
                    id="quantityWarning"
                    style="display:none;"
                >
                    Damaged quantity cannot exceed available batch stock.
                </div>

            </div>


            <!-- PREVIEW -->

            <div
                class="preview"
                id="preview"
            >

                <strong>Stock Preview</strong>

                <br><br>

                Product Stock Before:
                <strong id="previewBefore">0</strong>

                <br>

                Batch Stock Before:
                <strong id="previewBatchBefore">0</strong>

                <br>

                Damaged:
                <strong id="previewDamaged">0</strong>

                <br>

                Product Stock After:
                <strong id="previewAfter">0</strong>

                <br>

                Batch Stock After:
                <strong id="previewBatchAfter">0</strong>

            </div>


            <!-- REASON -->

            <div class="form-group">

                <label for="reason">
                    Reason for Damage
                </label>

                <select
                    name="reason"
                    id="reason"
                    required
                >

                    <option value="">
                        -- Select Reason --
                    </option>

                    <option value="Damaged During Handling">
                        Damaged During Handling
                    </option>

                    <option value="Damaged During Storage">
                        Damaged During Storage
                    </option>

                    <option value="Manufacturing Defect">
                        Manufacturing Defect
                    </option>

                    <option value="Customer Return - Damaged">
                        Customer Return - Damaged
                    </option>

                    <option value="Transport Damage">
                        Transport Damage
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
                    placeholder="Enter any additional information..."
                ></textarea>

            </div>


            <button
                type="submit"
                class="submit-button"
                id="submitButton"
            >
                Record Damaged Goods
            </button>

        </form>

    </div>

</div>


<script>

    const productSelect =
        document.getElementById("product_id");

    const batchSelect =
        document.getElementById("batch_id");

    const quantityInput =
        document.getElementById("quantity");

    const stockInfo =
        document.getElementById("stockInfo");

    const currentStock =
        document.getElementById("currentStock");

    const stockUnit =
        document.getElementById("stockUnit");

    const batchInfo =
        document.getElementById("batchInfo");

    const batchNumber =
        document.getElementById("batchNumber");

    const batchStock =
        document.getElementById("batchStock");

    const batchUnit =
        document.getElementById("batchUnit");

    const batchExpiry =
        document.getElementById("batchExpiry");

    const batchStatus =
        document.getElementById("batchStatus");

    const batchWarning =
        document.getElementById("batchWarning");

    const preview =
        document.getElementById("preview");

    const previewBefore =
        document.getElementById("previewBefore");

    const previewBatchBefore =
        document.getElementById("previewBatchBefore");

    const previewDamaged =
        document.getElementById("previewDamaged");

    const previewAfter =
        document.getElementById("previewAfter");

    const previewBatchAfter =
        document.getElementById("previewBatchAfter");

    const quantityWarning =
        document.getElementById("quantityWarning");

    const submitButton =
        document.getElementById("submitButton");


    /*
    |--------------------------------------------------------------------------
    | BATCH DATA FROM PHP
    |--------------------------------------------------------------------------
    */

    const batches = <?= json_encode($batches, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;


    /*
    |--------------------------------------------------------------------------
    | LOAD PRODUCT BATCHES
    |--------------------------------------------------------------------------
    */

    function loadBatches() {

        const productId =
            parseInt(productSelect.value) || 0;

        batchSelect.innerHTML = "";

        if (!productId) {

            const option =
                document.createElement("option");

            option.value = "";
            option.textContent =
                "-- Select Product First --";

            batchSelect.appendChild(option);

            batchSelect.disabled = true;

            batchInfo.style.display = "none";

            batchWarning.style.display = "none";

            updatePreview();

            return;
        }


        const defaultOption =
            document.createElement("option");

        defaultOption.value = "";
        defaultOption.textContent =
            "-- Select Batch --";

        batchSelect.appendChild(defaultOption);


        const productBatches =
            batches.filter(
                batch =>
                    parseInt(batch.product_id) === productId &&
                    parseFloat(batch.quantity) > 0
            );


        if (productBatches.length === 0) {

            batchSelect.disabled = true;

            batchWarning.textContent =
                "This product has no batch with available stock.";

            batchWarning.style.display = "block";

        } else {

            batchSelect.disabled = false;

            batchWarning.style.display = "none";


            productBatches.forEach(batch => {

                const option =
                    document.createElement("option");

                option.value = batch.id;

                const expiryText =
                    batch.expiry_date
                        ? " | Expiry: " + batch.expiry_date
                        : " | No expiry date";

                option.textContent =
                    batch.batch_number +
                    " | Qty: " +
                    parseFloat(batch.quantity) +
                    expiryText;

                option.dataset.batchNumber =
                    batch.batch_number;

                option.dataset.quantity =
                    batch.quantity;

                option.dataset.expiry =
                    batch.expiry_date || "";

                option.dataset.status =
                    batch.status;

                batchSelect.appendChild(option);

            });

        }

        updatePreview();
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


        if (
            !batchSelect.value ||
            !selected
        ) {

            batchInfo.style.display = "none";

            updatePreview();

            return;
        }


        const quantity =
            parseFloat(
                selected.dataset.quantity
            ) || 0;


        const expiry =
            selected.dataset.expiry || "";


        const status =
            selected.dataset.status || "";


        batchNumber.textContent =
            selected.dataset.batchNumber || "-";

        batchStock.textContent =
            quantity;

        batchUnit.textContent =
            " " +
            (
                productSelect.options[
                    productSelect.selectedIndex
                ].dataset.unit || ""
            );

        batchExpiry.textContent =
            expiry || "No expiry date";

        batchStatus.textContent =
            status;


        batchInfo.style.display = "block";

        updatePreview();

    }


    /*
    |--------------------------------------------------------------------------
    | UPDATE PREVIEW
    |--------------------------------------------------------------------------
    */

    function updatePreview() {

        const productOption =
            productSelect.options[
                productSelect.selectedIndex
            ];


        if (
            !productSelect.value ||
            !productOption
        ) {

            stockInfo.style.display = "none";

            batchInfo.style.display = "none";

            preview.style.display = "none";

            return;
        }


        const stock =
            parseFloat(
                productOption.dataset.stock
            ) || 0;


        const unit =
            productOption.dataset.unit || "";


        currentStock.textContent =
            stock;

        stockUnit.textContent =
            " " + unit;

        stockInfo.style.display =
            "block";


        const selectedBatch =
            batchSelect.options[
                batchSelect.selectedIndex
            ];


        const batchAvailable =
            selectedBatch &&
            batchSelect.value
                ? parseFloat(
                    selectedBatch.dataset.quantity
                ) || 0
                : 0;


        const quantity =
            parseFloat(
                quantityInput.value
            ) || 0;


        if (
            !batchSelect.value ||
            batchAvailable <= 0
        ) {

            preview.style.display =
                quantity > 0
                    ? "block"
                    : "none";

            previewBefore.textContent =
                stock;

            previewBatchBefore.textContent =
                batchAvailable;

            previewDamaged.textContent =
                quantity;

            previewAfter.textContent =
                Math.max(
                    stock - quantity,
                    0
                );

            previewBatchAfter.textContent =
                Math.max(
                    batchAvailable - quantity,
                    0
                );

            quantityWarning.style.display =
                quantity > 0
                    ? "block"
                    : "none";

            submitButton.disabled = true;

            return;
        }


        const productAfter =
            stock - quantity;

        const batchAfter =
            batchAvailable - quantity;


        previewBefore.textContent =
            stock;

        previewBatchBefore.textContent =
            batchAvailable;

        previewDamaged.textContent =
            quantity;

        previewAfter.textContent =
            productAfter >= 0
                ? productAfter
                : 0;

        previewBatchAfter.textContent =
            batchAfter >= 0
                ? batchAfter
                : 0;


        if (quantity > 0) {

            preview.style.display =
                "block";

        } else {

            preview.style.display =
                "none";

        }


        if (
            quantity > batchAvailable ||
            quantity > stock
        ) {

            quantityWarning.style.display =
                "block";

            submitButton.disabled =
                true;

        } else {

            quantityWarning.style.display =
                "none";

            submitButton.disabled =
                false;

        }

    }


    /*
    |--------------------------------------------------------------------------
    | EVENTS
    |--------------------------------------------------------------------------
    */

    productSelect.addEventListener(
        "change",
        function () {

            const selected =
                productSelect.options[
                    productSelect.selectedIndex
                ];

            if (productSelect.value) {

                const stock =
                    parseFloat(
                        selected.dataset.stock
                    ) || 0;

                currentStock.textContent =
                    stock;

                stockUnit.textContent =
                    " " +
                    (
                        selected.dataset.unit || ""
                    );

                stockInfo.style.display =
                    "block";

            } else {

                stockInfo.style.display =
                    "none";
            }

            loadBatches();
        }
    );


    batchSelect.addEventListener(
        "change",
        updateBatchInfo
    );


    quantityInput.addEventListener(
        "input",
        updatePreview
    );


    /*
    |--------------------------------------------------------------------------
    | INITIAL STATE
    |--------------------------------------------------------------------------
    */

    submitButton.disabled = false;

</script>

</body>

</html>
```

Now save the file and test it with **one product that has at least one batch with quantity greater than zero**.

Test this sequence:

1. Select the product.
2. Select its batch.
3. Enter a damaged quantity smaller than the batch quantity.
4. Select a damage reason.
5. Submit.
6. Confirm the success reference starts with `DMG-`.
7. Check that both `products.current_stock` **and** `product_expiry.quantity` decreased by exactly the damaged quantity.
8. Check `stock_movements` and confirm `movement_type = DAMAGED` and the correct `batch_id`.

**Don't move to the next module yet.** Test this one first and tell me `DONE` (or paste the error if something happens).
