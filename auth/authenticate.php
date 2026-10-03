<?php

session_start();

require_once "../config/database.php";

// Only allow POST requests
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Location: login.php");
    exit;
}

// Get submitted data
$username = trim($_POST["username"] ?? "");
$password = $_POST["password"] ?? "";

// Validate input
if ($username === "" || $password === "") {
    header("Location: login.php?error=empty");
    exit;
}

// Find the user
$sql = "SELECT id, username, password, full_name, role, status
        FROM users
        WHERE username = :username
        LIMIT 1";

$stmt = $pdo->prepare($sql);
$stmt->execute([
    ":username" => $username
]);

$user = $stmt->fetch();

// Check username and password
if (!$user || !password_verify($password, $user["password"])) {
    header("Location: login.php?error=invalid");
    exit;
}

// Check account status
if ($user["status"] !== "active") {
    header("Location: login.php?error=inactive");
    exit;
}

// Regenerate session ID after successful login
session_regenerate_id(true);

// Store user information in the session
$_SESSION["user_id"] = $user["id"];
$_SESSION["username"] = $user["username"];
$_SESSION["full_name"] = $user["full_name"];
$_SESSION["role"] = $user["role"];
$_SESSION["logged_in"] = true;

// Update last login time
$update = $pdo->prepare(
    "UPDATE users SET last_login = NOW() WHERE id = :id"
);

$update->execute([
    ":id" => $user["id"]
]);

// Send user to dashboard
header("Location: ../dashboard/index.php");
exit;