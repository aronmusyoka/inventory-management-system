<?php


require_once "../auth/check_auth.php";
require_once "../config/database.php";

$userId = (int)($_SESSION["user_id"] ?? 0);
$role   = $_SESSION["role"] ?? "";

if (!in_array($role, ["admin", "cashier"], true)) {
    die("Access denied.");
}

$error = "";
$session = null;

/*
|--------------------------------------------------------------------------
| Get current open session
|--------------------------------------------------------------------------
*/
$stmt = $pdo->prepare("
    SELECT
        ps.*,
        u.full_name AS cashier_name
    FROM pos_sessions ps
    INNER JOIN users u ON u.id = ps.cashier_id
    WHERE ps.cashier_id = ?
      AND ps.status = 'OPEN'
    LIMIT 1
");

$stmt->execute([$userId]);

$session = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$session) {
    header("Location: index.php");
    exit;
}

/*
|--------------------------------------------------------------------------
| Calculate current cash position
|--------------------------------------------------------------------------
*/
$cashSalesStmt = $pdo->prepare("
    SELECT COALESCE(SUM(sp.amount), 0)
    FROM sale_payments sp
    INNER JOIN sales s ON s.id = sp.sale_id
    WHERE s.cashier_id = ?
      AND sp.payment_method = 'CASH'
      AND s.sale_status = 'COMPLETED'
      AND sp.payment_date >= ?
");

$cashSalesStmt->execute([
    $userId,
    $session["opened_at"]
]);

$cashSales = (float)$cashSalesStmt->fetchColumn();


/*
|--------------------------------------------------------------------------
| Cash In / Cash Out
|--------------------------------------------------------------------------
*/
$cashMovementStmt = $pdo->prepare("
    SELECT
        COALESCE(SUM(
            CASE
                WHEN movement_type = 'CASH_IN'
                THEN amount
                ELSE 0
            END
        ), 0) AS cash_in,

        COALESCE(SUM(
            CASE
                WHEN movement_type = 'CASH_OUT'
                THEN amount
                ELSE 0
            END
        ), 0) AS cash_out

    FROM pos_cash_movements

    WHERE session_id = ?
");

$cashMovementStmt->execute([
    $session["id"]
]);

$cashMovements = $cashMovementStmt->fetch(PDO::FETCH_ASSOC);

$cashIn  = (float)($cashMovements["cash_in"] ?? 0);
$cashOut = (float)($cashMovements["cash_out"] ?? 0);


/*
|--------------------------------------------------------------------------
| Expected cash
|--------------------------------------------------------------------------
*/
$openingCash = (float)$session["opening_cash"];

$expectedCash = $openingCash
              + $cashSales
              + $cashIn
              - $cashOut;


/*
|--------------------------------------------------------------------------
| Process closing
|--------------------------------------------------------------------------
*/
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $actualCash = (float)($_POST["actual_cash"] ?? 0);
    $closingNotes = trim($_POST["closing_notes"] ?? "");

    if ($actualCash < 0) {

        $error = "Actual cash cannot be negative.";

    } else {

        try {

            $pdo->beginTransaction();

            /*
            | Lock session
            */
            $lockStmt = $pdo->prepare("
                SELECT *
                FROM pos_sessions
                WHERE id = ?
                  AND status = 'OPEN'
                FOR UPDATE
            ");

            $lockStmt->execute([
                $session["id"]
            ]);

            $lockedSession = $lockStmt->fetch(PDO::FETCH_ASSOC);

            if (!$lockedSession) {

                throw new Exception(
                    "This POS session has already been closed."
                );
            }

            /*
            | Recalculate cash values while transaction is locked
            */
            $cashSalesStmt = $pdo->prepare("
                SELECT COALESCE(SUM(sp.amount), 0)
                FROM sale_payments sp
                INNER JOIN sales s ON s.id = sp.sale_id
                WHERE s.cashier_id = ?
                  AND sp.payment_method = 'CASH'
                  AND s.sale_status = 'COMPLETED'
                  AND sp.payment_date >= ?
            ");

            $cashSalesStmt->execute([
                $userId,
                $lockedSession["opened_at"]
            ]);

            $cashSales = (float)$cashSalesStmt->fetchColumn();


            $cashMovementStmt = $pdo->prepare("
                SELECT
                    COALESCE(SUM(
                        CASE
                            WHEN movement_type = 'CASH_IN'
                            THEN amount
                            ELSE 0
                        END
                    ), 0) AS cash_in,

                    COALESCE(SUM(
                        CASE
                            WHEN movement_type = 'CASH_OUT'
                            THEN amount
                            ELSE 0
                        END
                    ), 0) AS cash_out

                FROM pos_cash_movements

                WHERE session_id = ?
            ");

            $cashMovementStmt->execute([
                $lockedSession["id"]
            ]);

            $cashMovements = $cashMovementStmt->fetch(PDO::FETCH_ASSOC);

            $cashIn  = (float)($cashMovements["cash_in"] ?? 0);
            $cashOut = (float)($cashMovements["cash_out"] ?? 0);

            $openingCash = (float)$lockedSession["opening_cash"];

            $expectedCash =
                $openingCash
                + $cashSales
                + $cashIn
                - $cashOut;

            /*
            | Variance
            */
            $variance = $actualCash - $expectedCash;

            /*
            | Close session
            */
            $update = $pdo->prepare("
                UPDATE pos_sessions
                SET
                    closed_at = NOW(),
                    expected_cash = ?,
                    actual_cash = ?,
                    cash_sales = ?,
                    cash_in = ?,
                    cash_out = ?,
                    variance = ?,
                    closing_notes = ?,
                    closed_by = ?,
                    status = 'CLOSED'
                WHERE id = ?
                  AND status = 'OPEN'
            ");

            $update->execute([
                $expectedCash,
                $actualCash,
                $cashSales,
                $cashIn,
                $cashOut,
                $variance,
                $closingNotes !== "" ? $closingNotes : null,
                $userId,
                $lockedSession["id"]
            ]);

            if ($update->rowCount() !== 1) {
                throw new Exception(
                    "Unable to close the POS session."
                );
            }

            $pdo->commit();

            /*
            | Go back to POS
            */
            header("Location: index.php");
            exit;

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $error = "Unable to close till: " . $e->getMessage();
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

    <title>Close Till | Inventory Management System</title>

    <link
        rel="stylesheet"
        href="pos.css"
    >

    <style>

        .close-session-wrapper {
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 30px;
        }

        .close-session-card {
            width: 100%;
            max-width: 650px;
            background: #fff;
            border-radius: 14px;
            padding: 30px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.10);
        }

        .close-session-card h1 {
            margin-top: 0;
            margin-bottom: 8px;
        }

        .session-info {
            margin-bottom: 25px;
            color: #666;
        }

        .summary {
            border: 1px solid #ddd;
            border-radius: 10px;
            overflow: hidden;
            margin-bottom: 25px;
        }

        .summary-row {
            display: flex;
            justify-content: space-between;
            padding: 13px 16px;
            border-bottom: 1px solid #eee;
        }

        .summary-row:last-child {
            border-bottom: none;
        }

        .summary-row.total {
            font-weight: bold;
            font-size: 18px;
        }

        .form-group {
            margin-bottom: 20px;
        }

        .form-group label {
            display: block;
            margin-bottom: 8px;
            font-weight: 600;
        }

        .form-group input,
        .form-group textarea {
            width: 100%;
            box-sizing: border-box;
            padding: 13px;
            border: 1px solid #ccc;
            border-radius: 8px;
            font-size: 16px;
        }

        .form-group textarea {
            min-height: 100px;
            resize: vertical;
        }

        .variance-info {
            padding: 14px;
            border-radius: 8px;
            background: #f5f5f5;
            margin-bottom: 20px;
        }

        .btn-close {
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

<div class="close-session-wrapper">

    <div class="close-session-card">

        <h1>Close Till</h1>

        <div class="session-info">

            Cashier:
            <strong>
                <?= htmlspecialchars($session["cashier_name"]) ?>
            </strong>

            <br>

            Session:
            <strong>
                <?= htmlspecialchars($session["session_number"]) ?>
            </strong>

        </div>

        <?php if ($error): ?>

            <div class="error-message">
                <?= htmlspecialchars($error) ?>
            </div>

        <?php endif; ?>


        <div class="summary">

            <div class="summary-row">
                <span>Opening Cash</span>

                <strong>
                    KSh <?= number_format($openingCash, 2) ?>
                </strong>
            </div>

            <div class="summary-row">
                <span>Cash Sales</span>

                <strong>
                    KSh <?= number_format($cashSales, 2) ?>
                </strong>
            </div>

            <div class="summary-row">
                <span>Cash In</span>

                <strong>
                    KSh <?= number_format($cashIn, 2) ?>
                </strong>
            </div>

            <div class="summary-row">
                <span>Cash Out</span>

                <strong>
                    KSh <?= number_format($cashOut, 2) ?>
                </strong>
            </div>

            <div class="summary-row total">
                <span>Expected Cash</span>

                <strong>
                    KSh <?= number_format($expectedCash, 2) ?>
                </strong>
            </div>

        </div>


        <form method="POST">

            <div class="form-group">

                <label for="actual_cash">
                    Actual Cash Counted
                </label>

                <input
                    type="number"
                    id="actual_cash"
                    name="actual_cash"
                    min="0"
                    step="0.01"
                    value=""
                    placeholder="Enter cash counted"
                    required
                >

            </div>


            <div class="variance-info">

                <strong>Variance:</strong>

                <span id="varianceDisplay">
                    KSh 0.00
                </span>

            </div>


            <div class="form-group">

                <label for="closing_notes">
                    Closing Notes
                </label>

                <textarea
                    id="closing_notes"
                    name="closing_notes"
                    placeholder="Enter any closing notes..."
                ></textarea>

            </div>


            <button
                type="submit"
                class="btn-close"
                onclick="return confirm('Are you sure you want to close this till?');"
            >
                Close Till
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


<script>

const actualCashInput =
    document.getElementById("actual_cash");

const varianceDisplay =
    document.getElementById("varianceDisplay");

const expectedCash =
    <?= json_encode(round($expectedCash, 2)) ?>;


function calculateVariance() {

    const actual =
        parseFloat(actualCashInput.value) || 0;

    const variance =
        actual - expectedCash;

    varianceDisplay.textContent =
        "KSh " + variance.toFixed(2);
}


actualCashInput.addEventListener(
    "input",
    calculateVariance
);

</script>

</body>
</html>