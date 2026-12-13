<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";
require_once "audit_helper.php";

if (($_SESSION["role"] ?? "") !== "admin") {
    http_response_code(403);
    exit("Access denied. Only administrators can add users.");
}

$error = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $fullName = trim($_POST["full_name"] ?? "");
    $username = trim($_POST["username"] ?? "");
    $email    = trim($_POST["email"] ?? "");
    $role     = trim($_POST["role"] ?? "cashier");
    $status   = trim($_POST["status"] ?? "active");

    $password        = $_POST["password"] ?? "";
    $confirmPassword = $_POST["confirm_password"] ?? "";

    /*
    |--------------------------------------------------------------------------
    | Validation
    |--------------------------------------------------------------------------
    */

    if ($fullName === "") {
        $error = "Full name is required.";
    }

    elseif (
        $username === "" ||
        !preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username)
    ) {
        $error = "Username must be 3-50 characters and may contain letters, numbers, dot, underscore or hyphen.";
    }

    elseif (
        $email !== "" &&
        !filter_var($email, FILTER_VALIDATE_EMAIL)
    ) {
        $error = "Please enter a valid email address.";
    }

    elseif (!in_array($role, ["admin", "cashier"], true)) {
        $error = "Invalid user role.";
    }

    elseif (!in_array($status, ["active", "inactive"], true)) {
        $error = "Invalid user status.";
    }

    elseif (strlen($password) < 8) {
        $error = "Password must be at least 8 characters.";
    }

    elseif ($password !== $confirmPassword) {
        $error = "Passwords do not match.";
    }


    /*
    |--------------------------------------------------------------------------
    | Create User
    |--------------------------------------------------------------------------
    */

    if ($error === "") {

        try {

            $pdo->beginTransaction();


            /*
            |--------------------------------------------------------------------------
            | Check duplicate username
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                SELECT id
                FROM users
                WHERE username = :username
                LIMIT 1
            ");

            $stmt->execute([
                ":username" => $username
            ]);

            if ($stmt->fetch()) {
                throw new Exception(
                    "That username is already in use."
                );
            }


            /*
            |--------------------------------------------------------------------------
            | Check duplicate email
            |--------------------------------------------------------------------------
            */

            if ($email !== "") {

                $stmt = $pdo->prepare("
                    SELECT id
                    FROM users
                    WHERE email = :email
                    LIMIT 1
                ");

                $stmt->execute([
                    ":email" => $email
                ]);

                if ($stmt->fetch()) {
                    throw new Exception(
                        "That email address is already in use."
                    );
                }
            }


            /*
            |--------------------------------------------------------------------------
            | Hash Password
            |--------------------------------------------------------------------------
            */

            $passwordHash = password_hash(
                $password,
                PASSWORD_DEFAULT
            );


            /*
            |--------------------------------------------------------------------------
            | Insert User
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare("
                INSERT INTO users (
                    username,
                    email,
                    password,
                    full_name,
                    role,
                    status
                )
                VALUES (
                    :username,
                    :email,
                    :password,
                    :full_name,
                    :role,
                    :status
                )
            ");

            $stmt->execute([

                ":username"  => $username,

                ":email"     => $email !== ""
                    ? $email
                    : null,

                ":password"  => $passwordHash,

                ":full_name" => $fullName,

                ":role"      => $role,

                ":status"    => $status
            ]);


            /*
            |--------------------------------------------------------------------------
            | Get New User ID
            |--------------------------------------------------------------------------
            */

            $newUserId = (int)$pdo->lastInsertId();


            /*
            |--------------------------------------------------------------------------
            | Create Audit Record
            |--------------------------------------------------------------------------
            */

            $auditSuccess = logUserAudit(
                $pdo,
                $newUserId,
                "USER_CREATED",
                "Created user account: " . $username,
                null,
                [
                    "username"  => $username,
                    "email"     => $email !== "" ? $email : null,
                    "full_name" => $fullName,
                    "role"      => $role,
                    "status"    => $status
                ]
            );


            if (!$auditSuccess) {
                throw new Exception(
                    "User was created, but the audit record could not be saved."
                );
            }


            /*
            |--------------------------------------------------------------------------
            | Commit
            |--------------------------------------------------------------------------
            */

            $pdo->commit();


            /*
            |--------------------------------------------------------------------------
            | Redirect
            |--------------------------------------------------------------------------
            */

            header(
                "Location: index.php?message=" .
                urlencode(
                    "User " .
                    $username .
                    " was created successfully."
                )
            );

            exit;

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $error = $e->getMessage();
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

    <title>Add User | Inventory System</title>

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

        /* =========================
           BACK TO DASHBOARD
        ========================== */

        .dashboard-btn {
            display: inline-block;
            padding: 10px 16px;
            background: #343a40;
            color: #ffffff;
            text-decoration: none;
            border-radius: 5px;
            margin-bottom: 20px;
        }

        .dashboard-btn:hover {
            background: #23272b;
        }

        .page {
            width: 95%;
            max-width: 850px;
            margin: 35px auto;
        }

        .header {
            margin-bottom: 20px;
        }

        .header h1 {
            margin: 0 0 6px;
            font-size: 28px;
        }

        .header p {
            margin: 0;
            color: #6b7280;
        }

        .card {
            background: #fff;
            border-radius: 10px;
            padding: 25px;
            box-shadow: 0 2px 8px rgba(0,0,0,.06);
        }

        .form-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 18px;
        }

        .full {
            grid-column: 1 / -1;
        }

        .field label {
            display: block;
            font-size: 14px;
            font-weight: bold;
            margin-bottom: 7px;
        }

        .field input,
        .field select {
            width: 100%;
            padding: 11px;
            border: 1px solid #d1d5db;
            border-radius: 6px;
            background: #fff;
            font-size: 14px;
        }

        .field small {
            display: block;
            margin-top: 5px;
            color: #6b7280;
            font-size: 12px;
        }

        .error {
            background: #fee2e2;
            color: #991b1b;
            padding: 12px 15px;
            border-radius: 7px;
            margin-bottom: 20px;
        }

        .actions {
            display: flex;
            justify-content: flex-end;
            gap: 10px;
            margin-top: 25px;
        }

        .btn {
            display: inline-block;
            border: none;
            border-radius: 7px;
            padding: 11px 18px;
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

        @media (max-width: 650px) {

            .form-grid {
                grid-template-columns: 1fr;
            }

            .full {
                grid-column: auto;
            }

            .actions {
                flex-direction: column;
            }

            .actions .btn {
                text-align: center;
            }

        }

    </style>

</head>

<body>

<div class="page">


    <!-- =========================
         BACK TO DASHBOARD
    ========================== -->

    <a
        href="../dashboard/index.php"
        class="dashboard-btn"
    >
        ← Back to Dashboard
    </a>


    <div class="header">

        <h1>Add User</h1>

        <p>
            Create a new administrator or cashier account.
        </p>

    </div>


    <?php if ($error !== ""): ?>

        <div class="error">

            <?= htmlspecialchars($error) ?>

        </div>

    <?php endif; ?>


    <div class="card">

        <form method="POST">

            <div class="form-grid">

                <div class="field full">

                    <label for="full_name">
                        Full Name
                    </label>

                    <input
                        type="text"
                        id="full_name"
                        name="full_name"
                        required
                        value="<?= htmlspecialchars($_POST["full_name"] ?? "") ?>"
                    >

                </div>


                <div class="field">

                    <label for="username">
                        Username
                    </label>

                    <input
                        type="text"
                        id="username"
                        name="username"
                        required
                        maxlength="50"
                        value="<?= htmlspecialchars($_POST["username"] ?? "") ?>"
                    >

                    <small>
                        3-50 characters. Letters, numbers, dot, underscore and hyphen.
                    </small>

                </div>


                <div class="field">

                    <label for="email">
                        Email
                    </label>

                    <input
                        type="email"
                        id="email"
                        name="email"
                        value="<?= htmlspecialchars($_POST["email"] ?? "") ?>"
                    >

                </div>


                <div class="field">

                    <label for="role">
                        Role
                    </label>

                    <select
                        name="role"
                        id="role"
                    >

                        <option
                            value="cashier"
                            <?= ($_POST["role"] ?? "cashier") === "cashier"
                                ? "selected"
                                : ""
                            ?>
                        >
                            Cashier
                        </option>

                        <option
                            value="admin"
                            <?= ($_POST["role"] ?? "") === "admin"
                                ? "selected"
                                : ""
                            ?>
                        >
                            Admin
                        </option>

                    </select>

                </div>


                <div class="field">

                    <label for="status">
                        Status
                    </label>

                    <select
                        name="status"
                        id="status"
                    >

                        <option
                            value="active"
                            <?= ($_POST["status"] ?? "active") === "active"
                                ? "selected"
                                : ""
                            ?>
                        >
                            Active
                        </option>

                        <option
                            value="inactive"
                            <?= ($_POST["status"] ?? "") === "inactive"
                                ? "selected"
                                : ""
                            ?>
                        >
                            Inactive
                        </option>

                    </select>

                </div>


                <div class="field">

                    <label for="password">
                        Password
                    </label>

                    <input
                        type="password"
                        id="password"
                        name="password"
                        required
                        minlength="8"
                    >

                    <small>
                        Minimum 8 characters.
                    </small>

                </div>


                <div class="field">

                    <label for="confirm_password">
                        Confirm Password
                    </label>

                    <input
                        type="password"
                        id="confirm_password"
                        name="confirm_password"
                        required
                        minlength="8"
                    >

                </div>

            </div>


            <div class="actions">

                <a
                    href="index.php"
                    class="btn btn-secondary"
                >
                    Cancel
                </a>


                <button
                    type="submit"
                    class="btn btn-primary"
                >
                    Create User
                    
                </button>

            </div>

        </form>

    </div>

</div>

</body>

</html>