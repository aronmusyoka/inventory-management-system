<?php


require_once "../auth/check_auth.php";
require_once "../config/database.php";

$userId = (int)($_SESSION["user_id"] ?? 0);
$role   = $_SESSION["role"] ?? "";

if (!in_array($role, ["admin", "cashier"], true)) {
    die("Access denied.");
}

$error = "";
$success = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $openingCash = (float)($_POST["opening_cash"] ?? 0);
    $openingCash = round($openingCash, 2);

    if ($openingCash < 0) {
        $error = "Opening cash cannot be negative.";
    } else {

        try {
            $pdo->beginTransaction();

            // Check whether this cashier already has an open session
            $check = $pdo->prepare("
                SELECT id, session_number
                FROM pos_sessions
                WHERE cashier_id = ?
                  AND status = 'OPEN'
                LIMIT 1
                FOR UPDATE
            ");
            $check->execute([$userId]);
            $existing = $check->fetch(PDO::FETCH_ASSOC);

            if ($existing) {
                $pdo->rollBack();

                header("Location: index.php");
                exit;
            }

            // Generate unique session number
            $sessionNumber = "POS-" . date("Ymd-His") . "-" . $userId;

            $insert = $pdo->prepare("
                INSERT INTO pos_sessions (
                    cashier_id,
                    session_number,
                    opened_at,
                    opening_cash,
                    expected_cash,
                    actual_cash,
                    cash_sales,
                    cash_in,
                    cash_out,
                    variance,
                    status
                )
                VALUES (
                    ?,
                    ?,
                    NOW(),
                    ?,
                    ?,
                    0.00,
                    0.00,
                    0.00,
                    0.00,
                    0.00,
                    'OPEN'
                )
            ");

            $insert->execute([
                $userId,
                $sessionNumber,
                $openingCash,
                $openingCash
            ]);

            $pdo->commit();

            header("Location: index.php");
            exit;

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $error = "Unable to open till: " . $e->getMessage();
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Open Till | Inventory Management System</title>

    <link rel="stylesheet" href="pos.css">

    <style>
        .open-session-wrapper {
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 30px;
        }

        .open-session-card {
            width: 100%;
            max-width: 500px;
            background: #fff;
            border-radius: 14px;
            padding: 30px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.10);
        }

        .open-session-card h1 {
            margin-top: 0;
            margin-bottom: 8px;
        }

        .open-session-card p {
            margin-bottom: 25px;
            color: #666;
        }

        .form-group {
            margin-bottom: 20px;
        }

        .form-group label {
            display: block;
            margin-bottom: 8px;
            font-weight: 600;
        }

        .form-group input {
            width: 100%;
            padding: 13px;
            border: 1px solid #ccc;
            border-radius: 8px;
            font-size: 16px;
            box-sizing: border-box;
        }

        .btn-open {
            width: 100%;
            padding: 14px;
            border: none;
            border-radius: 8px;
            font-size: 16px;
            font-weight: 600;
            cursor: pointer;
        }

        .error-message {
            background: #ffe5e5;
            color: #b00020;
            padding: 12px;
            border-radius: 8px;
            margin-bottom: 20px;
        }

        .back-link {
            display: block;
            text-align: center;
            margin-top: 18px;
            text-decoration: none;
        }
    </style>
</head>

<body>

<div class="open-session-wrapper">

    <div class="open-session-card">

        <h1>Open Till</h1>

        <p>
            Enter the amount of cash available in the till before starting sales.
        </p>

        <?php if ($error): ?>
            <div class="error-message">
                <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <form method="POST">

            <div class="form-group">

                <label for="opening_cash">
                    Opening Cash
                </label>

                <input
                    type="number"
                    id="opening_cash"
                    name="opening_cash"
                    min="0"
                    step="0.01"
                    value="0.00"
                    required
                >

            </div>

            <button
                type="submit"
                class="btn-open"
            >
                Open Till
            </button>

        </form>

        <a
            href="index.php"
            class="back-link"
        >
            ← Back to POS
        </a>

    </div>

</div>

</body>
</html>