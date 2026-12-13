
<?php
require_once "../auth/check_auth.php";
require_once "../config/database.php";

header("Content-Type: application/json; charset=utf-8");

function sendJson(int $status, array $data): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function makeReference(string $prefix): string
{
    return $prefix . "-" . date("YmdHis") . "-" .
        strtoupper(bin2hex(random_bytes(3)));
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    sendJson(405, [
        "success" => false,
        "message" => "Only POST requests are allowed."
    ]);
}

$userId = (int)($_SESSION["user_id"] ?? 0);
$role = $_SESSION["role"] ?? "";

if ($userId <= 0 || !in_array($role, ["admin", "cashier"], true)) {
    sendJson(403, [
        "success" => false,
        "message" => "You are not authorized to process sales."
    ]);
}

$input = json_decode(file_get_contents("php://input"), true);

if (!is_array($input)) {
    sendJson(400, [
        "success" => false,
        "message" => "Invalid request data."
    ]);
}

$cart = $input["cart"] ?? [];

$customerId = isset($input["customer_id"]) && $input["customer_id"] !== ""
    ? (int)$input["customer_id"]
    : null;

$pricingType = strtoupper(trim(
    (string)($input["pricing_type"] ?? "RETAIL")
));
/*
 * Amount awaiting M-Pesa STK Push.
 * This is pending, not confirmed payment.
 */
$mpesaPendingAmount = filter_var(
    $input["mpesa_pending_amount"] ?? 0,
    FILTER_VALIDATE_FLOAT
);

if (
    $mpesaPendingAmount === false ||
    !is_finite((float)$mpesaPendingAmount) ||
    $mpesaPendingAmount < 0 ||
    $mpesaPendingAmount > 99999999999
) {
    sendJson(422, [
        "success" => false,
        "message" => "Invalid pending M-Pesa amount."
    ]);
}

$mpesaPendingAmount = round((float)$mpesaPendingAmount, 2);

if (!in_array($pricingType, ["RETAIL", "WHOLESALE"], true)) {
    sendJson(422, [
        "success" => false,
        "message" => "Select either retail or wholesale pricing."
    ]);
}

/*
 * PAYMENT INPUT
 *
 * Expected:
 * "payments": [
 *     {"method": "CASH", "amount": 500, "reference": ""},
 *     {"method": "MPESA", "amount": 1000, "reference": "Receipt"}
 * ]
 *
 * The older payment_method + amount_paid format is also accepted.
 */

$allowedMethods = [
    "CASH",
    "MPESA",
    "CARD",
    "BANK_TRANSFER",
    "OTHER"
];

$rawPayments = $input["payments"] ?? null;

if ($rawPayments === null) {
    $legacyAmount = filter_var(
        $input["amount_paid"] ?? 0,
        FILTER_VALIDATE_FLOAT
    );

    if (
        $legacyAmount === false ||
        !is_finite((float)$legacyAmount) ||
        $legacyAmount < 0 ||
        $legacyAmount > 99999999999
    ) {
        sendJson(422, [
            "success" => false,
            "message" => "Enter a valid payment amount."
        ]);
    }

    $rawPayments = [];

    if ((float)$legacyAmount > 0) {
        $rawPayments[] = [
            "method" => strtoupper(trim(
                (string)($input["payment_method"] ?? "CASH")
            )),
            "amount" => (float)$legacyAmount,
            "reference" => ""
        ];
    }
}

if (!is_array($rawPayments) || count($rawPayments) > 10) {
    sendJson(422, [
        "success" => false,
        "message" => "Provide no more than 10 payment lines."
    ]);
}

$payments = [];
$paymentTotal = 0.00;

foreach ($rawPayments as $index => $payment) {
    if (!is_array($payment)) {
        sendJson(422, [
            "success" => false,
            "message" => "Invalid payment line " . ($index + 1) . "."
        ]);
    }

    $method = strtoupper(trim(
        (string)($payment["method"] ?? "")
    ));

    $amount = filter_var(
        $payment["amount"] ?? null,
        FILTER_VALIDATE_FLOAT
    );

    $reference = trim(
        (string)($payment["reference"] ?? "")
    );

    if (!in_array($method, $allowedMethods, true)) {
        sendJson(422, [
            "success" => false,
            "message" => "Select a valid method for payment line " .
                ($index + 1) . "."
        ]);
    }
    if ($method === "MPESA") {
    sendJson(422, [
        "success" => false,
        "message" =>
            "M-Pesa payments must be initiated through the STK Push process."
    ]);
}

    if (
        $amount === false ||
        !is_finite((float)$amount) ||
        $amount <= 0
    ) {
        sendJson(422, [
            "success" => false,
            "message" =>
                "Every payment line must have an amount greater than zero."
        ]);
    }

    $amount = round((float)$amount, 2);

    if ($amount > 99999999999) {
        sendJson(422, [
            "success" => false,
            "message" => "A payment amount is too large."
        ]);
    }

    if (strlen($reference) > 100) {
        sendJson(422, [
            "success" => false,
            "message" =>
                "A payment reference cannot exceed 100 characters."
        ]);
    }

    $payments[] = [
        "method" => $method,
        "amount" => $amount,
        "reference" => $reference !== "" ? $reference : null
    ];

    $paymentTotal = round($paymentTotal + $amount, 2);

    if (
        !is_finite($paymentTotal) ||
        $paymentTotal > 99999999999
    ) {
        sendJson(422, [
            "success" => false,
            "message" => "The combined payment amount is too large."
        ]);
    }
}

if (!is_array($cart) || count($cart) === 0 || count($cart) > 100) {
    sendJson(422, [
        "success" => false,
        "message" => "Add between 1 and 100 sale lines."
    ]);
}

try {
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->beginTransaction();

    /*
     * 1. Lock the cashier's open till session.
     */
    $sessionStmt = $pdo->prepare("
        SELECT id, session_number
        FROM pos_sessions
        WHERE cashier_id = :cashier_id
          AND status = 'OPEN'
        ORDER BY id DESC
        LIMIT 1
        FOR UPDATE
    ");

    $sessionStmt->execute([
        ":cashier_id" => $userId
    ]);

    $session = $sessionStmt->fetch(PDO::FETCH_ASSOC);

    if (!$session) {
        throw new RuntimeException(
            "Open your till before processing a sale."
        );
    }

    $sessionId = (int)$session["id"];

    /*
     * 2. Validate the selected customer.
     */
    $customer = null;

    if ($customerId !== null) {
        if ($customerId <= 0) {
            throw new RuntimeException("Select a valid customer.");
        }

        $customerStmt = $pdo->prepare("
            SELECT
                id,
                full_name,
                customer_type,
                credit_limit,
                current_balance
            FROM customers
            WHERE id = :id
              AND status = 'active'
            FOR UPDATE
        ");

        $customerStmt->execute([
            ":id" => $customerId
        ]);

        $customer = $customerStmt->fetch(PDO::FETCH_ASSOC);

        if (!$customer) {
            throw new RuntimeException(
                "The selected customer is not active or does not exist."
            );
        }
    }

    /*
     * 3. Prepare product and unit lookups.
     *
     * purchase_price is assumed to be the cost of one base unit.
     */
    $lines = [];
    $subtotal = 0.00;
    $taxTotal = 0.00;

    $productStmt = $pdo->prepare("
        SELECT
            id,
            sku,
            barcode,
            product_name,
            unit,
            current_stock,
            purchase_price,
            selling_price,
            wholesale_price,
            tax_rate,
            status
        FROM products
        WHERE id = :id
        FOR UPDATE
    ");

    $unitStmt = $pdo->prepare("
        SELECT
            id,
            product_id,
            unit_name,
            conversion_factor,
            selling_price,
            wholesale_price,
            is_sales_unit,
            status
        FROM product_units
        WHERE id = :unit_id
          AND product_id = :product_id
        LIMIT 1
    ");

    foreach ($cart as $index => $cartLine) {
        if (!is_array($cartLine)) {
            throw new RuntimeException(
                "Invalid item on sale line " . ($index + 1) . "."
            );
        }

        $productId = (int)($cartLine["productId"] ?? 0);

        $unitId = isset($cartLine["unitId"]) &&
                  $cartLine["unitId"] !== ""
            ? (int)$cartLine["unitId"]
            : null;

        $quantity = filter_var(
            $cartLine["quantity"] ?? null,
            FILTER_VALIDATE_FLOAT
        );

        if (
            $productId <= 0 ||
            $quantity === false ||
            !is_finite((float)$quantity) ||
            $quantity <= 0
        ) {
            throw new RuntimeException(
                "Invalid product or quantity on sale line " .
                ($index + 1) . "."
            );
        }

        $quantity = (float)$quantity;

        if ($quantity > 1000000) {
            throw new RuntimeException("A sale quantity is too large.");
        }

        $productStmt->execute([
            ":id" => $productId
        ]);

        $product = $productStmt->fetch(PDO::FETCH_ASSOC);

        if (
            !$product ||
            strtolower((string)$product["status"]) !== "active"
        ) {
            throw new RuntimeException(
                "A product in your cart is inactive or no longer exists."
            );
        }

        /*
         * Resolve the selected unit and selling price.
         */
        if ($unitId !== null) {
            $unitStmt->execute([
                ":unit_id" => $unitId,
                ":product_id" => $productId
            ]);

            $unit = $unitStmt->fetch(PDO::FETCH_ASSOC);

            if (
                !$unit ||
                strtolower((string)$unit["status"]) !== "active" ||
                (int)$unit["is_sales_unit"] !== 1
            ) {
                throw new RuntimeException(
                    "A selected selling unit is invalid or inactive."
                );
            }

            $unitName = $unit["unit_name"];
            $factor = (float)$unit["conversion_factor"];
            $savedUnitId = (int)$unit["id"];

            if ($pricingType === "WHOLESALE") {
                if (
                    $unit["wholesale_price"] === null ||
                    !is_numeric($unit["wholesale_price"]) ||
                    (float)$unit["wholesale_price"] <= 0
                ) {
                    throw new RuntimeException(
                        "A positive wholesale price has not been set for " .
                        $product["product_name"] . " (" . $unitName . ")."
                    );
                }

                $unitPrice = (float)$unit["wholesale_price"];
            } else {
                $unitPrice = (float)$unit["selling_price"];
            }
        } else {
            $unitName = $product["unit"];
            $factor = 1.0;
            $savedUnitId = null;

            if ($pricingType === "WHOLESALE") {
                if (
                    $product["wholesale_price"] === null ||
                    !is_numeric($product["wholesale_price"]) ||
                    (float)$product["wholesale_price"] <= 0
                ) {
                    throw new RuntimeException(
                        "A positive wholesale price has not been set for " .
                        $product["product_name"] . "."
                    );
                }

                $unitPrice = (float)$product["wholesale_price"];
            } else {
                $unitPrice = (float)$product["selling_price"];
            }
        }

        if (
            !is_finite($factor) ||
            !is_finite($unitPrice) ||
            $factor <= 0 ||
            $unitPrice < 0
        ) {
            throw new RuntimeException(
                "A product has an invalid unit conversion or selling price."
            );
        }

        $baseQuantity = round($quantity * $factor, 2);

        if ($baseQuantity <= 0) {
            throw new RuntimeException(
                "The converted stock quantity must be greater than zero."
            );
        }

        /*
         * NEW: Capture purchase cost at the time of sale.
         * The cost is per base unit, not per selected selling unit.
         */
        $unitCostAtSale = (float)$product["purchase_price"];

        if (!is_finite($unitCostAtSale) || $unitCostAtSale < 0) {
            throw new RuntimeException(
                "Invalid purchase cost for " . $product["product_name"] . "."
            );
        }

        $lineSubtotal = round($quantity * $unitPrice, 2);
        $taxRate = (float)$product["tax_rate"];
        $lineTax = round($lineSubtotal * $taxRate / 100, 2);
        $lineTotal = round($lineSubtotal + $lineTax, 2);

        $subtotal = round($subtotal + $lineSubtotal, 2);
        $taxTotal = round($taxTotal + $lineTax, 2);

        $lines[] = [
            "product_id" => $productId,
            "unit_id" => $savedUnitId,
            "product_name" => $product["product_name"],
            "sku" => $product["sku"],
            "barcode" => $product["barcode"],
            "unit_name" => $unitName,
            "quantity" => $quantity,
            "conversion_factor" => $factor,
            "base_quantity" => $baseQuantity,
            "unit_price" => round($unitPrice, 2),
            "unit_cost_at_sale" => round($unitCostAtSale, 4),
            "tax_rate" => $taxRate,
            "tax_amount" => $lineTax,
            "line_subtotal" => $lineSubtotal,
            "line_total" => $lineTotal
        ];
    }

    $discount = 0.00;
    $total = round($subtotal - $discount + $taxTotal, 2);

    if ($total <= 0) {
        throw new RuntimeException(
            "The sale total must be greater than zero."
        );
    }

    /*
     * 4. Calculate payment totals and cash change.
     */
    $change = 0.00;
    $amountPaid = $paymentTotal;

    if ($paymentTotal > $total) {
        $singleCashPayment =
            count($payments) === 1 &&
            $payments[0]["method"] === "CASH";

        if (!$singleCashPayment) {
            throw new RuntimeException(
                "Payments exceed the sale total. Reduce the payment " .
                "amounts; cash change is supported only for a single " .
                "cash payment."
            );
        }

        $change = round($paymentTotal - $total, 2);
        $amountPaid = $total;

        // Record only the amount applied to the sale.
        $payments[0]["amount"] = $total;
    }

    $balanceDue = round($total - $amountPaid, 2);
     

/*
 * Separate the amount awaiting M-Pesa from genuine customer credit.
 * Pending M-Pesa is NOT confirmed payment and is NOT customer credit.
 */
if ($mpesaPendingAmount > $balanceDue) {
    sendJson(422, [
        "success" => false,
        "message" =>
            "The pending M-Pesa amount cannot exceed the outstanding balance."
    ]);
}

if (
    $mpesaPendingAmount > 0 &&
    abs($mpesaPendingAmount - round($mpesaPendingAmount)) > 0.001
) {
    sendJson(422, [
        "success" => false,
        "message" =>
            "The M-Pesa amount must be a whole number of shillings."
    ]);
}

$creditDue = round($balanceDue - $mpesaPendingAmount, 2);
    /*
     * Unpaid or partially paid sales require a CREDIT customer.
     */
    if ($creditDue > 0) {
        if (
            !$customer ||
            strtoupper((string)$customer["customer_type"]) !== "CREDIT"
        ) {
            throw new RuntimeException(
                "This sale is not fully paid. Select a CREDIT customer " .
                "to record the balance."
            );
        }

        $availableCredit = round(
            (float)$customer["credit_limit"] -
            (float)$customer["current_balance"],
            2
        );

        if ($balanceDue > $availableCredit) {
            throw new RuntimeException(
                "The customer's available credit limit is insufficient " .
                "for this balance."
            );
        }
    }

    /*
     * 5. Insert the sale header.
     */
    $saleNumber = makeReference("SALE");

    $paymentStatus = $balanceDue <= 0
        ? "PAID"
        : ($amountPaid > 0 ? "PARTIALLY_PAID" : "UNPAID");

    $saleStmt = $pdo->prepare("
        INSERT INTO sales (
            sale_number,
            customer_id,
            cashier_id,
            session_id,
            sale_date,
            subtotal,
            discount_amount,
            tax_amount,
            total_amount,
            amount_paid,
            change_amount,
            balance_due,
            payment_status,
            sale_status,
            notes
        ) VALUES (
            :sale_number,
            :customer_id,
            :cashier_id,
            :session_id,
            NOW(),
            :subtotal,
            :discount_amount,
            :tax_amount,
            :total_amount,
            :amount_paid,
            :change_amount,
            :balance_due,
            :payment_status,
            'COMPLETED',
            :notes
        )
    ");

    $saleStmt->execute([
        ":sale_number" => $saleNumber,
        ":customer_id" => $customerId,
        ":cashier_id" => $userId,
        ":session_id" => $sessionId,
        ":subtotal" => $subtotal,
        ":discount_amount" => $discount,
        ":tax_amount" => $taxTotal,
        ":total_amount" => $total,
        ":amount_paid" => $amountPaid,
        ":change_amount" => $change,
        ":balance_due" => $balanceDue,
        ":payment_status" => $paymentStatus,
        ":notes" => "POS checkout - " . $pricingType . " pricing"
    ]);

    $saleId = (int)$pdo->lastInsertId();

    /*
     * 6. Prepare sale-item and stock movement statements.
     * NEW: unit_cost_at_sale is saved for profit analysis.
     */
    $saleItemStmt = $pdo->prepare("
        INSERT INTO sale_items (
            sale_id,
            product_id,
            unit_id,
            product_name,
            sku,
            barcode,
            unit_name,
            quantity,
            conversion_factor,
            base_quantity,
            unit_price,
            unit_cost_at_sale,
            discount_amount,
            tax_rate,
            tax_amount,
            line_subtotal,
            line_total
        ) VALUES (
            :sale_id,
            :product_id,
            :unit_id,
            :product_name,
            :sku,
            :barcode,
            :unit_name,
            :quantity,
            :conversion_factor,
            :base_quantity,
            :unit_price,
            :unit_cost_at_sale,
            0,
            :tax_rate,
            :tax_amount,
            :line_subtotal,
            :line_total
        )
    ");

    $stockUpdateStmt = $pdo->prepare("
        UPDATE products
        SET current_stock = :new_stock
        WHERE id = :product_id
    ");

    $movementStmt = $pdo->prepare("
        INSERT INTO stock_movements (
            product_id,
            batch_id,
            movement_type,
            quantity,
            stock_before,
            stock_after,
            reason,
            notes,
            reference_number,
            created_by
        ) VALUES (
            :product_id,
            :batch_id,
            'OUT',
            :quantity,
            :stock_before,
            :stock_after,
            'POS sale',
            :notes,
            :reference_number,
            :created_by
        )
    ");

    /*
     * Lock eligible batches and consume them first-expiring-first-out.
     */
    $batchStmt = $pdo->prepare("
        SELECT id, batch_number, expiry_date, quantity, status
        FROM product_expiry
        WHERE product_id = :product_id
          AND status = 'ACTIVE'
          AND quantity > 0
          AND (expiry_date IS NULL OR expiry_date >= CURDATE())
        ORDER BY
          expiry_date IS NULL ASC,
          expiry_date ASC,
          id ASC
        FOR UPDATE
    ");

    $batchUpdateStmt = $pdo->prepare("
        UPDATE product_expiry
        SET quantity = :quantity,
            status = :status
        WHERE id = :id
    ");

    $hasBatchStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM product_expiry
        WHERE product_id = :product_id
    ");

    /*
     * 7. Save sale items and deduct product stock and batch quantities.
     */
    foreach ($lines as $line) {
        $productId = (int)$line["product_id"];
        $requiredBase = (float)$line["base_quantity"];

        $productStmt->execute([
            ":id" => $productId
        ]);

        $product = $productStmt->fetch(PDO::FETCH_ASSOC);

        if (
            !$product ||
            strtolower((string)$product["status"]) !== "active"
        ) {
            throw new RuntimeException(
                "A product became unavailable during checkout."
            );
        }

        $stockBefore = round((float)$product["current_stock"], 2);

        if ($requiredBase > $stockBefore + 0.00001) {
            throw new RuntimeException(
                "Insufficient stock for " . $line["product_name"] .
                ". Available: " . number_format($stockBefore, 2) .
                "; required: " . number_format($requiredBase, 2) . "."
            );
        }

        $hasBatchStmt->execute([
            ":product_id" => $productId
        ]);

        $hasBatchRecords = (int)$hasBatchStmt->fetchColumn() > 0;
        $batchAllocations = [];

        if ($hasBatchRecords) {
            $batchStmt->execute([
                ":product_id" => $productId
            ]);

            $batches = $batchStmt->fetchAll(PDO::FETCH_ASSOC);
            $batchAvailable = 0.00;

            foreach ($batches as $batch) {
                $batchAvailable += (float)$batch["quantity"];
            }

            if ($batchAvailable + 0.00001 < $requiredBase) {
                throw new RuntimeException(
                    "Eligible expiry batches do not contain enough stock " .
                    "for " . $line["product_name"] .
                    ". Please reconcile the product's batch quantities " .
                    "before selling."
                );
            }

            $remaining = $requiredBase;

            foreach ($batches as $batch) {
                if ($remaining <= 0.00001) {
                    break;
                }

                $batchQty = round((float)$batch["quantity"], 2);
                $take = min($batchQty, $remaining);
                $newBatchQty = round($batchQty - $take, 2);

                $newBatchStatus = $newBatchQty <= 0
                    ? "DEPLETED"
                    : "ACTIVE";

                $batchUpdateStmt->execute([
                    ":quantity" => max(0, $newBatchQty),
                    ":status" => $newBatchStatus,
                    ":id" => (int)$batch["id"]
                ]);

                $batchAllocations[] = [
                    "batch_id" => (int)$batch["id"],
                    "quantity" => $take,
                    "batch_number" => $batch["batch_number"]
                ];

                $remaining = round($remaining - $take, 2);
            }
        } else {
            $batchAllocations[] = [
                "batch_id" => null,
                "quantity" => $requiredBase,
                "batch_number" => null
            ];
        }

        $stockAfter = round($stockBefore - $requiredBase, 2);

        if ($stockAfter < -0.00001) {
            throw new RuntimeException(
                "The stock calculation would result in negative inventory."
            );
        }

        $stockUpdateStmt->execute([
            ":new_stock" => max(0, $stockAfter),
            ":product_id" => $productId
        ]);

        $saleItemStmt->execute([
            ":sale_id" => $saleId,
            ":product_id" => $productId,
            ":unit_id" => $line["unit_id"],
            ":product_name" => $line["product_name"],
            ":sku" => $line["sku"],
            ":barcode" => $line["barcode"],
            ":unit_name" => $line["unit_name"],
            ":quantity" => $line["quantity"],
            ":conversion_factor" => $line["conversion_factor"],
            ":base_quantity" => $requiredBase,
            ":unit_price" => $line["unit_price"],
            ":unit_cost_at_sale" => $line["unit_cost_at_sale"],
            ":tax_rate" => $line["tax_rate"],
            ":tax_amount" => $line["tax_amount"],
            ":line_subtotal" => $line["line_subtotal"],
            ":line_total" => $line["line_total"]
        ]);

        foreach ($batchAllocations as $allocation) {
            $movementStmt->execute([
                ":product_id" => $productId,
                ":batch_id" => $allocation["batch_id"],
                ":quantity" => $allocation["quantity"],
                ":stock_before" => $stockBefore,
                ":stock_after" => $stockAfter,
                ":notes" => "Sale " . $saleNumber .
                    ($allocation["batch_number"]
                        ? "; batch " . $allocation["batch_number"]
                        : "; no batch record"),
                ":reference_number" => $saleNumber,
                ":created_by" => $userId
            ]);
        }
    }

    /*
     * 8. Record each payment separately.
     */
    if (count($payments) > 0) {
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

        foreach ($payments as $payment) {
            $paymentStmt->execute([
                ":sale_id" => $saleId,
                ":payment_number" => makeReference("PAY"),
                ":payment_method" => $payment["method"],
                ":amount" => $payment["amount"],
                ":reference" => $payment["reference"],
                ":received_by" => $userId,
                ":notes" => "POS checkout - " . $saleNumber
            ]);
        }
    }

    /*
     * 9. Update the customer's outstanding credit balance.
     */
    if ($customerId !== null && $balanceDue > 0) {
        $creditStmt = $pdo->prepare("
            UPDATE customers
            SET current_balance = current_balance + :balance
            WHERE id = :id
        ");

        $creditStmt->execute([
            ":balance" => $creditDue,
            ":id" => $customerId
        ]);
    }

    $pdo->commit();

    sendJson(200, [
        "success" => true,
        "message" => "Sale completed successfully.",
        "sale_id" => $saleId,
        "sale_number" => $saleNumber,
        "pricing_type" => $pricingType,
        "subtotal" => $subtotal,
        "tax" => $taxTotal,
        "total" => $total,
        "amount_paid" => $amountPaid,
        "change" => $change,
        "balance_due" => $balanceDue,
        "payments" => array_map(
            static function (array $payment): array {
                return [
                    "method" => $payment["method"],
                    "amount" => $payment["amount"],
                    "reference" => $payment["reference"]
                ];
            },
            $payments
        ),
        "payment_status" => $paymentStatus
    ]);

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log("POS checkout error: " . $e->getMessage());

    $status = 422;

    $message = $e instanceof RuntimeException
        ? $e->getMessage()
        : "The sale could not be completed. No changes were saved.";

    sendJson($status, [
        "success" => false,
        "message" => $message
    ]);
}
