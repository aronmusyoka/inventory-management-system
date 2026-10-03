```php
<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";

$conn = new mysqli($host, $username, $password, $db_name);

if ($conn->connect_error) {
    die("Database connection failed: " . $conn->connect_error);
}

$conn->set_charset("utf8mb4");

$isAdmin = ($_SESSION["role"] ?? "") === "admin";

if (!$isAdmin) {
    die("Access denied. Administrator privileges required.");
}

$message = "";
$error = "";

$selected_product_id = (int)($_POST["product_id"] ?? 0);
$selected_batch_id = (int)($_POST["batch_id"] ?? 0);


/*
|--------------------------------------------------------------------------
| Handle Stock Count
|--------------------------------------------------------------------------
*/

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $product_id = (int)($_POST["product_id"] ?? 0);
    $batch_id = (int)($_POST["batch_id"] ?? 0);

    $physical_quantity_raw = $_POST["physical_quantity"] ?? "";

    $notes = trim($_POST["notes"] ?? "");


    /*
    |--------------------------------------------------------------------------
    | Validate Input
    |--------------------------------------------------------------------------
    */

    if ($product_id <= 0) {

        $error = "Please select a product.";

    } elseif ($batch_id <= 0) {

        $error = "Please select a batch.";

    } elseif (
        $physical_quantity_raw === "" ||
        !is_numeric($physical_quantity_raw)
    ) {

        $error = "Please enter the physical quantity.";

    } else {

        $physical_quantity = (float)$physical_quantity_raw;


        if ($physical_quantity < 0) {

            $error = "Physical quantity cannot be negative.";

        } else {

            try {

                $conn->begin_transaction();


                /*
                |--------------------------------------------------------------------------
                | Lock Product
                |--------------------------------------------------------------------------
                */

                $stmt = $conn->prepare("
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

                if (!$stmt) {
                    throw new Exception("Failed to prepare product query.");
                }

                $stmt->bind_param(
                    "i",
                    $product_id
                );

                $stmt->execute();

                $result = $stmt->get_result();

                $product = $result->fetch_assoc();

                $stmt->close();


                if (!$product) {
                    throw new Exception("Product not found.");
                }


                /*
                |--------------------------------------------------------------------------
                | Lock Batch
                |--------------------------------------------------------------------------
                */

                $stmt = $conn->prepare("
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

                if (!$stmt) {
                    throw new Exception("Failed to prepare batch query.");
                }

                $stmt->bind_param(
                    "ii",
                    $batch_id,
                    $product_id
                );

                $stmt->execute();

                $result = $stmt->get_result();

                $batch = $result->fetch_assoc();

                $stmt->close();


                if (!$batch) {
                    throw new Exception(
                        "Selected batch was not found for this product."
                    );
                }


                /*
                |--------------------------------------------------------------------------
                | Validate Batch
                |--------------------------------------------------------------------------
                */

                $batch_quantity = (float)$batch["quantity"];

                $batch_status = strtoupper(
                    trim($batch["status"] ?? "")
                );


                if ($batch_quantity < 0) {

                    throw new Exception(
                        "Invalid batch quantity."
                    );
                }


                /*
                |--------------------------------------------------------------------------
                | System Quantity
                |--------------------------------------------------------------------------
                */

                $system_quantity = $batch_quantity;


                /*
                |--------------------------------------------------------------------------
                | Calculate Difference
                |--------------------------------------------------------------------------
                */

                $difference =
                    $physical_quantity -
                    $system_quantity;


                /*
                |--------------------------------------------------------------------------
                | Generate Count Number
                |--------------------------------------------------------------------------
                */

                $count_number =
                    "CNT-" .
                    date("Ymd") .
                    "-" .
                    strtoupper(
                        substr(
                            bin2hex(random_bytes(3)),
                            0,
                            6
                        )
                    );


                /*
                |--------------------------------------------------------------------------
                | Create Stock Count Header
                |--------------------------------------------------------------------------
                */

                $count_date = date("Y-m-d");

                $status = "COMPLETED";

                $user_id =
                    (int)$_SESSION["user_id"];

                $stmt = $conn->prepare("
                    INSERT INTO stock_counts
                    (
                        count_number,
                        count_date,
                        status,
                        notes,
                        created_by,
                        completed_at
                    )
                    VALUES (?, ?, ?, ?, ?, NOW())
                ");

                if (!$stmt) {
                    throw new Exception(
                        "Failed to prepare stock count header."
                    );
                }

                $stmt->bind_param(
                    "ssssi",
                    $count_number,
                    $count_date,
                    $status,
                    $notes,
                    $user_id
                );

                if (!$stmt->execute()) {

                    throw new Exception(
                        "Failed to create stock count."
                    );
                }

                $stock_count_id =
                    $conn->insert_id;

                $stmt->close();


                /*
                |--------------------------------------------------------------------------
                | Create Stock Count Item
                |--------------------------------------------------------------------------
                */

                $stmt = $conn->prepare("
                    INSERT INTO stock_count_items
                    (
                        stock_count_id,
                        product_id,
                        batch_id,
                        system_quantity,
                        counted_quantity,
                        difference,
                        notes
                    )
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                ");

                if (!$stmt) {
                    throw new Exception(
                        "Failed to prepare stock count item."
                    );
                }

                $stmt->bind_param(
                    "iiiddds",
                    $stock_count_id,
                    $product_id,
                    $batch_id,
                    $system_quantity,
                    $physical_quantity,
                    $difference,
                    $notes
                );

                if (!$stmt->execute()) {

                    throw new Exception(
                        "Failed to save stock count item."
                    );
                }

                $stmt->close();


                /*
                |--------------------------------------------------------------------------
                | Record Stock History
                |
                | IMPORTANT:
                |
                | A stock count DOES NOT change inventory.
                |
                | Therefore:
                |
                | stock_before = current product stock
                | stock_after  = current product stock
                |--------------------------------------------------------------------------
                */

                $reason =
                    "Physical Stock Count";

                $movement_quantity =
                    abs($difference);

                $stock_before =
                    (float)$product["current_stock"];

                $stock_after =
                    $stock_before;


                $history_notes =
                    "Batch: " .
                    $batch["batch_number"] .
                    ". " .
                    "System batch quantity: " .
                    number_format(
                        $system_quantity,
                        2
                    ) .
                    " " .
                    $product["unit"] .
                    ". " .
                    "Physical batch count: " .
                    number_format(
                        $physical_quantity,
                        2
                    ) .
                    " " .
                    $product["unit"] .
                    ". " .
                    "Variance: " .
                    (
                        $difference > 0
                            ? "+"
                            : ""
                    ) .
                    number_format(
                        $difference,
                        2
                    ) .
                    " " .
                    $product["unit"];


                if ($notes !== "") {

                    $history_notes .=
                        ". Notes: " .
                        $notes;
                }


                $stmt = $conn->prepare("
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
                        created_by,
                        reference_number
                    )
                    VALUES
                    (
                        ?,
                        ?,
                        'STOCK_COUNT',
                        ?,
                        ?,
                        ?,
                        ?,
                        ?,
                        ?,
                        ?
                    )
                ");

                if (!$stmt) {
                    throw new Exception(
                        "Failed to prepare stock history."
                    );
                }

                $stmt->bind_param(
                    "iidddssis",
                    $product_id,
                    $batch_id,
                    $movement_quantity,
                    $stock_before,
                    $stock_after,
                    $reason,
                    $history_notes,
                    $user_id,
                    $count_number
                );

                if (!$stmt->execute()) {

                    throw new Exception(
                        "Failed to record stock count history."
                    );
                }

                $stmt->close();


                /*
                |--------------------------------------------------------------------------
                | Commit Transaction
                |--------------------------------------------------------------------------
                */

                $conn->commit();


                /*
                |--------------------------------------------------------------------------
                | Success Message
                |--------------------------------------------------------------------------
                */

                $difference_display =
                    (
                        $difference > 0
                            ? "+"
                            : ""
                    ) .
                    number_format(
                        $difference,
                        2
                    );


                $message =
                    "Stock count completed successfully. " .
                    "Product: " .
                    $product["product_name"] .
                    ". Batch: " .
                    $batch["batch_number"] .
                    ". System quantity: " .
                    number_format(
                        $system_quantity,
                        2
                    ) .
                    " " .
                    $product["unit"] .
                    ". Physical quantity: " .
                    number_format(
                        $physical_quantity,
                        2
                    ) .
                    " " .
                    $product["unit"] .
                    ". Variance: " .
                    $difference_display .
                    " " .
                    $product["unit"] .
                    ". Reference: " .
                    $count_number .
                    ". Inventory was not changed.";


                /*
                |--------------------------------------------------------------------------
                | Reset Form
                |--------------------------------------------------------------------------
                */

                $selected_product_id = 0;
                $selected_batch_id = 0;

            } catch (Exception $e) {

                $conn->rollback();

                $error = $e->getMessage();
            }
        }
    }
}


/*
|--------------------------------------------------------------------------
| Load Products
|--------------------------------------------------------------------------
*/

$products = [];

$result = $conn->query("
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

if ($result) {

    while ($row = $result->fetch_assoc()) {

        $products[] = $row;
    }
}


/*
|--------------------------------------------------------------------------
| Load Batches
|--------------------------------------------------------------------------
*/

$batches = [];

$result = $conn->query("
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

if ($result) {

    while ($row = $result->fetch_assoc()) {

        $batches[] = $row;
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

    <title>Stock Count</title>

    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 0;
            font-family: Arial, sans-serif;
            background: #f4f6f9;
            color: #222;
        }

        .container {
            width: 100%;
            max-width: 900px;
            margin: 40px auto;
            padding: 20px;
        }

        .card {
            background: #ffffff;
            border-radius: 10px;
            padding: 30px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.08);
        }

        h1 {
            margin-top: 0;
            margin-bottom: 8px;
        }

        .subtitle {
            color: #666;
            margin-bottom: 25px;
        }

        .form-group {
            margin-bottom: 20px;
        }

        label {
            display: block;
            margin-bottom: 7px;
            font-weight: bold;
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
            min-height: 100px;
            resize: vertical;
        }

        .stock-info {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 15px;
            margin: 20px 0;
        }

        .info-box {
            background: #f8f9fa;
            border: 1px solid #ddd;
            border-radius: 8px;
            padding: 15px;
            text-align: center;
        }

        .info-label {
            display: block;
            color: #666;
            font-size: 13px;
            margin-bottom: 7px;
        }

        .info-value {
            display: block;
            font-size: 22px;
            font-weight: bold;
        }

        .variance-positive {
            color: green;
        }

        .variance-negative {
            color: red;
        }

        .variance-zero {
            color: #555;
        }

        .batch-info {
            display: none;
            background: #f8f9fa;
            border: 1px solid #ddd;
            border-radius: 8px;
            padding: 15px;
            margin-bottom: 20px;
        }

        .batch-info-row {
            display: flex;
            justify-content: space-between;
            gap: 20px;
            padding: 7px 0;
            border-bottom: 1px solid #e5e5e5;
        }

        .batch-info-row:last-child {
            border-bottom: none;
        }

        .batch-info-label {
            color: #666;
        }

        .batch-info-value {
            font-weight: bold;
        }

        .warning {
            background: #fff3cd;
            color: #856404;
            border: 1px solid #ffeeba;
            padding: 12px;
            border-radius: 6px;
            margin-bottom: 20px;
            display: none;
        }

        .info-message {
            background: #d1ecf1;
            color: #0c5460;
            border: 1px solid #bee5eb;
            padding: 12px;
            border-radius: 6px;
            margin-bottom: 20px;
        }

        .btn {
            display: inline-block;
            width: 100%;
            border: none;
            border-radius: 6px;
            padding: 13px;
            font-size: 16px;
            cursor: pointer;
            background: #007bff;
            color: white;
        }

        .btn:hover {
            background: #0056b3;
        }

        .btn:disabled {
            background: #aaa;
            cursor: not-allowed;
        }

        .message {
            padding: 14px;
            border-radius: 6px;
            margin-bottom: 20px;
            background: #d4edda;
            color: #155724;
            border: 1px solid #c3e6cb;
        }

        .error {
            padding: 14px;
            border-radius: 6px;
            margin-bottom: 20px;
            background: #f8d7da;
            color: #721c24;
            border: 1px solid #f5c6cb;
        }

        .back-link {
            display: inline-block;
            margin-bottom: 20px;
            color: #007bff;
            text-decoration: none;
        }

        .back-link:hover {
            text-decoration: underline;
        }

        .no-batch {
            color: #777;
            font-size: 14px;
            margin-top: 7px;
        }

        @media (max-width: 700px) {

            .stock-info {
                grid-template-columns: 1fr;
            }

            .container {
                margin: 20px auto;
                padding: 10px;
            }

            .card {
                padding: 20px;
            }

            .batch-info-row {
                flex-direction: column;
                gap: 3px;
            }
        }

    </style>

</head>

<body>

<div class="container">

    <a
        href="index.php"
        class="back-link"
    >
        ← Back to Stock Management
    </a>

    <div class="card">

        <h1>Stock Count</h1>

        <div class="subtitle">
            Compare the system batch quantity with the actual
            physical quantity. Stock is not changed during a count.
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


        <div
            class="info-message"
            id="countInfo"
        >
            Stock Count records the physical quantity and variance.
            It does not change inventory. Any variance will be handled
            later through Stock Reconciliation.
        </div>


        <div
            class="warning"
            id="varianceWarning"
        >
            The physical count differs from the system batch quantity.
            This variance will be available for reconciliation.
        </div>


        <form
            method="POST"
            id="stockCountForm"
        >


            <!-- Product -->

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
                            <?= $selected_product_id === (int)$product["id"] ? "selected" : "" ?>
                        >

                            <?= htmlspecialchars($product["product_name"]) ?>

                            -

                            <?= htmlspecialchars($product["sku"]) ?>

                        </option>

                    <?php endforeach; ?>

                </select>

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
                >

                    <option value="">
                        -- Select Product First --
                    </option>

                </select>

                <div
                    class="no-batch"
                    id="batchMessage"
                ></div>

            </div>


            <!-- Batch Information -->

            <div
                class="batch-info"
                id="batchInfo"
            >

                <div class="batch-info-row">

                    <span class="batch-info-label">
                        Batch Number
                    </span>

                    <span
                        class="batch-info-value"
                        id="batchNumber"
                    >
                        -
                    </span>

                </div>


                <div class="batch-info-row">

                    <span class="batch-info-label">
                        Expiry Date
                    </span>

                    <span
                        class="batch-info-value"
                        id="batchExpiry"
                    >
                        -
                    </span>

                </div>


                <div class="batch-info-row">

                    <span class="batch-info-label">
                        Batch Status
                    </span>

                    <span
                        class="batch-info-value"
                        id="batchStatus"
                    >
                        -
                    </span>

                </div>

            </div>


            <!-- Stock Information -->

            <div class="stock-info">

                <div class="info-box">

                    <span class="info-label">
                        Product System Stock
                    </span>

                    <span
                        class="info-value"
                        id="productSystemStock"
                    >
                        0
                    </span>

                </div>


                <div class="info-box">

                    <span class="info-label">
                        Batch System Stock
                    </span>

                    <span
                        class="info-value"
                        id="batchSystemStock"
                    >
                        0
                    </span>

                </div>


                <div class="info-box">

                    <span class="info-label">
                        Variance
                    </span>

                    <span
                        class="info-value variance-zero"
                        id="variance"
                    >
                        0
                    </span>

                </div>

            </div>


            <!-- Physical Quantity -->

            <div class="form-group">

                <label for="physical_quantity">
                    Physical Batch Count
                </label>

                <input
                    type="number"
                    name="physical_quantity"
                    id="physical_quantity"
                    min="0"
                    step="0.01"
                    required
                    placeholder="Enter actual physical quantity"
                >

            </div>


            <!-- Notes -->

            <div class="form-group">

                <label for="notes">
                    Notes
                </label>

                <textarea
                    name="notes"
                    id="notes"
                    placeholder="Enter any notes about this stock count..."
                ></textarea>

            </div>


            <!-- Submit -->

            <button
                type="submit"
                class="btn"
                id="submitBtn"
            >
                Complete Stock Count
            </button>

        </form>

    </div>

</div>


<script>

const productSelect =
    document.getElementById("product_id");

const batchSelect =
    document.getElementById("batch_id");

const physicalInput =
    document.getElementById("physical_quantity");

const productSystemStock =
    document.getElementById("productSystemStock");

const batchSystemStock =
    document.getElementById("batchSystemStock");

const varianceDisplay =
    document.getElementById("variance");

const batchInfo =
    document.getElementById("batchInfo");

const batchNumber =
    document.getElementById("batchNumber");

const batchExpiry =
    document.getElementById("batchExpiry");

const batchStatus =
    document.getElementById("batchStatus");

const batchMessage =
    document.getElementById("batchMessage");

const varianceWarning =
    document.getElementById("varianceWarning");

const submitBtn =
    document.getElementById("submitBtn");


/*
|--------------------------------------------------------------------------
| Batch Data
|--------------------------------------------------------------------------
*/

const batches =
    <?= json_encode(
        $batches,
        JSON_HEX_TAG |
        JSON_HEX_APOS |
        JSON_HEX_AMP |
        JSON_HEX_QUOT
    ) ?>;


/*
|--------------------------------------------------------------------------
| Format Quantity
|--------------------------------------------------------------------------
*/

function formatQuantity(value) {

    const number =
        parseFloat(value || 0);

    if (Number.isInteger(number)) {
        return number.toString();
    }

    return number.toFixed(2);
}


/*
|--------------------------------------------------------------------------
| Get Selected Product
|--------------------------------------------------------------------------
*/

function getSelectedProduct() {

    return productSelect.options[
        productSelect.selectedIndex
    ];
}


/*
|--------------------------------------------------------------------------
| Load Batches
|--------------------------------------------------------------------------
*/

function loadBatches() {

    const productId =
        parseInt(
            productSelect.value || 0
        );


    batchSelect.innerHTML = "";

    batchInfo.style.display = "none";

    batchMessage.textContent = "";

    productSystemStock.textContent = "0";

    batchSystemStock.textContent = "0";

    varianceDisplay.textContent = "0";

    varianceDisplay.className =
        "info-value variance-zero";

    varianceWarning.style.display =
        "none";


    physicalInput.value = "";

    submitBtn.disabled = true;


    if (!productId) {

        const option =
            document.createElement("option");

        option.value = "";

        option.textContent =
            "-- Select Product First --";

        batchSelect.appendChild(option);

        return;
    }


    /*
    |--------------------------------------------------------------------------
    | Product System Stock
    |--------------------------------------------------------------------------
    */

    const product =
        getSelectedProduct();

    const productStock =
        parseFloat(
            product.dataset.stock || 0
        );

    const unit =
        product.dataset.unit || "";


    productSystemStock.textContent =
        formatQuantity(productStock) +
        " " +
        unit;


    /*
    |--------------------------------------------------------------------------
    | Filter Batches
    |--------------------------------------------------------------------------
    */

    const productBatches =
        batches.filter(function(batch) {

            return (
                parseInt(batch.product_id) === productId &&
                parseFloat(batch.quantity) > 0
            );

        });


    if (productBatches.length === 0) {

        const option =
            document.createElement("option");

        option.value = "";

        option.textContent =
            "-- No Available Batches --";

        batchSelect.appendChild(option);

        batchMessage.textContent =
            "This product has no batch with available stock.";

        return;
    }


    const defaultOption =
        document.createElement("option");

    defaultOption.value = "";

    defaultOption.textContent =
        "-- Select Batch --";

    batchSelect.appendChild(
        defaultOption
    );


    productBatches.forEach(function(batch) {

        const option =
            document.createElement("option");

        option.value =
            batch.id;

        option.textContent =
            batch.batch_number +
            " — " +
            formatQuantity(batch.quantity) +
            " " +
            unit;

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

}


/*
|--------------------------------------------------------------------------
| Update Batch Preview
|--------------------------------------------------------------------------
*/

function updateBatchPreview() {

    const selected =
        batchSelect.options[
            batchSelect.selectedIndex
        ];


    if (!selected || !selected.value) {

        batchInfo.style.display =
            "none";

        batchSystemStock.textContent =
            "0";

        varianceDisplay.textContent =
            "0";

        varianceDisplay.className =
            "info-value variance-zero";

        varianceWarning.style.display =
            "none";

        submitBtn.disabled =
            true;

        return;
    }


    const quantity =
        parseFloat(
            selected.dataset.quantity || 0
        );


    const product =
        getSelectedProduct();

    const unit =
        product.dataset.unit || "";


    batchNumber.textContent =
        selected.dataset.batchNumber || "-";

    batchExpiry.textContent =
        selected.dataset.expiry ||
        "No expiry date";

    batchStatus.textContent =
        selected.dataset.status ||
        "-";

    batchInfo.style.display =
        "block";


    batchSystemStock.textContent =
        formatQuantity(quantity) +
        " " +
        unit;


    updateVariance();

    submitBtn.disabled =
        false;
}


/*
|--------------------------------------------------------------------------
| Update Variance
|--------------------------------------------------------------------------
*/

function updateVariance() {

    const selected =
        batchSelect.options[
            batchSelect.selectedIndex
        ];


    if (!selected || !selected.value) {
        return;
    }


    const systemQuantity =
        parseFloat(
            selected.dataset.quantity || 0
        );


    const physicalQuantity =
        parseFloat(
            physicalInput.value || 0
        );


    const variance =
        physicalQuantity -
        systemQuantity;


    if (variance > 0) {

        varianceDisplay.textContent =
            "+" +
            formatQuantity(variance);

        varianceDisplay.className =
            "info-value variance-positive";

        varianceWarning.style.display =
            "block";

    } else if (variance < 0) {

        varianceDisplay.textContent =
            formatQuantity(variance);

        varianceDisplay.className =
            "info-value variance-negative";

        varianceWarning.style.display =
            "block";

    } else {

        varianceDisplay.textContent =
            "0";

        varianceDisplay.className =
            "info-value variance-zero";

        varianceWarning.style.display =
            "none";
    }

}


/*
|--------------------------------------------------------------------------
| Events
|--------------------------------------------------------------------------
*/

productSelect.addEventListener(
    "change",
    loadBatches
);

batchSelect.addEventListener(
    "change",
    updateBatchPreview
);

physicalInput.addEventListener(
    "input",
    updateVariance
);


/*
|--------------------------------------------------------------------------
| Initial State
|--------------------------------------------------------------------------
*/

loadBatches();


/*
|--------------------------------------------------------------------------
| Prevent Double Submission
|--------------------------------------------------------------------------
*/

document.getElementById(
    "stockCountForm"
).addEventListener(
    "submit",
    function() {

        submitBtn.disabled = true;

        submitBtn.textContent =
            "Saving Stock Count...";

    }
);

</script>

</body>

</html>
```
