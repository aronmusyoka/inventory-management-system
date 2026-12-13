
<?php

require_once "C:/xampp/htdocs/inventory_system/config/database.php";

if (!isset($pdo) || !($pdo instanceof PDO)) {
    error_log("[MPESA CALLBACK] PDO connection unavailable.");
    http_response_code(500);
    exit("Database connection is unavailable");
}

header("Content-Type: application/json; charset=utf-8");

/**
 * Write diagnostic messages without exposing credentials,
 * callback secrets, access tokens or full phone numbers.
 */
function mpesaCallbackLog(string $event, array $details = []): void
{
    $safeDetails = [];

    foreach ($details as $key => $value) {
        if (
            stripos((string)$key, "phone") !== false ||
            stripos((string)$key, "secret") !== false ||
            stripos((string)$key, "password") !== false ||
            stripos((string)$key, "token") !== false
        ) {
            continue;
        }

        if (is_scalar($value) || $value === null) {
            $safeDetails[$key] = $value;
        }
    }

    error_log(
        "[MPESA CALLBACK] " . $event . " " .
        json_encode($safeDetails, JSON_UNESCAPED_SLASHES)
    );
}

/**
 * Send the response Safaricom expects.
 */
function callbackResponse(
    int $status,
    int $resultCode,
    string $message
): void {
    http_response_code($status);

    echo json_encode([
        "ResultCode" => $resultCode,
        "ResultDesc" => $message
    ]);

    exit;
}

/**
 * Only accept POST requests.
 */
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    callbackResponse(405, 1, "POST requests only");
}

/**
 * Validate request content type.
 */
$contentType = $_SERVER["CONTENT_TYPE"] ?? "";

if (stripos($contentType, "application/json") !== 0) {
    mpesaCallbackLog("Rejected request: invalid content type.");
    callbackResponse(415, 1, "JSON required");
}

/**
 * Read and validate the incoming JSON body.
 */
$rawBody = file_get_contents("php://input");

if (
    $rawBody === false ||
    $rawBody === "" ||
    strlen($rawBody) > 65536
) {
    mpesaCallbackLog("Rejected request: empty or oversized body.");
    callbackResponse(400, 1, "Invalid request body");
}

$payload = json_decode($rawBody, true);

if (
    json_last_error() !== JSON_ERROR_NONE ||
    !is_array($payload)
) {
    mpesaCallbackLog("Rejected request: invalid JSON.");
    callbackResponse(400, 1, "Invalid JSON");
}

$callback = $payload["Body"]["stkCallback"] ?? null;

if (!is_array($callback)) {
    mpesaCallbackLog("Rejected request: invalid callback structure.");
    callbackResponse(400, 1, "Invalid callback structure");
}

/**
 * Extract callback identifiers and result.
 */
$checkoutId = trim(
    (string)($callback["CheckoutRequestID"] ?? "")
);

$merchantId = trim(
    (string)($callback["MerchantRequestID"] ?? "")
);

$resultCode = filter_var(
    $callback["ResultCode"] ?? null,
    FILTER_VALIDATE_INT
);

$resultDescription = substr(
    (string)($callback["ResultDesc"] ?? ""),
    0,
    255
);

if (
    $checkoutId === "" ||
    $merchantId === "" ||
    $resultCode === false ||
    $resultCode === null
) {
    mpesaCallbackLog("Rejected callback: missing identifiers.");
    callbackResponse(400, 1, "Missing callback identifiers");
}

mpesaCallbackLog("Callback received.", [
    "checkout_request_id" => $checkoutId,
    "result_code" => (int)$resultCode
]);

try {
    $pdo->beginTransaction();

    /**
     * Find and lock the matching M-Pesa transaction.
     */
    $stmt = $pdo->prepare("
        SELECT *
        FROM mpesa_transactions
        WHERE checkout_request_id = :checkout_id
        LIMIT 1
        FOR UPDATE
    ");

    $stmt->execute([
        ":checkout_id" => $checkoutId
    ]);

    $transaction = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$transaction) {
        $pdo->rollBack();

        mpesaCallbackLog("Unknown checkout request.", [
            "checkout_request_id" => $checkoutId
        ]);

        callbackResponse(200, 1, "Unknown transaction");
    }

    $transactionId = (int)$transaction["id"];

    /**
     * Prevent repeated callbacks from recording payment twice.
     */
    if ($transaction["status"] !== "PENDING") {
        $pdo->commit();

        mpesaCallbackLog("Duplicate or already processed callback.", [
            "transaction_id" => $transactionId,
            "status" => $transaction["status"]
        ]);

        callbackResponse(200, 0, "Transaction already processed");
    }

    /**
     * Verify MerchantRequestID.
     */
    if (
        empty($transaction["merchant_request_id"]) ||
        !hash_equals(
            (string)$transaction["merchant_request_id"],
            $merchantId
        )
    ) {
        $pdo->rollBack();

        mpesaCallbackLog("MerchantRequestID mismatch.", [
            "transaction_id" => $transactionId
        ]);

        callbackResponse(200, 1, "Transaction identifier mismatch");
    }

    /**
     * Record unsuccessful or cancelled payments.
     */
    if ((int)$resultCode !== 0) {
        $newStatus = ((int)$resultCode === 1032)
            ? "CANCELLED"
            : "FAILED";

        $update = $pdo->prepare("
            UPDATE mpesa_transactions
            SET status = :status,
                result_code = :result_code,
                result_description = :description,
                callback_received_at = NOW(),
                updated_at = NOW()
            WHERE id = :id
              AND status = 'PENDING'
        ");

        $update->execute([
            ":status" => $newStatus,
            ":result_code" => (int)$resultCode,
            ":description" => $resultDescription,
            ":id" => $transactionId
        ]);

        $pdo->commit();

        mpesaCallbackLog("Unsuccessful payment recorded.", [
            "transaction_id" => $transactionId,
            "status" => $newStatus,
            "result_code" => (int)$resultCode,
            "description" => $resultDescription
        ]);

        callbackResponse(200, 0, "Unsuccessful payment recorded");
    }

    /**
     * Extract successful payment metadata safely.
     */
    $items = $callback["CallbackMetadata"]["Item"] ?? null;

    if (!is_array($items)) {
        $pdo->rollBack();

        mpesaCallbackLog("Successful callback missing metadata.", [
            "transaction_id" => $transactionId
        ]);

        callbackResponse(200, 1, "Payment metadata missing");
    }

    $metadata = [];

    foreach ($items as $item) {
        if (
            is_array($item) &&
            isset($item["Name"])
        ) {
            $metadata[$item["Name"]] = $item["Value"] ?? null;
        }
    }

    $receipt = trim(
        (string)($metadata["MpesaReceiptNumber"] ?? "")
    );

    $paidAmount = filter_var(
        $metadata["Amount"] ?? null,
        FILTER_VALIDATE_FLOAT
    );

    $paidPhone = preg_replace(
        '/[\s+\-()]/',
        '',
        (string)($metadata["PhoneNumber"] ?? "")
    );

    $expectedPhone = preg_replace(
        '/[\s+\-()]/',
        '',
        (string)($transaction["phone_number"] ?? "")
    );

    /**
     * Validate the phone number.
     */
    if (
        $paidPhone === "" ||
        $expectedPhone === "" ||
        !hash_equals($expectedPhone, $paidPhone)
    ) {
        $pdo->rollBack();

        mpesaCallbackLog("Phone number validation failed.", [
            "transaction_id" => $transactionId
        ]);

        callbackResponse(200, 1, "Phone number validation failed");
    }

    /**
     * Validate receipt and amount.
     */
    if (
        $receipt === "" ||
        strlen($receipt) > 50 ||
        $paidAmount === false ||
        $paidAmount === null ||
        !is_finite((float)$paidAmount) ||
        (float)$paidAmount <= 0 ||
        round((float)$paidAmount, 2) !==
            round((float)$transaction["amount"], 2)
    ) {
        $pdo->rollBack();

        mpesaCallbackLog("Payment metadata validation failed.", [
            "transaction_id" => $transactionId
        ]);

        callbackResponse(200, 1, "Payment metadata validation failed");
    }

    /**
     * Lock the sale and verify that it belongs to
     * the same cashier and till session.
     */
    $saleStmt = $pdo->prepare("
        SELECT id, cashier_id, session_id, total_amount,
               amount_paid, balance_due, payment_status, sale_status
        FROM sales
        WHERE id = :sale_id
        FOR UPDATE
    ");

    $saleStmt->execute([
        ":sale_id" => (int)$transaction["sale_id"]
    ]);

    $sale = $saleStmt->fetch(PDO::FETCH_ASSOC);

    if (
        !$sale ||
        $sale["sale_status"] !== "COMPLETED" ||
        (int)$sale["cashier_id"] !==
            (int)$transaction["cashier_id"] ||
        (int)$sale["session_id"] !==
            (int)$transaction["session_id"] ||
        round((float)$sale["balance_due"], 2) + 0.001 <
            round((float)$paidAmount, 2)
    ) {
        $pdo->rollBack();

        mpesaCallbackLog("Sale validation failed.", [
            "transaction_id" => $transactionId,
            "sale_id" => (int)$transaction["sale_id"]
        ]);

        callbackResponse(200, 1, "Sale validation failed");
    }

    /**
     * Prevent the same M-Pesa receipt being used twice.
     */
    $receiptCheck = $pdo->prepare("
        SELECT id
        FROM mpesa_transactions
        WHERE mpesa_receipt_number = :receipt
          AND id <> :id
        LIMIT 1
    ");

    $receiptCheck->execute([
        ":receipt" => $receipt,
        ":id" => $transactionId
    ]);

    if ($receiptCheck->fetch(PDO::FETCH_ASSOC)) {
        $pdo->rollBack();

        mpesaCallbackLog("Duplicate M-Pesa receipt rejected.", [
            "transaction_id" => $transactionId
        ]);

        callbackResponse(200, 1, "Duplicate M-Pesa receipt");
    }

    /**
     * Mark the M-Pesa transaction successful.
     */
    $updateTransaction = $pdo->prepare("
        UPDATE mpesa_transactions
        SET status = 'SUCCESS',
            mpesa_receipt_number = :receipt,
            result_code = 0,
            result_description = :description,
            callback_received_at = NOW(),
            updated_at = NOW()
        WHERE id = :id
          AND status = 'PENDING'
    ");

    $updateTransaction->execute([
        ":receipt" => $receipt,
        ":description" => $resultDescription,
        ":id" => $transactionId
    ]);

    if ($updateTransaction->rowCount() !== 1) {
        throw new RuntimeException(
            "Transaction was already processed."
        );
    }

    /**
     * Insert the payment into sale_payments.
     */
    $paymentNumber = "MP-" . $receipt;

    $paymentStmt = $pdo->prepare("
        INSERT INTO sale_payments
            (sale_id, payment_number, payment_method, amount,
             reference, received_by, notes)
        VALUES
            (:sale_id, :payment_number, 'MPESA', :amount,
             :reference, :received_by, :notes)
    ");

    $paymentStmt->execute([
        ":sale_id" => (int)$sale["id"],
        ":payment_number" => $paymentNumber,
        ":amount" => round((float)$paidAmount, 2),
        ":reference" => $receipt,
        ":received_by" => (int)$transaction["cashier_id"],
        ":notes" => "M-Pesa STK Push payment"
    ]);

    /**
     * Recalculate the sale payment balance.
     */
    $newPaid = round(
        (float)$sale["amount_paid"] + (float)$paidAmount,
        2
    );

    $newBalance = max(
        0,
        round((float)$sale["total_amount"] - $newPaid, 2)
    );

    $newPaymentStatus = $newBalance <= 0.001
        ? "PAID"
        : ($newPaid > 0 ? "PARTIALLY_PAID" : "UNPAID");

    $updateSale = $pdo->prepare("
        UPDATE sales
        SET amount_paid = :amount_paid,
            balance_due = :balance_due,
            payment_status = :payment_status
        WHERE id = :sale_id
    ");

    $updateSale->execute([
        ":amount_paid" => $newPaid,
        ":balance_due" => $newBalance,
        ":payment_status" => $newPaymentStatus,
        ":sale_id" => (int)$sale["id"]
    ]);

    /**
     * Commit all payment changes together.
     */
    $pdo->commit();

    mpesaCallbackLog("Payment successfully recorded.", [
        "transaction_id" => $transactionId,
        "sale_id" => (int)$sale["id"],
        "amount" => round((float)$paidAmount, 2),
        "payment_status" => $newPaymentStatus
    ]);

    callbackResponse(200, 0, "Payment recorded");

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    mpesaCallbackLog("Callback processing error.", [
        "error" => $e->getMessage()
    ]);

    callbackResponse(500, 1, "Callback processing failed");
}
