<?php
//declare(strict_types=1);

require_once "../auth/check_auth.php";
require_once "../config/database.php";

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$role = $_SESSION["role"] ?? "";
if ($role !== "admin") {
    http_response_code(403);
    exit("Access denied. Admin only.");
}

if (!isset($pdo) || !($pdo instanceof PDO)) {
    http_response_code(500);
    exit("Database connection is unavailable.");
}

function h($value): string
{
    return htmlspecialchars((string)($value ?? ""), ENT_QUOTES, "UTF-8");
}

function maskPhone($phone): string
{
    $phone = preg_replace('/\D+/', '', (string)$phone);
    if (strlen($phone) < 7) {
        return $phone;
    }
    return substr($phone, 0, 4) . "****" . substr($phone, -2);
}

$filter = strtoupper(trim((string)($_GET["status"] ?? "ALL")));
$allowedFilters = ["ALL", "PENDING", "SUCCESS", "FAILED", "CANCELLED"];
if (!in_array($filter, $allowedFilters, true)) {
    $filter = "ALL";
}

try {
    $sql = "
        SELECT
            id,
            sale_id,
            cashier_id,
            session_id,
            checkout_request_id,
            phone_number,
            amount,
            mpesa_receipt_number,
            result_code,
            result_description,
            status,
            callback_received_at,
            created_at,
            updated_at
        FROM mpesa_transactions
    ";

    $params = [];
    if ($filter !== "ALL") {
        $sql .= " WHERE status = :status";
        $params[":status"] = $filter;
    }

    $sql .= " ORDER BY id DESC LIMIT 250";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $transactions = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log("[MPESA TRANSACTIONS PAGE] " . $e->getMessage());
    http_response_code(500);
    exit("Unable to load M-Pesa transactions. Check the PHP error log.");
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>M-Pesa Transactions | Inventory System</title>
    <link rel="stylesheet" href="pos.css">
    <style>
        .mpesa-page { max-width: 1500px; margin: 24px auto; padding: 0 16px 30px; }
        .mpesa-top { display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:18px; }
        .mpesa-top h1 { margin:0 0 6px; }
        .mpesa-actions { display:flex; gap:8px; flex-wrap:wrap; align-items:center; }
        .mpesa-filter { padding:9px 12px; border:1px solid #ccc; border-radius:5px; }
        .mpesa-table-wrap { overflow-x:auto; background:#fff; border:1px solid #ddd; border-radius:8px; }
        .mpesa-table { width:100%; border-collapse:collapse; min-width:1100px; }
        .mpesa-table th,.mpesa-table td { padding:11px 10px; border-bottom:1px solid #e5e7eb; text-align:left; font-size:13px; vertical-align:middle; }
        .mpesa-table th { background:#f3f6f9; white-space:nowrap; }
        .status-pill { display:inline-block; padding:4px 8px; border-radius:20px; font-weight:700; font-size:11px; }
        .status-PENDING { background:#fff3cd; color:#856404; }
        .status-SUCCESS { background:#d1e7dd; color:#0f5132; }
        .status-FAILED { background:#f8d7da; color:#842029; }
        .status-CANCELLED { background:#e2e3e5; color:#41464b; }
        .check-status { border:0; border-radius:5px; padding:8px 10px; background:#1769aa; color:#fff; cursor:pointer; font-weight:700; }
        .check-status:disabled { opacity:.55; cursor:not-allowed; }
        .query-message { margin:16px 0; padding:12px; border-radius:6px; background:#eef4ff; white-space:pre-wrap; line-height:1.5; }
        .query-message.error { background:#fce8e6; color:#8a1c13; }
        .query-message.success { background:#e7f5ec; color:#14532d; }
        .empty-row { padding:24px !important; text-align:center !important; color:#666; }
        .small-muted { color:#666; font-size:12px; }
        @media(max-width:600px) { .mpesa-page { padding:0 8px 20px; } }
    </style>
</head>
<body>
<div class="mpesa-page">
    <div class="mpesa-top">
        <div>
            <h1>M-Pesa Transactions</h1>
            <p class="small-muted">Showing up to 250 most recent records. Status checks do not initiate a payment.</p>
        </div>
        <div class="mpesa-actions">
            <form method="get">
                <select class="mpesa-filter" name="status" aria-label="Filter transactions by status" onchange="this.form.submit()">
                    <?php foreach ($allowedFilters as $option): ?>
                        <option value="<?= h($option) ?>" <?= $filter === $option ? "selected" : "" ?>>
                            <?= h($option === "ALL" ? "All statuses" : $option) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>
            <a class="btn btn-primary" href="mpesa_transactions.php">Refresh</a>
            <a class="btn btn-dark" href="index.php">← Back to POS</a>
        </div>
    </div>

    <div id="queryMessage" class="query-message" role="status" aria-live="polite" hidden></div>

    <div class="mpesa-table-wrap">
        <table class="mpesa-table">
            <thead>
                <tr>
                    <th>Transaction ID</th>
                    <th>Sale ID</th>
                    <th>Amount</th>
                    <th>Phone</th>
                    <th>M-Pesa Receipt</th>
                    <th>Result</th>
                    <th>Status</th>
                    <th>Created</th>
                    <th>Callback received</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$transactions): ?>
                <tr><td colspan="10" class="empty-row">No M-Pesa transactions found.</td></tr>
            <?php else: ?>
                <?php foreach ($transactions as $transaction): ?>
                    <?php $status = strtoupper((string)$transaction["status"]); ?>
                    <tr>
                        <td><?= (int)$transaction["id"] ?></td>
                        <td><?= (int)$transaction["sale_id"] ?></td>
                        <td>KSh <?= number_format((float)$transaction["amount"], 2) ?></td>
                        <td><?= h(maskPhone($transaction["phone_number"])) ?></td>
                        <td><?= h($transaction["mpesa_receipt_number"] ?: "—") ?></td>
                        <td>
                            <?= h($transaction["result_code"] === null ? "—" : $transaction["result_code"]) ?>
                            <?php if (!empty($transaction["result_description"])): ?>
                                <div class="small-muted"><?= h($transaction["result_description"]) ?></div>
                            <?php endif; ?>
                        </td>
                        <td><span class="status-pill status-<?= h($status) ?>"><?= h($status) ?></span></td>
                        <td><?= h($transaction["created_at"]) ?></td>
                        <td><?= h($transaction["callback_received_at"] ?: "—") ?></td>
                        <td>
                            <?php if ($status === "PENDING"): ?>
                                <button type="button" class="check-status" data-transaction-id="<?= (int)$transaction["id"] ?>">Check Status</button>
                            <?php else: ?>
                                <span class="small-muted">No action</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
"use strict";

const messageBox = document.getElementById("queryMessage");

function showMessage(message, type) {
    messageBox.hidden = false;
    messageBox.className = "query-message" + (type ? " " + type : "");
    messageBox.textContent = message;
}

document.querySelectorAll(".check-status").forEach(function(button) {
    button.addEventListener("click", async function() {
        const transactionId = Number(button.dataset.transactionId);

        if (!Number.isInteger(transactionId) || transactionId <= 0) {
            showMessage("Invalid transaction ID.", "error");
            return;
        }

        button.disabled = true;
        const originalText = button.textContent;
        button.textContent = "Checking...";
        showMessage("Checking transaction " + transactionId + " with Safaricom. Please wait.", "");

        try {
            const response = await fetch("mpesa_stk_query.php", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "Accept": "application/json"
                },
                body: JSON.stringify({ transaction_id: transactionId })
            });

            let data;
            try {
                data = await response.json();
            } catch (error) {
                throw new Error("The status endpoint did not return valid JSON.");
            }

            if (!response.ok || !data.success) {
                throw new Error(data.message || "Unable to check this transaction.");
            }

            const result = data.daraja_response || {};
            const code = result.ResultCode === undefined || result.ResultCode === null
                ? ""
                : String(result.ResultCode);
            const description = result.ResultDesc ||
                result.ResponseDescription ||
                data.message ||
                "No final result returned.";

            if (code === "0") {
                showMessage(
                    "Transaction " + transactionId + ": Safaricom reports successful processing. " +
                    "Your POS is still waiting for the payment callback to confirm and record the payment. " +
                    "This query has NOT changed the database payment status. " + description,
                    "success"
                );
            } else if (code !== "") {
                showMessage(
                    "Transaction " + transactionId + ": Safaricom result code " + code +
                    ". " + description + " Current database status: " +
                    (data.previous_status || "unknown") +
                    ". This query has NOT changed the database payment status.",
                    "error"
                );
            } else {
                showMessage(
                    "Transaction " + transactionId + ": no final Safaricom result is available yet. " +
                    description + " Current database status: " +
                    (data.previous_status || "unknown") + ".",
                    ""
                );
            }
        } catch (error) {
            showMessage(error.message || "Could not check the transaction status.", "error");
        } finally {
            button.disabled = false;
            button.textContent = originalText;
        }
    });
});
</script>
</body>
</html>
