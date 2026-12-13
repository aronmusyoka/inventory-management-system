<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";
require_once "audit_helper.php";

if (($_SESSION["role"] ?? "") !== "admin") {
    die("Access denied. Only administrators can change user passwords.");
}

$userId = filter_input(INPUT_GET, "id", FILTER_VALIDATE_INT);

if (!$userId || $userId <= 0) {
    header("Location: index.php?error=Invalid user ID");
    exit;
}

/*
|--------------------------------------------------------------------------
| Get user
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
");

$stmt->execute([
    ":id" => $userId
]);

$user = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$user) {
    header("Location: index.php?error=User not found");
    exit;
}

$errors = [];

/*
|--------------------------------------------------------------------------
| Process password change
|--------------------------------------------------------------------------
*/
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $password = $_POST["password"] ?? "";
    $confirmPassword = $_POST["confirm_password"] ?? "";

    /*
    |--------------------------------------------------------------------------
    | Validation
    |--------------------------------------------------------------------------
    */

    if ($password === "") {
        $errors[] = "New password is required.";
    } elseif (strlen($password) < 8) {
        $errors[] = "Password must be at least 8 characters long.";
    }

    if ($confirmPassword === "") {
        $errors[] = "Please confirm the new password.";
    } elseif ($password !== $confirmPassword) {
        $errors[] = "Passwords do not match.";
    }

    /*
    |--------------------------------------------------------------------------
    | Update password
    |--------------------------------------------------------------------------
    */

    if (!$errors) {

        try {

            $pdo->beginTransaction();

            /*
            |--------------------------------------------------------------------------
            | Hash password securely
            |--------------------------------------------------------------------------
            */

            $passwordHash = password_hash(
                $password,
                PASSWORD_DEFAULT
            );

            if ($passwordHash === false) {
                throw new Exception(
                    "Unable to securely hash the password."
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Update password
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                UPDATE users
                SET password = :password
                WHERE id = :id
            ");

            $stmt->execute([
                ":password" => $passwordHash,
                ":id" => $userId
            ]);

            /*
            |--------------------------------------------------------------------------
            | Record audit
            |--------------------------------------------------------------------------
            |
            | IMPORTANT:
            | Never store the actual password or password hash
            | in the audit trail.
            |
            */

            $description =
                "Password changed for user " .
                $user["full_name"] .
                " (" .
                $user["username"] .
                ").";

            $auditSuccess = logUserAudit(
                $pdo,
                $userId,
                "USER_PASSWORD_CHANGED",
                $description,
                null,
                [
                    "password_changed" => true
                ]
            );

            if (!$auditSuccess) {
                throw new Exception(
                    "Failed to record password change audit."
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Commit transaction
            |--------------------------------------------------------------------------
            */

            $pdo->commit();

            header(
                "Location: index.php?success=User password changed successfully"
            );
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

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>
        Change Password - Inventory Management System
    </title>

    <style>

        body {
            font-family: Arial, sans-serif;
            background: #f4f6f9;
            margin: 0;
            padding: 30px;
        }

        .container {
            max-width: 600px;
            margin: 0 auto;
            background: #ffffff;
            padding: 30px;
            border-radius: 10px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.08);
        }

        h1 {
            margin-top: 0;
        }

        .user-info {
            background: #f8f9fa;
            padding: 15px;
            border-radius: 6px;
            margin-bottom: 20px;
            line-height: 1.7;
        }

        .warning {
            background: #fff3cd;
            color: #664d03;
            border: 1px solid #ffecb5;
            padding: 14px;
            border-radius: 6px;
            margin-bottom: 20px;
        }

        .error {
            background: #f8d7da;
            color: #842029;
            padding: 12px;
            border-radius: 5px;
            margin-bottom: 20px;
        }

        .error div {
            margin-bottom: 4px;
        }

        .form-group {
            margin-bottom: 18px;
        }

        label {
            display: block;
            font-weight: bold;
            margin-bottom: 7px;
        }

        input {
            width: 100%;
            padding: 11px;
            border: 1px solid #ccc;
            border-radius: 5px;
            box-sizing: border-box;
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

        .security-note {
            font-size: 13px;
            color: #666;
            margin-top: 8px;
        }

    </style>

</head>

<body>

<div class="container">

    <h1>Change User Password</h1>

    <div class="user-info">

        <strong>User ID:</strong>
        <?= htmlspecialchars($user["id"]) ?>

        <br>

        <strong>Username:</strong>
        <?= htmlspecialchars($user["username"]) ?>

        <br>

        <strong>Full Name:</strong>
        <?= htmlspecialchars($user["full_name"]) ?>

        <br>

        <strong>Role:</strong>
        <?= htmlspecialchars(ucfirst($user["role"])) ?>

        <br>

        <strong>Status:</strong>
        <?= htmlspecialchars(ucfirst($user["status"])) ?>

    </div>

    <div class="warning">

        <strong>Security notice:</strong>

        Changing this password will immediately replace
        the user's existing password.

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

    <form
        method="POST"
        onsubmit="return confirm('Are you sure you want to change this user&apos;s password?');"
    >

        <div class="form-group">

            <label for="password">
                New Password
            </label>

            <input
                type="password"
                id="password"
                name="password"
                minlength="8"
                required
                autocomplete="new-password"
            >

            <div class="security-note">
                Minimum 8 characters.
            </div>

        </div>

        <div class="form-group">

            <label for="confirm_password">
                Confirm New Password
            </label>

            <input
                type="password"
                id="confirm_password"
                name="confirm_password"
                minlength="8"
                required
                autocomplete="new-password"
            >

        </div>

        <div class="buttons">

            <button type="submit">
                Change Password
            </button>

            <a
                href="index.php"
                class="back-btn"
            >
                Cancel
            </a>

        </div>

    </form>

</div>

</body>

</html>