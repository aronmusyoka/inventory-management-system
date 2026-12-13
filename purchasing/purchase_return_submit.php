<?php
require_once "../auth/check_auth.php";
require_once "../config/database.php";

if (($_SESSION["role"] ?? "") !== "admin") {
    die("Access denied. Only administrators can submit purchase returns.");
}

$return_id = isset($_GET["id"]) ? (int)$_GET["id"] : 0;

if ($return_id <= 0) {
    die("Invalid purchase return.");
}

try {

    $pdo->beginTransaction();

    /*
    |--------------------------------------------------------------------------
    | Lock purchase return
    |--------------------------------------------------------------------------
    */
    $stmt = $pdo->prepare("
        SELECT
            id,
            return_number,
            status,
            supplier_id,
            purchase_order_id,
            goods_received_id,
            subtotal,
            tax_amount,
            total_amount,
            reason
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
    | Only DRAFT returns can be submitted
    |--------------------------------------------------------------------------
    */
    if ($return["status"] !== "DRAFT") {
        throw new Exception(
            "Only DRAFT purchase returns can be submitted for approval."
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Make sure the return has at least one item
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
            "A purchase return must contain at least one item."
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Submit for approval
    |--------------------------------------------------------------------------
    */
    $stmt = $pdo->prepare("
        UPDATE purchase_returns
        SET status = 'PENDING'
        WHERE id = ?
          AND status = 'DRAFT'
    ");

    $stmt->execute([$return_id]);

    if ($stmt->rowCount() !== 1) {
        throw new Exception(
            "The purchase return could not be submitted."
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
        " submitted for approval.";

    $old_values = json_encode(
        [
            "return_number" => $return["return_number"],
            "status" => "DRAFT"
        ],
        JSON_UNESCAPED_UNICODE
    );

    $new_values = json_encode(
        [
            "return_number" => $return["return_number"],
            "status" => "PENDING"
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
            'SUBMITTED',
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
    | Commit everything together
    |--------------------------------------------------------------------------
    */
    $pdo->commit();

    header(
        "Location: purchase_return_view.php?id=" .
        $return_id .
        "&submitted=1"
    );

    exit;

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    die(
        "Unable to submit purchase return: " .
        htmlspecialchars($e->getMessage())
    );
}