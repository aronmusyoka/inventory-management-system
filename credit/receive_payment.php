
<?php
require_once "../auth/check_auth.php";
require_once "../config/database.php";

$role = $_SESSION["role"] ?? "";
$userId = (int)($_SESSION["user_id"] ?? 0);

if (!in_array($role, ["admin", "cashier"], true) || $userId <= 0) {
    http_response_code(403);
    exit("Access denied.");
}

$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$allowedMethods = [
    "CASH",
    "MPESA",
    "CARD",
    "BANK_TRANSFER",
    "OTHER"
];

$error = "";
$success = "";
$receipt = null;

function h($value): string
{
    return htmlspecialchars((string)($value ?? ""), ENT_QUOTES, "UTF-8");
}

/*
 * Process a repayment.
 */
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $saleId = filter_var(
        $_POST["sale_id"] ?? null,
        FILTER_VALIDATE_INT
    );

    $amount = filter_var(
        $_POST["amount"] ?? null,
        FILTER_VALIDATE_FLOAT
    );

    $method = strtoupper(trim((string)($_POST["payment_method"] ?? "")));
    $reference = trim((string)($_POST["reference"] ?? ""));
    $notes = trim((string)($_POST["notes"] ?? ""));

    if (!$saleId || $saleId <= 0) {
        $error = "Select a valid credit sale.";
    } elseif (
        $amount === false ||
        !is_finite((float)$amount) ||
        $amount <= 0
    ) {
        $error = "Enter a payment amount greater than zero.";
    } elseif ($amount > 99999999999) {
        $error = "The payment amount is too large.";
    } elseif (!in_array($method, $allowedMethods, true)) {
        $error = "Select a valid payment method.";
    } elseif (strlen($reference) > 100) {
        $error = "The payment reference cannot exceed 100 characters.";
    } elseif (strlen($notes) > 1000) {
        $error = "Notes cannot exceed 1,000 characters.";
    } else {
        $amount = round((float)$amount, 2);

        try {
            $pdo->beginTransaction();

            /*
             * Lock the sale so concurrent repayments cannot
             * overpay the same outstanding balance.
             */
            $saleStmt = $pdo->prepare("
                SELECT
                    id,
                    sale_number,
                    customer_id,
                    cashier_id,
                    total_amount,
                    amount_paid,
                    balance_due,
                    payment_status,
                    sale_status
                FROM sales
                WHERE id = :id
                FOR UPDATE
            ");

            $saleStmt->execute([":id" => $saleId]);
            $sale = $saleStmt->fetch(PDO::FETCH_ASSOC);

            if (
                !$sale ||
                strtoupper((string)$sale["sale_status"]) !== "COMPLETED"
            ) {
                throw new RuntimeException(
                    "The selected sale does not exist or is not completed."
                );
            }

            if (
                $role !== "admin" &&
                (int)$sale["cashier_id"] !== $userId
            ) {
                throw new RuntimeException(
                    "You are not authorized to receive payment for this sale."
                );
            }

            $customerId = (int)($sale["customer_id"] ?? 0);

            if ($customerId <= 0) {
                throw new RuntimeException(
                    "This sale has no registered customer. A customer " .
                    "account is required to record a credit repayment."
                );
            }

            $balanceDue = round((float)$sale["balance_due"], 2);

            if ($balanceDue <= 0) {
                throw new RuntimeException(
                    "This sale has no outstanding balance."
                );
            }

            if ($amount > $balanceDue) {
                throw new RuntimeException(
                    "The payment cannot exceed the remaining balance of KSh " .
                    number_format($balanceDue, 2) . "."
                );
            }

            /*
             * Lock the customer account and check its current balance.
             */
            $customerStmt = $pdo->prepare("
                SELECT id, full_name, customer_type, current_balance
                FROM customers
                WHERE id = :id
                  AND status = 'active'
                FOR UPDATE
            ");

            $customerStmt->execute([":id" => $customerId]);
            $customer = $customerStmt->fetch(PDO::FETCH_ASSOC);

            if (!$customer) {
                throw new RuntimeException(
                    "The customer account is missing or inactive."
                );
            }

            if (
                strtoupper((string)$customer["customer_type"]) !== "CREDIT"
            ) {
                throw new RuntimeException(
                    "The selected customer is not a CREDIT customer."
                );
            }

            if ((float)$customer["current_balance"] + 0.00001 < $amount) {
                throw new RuntimeException(
                    "The payment exceeds the customer's recorded " .
                    "outstanding balance. Reconcile the customer account first."
                );
            }

            /*
             * Calculate the updated sale balances.
             */
            $newAmountPaid = round(
                (float)$sale["amount_paid"] + $amount,
                2
            );

            $newBalanceDue = round($balanceDue - $amount, 2);

            if ($newBalanceDue < 0.01) {
                $newBalanceDue = 0.00;
            }

            $newPaymentStatus = $newBalanceDue <= 0
                ? "PAID"
                : ($newAmountPaid > 0 ? "PARTIALLY_PAID" : "UNPAID");

            /*
             * Record the repayment.
             */
            $paymentNumber = "CP-" . date("YmdHis") . "-" .
                strtoupper(bin2hex(random_bytes(3)));

            $paymentStmt = $pdo->prepare("
                INSERT INTO sale_payments (
                    sale_id,
                    payment_number,
                    payment_date,
                    payment_method,
                    amount,
                    reference,
                    received_by,
                    notes
                ) VALUES (
                    :sale_id,
                    :payment_number,
                    NOW(),
                    :payment_method,
                    :amount,
                    :reference,
                    :received_by,
                    :notes
                )
            ");

            $paymentStmt->execute([
                ":sale_id" => $saleId,
                ":payment_number" => $paymentNumber,
                ":payment_method" => $method,
                ":amount" => $amount,
                ":reference" => $reference !== "" ? $reference : null,
                ":received_by" => $userId,
                ":notes" => trim(
                    "Credit repayment for " . $sale["sale_number"] .
                    ($notes !== "" ? " - " . $notes : "")
                )
            ]);

            /*
             * Update the sale.
             */
            $updateSale = $pdo->prepare("
                UPDATE sales
                SET amount_paid = :amount_paid,
                    balance_due = :balance_due,
                    payment_status = :payment_status
                WHERE id = :id
            ");

            $updateSale->execute([
                ":amount_paid" => $newAmountPaid,
                ":balance_due" => $newBalanceDue,
                ":payment_status" => $newPaymentStatus,
                ":id" => $saleId
            ]);

            /*
             * Reduce the customer's outstanding account balance.
             */
            $updateCustomer = $pdo->prepare("
                UPDATE customers
                SET current_balance = current_balance - :amount
                WHERE id = :id
                  AND current_balance >= :minimum_balance
            ");

            $updateCustomer->execute([
                ":amount" => $amount,
                ":id" => $customerId,
                ":minimum_balance" => $amount
            ]);

            if ($updateCustomer->rowCount() !== 1) {
                throw new RuntimeException(
                    "The customer balance could not be updated. " .
                    "No changes have been saved."
                );
            }

            $pdo->commit();

            $receipt = [
                "payment_number" => $paymentNumber,
                "sale_number" => $sale["sale_number"],
                "customer" => $customer["full_name"],
                "amount" => $amount,
                "method" => $method,
                "previous_balance" => $balanceDue,
                "remaining_balance" => $newBalanceDue,
                "payment_status" => $newPaymentStatus,
                "reference" => $reference
            ];

            $success = "Payment recorded successfully.";

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log("Credit repayment error: " . $e->getMessage());

            $error = $e instanceof RuntimeException
                ? $e->getMessage()
                : "The payment could not be recorded. No changes were saved.";
        }
    }
}

/*
 * Load outstanding sales for the payment form.
 * Cashiers see only their own sales; administrators see all.
 */
$sales = [];
$loadError = "";

try {
    $salesSql = "
        SELECT
            s.id,
            s.sale_number,
            s.sale_date,
            s.total_amount,
            s.amount_paid,
            s.balance_due,
            s.payment_status,
            c.full_name,
            c.customer_code,
            c.phone
        FROM sales s
        INNER JOIN customers c ON c.id = s.customer_id
        WHERE s.sale_status = 'COMPLETED'
          AND s.balance_due > 0
          AND UPPER(s.payment_status) IN ('UNPAID', 'PARTIALLY_PAID')
          AND c.status = 'active'
          AND c.customer_type = 'CREDIT'
    ";

    $salesParams = [];

    if ($role !== "admin") {
        $salesSql .= " AND s.cashier_id = :cashier_id";
        $salesParams[":cashier_id"] = $userId;
    }

    $salesSql .= " ORDER BY s.sale_date DESC, s.id DESC";

    $salesStmt = $pdo->prepare($salesSql);
    $salesStmt->execute($salesParams);
    $sales = $salesStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {
    error_log("Load credit repayment sales error: " . $e->getMessage());
    $loadError = "Unable to load outstanding sales. Please check the database.";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Receive Customer Payment</title>

    <style>
        * { box-sizing: border-box; }

        body {
            margin: 0;
            padding: 24px;
            background: #f4f6f9;
            color: #263238;
            font-family: Arial, sans-serif;
        }

        .container {
            max-width: 1000px;
            margin: auto;
        }

        .header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 22px;
        }

        h1 { margin: 0 0 6px; }

        .muted { color: #607080; }

        .button {
            display: inline-block;
            border: 0;
            border-radius: 5px;
            padding: 11px 15px;
            background: #1769aa;
            color: white;
            text-decoration: none;
            cursor: pointer;
        }

        .button.secondary { background: #546e7a; }

        .panel {
            background: #fff;
            padding: 24px;
            border-radius: 8px;
            box-shadow: 0 2px 7px rgba(0,0,0,.06);
            margin-bottom: 20px;
        }

        label {
            display: block;
            font-weight: bold;
            margin: 15px 0 7px;
        }

        input, select, textarea {
            width: 100%;
            padding: 11px;
            border: 1px solid #ccd3da;
            border-radius: 5px;
            font: inherit;
        }

        textarea {
            resize: vertical;
            min-height: 75px;
        }

        .grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 16px;
        }

        .info {
            margin-top: 20px;
            padding: 16px;
            background: #edf5fb;
            border-radius: 6px;
        }

        .info-row {
            display: flex;
            justify-content: space-between;
            gap: 15px;
            padding: 7px 0;
        }

        .balance {
            font-size: 23px;
            font-weight: bold;
            color: #a12622;
        }

        .alert {
            padding: 13px;
            border-radius: 5px;
            margin-bottom: 16px;
        }

        .alert.error {
            background: #fde8e7;
            color: #a12622;
        }

        .alert.success {
            background: #e1f5e7;
            color: #176b35;
        }

        .receipt {
            border: 1px solid #d8e0e7;
            padding: 18px;
            border-radius: 6px;
            margin-bottom: 20px;
            background: white;
        }

        .receipt h2 { margin-top: 0; }

        @media (max-width: 650px) {
            body { padding: 12px; }
            .panel { padding: 16px; }
            .grid { grid-template-columns: 1fr; }
        }

        @media print {
            body { background: white; padding: 0; }
            .no-print, form, .header { display: none !important; }
            .panel, .receipt { box-shadow: none; }
        }
    </style>
</head>
<body>
<div class="container">

    <div class="header no-print">
        <div>
            <h1>Receive Customer Payment</h1>
            <div class="muted">
                Record a repayment against an existing credit sale.
            </div>
        </div>

        <a class="button secondary" href="index.php">
            Back to Credit Sales
        </a>
    </div>

    <?php if ($error !== ""): ?>
        <div class="alert error"><?= h($error) ?></div>
    <?php endif; ?>

    <?php if ($success !== "" && $receipt): ?>
        <div class="alert success"><?= h($success) ?></div>

        <div class="receipt" id="paymentReceipt">
            <h2>Customer Payment Receipt</h2>

            <div class="info-row">
                <span>Payment Number</span>
                <strong><?= h($receipt["payment_number"]) ?></strong>
            </div>

            <div class="info-row">
                <span>Sale Number</span>
                <strong><?= h($receipt["sale_number"]) ?></strong>
            </div>

            <div class="info-row">
                <span>Customer</span>
                <strong><?= h($receipt["customer"]) ?></strong>
            </div>

            <div class="info-row">
                <span>Payment Method</span>
                <strong><?= h($receipt["method"]) ?></strong>
            </div>

            <div class="info-row">
                <span>Reference</span>
                <strong><?= h($receipt["reference"] ?: "—") ?></strong>
            </div>

            <div class="info-row">
                <span>Previous Sale Balance</span>
                <strong>KSh <?= number_format($receipt["previous_balance"], 2) ?></strong>
            </div>

            <div class="info-row">
                <span>Payment Received</span>
                <strong>KSh <?= number_format($receipt["amount"], 2) ?></strong>
            </div>

            <div class="info-row">
                <span>Remaining Sale Balance</span>
                <strong>KSh <?= number_format($receipt["remaining_balance"], 2) ?></strong>
            </div>

            <div class="info-row">
                <span>Sale Payment Status</span>
                <strong><?= h($receipt["payment_status"]) ?></strong>
            </div>

            <button class="button no-print" onclick="window.print()" type="button">
                Print Receipt
            </button>
        </div>
    <?php endif; ?>

    <?php if ($loadError !== ""): ?>
        <div class="alert error"><?= h($loadError) ?></div>
    <?php else: ?>

        <div class="panel">
            <form method="POST" action="receive_payment.php" id="paymentForm">

                <label for="sale_id">Select Outstanding Credit Sale</label>
                <select name="sale_id" id="sale_id" required>
                    <option value="">-- Select a sale --</option>

                    <?php foreach ($sales as $sale): ?>
                        <option
                            value="<?= (int)$sale["id"] ?>"
                            data-customer="<?= h($sale["full_name"]) ?>"
                            data-phone="<?= h($sale["phone"] ?? "") ?>"
                            data-total="<?= h($sale["total_amount"]) ?>"
                            data-paid="<?= h($sale["amount_paid"]) ?>"
                            data-balance="<?= h($sale["balance_due"]) ?>"
                            <?= (isset($_POST["sale_id"]) &&
                                (int)$_POST["sale_id"] === (int)$sale["id"])
                                ? "selected" : "" ?>
                        >
                            <?= h($sale["sale_number"]) ?>
                            — <?= h($sale["full_name"]) ?>
                            — Balance KSh <?= number_format((float)$sale["balance_due"], 2) ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <div class="info" id="saleInfo" hidden>
                    <div class="info-row">
                        <span>Customer</span>
                        <strong id="customerName">—</strong>
                    </div>

                    <div class="info-row">
                        <span>Phone</span>
                        <strong id="customerPhone">—</strong>
                    </div>

                    <div class="info-row">
                        <span>Sale Total</span>
                        <strong id="saleTotal">KSh 0.00</strong>
                    </div>

                    <div class="info-row">
                        <span>Already Paid</span>
                        <strong id="alreadyPaid">KSh 0.00</strong>
                    </div>

                    <div class="info-row">
                        <span>Outstanding Balance</span>
                        <strong id="outstandingBalance" class="balance">KSh 0.00</strong>
                    </div>
                </div>

                <div class="grid">
                    <div>
                        <label for="amount">Payment Amount (KSh)</label>
                        <input
                            type="number"
                            name="amount"
                            id="amount"
                            min="0.01"
                            step="0.01"
                            max="<?= isset($_POST["amount"]) ? h($_POST["amount"]) : "" ?>"
                            value="<?= h($_POST["amount"] ?? "") ?>"
                            required
                        >
                    </div>

                    <div>
                        <label for="payment_method">Payment Method</label>
                        <select name="payment_method" id="payment_method" required>
                            <option value="">-- Select method --</option>
                            <?php foreach ($allowedMethods as $paymentMethod): ?>
                                <option
                                    value="<?= h($paymentMethod) ?>"
                                    <?= (($_POST["payment_method"] ?? "") === $paymentMethod)
                                        ? "selected" : "" ?>
                                >
                                    <?= h(str_replace("_", " ", $paymentMethod)) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <label for="reference">Payment Reference (Optional)</label>
                <input
                    type="text"
                    name="reference"
                    id="reference"
                    maxlength="100"
                    value="<?= h($_POST["reference"] ?? "") ?>"
                    placeholder="M-Pesa code, bank reference, etc."
                >

                <label for="notes">Notes (Optional)</label>
                <textarea
                    name="notes"
                    id="notes"
                    maxlength="1000"
                    placeholder="Additional payment details"
                ><?= h($_POST["notes"] ?? "") ?></textarea>

                <p class="muted">
                    The payment cannot exceed the remaining balance of the selected sale.
                </p>

                <button type="submit" class="button" id="submitButton">
                    Record Payment
                </button>

                <a class="button secondary" href="index.php">
                    Cancel
                </a>

            </form>
        </div>
    <?php endif; ?>

</div>

<script>
(function () {
    const saleSelect = document.getElementById("sale_id");
    const saleInfo = document.getElementById("saleInfo");
    const amountInput = document.getElementById("amount");
    const submitButton = document.getElementById("submitButton");

    if (!saleSelect || !saleInfo) return;

    function money(value) {
        return Number(value || 0).toLocaleString("en-KE", {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        });
    }

    function updateSaleInfo() {
        const option = saleSelect.options[saleSelect.selectedIndex];

        if (!option || !option.value) {
            saleInfo.hidden = true;
            amountInput.removeAttribute("max");
            return;
        }

        const balance = Number(option.dataset.balance || 0);

        document.getElementById("customerName").textContent =
            option.dataset.customer || "—";

        document.getElementById("customerPhone").textContent =
            option.dataset.phone || "—";

        document.getElementById("saleTotal").textContent =
            "KSh " + money(option.dataset.total);

        document.getElementById("alreadyPaid").textContent =
            "KSh " + money(option.dataset.paid);

        document.getElementById("outstandingBalance").textContent =
            "KSh " + money(balance);

        amountInput.max = balance.toFixed(2);
        saleInfo.hidden = false;
    }

    amountInput.addEventListener("input", function () {
        const max = Number(amountInput.max || 0);
        const value = Number(amountInput.value || 0);

        submitButton.disabled = max > 0 && value > max;
    });

    saleSelect.addEventListener("change", function () {
        updateSaleInfo();

        amountInput.value = "";
        submitButton.disabled = false;
    });

    document.getElementById("paymentForm").addEventListener("submit", function (event) {
        const option = saleSelect.options[saleSelect.selectedIndex];
        const balance = Number(option?.dataset.balance || 0);
        const amount = Number(amountInput.value || 0);

        if (!option || !option.value || amount <= 0 || amount > balance) {
            event.preventDefault();
            alert("Select a sale and enter a valid payment not exceeding its outstanding balance.");
        }
    });

    updateSaleInfo();
})();
</script>
</body>
</html>
