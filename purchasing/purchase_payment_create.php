<?php
require_once "../auth/check_auth.php";
require_once "../config/database.php";

$is_admin = isset($_SESSION["role"]) && $_SESSION["role"] === "admin";

if (!$is_admin) {
    die("Access denied. Only administrators can record supplier payments.");
}

$invoice_id = isset($_GET["invoice_id"]) ? (int)$_GET["invoice_id"] : 0;

if ($invoice_id <= 0) {
    die("Invalid purchase invoice ID.");
}

/*
|--------------------------------------------------------------------------
| Load Invoice
|--------------------------------------------------------------------------
*/
$stmt = $pdo->prepare("
    SELECT
        pi.*,
        s.supplier_name,
        s.contact_person,
        s.phone,
        s.email,
        po.po_number,
        grn.grn_number
    FROM purchase_invoices pi
    INNER JOIN suppliers s
        ON s.id = pi.supplier_id
    LEFT JOIN purchase_orders po
        ON po.id = pi.purchase_order_id
    LEFT JOIN goods_received grn
        ON grn.id = pi.goods_received_id
    WHERE pi.id = ?
    LIMIT 1
");

$stmt->execute([$invoice_id]);
$invoice = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$invoice) {
    die("Purchase invoice not found.");
}

/*
|--------------------------------------------------------------------------
| Do not allow payment on cancelled or fully paid invoice
|--------------------------------------------------------------------------
*/
if ($invoice["status"] === "CANCELLED") {
    die("Payment cannot be recorded because this invoice is cancelled.");
}

if ((float)$invoice["balance_due"] <= 0) {
    die("This invoice has no outstanding balance.");
}

$error = "";

$payment_date = date("Y-m-d");
$amount = "";
$payment_method = "CASH";
$payment_reference = "";
$bank_name = "";
$cheque_number = "";
$notes = "";

/*
|--------------------------------------------------------------------------
| Process Payment
|--------------------------------------------------------------------------
*/
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $payment_date = trim($_POST["payment_date"] ?? "");
    $amount = trim($_POST["amount"] ?? "");
    $payment_method = trim($_POST["payment_method"] ?? "CASH");
    $payment_reference = trim($_POST["payment_reference"] ?? "");
    $bank_name = trim($_POST["bank_name"] ?? "");
    $cheque_number = trim($_POST["cheque_number"] ?? "");
    $notes = trim($_POST["notes"] ?? "");

    $allowed_methods = [
        "CASH",
        "BANK_TRANSFER",
        "CHEQUE",
        "MPESA",
        "CARD",
        "OTHER"
    ];

    if ($payment_date === "") {

        $error = "Payment date is required.";

    } elseif (!in_array($payment_method, $allowed_methods, true)) {

        $error = "Invalid payment method.";

    } elseif (!is_numeric($amount) || (float)$amount <= 0) {

        $error = "Payment amount must be greater than zero.";

    } elseif ((float)$amount > (float)$invoice["balance_due"]) {

        $error = "Payment amount cannot be greater than the outstanding balance of KES "
               . number_format((float)$invoice["balance_due"], 2) . ".";
    }

    if ($error === "") {

        try {

            $pdo->beginTransaction();

            /*
            |--------------------------------------------------------------------------
            | Lock Invoice
            |--------------------------------------------------------------------------
            */
            $lock_stmt = $pdo->prepare("
                SELECT
                    id,
                    invoice_number,
                    supplier_id,
                    total_amount,
                    amount_paid,
                    balance_due,
                    due_date,
                    status
                FROM purchase_invoices
                WHERE id = ?
                FOR UPDATE
            ");

            $lock_stmt->execute([$invoice_id]);
            $locked_invoice = $lock_stmt->fetch(PDO::FETCH_ASSOC);

            if (!$locked_invoice) {
                throw new Exception("Purchase invoice no longer exists.");
            }

            if ($locked_invoice["status"] === "CANCELLED") {
                throw new Exception("This invoice has been cancelled.");
            }

            $current_balance = (float)$locked_invoice["balance_due"];
            $payment_amount = (float)$amount;

            if ($current_balance <= 0) {
                throw new Exception("This invoice has no outstanding balance.");
            }

            if ($payment_amount > $current_balance) {
                throw new Exception(
                    "Payment amount cannot exceed the current outstanding balance of KES "
                    . number_format($current_balance, 2)
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Save Old Invoice Values For Audit
            |--------------------------------------------------------------------------
            */
            $old_amount_paid = (float)$locked_invoice["amount_paid"];
            $old_balance_due = (float)$locked_invoice["balance_due"];
            $old_status = $locked_invoice["status"];

            /*
            |--------------------------------------------------------------------------
            | Generate Payment Number
            |--------------------------------------------------------------------------
            */
            $payment_number = "";

            for ($i = 0; $i < 10; $i++) {

                $candidate = "PAY-" . date("Ymd") . "-" . strtoupper(
                    substr(bin2hex(random_bytes(4)), 0, 6)
                );

                $check_payment = $pdo->prepare("
                    SELECT id
                    FROM purchase_payments
                    WHERE payment_number = ?
                    LIMIT 1
                ");

                $check_payment->execute([$candidate]);

                if (!$check_payment->fetch()) {
                    $payment_number = $candidate;
                    break;
                }
            }

            if ($payment_number === "") {
                throw new Exception("Unable to generate a unique payment number.");
            }

            /*
            |--------------------------------------------------------------------------
            | Insert Payment
            |--------------------------------------------------------------------------
            */
            $payment_stmt = $pdo->prepare("
                INSERT INTO purchase_payments (
                    payment_number,
                    purchase_invoice_id,
                    supplier_id,
                    payment_date,
                    amount,
                    payment_method,
                    payment_reference,
                    bank_name,
                    cheque_number,
                    notes,
                    status,
                    created_by
                )
                VALUES (
                    ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'COMPLETED', ?
                )
            ");

            $payment_stmt->execute([
                $payment_number,
                $invoice_id,
                $locked_invoice["supplier_id"],
                $payment_date,
                $payment_amount,
                $payment_method,
                $payment_reference !== "" ? $payment_reference : null,
                $bank_name !== "" ? $bank_name : null,
                $cheque_number !== "" ? $cheque_number : null,
                $notes !== "" ? $notes : null,
                $_SESSION["user_id"]
            ]);

            $payment_id = (int)$pdo->lastInsertId();

            /*
            |--------------------------------------------------------------------------
            | Calculate New Invoice Totals
            |--------------------------------------------------------------------------
            */
            $new_amount_paid =
                $old_amount_paid + $payment_amount;

            $new_balance =
                (float)$locked_invoice["total_amount"] - $new_amount_paid;

            /*
            |--------------------------------------------------------------------------
            | Prevent Tiny Decimal Residue
            |--------------------------------------------------------------------------
            */
            if (abs($new_balance) < 0.01) {
                $new_balance = 0;
            }

            /*
            |--------------------------------------------------------------------------
            | Determine Invoice Status
            |--------------------------------------------------------------------------
            */
            if ($new_balance <= 0) {

                $new_status = "PAID";

            } elseif ($new_amount_paid > 0) {

                $new_status = "PARTIALLY_PAID";

            } elseif (
                !empty($locked_invoice["due_date"]) &&
                $locked_invoice["due_date"] < date("Y-m-d")
            ) {

                $new_status = "OVERDUE";

            } else {

                $new_status = "UNPAID";
            }

            /*
            |--------------------------------------------------------------------------
            | Update Invoice
            |--------------------------------------------------------------------------
            */
            $update_invoice = $pdo->prepare("
                UPDATE purchase_invoices
                SET
                    amount_paid = ?,
                    balance_due = ?,
                    status = ?,
                    updated_at = CURRENT_TIMESTAMP
                WHERE id = ?
            ");

            $update_invoice->execute([
                $new_amount_paid,
                $new_balance,
                $new_status,
                $invoice_id
            ]);

            /*
            |--------------------------------------------------------------------------
            | Purchase Payment Audit Trail
            |--------------------------------------------------------------------------
            */
            $audit_description =
                "Supplier payment " .
                $payment_number .
                " of KES " .
                number_format($payment_amount, 2) .
                " recorded against purchase invoice " .
                $locked_invoice["invoice_number"] .
                " using " .
                str_replace("_", " ", $payment_method) .
                ".";

            $old_values = json_encode(
                [
                    "invoice_status" => $old_status,
                    "amount_paid" => $old_amount_paid,
                    "balance_due" => $old_balance_due
                ],
                JSON_UNESCAPED_UNICODE
            );

            $new_values = json_encode(
                [
                    "payment_number" => $payment_number,
                    "payment_id" => $payment_id,
                    "purchase_invoice_id" => $invoice_id,
                    "invoice_number" => $locked_invoice["invoice_number"],
                    "supplier_id" => (int)$locked_invoice["supplier_id"],
                    "payment_date" => $payment_date,
                    "amount" => $payment_amount,
                    "payment_method" => $payment_method,
                    "payment_reference" =>
                        $payment_reference !== ""
                            ? $payment_reference
                            : null,
                    "invoice_status" => $new_status,
                    "amount_paid" => $new_amount_paid,
                    "balance_due" => $new_balance
                ],
                JSON_UNESCAPED_UNICODE
            );

            $audit_stmt = $pdo->prepare("
                INSERT INTO purchase_audit_log
                (
                    entity_type,
                    entity_id,
                    action,
                    description,
                    old_values,
                    new_values,
                    performed_by
                )
                VALUES
                (
                    'PURCHASE_PAYMENT',
                    ?,
                    'CREATED',
                    ?,
                    ?,
                    ?,
                    ?
                )
            ");

            $audit_stmt->execute([
                $payment_id,
                $audit_description,
                $old_values,
                $new_values,
                $_SESSION["user_id"]
            ]);

            /*
            |--------------------------------------------------------------------------
            | Commit Everything
            |--------------------------------------------------------------------------
            */
            $pdo->commit();

            header(
                "Location: purchase_invoice_view.php?id="
                . $invoice_id
                . "&payment_created=1"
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

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/
function e($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

function money($amount)
{
    return "KES " . number_format((float)$amount, 2);
}
?>

<!DOCTYPE html>
<html lang="en">
<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Record Supplier Payment</title>

    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, Helvetica, sans-serif;
            background: #f4f6f8;
            color: #1f2937;
        }

        .container {
            width: 94%;
            max-width: 1100px;
            margin: 30px auto;
        }

        .page-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
            gap: 15px;
        }

        h1 {
            margin: 0;
            font-size: 28px;
        }

        .subtitle {
            color: #6b7280;
            margin-top: 5px;
        }

        .card {
            background: #fff;
            border-radius: 8px;
            padding: 20px;
            margin-bottom: 20px;
            box-shadow: 0 1px 4px rgba(0,0,0,0.08);
        }

        .card h2 {
            margin-top: 0;
            font-size: 18px;
        }

        .info-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 15px;
        }

        .info-box {
            background: #f8fafc;
            padding: 14px;
            border-radius: 6px;
        }

        .label {
            display: block;
            font-size: 12px;
            color: #6b7280;
            margin-bottom: 5px;
        }

        .value {
            font-weight: 600;
        }

        .balance {
            color: #b91c1c;
            font-size: 18px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 18px;
        }

        .form-group {
            display: flex;
            flex-direction: column;
        }

        .form-group.full {
            grid-column: 1 / -1;
        }

        label {
            font-size: 13px;
            font-weight: 600;
            margin-bottom: 7px;
        }

        input,
        select,
        textarea {
            width: 100%;
            padding: 11px;
            border: 1px solid #cbd5e1;
            border-radius: 5px;
            font-size: 14px;
        }

        textarea {
            min-height: 100px;
            resize: vertical;
        }

        input:focus,
        select:focus,
        textarea:focus {
            outline: none;
            border-color: #2563eb;
        }

        .error {
            background: #fee2e2;
            color: #991b1b;
            border: 1px solid #fecaca;
            padding: 12px 15px;
            border-radius: 6px;
            margin-bottom: 20px;
        }

        .actions {
            display: flex;
            justify-content: flex-end;
            gap: 10px;
            margin-top: 20px;
        }

        .btn {
            padding: 11px 18px;
            border: none;
            border-radius: 5px;
            text-decoration: none;
            cursor: pointer;
            font-weight: 600;
            font-size: 14px;
        }

        .btn-secondary {
            background: #6b7280;
            color: white;
        }

        .btn-success {
            background: #16a34a;
            color: white;
        }

        .btn:hover {
            opacity: 0.9;
        }

        .hint {
            font-size: 12px;
            color: #6b7280;
            margin-top: 5px;
        }

        @media (max-width: 800px) {

            .info-grid,
            .form-grid {
                grid-template-columns: 1fr;
            }

            .page-header {
                flex-direction: column;
                align-items: flex-start;
            }
        }

    </style>

</head>

<body>

<div class="container">

    <div class="page-header">

        <div>

            <h1>Record Supplier Payment</h1>

            <div class="subtitle">
                Record payment against purchase invoice
                <?= e($invoice["invoice_number"]) ?>
            </div>

        </div>

        <a
            href="purchase_invoice_view.php?id=<?= $invoice_id ?>"
            class="btn btn-secondary"
        >
            ← Back to Invoice
        </a>

    </div>


    <?php if ($error !== ""): ?>

        <div class="error">
            <?= e($error) ?>
        </div>

    <?php endif; ?>


    <!-- INVOICE SUMMARY -->

    <div class="card">

        <h2>Invoice Summary</h2>

        <div class="info-grid">

            <div class="info-box">

                <span class="label">
                    Invoice Number
                </span>

                <span class="value">
                    <?= e($invoice["invoice_number"]) ?>
                </span>

            </div>


            <div class="info-box">

                <span class="label">
                    Supplier
                </span>

                <span class="value">
                    <?= e($invoice["supplier_name"]) ?>
                </span>

            </div>


            <div class="info-box">

                <span class="label">
                    Invoice Date
                </span>

                <span class="value">
                    <?= e($invoice["invoice_date"]) ?>
                </span>

            </div>


            <div class="info-box">

                <span class="label">
                    Total Invoice Amount
                </span>

                <span class="value">
                    <?= money($invoice["total_amount"]) ?>
                </span>

            </div>


            <div class="info-box">

                <span class="label">
                    Amount Already Paid
                </span>

                <span class="value">
                    <?= money($invoice["amount_paid"]) ?>
                </span>

            </div>


            <div class="info-box">

                <span class="label">
                    Outstanding Balance
                </span>

                <span class="value balance">
                    <?= money($invoice["balance_due"]) ?>
                </span>

            </div>

        </div>

    </div>


    <!-- PAYMENT FORM -->

    <div class="card">

        <h2>Payment Details</h2>

        <form method="POST">

            <div class="form-grid">

                <div class="form-group">

                    <label for="payment_date">
                        Payment Date *
                    </label>

                    <input
                        type="date"
                        id="payment_date"
                        name="payment_date"
                        value="<?= e($payment_date) ?>"
                        required
                    >

                </div>


                <div class="form-group">

                    <label for="amount">
                        Payment Amount *
                    </label>

                    <input
                        type="number"
                        id="amount"
                        name="amount"
                        value="<?= e($amount) ?>"
                        min="0.01"
                        max="<?= e($invoice["balance_due"]) ?>"
                        step="0.01"
                        required
                    >

                    <div class="hint">
                        Maximum payment:
                        <?= money($invoice["balance_due"]) ?>
                    </div>

                </div>


                <div class="form-group">

                    <label for="payment_method">
                        Payment Method *
                    </label>

                    <select
                        id="payment_method"
                        name="payment_method"
                        required
                    >

                        <option value="CASH"
                            <?= $payment_method === "CASH" ? "selected" : "" ?>>
                            Cash
                        </option>

                        <option value="BANK_TRANSFER"
                            <?= $payment_method === "BANK_TRANSFER" ? "selected" : "" ?>>
                            Bank Transfer
                        </option>

                        <option value="CHEQUE"
                            <?= $payment_method === "CHEQUE" ? "selected" : "" ?>>
                            Cheque
                        </option>

                        <option value="MPESA"
                            <?= $payment_method === "MPESA" ? "selected" : "" ?>>
                            M-Pesa
                        </option>

                        <option value="CARD"
                            <?= $payment_method === "CARD" ? "selected" : "" ?>>
                            Card
                        </option>

                        <option value="OTHER"
                            <?= $payment_method === "OTHER" ? "selected" : "" ?>>
                            Other
                        </option>

                    </select>

                </div>


                <div class="form-group">

                    <label for="payment_reference">
                        Payment Reference
                    </label>

                    <input
                        type="text"
                        id="payment_reference"
                        name="payment_reference"
                        value="<?= e($payment_reference) ?>"
                        placeholder="e.g. MPESA transaction number"
                    >

                </div>


                <div class="form-group">

                    <label for="bank_name">
                        Bank Name
                    </label>

                    <input
                        type="text"
                        id="bank_name"
                        name="bank_name"
                        value="<?= e($bank_name) ?>"
                        placeholder="For bank transfer"
                    >

                </div>


                <div class="form-group">

                    <label for="cheque_number">
                        Cheque Number
                    </label>

                    <input
                        type="text"
                        id="cheque_number"
                        name="cheque_number"
                        value="<?= e($cheque_number) ?>"
                        placeholder="For cheque payments"
                    >

                </div>


                <div class="form-group full">

                    <label for="notes">
                        Notes
                    </label>

                    <textarea
                        id="notes"
                        name="notes"
                        placeholder="Additional payment notes..."
                    ><?= e($notes) ?></textarea>

                </div>

            </div>


            <div class="actions">

                <a
                    href="purchase_invoice_view.php?id=<?= $invoice_id ?>"
                    class="btn btn-secondary"
                >
                    Cancel
                </a>

                <button
                    type="submit"
                    class="btn btn-success"
                >
                    💰 Record Supplier Payment
                </button>

            </div>

        </form>

    </div>

</div>

</body>
</html>