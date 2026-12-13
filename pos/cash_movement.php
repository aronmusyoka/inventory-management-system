
<?php
require_once "../auth/check_auth.php";
require_once "../config/database.php";

$role = $_SESSION["role"] ?? "";

if (!in_array($role, ["admin", "cashier"], true)) {
    http_response_code(403);
    exit("Access denied.");
}

$userId = (int)($_SESSION["user_id"] ?? 0);
$userName = $_SESSION["full_name"] ?? $_SESSION["username"] ?? "User";

$message = "";
$error = "";

function h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

try {
    $stmt = $pdo->prepare("
        SELECT id, session_number, opening_cash, expected_cash,
               cash_in, cash_out, status
        FROM pos_sessions
        WHERE cashier_id = :cashier_id AND status = 'OPEN'
        ORDER BY id DESC
        LIMIT 1
    ");
    $stmt->execute([":cashier_id" => $userId]);
    $openSession = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    exit("Unable to load till session.");
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $type = strtoupper(trim($_POST["movement_type"] ?? ""));
    $amount = filter_var($_POST["amount"] ?? null, FILTER_VALIDATE_FLOAT);
    $reason = trim($_POST["reason"] ?? "");
    $reference = trim($_POST["reference_no"] ?? "");
    $notes = trim($_POST["notes"] ?? "");

    if (!$openSession) {
        $error = "You must open a till session before recording cash movements.";
    } elseif (!in_array($type, ["CASH_IN", "CASH_OUT"], true)) {
        $error = "Select Cash In or Cash Out.";
    } elseif ($amount === false || $amount <= 0) {
        $error = "Enter a valid amount greater than zero.";
    } elseif ($reason === "") {
        $error = "Please enter a reason.";
    } else {
        try {
            $pdo->beginTransaction();

            // Lock and recheck the till session.
            $lock = $pdo->prepare("
                SELECT id, status
                FROM pos_sessions
                WHERE id = :id AND cashier_id = :cashier_id
                FOR UPDATE
            ");
            $lock->execute([
                ":id" => $openSession["id"],
                ":cashier_id" => $userId
            ]);
            $session = $lock->fetch(PDO::FETCH_ASSOC);

            if (!$session || $session["status"] !== "OPEN") {
                throw new RuntimeException("Your till session is no longer open.");
            }

            if ($type === "CASH_OUT") {
                $cashCheck = $pdo->prepare("
                    SELECT expected_cash
                    FROM pos_sessions
                    WHERE id = :id
                ");
                $cashCheck->execute([":id" => $session["id"]]);
                $expectedCash = (float)$cashCheck->fetchColumn();

                if ((float)$amount > $expectedCash) {
                    throw new RuntimeException(
                        "Cash Out exceeds the current expected cash in the till."
                    );
                }
            }

            $movementNumber = "CM-" . date("YmdHis") . "-" .
                random_int(100, 999);

            $insert = $pdo->prepare("
                INSERT INTO pos_cash_movements
                    (session_id, movement_number, movement_type,
                     amount, reason, performed_by, notes)
                VALUES
                    (:session_id, :movement_number, :movement_type,
                     :amount, :reason, :performed_by, :notes)
            ");

            $insert->execute([
                ":session_id" => $session["id"],
                ":movement_number" => $movementNumber,
                ":movement_type" => $type,
                ":amount" => $amount,
                ":reason" => $reason,
                ":performed_by" => $userId,
                ":notes" => $notes !== "" ? $notes : null
            ]);

            if ($type === "CASH_IN") {
                $update = $pdo->prepare("
                    UPDATE pos_sessions
                    SET cash_in = cash_in + :amount,
                        expected_cash = expected_cash + :amount
                    WHERE id = :id AND status = 'OPEN'
                ");
            } else {
                $update = $pdo->prepare("
                    UPDATE pos_sessions
                    SET cash_out = cash_out + :amount,
                        expected_cash = expected_cash - :amount
                    WHERE id = :id AND status = 'OPEN'
                ");
            }

            $update->execute([
                ":amount" => $amount,
                ":id" => $session["id"]
            ]);

            $pdo->commit();

            header("Location: cash_movement.php?success=1");
            exit;

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $e instanceof RuntimeException
                ? $e->getMessage()
                : "Unable to record the cash movement. Please check the database structure.";
        }
    }
}

if (isset($_GET["success"])) {
    $message = "Cash movement recorded successfully.";
}

$movements = [];

if ($openSession) {
    $history = $pdo->prepare("
        SELECT movement_number, movement_type, amount,
               reason, performed_by, movement_date, notes
        FROM pos_cash_movements
        WHERE session_id = :session_id
        ORDER BY id DESC
        LIMIT 50
    ");
    $history->execute([":session_id" => $openSession["id"]]);
    $movements = $history->fetchAll(PDO::FETCH_ASSOC);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cash In / Cash Out</title>
    <style>
        body {
            font-family: Arial, sans-serif;
            background: #f4f6f9;
            margin: 0;
            padding: 24px;
            color: #263445;
        }
        .container { max-width: 1100px; margin: auto; }
        .panel {
            background: #fff;
            padding: 22px;
            margin-bottom: 20px;
            border-radius: 10px;
            box-shadow: 0 2px 8px #0000000d;
        }
        h1, h2 { margin-top: 0; }
        .grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(230px, 1fr));
            gap: 16px;
        }
        label {
            display: block;
            font-weight: bold;
            margin: 12px 0 6px;
        }
        input, select, textarea {
            box-sizing: border-box;
            width: 100%;
            padding: 11px;
            border: 1px solid #ccd3dc;
            border-radius: 6px;
        }
        textarea { min-height: 75px; }
        button, .btn {
            display: inline-block;
            border: 0;
            border-radius: 6px;
            padding: 11px 16px;
            background: #1769d2;
            color: white;
            cursor: pointer;
            text-decoration: none;
        }
        .cash-in { background: #198754; }
        .cash-out { background: #c0392b; }
        .success {
            background: #d9f5e5;
            padding: 12px;
            border-radius: 6px;
            margin-bottom: 14px;
        }
        .error {
            background: #ffe1e1;
            padding: 12px;
            border-radius: 6px;
            margin-bottom: 14px;
        }
        .muted { color: #657386; }
        .table-wrap { overflow-x: auto; }
        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 700px;
        }
        th, td {
            padding: 11px;
            border-bottom: 1px solid #e6e9ee;
            text-align: left;
        }
        th { background: #f5f7fa; }
        @media(max-width: 600px) {
            body { padding: 12px; }
            .panel { padding: 15px; }
        }
    </style>
</head>
<body>
<div class="container">
    <div class="panel">
        <h1>Cash In / Cash Out</h1>
        <p class="muted">
            Cashier: <?= h($userName) ?>
        </p>

        <?php if ($message): ?>
            <div class="success"><?= h($message) ?></div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="error"><?= h($error) ?></div>
        <?php endif; ?>

        <?php if (!$openSession): ?>
            <div class="error">
                No open till session was found for your account.
                Open your till first, then return here.
            </div>
        <?php else: ?>
            <p>
                <strong>Till:</strong>
                <?= h($openSession["session_number"]) ?>
                &nbsp; | &nbsp;
                <strong>Expected cash:</strong>
                KSh <?= number_format((float)$openSession["expected_cash"], 2) ?>
            </p>

            <form method="post">
                <div class="grid">
                    <div>
                        <label for="movement_type">Transaction type</label>
                        <select id="movement_type" name="movement_type" required>
                            <option value="CASH_IN">Cash In</option>
                            <option value="CASH_OUT">Cash Out</option>
                        </select>
                    </div>
                    <div>
                        <label for="amount">Amount (KSh)</label>
                        <input id="amount" name="amount"
                               type="number" min="0.01" step="0.01"
                               required>
                    </div>
                </div>

                <label for="reason">Reason</label>
                <input id="reason" name="reason" maxlength="255"
                       placeholder="e.g. Petty cash or change float" required>

                <label for="reference_no">Reference number (optional)</label>
                <input id="reference_no" name="reference_no" maxlength="50">

                <label for="notes">Notes (optional)</label>
                <textarea id="notes" name="notes" maxlength="255"></textarea>

                <p>
                    <button type="submit" class="cash-in"
                            id="submitButton">Record Cash In</button>
                    <a class="btn" href="index.php">Back to POS</a>
                </p>
            </form>
        <?php endif; ?>
    </div>

    <div class="panel">
        <h2>Cash Movement History</h2>

        <?php if (!$movements): ?>
            <p class="muted">No cash movements recorded for this open session.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <thead>
                    <tr>
                        <th>Date</th>
                        <th>Movement No.</th>
                        <th>Type</th>
                        <th>Amount</th>
                        <th>Reason</th>
                        <th>User ID</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($movements as $movement): ?>
                        <tr>
                            <td><?= h($movement["movement_date"]) ?></td>
                            <td><?= h($movement["movement_number"]) ?></td>
                            <td><?= h($movement["movement_type"]) ?></td>
                            <td>KSh <?= number_format((float)$movement["amount"], 2) ?></td>
                            <td><?= h($movement["reason"]) ?></td>
                            <td><?= h($movement["performed_by"]) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<script>
const movementType = document.getElementById("movement_type");
const submitButton = document.getElementById("submitButton");

if (movementType && submitButton) {
    function updateButton() {
        const cashIn = movementType.value === "CASH_IN";
        submitButton.textContent = cashIn
            ? "Record Cash In"
            : "Record Cash Out";
        submitButton.className = cashIn ? "cash-in" : "cash-out";
    }

    movementType.addEventListener("change", updateButton);
    updateButton();
}
</script>
</body>
</html>