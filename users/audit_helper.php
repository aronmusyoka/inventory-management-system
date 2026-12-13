<?php

/**
 * Record a User Management audit event.
 *
 * @param PDO    $pdo
 * @param int    $userId       The user affected by the action.
 * @param string $action       Action name, e.g. USER_CREATED.
 * @param string $description  Human-readable description.
 * @param array|null $oldValues
 * @param array|null $newValues
 * @return bool
 */
function logUserAudit(
    PDO $pdo,
    int $userId,
    string $action,
    string $description,
    ?array $oldValues = null,
    ?array $newValues = null
): bool {

    $performedBy = (int)($_SESSION["user_id"] ?? 0);

    if ($userId <= 0 || $performedBy <= 0) {
        return false;
    }

    $stmt = $pdo->prepare("
        INSERT INTO user_audit_log (
            user_id,
            action,
            description,
            old_values,
            new_values,
            performed_by
        )
        VALUES (
            :user_id,
            :action,
            :description,
            :old_values,
            :new_values,
            :performed_by
        )
    ");

    return $stmt->execute([
        ":user_id" => $userId,

        ":action" => $action,

        ":description" => $description,

        ":old_values" => $oldValues !== null
            ? json_encode(
                $oldValues,
                JSON_UNESCAPED_UNICODE |
                JSON_UNESCAPED_SLASHES
            )
            : null,

        ":new_values" => $newValues !== null
            ? json_encode(
                $newValues,
                JSON_UNESCAPED_UNICODE |
                JSON_UNESCAPED_SLASHES
            )
            : null,

        ":performed_by" => $performedBy
    ]);
}