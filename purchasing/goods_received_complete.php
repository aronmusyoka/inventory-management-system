<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";

$is_admin = isset($_SESSION["role"]) && $_SESSION["role"] === "admin";

if (!$is_admin) {
    http_response_code(403);
    die("Access denied. Only administrators can complete Goods Received Notes.");
}

/* =========================
   CSRF
========================= */

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Location: goods_received.php");
    exit;
}

$csrf_token = $_POST["csrf_token"] ?? "";

if (!hash_equals($_SESSION["csrf_token"], $csrf_token)) {
    die("Invalid security token. Please refresh the page and try again.");
}

/* =========================
   VALIDATE GRN ID
========================= */

$grn_id = filter_input(INPUT_POST, "grn_id", FILTER_VALIDATE_INT);

if (!$grn_id) {
    die("Invalid Goods Received ID.");
}

$created_by = (int)$_SESSION["user_id"];

/* =========================
   HELPER
========================= */

function generateStockReference(PDO $pdo): string
{
    do {
        $reference = "GRN-" . date("Ymd") . "-" . random_int(100000, 999999);

        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM stock_movements
            WHERE reference_number = ?
        ");

        $stmt->execute([$reference]);

        $exists = (int)$stmt->fetchColumn() > 0;

    } while ($exists);

    return $reference;
}

/* =========================
   PROCESS
========================= */

try {

    $pdo->beginTransaction();

    /* =========================
       LOCK GRN
    ========================= */

    $stmt = $pdo->prepare("
        SELECT
            gr.*,
            po.po_number,
            po.status AS po_status,
            po.supplier_id AS po_supplier_id
        FROM goods_received gr
        INNER JOIN purchase_orders po
            ON po.id = gr.purchase_order_id
        WHERE gr.id = ?
        FOR UPDATE
    ");

    $stmt->execute([$grn_id]);

    $grn = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$grn) {
        throw new Exception("Goods Received Note not found.");
    }

    /* =========================
       PREVENT DOUBLE COMPLETION
    ========================= */

    if ($grn["status"] === "COMPLETED") {
        throw new Exception("This Goods Received Note has already been completed.");
    }

    if (!in_array(
        $grn["status"],
        ["RECEIVED", "PARTIALLY_ACCEPTED"],
        true
    )) {
        throw new Exception(
            "Only RECEIVED or PARTIALLY_ACCEPTED GRNs can be completed."
        );
    }

    /* =========================
       LOCK PO
    ========================= */

    $stmt = $pdo->prepare("
        SELECT *
        FROM purchase_orders
        WHERE id = ?
        FOR UPDATE
    ");

    $stmt->execute([
        $grn["purchase_order_id"]
    ]);

    $purchase_order = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$purchase_order) {
        throw new Exception("Purchase Order not found.");
    }

    /* =========================
       LOAD AND LOCK GRN ITEMS
    ========================= */

    $stmt = $pdo->prepare("
        SELECT
            gri.*,
            p.product_name,
            p.sku,
            poi.id AS po_item_id,
            poi.ordered_quantity AS po_ordered_quantity,
            poi.received_quantity AS po_received_quantity,
            poi.outstanding_quantity AS po_outstanding_quantity
        FROM goods_received_items gri
        INNER JOIN products p
            ON p.id = gri.product_id
        INNER JOIN purchase_order_items poi
            ON poi.id = gri.purchase_order_item_id
        WHERE gri.goods_received_id = ?
        FOR UPDATE
    ");

    $stmt->execute([$grn_id]);

    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!$items) {
        throw new Exception("This GRN has no items.");
    }

    /* =========================
       PREPARE QUERIES
    ========================= */

    $lock_product = $pdo->prepare("
        SELECT *
        FROM products
        WHERE id = ?
        FOR UPDATE
    ");

    $find_batch = $pdo->prepare("
        SELECT *
        FROM product_expiry
        WHERE product_id = ?
          AND batch_number = ?
        LIMIT 1
        FOR UPDATE
    ");

    $insert_batch = $pdo->prepare("
        INSERT INTO product_expiry (
            product_id,
            batch_number,
            expiry_date,
            quantity,
            notes,
            status,
            created_by
        )
        VALUES (?, ?, ?, ?, ?, 'ACTIVE', ?)
    ");

    $update_batch = $pdo->prepare("
        UPDATE product_expiry
        SET
            quantity = ?,
            status = ?,
            updated_at = CURRENT_TIMESTAMP
        WHERE id = ?
    ");

    $update_product = $pdo->prepare("
        UPDATE products
        SET current_stock = ?
        WHERE id = ?
    ");

    $insert_movement = $pdo->prepare("
        INSERT INTO stock_movements (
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
        VALUES (?, ?, 'IN', ?, ?, ?, ?, ?, ?, ?)
    ");

    $update_po_item = $pdo->prepare("
        UPDATE purchase_order_items
        SET
            received_quantity = ?,
            outstanding_quantity = ?
        WHERE id = ?
    ");

    /* =========================
       PROCESS EACH ITEM
    ========================= */

    $processed_items = 0;
    $stock_added = 0.00;
    $physical_received = 0.00;

    foreach ($items as $item) {

        $received_quantity = (float)$item["received_quantity"];
        $accepted_quantity = (float)$item["accepted_quantity"];
        $rejected_quantity = (float)$item["rejected_quantity"];
        $damaged_quantity = (float)$item["damaged_quantity"];

        $physical_received += $received_quantity;

        /* =========================
           BASIC QUANTITY VALIDATION
        ========================= */

        if ($received_quantity < 0) {
            throw new Exception(
                "Invalid received quantity for " .
                $item["product_name"] . "."
            );
        }

        if ($accepted_quantity < 0 ||
            $rejected_quantity < 0 ||
            $damaged_quantity < 0
        ) {
            throw new Exception(
                "Invalid quantities for " .
                $item["product_name"] . "."
            );
        }

        $quantity_check =
            $accepted_quantity +
            $rejected_quantity +
            $damaged_quantity;

        if (abs($quantity_check - $received_quantity) > 0.001) {
            throw new Exception(
                "Quantity mismatch for " .
                $item["product_name"] .
                ". Accepted + Rejected + Damaged must equal Received."
            );
        }

        /* =========================
           LOCK PRODUCT
        ========================= */

        $lock_product->execute([
            $item["product_id"]
        ]);

        $product = $lock_product->fetch(PDO::FETCH_ASSOC);

        if (!$product) {
            throw new Exception(
                "Product not found for " .
                $item["product_name"] . "."
            );
        }

        $product_stock_before = (float)$product["current_stock"];

        /* =========================
           UPDATE ACCEPTED STOCK
        ========================= */

        if ($accepted_quantity > 0) {

            $batch_number = trim($item["batch_number"]);

            if ($batch_number === "") {
                throw new Exception(
                    "Batch number is required for accepted goods for " .
                    $item["product_name"] . "."
                );
            }

            /* -------------------------
               Validate expiry
            ------------------------- */

            $expiry_date = $item["expiry_date"];

            if ($expiry_date !== null && $expiry_date !== "") {

                $expiry_timestamp = strtotime($expiry_date);

                if ($expiry_timestamp === false) {
                    throw new Exception(
                        "Invalid expiry date for batch " .
                        $batch_number . "."
                    );
                }

                if ($expiry_date < date("Y-m-d")) {
                    throw new Exception(
                        "Cannot add accepted goods into an expired batch: " .
                        $batch_number . "."
                    );
                }

            } else {
                $expiry_date = null;
            }

            /* -------------------------
               Find existing batch
            ------------------------- */

            $find_batch->execute([
                $item["product_id"],
                $batch_number
            ]);

            $batch = $find_batch->fetch(PDO::FETCH_ASSOC);

            if ($batch) {

                /* -------------------------
                   Validate expiry consistency
                ------------------------- */

                $existing_expiry = $batch["expiry_date"];

                if (
                    $existing_expiry !== null &&
                    $expiry_date !== null &&
                    $existing_expiry !== $expiry_date
                ) {
                    throw new Exception(
                        "Expiry date mismatch for existing batch " .
                        $batch_number .
                        ". Existing expiry date is " .
                        $existing_expiry . "."
                    );
                }

                /*
                 * If existing batch already has an expiry date,
                 * use that date.
                 */
                if ($existing_expiry !== null) {
                    $expiry_date = $existing_expiry;
                }

                /*
                 * Do not receive into a batch that is already
                 * expired.
                 */
                if (
                    $batch["expiry_date"] !== null &&
                    $batch["expiry_date"] < date("Y-m-d") &&
                    (float)$batch["quantity"] > 0
                ) {
                    throw new Exception(
                        "Cannot receive goods into expired batch " .
                        $batch_number . "."
                    );
                }

                if ($batch["status"] === "DEPLETED") {
                    /*
                     * A depleted batch can receive new stock if
                     * its batch identity remains valid.
                     */
                }

                $batch_stock_before = (float)$batch["quantity"];

                $new_batch_quantity =
                    $batch_stock_before +
                    $accepted_quantity;

                if (
                    $expiry_date !== null &&
                    $expiry_date < date("Y-m-d")
                ) {
                    $new_batch_status = "EXPIRED";
                } else {
                    $new_batch_status = "ACTIVE";
                }

                $update_batch->execute([
                    $new_batch_quantity,
                    $new_batch_status,
                    $batch["id"]
                ]);

                $batch_id = (int)$batch["id"];

            } else {

                /* -------------------------
                   Create new batch
                ------------------------- */

                $batch_notes =
                    "Created from GRN " .
                    $grn["grn_number"] .
                    " / PO " .
                    $grn["po_number"];

                $insert_batch->execute([
                    $item["product_id"],
                    $batch_number,
                    $expiry_date,
                    $accepted_quantity,
                    $batch_notes,
                    $created_by
                ]);

                $batch_id = (int)$pdo->lastInsertId();

                $batch_stock_before = 0.00;
            }

            /* -------------------------
               Update product stock
            ------------------------- */

            $product_stock_after =
                $product_stock_before +
                $accepted_quantity;

            $update_product->execute([
                $product_stock_after,
                $item["product_id"]
            ]);

            /* -------------------------
               Stock movement
            ------------------------- */

            $reference_number = generateStockReference($pdo);

            $movement_notes =
                "GRN: " .
                $grn["grn_number"] .
                " | PO: " .
                $grn["po_number"] .
                " | Accepted quantity: " .
                number_format($accepted_quantity, 2) .
                " | Rejected: " .
                number_format($rejected_quantity, 2) .
                " | Damaged: " .
                number_format($damaged_quantity, 2);

            $insert_movement->execute([
                $item["product_id"],
                $batch_id,
                $accepted_quantity,
                $product_stock_before,
                $product_stock_after,
                "Purchase Receipt - " . $grn["grn_number"],
                $movement_notes,
                $created_by,
                $reference_number
            ]);

            $stock_added += $accepted_quantity;
        }

        /* =========================
           UPDATE PO ITEM
           All physically received
           quantities count toward
           PO fulfillment.
        ========================= */

        $old_received =
            (float)$item["po_received_quantity"];

        $ordered =
            (float)$item["po_ordered_quantity"];

        $new_received =
            $old_received +
            $received_quantity;

        if ($new_received > $ordered + 0.001) {
            throw new Exception(
                "PO received quantity would exceed ordered quantity for " .
                $item["product_name"] . "."
            );
        }

        $new_outstanding =
            max(0, $ordered - $new_received);

        $update_po_item->execute([
            $new_received,
            $new_outstanding,
            $item["po_item_id"]
        ]);

        $processed_items++;
    }

    /* =========================
       DETERMINE PO STATUS
    ========================= */

    $stmt = $pdo->prepare("
        SELECT
            COUNT(*) AS total_items,
            SUM(
                CASE
                    WHEN outstanding_quantity > 0.001
                    THEN 1
                    ELSE 0
                END
            ) AS outstanding_items
        FROM purchase_order_items
        WHERE purchase_order_id = ?
    ");

    $stmt->execute([
        $grn["purchase_order_id"]
    ]);

    $po_summary = $stmt->fetch(PDO::FETCH_ASSOC);

    if (
        (int)$po_summary["outstanding_items"] > 0
    ) {
        $new_po_status = "PARTIALLY_RECEIVED";
    } else {
        $new_po_status = "RECEIVED";
    }

    /* =========================
       UPDATE PO
    ========================= */

    $stmt = $pdo->prepare("
        UPDATE purchase_orders
        SET status = ?
        WHERE id = ?
    ");

    $stmt->execute([
        $new_po_status,
        $grn["purchase_order_id"]
    ]);

    /* =========================
       COMPLETE GRN
    ========================= */

    $stmt = $pdo->prepare("
        UPDATE goods_received
        SET
            status = 'COMPLETED',
            completed_by = ?,
            completed_at = NOW()
        WHERE id = ?
    ");

    $stmt->execute([
        $created_by,
        $grn_id
    ]);

    /* =========================
       AUDIT LOG
    ========================= */

    $old_values = json_encode([
        "status" => $grn["status"],
        "purchase_order_status" => $purchase_order["status"]
    ]);

    $new_values = json_encode([
        "status" => "COMPLETED",
        "purchase_order_status" => $new_po_status,
        "processed_items" => $processed_items,
        "physical_received_quantity" => $physical_received,
        "accepted_stock_added" => $stock_added
    ]);

    $stmt = $pdo->prepare("
        INSERT INTO purchase_audit_log (
            entity_type,
            entity_id,
            action,
            description,
            old_values,
            new_values,
            performed_by
        )
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ");

    $stmt->execute([
        "GOODS_RECEIVED",
        $grn_id,
        "COMPLETED",
        "Completed GRN " .
        $grn["grn_number"] .
        ". Accepted goods were posted to inventory.",
        $old_values,
        $new_values,
        $created_by
    ]);

    /* =========================
       COMMIT
    ========================= */

    $pdo->commit();

    header(
        "Location: goods_received_view.php?id=" .
        $grn_id .
        "&completed=1"
    );

    exit;

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    $message = $e->getMessage();

    header(
        "Location: goods_received_view.php?id=" .
        $grn_id .
        "&error=" .
        urlencode($message)
    );

    exit;
}