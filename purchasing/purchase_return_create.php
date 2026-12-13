<?php
require_once "../auth/check_auth.php";
require_once "../config/database.php";

if (($_SESSION["role"] ?? "") !== "admin") {
    die("Access denied. Only administrators can create purchase returns.");
}

$error = "";
$success = "";

$selected_grn_id = isset($_GET["grn_id"]) ? (int)$_GET["grn_id"] : 0;

/*
|--------------------------------------------------------------------------
| Load suppliers
|--------------------------------------------------------------------------
*/
try {
    $stmt = $pdo->query("
        SELECT id, supplier_name
        FROM suppliers
        WHERE status = 'active'
        ORDER BY supplier_name ASC
    ");

    $suppliers = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    die("Unable to load suppliers: " . htmlspecialchars($e->getMessage()));
}

/*
|--------------------------------------------------------------------------
| Load completed GRNs
|--------------------------------------------------------------------------
*/
try {
    $stmt = $pdo->query("
        SELECT
            gr.id,
            gr.grn_number,
            gr.supplier_id,
            gr.purchase_order_id,
            gr.received_date,
            s.supplier_name,
            po.po_number
        FROM goods_received gr
        INNER JOIN suppliers s
            ON s.id = gr.supplier_id
        LEFT JOIN purchase_orders po
            ON po.id = gr.purchase_order_id
        WHERE gr.status = 'COMPLETED'
        ORDER BY gr.id DESC
    ");

    $grns = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    die("Unable to load goods received records: " . htmlspecialchars($e->getMessage()));
}

/*
|--------------------------------------------------------------------------
| If a GRN is selected, load its received items
|--------------------------------------------------------------------------
*/
$selected_grn = null;
$grn_items = [];

if ($selected_grn_id > 0) {

    try {

        $stmt = $pdo->prepare("
            SELECT
                gr.id,
                gr.grn_number,
                gr.supplier_id,
                gr.purchase_order_id,
                gr.received_date,
                s.supplier_name,
                po.po_number
            FROM goods_received gr
            INNER JOIN suppliers s
                ON s.id = gr.supplier_id
            LEFT JOIN purchase_orders po
                ON po.id = gr.purchase_order_id
            WHERE gr.id = ?
              AND gr.status = 'COMPLETED'
            LIMIT 1
        ");

        $stmt->execute([$selected_grn_id]);

        $selected_grn = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$selected_grn) {
            $error = "The selected GRN does not exist or is not completed.";
            $selected_grn_id = 0;
        }

    } catch (PDOException $e) {

        $error = "Unable to load the selected GRN.";
    }
}

/*
|--------------------------------------------------------------------------
| Load GRN items and their corresponding batches
|--------------------------------------------------------------------------
*/
if ($selected_grn) {

    try {

        $stmt = $pdo->prepare("
            SELECT
                gri.id AS goods_received_item_id,
                gri.goods_received_id,
                gri.product_id,
                gri.batch_number,
                gri.expiry_date,
                gri.accepted_quantity,
                gri.unit_cost,
                gri.tax_percent,
                p.product_name,
                p.sku,
                pe.id AS batch_id,
                pe.quantity AS batch_quantity,
                pe.status AS batch_status

            FROM goods_received_items gri

            INNER JOIN products p
                ON p.id = gri.product_id

            LEFT JOIN product_expiry pe
                ON pe.product_id = gri.product_id
                AND pe.batch_number = gri.batch_number

            WHERE gri.goods_received_id = ?
              AND gri.accepted_quantity > 0

            ORDER BY p.product_name ASC, gri.id ASC
        ");

        $stmt->execute([$selected_grn_id]);

        $grn_items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    } catch (PDOException $e) {

        $error = "Unable to load GRN items.";
    }
}

/*
|--------------------------------------------------------------------------
| Handle form submission
|--------------------------------------------------------------------------
*/
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $grn_id = (int)($_POST["goods_received_id"] ?? 0);
    $goods_received_item_id = (int)($_POST["goods_received_item_id"] ?? 0);
    $batch_id = (int)($_POST["batch_id"] ?? 0);

    $quantity = (float)($_POST["quantity"] ?? 0);
    $tax_percent = (float)($_POST["tax_percent"] ?? 0);

    $reason = trim($_POST["reason"] ?? "");
    $notes = trim($_POST["notes"] ?? "");

    if ($grn_id <= 0) {

        $error = "Please select a Goods Received Note (GRN).";

    } elseif ($goods_received_item_id <= 0) {

        $error = "Please select a product/batch.";

    } elseif ($quantity <= 0) {

        $error = "Return quantity must be greater than zero.";

    } elseif ($tax_percent < 0 || $tax_percent > 100) {

        $error = "Tax percentage must be between 0 and 100.";

    } elseif ($reason === "") {

        $error = "Please enter the reason for the return.";
    }

    if ($error === "") {

        try {

            $pdo->beginTransaction();

            /*
            |--------------------------------------------------------------------------
            | Lock and verify GRN
            |--------------------------------------------------------------------------
            */
            $stmt = $pdo->prepare("
                SELECT
                    gr.id,
                    gr.grn_number,
                    gr.supplier_id,
                    gr.purchase_order_id,
                    gr.status
                FROM goods_received gr
                WHERE gr.id = ?
                FOR UPDATE
            ");

            $stmt->execute([$grn_id]);

            $grn = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$grn) {
                throw new Exception("Goods Received record not found.");
            }

            if ($grn["status"] !== "COMPLETED") {
                throw new Exception(
                    "Only completed GRNs can be used for purchase returns."
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Get exact GRN item
            |--------------------------------------------------------------------------
            */
            $stmt = $pdo->prepare("
                SELECT
                    gri.id,
                    gri.goods_received_id,
                    gri.product_id,
                    gri.batch_number,
                    gri.accepted_quantity,
                    gri.unit_cost,
                    gri.tax_percent,
                    p.product_name,
                    p.sku
                FROM goods_received_items gri
                INNER JOIN products p
                    ON p.id = gri.product_id
                WHERE gri.id = ?
                  AND gri.goods_received_id = ?
                FOR UPDATE
            ");

            $stmt->execute([
                $goods_received_item_id,
                $grn_id
            ]);

            $item = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$item) {
                throw new Exception(
                    "The selected product does not belong to the selected GRN."
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Lock exact batch
            |--------------------------------------------------------------------------
            */
            $stmt = $pdo->prepare("
                SELECT
                    id,
                    product_id,
                    batch_number,
                    quantity,
                    status
                FROM product_expiry
                WHERE id = ?
                  AND product_id = ?
                  AND batch_number = ?
                FOR UPDATE
            ");

            $stmt->execute([
                $batch_id,
                $item["product_id"],
                $item["batch_number"]
            ]);

            $batch = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$batch) {
                throw new Exception(
                    "The selected batch could not be found."
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Batch must have stock available
            |--------------------------------------------------------------------------
            */
            if ((float)$batch["quantity"] <= 0) {
                throw new Exception(
                    "The selected batch has no available quantity."
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Prevent return greater than available batch quantity
            |--------------------------------------------------------------------------
            */
            if ($quantity > (float)$batch["quantity"]) {
                throw new Exception(
                    "Return quantity cannot exceed the available batch quantity of " .
                    number_format((float)$batch["quantity"], 2)
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Unit cost
            |--------------------------------------------------------------------------
            */
            $unit_cost = (float)$item["unit_cost"];

            /*
            |--------------------------------------------------------------------------
            | Calculate amounts
            |--------------------------------------------------------------------------
            */
            $subtotal = $quantity * $unit_cost;

            $tax_amount = $subtotal * ($tax_percent / 100);

            $total_amount = $subtotal + $tax_amount;

            /*
            |--------------------------------------------------------------------------
            | Generate unique return number
            |--------------------------------------------------------------------------
            */
            $return_number = "";

            for ($i = 0; $i < 10; $i++) {

                $candidate =
                    "PR-" .
                    date("Ymd") .
                    "-" .
                    str_pad(
                        (string)random_int(1, 999999),
                        6,
                        "0",
                        STR_PAD_LEFT
                    );

                $check = $pdo->prepare("
                    SELECT id
                    FROM purchase_returns
                    WHERE return_number = ?
                    LIMIT 1
                ");

                $check->execute([$candidate]);

                if (!$check->fetch()) {
                    $return_number = $candidate;
                    break;
                }
            }

            if ($return_number === "") {
                throw new Exception(
                    "Unable to generate a unique return number."
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Create purchase return as DRAFT
            |--------------------------------------------------------------------------
            */
            $stmt = $pdo->prepare("
                INSERT INTO purchase_returns (
                    return_number,
                    supplier_id,
                    purchase_order_id,
                    goods_received_id,
                    return_date,
                    reason,
                    status,
                    subtotal,
                    tax_amount,
                    total_amount,
                    notes,
                    created_by
                )
                VALUES (
                    ?, ?, ?, ?, ?, ?, 'DRAFT',
                    ?, ?, ?, ?, ?
                )
            ");

            $stmt->execute([
                $return_number,
                $grn["supplier_id"],
                $grn["purchase_order_id"],
                $grn_id,
                date("Y-m-d"),
                $reason,
                $subtotal,
                $tax_amount,
                $total_amount,
                $notes !== "" ? $notes : null,
                $_SESSION["user_id"]
            ]);

            $purchase_return_id = (int)$pdo->lastInsertId();

            /*
            |--------------------------------------------------------------------------
            | Create return item
            |--------------------------------------------------------------------------
            */
            $stmt = $pdo->prepare("
                INSERT INTO purchase_return_items (
                    purchase_return_id,
                    product_id,
                    goods_received_item_id,
                    batch_id,
                    batch_number,
                    quantity,
                    unit_cost,
                    tax_percent,
                    tax_amount,
                    line_total,
                    reason,
                    notes
                )
                VALUES (
                    ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?
                )
            ");

            $stmt->execute([
                $purchase_return_id,
                $item["product_id"],
                $goods_received_item_id,
                $batch["id"],
                $batch["batch_number"],
                $quantity,
                $unit_cost,
                $tax_percent,
                $tax_amount,
                $subtotal,
                $reason,
                $notes !== "" ? $notes : null
            ]);

            /*
            |--------------------------------------------------------------------------
            | Purchase Return Audit Trail
            |--------------------------------------------------------------------------
            */
            $audit_description =
                "Purchase return " .
                $return_number .
                " created as DRAFT for GRN " .
                $grn["grn_number"] .
                ". Total amount: KES " .
                number_format($total_amount, 2) .
                ".";

            $old_values = json_encode(
                [
                    "status" => null
                ],
                JSON_UNESCAPED_UNICODE
            );

            $new_values = json_encode(
                [
                    "return_number" => $return_number,
                    "supplier_id" => (int)$grn["supplier_id"],
                    "purchase_order_id" =>
                        $grn["purchase_order_id"] !== null
                            ? (int)$grn["purchase_order_id"]
                            : null,
                    "goods_received_id" => $grn_id,
                    "goods_received_item_id" =>
                        $goods_received_item_id,
                    "product_id" => (int)$item["product_id"],
                    "batch_id" => (int)$batch["id"],
                    "batch_number" => $batch["batch_number"],
                    "quantity" => $quantity,
                    "unit_cost" => $unit_cost,
                    "tax_percent" => $tax_percent,
                    "tax_amount" => $tax_amount,
                    "subtotal" => $subtotal,
                    "total_amount" => $total_amount,
                    "reason" => $reason,
                    "status" => "DRAFT"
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
                    'CREATED',
                    ?,
                    ?,
                    ?,
                    ?
                )
            ");

            $audit_stmt->execute([
                $purchase_return_id,
                $audit_description,
                $old_values,
                $new_values,
                $_SESSION["user_id"]
            ]);

            /*
            |--------------------------------------------------------------------------
            | Commit Transaction
            |--------------------------------------------------------------------------
            */
            $pdo->commit();

            header(
                "Location: purchase_return_view.php?id=" .
                $purchase_return_id .
                "&created=1"
            );

            exit;

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $error = $e->getMessage();
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Reload selected GRN after POST
    |--------------------------------------------------------------------------
    */
    $selected_grn_id = $grn_id;

    if ($selected_grn_id > 0) {

        try {

            $stmt = $pdo->prepare("
                SELECT
                    gr.id,
                    gr.grn_number,
                    gr.supplier_id,
                    gr.purchase_order_id,
                    gr.received_date,
                    s.supplier_name,
                    po.po_number
                FROM goods_received gr
                INNER JOIN suppliers s
                    ON s.id = gr.supplier_id
                LEFT JOIN purchase_orders po
                    ON po.id = gr.purchase_order_id
                WHERE gr.id = ?
                  AND gr.status = 'COMPLETED'
                LIMIT 1
            ");

            $stmt->execute([$selected_grn_id]);

            $selected_grn = $stmt->fetch(PDO::FETCH_ASSOC);

        } catch (PDOException $e) {

            $selected_grn = null;
        }

        if ($selected_grn) {

            try {

                $stmt = $pdo->prepare("
                    SELECT
                        gri.id AS goods_received_item_id,
                        gri.goods_received_id,
                        gri.product_id,
                        gri.batch_number,
                        gri.expiry_date,
                        gri.accepted_quantity,
                        gri.unit_cost,
                        gri.tax_percent,
                        p.product_name,
                        p.sku,
                        pe.id AS batch_id,
                        pe.quantity AS batch_quantity,
                        pe.status AS batch_status

                    FROM goods_received_items gri

                    INNER JOIN products p
                        ON p.id = gri.product_id

                    LEFT JOIN product_expiry pe
                        ON pe.product_id = gri.product_id
                        AND pe.batch_number = gri.batch_number

                    WHERE gri.goods_received_id = ?
                      AND gri.accepted_quantity > 0

                    ORDER BY p.product_name ASC, gri.id ASC
                ");

                $stmt->execute([$selected_grn_id]);

                $grn_items = $stmt->fetchAll(PDO::FETCH_ASSOC);

            } catch (PDOException $e) {

                $grn_items = [];
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Create Purchase Return</title>

    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, Helvetica, sans-serif;
            background: #f4f6f9;
            color: #222;
        }

        .container {
            width: 95%;
            max-width: 1200px;
            margin: 30px auto;
        }

        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            margin-bottom: 20px;
            flex-wrap: wrap;
        }

        .topbar h1 {
            margin: 0;
            font-size: 28px;
        }

        .btn {
            display: inline-block;
            padding: 10px 16px;
            border-radius: 6px;
            text-decoration: none;
            border: none;
            cursor: pointer;
            font-size: 14px;
        }

        .btn-secondary {
            background: #6c757d;
            color: white;
        }

        .btn-primary {
            background: #007bff;
            color: white;
        }

        .btn-success {
            background: #198754;
            color: white;
        }

        .card {
            background: white;
            border-radius: 10px;
            padding: 22px;
            margin-bottom: 20px;
            box-shadow: 0 2px 8px rgba(0,0,0,.08);
        }

        .card h2 {
            margin-top: 0;
            margin-bottom: 18px;
        }

        .grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 18px;
        }

        .field {
            display: flex;
            flex-direction: column;
        }

        .field.full {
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
            border: 1px solid #ced4da;
            border-radius: 6px;
            font-size: 14px;
        }

        textarea {
            min-height: 100px;
            resize: vertical;
        }

        input[readonly] {
            background: #f1f3f5;
        }

        .alert {
            padding: 13px 16px;
            border-radius: 6px;
            margin-bottom: 20px;
        }

        .alert-danger {
            background: #f8d7da;
            color: #842029;
            border: 1px solid #f5c2c7;
        }

        .info-box {
            background: #e7f1ff;
            border: 1px solid #b6d4fe;
            color: #084298;
            padding: 15px;
            border-radius: 7px;
            margin-top: 15px;
        }

        .batch-info {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 12px;
            margin-top: 15px;
        }

        .info-item {
            background: #f8f9fa;
            padding: 12px;
            border-radius: 6px;
        }

        .info-item strong {
            display: block;
            margin-bottom: 5px;
            font-size: 12px;
            color: #6c757d;
        }

        .totals {
            max-width: 400px;
            margin-left: auto;
            margin-top: 20px;
        }

        .total-row {
            display: flex;
            justify-content: space-between;
            padding: 10px 0;
            border-bottom: 1px solid #dee2e6;
        }

        .total-row.grand {
            font-size: 20px;
            font-weight: bold;
            border-bottom: none;
        }

        .actions {
            display: flex;
            justify-content: flex-end;
            gap: 10px;
            margin-top: 20px;
        }

        @media (max-width: 800px) {

            .grid {
                grid-template-columns: 1fr;
            }

            .field.full {
                grid-column: auto;
            }

            .batch-info {
                grid-template-columns: repeat(2, 1fr);
            }
        }

    </style>

</head>

<body>

<div class="container">

    <div class="topbar">

        <h1>↩️ Create Purchase Return</h1>

        <div>

            <a
                href="purchase_returns.php"
                class="btn btn-secondary"
            >
                ← Back to Purchase Returns
            </a>

        </div>

    </div>


    <?php if ($error !== ""): ?>

        <div class="alert alert-danger">
            <?= htmlspecialchars($error) ?>
        </div>

    <?php endif; ?>


    <!-- STEP 1 -->

    <div class="card">

        <h2>1. Select Goods Received Note</h2>

        <div class="grid">

            <div class="field">

                <label for="grn_selector">
                    Goods Received Note
                </label>

                <select
                    id="grn_selector"
                    onchange="loadGRN(this.value)"
                >

                    <option value="">
                        -- Select Completed GRN --
                    </option>

                    <?php foreach ($grns as $grn): ?>

                        <option
                            value="<?= (int)$grn["id"] ?>"
                            <?= $selected_grn_id == $grn["id"] ? "selected" : "" ?>
                        >

                            <?= htmlspecialchars($grn["grn_number"]) ?>
                            -
                            <?= htmlspecialchars($grn["supplier_name"]) ?>

                        </option>

                    <?php endforeach; ?>

                </select>

            </div>

        </div>


        <?php if ($selected_grn): ?>

            <div class="info-box">

                <strong>Selected GRN:</strong>
                <?= htmlspecialchars($selected_grn["grn_number"]) ?>

                &nbsp; | &nbsp;

                <strong>Supplier:</strong>
                <?= htmlspecialchars($selected_grn["supplier_name"]) ?>

                <?php if (!empty($selected_grn["po_number"])): ?>

                    &nbsp; | &nbsp;

                    <strong>PO:</strong>
                    <?= htmlspecialchars($selected_grn["po_number"]) ?>

                <?php endif; ?>

            </div>

        <?php endif; ?>

    </div>


    <?php if ($selected_grn): ?>

        <!-- RETURN FORM -->

        <form method="POST">

            <input
                type="hidden"
                name="goods_received_id"
                value="<?= (int)$selected_grn_id ?>"
            >


            <div class="card">

                <h2>2. Return Item</h2>

                <div class="grid">

                    <div class="field full">

                        <label for="goods_received_item_id">
                            Product / Batch
                        </label>

                        <select
                            name="goods_received_item_id"
                            id="goods_received_item_id"
                            required
                            onchange="selectItem(this)"
                        >

                            <option value="">
                                -- Select Product / Batch --
                            </option>

                            <?php foreach ($grn_items as $item): ?>

                                <option
                                    value="<?= (int)$item["goods_received_item_id"] ?>"
                                    data-product="<?= (int)$item["product_id"] ?>"
                                    data-batch="<?= (int)$item["batch_id"] ?>"
                                    data-batch-number="<?= htmlspecialchars($item["batch_number"]) ?>"
                                    data-quantity="<?= htmlspecialchars($item["batch_quantity"] ?? 0) ?>"
                                    data-unit-cost="<?= htmlspecialchars($item["unit_cost"]) ?>"
                                    data-tax="<?= htmlspecialchars($item["tax_percent"]) ?>"
                                >

                                    <?= htmlspecialchars($item["product_name"]) ?>

                                    <?php if (!empty($item["sku"])): ?>
                                        | SKU: <?= htmlspecialchars($item["sku"]) ?>
                                    <?php endif; ?>

                                    | Batch: <?= htmlspecialchars($item["batch_number"]) ?>

                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>

                </div>


                <div class="batch-info">

                    <div class="info-item">

                        <strong>Batch Number</strong>

                        <span id="batch_number_display">—</span>

                    </div>


                    <div class="info-item">

                        <strong>Available Batch Quantity</strong>

                        <span id="available_quantity_display">
                            0.00
                        </span>

                    </div>


                    <div class="info-item">

                        <strong>Unit Cost</strong>

                        <span id="unit_cost_display">
                            0.00
                        </span>

                    </div>


                    <div class="info-item">

                        <strong>Batch Status</strong>

                        <span id="batch_status_display">—</span>

                    </div>

                </div>


                <input
                    type="hidden"
                    name="batch_id"
                    id="batch_id"
                    value=""
                >


                <div
                    class="grid"
                    style="margin-top:20px;"
                >

                    <div class="field">

                        <label for="quantity">
                            Return Quantity
                        </label>

                        <input
                            type="number"
                            name="quantity"
                            id="quantity"
                            min="0.01"
                            step="0.01"
                            required
                            oninput="calculateTotal()"
                        >

                    </div>


                    <div class="field">

                        <label for="tax_percent">
                            Tax %
                        </label>

                        <input
                            type="number"
                            name="tax_percent"
                            id="tax_percent"
                            min="0"
                            max="100"
                            step="0.01"
                            value="0"
                            oninput="calculateTotal()"
                        >

                    </div>


                    <div class="field full">

                        <label for="reason">
                            Reason for Return
                        </label>

                        <input
                            type="text"
                            name="reason"
                            id="reason"
                            maxlength="255"
                            placeholder="e.g. Damaged goods"
                            required
                        >

                    </div>


                    <div class="field full">

                        <label for="notes">
                            Notes
                        </label>

                        <textarea
                            name="notes"
                            id="notes"
                            placeholder="Additional information about the return..."
                        ></textarea>

                    </div>

                </div>

            </div>


            <!-- TOTALS -->

            <div class="card">

                <h2>3. Return Summary</h2>

                <div class="totals">

                    <div class="total-row">

                        <span>Subtotal</span>

                        <strong>
                            KES
                            <span id="subtotal_display">0.00</span>
                        </strong>

                    </div>


                    <div class="total-row">

                        <span>Tax</span>

                        <strong>
                            KES
                            <span id="tax_display">0.00</span>
                        </strong>

                    </div>


                    <div class="total-row grand">

                        <span>Total</span>

                        <strong>
                            KES
                            <span id="total_display">0.00</span>
                        </strong>

                    </div>

                </div>


                <div class="actions">

                    <a
                        href="purchase_returns.php"
                        class="btn btn-secondary"
                    >
                        Cancel
                    </a>

                    <button
                        type="submit"
                        class="btn btn-success"
                    >
                        💾 Save Purchase Return
                    </button>

                </div>

            </div>

        </form>

    <?php else: ?>

        <div class="card">

            <div class="info-box">

                Select a completed GRN above to view the products and batches
                available for return.

            </div>

        </div>

    <?php endif; ?>

</div>


<script>

function loadGRN(grnId) {

    if (grnId === "") {

        window.location.href =
            "purchase_return_create.php";

        return;
    }

    window.location.href =
        "purchase_return_create.php?grn_id=" +
        encodeURIComponent(grnId);
}


function selectItem(select) {

    const option =
        select.options[select.selectedIndex];

    if (!option || !option.value) {

        document.getElementById("batch_id").value = "";

        document.getElementById(
            "batch_number_display"
        ).textContent = "—";

        document.getElementById(
            "available_quantity_display"
        ).textContent = "0.00";

        document.getElementById(
            "unit_cost_display"
        ).textContent = "0.00";

        document.getElementById(
            "batch_status_display"
        ).textContent = "—";

        return;
    }


    const batchId =
        option.dataset.batch || "";

    const batchNumber =
        option.dataset.batchNumber || "";

    const quantity =
        parseFloat(
            option.dataset.quantity || 0
        );

    const unitCost =
        parseFloat(
            option.dataset.unitCost || 0
        );

    const tax =
        parseFloat(
            option.dataset.tax || 0
        );


    document.getElementById("batch_id").value =
        batchId;

    document.getElementById(
        "batch_number_display"
    ).textContent =
        batchNumber;

    document.getElementById(
        "available_quantity_display"
    ).textContent =
        quantity.toFixed(2);

    document.getElementById(
        "unit_cost_display"
    ).textContent =
        unitCost.toFixed(2);

    document.getElementById(
        "batch_status_display"
    ).textContent =
        quantity > 0 ? "AVAILABLE" : "DEPLETED";


    document.getElementById("tax_percent").value =
        tax > 0 ? tax : 0;


    const quantityInput =
        document.getElementById("quantity");

    quantityInput.value = "";

    quantityInput.max = quantity;


    calculateTotal();
}


function calculateTotal() {

    const select =
        document.getElementById(
            "goods_received_item_id"
        );

    if (!select) {
        return;
    }

    const option =
        select.options[select.selectedIndex];

    if (!option || !option.value) {
        return;
    }


    const quantity =
        parseFloat(
            document.getElementById(
                "quantity"
            ).value || 0
        );

    const unitCost =
        parseFloat(
            option.dataset.unitCost || 0
        );

    const taxPercent =
        parseFloat(
            document.getElementById(
                "tax_percent"
            ).value || 0
        );


    const subtotal =
        quantity * unitCost;

    const tax =
        subtotal * (taxPercent / 100);

    const total =
        subtotal + tax;


    document.getElementById(
        "subtotal_display"
    ).textContent =
        subtotal.toFixed(2);

    document.getElementById(
        "tax_display"
    ).textContent =
        tax.toFixed(2);

    document.getElementById(
        "total_display"
    ).textContent =
        total.toFixed(2);
}

</script>

</body>
</html>