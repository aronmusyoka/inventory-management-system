<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";

if (($_SESSION["role"] ?? "") !== "admin") {
    die("Access denied. Only administrators can view the purchase audit trail.");
}

/*
|--------------------------------------------------------------------------
| Filters
|--------------------------------------------------------------------------
*/

$entity_type = trim($_GET["entity_type"] ?? "");
$action      = trim($_GET["action"] ?? "");
$search      = trim($_GET["search"] ?? "");

$where = [];
$params = [];

/*
|--------------------------------------------------------------------------
| Entity type filter
|--------------------------------------------------------------------------
*/

if ($entity_type !== "") {
    $where[] = "pal.entity_type = ?";
    $params[] = $entity_type;
}

/*
|--------------------------------------------------------------------------
| Action filter
|--------------------------------------------------------------------------
*/

if ($action !== "") {
    $where[] = "pal.action = ?";
    $params[] = $action;
}

/*
|--------------------------------------------------------------------------
| Search
|--------------------------------------------------------------------------
*/

if ($search !== "") {

    $where[] = "
        (
            pal.description LIKE ?
            OR pal.entity_type LIKE ?
            OR pal.action LIKE ?
            OR CAST(pal.entity_id AS CHAR) LIKE ?
        )
    ";

    $search_value = "%" . $search . "%";

    $params[] = $search_value;
    $params[] = $search_value;
    $params[] = $search_value;
    $params[] = $search_value;
}

$where_sql = "";

if (!empty($where)) {
    $where_sql = "WHERE " . implode(" AND ", $where);
}

/*
|--------------------------------------------------------------------------
| Get audit records
|--------------------------------------------------------------------------
|
| We deliberately do not assume a specific users.name column.
| The user ID is displayed safely if no matching user record is found.
|
*/

$sql = "
    SELECT
        pal.id,
        pal.entity_type,
        pal.entity_id,
        pal.action,
        pal.description,
        pal.old_values,
        pal.new_values,
        pal.performed_by,
        pal.performed_at
    FROM purchase_audit_log pal
    $where_sql
    ORDER BY pal.id DESC
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);

$logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| Get available entity types
|--------------------------------------------------------------------------
*/

$stmt = $pdo->query("
    SELECT DISTINCT entity_type
    FROM purchase_audit_log
    WHERE entity_type IS NOT NULL
      AND entity_type <> ''
    ORDER BY entity_type ASC
");

$entity_types = $stmt->fetchAll(PDO::FETCH_COLUMN);

/*
|--------------------------------------------------------------------------
| Get available actions
|--------------------------------------------------------------------------
*/

$stmt = $pdo->query("
    SELECT DISTINCT action
    FROM purchase_audit_log
    WHERE action IS NOT NULL
      AND action <> ''
    ORDER BY action ASC
");

$actions = $stmt->fetchAll(PDO::FETCH_COLUMN);

/*
|--------------------------------------------------------------------------
| Summary
|--------------------------------------------------------------------------
*/

$total_logs = count($logs);

$stmt = $pdo->query("
    SELECT COUNT(*)
    FROM purchase_audit_log
");

$total_all_logs = (int)$stmt->fetchColumn();

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Purchase Audit Trail</title>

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
            width: 96%;
            max-width: 1500px;
            margin: 25px auto;
        }

        .header {
            background: #ffffff;
            padding: 22px;
            border-radius: 10px;
            margin-bottom: 20px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
        }

        .header h1 {
            margin: 0 0 8px 0;
            font-size: 26px;
        }

        .header p {
            margin: 0;
            color: #666;
        }

        .top-actions {
            margin-top: 15px;
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }

        .btn {
            display: inline-block;
            padding: 10px 15px;
            text-decoration: none;
            border-radius: 6px;
            color: white;
            font-size: 14px;
            border: none;
            cursor: pointer;
        }

        .btn-primary {
            background: #2563eb;
        }

        .btn-secondary {
            background: #6b7280;
        }

        .btn:hover {
            opacity: 0.9;
        }

        .summary {
            display: grid;
            grid-template-columns: repeat(2, minmax(180px, 1fr));
            gap: 15px;
            margin-bottom: 20px;
        }

        .card {
            background: white;
            padding: 20px;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
        }

        .card-title {
            color: #666;
            font-size: 14px;
            margin-bottom: 8px;
        }

        .card-value {
            font-size: 28px;
            font-weight: bold;
        }

        .filters {
            background: white;
            padding: 20px;
            border-radius: 10px;
            margin-bottom: 20px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
        }

        .filters form {
            display: grid;
            grid-template-columns:
                1.5fr
                1fr
                1fr
                auto
                auto;

            gap: 10px;
            align-items: end;
        }

        .form-group {
            display: flex;
            flex-direction: column;
        }

        .form-group label {
            font-size: 13px;
            margin-bottom: 6px;
            color: #555;
        }

        .form-group input,
        .form-group select {
            height: 40px;
            border: 1px solid #d1d5db;
            border-radius: 6px;
            padding: 0 10px;
            font-size: 14px;
            background: white;
        }

        .table-container {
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

        th {
            background: #1f2937;
            color: white;
            padding: 13px;
            text-align: left;
            font-size: 13px;
            white-space: nowrap;
        }

        td {
            padding: 13px;
            border-bottom: 1px solid #e5e7eb;
            vertical-align: top;
            font-size: 13px;
        }

        tr:hover {
            background: #f9fafb;
        }

        .badge {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
            background: #e5e7eb;
            color: #374151;
        }

        .description {
            max-width: 350px;
            line-height: 1.4;
        }

        .details-btn {
            background: #374151;
            color: white;
            border: none;
            padding: 7px 10px;
            border-radius: 5px;
            cursor: pointer;
            font-size: 12px;
        }

        .details {
            display: none;
            margin-top: 10px;
            background: #f3f4f6;
            padding: 10px;
            border-radius: 6px;
        }

        .details pre {
            white-space: pre-wrap;
            word-break: break-word;
            margin: 0;
            font-size: 11px;
        }

        .empty {
            text-align: center;
            padding: 40px;
            color: #777;
        }

        .footer-note {
            margin-top: 15px;
            color: #777;
            font-size: 13px;
        }

        @media (max-width: 900px) {

            .filters form {
                grid-template-columns: 1fr;
            }

            .summary {
                grid-template-columns: 1fr;
            }

        }

    </style>

</head>

<body>

<div class="container">

    <div class="header">

        <h1>📝 Purchase Audit Trail</h1>

        <p>
            Track important purchasing actions and changes made in the system.
        </p>

        <div class="top-actions">

            <a href="purchase_orders.php"
               class="btn btn-primary">
                📋 Purchase Orders
            </a>

            <a href="goods_received.php"
               class="btn btn-primary">
                📦 Goods Received
            </a>

            <a href="purchase_invoices.php"
               class="btn btn-primary">
                🧾 Purchase Invoices
            </a>

            <a href="purchase_returns.php"
               class="btn btn-primary">
                ↩️ Purchase Returns
            </a>

        </div>

    </div>


    <!-- SUMMARY -->

    <div class="summary">

        <div class="card">

            <div class="card-title">
                Total Audit Records
            </div>

            <div class="card-value">
                <?= number_format($total_all_logs) ?>
            </div>

        </div>

        <div class="card">

            <div class="card-title">
                Records Displayed
            </div>

            <div class="card-value">
                <?= number_format($total_logs) ?>
            </div>

        </div>

    </div>


    <!-- FILTERS -->

    <div class="filters">

        <form method="GET">

            <div class="form-group">

                <label>
                    Search
                </label>

                <input
                    type="text"
                    name="search"
                    value="<?= htmlspecialchars($search) ?>"
                    placeholder="Search description, action, entity..."
                >

            </div>


            <div class="form-group">

                <label>
                    Entity Type
                </label>

                <select name="entity_type">

                    <option value="">
                        All Entity Types
                    </option>

                    <?php foreach ($entity_types as $type): ?>

                        <option
                            value="<?= htmlspecialchars($type) ?>"
                            <?= $entity_type === $type ? "selected" : "" ?>
                        >
                            <?= htmlspecialchars($type) ?>
                        </option>

                    <?php endforeach; ?>

                </select>

            </div>


            <div class="form-group">

                <label>
                    Action
                </label>

                <select name="action">

                    <option value="">
                        All Actions
                    </option>

                    <?php foreach ($actions as $action_option): ?>

                        <option
                            value="<?= htmlspecialchars($action_option) ?>"
                            <?= $action === $action_option ? "selected" : "" ?>
                        >
                            <?= htmlspecialchars($action_option) ?>
                        </option>

                    <?php endforeach; ?>

                </select>

            </div>


            <button
                type="submit"
                class="btn btn-primary"
            >
                🔍 Filter
            </button>


            <a
                href="purchase_audit_log.php"
                class="btn btn-secondary"
            >
                ✖ Clear
            </a>

        </form>

    </div>


    <!-- AUDIT TABLE -->

    <div class="table-container">

        <?php if (empty($logs)): ?>

            <div class="empty">

                <h3>No audit records found</h3>

                <p>
                    There are currently no purchase audit records matching
                    your selected filters.
                </p>

            </div>

        <?php else: ?>

            <table>

                <thead>

                    <tr>

                        <th>ID</th>

                        <th>Date / Time</th>

                        <th>Entity</th>

                        <th>Entity ID</th>

                        <th>Action</th>

                        <th>Description</th>

                        <th>Performed By</th>

                        <th>Details</th>

                    </tr>

                </thead>

                <tbody>

                <?php foreach ($logs as $log): ?>

                    <tr>

                        <td>
                            <?= (int)$log["id"] ?>
                        </td>

                        <td>
                            <?= htmlspecialchars(
                                $log["performed_at"]
                            ) ?>
                        </td>

                        <td>

                            <span class="badge">

                                <?= htmlspecialchars(
                                    $log["entity_type"]
                                ) ?>

                            </span>

                        </td>

                        <td>
                            <?= (int)$log["entity_id"] ?>
                        </td>

                        <td>

                            <span class="badge">

                                <?= htmlspecialchars(
                                    $log["action"]
                                ) ?>

                            </span>

                        </td>

                        <td>

                            <div class="description">

                                <?= nl2br(
                                    htmlspecialchars(
                                        $log["description"] ?? ""
                                    )
                                ) ?>

                            </div>

                        </td>

                        <td>
                            User #<?= (int)$log["performed_by"] ?>
                        </td>

                        <td>

                            <?php
                            $has_old =
                                trim((string)($log["old_values"] ?? "")) !== "";

                            $has_new =
                                trim((string)($log["new_values"] ?? "")) !== "";

                            if ($has_old || $has_new):
                            ?>

                                <button
                                    type="button"
                                    class="details-btn"
                                    onclick="toggleDetails(<?= (int)$log['id'] ?>)"
                                >
                                    View Details
                                </button>

                                <div
                                    class="details"
                                    id="details-<?= (int)$log['id'] ?>"
                                >

                                    <?php if ($has_old): ?>

                                        <strong>
                                            Old Values
                                        </strong>

                                        <pre><?= htmlspecialchars(
                                            $log["old_values"]
                                        ) ?></pre>

                                    <?php endif; ?>


                                    <?php if ($has_new): ?>

                                        <br>

                                        <strong>
                                            New Values
                                        </strong>

                                        <pre><?= htmlspecialchars(
                                            $log["new_values"]
                                        ) ?></pre>

                                    <?php endif; ?>

                                </div>

                            <?php else: ?>

                                <span style="color:#999;">
                                    No details
                                </span>

                            <?php endif; ?>

                        </td>

                    </tr>

                <?php endforeach; ?>

                </tbody>

            </table>

        <?php endif; ?>

    </div>


    <div class="footer-note">

        Showing
        <?= number_format($total_logs) ?>
        record(s).

        Audit records are read-only from this page.

    </div>

</div>


<script>

function toggleDetails(id) {

    const element =
        document.getElementById("details-" + id);

    if (!element) {
        return;
    }

    if (element.style.display === "block") {

        element.style.display = "none";

    } else {

        element.style.display = "block";

    }

}

</script>

</body>

</html>