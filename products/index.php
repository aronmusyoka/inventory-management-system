<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";


// =====================================================
// HANDLE ADD PRODUCT
// =====================================================

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["add_product"])) {

    if ($_SESSION["role"] !== "admin") {
        header("Location: index.php?error=permission");
        exit;
    }

    $sku = trim($_POST["sku"] ?? "");
    $barcode = trim($_POST["barcode"] ?? "");
    $product_name = trim($_POST["product_name"] ?? "");
    $supplier_id = !empty($_POST["supplier_id"])
    ? (int)$_POST["supplier_id"]
    : null;
    $category_id = (int) ($_POST["category_id"] ?? 0);
    $brand = trim($_POST["brand"] ?? "");
    $description = trim($_POST["description"] ?? "");
    $unit = trim($_POST["unit"] ?? "Piece");

    $purchase_price = (float) ($_POST["purchase_price"] ?? 0);
    $selling_price = (float) ($_POST["selling_price"] ?? 0);
    $wholesale_price = (float) ($_POST["wholesale_price"] ?? 0);

    $minimum_stock = (float) ($_POST["minimum_stock"] ?? 0);

    $tax_rate = (float) ($_POST["tax_rate"] ?? 0);

    $expiry_date = trim($_POST["expiry_date"] ?? "");

    if (
        $sku === "" ||
        $product_name === "" ||
        $category_id <= 0 ||
        $unit === ""
    ) {
        header("Location: index.php?error=empty");
        exit;
    }


    // Check SKU
    $check = $pdo->prepare(
        "SELECT id FROM products WHERE sku = :sku LIMIT 1"
    );

    $check->execute([
        ":sku" => $sku
    ]);

    if ($check->fetch()) {
        header("Location: index.php?error=sku");
        exit;
    }


    // Check barcode
    if ($barcode !== "") {

        $check = $pdo->prepare(
            "SELECT id FROM products
             WHERE barcode = :barcode
             LIMIT 1"
        );

        $check->execute([
            ":barcode" => $barcode
        ]);

        if ($check->fetch()) {
            header("Location: index.php?error=barcode");
            exit;
        }
    }


    // Product image
    $product_image = null;

    if (
        isset($_FILES["product_image"]) &&
        $_FILES["product_image"]["error"] === UPLOAD_ERR_OK
    ) {

        $allowed_extensions = [
            "jpg",
            "jpeg",
            "png",
            "webp"
        ];

        $file_name = $_FILES["product_image"]["name"];
        $file_tmp = $_FILES["product_image"]["tmp_name"];
        $file_size = $_FILES["product_image"]["size"];

        $extension = strtolower(
            pathinfo($file_name, PATHINFO_EXTENSION)
        );


        if (!in_array($extension, $allowed_extensions, true)) {
            header("Location: index.php?error=image");
            exit;
        }


        if ($file_size > 5 * 1024 * 1024) {
            header("Location: index.php?error=image_size");
            exit;
        }


        $upload_directory = __DIR__ . "/uploads/";

        if (!is_dir($upload_directory)) {
            mkdir($upload_directory, 0755, true);
        }


        $new_file_name =
            uniqid("product_", true) .
            "." .
            $extension;


        if (
            !move_uploaded_file(
                $file_tmp,
                $upload_directory . $new_file_name
            )
        ) {
            header("Location: index.php?error=image_upload");
            exit;
        }


        $product_image = $new_file_name;
    }


    // Insert product
    $stmt = $pdo->prepare(
        "INSERT INTO products (
            sku,
            barcode,
            product_name,
            category_id,
            supplier_id,
            brand,
            description,
            unit,
            purchase_price,
            selling_price,
            wholesale_price,
            minimum_stock,
            current_stock,
            tax_rate,
            expiry_date,
            product_image,
            status
        )
        VALUES (
            :sku,
            :barcode,
            :product_name,
            :category_id,
            :supplier_id
,           :brand,
            :description,
            :unit,
            :purchase_price,
            :selling_price,
            :wholesale_price,
            :minimum_stock,
            0,
            :tax_rate,
            :expiry_date,
            :product_image,
            'active'
        )"
    );


    $stmt->execute([
        ":sku" => $sku,
        ":barcode" => $barcode !== "" ? $barcode : null,
        ":product_name" => $product_name,
        ":category_id" => $category_id,
        ":supplier_id" => $supplier_id,
        ":brand" => $brand !== "" ? $brand : null,
        ":description" => $description !== "" ? $description : null,
        ":unit" => $unit,
        ":purchase_price" => $purchase_price,
        ":selling_price" => $selling_price,
        ":wholesale_price" => $wholesale_price,
        ":minimum_stock" => $minimum_stock,
        ":tax_rate" => $tax_rate,
        ":expiry_date" => $expiry_date !== "" ? $expiry_date : null,
        ":product_image" => $product_image
    ]);

    /*
     * UNIT CONVERSION INTEGRATION
     * Every new product automatically gets its selected unit
     * as the base unit in product_units.
     */
    $newProductId = (int) $pdo->lastInsertId();

    $unitStmt = $pdo->prepare(
        "INSERT INTO product_units (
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
            1.0000,
            :purchase_price,
            :selling_price,
            :wholesale_price,
            1,
            1,
            1,
            'active'
        )"
    );

    $unitStmt->execute([
        ":product_id" => $newProductId,
        ":unit_name" => $unit,
        ":unit_label" => $unit,
        ":barcode" => $barcode !== "" ? $barcode : null,
        ":purchase_price" => $purchase_price,
        ":selling_price" => $selling_price,
        ":wholesale_price" => $wholesale_price
    ]);


    header("Location: index.php?success=added");
    exit;
}



// =====================================================
// HANDLE EDIT PRODUCT
// =====================================================

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["edit_product"])) {

    if ($_SESSION["role"] !== "admin") {
        header("Location: index.php?error=permission");
        exit;
    }


    $id = (int) ($_POST["id"] ?? 0);

    $sku = trim($_POST["sku"] ?? "");
    $barcode = trim($_POST["barcode"] ?? "");
    $product_name = trim($_POST["product_name"] ?? "");
    $category_id = (int) ($_POST["category_id"] ?? 0);
    $supplier_id = !empty($_POST["supplier_id"])
    ? (int)$_POST["supplier_id"]
    : null;
    $brand = trim($_POST["brand"] ?? "");
    $description = trim($_POST["description"] ?? "");
    $unit = trim($_POST["unit"] ?? "Piece");

    $purchase_price = (float) ($_POST["purchase_price"] ?? 0);
    $selling_price = (float) ($_POST["selling_price"] ?? 0);
    $wholesale_price = (float) ($_POST["wholesale_price"] ?? 0);

    $minimum_stock = (float) ($_POST["minimum_stock"] ?? 0);

    $tax_rate = (float) ($_POST["tax_rate"] ?? 0);

    $expiry_date = trim($_POST["expiry_date"] ?? "");

    $status = $_POST["status"] ?? "active";


    if (
        $id <= 0 ||
        $sku === "" ||
        $product_name === "" ||
        $category_id <= 0 ||
        $unit === ""
    ) {
        header("Location: index.php?error=invalid");
        exit;
    }


    if (!in_array($status, ["active", "inactive"], true)) {
        $status = "active";
    }


    // Check duplicate SKU
    $check = $pdo->prepare(
        "SELECT id
         FROM products
         WHERE sku = :sku
         AND id != :id
         LIMIT 1"
    );

    $check->execute([
        ":sku" => $sku,
        ":id" => $id
    ]);

    if ($check->fetch()) {
        header("Location: index.php?error=sku");
        exit;
    }


    // Check duplicate barcode
    if ($barcode !== "") {

        $check = $pdo->prepare(
            "SELECT id
             FROM products
             WHERE barcode = :barcode
             AND id != :id
             LIMIT 1"
        );

        $check->execute([
            ":barcode" => $barcode,
            ":id" => $id
        ]);

        if ($check->fetch()) {
            header("Location: index.php?error=barcode");
            exit;
        }
    }


    // Get current image
    $stmt = $pdo->prepare(
        "SELECT product_image
         FROM products
         WHERE id = :id
         LIMIT 1"
    );

    $stmt->execute([
        ":id" => $id
    ]);

    $oldProduct = $stmt->fetch();

    $product_image = $oldProduct["product_image"] ?? null;


    // New image
    if (
        isset($_FILES["product_image"]) &&
        $_FILES["product_image"]["error"] === UPLOAD_ERR_OK
    ) {

        $allowed_extensions = [
            "jpg",
            "jpeg",
            "png",
            "webp"
        ];

        $file_name = $_FILES["product_image"]["name"];
        $file_tmp = $_FILES["product_image"]["tmp_name"];
        $file_size = $_FILES["product_image"]["size"];

        $extension = strtolower(
            pathinfo($file_name, PATHINFO_EXTENSION)
        );


        if (!in_array($extension, $allowed_extensions, true)) {
            header("Location: index.php?error=image");
            exit;
        }


        if ($file_size > 5 * 1024 * 1024) {
            header("Location: index.php?error=image_size");
            exit;
        }


        $upload_directory = __DIR__ . "/uploads/";

        if (!is_dir($upload_directory)) {
            mkdir($upload_directory, 0755, true);
        }


        $new_file_name =
            uniqid("product_", true) .
            "." .
            $extension;


        if (
            move_uploaded_file(
                $file_tmp,
                $upload_directory . $new_file_name
            )
        ) {

            if (
                $product_image &&
                file_exists($upload_directory . $product_image)
            ) {
                unlink(
                    $upload_directory . $product_image
                );
            }

            $product_image = $new_file_name;
        }
    }


    /*
     * UNIT CONVERSION INTEGRATION
     * Keep the product's base unit synchronized with the
     * main product record whenever the product is edited.
     */

    // Check whether another unit already uses the selected name.
    $duplicateUnitStmt = $pdo->prepare(
        "SELECT id
         FROM product_units
         WHERE product_id = :product_id
           AND unit_name = :unit_name
           AND is_base_unit = 0
         LIMIT 1"
    );

    $duplicateUnitStmt->execute([
        ":product_id" => $id,
        ":unit_name" => $unit
    ]);

    if ($duplicateUnitStmt->fetch()) {
        header("Location: index.php?error=unit_duplicate");
        exit;
    }

    // Update product
    $stmt = $pdo->prepare(
        "UPDATE products
         SET
            sku = :sku,
            barcode = :barcode,
            product_name = :product_name,
            category_id = :category_id,
            supplier_id = :supplier_id,
            brand = :brand,
            description = :description,
            unit = :unit,
            purchase_price = :purchase_price,
            selling_price = :selling_price,
            wholesale_price = :wholesale_price,
            minimum_stock = :minimum_stock,
            tax_rate = :tax_rate,
            expiry_date = :expiry_date,
            product_image = :product_image,
            status = :status
         WHERE id = :id"
    );


    $stmt->execute([
        ":sku" => $sku,
        ":barcode" => $barcode !== "" ? $barcode : null,
        ":product_name" => $product_name,
        ":category_id" => $category_id,
        ":supplier_id" => $supplier_id,
        ":brand" => $brand !== "" ? $brand : null,
        ":description" => $description !== "" ? $description : null,
        ":unit" => $unit,
        ":purchase_price" => $purchase_price,
        ":selling_price" => $selling_price,
        ":wholesale_price" => $wholesale_price,
        ":minimum_stock" => $minimum_stock,
        ":tax_rate" => $tax_rate,
        ":expiry_date" => $expiry_date !== "" ? $expiry_date : null,
        ":product_image" => $product_image,
        ":status" => $status,
        ":id" => $id
    ]);

    // Find the existing base unit.
    $baseUnitStmt = $pdo->prepare(
        "SELECT id
         FROM product_units
         WHERE product_id = :product_id
           AND is_base_unit = 1
         LIMIT 1"
    );

    $baseUnitStmt->execute([
        ":product_id" => $id
    ]);

    $baseUnit = $baseUnitStmt->fetch();

    if ($baseUnit) {

        $updateBaseUnit = $pdo->prepare(
            "UPDATE product_units
             SET
                 unit_name = :unit_name,
                 unit_label = :unit_label,
                 barcode = :barcode,
                 conversion_factor = 1.0000,
                 purchase_price = :purchase_price,
                 selling_price = :selling_price,
                 wholesale_price = :wholesale_price,
                 is_purchase_unit = 1,
                 is_sales_unit = 1,
                 status = 'active'
             WHERE id = :id"
        );

        $updateBaseUnit->execute([
            ":unit_name" => $unit,
            ":unit_label" => $unit,
            ":barcode" => $barcode !== "" ? $barcode : null,
            ":purchase_price" => $purchase_price,
            ":selling_price" => $selling_price,
            ":wholesale_price" => $wholesale_price,
            ":id" => $baseUnit["id"]
        ]);

    } else {

        $insertBaseUnit = $pdo->prepare(
            "INSERT INTO product_units (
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
                1.0000,
                :purchase_price,
                :selling_price,
                :wholesale_price,
                1,
                1,
                1,
                'active'
            )"
        );

        $insertBaseUnit->execute([
            ":product_id" => $id,
            ":unit_name" => $unit,
            ":unit_label" => $unit,
            ":barcode" => $barcode !== "" ? $barcode : null,
            ":purchase_price" => $purchase_price,
            ":selling_price" => $selling_price,
            ":wholesale_price" => $wholesale_price
        ]);
    }


    header("Location: index.php?success=updated");
    exit;
}



// =====================================================
// HANDLE DELETE PRODUCT
// =====================================================

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["delete_product"])) {

    if ($_SESSION["role"] !== "admin") {
        header("Location: index.php?error=permission");
        exit;
    }


    $id = (int) ($_POST["id"] ?? 0);


    if ($id <= 0) {
        header("Location: index.php?error=invalid");
        exit;
    }


    // Get image
    $stmt = $pdo->prepare(
        "SELECT product_image
         FROM products
         WHERE id = :id
         LIMIT 1"
    );

    $stmt->execute([
        ":id" => $id
    ]);

    $product = $stmt->fetch();


    // Delete database record
    $stmt = $pdo->prepare(
        "DELETE FROM products
         WHERE id = :id"
    );

    $stmt->execute([
        ":id" => $id
    ]);


    // Delete image
    if (
        $product &&
        !empty($product["product_image"])
    ) {

        $image_path =
            __DIR__ .
            "/uploads/" .
            $product["product_image"];

        if (file_exists($image_path)) {
            unlink($image_path);
        }
    }


    header("Location: index.php?success=deleted");
    exit;
}



// =====================================================
// GET CATEGORIES
// =====================================================

$categoryStmt = $pdo->query(
    "SELECT id, name
     FROM categories
     WHERE status = 'active'
     ORDER BY name ASC"
);

$categories = $categoryStmt->fetchAll();

$suppliers = $pdo->query(
    "SELECT id, supplier_name
     FROM suppliers
     WHERE status = 'active'
     ORDER BY supplier_name ASC"
)->fetchAll();

// =====================================================
// SEARCH PRODUCTS
// =====================================================

$search = trim($_GET["search"] ?? "");


if ($search !== "") {

    $stmt = $pdo->prepare(
        "SELECT p.*,
       c.name AS category_name,
       s.supplier_name
FROM products p
LEFT JOIN categories c
    ON p.category_id = c.id
LEFT JOIN suppliers s
    ON p.supplier_id = s.id
         WHERE
            p.product_name LIKE :search
            OR p.sku LIKE :search
            OR p.barcode LIKE :search
            OR p.brand LIKE :search
         ORDER BY p.id DESC"
    );


    $stmt->execute([
        ":search" => "%" . $search . "%"
    ]);

} else {

    $stmt = $pdo->query(
        "SELECT p.*,
       c.name AS category_name,
       s.supplier_name
FROM products p
LEFT JOIN categories c
    ON p.category_id = c.id
LEFT JOIN suppliers s
    ON p.supplier_id = s.id
         ORDER BY p.id DESC"
    );
}


$products = $stmt->fetchAll();



// =====================================================
// GET PRODUCT FOR EDITING
// =====================================================

$editProduct = null;


if (isset($_GET["edit"])) {

    $editId = (int) $_GET["edit"];


    if ($editId > 0) {

        $stmt = $pdo->prepare(
            "SELECT *
             FROM products
             WHERE id = :id
             LIMIT 1"
        );


        $stmt->execute([
            ":id" => $editId
        ]);


        $editProduct = $stmt->fetch();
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

    <title>
        Products | Inventory Management System
    </title>


    <style>

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }


        body {
            font-family: Arial, sans-serif;
            background: #f4f6f8;
            color: #333;
        }


        .topbar {
            background: #fff;
            padding: 20px 30px;
            border-bottom: 1px solid #e5e7eb;

            display: flex;
            justify-content: space-between;
            align-items: center;
        }


        .topbar h1 {
            font-size: 25px;
            margin-bottom: 5px;
        }


        .topbar p {
            color: #777;
            font-size: 14px;
        }


        .user-info {
            display: flex;
            align-items: center;
            gap: 10px;
        }


        .user-avatar {
            width: 42px;
            height: 42px;

            border-radius: 50%;

            background: #4f46e5;
            color: white;

            display: flex;
            align-items: center;
            justify-content: center;

            font-weight: bold;
        }


        .user-details strong {
            display: block;
            font-size: 14px;
        }


        .user-details span {
            color: #777;
            font-size: 12px;
        }


        .content {
            padding: 30px;
        }


        .back-link {
            display: inline-block;
            margin-bottom: 20px;

            color: #4f46e5;
            text-decoration: none;
        }


        .form-card {
            background: white;
            padding: 25px;

            border-radius: 10px;

            box-shadow:
                0 2px 8px rgba(0,0,0,0.06);

            margin-bottom: 25px;
        }


        .form-card h2 {
            margin-bottom: 20px;
        }


        .form-grid {
            display: grid;

            grid-template-columns:
                repeat(3, 1fr);

            gap: 18px;
        }


        .full-width {
            grid-column: 1 / -1;
        }


        .form-group label {
            display: block;

            font-size: 13px;
            font-weight: bold;

            margin-bottom: 7px;
        }


        .form-group input,
        .form-group select,
        .form-group textarea {

            width: 100%;

            padding: 11px;

            border:
                1px solid #d1d5db;

            border-radius: 6px;

            font-size: 14px;

            outline: none;
        }


        .form-group textarea {
            resize: vertical;
            min-height: 90px;
        }


        .form-group input:focus,
        .form-group select:focus,
        .form-group textarea:focus {

            border-color: #4f46e5;
        }


        .image-preview {
            margin-top: 10px;
        }


        .image-preview img {

            width: 80px;
            height: 80px;

            object-fit: cover;

            border-radius: 6px;

            border: 1px solid #ddd;
        }


        .button-row {

            display: flex;

            gap: 10px;

            margin-top: 20px;
        }


        .btn {

            border: none;

            padding:
                10px 16px;

            border-radius: 6px;

            cursor: pointer;

            text-decoration: none;

            display: inline-block;

            font-size: 14px;
        }


        .btn-primary {
            background: #4f46e5;
            color: white;
        }


        .btn-secondary {
            background: #6b7280;
            color: white;
        }


        .btn-edit {
            background: #2563eb;
            color: white;
        }


        .btn-units {
            background: #7c3aed;
            color: white;
        }


        .btn-delete {
            background: #dc2626;
            color: white;
        }


        .message {

            padding: 14px 18px;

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


        .search-card {

            background: white;

            padding: 20px;

            border-radius: 10px;

            margin-bottom: 20px;
        }


        .search-form {

            display: flex;

            gap: 10px;
        }


        .search-form input {

            flex: 1;

            padding: 12px;

            border:
                1px solid #d1d5db;

            border-radius: 6px;
        }


        .table-card {

            background: white;

            border-radius: 10px;

            overflow-x: auto;

            box-shadow:
                0 2px 8px rgba(0,0,0,0.06);
        }


        table {

            width: 100%;

            border-collapse: collapse;

            min-width: 1300px;
        }


        th {

            background: #f9fafb;

            padding: 14px;

            text-align: left;

            font-size: 13px;

            border-bottom:
                1px solid #e5e7eb;
        }


        td {

            padding: 14px;

            border-bottom:
                1px solid #f0f0f0;

            font-size: 13px;
        }


        .product-image {

            width: 50px;
            height: 50px;

            object-fit: cover;

            border-radius: 6px;

            border:
                1px solid #ddd;
        }


        .no-image {

            width: 50px;
            height: 50px;

            display: flex;

            align-items: center;
            justify-content: center;

            background: #f3f4f6;

            border-radius: 6px;

            font-size: 20px;
        }


        .status {

            padding:
                5px 10px;

            border-radius: 20px;

            font-size: 11px;

            font-weight: bold;
        }


        .status-active {

            background: #dcfce7;

            color: #166534;
        }


        .status-inactive {

            background: #fee2e2;

            color: #991b1b;
        }


        .stock-low {

            color: #dc2626;

            font-weight: bold;
        }


        .stock-ok {

            color: #166534;

            font-weight: bold;
        }


        .actions {

            display: flex;

            gap: 6px;
        }


        .empty {

            text-align: center;

            padding: 50px;

            color: #777;
        }


        @media (max-width: 1000px) {

            .form-grid {

                grid-template-columns:
                    1fr 1fr;
            }

        }


        @media (max-width: 700px) {

            .topbar {

                flex-direction: column;

                align-items: flex-start;

                gap: 15px;
            }


            .content {

                padding: 20px;
            }


            .form-grid {

                grid-template-columns: 1fr;
            }


            .search-form {

                flex-direction: column;
            }

        }

    </style>

</head>


<body>


<!-- =====================================================
     TOP BAR
===================================================== -->

<header class="topbar">

    <div>

        <h1>
            Products
        </h1>

        <p>
            Manage your products and inventory information
        </p>

    </div>


    <div class="user-info">

        <div class="user-avatar">

            <?php

            echo strtoupper(
                substr(
                    $_SESSION["full_name"],
                    0,
                    1
                )
            );

            ?>

        </div>


        <div class="user-details">

            <strong>

                <?php

                echo htmlspecialchars(
                    $_SESSION["full_name"]
                );

                ?>

            </strong>


            <span>

                <?php

                echo ucfirst(
                    htmlspecialchars(
                        $_SESSION["role"]
                    )
                );

                ?>

            </span>

        </div>

    </div>

</header>



<main class="content">


    <a
        href="../dashboard/index.php"
        class="back-link"
    >
        ← Back to Dashboard
    </a>



    <!-- =====================================================
         MESSAGES
    ====================================================== -->

    <?php if (isset($_GET["success"])): ?>

        <div class="message success">

            <?php if ($_GET["success"] === "added"): ?>

                Product added successfully.

            <?php elseif ($_GET["success"] === "updated"): ?>

                Product updated successfully.

            <?php elseif ($_GET["success"] === "deleted"): ?>

                Product deleted successfully.

            <?php endif; ?>

        </div>

    <?php endif; ?>



    <?php if (isset($_GET["error"])): ?>

        <div class="message error">

            <?php if ($_GET["error"] === "permission"): ?>

                You do not have permission to perform this action.

            <?php elseif ($_GET["error"] === "sku"): ?>

                This SKU already exists.

            <?php elseif ($_GET["error"] === "barcode"): ?>

                This barcode already exists.

            <?php elseif ($_GET["error"] === "unit_duplicate"): ?>

                The selected unit is already configured as another unit for this product. Choose a different base unit name.

            <?php elseif ($_GET["error"] === "image"): ?>

                Invalid image. Use JPG, JPEG, PNG or WEBP.

            <?php elseif ($_GET["error"] === "image_size"): ?>

                Image must not exceed 5MB.

            <?php elseif ($_GET["error"] === "image_upload"): ?>

                Image upload failed.

            <?php else: ?>

                Please check the product information.

            <?php endif; ?>

        </div>

    <?php endif; ?>



    <!-- =====================================================
         PRODUCT FORM
    ====================================================== -->

    <?php if ($_SESSION["role"] === "admin"): ?>


        <div class="form-card">


            <?php if ($editProduct): ?>

                <h2>
                    Edit Product
                </h2>


                <form
                    method="POST"
                    action="index.php"
                    enctype="multipart/form-data"
                >

                    <input
                        type="hidden"
                        name="id"
                        value="<?php echo $editProduct["id"]; ?>"
                    >


                    <div class="form-grid">


                        <!-- SKU -->

                        <div class="form-group">

                            <label>
                                SKU *
                            </label>

                            <input
                                type="text"
                                name="sku"
                                value="<?php echo htmlspecialchars($editProduct["sku"]); ?>"
                                required
                            >

                        </div>



                        <!-- BARCODE -->

                        <div class="form-group">

                            <label>
                                Barcode
                            </label>

                            <input
                                type="text"
                                name="barcode"
                                value="<?php echo htmlspecialchars($editProduct["barcode"] ?? ""); ?>"
                            >

                        </div>



                        <!-- PRODUCT NAME -->

                        <div class="form-group">

                            <label>
                                Product Name *
                            </label>

                            <input
                                type="text"
                                name="product_name"
                                value="<?php echo htmlspecialchars($editProduct["product_name"]); ?>"
                                required
                            >

                        </div>



                        <!-- CATEGORY -->

                        <div class="form-group">

                            <label>
                                Category *
                            </label>

                            <select
                                name="category_id"
                                required
                            >

                                <option value="">
                                    Select Category
                                </option>


                                <?php foreach ($categories as $category): ?>

                                    <option
                                        value="<?php echo $category["id"]; ?>"
                                        <?php
                                        echo
                                            $editProduct["category_id"]
                                            == $category["id"]
                                            ? "selected"
                                            : "";
                                        ?>
                                    >

                                        <?php
                                        echo htmlspecialchars(
                                            $category["name"]
                                        );
                                        ?>

                                    </option>

                                <?php endforeach; ?>

                            </select>

                        </div>

                        <div class="form-group">

    <label for ="supplier_id">Supplier</label>

    <select name="supplier_id">

        <option value="">Select Supplier</option>

        <?php foreach ($suppliers as $supplier): ?>

            <option value="<?= (int)$supplier["id"] ?>">

                <?= htmlspecialchars($supplier["supplier_name"]) ?>

            </option>

        <?php endforeach; ?>

    </select>

</div>

                        <!-- BRAND -->

                        <div class="form-group">

                            <label>
                                Brand
                            </label>

                            <input
                                type="text"
                                name="brand"
                                value="<?php echo htmlspecialchars($editProduct["brand"] ?? ""); ?>"
                            >

                        </div>



                        <!-- UNIT -->

                        <div class="form-group">

                            <label>
                                Unit *
                            </label>

                            <select
                                name="unit"
                                required
                            >

                                <?php

                                $units = [
                                    "Piece",
                                    "Kg",
                                    "Gram",
                                    "Litre",
                                    "Millilitre",
                                    "Box",
                                    "Carton",
                                    "Pack",
                                    "Dozen",
                                    "Bottle",
                                    "Bag",
                                    "Metre"
                                ];

                                foreach ($units as $unit):

                                ?>

                                    <option
                                        value="<?php echo $unit; ?>"
                                        <?php
                                        echo
                                            $editProduct["unit"]
                                            === $unit
                                            ? "selected"
                                            : "";
                                        ?>
                                    >

                                        <?php echo $unit; ?>

                                    </option>

                                <?php endforeach; ?>

                            </select>

                        </div>



                        <!-- PURCHASE PRICE -->

                        <div class="form-group">

                            <label>
                                Purchase Price *
                            </label>

                            <input
                                type="number"
                                name="purchase_price"
                                step="0.01"
                                min="0"
                                value="<?php echo $editProduct["purchase_price"]; ?>"
                                required
                            >

                        </div>



                        <!-- SELLING PRICE -->

                        <div class="form-group">

                            <label>
                                Selling Price *
                            </label>

                            <input
                                type="number"
                                name="selling_price"
                                step="0.01"
                                min="0"
                                value="<?php echo $editProduct["selling_price"]; ?>"
                                required
                            >

                        </div>



                        <!-- WHOLESALE PRICE -->

                        <div class="form-group">

                            <label>
                                Wholesale Price
                            </label>

                            <input
                                type="number"
                                name="wholesale_price"
                                step="0.01"
                                min="0"
                                value="<?php echo $editProduct["wholesale_price"]; ?>"
                            >

                        </div>



                        <!-- MINIMUM STOCK -->

                        <div class="form-group">

                            <label>
                                Minimum Stock
                            </label>

                            <input
                                type="number"
                                name="minimum_stock"
                                step="0.01"
                                min="0"
                                value="<?php echo $editProduct["minimum_stock"]; ?>"
                            >

                        </div>



                        <!-- TAX -->

                        <div class="form-group">

                            <label>
                                Tax / VAT (%)
                            </label>

                            <input
                                type="number"
                                name="tax_rate"
                                step="0.01"
                                min="0"
                                value="<?php echo $editProduct["tax_rate"]; ?>"
                            >

                        </div>



                        <!-- EXPIRY -->

                        <div class="form-group">

                            <label>
                                Expiry Date
                            </label>

                            <input
                                type="date"
                                name="expiry_date"
                                value="<?php echo htmlspecialchars($editProduct["expiry_date"] ?? ""); ?>"
                            >

                        </div>



                        <!-- STATUS -->

                        <div class="form-group">

                            <label>
                                Status
                            </label>

                            <select
                                name="status"
                            >

                                <option
                                    value="active"
                                    <?php
                                    echo
                                        $editProduct["status"]
                                        === "active"
                                        ? "selected"
                                        : "";
                                    ?>
                                >
                                    Active
                                </option>


                                <option
                                    value="inactive"
                                    <?php
                                    echo
                                        $editProduct["status"]
                                        === "inactive"
                                        ? "selected"
                                        : "";
                                    ?>
                                >
                                    Inactive
                                </option>

                            </select>

                        </div>



                        <!-- IMAGE -->

                        <div class="form-group">

                            <label>
                                Product Image
                            </label>

                            <input
                                type="file"
                                name="product_image"
                                accept=".jpg,.jpeg,.png,.webp"
                            >


                            <?php if (!empty($editProduct["product_image"])): ?>

                                <div class="image-preview">

                                    <img
                                        src="uploads/<?php echo htmlspecialchars($editProduct["product_image"]); ?>"
                                        alt="Product"
                                    >

                                </div>

                            <?php endif; ?>

                        </div>



                        <!-- DESCRIPTION -->

                        <div class="form-group full-width">

                            <label>
                                Description
                            </label>

                            <textarea
                                name="description"
                                placeholder="Enter product description"
                            ><?php echo htmlspecialchars($editProduct["description"] ?? ""); ?></textarea>

                        </div>


                    </div>


                    <div class="button-row">

                        <button
                            type="submit"
                            name="edit_product"
                            class="btn btn-primary"
                        >
                            Update Product
                        </button>


                        <a
                            href="index.php"
                            class="btn btn-secondary"
                        >
                            Cancel
                        </a>

                    </div>

                </form>


            <?php else: ?>


                <h2>
                    Add New Product
                </h2>


                <form
                    method="POST"
                    action="index.php"
                    enctype="multipart/form-data"
                >


                    <div class="form-grid">


                        <!-- SKU -->

                        <div class="form-group">

                            <label>
                                SKU *
                            </label>

                            <input
                                type="text"
                                name="sku"
                                placeholder="e.g. PROD-001"
                                required
                            >

                        </div>



                        <!-- BARCODE -->

                        <div class="form-group">

                            <label>
                                Barcode
                            </label>

                            <input
                                type="text"
                                name="barcode"
                                placeholder="Barcode number"
                            >

                        </div>



                        <!-- PRODUCT NAME -->

                        <div class="form-group">

                            <label>
                                Product Name *
                            </label>

                            <input
                                type="text"
                                name="product_name"
                                placeholder="Product name"
                                required
                            >

                        </div>



                        <!-- CATEGORY -->

                        <div class="form-group">

                            <label>
                                Category *
                            </label>

                            <select
                                name="category_id"
                                required
                            >

                                <option value="">
                                    Select Category
                                </option>


                                <?php foreach ($categories as $category): ?>

                                    <option
                                        value="<?php echo $category["id"]; ?>"
                                    >

                                        <?php
                                        echo htmlspecialchars(
                                            $category["name"]
                                        );
                                        ?>

                                    </option>

                                <?php endforeach; ?>

                            </select>

                        </div>



                                               <!-- SUPPLIER -->

                        <div class="form-group">

                            <label for="supplier_id">
                                Supplier
                            </label>

                            <select
                                name="supplier_id"
                                id="supplier_id"
                            >

                                <option value="">
                                    Select Supplier
                                </option>

                                <?php foreach ($suppliers as $supplier): ?>

                                    <option
                                        value="<?php echo (int) $supplier["id"]; ?>"
                                    >
                                        <?php
                                        echo htmlspecialchars(
                                            $supplier["supplier_name"]
                                        );
                                        ?>
                                    </option>

                                <?php endforeach; ?>

                            </select>

                        </div>


                        <!-- BRAND -->

                        <div class="form-group">

                            <label>
                                Brand
                            </label>

                            <input
                                type="text"
                                name="brand"
                                placeholder="Brand name"
                            >

                        </div>


                        <!-- UNIT -->

                        <div class="form-group">

                            <label>
                                Unit *
                            </label>

                            <select
                                name="unit"
                                required
                            >

                                <option value="Piece">
                                    Piece
                                </option>

                                <option value="Kg">
                                    Kg
                                </option>

                                <option value="Gram">
                                    Gram
                                </option>

                                <option value="Litre">
                                    Litre
                                </option>

                                <option value="Millilitre">
                                    Millilitre
                                </option>

                                <option value="Box">
                                    Box
                                </option>

                                <option value="Carton">
                                    Carton
                                </option>

                                <option value="Pack">
                                    Pack
                                </option>

                                <option value="Dozen">
                                    Dozen
                                </option>

                                <option value="Bottle">
                                    Bottle
                                </option>

                                <option value="Bag">
                                    Bag
                                </option>

                                <option value="Metre">
                                    Metre
                                </option>

                            </select>

                        </div>



                        <!-- PURCHASE PRICE -->

                        <div class="form-group">

                            <label>
                                Purchase Price *
                            </label>

                            <input
                                type="number"
                                name="purchase_price"
                                step="0.01"
                                min="0"
                                value="0.00"
                                required
                            >

                        </div>



                        <!-- SELLING PRICE -->

                        <div class="form-group">

                            <label>
                                Selling Price *
                            </label>

                            <input
                                type="number"
                                name="selling_price"
                                step="0.01"
                                min="0"
                                value="0.00"
                                required
                            >

                        </div>



                        <!-- WHOLESALE PRICE -->

                        <div class="form-group">

                            <label>
                                Wholesale Price
                            </label>

                            <input
                                type="number"
                                name="wholesale_price"
                                step="0.01"
                                min="0"
                                value="0.00"
                            >

                        </div>



                        <!-- MINIMUM STOCK -->

                        <div class="form-group">

                            <label>
                                Minimum Stock
                            </label>

                            <input
                                type="number"
                                name="minimum_stock"
                                step="0.01"
                                min="0"
                                value="0"
                            >

                        </div>



                        <!-- TAX -->

                        <div class="form-group">

                            <label>
                                Tax / VAT (%)
                            </label>

                            <input
                                type="number"
                                name="tax_rate"
                                step="0.01"
                                min="0"
                                value="0"
                            >

                        </div>



                        <!-- EXPIRY -->

                        <div class="form-group">

                            <label>
                                Expiry Date
                            </label>

                            <input
                                type="date"
                                name="expiry_date"
                            >

                        </div>



                        <!-- IMAGE -->

                        <div class="form-group">

                            <label>
                                Product Image
                            </label>

                            <input
                                type="file"
                                name="product_image"
                                accept=".jpg,.jpeg,.png,.webp"
                            >

                        </div>



                        <!-- DESCRIPTION -->

                        <div class="form-group full-width">

                            <label>
                                Description
                            </label>

                            <textarea
                                name="description"
                                placeholder="Enter product description"
                            ></textarea>

                        </div>


                    </div>


                    <div class="button-row">

                        <button
                            type="submit"
                            name="add_product"
                            class="btn btn-primary"
                        >
                            + Add Product
                        </button>

                    </div>


                </form>

            <?php endif; ?>


        </div>

    <?php endif; ?>



    <!-- =====================================================
         SEARCH
    ====================================================== -->

    <div class="search-card">

        <form
            method="GET"
            action="index.php"
            class="search-form"
        >

            <input
                type="text"
                name="search"
                placeholder="Search by product name, SKU, barcode or brand..."
                value="<?php echo htmlspecialchars($search); ?>"
            >


            <button
                type="submit"
                class="btn btn-primary"
            >
                🔍 Search
            </button>


            <?php if ($search !== ""): ?>

                <a
                    href="index.php"
                    class="btn btn-secondary"
                >
                    Clear
                </a>

            <?php endif; ?>

        </form>

    </div>



    <!-- =====================================================
         PRODUCTS TABLE
    ====================================================== -->

    <div class="table-card">


        <?php if (count($products) > 0): ?>


            <table>

                <thead>

                    <tr>

                        <th>
                            ID
                        </th>

                        <th>
                            Image
                        </th>

                        <th>
                            SKU
                        </th>

                        <th>
                            Barcode
                        </th>

                        <th>
                            Product
                        </th>

                        <th>
                            Category
                        </th>

                        <th>Supplier</th>

                        <th>
                            Brand
                        </th>

                        <th>
                            Unit
                        </th>

                        <th>
                            Purchase
                        </th>

                        <th>
                            Selling
                        </th>

                        <th>
                            Wholesale
                        </th>

                        <th>
                            Min Stock
                        </th>

                        <th>
                            Current Stock
                        </th>

                        <th>
                            VAT
                        </th>

                        <th>
                            Expiry
                        </th>

                        <th>
                            Status
                        </th>

                        <?php if ($_SESSION["role"] === "admin"): ?>

                            <th>
                                Actions
                            </th>

                        <?php endif; ?>

                    </tr>

                </thead>


                <tbody>


                    <?php foreach ($products as $product): ?>


                        <tr>


                            <td>

                                <?php
                                echo $product["id"];
                                ?>

                            </td>



                            <td>

                                <?php if (!empty($product["product_image"])): ?>

                                    <img
                                        src="uploads/<?php echo htmlspecialchars($product["product_image"]); ?>"
                                        class="product-image"
                                        alt="Product"
                                    >

                                <?php else: ?>

                                    <div class="no-image">
                                        📦
                                    </div>

                                <?php endif; ?>

                            </td>



                            <td>

                                <strong>
                                    <?php
                                    echo htmlspecialchars(
                                        $product["sku"]
                                    );
                                    ?>
                                </strong>

                            </td>



                            <td>

                                <?php
                                echo htmlspecialchars(
                                    $product["barcode"] ?? "-"
                                );
                                ?>

                            </td>



                            <td>

                                <strong>

                                    <?php
                                    echo htmlspecialchars(
                                        $product["product_name"]
                                    );
                                    ?>

                                </strong>


                                <?php if (!empty($product["description"])): ?>

                                    <br>

                                    <small>

                                        <?php
                                        echo htmlspecialchars(
                                            $product["description"]
                                        );
                                        ?>

                                    </small>

                                <?php endif; ?>

                            </td>



                            <td>

                                <?php
                                echo htmlspecialchars(
                                    $product["category_name"] ?? "-"
                                );
                                ?>

                            </td>

                            <td>
    <?= htmlspecialchars($product["supplier_name"] ?? "—") ?>
</td>

                            <td>

                                <?php
                                echo htmlspecialchars(
                                    $product["brand"] ?? "-"
                                );
                                ?>

                            </td>



                            <td>

                                <?php
                                echo htmlspecialchars(
                                    $product["unit"]
                                );
                                ?>

                            </td>



                            <td>

                                KSh
                                <?php
                                echo number_format(
                                    $product["purchase_price"],
                                    2
                                );
                                ?>

                            </td>



                            <td>

                                KSh
                                <?php
                                echo number_format(
                                    $product["selling_price"],
                                    2
                                );
                                ?>

                            </td>



                            <td>

                                KSh
                                <?php
                                echo number_format(
                                    $product["wholesale_price"],
                                    2
                                );
                                ?>

                            </td>



                            <td>

                                <?php
                                echo number_format(
                                    $product["minimum_stock"],
                                    2
                                );
                                ?>

                            </td>



                            <td>

                                <?php

                                $stockClass =
                                    $product["current_stock"]
                                    <= $product["minimum_stock"]
                                    ? "stock-low"
                                    : "stock-ok";

                                ?>

                                <span
                                    class="<?php echo $stockClass; ?>"
                                >

                                    <?php
                                    echo number_format(
                                        $product["current_stock"],
                                        2
                                    );
                                    ?>

                                </span>

                            </td>



                            <td>

                                <?php
                                echo number_format(
                                    $product["tax_rate"],
                                    2
                                );
                                ?>%

                            </td>



                            <td>

                                <?php

                                if (!empty($product["expiry_date"])) {

                                    echo date(
                                        "d M Y",
                                        strtotime(
                                            $product["expiry_date"]
                                        )
                                    );

                                } else {

                                    echo "-";

                                }

                                ?>

                            </td>



                            <td>

                                <?php if ($product["status"] === "active"): ?>

                                    <span
                                        class="status status-active"
                                    >
                                        Active
                                    </span>

                                <?php else: ?>

                                    <span
                                        class="status status-inactive"
                                    >
                                        Inactive
                                    </span>

                                <?php endif; ?>

                            </td>



                            <?php if ($_SESSION["role"] === "admin"): ?>


                                <td>

                                    <div class="actions">


                                        <a
                                            href="index.php?edit=<?php echo $product["id"]; ?>"
                                            class="btn btn-edit"
                                        >
                                            Edit
                                        </a>


                                        <a
                                            href="product_units.php?product_id=<?php echo $product["id"]; ?>"
                                            class="btn btn-units"
                                        >
                                            📦 Units
                                        </a>


                                        <form
                                            method="POST"
                                            action="index.php"
                                            onsubmit="return confirm('Are you sure you want to delete this product?');"
                                        >

                                            <input
                                                type="hidden"
                                                name="id"
                                                value="<?php echo $product["id"]; ?>"
                                            >


                                            <button
                                                type="submit"
                                                name="delete_product"
                                                class="btn btn-delete"
                                            >
                                                Delete
                                            </button>

                                        </form>


                                    </div>

                                </td>


                            <?php endif; ?>


                        </tr>


                    <?php endforeach; ?>


                </tbody>

            </table>


        <?php else: ?>


            <div class="empty">

                <h2>
                    No Products Found
                </h2>

                <p>
                    Add your first product to get started.
                </p>

            </div>


        <?php endif; ?>


    </div>


</main>


</body>

</html>