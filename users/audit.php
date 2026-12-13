<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";

if (($_SESSION["role"] ?? "") !== "admin") {
    http_response_code(403);
    exit("Access denied. Only administrators can view user audit logs.");
}

$search = trim($_GET["search"] ?? "");
$action = trim($_GET["action"] ?? "");

$params = [];

$sql = "
    SELECT
        ual.id,
        ual.user_id,
        ual.action,
        ual.description,
        ual.old_values,
        ual.new_values,
        ual.performed_at,

        target.username AS target_username,
        target.full_name AS target_full_name,

        performer.username AS performer_username,
        performer.full_name AS performer_full_name

    FROM user_audit_log ual

    INNER JOIN users target
        ON target.id = ual.user_id

    INNER JOIN users performer
        ON performer.id = ual.performed_by

    WHERE 1 = 1
";

if ($search !== "") {

    $sql .= "
        AND (
            target.username LIKE :search
            OR target.full_name LIKE :search
            OR performer.username LIKE :search
            OR performer.full_name LIKE :search
            OR ual.description LIKE :search
        )
    ";

    $params[":search"] = "%" . $search . "%";
}

if ($action !== "") {

    $sql .= " AND ual.action = :action";

    $params[":action"] = $action;
}

$sql .= "
    ORDER BY ual.performed_at DESC, ual.id DESC
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);

$auditLogs = $stmt->fetchAll(PDO::FETCH_ASSOC);

$actionsStmt = $pdo->query("
    SELECT DISTINCT action
    FROM user_audit_log
    ORDER BY action
");

$actions = $actionsStmt->fetchAll(PDO::FETCH_COLUMN);

function formatJsonValue($value)
{
    if ($value === null || $value === "") {
        return "-";
    }

    $decoded = json_decode($value, true);

    if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
        return json_encode(
            $decoded,
            JSON_PRETTY_PRINT |
            JSON_UNESCAPED_SLASHES |
            JSON_UNESCAPED_UNICODE
        );
    }

    return $value;
}

function actionLabel($action)
{
    return ucwords(
        strtolower(
            str_replace("_", " ", $action)
        )
    );
}

function actionClass($action)
{
    $action = strtoupper($action);

    if (strpos($action, "CREATED") !== false) {
        return "created";
    }

    if (
        strpos($action, "EDITED") !== false ||
        strpos($action, "UPDATED") !== false
    ) {
        return "updated";
    }

    if (
        strpos($action, "PASSWORD") !== false
    ) {
        return "password";
    }

    if (
        strpos($action, "DEACTIVATED") !== false ||
        strpos($action, "INACTIVE") !== false
    ) {
        return "danger";
    }

    if (
        strpos($action, "ACTIVATED") !== false ||
        strpos($action, "ACTIVE") !== false
    ) {
        return "active";
    }

    return "default";
}

?>
<!DOCTYPE html>
<html lang="en">
<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>User Audit Trail</title>

    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, sans-serif;
            background: #f4f6f9;
            color: #222;
        }

        .container {
            width: 95%;
            max-width: 1500px;
            margin: 30px auto;
        }

        .header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            margin-bottom: 20px;
        }

        .header h1 {
            margin: 0;
            font-size: 28px;
        }

        .header p {
            margin: 6px 0 0;
            color: #666;
        }

        .back-btn {
            text-decoration: none;
            background: #343a40;
            color: white;
            padding: 10px 16px;
            border-radius: 6px;
            display: inline-block;
        }

        .filters {
            background: white;
            padding: 20px;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
            margin-bottom: 20px;
        }

        .filter-form {
            display: grid;
            grid-template-columns: 1fr 220px auto auto;
            gap: 10px;
            align-items: end;
        }

        .field label {
            display: block;
            margin-bottom: 6px;
            font-weight: bold;
            font-size: 14px;
        }

        .field input,
        .field select {
            width: 100%;
            padding: 10px;
            border: 1px solid #ccc;
            border-radius: 6px;
            background: white;
        }

        .btn {
            border: none;
            padding: 10px 16px;
            border-radius: 6px;
            cursor: pointer;
            text-decoration: none;
            display: inline-block;
        }

        .btn-primary {
            background: #007bff;
            color: white;
        }

        .btn-secondary {
            background: #6c757d;
            color: white;
        }

        .table-wrapper {
            background: white;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 1100px;
        }

        th,
        td {
            padding: 13px 12px;
            border-bottom: 1px solid #eee;
            text-align: left;
            vertical-align: top;
        }

        th {
            background: #f8f9fa;
            font-size: 14px;
        }

        tr:hover {
            background: #fafafa;
        }

        .badge {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
        }

        .badge.created {
            background: #d4edda;
            color: #155724;
        }

        .badge.updated {
            background: #fff3cd;
            color: #856404;
        }

        .badge.password {
            background: #e2e3e5;
            color: #383d41;
        }

        .badge.danger {
            background: #f8d7da;
            color: #721c24;
        }

        .badge.active {
            background: #d1ecf1;
            color: #0c5460;
        }

        .badge.default {
            background: #e9ecef;
            color: #495057;
        }

        .details {
            max-width: 280px;
        }

        .details pre {
            margin: 8px 0 0;
            padding: 10px;
            background: #f8f9fa;
            border-radius: 6px;
            font-size: 11px;
            white-space: pre-wrap;
            word-break: break-word;
            max-height: 180px;
            overflow: auto;
        }

        .muted {
            color: #777;
            font-size: 13px;
        }

        .empty {
            padding: 40px;
            text-align: center;
            color: #777;
        }

        @media (max-width: 900px) {

            .header {
                flex-direction: column;
                align-items: flex-start;
            }

            .filter-form {
                grid-template-columns: 1fr;
            }

        }

    </style>

</head>

<body>

<div class="container">

    <div class="header">

        <div>
            <h1>User Audit Trail</h1>

            <p>
                Track user creation, changes, status updates and password actions.
            </p>
        </div>

        <a href="index.php" class="back-btn">
            ← Back to User Management
        </a>

    </div>


    <div class="filters">

        <form method="GET" class="filter-form">

            <div class="field">

                <label for="search">
                    Search
                </label>

                <input
                    type="text"
                    id="search"
                    name="search"
                    value="<?= htmlspecialchars($search) ?>"
                    placeholder="Username, name or description"
                >

            </div>


            <div class="field">

                <label for="action">
                    Action
                </label>

                <select name="action" id="action">

                    <option value="">
                        All actions
                    </option>

                    <?php foreach ($actions as $item): ?>

                        <option
                            value="<?= htmlspecialchars($item) ?>"
                            <?= $action === $item ? "selected" : "" ?>
                        >
                            <?= htmlspecialchars(actionLabel($item)) ?>
                        </option>

                    <?php endforeach; ?>

                </select>

            </div>


            <button
                type="submit"
                class="btn btn-primary"
            >
                Filter
            </button>


            <a
                href="audit.php"
                class="btn btn-secondary"
            >
                Clear
            </a>

        </form>

    </div>


    <div class="table-wrapper">

        <?php if (!$auditLogs): ?>

            <div class="empty">
                No user audit records found.
            </div>

        <?php else: ?>

            <table>

                <thead>

                    <tr>

                        <th>Date / Time</th>

                        <th>User</th>

                        <th>Action</th>

                        <th>Description</th>

                        <th>Performed By</th>

                        <th>Old Values</th>

                        <th>New Values</th>

                    </tr>

                </thead>

                <tbody>

                <?php foreach ($auditLogs as $log): ?>

                    <tr>

                        <td>
                            <?= htmlspecialchars($log["performed_at"]) ?>
                        </td>


                        <td>

                            <strong>
                                <?= htmlspecialchars($log["target_username"]) ?>
                            </strong>

                            <div class="muted">
                                <?= htmlspecialchars($log["target_full_name"]) ?>
                            </div>

                        </td>


                        <td>

                            <span
                                class="badge <?= htmlspecialchars(actionClass($log["action"])) ?>"
                            >
                                <?= htmlspecialchars(actionLabel($log["action"])) ?>
                            </span>

                        </td>


                        <td class="details">

                            <?= htmlspecialchars($log["description"]) ?>

                        </td>


                        <td>

                            <strong>
                                <?= htmlspecialchars($log["performer_username"]) ?>
                            </strong>

                            <div class="muted">
                                <?= htmlspecialchars($log["performer_full_name"]) ?>
                            </div>

                        </td>


                        <td class="details">

                            <?php if (!empty($log["old_values"])): ?>

                                <pre><?= htmlspecialchars(formatJsonValue($log["old_values"])) ?></pre>

                            <?php else: ?>

                                -

                            <?php endif; ?>

                        </td>


                        <td class="details">

                            <?php if (!empty($log["new_values"])): ?>

                                <pre><?= htmlspecialchars(formatJsonValue($log["new_values"])) ?></pre>

                            <?php else: ?>

                                -

                            <?php endif; ?>

                        </td>

                    </tr>

                <?php endforeach; ?>

                </tbody>

            </table>

        <?php endif; ?>

    </div>

</div>

</body>
</html>