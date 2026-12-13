
<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";

header("Content-Type: application/json; charset=UTF-8");

$role = $_SESSION["role"] ?? "";

if (!in_array($role, ["admin", "cashier"], true)) {
    http_response_code(403);

    echo json_encode([
        "success" => false,
        "message" => "Access denied."
    ]);

    exit;
}

$search = trim($_GET["q"] ?? "");

if ($search === "") {
    echo json_encode([
        "success" => true,
        "products" => []
    ]);

    exit;
}

try {
    /*
    |--------------------------------------------------------------------------
    | Find Active Products and Their Active Sales Units
    |--------------------------------------------------------------------------
    | Stock is stored in the product's base unit.
    | Available quantity in a sales unit is:
    | current_stock / conversion_factor
    |--------------------------------------------------------------------------
    */

    $sql = "
        SELECT
            p.id AS product_id,
            p.product_name,
            p.sku,
            p.barcode AS product_barcode,
            p.unit AS base_unit,
            p.current_stock,
            p.selling_price AS default_selling_price,
            p.wholesale_price AS default_wholesale_price,
            p.tax_rate,

            pu.id AS unit_id,
            pu.unit_name,
            pu.unit_label,
            pu.barcode AS unit_barcode,
            pu.conversion_factor,
            pu.selling_price AS unit_selling_price,
            pu.wholesale_price AS unit_wholesale_price,
            pu.is_base_unit

        FROM products p

        LEFT JOIN product_units pu
            ON pu.product_id = p.id
            AND pu.status = 'active'
            AND pu.is_sales_unit = 1

        WHERE p.status = 'active'
          AND (
                p.product_name LIKE :name_search
                OR p.sku LIKE :sku_search
                OR p.barcode = :product_barcode

                OR EXISTS (
                    SELECT 1
                    FROM product_units search_unit
                    WHERE search_unit.product_id = p.id
                      AND search_unit.status = 'active'
                      AND search_unit.is_sales_unit = 1
                      AND search_unit.barcode = :unit_barcode
                )
          )

        ORDER BY p.product_name ASC, pu.is_base_unit DESC
        LIMIT 100
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        ":name_search" => "%" . $search . "%",
        ":sku_search" => "%" . $search . "%",
        ":product_barcode" => $search,
        ":unit_barcode" => $search
    ]);

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $products = [];

    foreach ($rows as $row) {

        $productId = (int)$row["product_id"];

        if (!isset($products[$productId])) {

            $products[$productId] = [
                "product_id" => $productId,
                "product_name" => $row["product_name"],
                "sku" => $row["sku"],
                "barcode" => $row["product_barcode"],
                "base_unit" => $row["base_unit"],
                "current_stock" => (float)$row["current_stock"],
                "default_selling_price" =>
                    (float)$row["default_selling_price"],
                "default_wholesale_price" =>
                    (float)$row["default_wholesale_price"],
                "tax_rate" => (float)$row["tax_rate"],
                "units" => []
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | Add Sales Units
        |--------------------------------------------------------------------------
        */

        if ($row["unit_id"] !== null) {

            $factor = (float)$row["conversion_factor"];

            if ($factor <= 0) {
                continue;
            }

            $sellingPrice = (float)$row["unit_selling_price"];
            $wholesalePrice = (float)$row["unit_wholesale_price"];

            /*
             * If a unit has no separately configured price,
             * calculate a fallback from the product's base-unit price.
             */

            if ($sellingPrice <= 0) {
                $sellingPrice =
                    (float)$row["default_selling_price"] * $factor;
            }

            if ($wholesalePrice <= 0) {
                $wholesalePrice =
                    (float)$row["default_wholesale_price"] * $factor;
            }

            $products[$productId]["units"][] = [
                "unit_id" => (int)$row["unit_id"],
                "unit_name" => $row["unit_name"],
                "unit_label" => $row["unit_label"],
                "barcode" => $row["unit_barcode"],
                "conversion_factor" => $factor,
                "available_quantity" =>
                    (float)$row["current_stock"] / $factor,
                "selling_price" => $sellingPrice,
                "wholesale_price" => $wholesalePrice,
                "is_base_unit" => (bool)$row["is_base_unit"]
            ];
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Handle Products Without Configured Sales Units
    |--------------------------------------------------------------------------
    | Return the product's default unit as a fallback.
    |--------------------------------------------------------------------------
    */

    foreach ($products as &$product) {

        if (count($product["units"]) === 0) {

            $product["units"][] = [
                "unit_id" => null,
                "unit_name" => $product["base_unit"],
                "unit_label" => $product["base_unit"],
                "barcode" => $product["barcode"],
                "conversion_factor" => 1,
                "available_quantity" => $product["current_stock"],
                "selling_price" => $product["default_selling_price"],
                "wholesale_price" => $product["default_wholesale_price"],
                "is_base_unit" => true
            ];
        }
    }

    unset($product);

    echo json_encode([
        "success" => true,
        "products" => array_values($products)
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

} catch (PDOException $e) {

    error_log("POS product search error: " . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        "success" => false,
        "message" => "Unable to search products. Check the database configuration."
    ]);
}

