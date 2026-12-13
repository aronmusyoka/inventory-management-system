<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";

if (($_SESSION["role"] ?? "") !== "admin") {
    http_response_code(403);
    exit("Access denied. Only administrators can manage users.");
}

$message = $_GET["message"] ?? "";
$error   = $_GET["error"] ?? "";

/*
|--------------------------------------------------------------------------
| Search / Filter
|--------------------------------------------------------------------------
*/
$search = trim($_GET["search"] ?? "");
$role   = $_GET["role"] ?? "";
$status = $_GET["status"] ?? "";

$sql = "
    SELECT
        id,
        username,
        email,
        full_name,
        role,
        status,
        last_login,
        created_at,
        updated_at
    FROM users
    WHERE 1=1
";

$params = [];

if ($search !== "") {
    $sql .= "
        AND (
            username LIKE :search
            OR email LIKE :search
            OR full_name LIKE :search
        )
    ";

    $params[":search"] = "%" . $search . "%";
}

if (in_array($role, ["admin", "cashier"], true)) {
    $sql .= " AND role = :role ";
    $params[":role"] = $role;
}

if (in_array($status, ["active", "inactive"], true)) {
    $sql .= " AND status = :status ";
    $params[":status"] = $status;
}

$sql .= " ORDER BY id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$users = $stmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| Statistics
|--------------------------------------------------------------------------
*/
$totalUsers = (int)$pdo
    ->query("SELECT COUNT(*) FROM users")
    ->fetchColumn();

$activeUsers = (int)$pdo
    ->query("SELECT COUNT(*) FROM users WHERE status = 'active'")
    ->fetchColumn();

$adminUsers = (int)$pdo
    ->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")
    ->fetchColumn();

$cashierUsers = (int)$pdo
    ->query("SELECT COUNT(*) FROM users WHERE role = 'cashier'")
    ->fetchColumn();

?>
<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>User Management | Inventory System</title>

    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, Helvetica, sans-serif;
            background: #f5f7fb;
            color: #1f2937;
        }

        .page {
            padding: 25px;
        }

        .header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            margin-bottom: 25px;
        }

        .header h1 {
            margin: 0 0 6px;
            font-size: 28px;
        }

        .header p {
            margin: 0;
            color: #6b7280;
        }

        .header-actions {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }

        .btn {
            display: inline-block;
            border: none;
            border-radius: 7px;
            padding: 10px 16px;
            text-decoration: none;
            cursor: pointer;
            font-size: 14px;
        }

        .btn-primary {
            background: #2563eb;
            color: #fff;
        }

        .btn-primary:hover {
            background: #1d4ed8;
        }

        .btn-secondary {
            background: #e5e7eb;
            color: #111827;
        }

        .btn-secondary:hover {
            background: #d1d5db;
        }

        /*
        |--------------------------------------------------------------------------
        | Back to Dashboard Button
        |--------------------------------------------------------------------------
        */

        .btn-dashboard {
            background: #343a40;
            color: #ffffff;
        }

        .btn-dashboard:hover {
            background: #23272b;
        }

        .stats {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 15px;
            margin-bottom: 25px;
        }

        .stat-card {
            background: #fff;
            border-radius: 10px;
            padding: 20px;
            box-shadow: 0 2px 8px rgba(0,0,0,.06);
        }

        .stat-label {
            color: #6b7280;
            font-size: 14px;
            margin-bottom: 8px;
        }

        .stat-value {
            font-size: 28px;
            font-weight: bold;
        }

        .filters {
            background: #fff;
            padding: 18px;
            border-radius: 10px;
            margin-bottom: 20px;
            box-shadow: 0 2px 8px rgba(0,0,0,.06);
        }

        .filter-form {
            display: grid;
            grid-template-columns: 2fr 1fr 1fr auto auto;
            gap: 10px;
            align-items: end;
        }

        .field label {
            display: block;
            font-size: 13px;
            font-weight: bold;
            margin-bottom: 6px;
        }

        .field input,
        .field select {
            width: 100%;
            padding: 10px;
            border: 1px solid #d1d5db;
            border-radius: 6px;
            background: #fff;
        }

        .table-card {
            background: #fff;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0,0,0,.06);
            overflow: hidden;
        }

        .table-header {
            padding: 18px 20px;
            border-bottom: 1px solid #e5e7eb;
            font-weight: bold;
        }

        .table-wrapper {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        th,
        td {
            padding: 13px 15px;
            text-align: left;
            border-bottom: 1px solid #e5e7eb;
            white-space: nowrap;
        }

        th {
            background: #f9fafb;
            font-size: 13px;
        }

        td {
            font-size: 14px;
        }

        tr:hover td {
            background: #f9fafb;
        }

        .badge {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
        }

        .badge-admin {
            background: #dbeafe;
            color: #1d4ed8;
        }

        .badge-cashier {
            background: #fef3c7;
            color: #92400e;
        }

        .badge-active {
            background: #dcfce7;
            color: #166534;
        }

        .badge-inactive {
            background: #fee2e2;
            color: #991b1b;
        }

        .actions {
            display: flex;
            gap: 7px;
        }

        .action-btn {
            padding: 7px 10px;
            border-radius: 5px;
            text-decoration: none;
            font-size: 12px;
            background: #eef2ff;
            color: #3730a3;
        }

        .action-btn:hover {
            background: #e0e7ff;
        }

        .empty {
            padding: 35px;
            text-align: center;
            color: #6b7280;
        }

        .message {
            padding: 12px 15px;
            border-radius: 7px;
            margin-bottom: 18px;
        }

        .success {
            background: #dcfce7;
            color: #166534;
        }

        .error {
            background: #fee2e2;
            color: #991b1b;
        }

        @media (max-width: 900px) {

            .stats {
                grid-template-columns: repeat(2, 1fr);
            }

            .filter-form {
                grid-template-columns: 1fr;
            }

            .header {
                flex-direction: column;
                align-items: flex-start;
            }

            .header-actions {
                width: 100%;
            }

        }

        @media (max-width: 500px) {

            .stats {
                grid-template-columns: 1fr;
            }

            .page {
                padding: 15px;
            }

            .header-actions {
                flex-direction: column;
                align-items: stretch;
            }

            .header-actions .btn {
                text-align: center;
            }

        }

    </style>

</head>

<body>

<div class="page">

    <!-- Header -->

    <div class="header">

        <div>

            <h1>User Management</h1>

            <p>
                Manage administrators and cashiers.
            </p>

        </div>


        <div class="header-actions">

            <!-- Back to Main Dashboard -->

            <a
                href="../dashboard/index.php"
                class="btn btn-dashboard"
            >
                ← Back to Dashboard
            </a>


            <!-- Audit Trail -->

            <a
                href="audit.php"
                class="btn btn-secondary"
            >
                Audit Trail
            </a>


            <!-- Add User -->

            <a
                href="add.php"
                class="btn btn-primary"
            >
                + Add User
            </a>

        </div>

    </div>


    <!-- Messages -->

    <?php if ($message !== ""): ?>

        <div class="message success">

            <?= htmlspecialchars($message) ?>

        </div>

    <?php endif; ?>


    <?php if ($error !== ""): ?>

        <div class="message error">

            <?= htmlspecialchars($error) ?>

        </div>

    <?php endif; ?>


    <!-- Statistics -->

    <div class="stats">

        <div class="stat-card">

            <div class="stat-label">
                Total Users
            </div>

            <div class="stat-value">
                <?= $totalUsers ?>
            </div>

        </div>


        <div class="stat-card">

            <div class="stat-label">
                Active Users
            </div>

            <div class="stat-value">
                <?= $activeUsers ?>
            </div>

        </div>


        <div class="stat-card">

            <div class="stat-label">
                Administrators
            </div>

            <div class="stat-value">
                <?= $adminUsers ?>
            </div>

        </div>


        <div class="stat-card">

            <div class="stat-label">
                Cashiers
            </div>

            <div class="stat-value">
                <?= $cashierUsers ?>
            </div>

        </div>

    </div>


    <!-- Filters -->

    <div class="filters">

        <form
            method="GET"
            class="filter-form"
        >

            <div class="field">

                <label>
                    Search
                </label>

                <input
                    type="text"
                    name="search"
                    value="<?= htmlspecialchars($search) ?>"
                    placeholder="Username, name or email"
                >

            </div>


            <div class="field">

                <label>
                    Role
                </label>

                <select name="role">

                    <option value="">
                        All Roles
                    </option>

                    <option
                        value="admin"
                        <?= $role === "admin" ? "selected" : "" ?>
                    >
                        Admin
                    </option>

                    <option
                        value="cashier"
                        <?= $role === "cashier" ? "selected" : "" ?>
                    >
                        Cashier
                    </option>

                </select>

            </div>


            <div class="field">

                <label>
                    Status
                </label>

                <select name="status">

                    <option value="">
                        All Statuses
                    </option>

                    <option
                        value="active"
                        <?= $status === "active" ? "selected" : "" ?>
                    >
                        Active
                    </option>

                    <option
                        value="inactive"
                        <?= $status === "inactive" ? "selected" : "" ?>
                    >
                        Inactive
                    </option>

                </select>

            </div>


            <button
                type="submit"
                class="btn btn-primary"
            >
                Search
            </button>


            <a
                href="index.php"
                class="btn btn-secondary"
            >
                Reset
            </a>

        </form>

    </div>


    <!-- Users Table -->

    <div class="table-card">

        <div class="table-header">
            Users
        </div>


        <div class="table-wrapper">

            <?php if (count($users) > 0): ?>

                <table>

                    <thead>

                        <tr>

                            <th>ID</th>

                            <th>Full Name</th>

                            <th>Username</th>

                            <th>Email</th>

                            <th>Role</th>

                            <th>Status</th>

                            <th>Last Login</th>

                            <th>Created</th>

                            <th>Actions</th>

                        </tr>

                    </thead>


                    <tbody>

                    <?php foreach ($users as $user): ?>

                        <tr>

                            <td>
                                <?= (int)$user["id"] ?>
                            </td>


                            <td>
                                <?= htmlspecialchars($user["full_name"]) ?>
                            </td>


                            <td>
                                <?= htmlspecialchars($user["username"]) ?>
                            </td>


                            <td>
                                <?= htmlspecialchars($user["email"] ?? "") ?>
                            </td>


                            <td>

                                <?php if ($user["role"] === "admin"): ?>

                                    <span class="badge badge-admin">
                                        Admin
                                    </span>

                                <?php else: ?>

                                    <span class="badge badge-cashier">
                                        Cashier
                                    </span>

                                <?php endif; ?>

                            </td>


                            <td>

                                <?php if ($user["status"] === "active"): ?>

                                    <span class="badge badge-active">
                                        Active
                                    </span>

                                <?php else: ?>

                                    <span class="badge badge-inactive">
                                        Inactive
                                    </span>

                                <?php endif; ?>

                            </td>


                            <td>

                                <?= $user["last_login"]
                                    ? htmlspecialchars($user["last_login"])
                                    : "Never"
                                ?>

                            </td>


                            <td>
                                <?= htmlspecialchars($user["created_at"]) ?>
                            </td>


                            <td>

                                <div class="actions">

                                    <a
                                        href="edit.php?id=<?= (int)$user["id"] ?>"
                                        class="action-btn"
                                    >
                                        Edit
                                    </a>


                                    <a
                                        href="password.php?id=<?= (int)$user["id"] ?>"
                                        class="action-btn"
                                    >
                                        Password
                                    </a>


                                    <a
                                        href="toggle_status.php?id=<?= (int)$user["id"] ?>"
                                        class="action-btn"
                                        onclick="return confirm('Are you sure you want to change this user status?');"
                                    >

                                        <?= $user["status"] === "active"
                                            ? "Deactivate"
                                            : "Activate"
                                        ?>

                                    </a>

                                </div>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                    </tbody>

                </table>

            <?php else: ?>

                <div class="empty">
                    No users found.
                </div>

            <?php endif; ?>

        </div>

    </div>

</div>

</body>

</html>