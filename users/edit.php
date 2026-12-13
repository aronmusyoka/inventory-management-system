<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";
require_once "audit_helper.php";

if (($_SESSION["role"] ?? "") !== "admin") {
    die("Access denied. Only administrators can edit users.");
}

$userId = filter_input(INPUT_GET, "id", FILTER_VALIDATE_INT);

if (!$userId || $userId <= 0) {
    header("Location: index.php?error=Invalid user ID");
    exit;
}

/*
|--------------------------------------------------------------------------
| Get existing user
|--------------------------------------------------------------------------
*/
$stmt = $pdo->prepare("
    SELECT
        id,
        username,
        email,
        full_name,
        role,
        status
    FROM users
    WHERE id = :id
    LIMIT 1
");

$stmt->execute([":id" => $userId]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$user) {
    header("Location: index.php?error=User not found");
    exit;
}

$errors = [];

$fullName = $user["full_name"];
$username = $user["username"];
$email    = $user["email"];
$role     = $user["role"];
$status   = $user["status"];

/*
|--------------------------------------------------------------------------
| Process form
|--------------------------------------------------------------------------
*/
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $fullName = trim($_POST["full_name"] ?? "");
    $username = trim($_POST["username"] ?? "");
    $email    = trim($_POST["email"] ?? "");
    $role     = $_POST["role"] ?? "";
    $status   = $_POST["status"] ?? "";

    /*
    |--------------------------------------------------------------------------
    | Validation
    |--------------------------------------------------------------------------
    */

    if ($fullName === "") {
        $errors[] = "Full name is required.";
    }

    if ($username === "") {
        $errors[] = "Username is required.";
    } elseif (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username)) {
        $errors[] = "Username must be 3-50 characters and may contain letters, numbers, dots, underscores and hyphens.";
    }

    if ($email !== "" && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = "Please enter a valid email address.";
    }

    if (!in_array($role, ["admin", "cashier"], true)) {
        $errors[] = "Invalid role selected.";
    }

    if (!in_array($status, ["active", "inactive"], true)) {
        $errors[] = "Invalid status selected.";
    }

    /*
    |--------------------------------------------------------------------------
    | Check duplicate username/email
    |--------------------------------------------------------------------------
    */

    if (!$errors) {

        $stmt = $pdo->prepare("
            SELECT id
            FROM users
            WHERE username = :username
              AND id <> :id
            LIMIT 1
        ");

        $stmt->execute([
            ":username" => $username,
            ":id" => $userId
        ]);

        if ($stmt->fetch()) {
            $errors[] = "Username already exists.";
        }
    }

    if (!$errors && $email !== "") {

        $stmt = $pdo->prepare("
            SELECT id
            FROM users
            WHERE email = :email
              AND id <> :id
            LIMIT 1
        ");

        $stmt->execute([
            ":email" => $email,
            ":id" => $userId
        ]);

        if ($stmt->fetch()) {
            $errors[] = "Email address already exists.";
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Protect last active administrator
    |--------------------------------------------------------------------------
    */

    if (!$errors) {

        $changingAdminAway =
            ($user["role"] === "admin" && $role !== "admin");

        $deactivatingAdmin =
            ($user["role"] === "admin"
            && $user["status"] === "active"
            && $status === "inactive");

        if ($changingAdminAway || $deactivatingAdmin) {

            $stmt = $pdo->query("
                SELECT COUNT(*)
                FROM users
                WHERE role = 'admin'
                  AND status = 'active'
            ");

            $activeAdmins = (int)$stmt->fetchColumn();

            if ($activeAdmins <= 1) {
                $errors[] =
                    "You cannot remove or deactivate the last active administrator.";
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Save changes + audit
    |--------------------------------------------------------------------------
    */

    if (!$errors) {

        $oldValues = [
            "username"  => $user["username"],
            "email"     => $user["email"],
            "full_name" => $user["full_name"],
            "role"      => $user["role"],
            "status"    => $user["status"]
        ];

        $newValues = [
            "username"  => $username,
            "email"     => $email !== "" ? $email : null,
            "full_name" => $fullName,
            "role"      => $role,
            "status"    => $status
        ];

        /*
        |--------------------------------------------------------------------------
        | Determine what changed
        |--------------------------------------------------------------------------
        */

        $usernameChanged =
            $user["username"] !== $username;

        $emailChanged =
            ($user["email"] ?? "") !== $email;

        $fullNameChanged =
            $user["full_name"] !== $fullName;

        $roleChanged =
            $user["role"] !== $role;

        $statusChanged =
            $user["status"] !== $status;

        try {

            $pdo->beginTransaction();

            /*
            |--------------------------------------------------------------------------
            | Update user
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                UPDATE users
                SET
                    username = :username,
                    email = :email,
                    full_name = :full_name,
                    role = :role,
                    status = :status
                WHERE id = :id
            ");

            $stmt->execute([
                ":username"  => $username,
                ":email"     => $email !== "" ? $email : null,
                ":full_name" => $fullName,
                ":role"      => $role,
                ":status"    => $status,
                ":id"        => $userId
            ]);

            /*
            |--------------------------------------------------------------------------
            | Audit: general profile changes
            |--------------------------------------------------------------------------
            */

            if ($usernameChanged || $emailChanged || $fullNameChanged) {

                $changedFields = [];

                if ($usernameChanged) {
                    $changedFields[] = "username";
                }

                if ($emailChanged) {
                    $changedFields[] = "email";
                }

                if ($fullNameChanged) {
                    $changedFields[] = "full name";
                }

                $description =
                    "User profile updated for " .
                    $newValues["full_name"] .
                    ". Changed: " .
                    implode(", ", $changedFields) .
                    ".";

                if (!logUserAudit(
                    $pdo,
                    $userId,
                    "USER_UPDATED",
                    $description,
                    $oldValues,
                    $newValues
                )) {
                    throw new Exception("Failed to record user update audit.");
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Audit: role change
            |--------------------------------------------------------------------------
            */

            if ($roleChanged) {

                $description =
                    "User role changed from " .
                    strtoupper($user["role"]) .
                    " to " .
                    strtoupper($role) .
                    ".";

                if (!logUserAudit(
                    $pdo,
                    $userId,
                    "USER_ROLE_CHANGED",
                    $description,
                    [
                        "role" => $user["role"]
                    ],
                    [
                        "role" => $role
                    ]
                )) {
                    throw new Exception("Failed to record role change audit.");
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Audit: activation/deactivation
            |--------------------------------------------------------------------------
            */

            if ($statusChanged) {

                if ($status === "active") {

                    $action = "USER_ACTIVATED";

                    $description =
                        "User " .
                        $newValues["full_name"] .
                        " was activated.";

                } else {

                    $action = "USER_DEACTIVATED";

                    $description =
                        "User " .
                        $newValues["full_name"] .
                        " was deactivated.";
                }

                if (!logUserAudit(
                    $pdo,
                    $userId,
                    $action,
                    $description,
                    [
                        "status" => $user["status"]
                    ],
                    [
                        "status" => $status
                    ]
                )) {
                    throw new Exception("Failed to record status change audit.");
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Commit
            |--------------------------------------------------------------------------
            */

            $pdo->commit();

            header("Location: index.php?success=User updated successfully");
            exit;

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $errors[] = $e->getMessage();
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Edit User - Inventory Management System</title>

    <style>
        body {
            font-family: Arial, sans-serif;
            background: #f4f6f9;
            margin: 0;
            padding: 30px;
        }

        .container {
            max-width: 700px;
            margin: 0 auto;
            background: #ffffff;
            padding: 30px;
            border-radius: 10px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.08);
        }

        h1 {
            margin-top: 0;
        }

        .form-group {
            margin-bottom: 18px;
        }

        label {
            display: block;
            font-weight: bold;
            margin-bottom: 7px;
        }

        input,
        select {
            width: 100%;
            padding: 11px;
            border: 1px solid #ccc;
            border-radius: 5px;
            box-sizing: border-box;
        }

        .error {
            background: #f8d7da;
            color: #842029;
            padding: 12px;
            border-radius: 5px;
            margin-bottom: 20px;
        }

        .buttons {
            display: flex;
            gap: 10px;
            margin-top: 25px;
        }

        button,
        .back-btn {
            padding: 11px 18px;
            border: none;
            border-radius: 5px;
            cursor: pointer;
            text-decoration: none;
            display: inline-block;
        }

        button {
            background: #007bff;
            color: white;
        }

        .back-btn {
            background: #6c757d;
            color: white;
        }

        button:hover,
        .back-btn:hover {
            opacity: 0.9;
        }

        .user-info {
            background: #f8f9fa;
            padding: 12px;
            border-radius: 5px;
            margin-bottom: 20px;
        }
    </style>
</head>

<body>

<div class="container">

    <h1>Edit User</h1>

    <div class="user-info">
        <strong>User ID:</strong>
        <?= htmlspecialchars($user["id"]) ?>
        &nbsp; | &nbsp;
        <strong>Current Username:</strong>
        <?= htmlspecialchars($user["username"]) ?>
    </div>

    <?php if ($errors): ?>

        <div class="error">
            <?php foreach ($errors as $error): ?>
                <div>
                    <?= htmlspecialchars($error) ?>
                </div>
            <?php endforeach; ?>
        </div>

    <?php endif; ?>

    <form method="POST">

        <div class="form-group">
            <label for="full_name">Full Name</label>

            <input
                type="text"
                id="full_name"
                name="full_name"
                value="<?= htmlspecialchars($fullName) ?>"
                maxlength="100"
                required
            >
        </div>

        <div class="form-group">
            <label for="username">Username</label>

            <input
                type="text"
                id="username"
                name="username"
                value="<?= htmlspecialchars($username) ?>"
                maxlength="50"
                required
            >
        </div>

        <div class="form-group">
            <label for="email">Email</label>

            <input
                type="email"
                id="email"
                name="email"
                value="<?= htmlspecialchars($email ?? "") ?>"
                maxlength="100"
            >
        </div>

        <div class="form-group">
            <label for="role">Role</label>

            <select id="role" name="role" required>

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

        <div class="form-group">
            <label for="status">Status</label>

            <select id="status" name="status" required>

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

        <div class="buttons">

            <button type="submit">
                Save Changes
            </button>

            <a href="index.php" class="back-btn">
                Cancel
            </a>

        </div>

    </form>

</div>

</body>
</html>