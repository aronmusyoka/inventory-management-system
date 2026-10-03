<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";

$isAdmin = ($_SESSION["role"] ?? "") === "admin";

if (!$isAdmin) {
    die("Access denied. Administrator privileges required.");
}

$message = "";
$error = "";

/*
|--------------------------------------------------------------------------
| Handle Opening Stock
|--------------------------------------------------------------------------
*/

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $product_id = (int)($_POST["product_id"] ?? 0);
    $quantity   = (int)($_POST["quantity"] ?? 0);
    $reason     = trim($_POST["reason"] ?? "");
    $notes      = trim($_POST["notes"] ?? "");

    if ($product_id <= 0) {

        $error = "Please select a product.";

    } elseif ($quantity <= 0) {

        $error = "Opening stock quantity must be greater than zero.";

    } elseif ($reason === "") {

        $error = "Please provide a reason.";

    } else {

        try {

            /*
            |--------------------------------------------------------------------------
            | Start Transaction
            |--------------------------------------------------------------------------
            */

            $pdo->beginTransaction();


            /*
            |--------------------------------------------------------------------------
            | Get Product and Lock Row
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
                AND status = 'active'
                FOR UPDATE
            ");

            $stmt->execute([$product_id]);

            $product = $stmt->fetch(PDO::FETCH_ASSOC);


            if (!$product) {

                throw new Exception("Product not found.");

            }


            /*
            |--------------------------------------------------------------------------
            | Current Stock
            |--------------------------------------------------------------------------
            */

            $stock_before = (int)$product["current_stock"];


            /*
            |--------------------------------------------------------------------------
            | Prevent Opening Stock Being Added to Existing Stock
            |--------------------------------------------------------------------------
            */

            if ($stock_before > 0) {

                throw new Exception(
                    "This product already has stock (" .
                    $stock_before .
                    " " .
                    $product["unit"] .
                    "). Opening stock cannot be added to it."
                );

            }


            /*
            |--------------------------------------------------------------------------
            | New Stock
            |--------------------------------------------------------------------------
            */

            $stock_after = $quantity;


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
                $stock_after,
                $product_id
            ]);


            /*
            |--------------------------------------------------------------------------
            | Generate Reference Number
            |--------------------------------------------------------------------------
            */

            $reference_number =
                "OPN-" .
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
            | Record Stock Movement
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                INSERT INTO stock_movements
                (
                    product_id,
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
                    'OPENING_STOCK',
                    ?,
                    ?,
                    ?,
                    ?,
                    ?,
                    ?,
                    ?
                )
            ");


            $user_id = (int)$_SESSION["user_id"];


            $stmt->execute([
                $product_id,
                $quantity,
                $stock_before,
                $stock_after,
                $reason,
                $notes,
                $user_id,
                $reference_number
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
                "Opening stock added successfully. " .
                $product["product_name"] .
                " now has " .
                $stock_after .
                " " .
                $product["unit"] .
                ". Reference: " .
                $reference_number;


        } catch (Exception $e) {

            /*
            |--------------------------------------------------------------------------
            | Rollback
            |--------------------------------------------------------------------------
            */

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $error = $e->getMessage();
        }
    }
}


/*
|--------------------------------------------------------------------------
| Load Active Products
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
    WHERE status = 'active'
    ORDER BY product_name ASC
");

$products = $stmt->fetchAll(PDO::FETCH_ASSOC);

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Opening Stock</title>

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
            max-width: 850px;
            margin: 40px auto;
            padding: 20px;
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

        .card {
            background: #fff;
            padding: 30px;
            border-radius: 10px;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.08);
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
            min-height: 100px;
            resize: vertical;
        }

        .product-info {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 15px;
            margin: 20px 0;
        }

        .info-box {
            padding: 15px;
            background: #f8f9fa;
            border: 1px solid #ddd;
            border-radius: 8px;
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
            font-size: 20px;
            font-weight: bold;
        }

        .warning {
            display: none;
            margin-top: 10px;
            margin-bottom: 20px;
            padding: 12px;
            border-radius: 6px;
            background: #fff3cd;
            border: 1px solid #ffeeba;
            color: #856404;
        }

        .message {
            padding: 14px;
            margin-bottom: 20px;
            border-radius: 6px;
            background: #d4edda;
            border: 1px solid #c3e6cb;
            color: #155724;
        }

        .error {
            padding: 14px;
            margin-bottom: 20px;
            border-radius: 6px;
            background: #f8d7da;
            border: 1px solid #f5c6cb;
            color: #721c24;
        }

        .btn {
            width: 100%;
            padding: 13px;
            border: none;
            border-radius: 6px;
            background: #007bff;
            color: white;
            font-size: 16px;
            cursor: pointer;
        }

        .btn:hover {
            background: #0056b3;
        }

        .btn:disabled {
            background: #999;
            cursor: not-allowed;
        }

        @media (max-width: 700px) {

            .container {
                margin: 20px auto;
                padding: 10px;
            }

            .card {
                padding: 20px;
            }

            .product-info {
                grid-template-columns: 1fr;
            }

        }

    </style>

</head>

<body>

<div class="container">

    <a href="index.php" class="back-link">
        ← Back to Stock Management
    </a>

    <div class="card">

        <h1>Opening Stock</h1>

        <div class="subtitle">
            Enter the initial stock quantity for products when setting up the inventory system.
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


        <form method="POST" id="openingStockForm">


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
                            data-stock="<?= (int)$product["current_stock"] ?>"
                            data-unit="<?= htmlspecialchars($product["unit"]) ?>"
                        >

                            <?= htmlspecialchars($product["product_name"]) ?>

                            -

                            <?= htmlspecialchars($product["sku"]) ?>

                        </option>

                    <?php endforeach; ?>

                </select>

            </div>


            <!-- Product Information -->

            <div class="product-info">

                <div class="info-box">

                    <span class="info-label">
                        Current Stock
                    </span>

                    <span
                        class="info-value"
                        id="currentStock"
                    >
                        0
                    </span>

                </div>


                <div class="info-box">

                    <span class="info-label">
                        Opening Quantity
                    </span>

                    <span
                        class="info-value"
                        id="openingPreview"
                    >
                        0
                    </span>

                </div>


                <div class="info-box">

                    <span class="info-label">
                        New Stock
                    </span>

                    <span
                        class="info-value"
                        id="newStock"
                    >
                        0
                    </span>

                </div>

            </div>


            <!-- Warning -->

            <div
                class="warning"
                id="stockWarning"
            >
                This product already has stock. Opening stock can only be
                entered when the current stock is zero.
            </div>


            <!-- Quantity -->

            <div class="form-group">

                <label for="quantity">
                    Opening Stock Quantity
                </label>

                <input
                    type="number"
                    name="quantity"
                    id="quantity"
                    min="1"
                    step="1"
                    required
                    placeholder="Enter opening stock quantity"
                >

            </div>


            <!-- Reason -->

            <div class="form-group">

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

                    <option value="Initial Inventory">
                        Initial Inventory
                    </option>

                    <option value="System Setup">
                        System Setup
                    </option>

                    <option value="Opening Balance">
                        Opening Balance
                    </option>

                    <option value="Migration from Previous System">
                        Migration from Previous System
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


            <!-- Submit -->

            <button
                type="submit"
                class="btn"
                id="submitBtn"
            >
                Add Opening Stock
            </button>

        </form>

    </div>

</div>


<script>

const productSelect =
    document.getElementById("product_id");

const quantityInput =
    document.getElementById("quantity");

const currentStock =
    document.getElementById("currentStock");

const openingPreview =
    document.getElementById("openingPreview");

const newStock =
    document.getElementById("newStock");

const stockWarning =
    document.getElementById("stockWarning");

const submitBtn =
    document.getElementById("submitBtn");


function updatePreview() {

    const selected =
        productSelect.options[
            productSelect.selectedIndex
        ];


    if (!selected || !selected.value) {

        currentStock.textContent = "0";

        openingPreview.textContent = "0";

        newStock.textContent = "0";

        stockWarning.style.display = "none";

        submitBtn.disabled = false;

        return;
    }


    const stock =
        parseInt(
            selected.dataset.stock || 0
        );


    const unit =
        selected.dataset.unit || "";


    const quantity =
        parseInt(
            quantityInput.value || 0
        );


    currentStock.textContent =
        stock + " " + unit;


    openingPreview.textContent =
        quantity + " " + unit;


    newStock.textContent =
        quantity + " " + unit;


    if (stock > 0) {

        stockWarning.style.display = "block";

        submitBtn.disabled = true;

    } else {

        stockWarning.style.display = "none";

        submitBtn.disabled = false;

    }

}


productSelect.addEventListener(
    "change",
    updatePreview
);


quantityInput.addEventListener(
    "input",
    updatePreview
);


</script>

</body>

</html>