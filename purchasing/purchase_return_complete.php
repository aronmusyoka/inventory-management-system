<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";

if (($_SESSION["role"] ?? "") !== "admin") {
    die("Access denied. Only administrators can complete purchase returns.");
}

$return_id = isset($_GET["id"]) ? (int)$_GET["id"] : 0;

if ($return_id <= 0) {
    die("Invalid purchase return.");
}

try {

    $pdo->beginTransaction();

    /*
    |--------------------------------------------------------------------------
    | 1. Lock the purchase return
    |--------------------------------------------------------------------------
    */

    $stmt = $pdo->prepare("
        SELECT
            id,
            return_number,
            supplier_id,
            purchase_order_id,
            goods_received_id,
            status
        FROM purchase_returns
        WHERE id = ?
        FOR UPDATE
    ");

    $stmt->execute([$return_id]);

    $return = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$return) {
        throw new Exception("Purchase return not found.");
    }

    /*
    |--------------------------------------------------------------------------
    | 2. Only APPROVED returns can be completed
    |--------------------------------------------------------------------------
    */

    if ($return["status"] !== "APPROVED") {
        throw new Exception(
            "Only APPROVED purchase returns can be completed. " .
            "Current status: " . $return["status"]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 3. Load return items
    |--------------------------------------------------------------------------
    */

    $stmt = $pdo->prepare("
        SELECT
            pri.id,
            pri.product_id,
            pri.batch_id,
            pri.batch_number,
            pri.quantity,
            pri.unit_cost,
            pri.reason,
            pri.notes
        FROM purchase_return_items pri
        WHERE pri.purchase_return_id = ?
        ORDER BY pri.id ASC
    ");

    $stmt->execute([$return_id]);

    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!$items) {
        throw new Exception(
            "Cannot complete a purchase return without return items."
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Arrays used to store locked records before making changes
    |--------------------------------------------------------------------------
    */

    $products = [];
    $batches = [];

    /*
    |--------------------------------------------------------------------------
    | 4. Lock and validate every product and batch
    |--------------------------------------------------------------------------
    */

    foreach ($items as $item) {

        $product_id = (int)$item["product_id"];
        $batch_id   = (int)$item["batch_id"];
        $quantity   = (float)$item["quantity"];
        $batch_number = trim($item["batch_number"]);

        if ($product_id <= 0) {
            throw new Exception(
                "Return item #" . $item["id"] . " has an invalid product."
            );
        }

        if ($batch_id <= 0) {
            throw new Exception(
                "Return item #" . $item["id"] . " has no valid batch."
            );
        }

        if ($batch_number === "") {
            throw new Exception(
                "Return item #" . $item["id"] . " has no batch number."
            );
        }

        if ($quantity <= 0) {
            throw new Exception(
                "Return item #" . $item["id"] .
                " has an invalid return quantity."
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Lock product
        |--------------------------------------------------------------------------
        */

        if (!isset($products[$product_id])) {

            $stmt = $pdo->prepare("
                SELECT
                    id,
                    product_name,
                    sku,
                    unit,
                    current_stock,
                    status
                FROM products
                WHERE id = ?
                FOR UPDATE
            ");

            $stmt->execute([$product_id]);

            $product = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$product) {
                throw new Exception(
                    "Product ID " . $product_id . " was not found."
                );
            }

            if ($product["status"] !== "active") {
                throw new Exception(
                    "Product '" .
                    $product["product_name"] .
                    "' is inactive and cannot be returned."
                );
            }

            $products[$product_id] = $product;
        }

        /*
        |--------------------------------------------------------------------------
        | Lock batch
        |--------------------------------------------------------------------------
        */

        $batch_key = $batch_id;

        if (!isset($batches[$batch_key])) {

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
                FOR UPDATE
            ");

            $stmt->execute([$batch_id]);

            $batch = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$batch) {
                throw new Exception(
                    "Batch ID " . $batch_id . " was not found."
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Make sure batch belongs to the product
            |--------------------------------------------------------------------------
            */

            if ((int)$batch["product_id"] !== $product_id) {
                throw new Exception(
                    "Batch '" .
                    $batch["batch_number"] .
                    "' does not belong to the selected product."
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Make sure batch number matches
            |--------------------------------------------------------------------------
            */

            if ($batch["batch_number"] !== $batch_number) {
                throw new Exception(
                    "Batch information mismatch for return item #" .
                    $item["id"] .
                    "."
                );
            }

            $batches[$batch_key] = $batch;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | 5. Calculate total quantity being returned per product and batch
    |--------------------------------------------------------------------------
    */

    $product_return_totals = [];
    $batch_return_totals = [];

    foreach ($items as $item) {

        $product_id = (int)$item["product_id"];
        $batch_id   = (int)$item["batch_id"];
        $quantity   = (float)$item["quantity"];

        if (!isset($product_return_totals[$product_id])) {
            $product_return_totals[$product_id] = 0;
        }

        if (!isset($batch_return_totals[$batch_id])) {
            $batch_return_totals[$batch_id] = 0;
        }

        $product_return_totals[$product_id] += $quantity;
        $batch_return_totals[$batch_id] += $quantity;
    }

    /*
    |--------------------------------------------------------------------------
    | 6. Validate product stock before changing anything
    |--------------------------------------------------------------------------
    */

    foreach ($product_return_totals as $product_id => $return_quantity) {

        $current_stock = (float)$products[$product_id]["current_stock"];

        if ($return_quantity > $current_stock) {

            throw new Exception(
                "Insufficient product stock for '" .
                $products[$product_id]["product_name"] .
                "'. Current stock: " .
                number_format($current_stock, 2) .
                ", return quantity: " .
                number_format($return_quantity, 2) .
                "."
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | 7. Validate batch quantities before changing anything
    |--------------------------------------------------------------------------
    */

    foreach ($batch_return_totals as $batch_id => $return_quantity) {

        $batch_quantity = (float)$batches[$batch_id]["quantity"];

        if ($return_quantity > $batch_quantity) {

            throw new Exception(
                "Insufficient quantity in batch '" .
                $batches[$batch_id]["batch_number"] .
                "'. Available: " .
                number_format($batch_quantity, 2) .
                ", return quantity: " .
                number_format($return_quantity, 2) .
                "."
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | 8. Deduct product current_stock
    |--------------------------------------------------------------------------
    */

    foreach ($product_return_totals as $product_id => $return_quantity) {

        $before_stock =
            (float)$products[$product_id]["current_stock"];

        $after_stock =
            $before_stock - $return_quantity;

        if ($after_stock < 0) {
            $after_stock = 0;
        }

        $stmt = $pdo->prepare("
            UPDATE products
            SET
                current_stock = ?,
                updated_at = CURRENT_TIMESTAMP
            WHERE id = ?
        ");

        $stmt->execute([
            $after_stock,
            $product_id
        ]);

        /*
        |--------------------------------------------------------------------------
        | Store updated value for movement creation
        |--------------------------------------------------------------------------
        */

        $products[$product_id]["current_stock"] = $after_stock;
    }

    /*
    |--------------------------------------------------------------------------
    | 9. Deduct quantity from product_expiry batches
    |--------------------------------------------------------------------------
    */

    foreach ($batch_return_totals as $batch_id => $return_quantity) {

        $batch = $batches[$batch_id];

        $before_batch_quantity =
            (float)$batch["quantity"];

        $after_batch_quantity =
            $before_batch_quantity - $return_quantity;

        if ($after_batch_quantity < 0) {
            $after_batch_quantity = 0;
        }

        /*
        |--------------------------------------------------------------------------
        | Determine batch status
        |--------------------------------------------------------------------------
        */

        if ($after_batch_quantity <= 0) {

            $batch_status = "DEPLETED";

        } elseif (
            !empty($batch["expiry_date"]) &&
            $batch["expiry_date"] < date("Y-m-d")
        ) {

            $batch_status = "EXPIRED";

        } else {

            $batch_status = "ACTIVE";
        }

        $stmt = $pdo->prepare("
            UPDATE product_expiry
            SET
                quantity = ?,
                status = ?,
                updated_at = CURRENT_TIMESTAMP
            WHERE id = ?
        ");

        $stmt->execute([
            $after_batch_quantity,
            $batch_status,
            $batch_id
        ]);

        /*
        |--------------------------------------------------------------------------
        | Update stored batch quantity
        |--------------------------------------------------------------------------
        */

        $batches[$batch_id]["quantity"] = $after_batch_quantity;
        $batches[$batch_id]["status"] = $batch_status;
    }

    /*
    |--------------------------------------------------------------------------
    | 10. Create stock movement records
    |--------------------------------------------------------------------------
    |
    | Actual stock_movements columns:
    |
    | stock_before
    | stock_after
    | reference_number
    |
    */

    $reference_number = $return["return_number"];

    /*
    |--------------------------------------------------------------------------
    | Calculate movement before/after values correctly
    |--------------------------------------------------------------------------
    */

    $movement_product_stock = [];

    foreach ($products as $product_id => $product) {

        $movement_product_stock[$product_id] =
            (float)$product["current_stock"] +
            (float)$product_return_totals[$product_id];
    }

    foreach ($items as $item) {

        $product_id = (int)$item["product_id"];
        $batch_id   = (int)$item["batch_id"];
        $quantity   = (float)$item["quantity"];

        $stock_before =
            $movement_product_stock[$product_id];

        $stock_after =
            $stock_before - $quantity;

        if ($stock_after < 0) {
            $stock_after = 0;
        }

        $reason = trim($item["reason"]);

        if ($reason === "") {
            $reason = trim($return["return_number"]);
        }

        $notes = trim((string)$item["notes"]);

        if ($notes === "") {
            $notes =
                "Supplier return " .
                $return["return_number"];
        }

        $stmt = $pdo->prepare("
            INSERT INTO stock_movements (
                product_id,
                batch_id,
                movement_type,
                quantity,
                stock_before,
                stock_after,
                reason,
                notes,
                reference_number,
                created_by
            )
            VALUES (
                ?,
                ?,
                'SUPPLIER_RETURN',
                ?,
                ?,
                ?,
                ?,
                ?,
                ?,
                ?
            )
        ");

        $stmt->execute([
            $product_id,
            $batch_id,
            $quantity,
            $stock_before,
            $stock_after,
            $reason,
            $notes,
            $reference_number,
            $_SESSION["user_id"]
        ]);

        /*
        |--------------------------------------------------------------------------
        | Next movement for the same product starts from this balance
        |--------------------------------------------------------------------------
        */

        $movement_product_stock[$product_id] = $stock_after;
    }

    /*
    |--------------------------------------------------------------------------
    | 11. Mark purchase return as COMPLETED
    |--------------------------------------------------------------------------
    */

    $stmt = $pdo->prepare("
        UPDATE purchase_returns
        SET
            status = 'COMPLETED',
            updated_at = CURRENT_TIMESTAMP
        WHERE id = ?
          AND status = 'APPROVED'
    ");

    $stmt->execute([
        $return_id
    ]);

    if ($stmt->rowCount() !== 1) {
        throw new Exception(
            "The purchase return could not be marked as COMPLETED."
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 12. Purchase Audit Trail
    |--------------------------------------------------------------------------
    */

    $audit_description =
        "Purchase return " .
        $return["return_number"] .
        " completed. Stock and batch quantities were reduced " .
        "and supplier return stock movements were recorded.";

    $old_values = json_encode(
        [
            "return_number" => $return["return_number"],
            "status" => "APPROVED"
        ],
        JSON_UNESCAPED_UNICODE
    );

    $new_values = json_encode(
        [
            "return_number" => $return["return_number"],
            "status" => "COMPLETED",
            "stock_movement_type" => "SUPPLIER_RETURN",
            "affected_products" => count($product_return_totals),
            "affected_batches" => count($batch_return_totals),
            "total_return_quantity" =>
                array_sum($product_return_totals)
        ],
        JSON_UNESCAPED_UNICODE
    );

    $audit_stmt = $pdo->prepare("
        INSERT INTO purchase_audit_log (
            entity_type,
            entity_id,
            action,
            description,
            old_values,
            new_values,
            performed_by
        )
        VALUES (
            'PURCHASE_RETURN',
            ?,
            'COMPLETED',
            ?,
            ?,
            ?,
            ?
        )
    ");

    $audit_stmt->execute([
        $return_id,
        $audit_description,
        $old_values,
        $new_values,
        $_SESSION["user_id"]
    ]);

    /*
    |--------------------------------------------------------------------------
    | 13. Commit everything
    |--------------------------------------------------------------------------
    */

    $pdo->commit();

    /*
    |--------------------------------------------------------------------------
    | 14. Return to purchase return view
    |--------------------------------------------------------------------------
    */

    header(
        "Location: purchase_return_view.php?id=" .
        $return_id .
        "&completed=1"
    );

    exit;

} catch (Throwable $e) {

    /*
    |--------------------------------------------------------------------------
    | Roll back ALL changes if anything fails
    |--------------------------------------------------------------------------
    */

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    die(
        "Unable to complete purchase return: " .
        htmlspecialchars($e->getMessage())
    );
}
?>