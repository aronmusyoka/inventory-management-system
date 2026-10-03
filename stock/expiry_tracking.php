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
| ADD EXPIRY RECORD
|--------------------------------------------------------------------------
*/

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["add_expiry"])) {

    $productId = (int)($_POST["product_id"] ?? 0);
    $batchNumber = trim($_POST["batch_number"] ?? "");
    $expiryDate = $_POST["expiry_date"] ?? "";
    $quantity = (int)($_POST["quantity"] ?? 0);
    $notes = trim($_POST["notes"] ?? "");

    if ($productId <= 0) {

        $error = "Please select a product.";

    } elseif ($batchNumber === "") {

        $error = "Please enter a batch number.";

    } elseif ($expiryDate === "") {

        $error = "Please enter an expiry date.";

    } elseif ($quantity < 0) {

        $error = "Quantity cannot be negative.";

    } else {

        try {

            /*
            |--------------------------------------------------------------------------
            | Validate Date
            |--------------------------------------------------------------------------
            */

            $dateObject = DateTime::createFromFormat(
                "Y-m-d",
                $expiryDate
            );

            if (
                !$dateObject ||
                $dateObject->format("Y-m-d") !== $expiryDate
            ) {
                throw new Exception("Invalid expiry date.");
            }


            /*
            |--------------------------------------------------------------------------
            | Check Product
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                SELECT
                    id,
                    product_name
                FROM products
                WHERE id = ?
                AND status = 'active'
            ");

            $stmt->execute([$productId]);

            $product = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$product) {
                throw new Exception("Product not found or inactive.");
            }


            /*
            |--------------------------------------------------------------------------
            | Check Duplicate Batch
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                SELECT id
                FROM product_expiry
                WHERE product_id = ?
                AND batch_number = ?
                AND status != 'DEPLETED'
                LIMIT 1
            ");

            $stmt->execute([
                $productId,
                $batchNumber
            ]);

            if ($stmt->fetch()) {
                throw new Exception(
                    "This batch already exists for the selected product."
                );
            }


            /*
            |--------------------------------------------------------------------------
            | Determine Initial Status
            |--------------------------------------------------------------------------
            */

            $today = new DateTime("today");
            $expiry = new DateTime($expiryDate);

            if ($quantity == 0) {

                $status = "DEPLETED";

            } elseif ($expiry < $today) {

                $status = "EXPIRED";

            } else {

                $status = "ACTIVE";
            }


            /*
            |--------------------------------------------------------------------------
            | Insert Expiry Record
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                INSERT INTO product_expiry
                (
                    product_id,
                    batch_number,
                    expiry_date,
                    quantity,
                    notes,
                    status,
                    created_by
                )
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");

            $stmt->execute([
                $productId,
                $batchNumber,
                $expiryDate,
                $quantity,
                $notes !== "" ? $notes : null,
                $status,
                $_SESSION["user_id"]
            ]);

            $message = "Expiry record added successfully.";

        } catch (Exception $e) {

            $error = $e->getMessage();
        }
    }
}


/*
|--------------------------------------------------------------------------
| GET PRODUCTS
|--------------------------------------------------------------------------
*/

$stmt = $pdo->query("
    SELECT
        id,
        product_name,
        sku,
        unit,
        current_stock
    FROM products
    WHERE status = 'active'
    ORDER BY product_name ASC
");

$products = $stmt->fetchAll(PDO::FETCH_ASSOC);


/*
|--------------------------------------------------------------------------
| UPDATE EXPIRY STATUSES
|--------------------------------------------------------------------------
|
| This does not change stock.
|
*/

$pdo->query("
    UPDATE product_expiry
    SET status = 'EXPIRED'
    WHERE expiry_date < CURDATE()
    AND quantity > 0
    AND status = 'ACTIVE'
");


/*
|--------------------------------------------------------------------------
| GET EXPIRY RECORDS
|--------------------------------------------------------------------------
*/

$stmt = $pdo->query("
    SELECT
        e.id,
        e.product_id,
        e.batch_number,
        e.expiry_date,
        e.quantity,
        e.notes,
        e.status,
        e.created_at,

        p.product_name,
        p.sku,
        p.unit,

        u.full_name AS created_by_name

    FROM product_expiry e

    INNER JOIN products p
        ON p.id = e.product_id

    INNER JOIN users u
        ON u.id = e.created_by

    ORDER BY
        CASE
            WHEN e.status = 'EXPIRED' THEN 1
            WHEN e.status = 'ACTIVE' THEN 2
            WHEN e.status = 'DEPLETED' THEN 3
            ELSE 4
        END,
        e.expiry_date ASC,
        p.product_name ASC
");

$expiryRecords = $stmt->fetchAll(PDO::FETCH_ASSOC);


/*
|--------------------------------------------------------------------------
| SUMMARY COUNTS
|--------------------------------------------------------------------------
*/

$totalRecords = count($expiryRecords);

$expiredCount = 0;
$expiringSoonCount = 0;
$activeCount = 0;
$depletedCount = 0;

$today = new DateTime("today");
$soonDate = new DateTime("today");
$soonDate->modify("+30 days");


foreach ($expiryRecords as $record) {

    if ($record["status"] === "EXPIRED") {

        $expiredCount++;

    } elseif ($record["status"] === "DEPLETED") {

        $depletedCount++;

    } elseif ($record["status"] === "ACTIVE") {

        $activeCount++;

        $expiryDate = new DateTime(
            $record["expiry_date"]
        );

        if (
            $expiryDate >= $today &&
            $expiryDate <= $soonDate
        ) {
            $expiringSoonCount++;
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

    <title>Expiry Tracking</title>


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
            max-width: 1350px;
            margin: 30px auto;
        }


        .header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 25px;
            gap: 15px;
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


        .summary-grid {
            display: grid;
            grid-template-columns:
                repeat(4, 1fr);

            gap: 15px;
            margin-bottom: 25px;
        }


        .summary-card {
            background: white;
            padding: 20px;
            border-radius: 8px;
            box-shadow:
                0 2px 8px
                rgba(0, 0, 0, 0.08);
        }


        .summary-card h3 {
            margin: 0 0 10px;
            font-size: 15px;
            color: #666;
        }


        .summary-number {
            font-size: 30px;
            font-weight: bold;
        }


        .summary-number.expired {
            color: #dc3545;
        }


        .summary-number.soon {
            color: #fd7e14;
        }


        .summary-number.active {
            color: #28a745;
        }


        .summary-number.depleted {
            color: #6c757d;
        }


        .card {
            background: white;
            padding: 25px;
            border-radius: 8px;
            margin-bottom: 25px;
            box-shadow:
                0 2px 8px
                rgba(0, 0, 0, 0.08);
        }


        .card h2 {
            margin-top: 0;
            margin-bottom: 20px;
        }


        .form-grid {
            display: grid;
            grid-template-columns:
                repeat(2, 1fr);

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


        .table-container {
            overflow-x: auto;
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
            padding: 5px 10px;
            border-radius: 12px;
            font-size: 12px;
            font-weight: bold;
        }


        .status-active {
            background: #d4edda;
            color: #155724;
        }


        .status-expired {
            background: #f8d7da;
            color: #721c24;
        }


        .status-depleted {
            background: #e2e3e5;
            color: #383d41;
        }


        .soon-badge {
            display: inline-block;
            margin-left: 5px;
            padding: 3px 7px;
            border-radius: 10px;
            background: #fff3cd;
            color: #856404;
            font-size: 11px;
            font-weight: bold;
        }


        .empty {
            text-align: center;
            padding: 35px;
            color: #777;
        }


        .expired-row {
            background: #fff5f5;
        }


        .soon-row {
            background: #fffaf0;
        }


        @media (max-width: 900px) {

            .summary-grid {
                grid-template-columns:
                    repeat(2, 1fr);
            }
        }


        @media (max-width: 700px) {

            .header {
                flex-direction: column;
                align-items: flex-start;
            }


            .summary-grid {
                grid-template-columns: 1fr;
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


    <!-- =========================================================
         HEADER
    ========================================================== -->

    <div class="header">

        <h1>
            Expiry Tracking
        </h1>

        <a
            href="index.php"
            class="back-button"
        >
            ← Back to Stock Management
        </a>

    </div>


    <!-- =========================================================
         MESSAGES
    ========================================================== -->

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
         SUMMARY
    ========================================================== -->

    <div class="summary-grid">


        <div class="summary-card">

            <h3>
                Total Batches
            </h3>

            <div class="summary-number">
                <?= $totalRecords ?>
            </div>

        </div>


        <div class="summary-card">

            <h3>
                Active Batches
            </h3>

            <div class="summary-number active">
                <?= $activeCount ?>
            </div>

        </div>


        <div class="summary-card">

            <h3>
                Expiring Within 30 Days
            </h3>

            <div class="summary-number soon">
                <?= $expiringSoonCount ?>
            </div>

        </div>


        <div class="summary-card">

            <h3>
                Expired
            </h3>

            <div class="summary-number expired">
                <?= $expiredCount ?>
            </div>

        </div>


    </div>


    <!-- =========================================================
         ADD EXPIRY RECORD
    ========================================================== -->

    <div class="card">

        <h2>
            Add Product Batch
        </h2>


        <form method="POST">

            <div class="form-grid">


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
                            >

                                <?= htmlspecialchars(
                                    $product["product_name"]
                                ) ?>

                                -

                                <?= htmlspecialchars(
                                    $product["sku"]
                                ) ?>

                            </option>

                        <?php endforeach; ?>


                    </select>

                </div>


                <div class="form-group">

                    <label for="batch_number">
                        Batch Number
                    </label>

                    <input
                        type="text"
                        name="batch_number"
                        id="batch_number"
                        placeholder="e.g. BATCH-001"
                        maxlength="100"
                        required
                    >

                </div>


                <div class="form-group">

                    <label for="expiry_date">
                        Expiry Date
                    </label>

                    <input
                        type="date"
                        name="expiry_date"
                        id="expiry_date"
                        required
                    >

                </div>


                <div class="form-group">

                    <label for="quantity">
                        Batch Quantity
                    </label>

                    <input
                        type="number"
                        name="quantity"
                        id="quantity"
                        min="0"
                        value="0"
                        required
                    >

                </div>


                <div class="form-group full">

                    <label for="notes">
                        Notes
                    </label>

                    <textarea
                        name="notes"
                        id="notes"
                        placeholder="Enter additional batch information..."
                    ></textarea>

                </div>


                <div class="form-group full">

                    <button
                        type="submit"
                        name="add_expiry"
                        class="submit-button"
                    >
                        Add Batch
                    </button>

                </div>


            </div>

        </form>

    </div>


    <!-- =========================================================
         EXPIRY RECORDS
    ========================================================== -->

    <div class="card">

        <h2>
            Expiry Records
        </h2>


        <div class="table-container">


            <?php if (empty($expiryRecords)): ?>

                <div class="empty">

                    No expiry records have been added yet.

                </div>

            <?php else: ?>


                <table>

                    <thead>

                        <tr>

                            <th>
                                Product
                            </th>

                            <th>
                                Batch Number
                            </th>

                            <th>
                                Expiry Date
                            </th>

                            <th>
                                Quantity
                            </th>

                            <th>
                                Status
                            </th>

                            <th>
                                Days Remaining
                            </th>

                            <th>
                                Added By
                            </th>

                            <th>
                                Added On
                            </th>

                        </tr>

                    </thead>


                    <tbody>


                    <?php foreach ($expiryRecords as $record): ?>


                        <?php

                        $expiryDate = new DateTime(
                            $record["expiry_date"]
                        );

                        $daysRemaining =
                            (int)$today->diff(
                                $expiryDate
                            )->format("%r%a");


                        $isExpiringSoon =
                            $record["status"] === "ACTIVE" &&
                            $daysRemaining >= 0 &&
                            $daysRemaining <= 30;


                        ?>


                        <tr
                            class="<?=
                                $record["status"] === "EXPIRED"
                                    ? "expired-row"
                                    : (
                                        $isExpiringSoon
                                            ? "soon-row"
                                            : ""
                                    )
                            ?>"
                        >


                            <td>

                                <?= htmlspecialchars(
                                    $record["product_name"]
                                ) ?>

                                <br>

                                <small>

                                    <?= htmlspecialchars(
                                        $record["sku"]
                                    ) ?>

                                </small>

                            </td>


                            <td>

                                <?= htmlspecialchars(
                                    $record["batch_number"]
                                ) ?>

                            </td>


                            <td>

                                <?= htmlspecialchars(
                                    $record["expiry_date"]
                                ) ?>


                                <?php if ($isExpiringSoon): ?>

                                    <span class="soon-badge">
                                        EXPIRING SOON
                                    </span>

                                <?php endif; ?>

                            </td>


                            <td>

                                <?= (int)$record["quantity"] ?>

                                <?= htmlspecialchars(
                                    $record["unit"]
                                ) ?>

                            </td>


                            <td>


                                <?php if (
                                    $record["status"] === "EXPIRED"
                                ): ?>

                                    <span class="status status-expired">
                                        EXPIRED
                                    </span>


                                <?php elseif (
                                    $record["status"] === "DEPLETED"
                                ): ?>

                                    <span class="status status-depleted">
                                        DEPLETED
                                    </span>


                                <?php else: ?>

                                    <span class="status status-active">
                                        ACTIVE
                                    </span>

                                <?php endif; ?>


                            </td>


                            <td>


                                <?php if (
                                    $record["status"] === "EXPIRED"
                                ): ?>

                                    <strong>
                                        <?= abs($daysRemaining) ?>
                                        days ago
                                    </strong>


                                <?php elseif (
                                    $record["status"] === "DEPLETED"
                                ): ?>

                                    -

                                <?php elseif (
                                    $daysRemaining === 0
                                ): ?>

                                    <strong>
                                        Expires today
                                    </strong>


                                <?php else: ?>

                                    <?= $daysRemaining ?>
                                    days

                                <?php endif; ?>


                            </td>


                            <td>

                                <?= htmlspecialchars(
                                    $record["created_by_name"]
                                ) ?>

                            </td>


                            <td>

                                <?= htmlspecialchars(
                                    $record["created_at"]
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

</body>

</html>