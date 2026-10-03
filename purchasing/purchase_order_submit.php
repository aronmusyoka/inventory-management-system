<?php
require_once "../auth/check_auth.php";
require_once "../config/database.php";

$is_admin = isset($_SESSION["role"]) && $_SESSION["role"] === "admin";

if (!$is_admin) {
    http_response_code(403);
    exit("Access denied.");
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/* ---------------------------------------------------------
   CSRF TOKEN
--------------------------------------------------------- */
if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$csrf_token = $_SESSION["csrf_token"];

/* ---------------------------------------------------------
   VALIDATE PO ID
--------------------------------------------------------- */
$po_id = filter_input(INPUT_GET, "id", FILTER_VALIDATE_INT);

if (!$po_id) {
    header("Location: purchase_orders.php?error=invalid_po");
    exit;
}

/* ---------------------------------------------------------
   LOAD PURCHASE ORDER
--------------------------------------------------------- */
$stmt = $pdo->prepare("
    SELECT
        po.id,
        po.po_number,
        po.status,
        po.supplier_id,
        s.supplier_name
    FROM purchase_orders po
    INNER JOIN suppliers s
        ON s.id = po.supplier_id
    WHERE po.id = ?
    LIMIT 1
");

$stmt->execute([$po_id]);
$po = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$po) {
    header("Location: purchase_orders.php?error=po_not_found");
    exit;
}

/* ---------------------------------------------------------
   ONLY DRAFT CAN BE SUBMITTED
--------------------------------------------------------- */
if ($po["status"] !== "DRAFT") {
    header("Location: purchase_order_view.php?id=" . $po_id . "&error=not_draft");
    exit;
}

/* ---------------------------------------------------------
   PROCESS SUBMISSION
--------------------------------------------------------- */
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $posted_token = $_POST["csrf_token"] ?? "";

    if (
        !hash_equals($csrf_token, $posted_token)
    ) {
        exit("Invalid security token.");
    }

    $action = $_POST["action"] ?? "";

    if ($action !== "submit") {
        header("Location: purchase_order_view.php?id=" . $po_id);
        exit;
    }

    try {

        $pdo->beginTransaction();

        /* ---------------------------------------------
           LOCK THE PURCHASE ORDER
        --------------------------------------------- */
        $lock_stmt = $pdo->prepare("
            SELECT
                id,
                po_number,
                status
            FROM purchase_orders
            WHERE id = ?
            FOR UPDATE
        ");

        $lock_stmt->execute([$po_id]);
        $locked_po = $lock_stmt->fetch(PDO::FETCH_ASSOC);

        if (!$locked_po) {
            throw new Exception("Purchase order not found.");
        }

        /* ---------------------------------------------
           CHECK STATUS AGAIN
           Prevents double submission
        --------------------------------------------- */
        if ($locked_po["status"] !== "DRAFT") {
            throw new Exception(
                "This purchase order has already been submitted or is no longer in draft status."
            );
        }

        /* ---------------------------------------------
           VERIFY THAT THE PO HAS ITEMS
        --------------------------------------------- */
        $item_stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM purchase_order_items
            WHERE purchase_order_id = ?
        ");

        $item_stmt->execute([$po_id]);

        $item_count = (int)$item_stmt->fetchColumn();

        if ($item_count <= 0) {
            throw new Exception(
                "A purchase order must contain at least one item before it can be submitted."
            );
        }

        /* ---------------------------------------------
           VERIFY ITEM QUANTITIES
        --------------------------------------------- */
        $qty_stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM purchase_order_items
            WHERE purchase_order_id = ?
              AND ordered_quantity <= 0
        ");

        $qty_stmt->execute([$po_id]);

        $invalid_items = (int)$qty_stmt->fetchColumn();

        if ($invalid_items > 0) {
            throw new Exception(
                "The purchase order contains an item with an invalid quantity."
            );
        }

        /* ---------------------------------------------
           CHANGE DRAFT → PENDING
        --------------------------------------------- */
        $update_stmt = $pdo->prepare("
            UPDATE purchase_orders
            SET
                status = 'PENDING',
                updated_at = CURRENT_TIMESTAMP
            WHERE id = ?
              AND status = 'DRAFT'
        ");

        $update_stmt->execute([$po_id]);

        if ($update_stmt->rowCount() !== 1) {
            throw new Exception(
                "The purchase order could not be submitted."
            );
        }

        /* ---------------------------------------------
           AUDIT LOG
        --------------------------------------------- */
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
                'PURCHASE_ORDER',
                ?,
                'SUBMITTED',
                ?,
                ?,
                ?,
                ?
            )
        ");

        $old_values = json_encode([
            "status" => "DRAFT"
        ], JSON_UNESCAPED_UNICODE);

        $new_values = json_encode([
            "status" => "PENDING"
        ], JSON_UNESCAPED_UNICODE);

        $description =
            "Purchase order " .
            $locked_po["po_number"] .
            " submitted for approval.";

        $audit_stmt->execute([
            $po_id,
            $description,
            $old_values,
            $new_values,
            $_SESSION["user_id"]
        ]);

        $pdo->commit();

        header(
            "Location: purchase_order_view.php?id=" .
            $po_id .
            "&submitted=1"
        );
        exit;

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        header(
            "Location: purchase_order_view.php?id=" .
            $po_id .
            "&error=" .
            urlencode($e->getMessage())
        );
        exit;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Submit Purchase Order</title>

    <style>
        body {
            margin: 0;
            padding: 0;
            background: #f4f6f9;
            font-family: Arial, sans-serif;
            color: #222;
        }

        .container {
            max-width: 650px;
            margin: 70px auto;
            padding: 20px;
        }

        .card {
            background: #fff;
            border-radius: 10px;
            padding: 30px;
            box-shadow: 0 3px 15px rgba(0,0,0,0.08);
        }

        h1 {
            margin-top: 0;
            font-size: 25px;
        }

        .warning {
            background: #fff3cd;
            border: 1px solid #ffe69c;
            padding: 15px;
            border-radius: 7px;
            margin: 20px 0;
            line-height: 1.6;
        }

        .details {
            background: #f8f9fa;
            border-radius: 7px;
            padding: 15px;
            margin-bottom: 20px;
        }

        .details div {
            margin-bottom: 8px;
        }

        .details div:last-child {
            margin-bottom: 0;
        }

        .actions {
            display: flex;
            gap: 10px;
            margin-top: 25px;
        }

        button,
        .btn {
            border: none;
            border-radius: 6px;
            padding: 11px 18px;
            cursor: pointer;
            text-decoration: none;
            font-size: 14px;
        }

        .btn-submit {
            background: #198754;
            color: #fff;
        }

        .btn-submit:hover {
            background: #157347;
        }

        .btn-cancel {
            background: #6c757d;
            color: #fff;
        }

        .btn-cancel:hover {
            background: #5c636a;
        }
    </style>
</head>

<body>

<div class="container">

    <div class="card">

        <h1>Submit Purchase Order</h1>

        <div class="details">
            <div>
                <strong>PO Number:</strong>
                <?= htmlspecialchars($po["po_number"]) ?>
            </div>

            <div>
                <strong>Supplier:</strong>
                <?= htmlspecialchars($po["supplier_name"]) ?>
            </div>

            <div>
                <strong>Current Status:</strong>
                <?= htmlspecialchars($po["status"]) ?>
            </div>
        </div>

        <div class="warning">
            <strong>Important:</strong><br>
            Once this purchase order is submitted, it will move from
            <strong>DRAFT</strong> to <strong>PENDING</strong>.

            You will no longer be able to edit the purchase order while it
            is pending approval.
        </div>

        <form method="POST"
              onsubmit="return confirm('Are you sure you want to submit this purchase order for approval?');">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= htmlspecialchars($csrf_token) ?>"
            >

            <input
                type="hidden"
                name="action"
                value="submit"
            >

            <div class="actions">

                <button
                    type="submit"
                    class="btn btn-submit"
                >
                    Submit for Approval
                </button>

                <a
                    href="purchase_order_view.php?id=<?= $po_id ?>"
                    class="btn btn-cancel"
                >
                    Cancel
                </a>

            </div>

        </form>

    </div>

</div>

</body>
</html>