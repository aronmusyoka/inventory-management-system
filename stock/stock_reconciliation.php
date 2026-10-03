```php
<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";

$isAdmin = ($_SESSION["role"] ?? "") === "admin";

if (!$isAdmin) {
    die("Access denied. Administrator privileges are required.");
}

$message = "";
$error = "";


/*
|--------------------------------------------------------------------------
| CREATE RECONCILIATION
|--------------------------------------------------------------------------
*/

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["create_reconciliation"])) {

    $productId = (int)($_POST["product_id"] ?? 0);
    $batchId = (int)($_POST["batch_id"] ?? 0);
    $physicalStock = (float)($_POST["physical_stock"] ?? 0);
    $reason = trim($_POST["reason"] ?? "");
    $notes = trim($_POST["notes"] ?? "");

    if ($productId <= 0) {

        $error = "Please select a product.";

    } elseif ($batchId <= 0) {

        $error = "Please select a batch.";

    } elseif ($physicalStock < 0) {

        $error = "Physical stock cannot be negative.";

    } elseif ($reason === "") {

        $error = "Please provide a reason.";

    } else {

        try {

            $pdo->beginTransaction();

            /*
            |--------------------------------------------------------------------------
            | Lock Product
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                SELECT
                    id,
                    product_name,
                    sku,
                    current_stock,
                    unit,
                    status
                FROM products
                WHERE id = ?
                FOR UPDATE
            ");

            $stmt->execute([$productId]);

            $product = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$product) {
                throw new Exception("Product not found.");
            }

            /*
            |--------------------------------------------------------------------------
            | Lock Batch
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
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

            $stmt->execute([
                $batchId,
                $productId
            ]);

            $batch = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$batch) {
                throw new Exception("Selected batch was not found for this product.");
            }

            /*
            |--------------------------------------------------------------------------
            | Current System Batch Stock
            |--------------------------------------------------------------------------
            */

            $systemStock = (float)$batch["quantity"];

            /*
            |--------------------------------------------------------------------------
            | Calculate Variance
            |--------------------------------------------------------------------------
            */

            $variance = $physicalStock - $systemStock;

            /*
            |--------------------------------------------------------------------------
            | Prevent Zero Variance Reconciliation
            |--------------------------------------------------------------------------
            */

            if (abs($variance) < 0.00001) {
                throw new Exception(
                    "Physical stock is the same as system stock. No reconciliation is required."
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Create Pending Reconciliation
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                INSERT INTO stock_reconciliations
                (
                    product_id,
                    batch_id,
                    system_stock,
                    physical_stock,
                    variance,
                    reason,
                    notes,
                    status,
                    created_by
                )
                VALUES (?, ?, ?, ?, ?, ?, ?, 'PENDING', ?)
            ");

            $stmt->execute([
                $productId,
                $batchId,
                $systemStock,
                $physicalStock,
                $variance,
                $reason,
                $notes !== "" ? $notes : null,
                $_SESSION["user_id"]
            ]);

            $pdo->commit();

            $message =
                "Stock reconciliation created successfully and is now pending approval.";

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
| APPROVE RECONCILIATION
|--------------------------------------------------------------------------
*/

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["approve_reconciliation"])) {

    $reconciliationId = (int)($_POST["reconciliation_id"] ?? 0);

    if ($reconciliationId <= 0) {

        $error = "Invalid reconciliation.";

    } else {

        try {

            $pdo->beginTransaction();

            /*
            |--------------------------------------------------------------------------
            | Lock Reconciliation
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                SELECT
                    r.*,
                    p.product_name,
                    p.sku,
                    p.current_stock,
                    p.unit,
                    pe.batch_number,
                    pe.quantity AS batch_quantity,
                    pe.expiry_date,
                    pe.status AS batch_status
                FROM stock_reconciliations r
                INNER JOIN products p
                    ON p.id = r.product_id
                INNER JOIN product_expiry pe
                    ON pe.id = r.batch_id
                WHERE r.id = ?
                FOR UPDATE
            ");

            $stmt->execute([$reconciliationId]);

            $reconciliation = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$reconciliation) {
                throw new Exception("Reconciliation not found.");
            }

            if ($reconciliation["status"] !== "PENDING") {
                throw new Exception(
                    "This reconciliation has already been processed."
                );
            }

            if (empty($reconciliation["batch_id"])) {
                throw new Exception(
                    "This reconciliation has no batch attached to it."
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Lock Product
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                SELECT
                    id,
                    product_name,
                    current_stock,
                    unit
                FROM products
                WHERE id = ?
                FOR UPDATE
            ");

            $stmt->execute([
                $reconciliation["product_id"]
            ]);

            $product = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$product) {
                throw new Exception("Product not found.");
            }

            /*
            |--------------------------------------------------------------------------
            | Lock Batch
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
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

            $stmt->execute([
                $reconciliation["batch_id"],
                $reconciliation["product_id"]
            ]);

            $batch = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$batch) {
                throw new Exception(
                    "The batch attached to this reconciliation no longer exists."
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Values Recorded At Reconciliation Creation
            |--------------------------------------------------------------------------
            */

            $recordedSystemStock =
                (float)$reconciliation["system_stock"];

            $physicalStock =
                (float)$reconciliation["physical_stock"];

            /*
            |--------------------------------------------------------------------------
            | Current Actual Values
            |--------------------------------------------------------------------------
            */

            $currentProductStock =
                (float)$product["current_stock"];

            $currentBatchStock =
                (float)$batch["quantity"];

            /*
            |--------------------------------------------------------------------------
            | STALE RECONCILIATION PROTECTION
            |--------------------------------------------------------------------------
            |
            | The system stock at creation must still match the current
            | batch stock before approval.
            |
            */

            if (
                abs($currentBatchStock - $recordedSystemStock)
                > 0.00001
            ) {

                throw new Exception(
                    "This reconciliation is outdated. The batch stock has changed since the reconciliation was created. Please perform a new stock count."
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Calculate Adjustment
            |--------------------------------------------------------------------------
            */

            $adjustment =
                $physicalStock - $currentBatchStock;

            /*
            |--------------------------------------------------------------------------
            | Prevent No-Change Approval
            |--------------------------------------------------------------------------
            */

            if (abs($adjustment) < 0.00001) {

                throw new Exception(
                    "No stock difference remains. This reconciliation does not require approval."
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Calculate New Product Stock
            |--------------------------------------------------------------------------
            */

            $newProductStock =
                $currentProductStock + $adjustment;

            /*
            |--------------------------------------------------------------------------
            | Prevent Negative Product Stock
            |--------------------------------------------------------------------------
            */

            if ($newProductStock < -0.00001) {

                throw new Exception(
                    "Reconciliation would make product stock negative."
                );
            }

            /*
            |--------------------------------------------------------------------------
            | New Batch Stock
            |--------------------------------------------------------------------------
            */

            $newBatchStock =
                $currentBatchStock + $adjustment;

            /*
            |--------------------------------------------------------------------------
            | Prevent Negative Batch Stock
            |--------------------------------------------------------------------------
            */

            if ($newBatchStock < -0.00001) {

                throw new Exception(
                    "Reconciliation would make batch stock negative."
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Normalize Very Small Decimal Values
            |--------------------------------------------------------------------------
            */

            if (abs($newProductStock) < 0.00001) {
                $newProductStock = 0;
            }

            if (abs($newBatchStock) < 0.00001) {
                $newBatchStock = 0;
            }

            /*
            |--------------------------------------------------------------------------
            | Determine Batch Status
            |--------------------------------------------------------------------------
            */

            if ($newBatchStock <= 0) {

                $newBatchStatus = "DEPLETED";

            } elseif (
                !empty($batch["expiry_date"]) &&
                $batch["expiry_date"] < date("Y-m-d")
            ) {

                $newBatchStatus = "EXPIRED";

            } else {

                $newBatchStatus = "ACTIVE";
            }

            /*
            |--------------------------------------------------------------------------
            | Update Product Stock
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                UPDATE products
                SET current_stock = ?
                WHERE id = ?
            ");

            $stmt->execute([
                $newProductStock,
                $product["id"]
            ]);

            /*
            |--------------------------------------------------------------------------
            | Update Batch Stock
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                UPDATE product_expiry
                SET
                    quantity = ?,
                    status = ?
                WHERE id = ?
            ");

            $stmt->execute([
                $newBatchStock,
                $newBatchStatus,
                $batch["id"]
            ]);

            /*
            |--------------------------------------------------------------------------
            | Generate Reference Number
            |--------------------------------------------------------------------------
            */

            $referenceNumber =
                "REC-" .
                date("Ymd") .
                "-" .
                strtoupper(substr(uniqid(), -6));

            /*
            |--------------------------------------------------------------------------
            | Record Stock Movement
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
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
                VALUES (?, ?, 'RECONCILIATION', ?, ?, ?, ?, ?, ?, ?)
            ");

            $stmt->execute([
                $product["id"],
                $batch["id"],
                abs($adjustment),
                $currentProductStock,
                $newProductStock,
                $reconciliation["reason"],
                $reconciliation["notes"],
                $_SESSION["user_id"],
                $referenceNumber
            ]);

            /*
            |--------------------------------------------------------------------------
            | Approve Reconciliation
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                UPDATE stock_reconciliations
                SET
                    system_stock = ?,
                    physical_stock = ?,
                    variance = ?,
                    status = 'APPROVED',
                    approved_by = ?,
                    approved_at = NOW()
                WHERE id = ?
                AND status = 'PENDING'
            ");

            $stmt->execute([
                $currentBatchStock,
                $physicalStock,
                $adjustment,
                $_SESSION["user_id"],
                $reconciliationId
            ]);

            if ($stmt->rowCount() === 0) {
                throw new Exception(
                    "Reconciliation could not be approved."
                );
            }

            $pdo->commit();

            $message =
                "Reconciliation approved successfully. Product and batch stock have been synchronized.";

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
| REJECT RECONCILIATION
|--------------------------------------------------------------------------
*/

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["reject_reconciliation"])) {

    $reconciliationId =
        (int)($_POST["reconciliation_id"] ?? 0);

    if ($reconciliationId <= 0) {

        $error = "Invalid reconciliation.";

    } else {

        try {

            $stmt = $pdo->prepare("
                UPDATE stock_reconciliations
                SET
                    status = 'REJECTED',
                    approved_by = ?,
                    approved_at = NOW()
                WHERE id = ?
                AND status = 'PENDING'
            ");

            $stmt->execute([
                $_SESSION["user_id"],
                $reconciliationId
            ]);

            if ($stmt->rowCount() === 0) {

                throw new Exception(
                    "Reconciliation was not found or has already been processed."
                );
            }

            $message =
                "Reconciliation rejected successfully.";

        } catch (Exception $e) {

            $error = $e->getMessage();
        }
    }
}


/*
|--------------------------------------------------------------------------
| GET ACTIVE PRODUCTS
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
| GET BATCHES
|--------------------------------------------------------------------------
*/

$stmt = $pdo->query("
    SELECT
        id,
        product_id,
        batch_number,
        expiry_date,
        quantity,
        status
    FROM product_expiry
    WHERE quantity > 0
    ORDER BY batch_number ASC
");

$batches = $stmt->fetchAll(PDO::FETCH_ASSOC);


/*
|--------------------------------------------------------------------------
| GET PENDING RECONCILIATIONS
|--------------------------------------------------------------------------
*/

$stmt = $pdo->query("
    SELECT
        r.id,
        r.product_id,
        r.batch_id,
        r.system_stock,
        r.physical_stock,
        r.variance,
        r.reason,
        r.notes,
        r.status,
        r.created_at,

        p.product_name,
        p.sku,
        p.unit,

        pe.batch_number,
        pe.expiry_date,
        pe.quantity AS current_batch_quantity,

        u.full_name AS created_by_name

    FROM stock_reconciliations r

    INNER JOIN products p
        ON p.id = r.product_id

    INNER JOIN product_expiry pe
        ON pe.id = r.batch_id

    INNER JOIN users u
        ON u.id = r.created_by

    WHERE r.status = 'PENDING'

    ORDER BY r.created_at DESC
");

$pendingReconciliations =
    $stmt->fetchAll(PDO::FETCH_ASSOC);


/*
|--------------------------------------------------------------------------
| GET RECENT RECONCILIATIONS
|--------------------------------------------------------------------------
*/

$stmt = $pdo->query("
    SELECT
        r.id,
        r.system_stock,
        r.physical_stock,
        r.variance,
        r.reason,
        r.notes,
        r.status,
        r.created_at,
        r.approved_at,

        p.product_name,
        p.sku,
        p.unit,

        pe.batch_number,
        pe.expiry_date,

        creator.full_name AS created_by_name,

        approver.full_name AS approved_by_name

    FROM stock_reconciliations r

    INNER JOIN products p
        ON p.id = r.product_id

    INNER JOIN product_expiry pe
        ON pe.id = r.batch_id

    INNER JOIN users creator
        ON creator.id = r.created_by

    LEFT JOIN users approver
        ON approver.id = r.approved_by

    ORDER BY r.created_at DESC

    LIMIT 30
");

$recentReconciliations =
    $stmt->fetchAll(PDO::FETCH_ASSOC);

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Stock Reconciliation</title>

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
            width: 95%;
            max-width: 1400px;
            margin: 30px auto;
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
            background: #343a40;
            color: white;
            padding: 10px 16px;
            border-radius: 6px;
        }

        .back-button:hover {
            background: #23272b;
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

        .card {
            background: white;
            padding: 25px;
            border-radius: 8px;
            margin-bottom: 25px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.08);
        }

        .card h2 {
            margin-top: 0;
            margin-bottom: 20px;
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
        }

        input,
        select,
        textarea {
            width: 100%;
            padding: 11px;
            border: 1px solid #ccc;
            border-radius: 5px;
            font-size: 14px;
        }

        textarea {
            min-height: 90px;
            resize: vertical;
        }

        .stock-display {
            background: #f8f9fa;
            padding: 12px;
            border-radius: 5px;
            border: 1px solid #ddd;
            font-weight: bold;
        }

        .batch-info {
            background: #f8f9fa;
            border: 1px solid #ddd;
            padding: 12px;
            border-radius: 5px;
            line-height: 1.6;
        }

        .variance {
            font-size: 18px;
            font-weight: bold;
            padding: 12px;
            border-radius: 5px;
            background: #f8f9fa;
        }

        .variance.positive {
            color: #28a745;
        }

        .variance.negative {
            color: #dc3545;
        }

        .variance.zero {
            color: #6c757d;
        }

        .warning {
            background: #fff3cd;
            color: #856404;
            border: 1px solid #ffeeba;
            padding: 12px;
            border-radius: 5px;
            margin-top: 10px;
        }

        .submit-button {
            border: none;
            background: #007bff;
            color: white;
            padding: 12px 20px;
            border-radius: 6px;
            cursor: pointer;
            font-size: 15px;
        }

        .submit-button:hover {
            background: #0069d9;
        }

        .approve-button {
            border: none;
            background: #28a745;
            color: white;
            padding: 8px 12px;
            border-radius: 5px;
            cursor: pointer;
        }

        .approve-button:hover {
            background: #218838;
        }

        .reject-button {
            border: none;
            background: #dc3545;
            color: white;
            padding: 8px 12px;
            border-radius: 5px;
            cursor: pointer;
        }

        .reject-button:hover {
            background: #c82333;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        th,
        td {
            padding: 12px;
            border-bottom: 1px solid #ddd;
            text-align: left;
        }

        th {
            background: #f8f9fa;
        }

        tr:hover {
            background: #fafafa;
        }

        .status {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 12px;
            font-size: 12px;
            font-weight: bold;
        }

        .pending {
            background: #fff3cd;
            color: #856404;
        }

        .approved {
            background: #d4edda;
            color: #155724;
        }

        .rejected {
            background: #f8d7da;
            color: #721c24;
        }

        .positive-text {
            color: #28a745;
            font-weight: bold;
        }

        .negative-text {
            color: #dc3545;
            font-weight: bold;
        }

        .zero-text {
            color: #6c757d;
            font-weight: bold;
        }

        .table-container {
            overflow-x: auto;
        }

        .actions {
            display: flex;
            gap: 7px;
        }

        .actions form {
            margin: 0;
        }

        .empty {
            text-align: center;
            padding: 30px;
            color: #777;
        }

        small {
            color: #666;
        }

        @media (max-width: 800px) {

            .header {
                flex-direction: column;
                align-items: flex-start;
                gap: 15px;
            }

            .form-grid {
                grid-template-columns: 1fr;
            }

            .form-group.full {
                grid-column: auto;
            }

            th,
            td {
                white-space: nowrap;
            }
        }

    </style>

</head>

<body>

<div class="container">

    <div class="header">

        <h1>Stock Reconciliation</h1>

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


    <!-- =========================================================
         CREATE RECONCILIATION
    ========================================================== -->

    <div class="card">

        <h2>Create Stock Reconciliation</h2>

        <form method="POST">

            <div class="form-grid">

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


                <!-- PRODUCT TOTAL -->

                <div class="form-group">

                    <label>
                        Product Total Stock
                    </label>

                    <div
                        class="stock-display"
                        id="productTotalStock"
                    >
                        Select a product
                    </div>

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


                <!-- BATCH SYSTEM STOCK -->

                <div class="form-group">

                    <label>
                        Batch System Stock
                    </label>

                    <div
                        class="stock-display"
                        id="batchSystemStock"
                    >
                        Select a batch
                    </div>

                </div>


                <!-- BATCH INFO -->

                <div class="form-group full">

                    <label>
                        Batch Information
                    </label>

                    <div
                        class="batch-info"
                        id="batchInfo"
                    >
                        Select a batch to view details.
                    </div>

                </div>


                <!-- PHYSICAL STOCK -->

                <div class="form-group">

                    <label for="physical_stock">
                        Physical Batch Stock
                    </label>

                    <input
                        type="number"
                        name="physical_stock"
                        id="physical_stock"
                        min="0"
                        step="0.01"
                        required
                        disabled
                    >

                </div>


                <!-- VARIANCE -->

                <div class="form-group">

                    <label>
                        Variance
                    </label>

                    <div
                        class="variance zero"
                        id="variance"
                    >
                        0
                    </div>

                </div>


                <!-- REASON -->

                <div class="form-group full">

                    <label for="reason">
                        Reason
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

                        <option value="Counting Error">
                            Counting Error
                        </option>

                        <option value="System Error">
                            System Error
                        </option>

                        <option value="Unrecorded Stock Movement">
                            Unrecorded Stock Movement
                        </option>

                        <option value="Damaged Stock Not Recorded">
                            Damaged Stock Not Recorded
                        </option>

                        <option value="Lost Stock Not Recorded">
                            Lost Stock Not Recorded
                        </option>

                        <option value="Expired Stock Not Recorded">
                            Expired Stock Not Recorded
                        </option>

                        <option value="Other">
                            Other
                        </option>

                    </select>

                </div>


                <!-- NOTES -->

                <div class="form-group full">

                    <label for="notes">
                        Notes
                    </label>

                    <textarea
                        name="notes"
                        id="notes"
                        placeholder="Enter additional information..."
                    ></textarea>

                </div>


                <!-- WARNING -->

                <div
                    class="form-group full"
                    id="warningContainer"
                    style="display:none;"
                >

                    <div class="warning">
                        A reconciliation will change both the product total
                        stock and the selected batch stock after approval.
                    </div>

                </div>


                <!-- SUBMIT -->

                <div class="form-group full">

                    <button
                        type="submit"
                        name="create_reconciliation"
                        class="submit-button"
                    >
                        Create Reconciliation
                    </button>

                </div>

            </div>

        </form>

    </div>


    <!-- =========================================================
         PENDING RECONCILIATIONS
    ========================================================== -->

    <div class="card">

        <h2>Pending Reconciliations</h2>

        <div class="table-container">

            <?php if (empty($pendingReconciliations)): ?>

                <div class="empty">
                    No pending reconciliations.
                </div>

            <?php else: ?>

                <table>

                    <thead>

                        <tr>

                            <th>Date</th>

                            <th>Product</th>

                            <th>Batch</th>

                            <th>System Stock</th>

                            <th>Physical Stock</th>

                            <th>Variance</th>

                            <th>Reason</th>

                            <th>Created By</th>

                            <th>Actions</th>

                        </tr>

                    </thead>

                    <tbody>

                    <?php foreach ($pendingReconciliations as $item): ?>

                        <tr>

                            <td>
                                <?= htmlspecialchars($item["created_at"]) ?>
                            </td>

                            <td>

                                <?= htmlspecialchars($item["product_name"]) ?>

                                <br>

                                <small>
                                    <?= htmlspecialchars($item["sku"]) ?>
                                </small>

                            </td>

                            <td>

                                <strong>
                                    <?= htmlspecialchars($item["batch_number"]) ?>
                                </strong>

                                <?php if (!empty($item["expiry_date"])): ?>

                                    <br>

                                    <small>
                                        Exp:
                                        <?= htmlspecialchars($item["expiry_date"]) ?>
                                    </small>

                                <?php endif; ?>

                            </td>

                            <td>
                                <?= number_format((float)$item["system_stock"], 2) ?>
                                <?= htmlspecialchars($item["unit"]) ?>
                            </td>

                            <td>
                                <?= number_format((float)$item["physical_stock"], 2) ?>
                                <?= htmlspecialchars($item["unit"]) ?>
                            </td>

                            <td>

                                <?php if ((float)$item["variance"] > 0): ?>

                                    <span class="positive-text">
                                        +<?= number_format((float)$item["variance"], 2) ?>
                                    </span>

                                <?php elseif ((float)$item["variance"] < 0): ?>

                                    <span class="negative-text">
                                        <?= number_format((float)$item["variance"], 2) ?>
                                    </span>

                                <?php else: ?>

                                    <span class="zero-text">
                                        0.00
                                    </span>

                                <?php endif; ?>

                            </td>

                            <td>
                                <?= htmlspecialchars($item["reason"]) ?>
                            </td>

                            <td>
                                <?= htmlspecialchars($item["created_by_name"]) ?>
                            </td>

                            <td>

                                <div class="actions">

                                    <form method="POST">

                                        <input
                                            type="hidden"
                                            name="reconciliation_id"
                                            value="<?= (int)$item["id"] ?>"
                                        >

                                        <button
                                            type="submit"
                                            name="approve_reconciliation"
                                            class="approve-button"
                                            onclick="return confirm('Approve this reconciliation and update both product and batch stock?');"
                                        >
                                            Approve
                                        </button>

                                    </form>


                                    <form method="POST">

                                        <input
                                            type="hidden"
                                            name="reconciliation_id"
                                            value="<?= (int)$item["id"] ?>"
                                        >

                                        <button
                                            type="submit"
                                            name="reject_reconciliation"
                                            class="reject-button"
                                            onclick="return confirm('Reject this reconciliation?');"
                                        >
                                            Reject
                                        </button>

                                    </form>

                                </div>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                    </tbody>

                </table>

            <?php endif; ?>

        </div>

    </div>


    <!-- =========================================================
         RECONCILIATION HISTORY
    ========================================================== -->

    <div class="card">

        <h2>Reconciliation History</h2>

        <div class="table-container">

            <?php if (empty($recentReconciliations)): ?>

                <div class="empty">
                    No reconciliation history yet.
                </div>

            <?php else: ?>

                <table>

                    <thead>

                        <tr>

                            <th>Date</th>

                            <th>Product</th>

                            <th>Batch</th>

                            <th>System Stock</th>

                            <th>Physical Stock</th>

                            <th>Variance</th>

                            <th>Reason</th>

                            <th>Status</th>

                            <th>Created By</th>

                            <th>Approved By</th>

                        </tr>

                    </thead>

                    <tbody>

                    <?php foreach ($recentReconciliations as $item): ?>

                        <tr>

                            <td>
                                <?= htmlspecialchars($item["created_at"]) ?>
                            </td>

                            <td>

                                <?= htmlspecialchars($item["product_name"]) ?>

                                <br>

                                <small>
                                    <?= htmlspecialchars($item["sku"]) ?>
                                </small>

                            </td>

                            <td>

                                <strong>
                                    <?= htmlspecialchars($item["batch_number"]) ?>
                                </strong>

                                <?php if (!empty($item["expiry_date"])): ?>

                                    <br>

                                    <small>
                                        Exp:
                                        <?= htmlspecialchars($item["expiry_date"]) ?>
                                    </small>

                                <?php endif; ?>

                            </td>

                            <td>
                                <?= number_format((float)$item["system_stock"], 2) ?>
                                <?= htmlspecialchars($item["unit"]) ?>
                            </td>

                            <td>
                                <?= number_format((float)$item["physical_stock"], 2) ?>
                                <?= htmlspecialchars($item["unit"]) ?>
                            </td>

                            <td>

                                <?php if ((float)$item["variance"] > 0): ?>

                                    <span class="positive-text">
                                        +<?= number_format((float)$item["variance"], 2) ?>
                                    </span>

                                <?php elseif ((float)$item["variance"] < 0): ?>

                                    <span class="negative-text">
                                        <?= number_format((float)$item["variance"], 2) ?>
                                    </span>

                                <?php else: ?>

                                    <span class="zero-text">
                                        0.00
                                    </span>

                                <?php endif; ?>

                            </td>

                            <td>
                                <?= htmlspecialchars($item["reason"]) ?>
                            </td>

                            <td>

                                <?php if ($item["status"] === "PENDING"): ?>

                                    <span class="status pending">
                                        PENDING
                                    </span>

                                <?php elseif ($item["status"] === "APPROVED"): ?>

                                    <span class="status approved">
                                        APPROVED
                                    </span>

                                <?php else: ?>

                                    <span class="status rejected">
                                        REJECTED
                                    </span>

                                <?php endif; ?>

                            </td>

                            <td>
                                <?= htmlspecialchars($item["created_by_name"]) ?>
                            </td>

                            <td>
                                <?= htmlspecialchars(
                                    $item["approved_by_name"] ?? "-"
                                ) ?>
                            </td>

                        </tr>

                    <?php endforeach; ?>

                    </tbody>

                </table>

            <?php endif; ?>

        </div>

    </div>

</div>


<script>

const productSelect =
    document.getElementById("product_id");

const batchSelect =
    document.getElementById("batch_id");

const productTotalStock =
    document.getElementById("productTotalStock");

const batchSystemStock =
    document.getElementById("batchSystemStock");

const batchInfo =
    document.getElementById("batchInfo");

const physicalStock =
    document.getElementById("physical_stock");

const variance =
    document.getElementById("variance");

const warningContainer =
    document.getElementById("warningContainer");


/*
|--------------------------------------------------------------------------
| Batch Data From PHP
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
| Format Number
|--------------------------------------------------------------------------
*/

function formatNumber(value) {

    return Number(value).toFixed(2);
}


/*
|--------------------------------------------------------------------------
| Load Batches For Selected Product
|--------------------------------------------------------------------------
*/

function loadBatches() {

    const productId =
        parseInt(productSelect.value || 0);

    batchSelect.innerHTML = "";

    batchSystemStock.textContent =
        "Select a batch";

    batchInfo.textContent =
        "Select a batch to view details.";

    physicalStock.value = "";

    physicalStock.disabled = true;

    warningContainer.style.display = "none";

    if (!productId) {

        batchSelect.disabled = true;

        batchSelect.innerHTML = `
            <option value="">
                -- Select Product First --
            </option>
        `;

        calculateVariance();

        return;
    }

    batchSelect.disabled = false;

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

        const option =
            document.createElement("option");

        option.value = "";

        option.textContent =
            "No stock available in batches";

        option.disabled = true;

        batchSelect.appendChild(option);

        return;
    }


    productBatches.forEach(batch => {

        const option =
            document.createElement("option");

        option.value = batch.id;

        let text =
            batch.batch_number +
            " — " +
            formatNumber(batch.quantity);

        if (batch.expiry_date) {

            text +=
                " — Exp: " +
                batch.expiry_date;
        }

        option.textContent = text;

        batchSelect.appendChild(option);

    });


    calculateVariance();
}


/*
|--------------------------------------------------------------------------
| Batch Selection
|--------------------------------------------------------------------------
*/

function handleBatchChange() {

    const selectedBatchId =
        parseInt(batchSelect.value || 0);

    const batch =
        batches.find(
            item =>
                parseInt(item.id) === selectedBatchId
        );


    if (!batch) {

        batchSystemStock.textContent =
            "Select a batch";

        batchInfo.textContent =
            "Select a batch to view details.";

        physicalStock.value = "";

        physicalStock.disabled = true;

        warningContainer.style.display =
            "none";

        calculateVariance();

        return;
    }


    const quantity =
        parseFloat(batch.quantity || 0);

    const unit =
        productSelect.options[
            productSelect.selectedIndex
        ].dataset.unit || "";


    batchSystemStock.textContent =
        formatNumber(quantity) +
        " " +
        unit;


    let info =
        "<strong>Batch:</strong> " +
        escapeHtml(batch.batch_number);


    if (batch.expiry_date) {

        info +=
            "<br><strong>Expiry:</strong> " +
            escapeHtml(batch.expiry_date);

    } else {

        info +=
            "<br><strong>Expiry:</strong> No expiry date";
    }


    info +=
        "<br><strong>Status:</strong> " +
        escapeHtml(batch.status);


    batchInfo.innerHTML = info;


    physicalStock.disabled = false;

    physicalStock.value = "";

    physicalStock.focus();

    warningContainer.style.display =
        "block";

    calculateVariance();
}


/*
|--------------------------------------------------------------------------
| Calculate Variance
|--------------------------------------------------------------------------
*/

function calculateVariance() {

    const selectedBatchId =
        parseInt(batchSelect.value || 0);

    const batch =
        batches.find(
            item =>
                parseInt(item.id) === selectedBatchId
        );


    if (!batch) {

        variance.textContent =
            "0";

        variance.className =
            "variance zero";

        return;
    }


    const system =
        parseFloat(batch.quantity || 0);

    const physical =
        parseFloat(physicalStock.value || 0);

    const difference =
        physical - system;


    const unit =
        productSelect.options[
            productSelect.selectedIndex
        ].dataset.unit || "";


    if (difference > 0) {

        variance.textContent =
            "+" +
            formatNumber(difference) +
            " " +
            unit;

        variance.className =
            "variance positive";

    } else if (difference < 0) {

        variance.textContent =
            formatNumber(difference) +
            " " +
            unit;

        variance.className =
            "variance negative";

    } else {

        variance.textContent =
            "0.00 " +
            unit;

        variance.className =
            "variance zero";
    }
}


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
| Product Change
|--------------------------------------------------------------------------
*/

productSelect.addEventListener(
    "change",
    function () {

        const selectedOption =
            productSelect.options[
                productSelect.selectedIndex
            ];


        if (!selectedOption || !selectedOption.value) {

            productTotalStock.textContent =
                "Select a product";

        } else {

            const stock =
                parseFloat(
                    selectedOption.dataset.stock || 0
                );

            const unit =
                selectedOption.dataset.unit || "";

            productTotalStock.textContent =
                formatNumber(stock) +
                " " +
                unit;
        }


        loadBatches();
    }
);


/*
|--------------------------------------------------------------------------
| Batch Change
|--------------------------------------------------------------------------
*/

batchSelect.addEventListener(
    "change",
    handleBatchChange
);


/*
|--------------------------------------------------------------------------
| Physical Stock Change
|--------------------------------------------------------------------------
*/

physicalStock.addEventListener(
    "input",
    calculateVariance
);

</script>

</body>

</html>
```
