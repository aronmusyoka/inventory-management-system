<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";
require_once "audit_helper.php";

if (($_SESSION["role"] ?? "") !== "admin") {
    die("Access denied. Only administrators can change user status.");
}

$userId = filter_input(INPUT_GET, "id", FILTER_VALIDATE_INT);

if (!$userId || $userId <= 0) {
    header("Location: index.php?error=Invalid user ID");
    exit;
}

try {

    /*
    |--------------------------------------------------------------------------
    | Start transaction
    |--------------------------------------------------------------------------
    */

    $pdo->beginTransaction();

    /*
    |--------------------------------------------------------------------------
    | Lock the user row
    |--------------------------------------------------------------------------
    */

    $stmt = $pdo->prepare("
        SELECT
            id,
            username,
            full_name,
            role,
            status
        FROM users
        WHERE id = :id
        LIMIT 1
        FOR UPDATE
    ");

    $stmt->execute([
        ":id" => $userId
    ]);

    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        throw new Exception("User not found.");
    }

    /*
    |--------------------------------------------------------------------------
    | Determine new status
    |--------------------------------------------------------------------------
    */

    $oldStatus = $user["status"];

    $newStatus =
        ($oldStatus === "active")
            ? "inactive"
            : "active";

    /*
    |--------------------------------------------------------------------------
    | Protect the last active administrator
    |--------------------------------------------------------------------------
    */

    if (
        $user["role"] === "admin"
        && $oldStatus === "active"
        && $newStatus === "inactive"
    ) {

        $stmt = $pdo->query("
            SELECT COUNT(*)
            FROM users
            WHERE role = 'admin'
              AND status = 'active'
        ");

        $activeAdmins = (int)$stmt->fetchColumn();

        if ($activeAdmins <= 1) {
            throw new Exception(
                "You cannot deactivate the last active administrator."
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Update status
    |--------------------------------------------------------------------------
    */

    $stmt = $pdo->prepare("
        UPDATE users
        SET status = :status
        WHERE id = :id
    ");

    $stmt->execute([
        ":status" => $newStatus,
        ":id" => $userId
    ]);

    /*
    |--------------------------------------------------------------------------
    | Prepare audit information
    |--------------------------------------------------------------------------
    */

    if ($newStatus === "active") {

        $action = "USER_ACTIVATED";

        $description =
            "User " .
            $user["full_name"] .
            " (" .
            $user["username"] .
            ") was activated.";

    } else {

        $action = "USER_DEACTIVATED";

        $description =
            "User " .
            $user["full_name"] .
            " (" .
            $user["username"] .
            ") was deactivated.";
    }

    /*
    |--------------------------------------------------------------------------
    | Write audit record
    |--------------------------------------------------------------------------
    */

    $auditSuccess = logUserAudit(
        $pdo,
        $userId,
        $action,
        $description,
        [
            "status" => $oldStatus
        ],
        [
            "status" => $newStatus
        ]
    );

    if (!$auditSuccess) {
        throw new Exception(
            "Failed to record user status audit."
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Commit
    |--------------------------------------------------------------------------
    */

    $pdo->commit();

    if ($newStatus === "active") {

        header(
            "Location: index.php?success=User activated successfully"
        );

    } else {

        header(
            "Location: index.php?success=User deactivated successfully"
        );
    }

    exit;

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    header(
        "Location: index.php?error=" .
        urlencode($e->getMessage())
    );

    exit;
}