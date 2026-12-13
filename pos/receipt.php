
<?php
require_once "../auth/check_auth.php";
require_once "../config/database.php";

$role = $_SESSION["role"] ?? "";
$userId = (int)($_SESSION["user_id"] ?? 0);

if (!in_array($role, ["admin", "cashier"], true) || $userId <= 0) {
    http_response_code(403);
    exit("Access denied.");
}

$saleId = filter_input(INPUT_GET, "sale_id", FILTER_VALIDATE_INT);

if (!$saleId || $saleId <= 0) {
    http_response_code(400);
    exit("Invalid receipt number.");
}

/*
|--------------------------------------------------------------------------
| Default business details
|--------------------------------------------------------------------------
*/
$businessName = "My Shop";
$businessPhone = "";
$businessAddress = "";
$businessEmail = "";
$businessTaxPin = "";
$receiptFooter = "Thank you for shopping with us!";

try {
    /*
     * Load business details saved in the Settings module.
     */
    $settingsStmt = $pdo->query("
        SELECT
            business_name,
            phone,
            address,
            email,
            tax_pin,
            receipt_footer
        FROM business_settings
        ORDER BY id ASC
        LIMIT 1
    ");

    $businessSettings = $settingsStmt->fetch(PDO::FETCH_ASSOC);

    if ($businessSettings) {
        if (!empty($businessSettings["business_name"])) {
            $businessName = $businessSettings["business_name"];
        }

        $businessPhone = $businessSettings["phone"] ?? "";
        $businessAddress = $businessSettings["address"] ?? "";
        $businessEmail = $businessSettings["email"] ?? "";
        $businessTaxPin = $businessSettings["tax_pin"] ?? "";

        if (!empty($businessSettings["receipt_footer"])) {
            $receiptFooter = $businessSettings["receipt_footer"];
        }
    }

    /*
     * Load the saved sale.
     * Cashiers can print their own sales.
     * Administrators can print any sale.
     */
    $sql = "
        SELECT
            s.*,
            c.full_name AS customer_name,
            c.phone AS customer_phone,
            c.customer_type AS customer_type,
            u.full_name AS cashier_name,
            ps.session_number
        FROM sales s
        LEFT JOIN customers c ON c.id = s.customer_id
        LEFT JOIN users u ON u.id = s.cashier_id
        LEFT JOIN pos_sessions ps ON ps.id = s.session_id
        WHERE s.id = :sale_id
    ";

    if ($role !== "admin") {
        $sql .= " AND s.cashier_id = :cashier_id";
    }

    $saleStmt = $pdo->prepare($sql);

    $params = [
        ":sale_id" => $saleId
    ];

    if ($role !== "admin") {
        $params[":cashier_id"] = $userId;
    }

    $saleStmt->execute($params);
    $sale = $saleStmt->fetch(PDO::FETCH_ASSOC);

    if (!$sale) {
        http_response_code(404);
        exit("Receipt not found, or you are not allowed to view it.");
    }
       /*
|--------------------------------------------------------------------------
| Verify whether this sale is allowed to print a receipt
|--------------------------------------------------------------------------
*/

$isCreditSale = strtoupper(
    trim((string)($sale["customer_type"] ?? ""))
) === "CREDIT";

$isFullyPaid =
    strtoupper((string)$sale["payment_status"]) === "PAID"
    && (float)$sale["balance_due"] <= 0.001;

// Check whether an M-Pesa payment is still awaiting confirmation.
$pendingMpesaStmt = $pdo->prepare("
    SELECT COUNT(*)
    FROM mpesa_transactions
    WHERE sale_id = :sale_id
      AND status = 'PENDING'
");

$pendingMpesaStmt->execute([
    ":sale_id" => $saleId
]);

$hasPendingMpesa = (int)$pendingMpesaStmt->fetchColumn() > 0;

// Do not print while M-Pesa confirmation is pending.
if ($hasPendingMpesa) {
    http_response_code(409);
    exit(
        "Receipt unavailable. The M-Pesa payment is still pending. " .
        "Please wait for Safaricom confirmation."
    );
}

// Allow only fully paid sales or genuine credit sales.
if (!$isFullyPaid && !$isCreditSale) {
    http_response_code(403);
    exit(
        "Receipt unavailable. Only fully paid sales and credit sales " .
        "are allowed to print receipts."
    );
}
    /*
     * Load sale items.
     */
    $itemsStmt = $pdo->prepare("
        SELECT
            product_name,
            sku,
            unit_name,
            quantity,
            unit_price,
            discount_amount,
            tax_rate,
            tax_amount,
            line_subtotal,
            line_total
        FROM sale_items
        WHERE sale_id = :sale_id
        ORDER BY id ASC
    ");

    $itemsStmt->execute([
        ":sale_id" => $saleId
    ]);

    $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

    /*
     * Load payments recorded against this sale.
     */
    $paymentsStmt = $pdo->prepare("
        SELECT
            payment_method,
            amount,
            reference,
            payment_date
        FROM sale_payments
        WHERE sale_id = :sale_id
        ORDER BY id ASC
    ");

    $paymentsStmt->execute([
        ":sale_id" => $saleId
    ]);

    $payments = $paymentsStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    error_log("Receipt error: " . $e->getMessage());

    http_response_code(500);
    exit("Unable to load the receipt. Check the application error log.");
}

/*
|--------------------------------------------------------------------------
| Helper functions
|--------------------------------------------------------------------------
*/
function money($value): string
{
    return number_format((float)$value, 2);
}

function h($value): string
{
    return htmlspecialchars(
        (string)($value ?? ""),
        ENT_QUOTES,
        "UTF-8"
    );
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Receipt <?= h($sale["sale_number"]) ?></title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 16px;
            background: #eee;
            color: #111;
            font-family: Arial, sans-serif;
        }

        .actions {
            max-width: 80mm;
            margin: 0 auto 14px;
            display: flex;
            gap: 8px;
        }

        .actions button,
        .actions a {
            flex: 1;
            padding: 10px 6px;
            border: 0;
            border-radius: 4px;
            background: #1459a6;
            color: white;
            text-align: center;
            text-decoration: none;
            cursor: pointer;
            font-size: 13px;
        }

        .receipt {
            width: 80mm;
            max-width: 100%;
            margin: 0 auto;
            padding: 5mm;
            background: white;
            font-size: 12px;
        }

        .center {
            text-align: center;
        }

        .business-name {
            font-size: 18px;
            font-weight: bold;
            margin-bottom: 5px;
            overflow-wrap: anywhere;
        }

        .muted {
            color: #444;
            font-size: 11px;
        }

        .divider {
            border: 0;
            border-top: 1px dashed #555;
            margin: 10px 0;
        }

        .details p {
            margin: 4px 0;
            overflow-wrap: anywhere;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
        }

        th,
        td {
            padding: 5px 1px;
            overflow-wrap: anywhere;
            vertical-align: top;
        }

        th {
            border-bottom: 1px solid #333;
            text-align: left;
        }

        .item-name {
            width: 42%;
        }

        .qty {
            width: 15%;
            text-align: right;
        }

        .price {
            width: 20%;
            text-align: right;
        }

        .amount {
            width: 23%;
            text-align: right;
        }

        .totals p {
            display: flex;
            justify-content: space-between;
            gap: 8px;
            margin: 6px 0;
        }

        .totals span:last-child {
            text-align: right;
        }

        .grand-total {
            font-size: 15px;
            font-weight: bold;
        }

        .payment {
            margin: 7px 0;
            overflow-wrap: anywhere;
        }

        .footer {
            margin-top: 15px;
            text-align: center;
            line-height: 1.5;
            overflow-wrap: anywhere;
        }

        @media print {
            @page {
                size: 80mm auto;
                margin: 3mm;
            }

            body {
                padding: 0;
                margin: 0;
                background: white;
            }

            .actions {
                display: none !important;
            }

            .receipt {
                width: 100%;
                max-width: none;
                margin: 0;
                padding: 0;
            }
        }
    </style>
</head>

<body>

<div class="actions">
    <button type="button" onclick="window.print()">
        Print Receipt
    </button>

    <a href="index.php">Back to POS</a>
</div>

<main class="receipt">

    <!-- Business details from Settings -->
    <header class="center">

        <div class="business-name">
            <?= h($businessName) ?>
        </div>

        <?php if (trim($businessAddress) !== ""): ?>
            <div><?= h($businessAddress) ?></div>
        <?php endif; ?>

        <?php if (trim($businessPhone) !== ""): ?>
            <div>Tel: <?= h($businessPhone) ?></div>
        <?php endif; ?>

        <?php if (trim($businessEmail) !== ""): ?>
            <div><?= h($businessEmail) ?></div>
        <?php endif; ?>

        <?php if (trim($businessTaxPin) !== ""): ?>
            <div>KRA PIN: <?= h($businessTaxPin) ?></div>
        <?php endif; ?>

        <div class="muted">SALES RECEIPT</div>

    </header>

    <hr class="divider">

    <!-- Sale information -->
    <section class="details">

        <p>
            <strong>Receipt:</strong>
            <?= h($sale["sale_number"]) ?>
        </p>

        <p>
            <strong>Date:</strong>
            <?= h($sale["sale_date"]) ?>
        </p>

        <p>
            <strong>Cashier:</strong>
            <?= h($sale["cashier_name"] ?? "Staff") ?>
        </p>

        <?php if (!empty($sale["session_number"])): ?>
            <p>
                <strong>Till session:</strong>
                <?= h($sale["session_number"]) ?>
            </p>
        <?php endif; ?>

        <?php if (!empty($sale["customer_name"])): ?>
            <p>
                <strong>Customer:</strong>
                <?= h($sale["customer_name"]) ?>
            </p>
        <?php endif; ?>

        <?php if (!empty($sale["customer_phone"])): ?>
            <p>
                <strong>Phone:</strong>
                <?= h($sale["customer_phone"]) ?>
            </p>
        <?php endif; ?>

    </section>

    <hr class="divider">

    <!-- Purchased items -->
    <table>
        <thead>
            <tr>
                <th class="item-name">Item</th>
                <th class="qty">Qty</th>
                <th class="price">Price</th>
                <th class="amount">Total</th>
            </tr>
        </thead>

        <tbody>

        <?php foreach ($items as $item): ?>
            <tr>
                <td class="item-name">
                    <?= h($item["product_name"]) ?>
                    <br>
                    <span class="muted">
                        <?= h($item["unit_name"]) ?>
                    </span>
                </td>

                <td class="qty">
                    <?= h($item["quantity"]) ?>
                </td>

                <td class="price">
                    <?= money($item["unit_price"]) ?>
                </td>

                <td class="amount">
                    <?= money($item["line_total"]) ?>
                </td>
            </tr>

            <?php if ((float)$item["discount_amount"] > 0): ?>
                <tr>
                    <td colspan="3">Item discount</td>
                    <td class="amount">
                        -<?= money($item["discount_amount"]) ?>
                    </td>
                </tr>
            <?php endif; ?>

        <?php endforeach; ?>

        </tbody>
    </table>

    <hr class="divider">

    <!-- Sale totals -->
    <section class="totals">

        <p>
            <span>Subtotal</span>
            <span><?= money($sale["subtotal"]) ?></span>
        </p>

        <p>
            <span>Discount</span>
            <span><?= money($sale["discount_amount"]) ?></span>
        </p>

        <p>
            <span>Tax</span>
            <span><?= money($sale["tax_amount"]) ?></span>
        </p>

        <hr class="divider">

        <p class="grand-total">
            <span>TOTAL</span>
            <span><?= money($sale["total_amount"]) ?></span>
        </p>

        <p>
            <span>Amount paid</span>
            <span><?= money($sale["amount_paid"]) ?></span>
        </p>

        <p>
            <span>Change</span>
            <span><?= money($sale["change_amount"]) ?></span>
        </p>

        <p>
            <span>Balance due</span>
            <span><?= money($sale["balance_due"]) ?></span>
        </p>

        <p>
            <span>Payment status</span>
            <span><?= h($sale["payment_status"]) ?></span>
        </p>

    </section>

    <!-- Payment details -->
    <?php if ($payments): ?>

        <hr class="divider">

        <strong>PAYMENT DETAILS</strong>

        <?php foreach ($payments as $payment): ?>

            <div class="payment">

                <?= h(str_replace(
                    "_",
                    " ",
                    $payment["payment_method"]
                )) ?>:
                <?= money($payment["amount"]) ?>

                <?php if (!empty($payment["reference"])): ?>
                    <br>
                    <span class="muted">
                        Ref: <?= h($payment["reference"]) ?>
                    </span>
                <?php endif; ?>

            </div>

        <?php endforeach; ?>

    <?php endif; ?>

    <hr class="divider">

    <!-- Footer from Settings -->
    <footer class="footer">

        <?= nl2br(h($receiptFooter)) ?>

        <br>
        Please come again.

        <p class="muted">
            Sale: <?= h($sale["sale_status"]) ?>
        </p>

    </footer>

</main>

</body>
</html>
