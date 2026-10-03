<?php
session_start();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Login | Inventory Management System</title>

    <link rel="stylesheet" href="../css/login.css">
</head>

<body>

    <div class="login-container">

        <div class="login-card">

            <div class="logo">
                📦
            </div>

            <h1>Inventory Management System</h1>

            <p class="subtitle">Sign in to your account</p>

            <form action="authenticate.php" method="POST">

                <div class="form-group">
                    <label for="username">Username</label>

                    <input
                        type="text"
                        id="username"
                        name="username"
                        placeholder="Enter your username"
                        required
                        autocomplete="username"
                    >
                </div>

                <div class="form-group">
                    <label for="password">Password</label>

                    <div class="password-wrapper">

                        <input
                            type="password"
                            id="password"
                            name="password"
                            placeholder="Enter your password"
                            required
                            autocomplete="current-password"
                        >

                        <button
                            type="button"
                            id="togglePassword"
                            class="toggle-password"
                        >
                            👁
                        </button>

                    </div>
                </div>

                <button type="submit" class="login-button">
                    LOGIN
                </button>

            </form>

            <div class="login-footer">
                <p>Inventory Management System</p>
                <p>© 2026 All Rights Reserved</p>
            </div>

        </div>

    </div>

    <script src="../js/login.js"></script>

</body>
</html>