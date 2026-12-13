<?php
require_once "../auth/check_auth.php";
require_once "../config/database.php";

if (($_SESSION["role"] ?? "") !== "admin") {
    die("Access denied. Only administrators can approve purchase returns.");
}

$return_id = isset($_GET["id"]) ? (int)$_GET["id"] : 0;

if ($return_id <= 0) {
    die("Invalid purchase return.");
}

try {

    $pdo->beginTransaction();

    /*
    |--------------------------------------------------------------------------
    | Lock the purchase return
    |--------------------------------------------------------------------------
    */
    $stmt = $pdo->prepare("
        SELECT
            id,
            return_number,
            status,
            supplier_id,
            purchase_order_id,
            goods_received_id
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
    | Only PENDING returns can be approved
    |--------------------------------------------------------------------------
    */
    if ($return["status"] !== "PENDING") {
        throw new Exception(
            "Only PENDING purchase returns can be approved."
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Confirm return contains items
    |--------------------------------------------------------------------------
    */
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM purchase_return_items
        WHERE purchase_return_id = ?
    ");

    $stmt->execute([$return_id]);

    $item_count = (int)$stmt->fetchColumn();

    if ($item_count <= 0) {
        throw new Exception(
            "Cannot approve a purchase return without items."
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Verify every return item still has its required batch information
    |--------------------------------------------------------------------------
    */
    $stmt = $pdo->prepare("
        SELECT
            id,
            product_id,
            batch_id,
            batch_number,
            quantity
        FROM purchase_return_items
        WHERE purchase_return_id = ?
    ");

    $stmt->execute([$return_id]);

    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($items as $item) {

        if (
            empty($item["product_id"]) ||
            empty($item["batch_id"]) ||
            trim($item["batch_number"]) === ""
        ) {
            throw new Exception(
                "Return item #" .
                $item["id"] .
                " is missing product or batch information."
            );
        }

        if ((float)$item["quantity"] <= 0) {
            throw new Exception(
                "Return item #" .
                $item["id"] .
                " has an invalid quantity."
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Approve return
    |--------------------------------------------------------------------------
    */
    $stmt = $pdo->prepare("
        UPDATE purchase_returns
        SET
            status = 'APPROVED',
            approved_by = ?,
            approved_at = NOW()
        WHERE id = ?
          AND status = 'PENDING'
    ");

    $stmt->execute([
        $_SESSION["user_id"],
        $return_id
    ]);

    if ($stmt->rowCount() !== 1) {
        throw new Exception(
            "The purchase return could not be approved."
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Purchase Audit Trail
    |--------------------------------------------------------------------------
    */
    $audit_description =
        "Purchase return " .
        $return["return_number"] .
        " approved.";

    $old_values = json_encode(
        [
            "return_number" => $return["return_number"],
            "status" => "PENDING"
        ],
        JSON_UNESCAPED_UNICODE
    );

    $new_values = json_encode(
        [
            "return_number" => $return["return_number"],
            "status" => "APPROVED",
            "approved_by" => (int)$_SESSION["user_id"]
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
            'APPROVED',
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
    | Commit approval and audit together
    |--------------------------------------------------------------------------
    */
    $pdo->commit();

    header(
        "Location: purchase_return_view.php?id=" .
        $return_id .
        "&approved=1"
    );

    exit;

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    die(
        "Unable to approve purchase return: " .
        htmlspecialchars($e->getMessage())
    );
}