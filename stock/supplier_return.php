```php
<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";

$isAdmin = ($_SESSION["role"] ?? "") === "admin";

if (!$isAdmin) {
    die("Access denied. Only administrators can record supplier returns.");
}

$message = "";
$error = "";

/*
|--------------------------------------------------------------------------
| PROCESS SUPPLIER RETURN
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

        $error = "Return quantity must be greater than zero.";

    } elseif ($reason === "") {

        $error = "Please select a return reason.";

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

            $batch_quantity = (float)$batch["quantity"];
            $batch_status   = $batch["status"];

            /*
            |--------------------------------------------------------------------------
            | VALIDATE BATCH
            |--------------------------------------------------------------------------
            */

            if ($batch_status === "DEPLETED" || $batch_quantity <= 0) {

                throw new Exception(
                    "The selected batch has no available stock."
                );
            }

            /*
            |--------------------------------------------------------------------------
            | VALIDATE PRODUCT STOCK
            |--------------------------------------------------------------------------
            */

            if ($quantity > $stock_before) {

                throw new Exception(
                    "Cannot return more goods to the supplier than the available product stock."
                );
            }

            /*
            |--------------------------------------------------------------------------
            | VALIDATE BATCH STOCK
            |--------------------------------------------------------------------------
            */

            if ($quantity > $batch_quantity) {

                throw new Exception(
                    "Cannot return more goods than the available quantity in the selected batch."
                );
            }

            /*
            |--------------------------------------------------------------------------
            | CALCULATE NEW STOCK
            |--------------------------------------------------------------------------
            */

            $stock_after =
                round($stock_before - $quantity, 2);

            $batch_after =
                round($batch_quantity - $quantity, 2);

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
            | RECORD SUPPLIER RETURN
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
                VALUES
                (
                    ?,
                    ?,
                    'SUPPLIER_RETURN',
                    ?,
                    ?,
                    ?,
                    ?,
                    ?,
                    ?
                )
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
                "SRET-" .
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
            | COMMIT
            |--------------------------------------------------------------------------
            */

            $pdo->commit();

            $message =
                "Supplier return recorded successfully. "
                . $quantity
                . " "
                . $product["unit"]
                . " from batch "
                . $batch["batch_number"]
                . " returned to supplier. "
                . "Reference: "
                . $reference_number;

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
| We load batches with remaining quantity.
| Both ACTIVE and EXPIRED batches may be returned to suppliers.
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
    ORDER BY
        product_id ASC,
        expiry_date ASC,
        batch_number ASC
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

    <title>Supplier Returns</title>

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

        .info {
            background: #fff3cd;
            color: #856404;
            padding: 14px;
            border-radius: 6px;
            margin-bottom: 20px;
            line-height: 1.6;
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

        .stock-info,
        .batch-info {
            background: #f1f3f5;
            padding: 15px;
            border-radius: 6px;
            margin-bottom: 20px;
            display: none;
            line-height: 1.7;
        }

        .stock-info strong,
        .batch-info strong {
            font-size: 18px;
        }

        .preview {
            background: #e8f4fd;
            padding: 15px;
            border-radius: 6px;
            margin-bottom: 20px;
            display: none;
            line-height: 1.8;
        }

        .warning {
            color: #dc3545;
            font-weight: bold;
            margin-top: 8px;
            display: none;
        }

        .submit-button {
            width: 100%;
            padding: 14px;
            border: none;
            border-radius: 6px;
            background: #fd7e14;
            color: white;
            font-size: 16px;
            font-weight: bold;
            cursor: pointer;
        }

        .submit-button:hover {
            background: #e96b02;
        }

        .submit-button:disabled {
            background: #999;
            cursor: not-allowed;
        }

    </style>

</head>

<body>

<div class="container">

    <div class="header">

        <h1>Supplier Returns</h1>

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

        <div class="info">

            <strong>Important:</strong>

            <br>

            Supplier returns remove goods from your available inventory.

            <br>

            Select the exact batch being returned.

            <br>

            The returned quantity cannot exceed either the product stock
            or the selected batch quantity.

        </div>


        <form
            method="POST"
            id="supplierReturnForm"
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

                <strong id="currentStock">
                    0
                </strong>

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

            </div>


            <!-- BATCH INFO -->

            <div
                class="batch-info"
                id="batchInfo"
            >

                Batch Number:

                <strong id="batchNumber">
                    -
                </strong>

                <br>

                Batch Quantity:

                <strong id="batchQuantity">
                    0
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


            <!-- QUANTITY -->

            <div class="form-group">

                <label for="quantity">
                    Return Quantity
                </label>

                <input
                    type="number"
                    name="quantity"
                    id="quantity"
                    min="0.01"
                    step="0.01"
                    required
                    disabled
                >

                <div
                    class="warning"
                    id="quantityWarning"
                >
                    Return quantity cannot exceed available stock.
                </div>

            </div>


            <!-- PREVIEW -->

            <div
                class="preview"
                id="preview"
            >

                <strong>
                    Stock Preview
                </strong>

                <br>

                Product Stock Before:

                <strong id="previewBefore">
                    0
                </strong>

                <br>

                Supplier Return:

                <strong id="previewReturn">
                    0
                </strong>

                <br>

                Product Stock After:

                <strong id="previewAfter">
                    0
                </strong>

                <br>

                Batch Stock Before:

                <strong id="previewBatchBefore">
                    0
                </strong>

                <br>

                Batch Stock After:

                <strong id="previewBatchAfter">
                    0
                </strong>

            </div>


            <!-- REASON -->

            <div class="form-group">

                <label for="reason">
                    Return Reason
                </label>

                <select
                    name="reason"
                    id="reason"
                    required
                >

                    <option value="">
                        -- Select Reason --
                    </option>

                    <option value="Defective Product">
                        Defective Product
                    </option>

                    <option value="Wrong Product Supplied">
                        Wrong Product Supplied
                    </option>

                    <option value="Excess Stock">
                        Excess Stock
                    </option>

                    <option value="Product Not as Ordered">
                        Product Not as Ordered
                    </option>

                    <option value="Quality Issue">
                        Quality Issue
                    </option>

                    <option value="Damaged on Delivery">
                        Damaged on Delivery
                    </option>

                    <option value="Recall">
                        Recall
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


            <!-- SUBMIT -->

            <button
                type="submit"
                class="submit-button"
                id="submitButton"
                disabled
            >
                Record Supplier Return
            </button>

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
        <?= json_encode($products, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

    const batches =
        <?= json_encode($batches, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;


    /*
    |--------------------------------------------------------------------------
    | ELEMENTS
    |--------------------------------------------------------------------------
    */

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

    const previewReturn =
        document.getElementById("previewReturn");

    const previewAfter =
        document.getElementById("previewAfter");

    const previewBatchBefore =
        document.getElementById("previewBatchBefore");

    const previewBatchAfter =
        document.getElementById("previewBatchAfter");

    const quantityWarning =
        document.getElementById("quantityWarning");

    const submitButton =
        document.getElementById("submitButton");


    /*
    |--------------------------------------------------------------------------
    | LOAD BATCHES FOR SELECTED PRODUCT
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

            resetBatchDisplay();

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
                    parseInt(batch.product_id) === productId &&
                    parseFloat(batch.quantity) > 0 &&
                    (
                        batch.status === "ACTIVE" ||
                        batch.status === "EXPIRED"
                    )
                );

            });


        productBatches.forEach(function(batch) {

            const option =
                document.createElement("option");

            option.value = batch.id;

            let text =
                batch.batch_number +
                " - Qty: " +
                parseFloat(batch.quantity);

            if (batch.expiry_date) {

                text +=
                    " - Exp: " +
                    batch.expiry_date;
            }

            if (batch.status) {

                text +=
                    " - " +
                    batch.status;
            }

            option.textContent = text;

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


        batchSelect.disabled =
            productBatches.length === 0;


        if (productBatches.length === 0) {

            batchSelect.innerHTML = "";

            const option =
                document.createElement("option");

            option.value = "";

            option.textContent =
                "-- No Available Batches --";

            batchSelect.appendChild(option);

            resetBatchDisplay();
        }

    }


    /*
    |--------------------------------------------------------------------------
    | RESET BATCH DISPLAY
    |--------------------------------------------------------------------------
    */

    function resetBatchDisplay() {

        batchInfo.style.display = "none";

        quantityInput.disabled = true;

        quantityInput.value = "";

        preview.style.display = "none";

        submitButton.disabled = true;

        quantityWarning.style.display = "none";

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

            resetBatchDisplay();

            return;
        }


        const productOption =
            productSelect.options[
                productSelect.selectedIndex
            ];


        const unit =
            productOption.dataset.unit || "";


        const qty =
            parseFloat(selected.dataset.quantity) || 0;


        batchNumber.textContent =
            selected.dataset.batchNumber || "-";

        batchQuantity.textContent =
            qty;

        batchUnit.textContent =
            " " + unit;

        batchExpiry.textContent =
            selected.dataset.expiry || "No expiry date";

        batchStatus.textContent =
            selected.dataset.status || "-";

        batchInfo.style.display =
            "block";

        quantityInput.disabled =
            false;

        quantityInput.max =
            qty;

        updatePreview();

    }


    /*
    |--------------------------------------------------------------------------
    | UPDATE PREVIEW
    |--------------------------------------------------------------------------
    */

    function updatePreview() {

        const selectedProduct =
            productSelect.options[
                productSelect.selectedIndex
            ];

        const selectedBatch =
            batchSelect.options[
                batchSelect.selectedIndex
            ];


        if (
            !productSelect.value ||
            !batchSelect.value
        ) {

            preview.style.display = "none";

            submitButton.disabled = true;

            return;
        }


        const stock =
            parseFloat(
                selectedProduct.dataset.stock
            ) || 0;


        const batchStock =
            parseFloat(
                selectedBatch.dataset.quantity
            ) || 0;


        const quantity =
            parseFloat(
                quantityInput.value
            ) || 0;


        const productAfter =
            stock - quantity;

        const batchAfter =
            batchStock - quantity;


        previewBefore.textContent =
            stock;

        previewReturn.textContent =
            quantity;

        previewAfter.textContent =
            productAfter >= 0
                ? productAfter
                : 0;

        previewBatchBefore.textContent =
            batchStock;

        previewBatchAfter.textContent =
            batchAfter >= 0
                ? batchAfter
                : 0;


        preview.style.display =
            quantity > 0
                ? "block"
                : "none";


        if (
            quantity <= 0 ||
            quantity > stock ||
            quantity > batchStock
        ) {

            quantityWarning.style.display =
                quantity > stock
                    ? "block"
                    : quantity > batchStock
                        ? "block"
                        : "none";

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
    | PRODUCT CHANGE
    |--------------------------------------------------------------------------
    */

    productSelect.addEventListener(
        "change",
        function() {

            const selected =
                productSelect.options[
                    productSelect.selectedIndex
                ];


            if (!productSelect.value) {

                stockInfo.style.display =
                    "none";

                resetBatchDisplay();

                return;
            }


            const stock =
                parseFloat(
                    selected.dataset.stock
                ) || 0;


            const unit =
                selected.dataset.unit || "";


            currentStock.textContent =
                stock;

            stockUnit.textContent =
                " " + unit;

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
    | QUANTITY CHANGE
    |--------------------------------------------------------------------------
    */

    quantityInput.addEventListener(
        "input",
        updatePreview
    );

</script>

</body>

</html>
```
