<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";

if (($_SESSION["role"] ?? "") !== "admin") {
    die("Access denied. Only administrators can manage product units.");
}

$product_id = (int)($_GET["product_id"] ?? $_POST["product_id"] ?? 0);

if ($product_id <= 0) {
    die("Invalid product.");
}

/*
|--------------------------------------------------------------------------
| Helper
|--------------------------------------------------------------------------
*/
function redirectUnitPage($product_id, $type, $message)
{
    header(
        "Location: product_units.php?product_id=" .
        (int)$product_id .
        "&" . $type . "=" . urlencode($message)
    );
    exit;
}

/*
|--------------------------------------------------------------------------
| Load product
|--------------------------------------------------------------------------
*/
$stmt = $pdo->prepare("
    SELECT
        id,
        product_name,
        sku,
        barcode,
        unit,
        purchase_price,
        selling_price,
        wholesale_price,
        current_stock,
        status
    FROM products
    WHERE id = :id
    LIMIT 1
");

$stmt->execute([
    ":id" => $product_id
]);

$product = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$product) {
    die("Product not found.");
}

/*
|--------------------------------------------------------------------------
| Check whether product has stock history
|--------------------------------------------------------------------------
*/
function productHasStockHistory($pdo, $product_id)
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM stock_movements
        WHERE product_id = :product_id
    ");

    $stmt->execute([
        ":product_id" => $product_id
    ]);

    return ((int)$stmt->fetchColumn() > 0);
}

/*
|--------------------------------------------------------------------------
| Check expiry/batch stock
|--------------------------------------------------------------------------
*/
function productHasExpiryStock($pdo, $product_id)
{
    try {

        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM product_expiry
            WHERE product_id = :product_id
            AND quantity > 0
        ");

        $stmt->execute([
            ":product_id" => $product_id
        ]);

        return ((int)$stmt->fetchColumn() > 0);

    } catch (Exception $e) {

        return false;
    }
}

$has_stock_history = productHasStockHistory($pdo, $product_id);
$has_expiry_stock = productHasExpiryStock($pdo, $product_id);

$base_change_locked =
    ((float)$product["current_stock"] != 0.0) ||
    $has_stock_history ||
    $has_expiry_stock;

/*
|--------------------------------------------------------------------------
| ADD UNIT
|--------------------------------------------------------------------------
*/
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["add_unit"])) {

    $unit_name = trim($_POST["unit_name"] ?? "");
    $unit_label = trim($_POST["unit_label"] ?? "");
    $barcode = trim($_POST["barcode"] ?? "");

    $conversion_factor = (float)($_POST["conversion_factor"] ?? 0);

    $purchase_price = (float)($_POST["purchase_price"] ?? 0);
    $selling_price = (float)($_POST["selling_price"] ?? 0);
    $wholesale_price = (float)($_POST["wholesale_price"] ?? 0);

    $is_purchase_unit = isset($_POST["is_purchase_unit"]) ? 1 : 0;
    $is_sales_unit = isset($_POST["is_sales_unit"]) ? 1 : 0;

    if ($unit_name === "") {
        redirectUnitPage($product_id, "error", "unit_name");
    }

    if ($conversion_factor <= 0) {
        redirectUnitPage($product_id, "error", "conversion");
    }

    if (
        $purchase_price < 0 ||
        $selling_price < 0 ||
        $wholesale_price < 0
    ) {
        redirectUnitPage($product_id, "error", "price");
    }

    /*
    |--------------------------------------------------------------------------
    | Duplicate unit name
    |--------------------------------------------------------------------------
    */
    $check = $pdo->prepare("
        SELECT id
        FROM product_units
        WHERE product_id = :product_id
        AND LOWER(unit_name) = LOWER(:unit_name)
        LIMIT 1
    ");

    $check->execute([
        ":product_id" => $product_id,
        ":unit_name" => $unit_name
    ]);

    if ($check->fetch()) {
        redirectUnitPage($product_id, "error", "duplicate_unit");
    }

    /*
    |--------------------------------------------------------------------------
    | Duplicate barcode
    |--------------------------------------------------------------------------
    */
    if ($barcode !== "") {

        $check = $pdo->prepare("
            SELECT id
            FROM product_units
            WHERE barcode = :barcode
            LIMIT 1
        ");

        $check->execute([
            ":barcode" => $barcode
        ]);

        if ($check->fetch()) {
            redirectUnitPage($product_id, "error", "duplicate_barcode");
        }

        /*
        |--------------------------------------------------------------------------
        | Prevent conflict with product barcode
        |--------------------------------------------------------------------------
        */
        if (
            !empty($product["barcode"]) &&
            $barcode === $product["barcode"]
        ) {

            $check = $pdo->prepare("
                SELECT id
                FROM product_units
                WHERE product_id = :product_id
                AND barcode = :barcode
                LIMIT 1
            ");

            $check->execute([
                ":product_id" => $product_id,
                ":barcode" => $barcode
            ]);

            if ($check->fetch()) {
                redirectUnitPage($product_id, "error", "duplicate_barcode");
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Insert unit
    |--------------------------------------------------------------------------
    */
    $stmt = $pdo->prepare("
        INSERT INTO product_units (
            product_id,
            unit_name,
            unit_label,
            barcode,
            conversion_factor,
            purchase_price,
            selling_price,
            wholesale_price,
            is_base_unit,
            is_purchase_unit,
            is_sales_unit,
            status
        )
        VALUES (
            :product_id,
            :unit_name,
            :unit_label,
            :barcode,
            :conversion_factor,
            :purchase_price,
            :selling_price,
            :wholesale_price,
            0,
            :is_purchase_unit,
            :is_sales_unit,
            'active'
        )
    ");

    $stmt->execute([
        ":product_id" => $product_id,
        ":unit_name" => $unit_name,
        ":unit_label" => $unit_label !== "" ? $unit_label : null,
        ":barcode" => $barcode !== "" ? $barcode : null,
        ":conversion_factor" => $conversion_factor,
        ":purchase_price" => $purchase_price,
        ":selling_price" => $selling_price,
        ":wholesale_price" => $wholesale_price,
        ":is_purchase_unit" => $is_purchase_unit,
        ":is_sales_unit" => $is_sales_unit
    ]);

    redirectUnitPage($product_id, "success", "added");
}

/*
|--------------------------------------------------------------------------
| EDIT UNIT
|--------------------------------------------------------------------------
*/
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["edit_unit"])) {

    $unit_id = (int)($_POST["unit_id"] ?? 0);

    $unit_name = trim($_POST["unit_name"] ?? "");
    $unit_label = trim($_POST["unit_label"] ?? "");
    $barcode = trim($_POST["barcode"] ?? "");

    $conversion_factor = (float)($_POST["conversion_factor"] ?? 0);

    $purchase_price = (float)($_POST["purchase_price"] ?? 0);
    $selling_price = (float)($_POST["selling_price"] ?? 0);
    $wholesale_price = (float)($_POST["wholesale_price"] ?? 0);

    $is_purchase_unit = isset($_POST["is_purchase_unit"]) ? 1 : 0;
    $is_sales_unit = isset($_POST["is_sales_unit"]) ? 1 : 0;

    if ($unit_id <= 0) {
        redirectUnitPage($product_id, "error", "invalid_unit");
    }

    if ($unit_name === "") {
        redirectUnitPage($product_id, "error", "unit_name");
    }

    if ($conversion_factor <= 0) {
        redirectUnitPage($product_id, "error", "conversion");
    }

    if (
        $purchase_price < 0 ||
        $selling_price < 0 ||
        $wholesale_price < 0
    ) {
        redirectUnitPage($product_id, "error", "price");
    }

    /*
    |--------------------------------------------------------------------------
    | Get existing unit
    |--------------------------------------------------------------------------
    */
    $stmt = $pdo->prepare("
        SELECT *
        FROM product_units
        WHERE id = :id
        AND product_id = :product_id
        LIMIT 1
    ");

    $stmt->execute([
        ":id" => $unit_id,
        ":product_id" => $product_id
    ]);

    $existing = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$existing) {
        redirectUnitPage($product_id, "error", "invalid_unit");
    }

    /*
    |--------------------------------------------------------------------------
    | Duplicate unit name
    |--------------------------------------------------------------------------
    */
    $check = $pdo->prepare("
        SELECT id
        FROM product_units
        WHERE product_id = :product_id
        AND LOWER(unit_name) = LOWER(:unit_name)
        AND id <> :id
        LIMIT 1
    ");

    $check->execute([
        ":product_id" => $product_id,
        ":unit_name" => $unit_name,
        ":id" => $unit_id
    ]);

    if ($check->fetch()) {
        redirectUnitPage($product_id, "error", "duplicate_unit");
    }

    /*
    |--------------------------------------------------------------------------
    | Duplicate barcode
    |--------------------------------------------------------------------------
    */
    if ($barcode !== "") {

        $check = $pdo->prepare("
            SELECT id
            FROM product_units
            WHERE barcode = :barcode
            AND id <> :id
            LIMIT 1
        ");

        $check->execute([
            ":barcode" => $barcode,
            ":id" => $unit_id
        ]);

        if ($check->fetch()) {
            redirectUnitPage($product_id, "error", "duplicate_barcode");
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Protect conversion factor after stock history
    |--------------------------------------------------------------------------
    */
    $conversion_changed =
        abs(
            (float)$existing["conversion_factor"] -
            $conversion_factor
        ) > 0.0000001;

    if ($conversion_changed && $has_stock_history) {
        redirectUnitPage(
            $product_id,
            "error",
            "conversion_locked"
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Update unit
    |--------------------------------------------------------------------------
    */
    $stmt = $pdo->prepare("
        UPDATE product_units
        SET
            unit_name = :unit_name,
            unit_label = :unit_label,
            barcode = :barcode,
            conversion_factor = :conversion_factor,
            purchase_price = :purchase_price,
            selling_price = :selling_price,
            wholesale_price = :wholesale_price,
            is_purchase_unit = :is_purchase_unit,
            is_sales_unit = :is_sales_unit
        WHERE id = :id
        AND product_id = :product_id
    ");

    $stmt->execute([
        ":unit_name" => $unit_name,
        ":unit_label" => $unit_label !== "" ? $unit_label : null,
        ":barcode" => $barcode !== "" ? $barcode : null,
        ":conversion_factor" => $conversion_factor,
        ":purchase_price" => $purchase_price,
        ":selling_price" => $selling_price,
        ":wholesale_price" => $wholesale_price,
        ":is_purchase_unit" => $is_purchase_unit,
        ":is_sales_unit" => $is_sales_unit,
        ":id" => $unit_id,
        ":product_id" => $product_id
    ]);

    /*
    |--------------------------------------------------------------------------
    | If editing base unit, synchronize products table
    |--------------------------------------------------------------------------
    */
    if ((int)$existing["is_base_unit"] === 1) {

        $stmt = $pdo->prepare("
            UPDATE products
            SET
                unit = :unit,
                purchase_price = :purchase_price,
                selling_price = :selling_price,
                wholesale_price = :wholesale_price
            WHERE id = :product_id
        ");

        $stmt->execute([
            ":unit" => $unit_name,
            ":purchase_price" => $purchase_price,
            ":selling_price" => $selling_price,
            ":wholesale_price" => $wholesale_price,
            ":product_id" => $product_id
        ]);
    }

    redirectUnitPage($product_id, "success", "updated");
}

/*
|--------------------------------------------------------------------------
| SET BASE UNIT
|--------------------------------------------------------------------------
*/
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["set_base_unit"])) {

    $unit_id = (int)($_POST["unit_id"] ?? 0);

    if ($unit_id <= 0) {
        redirectUnitPage($product_id, "error", "invalid_unit");
    }

    /*
    |--------------------------------------------------------------------------
    | Base change safety check
    |--------------------------------------------------------------------------
    */
    if ($base_change_locked) {
        redirectUnitPage(
            $product_id,
            "error",
            "base_locked"
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Load selected unit
    |--------------------------------------------------------------------------
    */
    $stmt = $pdo->prepare("
        SELECT *
        FROM product_units
        WHERE id = :id
        AND product_id = :product_id
        AND status = 'active'
        LIMIT 1
    ");

    $stmt->execute([
        ":id" => $unit_id,
        ":product_id" => $product_id
    ]);

    $new_base = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$new_base) {
        redirectUnitPage($product_id, "error", "invalid_unit");
    }

    $old_base_factor = 1.0;
    $new_base_factor = (float)$new_base["conversion_factor"];

    if ($new_base_factor <= 0) {
        redirectUnitPage($product_id, "error", "conversion");
    }

    try {

        $pdo->beginTransaction();

        /*
        |--------------------------------------------------------------------------
        | Rescale every unit
        |
        | Example:
        |
        | Old base = Piece
        | Box = 50 Pieces
        | Carton = 1000 Pieces
        |
        | New base = Box
        |
        | Box = 1
        | Carton = 20
        | Piece = 0.02
        |--------------------------------------------------------------------------
        */

        $stmt = $pdo->prepare("
            SELECT id, conversion_factor
            FROM product_units
            WHERE product_id = :product_id
            FOR UPDATE
        ");

        $stmt->execute([
            ":product_id" => $product_id
        ]);

        $all_units = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($all_units as $u) {

            $old_factor = (float)$u["conversion_factor"];

            $new_factor = $old_factor / $new_base_factor;

            $update = $pdo->prepare("
                UPDATE product_units
                SET conversion_factor = :conversion_factor
                WHERE id = :id
                AND product_id = :product_id
            ");

            $update->execute([
                ":conversion_factor" => $new_factor,
                ":id" => $u["id"],
                ":product_id" => $product_id
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Set new base
        |--------------------------------------------------------------------------
        */
        $stmt = $pdo->prepare("
            UPDATE product_units
            SET is_base_unit = 0
            WHERE product_id = :product_id
        ");

        $stmt->execute([
            ":product_id" => $product_id
        ]);

        $stmt = $pdo->prepare("
            UPDATE product_units
            SET
                is_base_unit = 1,
                conversion_factor = 1.0000
            WHERE id = :id
            AND product_id = :product_id
        ");

        $stmt->execute([
            ":id" => $unit_id,
            ":product_id" => $product_id
        ]);

        /*
        |--------------------------------------------------------------------------
        | Synchronize products table
        |--------------------------------------------------------------------------
        */
        $stmt = $pdo->prepare("
            UPDATE products
            SET
                unit = :unit,
                purchase_price = :purchase_price,
                selling_price = :selling_price,
                wholesale_price = :wholesale_price
            WHERE id = :product_id
        ");

        $stmt->execute([
            ":unit" => $new_base["unit_name"],
            ":purchase_price" => $new_base["purchase_price"],
            ":selling_price" => $new_base["selling_price"],
            ":wholesale_price" => $new_base["wholesale_price"],
            ":product_id" => $product_id
        ]);

        $pdo->commit();

    } catch (Exception $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        redirectUnitPage(
            $product_id,
            "error",
            "base_change_failed"
        );
    }

    redirectUnitPage(
        $product_id,
        "success",
        "base_changed"
    );
}

/*
|--------------------------------------------------------------------------
| TOGGLE UNIT STATUS
|--------------------------------------------------------------------------
*/
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["toggle_unit"])) {

    $unit_id = (int)($_POST["unit_id"] ?? 0);

    if ($unit_id <= 0) {
        redirectUnitPage($product_id, "error", "invalid_unit");
    }

    $stmt = $pdo->prepare("
        SELECT id, is_base_unit, status
        FROM product_units
        WHERE id = :id
        AND product_id = :product_id
        LIMIT 1
    ");

    $stmt->execute([
        ":id" => $unit_id,
        ":product_id" => $product_id
    ]);

    $unit = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$unit) {
        redirectUnitPage($product_id, "error", "invalid_unit");
    }

    if ((int)$unit["is_base_unit"] === 1) {
        redirectUnitPage(
            $product_id,
            "error",
            "base_status"
        );
    }

    $new_status =
        $unit["status"] === "active"
            ? "inactive"
            : "active";

    $stmt = $pdo->prepare("
        UPDATE product_units
        SET status = :status
        WHERE id = :id
        AND product_id = :product_id
    ");

    $stmt->execute([
        ":status" => $new_status,
        ":id" => $unit_id,
        ":product_id" => $product_id
    ]);

    redirectUnitPage(
        $product_id,
        "success",
        $new_status === "active"
            ? "activated"
            : "deactivated"
    );
}

/*
|--------------------------------------------------------------------------
| LOAD UNITS
|--------------------------------------------------------------------------
*/
$stmt = $pdo->prepare("
    SELECT
        id,
        unit_name,
        unit_label,
        barcode,
        conversion_factor,
        purchase_price,
        selling_price,
        wholesale_price,
        is_base_unit,
        is_purchase_unit,
        is_sales_unit,
        status
    FROM product_units
    WHERE product_id = :product_id
    ORDER BY
        is_base_unit DESC,
        conversion_factor ASC,
        unit_name ASC
");

$stmt->execute([
    ":product_id" => $product_id
]);

$units = $stmt->fetchAll(PDO::FETCH_ASSOC);

$success = $_GET["success"] ?? "";
$error = $_GET["error"] ?? "";

?>
<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">

<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Product Units</title>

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

.container {
    width: 95%;
    max-width: 1500px;
    margin: 30px auto;
}

.header,
.card {
    background: white;
    padding: 25px;
    border-radius: 10px;
    margin-bottom: 20px;
    box-shadow: 0 2px 8px rgba(0,0,0,0.08);
}

.header h1 {
    margin: 0 0 10px;
}

.product-info {
    display: grid;
    grid-template-columns:
        repeat(auto-fit, minmax(180px, 1fr));
    gap: 15px;
    margin-top: 20px;
}

.info-box {
    background: #f8f9fa;
    padding: 15px;
    border-radius: 8px;
}

.info-box strong {
    display: block;
    margin-bottom: 5px;
}

.form-grid {
    display: grid;
    grid-template-columns:
        repeat(auto-fit, minmax(220px, 1fr));
    gap: 15px;
}

.form-group {
    display: flex;
    flex-direction: column;
}

.form-group label {
    font-weight: bold;
    margin-bottom: 6px;
}

input[type="text"],
input[type="number"] {
    padding: 10px;
    border: 1px solid #ccc;
    border-radius: 6px;
    width: 100%;
}

.checkbox-row {
    display: flex;
    gap: 20px;
    align-items: center;
    margin-top: 15px;
    flex-wrap: wrap;
}

.checkbox-row label {
    font-weight: normal;
}

.btn {
    display: inline-block;
    padding: 9px 14px;
    border: none;
    border-radius: 6px;
    text-decoration: none;
    cursor: pointer;
    font-size: 13px;
}

.btn-primary {
    background: #2563eb;
    color: white;
}

.btn-secondary {
    background: #6b7280;
    color: white;
}

.btn-success {
    background: #16a34a;
    color: white;
}

.btn-danger {
    background: #dc2626;
    color: white;
}

.btn-warning {
    background: #d97706;
    color: white;
}

.btn-small {
    padding: 7px 10px;
    font-size: 12px;
}

.button-row {
    margin-top: 20px;
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
}

.message {
    padding: 12px 15px;
    border-radius: 6px;
    margin-bottom: 20px;
}

.success {
    background: #dcfce7;
    color: #166534;
}

.error {
    background: #fee2e2;
    color: #991b1b;
}

.notice {
    background: #fff7ed;
    color: #9a3412;
    padding: 14px;
    border-radius: 7px;
    margin-bottom: 20px;
}

.locked {
    background: #fef2f2;
    color: #991b1b;
    padding: 14px;
    border-radius: 7px;
    margin-top: 15px;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 1200px;
}

th,
td {
    padding: 12px;
    border-bottom: 1px solid #ddd;
    text-align: left;
    vertical-align: middle;
}

th {
    background: #f8f9fa;
}

.table-wrapper {
    overflow-x: auto;
}

.badge {
    display: inline-block;
    padding: 5px 8px;
    border-radius: 5px;
    font-size: 11px;
    font-weight: bold;
}

.badge-base {
    background: #dbeafe;
    color: #1e40af;
}

.badge-active {
    background: #dcfce7;
    color: #166534;
}

.badge-inactive {
    background: #fee2e2;
    color: #991b1b;
}

.badge-purchase {
    background: #fef3c7;
    color: #92400e;
}

.badge-sales {
    background: #ede9fe;
    color: #5b21b6;
}

.back-link {
    margin-bottom: 15px;
}

.back-link a {
    text-decoration: none;
    color: #2563eb;
}

.action-group {
    display: flex;
    gap: 6px;
    flex-wrap: wrap;
}

.edit-panel {
    display: none;
    background: #f8fafc;
    padding: 20px;
    margin-top: 10px;
    border-radius: 8px;
    border: 1px solid #e5e7eb;
}

.edit-panel.show {
    display: block;
}

.small-text {
    font-size: 12px;
    color: #666;
}

</style>

</head>

<body>

<div class="container">

<div class="back-link">
    <a href="index.php">← Back to Products</a>
</div>

<div class="header">

<h1>📦 Product Units</h1>

<p>
Configure all purchasing and selling units for this product.
</p>

<div class="product-info">

<div class="info-box">
<strong>Product</strong>
<?php echo htmlspecialchars($product["product_name"]); ?>
</div>

<div class="info-box">
<strong>SKU</strong>
<?php echo htmlspecialchars($product["sku"]); ?>
</div>

<div class="info-box">
<strong>Base Stock Unit</strong>
<?php echo htmlspecialchars($product["unit"]); ?>
</div>

<div class="info-box">
<strong>Current Stock</strong>
<?php echo number_format((float)$product["current_stock"], 4); ?>
<?php echo " " . htmlspecialchars($product["unit"]); ?>
</div>

</div>

</div>

<?php if ($success === "added"): ?>

<div class="message success">
Unit added successfully.
</div>

<?php elseif ($success === "updated"): ?>

<div class="message success">
Unit updated successfully.
</div>

<?php elseif ($success === "base_changed"): ?>

<div class="message success">
Base stock unit changed successfully.
Conversion factors were recalculated automatically.
</div>

<?php elseif ($success === "activated"): ?>

<div class="message success">
Unit activated successfully.
</div>

<?php elseif ($success === "deactivated"): ?>

<div class="message success">
Unit deactivated successfully.
</div>

<?php endif; ?>


<?php if ($error === "unit_name"): ?>

<div class="message error">
Please enter a unit name.
</div>

<?php elseif ($error === "conversion"): ?>

<div class="message error">
Conversion factor must be greater than zero.
</div>

<?php elseif ($error === "price"): ?>

<div class="message error">
Prices cannot be negative.
</div>

<?php elseif ($error === "duplicate_unit"): ?>

<div class="message error">
This unit already exists for this product.
</div>

<?php elseif ($error === "duplicate_barcode"): ?>

<div class="message error">
This barcode is already assigned to another unit.
</div>

<?php elseif ($error === "conversion_locked"): ?>

<div class="message error">
The conversion factor cannot be changed after stock history exists for this product.
</div>

<?php elseif ($error === "base_locked"): ?>

<div class="message error">
The base unit cannot be changed because this product already has stock or stock history.
</div>

<?php elseif ($error === "base_status"): ?>

<div class="message error">
The base unit cannot be deactivated.
</div>

<?php elseif ($error === "base_unit"): ?>

<div class="message error">
The base unit cannot be deactivated.
</div>

<?php elseif ($error === "base_change_failed"): ?>

<div class="message error">
The base unit could not be changed. No changes were saved.
</div>

<?php elseif ($error === "invalid_unit"): ?>

<div class="message error">
Invalid unit selected.
</div>

<?php endif; ?>


<?php if ($base_change_locked): ?>

<div class="notice">

<strong>Base Unit Protection:</strong>

This product already has stock or stock history.

The current base unit is therefore locked to protect existing stock records.

You can still edit prices, labels, barcodes and purchasing/sales settings.

</div>

<?php else: ?>

<div class="notice">

<strong>Base Unit:</strong>

Because this product has no stock history yet, you can safely change the base stock unit.

When the base unit changes, all conversion factors will automatically be recalculated.

</div>

<?php endif; ?>


<div class="card">

<h2>➕ Add Packaging / Selling Unit</h2>

<p class="small-text">
Conversion factor means how many base units are contained in one of this unit.
</p>

<form method="POST"
      action="product_units.php?product_id=<?php echo $product_id; ?>">

<input type="hidden"
       name="product_id"
       value="<?php echo $product_id; ?>">

<div class="form-grid">

<div class="form-group">

<label>Unit Name *</label>

<input
    type="text"
    name="unit_name"
    placeholder="Example: Crate"
    required>

</div>

<div class="form-group">

<label>Unit Label</label>

<input
    type="text"
    name="unit_label"
    placeholder="Example: 24 Bottles">

</div>

<div class="form-group">

<label>Unit Barcode</label>

<input
    type="text"
    name="barcode"
    placeholder="Barcode for this unit">

</div>

<div class="form-group">

<label>Conversion Factor *</label>

<input
    type="number"
    name="conversion_factor"
    step="0.0001"
    min="0.0001"
    placeholder="Example: 24"
    required>

</div>

<div class="form-group">

<label>Purchase Price</label>

<input
    type="number"
    name="purchase_price"
    step="0.01"
    min="0"
    value="0.00">

</div>

<div class="form-group">

<label>Selling Price</label>

<input
    type="number"
    name="selling_price"
    step="0.01"
    min="0"
    value="0.00">

</div>

<div class="form-group">

<label>Wholesale Price</label>

<input
    type="number"
    name="wholesale_price"
    step="0.01"
    min="0"
    value="0.00">

</div>

</div>

<div class="checkbox-row">

<label>
<input
    type="checkbox"
    name="is_purchase_unit"
    value="1">

Allow for Purchasing
</label>

<label>
<input
    type="checkbox"
    name="is_sales_unit"
    value="1">

Allow for Sales
</label>

</div>

<div class="button-row">

<button
    type="submit"
    name="add_unit"
    class="btn btn-primary">

+ Add Unit

</button>

</div>

</form>

</div>


<div class="card">

<h2>📋 Configured Units</h2>

<?php if (count($units) > 0): ?>

<div class="table-wrapper">

<table>

<thead>

<tr>

<th>Unit</th>
<th>Label</th>
<th>Barcode</th>
<th>Conversion</th>
<th>Purchase Price</th>
<th>Selling Price</th>
<th>Wholesale Price</th>
<th>Purchase</th>
<th>Sales</th>
<th>Status</th>
<th>Actions</th>

</tr>

</thead>

<tbody>

<?php foreach ($units as $unit): ?>

<tr>

<td>

<strong>
<?php echo htmlspecialchars($unit["unit_name"]); ?>
</strong>

<?php if ((int)$unit["is_base_unit"] === 1): ?>

<br>

<span class="badge badge-base">
BASE UNIT
</span>

<?php endif; ?>

</td>

<td>
<?php echo htmlspecialchars($unit["unit_label"] ?? ""); ?>
</td>

<td>
<?php echo htmlspecialchars($unit["barcode"] ?? ""); ?>
</td>

<td>

<?php echo number_format(
    (float)$unit["conversion_factor"],
    4
); ?>

<?php echo " " . htmlspecialchars($product["unit"]); ?>

</td>

<td>
KSh <?php echo number_format(
    (float)$unit["purchase_price"],
    2
); ?>
</td>

<td>
KSh <?php echo number_format(
    (float)$unit["selling_price"],
    2
); ?>
</td>

<td>
KSh <?php echo number_format(
    (float)$unit["wholesale_price"],
    2
); ?>
</td>

<td>

<?php if ((int)$unit["is_purchase_unit"] === 1): ?>

<span class="badge badge-purchase">
YES
</span>

<?php else: ?>

No

<?php endif; ?>

</td>

<td>

<?php if ((int)$unit["is_sales_unit"] === 1): ?>

<span class="badge badge-sales">
YES
</span>

<?php else: ?>

No

<?php endif; ?>

</td>

<td>

<?php if ($unit["status"] === "active"): ?>

<span class="badge badge-active">
ACTIVE
</span>

<?php else: ?>

<span class="badge badge-inactive">
INACTIVE
</span>

<?php endif; ?>

</td>

<td>

<div class="action-group">

<button
    type="button"
    class="btn btn-secondary btn-small"
    onclick="toggleEdit(<?php echo (int)$unit["id"]; ?>)">

Edit

</button>


<?php if (
    (int)$unit["is_base_unit"] !== 1 &&
    $unit["status"] === "active"
): ?>

<?php if (!$base_change_locked): ?>

<form
    method="POST"
    action="product_units.php?product_id=<?php echo $product_id; ?>"
    onsubmit="return confirm('Set <?php echo htmlspecialchars($unit["unit_name"], ENT_QUOTES); ?> as the base stock unit?');">

<input
    type="hidden"
    name="product_id"
    value="<?php echo $product_id; ?>">

<input
    type="hidden"
    name="unit_id"
    value="<?php echo (int)$unit["id"]; ?>">

<button
    type="submit"
    name="set_base_unit"
    class="btn btn-warning btn-small">

Set Base

</button>

</form>

<?php endif; ?>


<form
    method="POST"
    action="product_units.php?product_id=<?php echo $product_id; ?>"
    onsubmit="return confirm('Deactivate this unit?');">

<input
    type="hidden"
    name="product_id"
    value="<?php echo $product_id; ?>">

<input
    type="hidden"
    name="unit_id"
    value="<?php echo (int)$unit["id"]; ?>">

<button
    type="submit"
    name="toggle_unit"
    class="btn btn-danger btn-small">

Deactivate

</button>

</form>

<?php elseif (
    (int)$unit["is_base_unit"] !== 1 &&
    $unit["status"] === "inactive"
): ?>

<form
    method="POST"
    action="product_units.php?product_id=<?php echo $product_id; ?>">

<input
    type="hidden"
    name="product_id"
    value="<?php echo $product_id; ?>">

<input
    type="hidden"
    name="unit_id"
    value="<?php echo (int)$unit["id"]; ?>">

<button
    type="submit"
    name="toggle_unit"
    class="btn btn-success btn-small">

Activate

</button>

</form>

<?php endif; ?>

</div>


<div
    id="edit-<?php echo (int)$unit["id"]; ?>"
    class="edit-panel">

<form
    method="POST"
    action="product_units.php?product_id=<?php echo $product_id; ?>">

<input
    type="hidden"
    name="product_id"
    value="<?php echo $product_id; ?>">

<input
    type="hidden"
    name="unit_id"
    value="<?php echo (int)$unit["id"]; ?>">


<div class="form-grid">

<div class="form-group">

<label>Unit Name</label>

<input
    type="text"
    name="unit_name"
    value="<?php echo htmlspecialchars($unit["unit_name"]); ?>"
    required>

</div>


<div class="form-group">

<label>Unit Label</label>

<input
    type="text"
    name="unit_label"
    value="<?php echo htmlspecialchars($unit["unit_label"] ?? ""); ?>">

</div>


<div class="form-group">

<label>Barcode</label>

<input
    type="text"
    name="barcode"
    value="<?php echo htmlspecialchars($unit["barcode"] ?? ""); ?>">

</div>


<div class="form-group">

<label>Conversion Factor</label>

<input
    type="number"
    name="conversion_factor"
    step="0.0001"
    min="0.0001"
    value="<?php echo htmlspecialchars($unit["conversion_factor"]); ?>"
    <?php echo $has_stock_history ? "readonly" : ""; ?>>

<?php if ($has_stock_history): ?>

<span class="small-text">
Locked because stock history exists.
</span>

<?php endif; ?>

</div>


<div class="form-group">

<label>Purchase Price</label>

<input
    type="number"
    name="purchase_price"
    step="0.01"
    min="0"
    value="<?php echo htmlspecialchars($unit["purchase_price"]); ?>">

</div>


<div class="form-group">

<label>Selling Price</label>

<input
    type="number"
    name="selling_price"
    step="0.01"
    min="0"
    value="<?php echo htmlspecialchars($unit["selling_price"]); ?>">

</div>


<div class="form-group">

<label>Wholesale Price</label>

<input
    type="number"
    name="wholesale_price"
    step="0.01"
    min="0"
    value="<?php echo htmlspecialchars($unit["wholesale_price"]); ?>">

</div>

</div>


<div class="checkbox-row">

<label>

<input
    type="checkbox"
    name="is_purchase_unit"
    value="1"
    <?php echo (int)$unit["is_purchase_unit"] === 1 ? "checked" : ""; ?>>

Allow for Purchasing

</label>


<label>

<input
    type="checkbox"
    name="is_sales_unit"
    value="1"
    <?php echo (int)$unit["is_sales_unit"] === 1 ? "checked" : ""; ?>>

Allow for Sales

</label>

</div>


<div class="button-row">

<button
    type="submit"
    name="edit_unit"
    class="btn btn-primary">

Save Changes

</button>

<button
    type="button"
    class="btn btn-secondary"
    onclick="toggleEdit(<?php echo (int)$unit["id"]; ?>)">

Cancel

</button>

</div>

</form>

</div>

</td>

</tr>

<?php endforeach; ?>

</tbody>

</table>

</div>

<?php else: ?>

<p>
No units have been configured yet.
</p>

<?php endif; ?>

</div>

</div>


<script>

function toggleEdit(id)
{
    const panel = document.getElementById("edit-" + id);

    if (!panel) {
        return;
    }

    if (panel.classList.contains("show")) {

        panel.classList.remove("show");

    } else {

        panel.classList.add("show");

        panel.scrollIntoView({
            behavior: "smooth",
            block: "center"
        });
    }
}

</script>

</body>

</html>