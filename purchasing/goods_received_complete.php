<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";

$is_admin = isset($_SESSION["role"]) && $_SESSION["role"] === "admin";

if (!$is_admin) {
    http_response_code(403);
    die("Access denied. Only administrators can complete Goods Received Notes.");
}


/* =========================================================
   CSRF
========================================================= */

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


/* =========================================================
   VALIDATE GRN ID
========================================================= */

$grn_id = filter_input(
    INPUT_POST,
    "grn_id",
    FILTER_VALIDATE_INT
);

if (!$grn_id) {
    die("Invalid Goods Received ID.");
}

$created_by = (int)($_SESSION["user_id"] ?? 0);

if ($created_by <= 0) {
    die("Invalid user session.");
}


/* =========================================================
   HELPER
========================================================= */

function generateStockReference(PDO $pdo): string
{
    do {

        $reference =
            "GRN-" .
            date("Ymd") .
            "-" .
            random_int(100000, 999999);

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


/* =========================================================
   PROCESS
========================================================= */

try {

    $pdo->beginTransaction();


    /* =====================================================
       LOCK GRN
    ===================================================== */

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
        throw new Exception(
            "Goods Received Note not found."
        );
    }


    /* =====================================================
       PREVENT DOUBLE COMPLETION
    ===================================================== */

    if ($grn["status"] === "COMPLETED") {
        throw new Exception(
            "This Goods Received Note has already been completed."
        );
    }


    if (
        !in_array(
            $grn["status"],
            [
                "RECEIVED",
                "PARTIALLY_ACCEPTED"
            ],
            true
        )
    ) {
        throw new Exception(
            "Only RECEIVED or PARTIALLY_ACCEPTED GRNs can be completed."
        );
    }


    /* =====================================================
       LOCK PURCHASE ORDER
    ===================================================== */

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
        throw new Exception(
            "Purchase Order not found."
        );
    }


    /* =====================================================
       LOAD AND LOCK GRN ITEMS
    ===================================================== */

    $stmt = $pdo->prepare("
        SELECT
            gri.*,

            p.product_name,
            p.sku,
            p.unit AS product_base_unit,

            poi.id AS po_item_id,
            poi.ordered_quantity AS po_ordered_quantity,
            poi.received_quantity AS po_received_quantity,
            poi.outstanding_quantity AS po_outstanding_quantity,

            poi.unit_id AS po_unit_id,
            poi.unit_name AS po_unit_name,
            poi.conversion_factor AS po_conversion_factor

        FROM goods_received_items gri

        INNER JOIN products p
            ON p.id = gri.product_id

        INNER JOIN purchase_order_items poi
            ON poi.id = gri.purchase_order_item_id

        WHERE gri.goods_received_id = ?

        FOR UPDATE
    ");

    $stmt->execute([
        $grn_id
    ]);

    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!$items) {
        throw new Exception(
            "This GRN has no items."
        );
    }


    /* =====================================================
       PREPARE QUERIES
    ===================================================== */

    /*
    |--------------------------------------------------------------------------
    | Lock product
    |--------------------------------------------------------------------------
    */

    $lock_product = $pdo->prepare("
        SELECT *
        FROM products
        WHERE id = ?
        FOR UPDATE
    ");


    /*
    |--------------------------------------------------------------------------
    | Find batch
    |--------------------------------------------------------------------------
    |
    | IMPORTANT:
    | product_expiry.quantity is stored in the PRODUCT BASE UNIT.
    |
    */

    $find_batch = $pdo->prepare("
        SELECT *
        FROM product_expiry
        WHERE product_id = ?
          AND batch_number = ?
        LIMIT 1
        FOR UPDATE
    ");


    /*
    |--------------------------------------------------------------------------
    | Insert batch
    |--------------------------------------------------------------------------
    |
    | quantity is BASE UNIT quantity.
    |
    */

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
        VALUES (
            ?,
            ?,
            ?,
            ?,
            ?,
            'ACTIVE',
            ?
        )
    ");


    /*
    |--------------------------------------------------------------------------
    | Update batch
    |--------------------------------------------------------------------------
    */

    $update_batch = $pdo->prepare("
        UPDATE product_expiry
        SET
            quantity = ?,
            status = ?,
            updated_at = CURRENT_TIMESTAMP
        WHERE id = ?
    ");


    /*
    |--------------------------------------------------------------------------
    | Update product base stock
    |--------------------------------------------------------------------------
    */

    $update_product = $pdo->prepare("
        UPDATE products
        SET
            current_stock = ?
        WHERE id = ?
    ");


    /*
    |--------------------------------------------------------------------------
    | Stock movement
    |--------------------------------------------------------------------------
    |
    | quantity is BASE UNIT quantity.
    |
    */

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
        VALUES (
            ?,
            ?,
            'IN',
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?
        )
    ");


    /*
    |--------------------------------------------------------------------------
    | Update PO item
    |--------------------------------------------------------------------------
    |
    | These remain PURCHASE UNIT quantities.
    |
    */

    $update_po_item = $pdo->prepare("
        UPDATE purchase_order_items
        SET
            received_quantity = ?,
            outstanding_quantity = ?
        WHERE id = ?
    ");


    /* =====================================================
       PROCESS EACH ITEM
    ===================================================== */

    $processed_items = 0;

    /*
    |--------------------------------------------------------------------------
    | Total physical quantity received
    |--------------------------------------------------------------------------
    | Purchase-unit quantity.
    |--------------------------------------------------------------------------
    */

    $physical_received = 0.00;


    /*
    |--------------------------------------------------------------------------
    | Total accepted stock added
    |--------------------------------------------------------------------------
    | BASE-unit quantity.
    |--------------------------------------------------------------------------
    */

    $stock_added = 0.00;


    /*
    |--------------------------------------------------------------------------
    | Total rejected quantity
    |--------------------------------------------------------------------------
    | Purchase-unit quantity.
    |--------------------------------------------------------------------------
    */

    $rejected_total = 0.00;


    /*
    |--------------------------------------------------------------------------
    | Total damaged quantity
    |--------------------------------------------------------------------------
    | Purchase-unit quantity.
    |--------------------------------------------------------------------------
    */

    $damaged_total = 0.00;


    foreach ($items as $item) {

        /* =================================================
           PURCHASE-UNIT QUANTITIES
        ================================================= */

        $received_quantity =
            (float)$item["received_quantity"];

        $accepted_quantity =
            (float)$item["accepted_quantity"];

        $rejected_quantity =
            (float)$item["rejected_quantity"];

        $damaged_quantity =
            (float)$item["damaged_quantity"];


        $physical_received +=
            $received_quantity;

        $rejected_total +=
            $rejected_quantity;

        $damaged_total +=
            $damaged_quantity;


        /* =================================================
           BASIC QUANTITY VALIDATION
        ================================================= */

        if ($received_quantity < 0) {

            throw new Exception(
                "Invalid received quantity for " .
                $item["product_name"] .
                "."
            );
        }


        if (
            $accepted_quantity < 0 ||
            $rejected_quantity < 0 ||
            $damaged_quantity < 0
        ) {

            throw new Exception(
                "Invalid quantities for " .
                $item["product_name"] .
                "."
            );
        }


        /*
        |--------------------------------------------------------------------------
        | Accepted + Rejected + Damaged = Received
        |--------------------------------------------------------------------------
        */

        $quantity_check =
            $accepted_quantity +
            $rejected_quantity +
            $damaged_quantity;


        if (
            abs(
                $quantity_check -
                $received_quantity
            ) > 0.001
        ) {

            throw new Exception(
                "Quantity mismatch for " .
                $item["product_name"] .
                ". Accepted + Rejected + Damaged must equal Received."
            );
        }


        /* =================================================
           CONVERSION DATA
        ================================================= */

        /*
        |--------------------------------------------------------------------------
        | The GRN's saved conversion factor is authoritative.
        |--------------------------------------------------------------------------
        |
        | We do NOT read the current product_units conversion
        | factor here.
        |
        | This protects historical transactions if the unit
        | configuration is changed later.
        |--------------------------------------------------------------------------
        */

        $conversion_factor =
            (float)(
                $item["conversion_factor"] ?? 1
            );


        if ($conversion_factor <= 0) {

            /*
            |--------------------------------------------------------------------------
            | Backward compatibility:
            | If an older GRN somehow has no conversion factor,
            | treat it as 1 base unit.
            |--------------------------------------------------------------------------
            */

            $conversion_factor = 1.0000;
        }


        $unit_name =
            trim(
                (string)(
                    $item["unit_name"] ??
                    ""
                )
            );


        if ($unit_name === "") {

            $unit_name =
                trim(
                    (string)(
                        $item["po_unit_name"] ??
                        $item["product_base_unit"] ??
                        ""
                    )
                );
        }


        $base_unit =
            trim(
                (string)(
                    $item["product_base_unit"] ??
                    ""
                )
            );


        /* =================================================
           BASE QUANTITY CALCULATION
        ================================================= */

        /*
        |--------------------------------------------------------------------------
        | Received base quantity
        |--------------------------------------------------------------------------
        */

        $calculated_received_base =
            $received_quantity *
            $conversion_factor;


        /*
        |--------------------------------------------------------------------------
        | Accepted base quantity
        |--------------------------------------------------------------------------
        */

        $calculated_accepted_base =
            $accepted_quantity *
            $conversion_factor;


        /*
        |--------------------------------------------------------------------------
        | Rejected base quantity
        |--------------------------------------------------------------------------
        */

        $calculated_rejected_base =
            $rejected_quantity *
            $conversion_factor;


        /*
        |--------------------------------------------------------------------------
        | Damaged base quantity
        |--------------------------------------------------------------------------
        */

        $calculated_damaged_base =
            $damaged_quantity *
            $conversion_factor;


        /* =================================================
           VALIDATE SAVED GRN BASE QUANTITIES
        ================================================= */

        /*
        |--------------------------------------------------------------------------
        | New GRNs already contain these values.
        |
        | We verify them against the saved conversion factor.
        |
        | If this is an older GRN where the base field is zero,
        | we calculate it for backward compatibility.
        |--------------------------------------------------------------------------
        */

        $stored_accepted_base =
            (float)(
                $item["accepted_base_quantity"] ?? 0
            );


        if (
            $accepted_quantity > 0 &&
            $stored_accepted_base <= 0
        ) {

            $accepted_base_quantity =
                $calculated_accepted_base;

        } else {

            $accepted_base_quantity =
                $stored_accepted_base;

            /*
            |--------------------------------------------------------------------------
            | Verify the stored base quantity.
            |--------------------------------------------------------------------------
            */

            if (
                abs(
                    $accepted_base_quantity -
                    $calculated_accepted_base
                ) > 0.001
            ) {

                throw new Exception(
                    "Base quantity mismatch for " .
                    $item["product_name"] .
                    ". The GRN conversion data is inconsistent."
                );
            }
        }


        /*
        |--------------------------------------------------------------------------
        | Other base quantities.
        |--------------------------------------------------------------------------
        |
        | These are calculated for validation/audit purposes.
        |--------------------------------------------------------------------------
        */

        $stored_received_base =
            (float)(
                $item["received_base_quantity"] ?? 0
            );

        if (
            $received_quantity > 0 &&
            $stored_received_base <= 0
        ) {

            $received_base_quantity =
                $calculated_received_base;

        } else {

            $received_base_quantity =
                $stored_received_base;

            if (
                abs(
                    $received_base_quantity -
                    $calculated_received_base
                ) > 0.001
            ) {

                throw new Exception(
                    "Received base quantity mismatch for " .
                    $item["product_name"] .
                    "."
                );
            }
        }


        /*
        |--------------------------------------------------------------------------
        | Rejected base quantity
        |--------------------------------------------------------------------------
        */

        $stored_rejected_base =
            (float)(
                $item["rejected_base_quantity"] ?? 0
            );


        if (
            $rejected_quantity > 0 &&
            $stored_rejected_base <= 0
        ) {

            $rejected_base_quantity =
                $calculated_rejected_base;

        } else {

            $rejected_base_quantity =
                $stored_rejected_base;

            if (
                abs(
                    $rejected_base_quantity -
                    $calculated_rejected_base
                ) > 0.001
            ) {

                throw new Exception(
                    "Rejected base quantity mismatch for " .
                    $item["product_name"] .
                    "."
                );
            }
        }


        /*
        |--------------------------------------------------------------------------
        | Damaged base quantity
        |--------------------------------------------------------------------------
        */

        $stored_damaged_base =
            (float)(
                $item["damaged_base_quantity"] ?? 0
            );


        if (
            $damaged_quantity > 0 &&
            $stored_damaged_base <= 0
        ) {

            $damaged_base_quantity =
                $calculated_damaged_base;

        } else {

            $damaged_base_quantity =
                $stored_damaged_base;

            if (
                abs(
                    $damaged_base_quantity -
                    $calculated_damaged_base
                ) > 0.001
            ) {

                throw new Exception(
                    "Damaged base quantity mismatch for " .
                    $item["product_name"] .
                    "."
                );
            }
        }


        /* =================================================
           LOCK PRODUCT
        ================================================= */

        $lock_product->execute([
            $item["product_id"]
        ]);

        $product =
            $lock_product->fetch(PDO::FETCH_ASSOC);


        if (!$product) {

            throw new Exception(
                "Product not found for " .
                $item["product_name"] .
                "."
            );
        }


        /*
        |--------------------------------------------------------------------------
        | Product current_stock is always BASE UNIT stock.
        |--------------------------------------------------------------------------
        */

        $product_stock_before =
            (float)$product["current_stock"];


        /* =================================================
           UPDATE ACCEPTED STOCK
        ================================================= */

        if ($accepted_base_quantity > 0) {

            /*
            |--------------------------------------------------------------------------
            | Batch number
            |--------------------------------------------------------------------------
            */

            $batch_number =
                trim(
                    (string)$item["batch_number"]
                );


            if ($batch_number === "") {

                throw new Exception(
                    "Batch number is required for accepted goods for " .
                    $item["product_name"] .
                    "."
                );
            }


            /* =================================================
               VALIDATE EXPIRY
            ================================================= */

            $expiry_date =
                $item["expiry_date"];


            if (
                $expiry_date !== null &&
                $expiry_date !== ""
            ) {

                $expiry_timestamp =
                    strtotime($expiry_date);


                if ($expiry_timestamp === false) {

                    throw new Exception(
                        "Invalid expiry date for batch " .
                        $batch_number .
                        "."
                    );
                }


                /*
                |--------------------------------------------------------------------------
                | Do not receive new stock into a batch whose
                | expiry date has already passed.
                |--------------------------------------------------------------------------
                */

                if (
                    $expiry_date <
                    date("Y-m-d")
                ) {

                    throw new Exception(
                        "Cannot add accepted goods into an expired batch: " .
                        $batch_number .
                        "."
                    );
                }

            } else {

                $expiry_date = null;
            }


            /* =================================================
               FIND EXISTING BATCH
            ================================================= */

            $find_batch->execute([
                $item["product_id"],
                $batch_number
            ]);


            $batch =
                $find_batch->fetch(PDO::FETCH_ASSOC);


            if ($batch) {

                /*
                |--------------------------------------------------------------------------
                | Existing batch expiry consistency
                |--------------------------------------------------------------------------
                */

                $existing_expiry =
                    $batch["expiry_date"];


                if (
                    $existing_expiry !== null &&
                    $expiry_date !== null &&
                    $existing_expiry !== $expiry_date
                ) {

                    throw new Exception(
                        "Expiry date mismatch for existing batch " .
                        $batch_number .
                        ". Existing expiry date is " .
                        $existing_expiry .
                        "."
                    );
                }


                /*
                |--------------------------------------------------------------------------
                | If existing batch has an expiry date,
                | keep that historical expiry date.
                |--------------------------------------------------------------------------
                */

                if ($existing_expiry !== null) {
                    $expiry_date =
                        $existing_expiry;
                }


                /*
                |--------------------------------------------------------------------------
                | Do not receive stock into an already
                | expired batch.
                |--------------------------------------------------------------------------
                */

                if (
                    $batch["expiry_date"] !== null &&
                    $batch["expiry_date"] <
                    date("Y-m-d") &&
                    (float)$batch["quantity"] > 0
                ) {

                    throw new Exception(
                        "Cannot receive goods into expired batch " .
                        $batch_number .
                        "."
                    );
                }


                /*
                |--------------------------------------------------------------------------
                | Existing batch quantity is BASE UNIT quantity.
                |--------------------------------------------------------------------------
                */

                $batch_stock_before =
                    (float)$batch["quantity"];


                /*
                |--------------------------------------------------------------------------
                | ADD BASE QUANTITY
                |--------------------------------------------------------------------------
                */

                $new_batch_quantity =
                    $batch_stock_before +
                    $accepted_base_quantity;


                /*
                |--------------------------------------------------------------------------
                | Batch status
                |--------------------------------------------------------------------------
                */

                if (
                    $expiry_date !== null &&
                    $expiry_date < date("Y-m-d")
                ) {

                    $new_batch_status =
                        "EXPIRED";

                } else {

                    $new_batch_status =
                        "ACTIVE";
                }


                $update_batch->execute([
                    $new_batch_quantity,
                    $new_batch_status,
                    $batch["id"]
                ]);


                $batch_id =
                    (int)$batch["id"];

            } else {

                /* =================================================
                   CREATE NEW BATCH
                ================================================= */

                $batch_notes =
                    "Created from GRN " .
                    $grn["grn_number"] .
                    " / PO " .
                    $grn["po_number"] .
                    " | Received " .
                    number_format(
                        $accepted_quantity,
                        4
                    ) .
                    " " .
                    $unit_name .
                    " = " .
                    number_format(
                        $accepted_base_quantity,
                        4
                    ) .
                    " " .
                    $base_unit;


                /*
                |--------------------------------------------------------------------------
                | Store BASE quantity in product_expiry.
                |--------------------------------------------------------------------------
                */

                $insert_batch->execute([
                    $item["product_id"],
                    $batch_number,
                    $expiry_date,
                    $accepted_base_quantity,
                    $batch_notes,
                    $created_by
                ]);


                $batch_id =
                    (int)$pdo->lastInsertId();


                $batch_stock_before =
                    0.00;
            }


            /* =================================================
               UPDATE PRODUCT STOCK
            ================================================= */

            /*
            |--------------------------------------------------------------------------
            | IMPORTANT:
            |
            | products.current_stock is BASE UNIT stock.
            |
            | Example:
            |
            | Before = 10 Bottles
            | Accepted = 2 Crates
            | Conversion = 24
            |
            | After = 58 Bottles
            |--------------------------------------------------------------------------
            */

            $product_stock_after =
                $product_stock_before +
                $accepted_base_quantity;


            $update_product->execute([
                $product_stock_after,
                $item["product_id"]
            ]);


            /* =================================================
               STOCK MOVEMENT
            ================================================= */

            $reference_number =
                generateStockReference($pdo);


            $movement_notes =
                "GRN: " .
                $grn["grn_number"] .
                " | PO: " .
                $grn["po_number"] .
                " | Purchase unit: " .
                $unit_name .
                " | Conversion: 1 " .
                $unit_name .
                " = " .
                number_format(
                    $conversion_factor,
                    4
                ) .
                " " .
                $base_unit .
                " | Accepted purchase quantity: " .
                number_format(
                    $accepted_quantity,
                    4
                ) .
                " " .
                $unit_name .
                " | Accepted base quantity: " .
                number_format(
                    $accepted_base_quantity,
                    4
                ) .
                " " .
                $base_unit .
                " | Rejected: " .
                number_format(
                    $rejected_quantity,
                    4
                ) .
                " " .
                $unit_name .
                " | Damaged: " .
                number_format(
                    $damaged_quantity,
                    4
                ) .
                " " .
                $unit_name;


            /*
            |--------------------------------------------------------------------------
            | IMPORTANT:
            | stock_movements.quantity is BASE quantity.
            |--------------------------------------------------------------------------
            */

            $insert_movement->execute([

                $item["product_id"],

                $batch_id,

                $accepted_base_quantity,

                $product_stock_before,

                $product_stock_after,

                "Purchase Receipt - " .
                $grn["grn_number"],

                $movement_notes,

                $created_by,

                $reference_number
            ]);


            /*
            |--------------------------------------------------------------------------
            | Add BASE quantity to total stock-added figure.
            |--------------------------------------------------------------------------
            */

            $stock_added +=
                $accepted_base_quantity;
        }


        /* =================================================
           UPDATE PO ITEM
        ================================================= */

        /*
        |--------------------------------------------------------------------------
        | IMPORTANT:
        |
        | PO received_quantity and outstanding_quantity
        | remain in PURCHASE UNITS.
        |
        | Example:
        |
        | Ordered = 10 Crates
        | Previously received = 2 Crates
        | This GRN = 3 Crates
        |
        | New received = 5 Crates
        | Outstanding = 5 Crates
        |--------------------------------------------------------------------------
        */

        $old_received =
            (float)$item["po_received_quantity"];


        $ordered =
            (float)$item["po_ordered_quantity"];


        $new_received =
            $old_received +
            $received_quantity;


        if (
            $new_received >
            $ordered + 0.001
        ) {

            throw new Exception(
                "PO received quantity would exceed ordered quantity for " .
                $item["product_name"] .
                "."
            );
        }


        $new_outstanding =
            max(
                0,
                $ordered -
                $new_received
            );


        $update_po_item->execute([
            $new_received,
            $new_outstanding,
            $item["po_item_id"]
        ]);


        $processed_items++;
    }


    /* =====================================================
       DETERMINE PURCHASE ORDER STATUS
    ===================================================== */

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

    $po_summary =
        $stmt->fetch(PDO::FETCH_ASSOC);


    if (
        (int)$po_summary["outstanding_items"] > 0
    ) {

        $new_po_status =
            "PARTIALLY_RECEIVED";

    } else {

        $new_po_status =
            "RECEIVED";
    }


    /* =====================================================
       UPDATE PURCHASE ORDER
    ===================================================== */

    $stmt = $pdo->prepare("
        UPDATE purchase_orders
        SET status = ?
        WHERE id = ?
    ");

    $stmt->execute([
        $new_po_status,
        $grn["purchase_order_id"]
    ]);


    /* =====================================================
       COMPLETE GRN
    ===================================================== */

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


    /* =====================================================
       AUDIT LOG
    ===================================================== */

    $old_values = json_encode(
        [
            "status" =>
                $grn["status"],

            "purchase_order_status" =>
                $purchase_order["status"]
        ],
        JSON_UNESCAPED_UNICODE
    );


    $new_values = json_encode(
        [
            "status" =>
                "COMPLETED",

            "purchase_order_status" =>
                $new_po_status,

            "processed_items" =>
                $processed_items,

            /*
            |--------------------------------------------------------------------------
            | Physical received quantity is purchase-unit quantity.
            |--------------------------------------------------------------------------
            */

            "physical_received_quantity" =>
                $physical_received,

            /*
            |--------------------------------------------------------------------------
            | Stock added is BASE UNIT quantity.
            |--------------------------------------------------------------------------
            */

            "accepted_stock_added_base_quantity" =>
                $stock_added,

            "rejected_quantity" =>
                $rejected_total,

            "damaged_quantity" =>
                $damaged_total
        ],
        JSON_UNESCAPED_UNICODE
    );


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
        ". Accepted goods were posted to inventory using the saved purchase-unit conversion factors.",

        $old_values,

        $new_values,

        $created_by
    ]);


    /* =====================================================
       COMMIT
    ===================================================== */

    $pdo->commit();


    /* =====================================================
       REDIRECT
    ===================================================== */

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


    $message =
        $e->getMessage();


    header(
        "Location: goods_received_view.php?id=" .
        $grn_id .
        "&error=" .
        urlencode($message)
    );

    exit;
}