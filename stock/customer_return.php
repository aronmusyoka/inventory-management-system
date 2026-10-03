```php
<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";

$isAdmin = ($_SESSION["role"] ?? "") === "admin";

if (!$isAdmin) {
    die("Access denied. Only administrators can record customer returns.");
}

$message = "";
$error = "";

/*
|--------------------------------------------------------------------------
| PROCESS CUSTOMER RETURN
|--------------------------------------------------------------------------
*/

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $product_id = (int)($_POST["product_id"] ?? 0);
    $batch_id   = (int)($_POST["batch_id"] ?? 0);
    $quantity   = (float)($_POST["quantity"] ?? 0);
    $condition  = trim($_POST["condition"] ?? "");
    $reason     = trim($_POST["reason"] ?? "");
    $notes      = trim($_POST["notes"] ?? "");

    if ($product_id <= 0) {

        $error = "Please select a product.";

    } elseif ($quantity <= 0) {

        $error = "Returned quantity must be greater than zero.";

    } elseif (!in_array($condition, ["GOOD", "DAMAGED"], true)) {

        $error = "Please select the condition of the returned goods.";

    } elseif ($condition === "GOOD" && $batch_id <= 0) {

        $error = "Please select the batch for the returned goods.";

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
            | GOOD / USABLE RETURN
            |--------------------------------------------------------------------------
            |
            | Good returns are added to both:
            |
            | 1. products.current_stock
            | 2. product_expiry.quantity
            |
            */

            if ($condition === "GOOD") {

                /*
                |--------------------------------------------------------------------------
                | LOCK SELECTED BATCH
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

                /*
                |--------------------------------------------------------------------------
                | CHECK BATCH
                |--------------------------------------------------------------------------
                */

                if ($batch["status"] === "DEPLETED") {

                    /*
                    | A previously depleted batch can technically receive stock again.
                    | We therefore allow it and reactivate it below.
                    |
                    */
                }

                /*
                |--------------------------------------------------------------------------
                | PREVENT RETURN INTO AN EXPIRED BATCH
                |--------------------------------------------------------------------------
                |
                | If the batch has already expired, returned usable goods should
                | not be added to that expired batch.
                |
                */

                if (
                    !empty($batch["expiry_date"]) &&
                    $batch["expiry_date"] < date("Y-m-d")
                ) {

                    throw new Exception(
                        "Cannot add a good customer return to an expired batch. Please select a valid active batch."
                    );
                }

                $batch_before = (float)$batch["quantity"];

                $batch_after = $batch_before + $quantity;

                $stock_after = $stock_before + $quantity;

                /*
                |--------------------------------------------------------------------------
                | DETERMINE BATCH STATUS
                |--------------------------------------------------------------------------
                */

                if ($batch_after > 0) {

                    $batch_status = "ACTIVE";

                } else {

                    $batch_status = "DEPLETED";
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
                    $batch_status,
                    $batch_id
                ]);

                /*
                |--------------------------------------------------------------------------
                | RECORD CUSTOMER RETURN
                |--------------------------------------------------------------------------
                */

                $movement_reason =
                    $reason . " - Condition: Good/Usable";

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
                    VALUES (?, ?, 'CUSTOMER_RETURN', ?, ?, ?, ?, ?, ?)
                ");

                $movement->execute([
                    $product_id,
                    $batch_id,
                    $quantity,
                    $stock_before,
                    $stock_after,
                    $movement_reason,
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
                    "RET-" .
                    date("Ymd") .
                    "-" .
                    str_pad($movement_id, 6, "0", STR_PAD_LEFT);

                $reference = $pdo->prepare("
                    UPDATE stock_movements
                    SET reference_number = ?
                    WHERE id = ?
                ");

                $reference->execute([
                    $reference_number,
                    $movement_id
                ]);

                $pdo->commit();

                $message =
                    "Good customer return recorded successfully. "
                    . $quantity
                    . " "
                    . $product["unit"]
                    . " added back to product and batch stock. "
                    . "Reference: "
                    . $reference_number;

            /*
            |--------------------------------------------------------------------------
            | DAMAGED RETURN
            |--------------------------------------------------------------------------
            |
            | Damaged customer returns are NOT added to usable stock.
            |
            | We still record the movement for audit purposes.
            |
            */

            } else {

                $stock_after = $stock_before;

                $movement_reason =
                    $reason . " - Condition: Damaged/Not Usable";

                $movement_notes =
                    "Returned goods were damaged and were not added to usable stock."
                    . ($notes !== "" ? " " . $notes : "");

                /*
                |--------------------------------------------------------------------------
                | RECORD DAMAGED CUSTOMER RETURN
                |--------------------------------------------------------------------------
                |
                | batch_id is NULL because damaged returned goods are not entering
                | the usable inventory batch.
                |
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
                    VALUES (?, NULL, 'CUSTOMER_RETURN', ?, ?, ?, ?, ?, ?)
                ");

                $movement->execute([
                    $product_id,
                    $quantity,
                    $stock_before,
                    $stock_after,
                    $movement_reason,
                    $movement_notes,
                    $_SESSION["user_id"]
                ]);

                /*
                |--------------------------------------------------------------------------
                | GENERATE REFERENCE NUMBER
                |--------------------------------------------------------------------------
                */

                $movement_id = $pdo->lastInsertId();

                $reference_number =
                    "RET-" .
                    date("Ymd") .
                    "-" .
                    str_pad($movement_id, 6, "0", STR_PAD_LEFT);

                $reference = $pdo->prepare("
                    UPDATE stock_movements
                    SET reference_number = ?
                    WHERE id = ?
                ");

                $reference->execute([
                    $reference_number,
                    $movement_id
                ]);

                $pdo->commit();

                $message =
                    "Damaged customer return recorded successfully. "
                    . "No usable stock was added. "
                    . "Reference: "
                    . $reference_number;
            }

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
| LOAD AVAILABLE BATCHES
|--------------------------------------------------------------------------
|
| Batches with quantity > 0 are loaded.
| Active batches are intended for good returns.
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
    ORDER BY product_id ASC, expiry_date ASC, id ASC
");

$batches = $batchStmt->fetchAll(PDO::FETCH_ASSOC);

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Customer Returns</title>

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

        .info {
            background: #e8f4fd;
            color: #155724;
            padding: 14px;
            border-radius: 6px;
            margin-bottom: 20px;
            line-height: 1.6;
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
            background: #eef5ff;
            padding: 15px;
            border-radius: 6px;
            margin-bottom: 20px;
            display: none;
            line-height: 1.8;
        }

        .batch-info strong {
            font-size: 17px;
        }

        .preview {
            background: #e8f4fd;
            padding: 15px;
            border-radius: 6px;
            margin-bottom: 20px;
            display: none;
            line-height: 1.8;
        }

        .submit-button {
            width: 100%;
            padding: 14px;
            border: none;
            border-radius: 6px;
            background: #198754;
            color: white;
            font-size: 16px;
            font-weight: bold;
            cursor: pointer;
        }

        .submit-button:hover {
            background: #157347;
        }

        .condition-note {
            margin-top: 8px;
            font-size: 14px;
            color: #666;
        }

        .warning {
            color: #dc3545;
            font-weight: bold;
            margin-top: 8px;
            display: none;
        }

    </style>

</head>

<body>

<div class="container">

    <div class="header">

        <h1>Customer Returns</h1>

        <a href="index.php" class="back-button">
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

            <strong>Return Stock Rule:</strong>

            <br>

            Good / Usable returns are added to the selected active batch
            and increase current product stock.

            <br>

            Damaged returns are recorded for audit purposes but are NOT
            added to usable product or batch stock.

        </div>


        <form method="POST" id="returnForm">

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


            <div class="stock-info" id="stockInfo">

                Current Product Stock:
                <strong id="currentStock">0</strong>

                <span id="stockUnit"></span>

            </div>


            <div class="form-group">

                <label for="condition">
                    Condition of Returned Goods
                </label>

                <select
                    name="condition"
                    id="condition"
                    required
                >

                    <option value="">
                        -- Select Condition --
                    </option>

                    <option value="GOOD">
                        Good / Usable
                    </option>

                    <option value="DAMAGED">
                        Damaged / Not Usable
                    </option>

                </select>

                <div class="condition-note">
                    Good returns require a valid active batch.
                    Damaged returns are not added to usable stock.
                </div>

            </div>


            <div
                class="form-group"
                id="batchGroup"
                style="display:none;"
            >

                <label for="batch_id">
                    Batch
                </label>

                <select
                    name="batch_id"
                    id="batch_id"
                    disabled
                >

                    <option value="">
                        -- Select Product First --
                    </option>

                </select>

            </div>


            <div
                class="batch-info"
                id="batchInfo"
            >

                Batch Number:
                <strong id="batchNumber">-</strong>

                <br>

                Current Batch Quantity:
                <strong id="batchQuantity">0</strong>

                <span id="batchUnit"></span>

                <br>

                Expiry Date:
                <strong id="batchExpiry">-</strong>

                <br>

                Status:
                <strong id="batchStatus">-</strong>

            </div>


            <div class="form-group">

                <label for="quantity">
                    Returned Quantity
                </label>

                <input
                    type="number"
                    name="quantity"
                    id="quantity"
                    min="0.01"
                    step="0.01"
                    required
                >

            </div>


            <div
                class="warning"
                id="batchWarning"
            >
                Please select a valid active batch for a good return.
            </div>


            <div class="preview" id="preview">

                <strong>Stock Preview</strong>

                <br>

                Product Stock Before:
                <strong id="previewBefore">0</strong>

                <br>

                Returned Quantity:
                <strong id="previewQuantity">0</strong>

                <br>

                Product Stock After:
                <strong id="previewAfter">0</strong>

                <br>

                Batch Stock Before:
                <strong id="previewBatchBefore">0</strong>

                <br>

                Batch Stock After:
                <strong id="previewBatchAfter">0</strong>

                <br>

                Stock Effect:
                <strong id="previewEffect">-</strong>

            </div>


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

                    <option value="Customer Changed Mind">
                        Customer Changed Mind
                    </option>

                    <option value="Wrong Product Supplied">
                        Wrong Product Supplied
                    </option>

                    <option value="Product Defective">
                        Product Defective
                    </option>

                    <option value="Product Not as Expected">
                        Product Not as Expected
                    </option>

                    <option value="Incorrect Quantity Supplied">
                        Incorrect Quantity Supplied
                    </option>

                    <option value="Customer Complaint">
                        Customer Complaint
                    </option>

                    <option value="Other">
                        Other
                    </option>

                </select>

            </div>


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
                Record Customer Return
            </button>

        </form>

    </div>

</div>


<script>

    const productSelect =
        document.getElementById("product_id");

    const conditionSelect =
        document.getElementById("condition");

    const batchGroup =
        document.getElementById("batchGroup");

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

    const previewQuantity =
        document.getElementById("previewQuantity");

    const previewAfter =
        document.getElementById("previewAfter");

    const previewBatchBefore =
        document.getElementById("previewBatchBefore");

    const previewBatchAfter =
        document.getElementById("previewBatchAfter");

    const previewEffect =
        document.getElementById("previewEffect");

    const batchWarning =
        document.getElementById("batchWarning");

    const submitButton =
        document.getElementById("submitButton");


    /*
    |--------------------------------------------------------------------------
    | BATCH DATA
    |--------------------------------------------------------------------------
    */

    const batches =
        <?= json_encode($batches) ?>;


    /*
    |--------------------------------------------------------------------------
    | PRODUCT CHANGE
    |--------------------------------------------------------------------------
    */

    productSelect.addEventListener("change", function () {

        const selected =
            productSelect.options[
                productSelect.selectedIndex
            ];

        const stock =
            parseFloat(selected.dataset.stock) || 0;

        const unit =
            selected.dataset.unit || "";


        if (!productSelect.value) {

            stockInfo.style.display = "none";

            batchGroup.style.display = "none";

            batchInfo.style.display = "none";

            batchSelect.disabled = true;

            batchSelect.innerHTML = `
                <option value="">
                    -- Select Product First --
                </option>
            `;

            updatePreview();

            return;
        }


        /*
        |--------------------------------------------------------------------------
        | PRODUCT STOCK
        |--------------------------------------------------------------------------
        */

        currentStock.textContent =
            formatNumber(stock);

        stockUnit.textContent =
            " " + unit;

        stockInfo.style.display = "block";


        /*
        |--------------------------------------------------------------------------
        | LOAD BATCHES
        |--------------------------------------------------------------------------
        */

        loadBatches();

        updatePreview();

    });


    /*
    |--------------------------------------------------------------------------
    | CONDITION CHANGE
    |--------------------------------------------------------------------------
    */

    conditionSelect.addEventListener("change", function () {

        const condition =
            conditionSelect.value;


        if (condition === "GOOD") {

            batchGroup.style.display = "block";

            batchSelect.disabled =
                !productSelect.value;

            batchWarning.style.display =
                "none";

        } else if (condition === "DAMAGED") {

            batchGroup.style.display = "none";

            batchInfo.style.display = "none";

            batchSelect.value = "";

            batchWarning.style.display =
                "none";

        } else {

            batchGroup.style.display = "none";

            batchInfo.style.display = "none";

            batchWarning.style.display =
                "none";
        }


        updatePreview();

    });


    /*
    |--------------------------------------------------------------------------
    | LOAD BATCHES
    |--------------------------------------------------------------------------
    */

    function loadBatches() {

        batchSelect.innerHTML = `
            <option value="">
                -- Select Batch --
            </option>
        `;


        const productBatches =
            batches.filter(function (batch) {

                return String(batch.product_id) ===
                    String(productSelect.value);

            });


        /*
        |--------------------------------------------------------------------------
        | ONLY ACTIVE, NON-EXPIRED BATCHES FOR GOOD RETURNS
        |--------------------------------------------------------------------------
        */

        const usableBatches =
            productBatches.filter(function (batch) {

                if (batch.status !== "ACTIVE") {
                    return false;
                }

                if (
                    batch.expiry_date &&
                    batch.expiry_date < getToday()
                ) {
                    return false;
                }

                return parseFloat(batch.quantity) > 0;

            });


        if (usableBatches.length === 0) {

            batchSelect.innerHTML = `
                <option value="">
                    -- No Active Batches Available --
                </option>
            `;

            batchSelect.disabled = true;

            return;
        }


        usableBatches.forEach(function (batch) {

            const option =
                document.createElement("option");

            option.value =
                batch.id;

            option.textContent =
                batch.batch_number +
                " | Qty: " +
                formatNumber(batch.quantity) +
                " | Expiry: " +
                (
                    batch.expiry_date
                        ? batch.expiry_date
                        : "No expiry"
                );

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


        batchSelect.disabled = false;

    }


    /*
    |--------------------------------------------------------------------------
    | BATCH CHANGE
    |--------------------------------------------------------------------------
    */

    batchSelect.addEventListener("change", function () {

        const selected =
            batchSelect.options[
                batchSelect.selectedIndex
            ];


        if (!batchSelect.value) {

            batchInfo.style.display = "none";

            updatePreview();

            return;
        }


        const quantity =
            parseFloat(selected.dataset.quantity) || 0;

        const number =
            selected.dataset.batchNumber || "";

        const expiry =
            selected.dataset.expiry || "";

        const status =
            selected.dataset.status || "";


        batchNumber.textContent =
            number;

        batchQuantity.textContent =
            formatNumber(quantity);

        batchUnit.textContent =
            stockUnit.textContent;

        batchExpiry.textContent =
            expiry || "No expiry";

        batchStatus.textContent =
            status;

        batchInfo.style.display =
            "block";


        /*
        |--------------------------------------------------------------------------
        | SET MAXIMUM RETURN QUANTITY
        |--------------------------------------------------------------------------
        */

        quantityInput.max =
            quantity;


        updatePreview();

    });


    /*
    |--------------------------------------------------------------------------
    | QUANTITY CHANGE
    |--------------------------------------------------------------------------
    */

    quantityInput.addEventListener(
        "input",
        updatePreview
    );


    /*
    |--------------------------------------------------------------------------
    | UPDATE PREVIEW
    |--------------------------------------------------------------------------
    */

    function updatePreview() {

        if (!productSelect.value) {

            preview.style.display =
                "none";

            return;
        }


        const productOption =
            productSelect.options[
                productSelect.selectedIndex
            ];


        const stock =
            parseFloat(productOption.dataset.stock) || 0;

        const quantity =
            parseFloat(quantityInput.value) || 0;

        const condition =
            conditionSelect.value;


        previewBefore.textContent =
            formatNumber(stock);

        previewQuantity.textContent =
            formatNumber(quantity);


        /*
        |--------------------------------------------------------------------------
        | GOOD RETURN
        |--------------------------------------------------------------------------
        */

        if (condition === "GOOD") {

            const batchOption =
                batchSelect.options[
                    batchSelect.selectedIndex
                ];

            const batchStock =
                batchOption &&
                batchSelect.value
                    ? parseFloat(
                        batchOption.dataset.quantity
                    ) || 0
                    : 0;


            const productAfter =
                stock + quantity;

            const batchAfter =
                batchStock + quantity;


            previewAfter.textContent =
                formatNumber(productAfter);

            previewBatchBefore.textContent =
                formatNumber(batchStock);

            previewBatchAfter.textContent =
                formatNumber(batchAfter);

            previewEffect.textContent =
                "Product and batch stock increase by " +
                formatNumber(quantity);


            if (
                quantity > 0 &&
                batchSelect.value
            ) {

                preview.style.display =
                    "block";

            } else {

                preview.style.display =
                    "none";
            }


        /*
        |--------------------------------------------------------------------------
        | DAMAGED RETURN
        |--------------------------------------------------------------------------
        */

        } else if (condition === "DAMAGED") {

            previewAfter.textContent =
                formatNumber(stock);

            previewBatchBefore.textContent =
                "N/A";

            previewBatchAfter.textContent =
                "N/A";

            previewEffect.textContent =
                "No increase to usable stock";


            if (quantity > 0) {

                preview.style.display =
                    "block";

            } else {

                preview.style.display =
                    "none";
            }


        } else {

            preview.style.display =
                "none";
        }

    }


    /*
    |--------------------------------------------------------------------------
    | FORM SUBMISSION VALIDATION
    |--------------------------------------------------------------------------
    */

    document
        .getElementById("returnForm")
        .addEventListener("submit", function (event) {

            const condition =
                conditionSelect.value;

            const quantity =
                parseFloat(quantityInput.value) || 0;


            if (!productSelect.value) {

                event.preventDefault();

                alert("Please select a product.");

                return;
            }


            if (quantity <= 0) {

                event.preventDefault();

                alert("Returned quantity must be greater than zero.");

                return;
            }


            if (!condition) {

                event.preventDefault();

                alert(
                    "Please select the condition of the returned goods."
                );

                return;
            }


            /*
            |--------------------------------------------------------------------------
            | GOOD RETURN VALIDATION
            |--------------------------------------------------------------------------
            */

            if (condition === "GOOD") {

                if (!batchSelect.value) {

                    event.preventDefault();

                    alert(
                        "Please select the batch for the returned goods."
                    );

                    return;
                }


                const selected =
                    batchSelect.options[
                        batchSelect.selectedIndex
                    ];

                const batchStock =
                    parseFloat(
                        selected.dataset.quantity
                    ) || 0;


                /*
                | A return can increase batch stock, so there is
                | intentionally NO maximum quantity check here.
                |
                */

                if (
                    selected.dataset.status !==
                    "ACTIVE"
                ) {

                    event.preventDefault();

                    alert(
                        "The selected batch is not active."
                    );

                    return;
                }


                if (
                    selected.dataset.expiry &&
                    selected.dataset.expiry < getToday()
                ) {

                    event.preventDefault();

                    alert(
                        "The selected batch has expired."
                    );

                    return;
                }
            }

        });


    /*
    |--------------------------------------------------------------------------
    | TODAY
    |--------------------------------------------------------------------------
    */

    function getToday() {

        const now =
            new Date();

        const year =
            now.getFullYear();

        const month =
            String(
                now.getMonth() + 1
            ).padStart(2, "0");

        const day =
            String(
                now.getDate()
            ).padStart(2, "0");


        return (
            year +
            "-" +
            month +
            "-" +
            day
        );
    }


    /*
    |--------------------------------------------------------------------------
    | NUMBER FORMAT
    |--------------------------------------------------------------------------
    */

    function formatNumber(value) {

        const number =
            parseFloat(value) || 0;

        return Number.isInteger(number)
            ? String(number)
            : number.toFixed(2);
    }

</script>

</body>

</html>
```
