
<?php
require_once "../auth/check_auth.php";
require_once "../config/database.php";

header("Content-Type: application/json; charset=utf-8");

function respond(int $code, array $data): void
{
    http_response_code($code);
    echo json_encode($data);
    exit;
}

function mpesaLog(array $data): void
{
    error_log(
        "MPESA_DIAGNOSTIC " .
        json_encode($data, JSON_UNESCAPED_SLASHES)
    );
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    respond(405, [
        "success" => false,
        "message" => "POST requests only."
    ]);
}

$role = $_SESSION["role"] ?? "";
$userId = (int)($_SESSION["user_id"] ?? 0);

if (!in_array($role, ["admin", "cashier"], true) || $userId <= 0) {
    respond(403, [
        "success" => false,
        "message" => "Access denied."
    ]);
}

$input = json_decode(file_get_contents("php://input"), true);

if (!is_array($input)) {
    respond(400, [
        "success" => false,
        "message" => "Invalid JSON request."
    ]);
}

$saleId = filter_var(
    $input["sale_id"] ?? null,
    FILTER_VALIDATE_INT
);

$amount = filter_var(
    $input["amount"] ?? null,
    FILTER_VALIDATE_FLOAT
);

$phone = preg_replace(
    '/[\s+\-()]/',
    '',
    (string)($input["phone"] ?? "")
);

if ($saleId === false || $saleId === null || $saleId < 1) {
    respond(422, [
        "success" => false,
        "message" => "Invalid sale ID."
    ]);
}

if (!preg_match('/^(254[17][0-9]{8}|0[17][0-9]{8})$/', $phone)) {
    respond(422, [
        "success" => false,
        "message" => "Enter a valid Kenyan mobile number."
    ]);
}

if (preg_match('/^0[17][0-9]{8}$/', $phone)) {
    $phone = "254" . substr($phone, 1);
}

if (
    $amount === false ||
    $amount === null ||
    $amount < 1 ||
    $amount != floor($amount)
) {
    respond(422, [
        "success" => false,
        "message" => "M-Pesa amount must be a whole number of shillings."
    ]);
}

$amount = (int)$amount;

if (!function_exists("curl_init")) {
    respond(500, [
        "success" => false,
        "message" => "PHP cURL is not enabled."
    ]);
}

$configPath = "C:/xampp/private_config/daraja.php";

if (!is_file($configPath)) {
    respond(500, [
        "success" => false,
        "message" => "Daraja configuration file was not found."
    ]);
}

$config = require $configPath;

if (!is_array($config)) {
    respond(500, [
        "success" => false,
        "message" => "Daraja configuration is invalid."
    ]);
}

foreach ([
    "consumer_key",
    "consumer_secret",
    "business_shortcode",
    "till_number",
    "passkey",
    "callback_url",
    "callback_secret"
] as $key) {
    if (empty($config[$key])) {
        respond(500, [
            "success" => false,
            "message" => "Daraja configuration is missing: " . $key
        ]);
    }
}

if (($config["environment"] ?? "") !== "sandbox") {
    respond(400, [
        "success" => false,
        "message" => "This endpoint is configured for Sandbox testing only."
    ]);
}

/*
 * Confirm that this cashier has an open till.
 */
$sessionStmt = $pdo->prepare("
    SELECT id
    FROM pos_sessions
    WHERE cashier_id = :cashier_id
      AND status = 'OPEN'
    ORDER BY id DESC
    LIMIT 1
");

$sessionStmt->execute([
    ":cashier_id" => $userId
]);

$session = $sessionStmt->fetch(PDO::FETCH_ASSOC);

if (!$session) {
    respond(400, [
        "success" => false,
        "message" => "Open your till before requesting M-Pesa payment."
    ]);
}

$sessionId = (int)$session["id"];

/*
 * Verify the saved sale belongs to this cashier and session.
 */
$saleStmt = $pdo->prepare("
    SELECT id, cashier_id, session_id, total_amount,
           amount_paid, balance_due, sale_status
    FROM sales
    WHERE id = :sale_id
    LIMIT 1
");

$saleStmt->execute([
    ":sale_id" => $saleId
]);

$sale = $saleStmt->fetch(PDO::FETCH_ASSOC);

if (
    !$sale ||
    (int)$sale["cashier_id"] !== $userId ||
    (int)$sale["session_id"] !== $sessionId ||
    $sale["sale_status"] !== "COMPLETED"
) {
    respond(422, [
        "success" => false,
        "message" => "Sale not found in your current open till session."
    ]);
}

if ((float)$sale["balance_due"] + 0.001 < $amount) {
    respond(422, [
        "success" => false,
        "message" => "M-Pesa amount exceeds the outstanding sale balance."
    ]);
}

/*
 * Block another request while one is pending.
 */
$pendingStmt = $pdo->prepare("
    SELECT id
    FROM mpesa_transactions
    WHERE sale_id = :sale_id
      AND status = 'PENDING'
    LIMIT 1
");

$pendingStmt->execute([
    ":sale_id" => $saleId
]);

if ($pendingStmt->fetch(PDO::FETCH_ASSOC)) {
    respond(409, [
        "success" => false,
        "message" => "This sale already has a pending M-Pesa request. Check its status before retrying."
    ]);
}

/*
 * Build the STK Push password.
 */
$timestamp = date("YmdHis");
$shortcode = (string)$config["business_shortcode"];

$password = base64_encode(
    $shortcode . $config["passkey"] . $timestamp
);

$baseUrl = "https://sandbox.safaricom.co.ke";

/*
 * Obtain the Daraja OAuth access token.
 */
$curl = curl_init(
    $baseUrl . "/oauth/v1/generate?grant_type=client_credentials"
);

curl_setopt_array($curl, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
    CURLOPT_USERPWD =>
        $config["consumer_key"] . ":" . $config["consumer_secret"],
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT => 20
]);

$tokenResponse = curl_exec($curl);
$tokenHttpCode = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
$tokenError = curl_error($curl);
$tokenErrno = curl_errno($curl);

curl_close($curl);

$tokenData = is_string($tokenResponse)
    ? json_decode($tokenResponse, true)
    : null;

$accessToken = is_array($tokenData)
    ? (string)($tokenData["access_token"] ?? "")
    : "";

if (
    $tokenResponse === false ||
    $tokenHttpCode !== 200 ||
    $accessToken === ""
) {
    mpesaLog([
        "event" => "OAUTH_FAILURE",
        "sale_id" => $saleId,
        "http_code" => $tokenHttpCode,
        "curl_errno" => $tokenErrno,
        "curl_error" => $tokenError,
        "response_body" => is_string($tokenResponse)
            ? substr($tokenResponse, 0, 2000)
            : null,
        "recorded_at" => date("Y-m-d H:i:s")
    ]);

    respond(502, [
        "success" => false,
        "message" => "Could not authenticate with Daraja Sandbox. No STK Push was sent."
    ]);
}

/*
 * Create a pending transaction before sending STK Push.
 */
$transactionId = 0;

try {
    $insert = $pdo->prepare("
        INSERT INTO mpesa_transactions
            (sale_id, cashier_id, session_id, phone_number,
             amount, status, created_at, updated_at)
        VALUES
            (:sale_id, :cashier_id, :session_id, :phone,
             :amount, 'PENDING', NOW(), NOW())
    ");

    $insert->execute([
        ":sale_id" => $saleId,
        ":cashier_id" => $userId,
        ":session_id" => $sessionId,
        ":phone" => $phone,
        ":amount" => $amount
    ]);

    $transactionId = (int)$pdo->lastInsertId();

    if ($transactionId <= 0) {
        throw new RuntimeException(
            "Could not obtain the M-Pesa transaction ID."
        );
    }
} catch (Throwable $e) {
    error_log(
        "Could not create M-Pesa transaction: " . $e->getMessage()
    );

    respond(500, [
        "success" => false,
        "message" => "Could not prepare the M-Pesa transaction."
    ]);
}

/*
 * Send the STK Push request.
 *
 * IMPORTANT:
 * Keep the Sandbox transaction type and shortcode arrangement
 * unchanged until the Daraja configuration is separately verified.
 */
$requestBody = [
    "BusinessShortCode" => $shortcode,
    "Password" => $password,
    "Timestamp" => $timestamp,
    "TransactionType" => "CustomerPayBillOnline",
    "Amount" => $amount,
    "PartyA" => $phone,
    "PartyB" => $shortcode,
    "PhoneNumber" => $phone,
    "CallBackURL" => $config["callback_url"],
    "AccountReference" => "SALE-" . $saleId,
    "TransactionDesc" => "POS sale payment"
];

$curl = curl_init(
    $baseUrl . "/mpesa/stkpush/v1/processrequest"
);

curl_setopt_array($curl, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
        "Authorization: Bearer " . $accessToken,
        "Content-Type: application/json"
    ],
    CURLOPT_POSTFIELDS => json_encode($requestBody),
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT => 30
]);

$stkResponse = curl_exec($curl);
$stkHttpCode = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
$stkError = curl_error($curl);
$stkErrno = curl_errno($curl);

curl_close($curl);

/*
 * Decode the Safaricom response.
 */
$stkData = is_string($stkResponse)
    ? json_decode($stkResponse, true)
    : null;

$checkoutId = is_array($stkData)
    ? (string)($stkData["CheckoutRequestID"] ?? "")
    : "";

$merchantId = is_array($stkData)
    ? (string)($stkData["MerchantRequestID"] ?? "")
    : "";

$responseCode = is_array($stkData)
    ? (string)($stkData["ResponseCode"] ?? "")
    : "";

$responseDescription = is_array($stkData)
    ? (string)(
        $stkData["ResponseDescription"] ??
        $stkData["errorMessage"] ??
        "No response description returned."
    )
    : "No valid JSON response returned.";

/*
 * Record detailed STK diagnostics.
 * Do not log passwords, access tokens or callback secrets.
 */
$maskedPhone = substr($phone, 0, 5) .
    "*****" . substr($phone, -2);

mpesaLog([
    "event" => "STK_PUSH_RESPONSE",
    "transaction_id" => $transactionId,
    "sale_id" => $saleId,
    "amount" => $amount,
    "phone" => $maskedPhone,
    "http_code" => $stkHttpCode,
    "curl_errno" => $stkErrno,
    "curl_error" => $stkError,
    "response_code" => $responseCode,
    "response_description" => $responseDescription,
    "checkout_request_id" => $checkoutId,
    "merchant_request_id" => $merchantId,
    "response_body" => is_string($stkResponse)
        ? substr($stkResponse, 0, 3000)
        : null,
    "recorded_at" => date("Y-m-d H:i:s")
]);

/*
 * Handle uncertain outcomes.
 *
 * A timeout, connection failure, malformed response or HTTP error
 * does NOT prove that Safaricom failed to receive the request.
 *
 * Keep the transaction PENDING to prevent accidental duplicate pushes.
 */
if (
    $stkResponse === false ||
    $stkErrno !== 0 ||
    $stkHttpCode !== 200 ||
    !is_array($stkData)
) {
    $uncertainDescription =
        "STK outcome uncertain. Check Safaricom diagnostics before retrying. " .
        "HTTP: " . $stkHttpCode .
        "; cURL: " . $stkErrno;

    $update = $pdo->prepare("
        UPDATE mpesa_transactions
        SET result_description = :description,
            updated_at = NOW()
        WHERE id = :id
          AND status = 'PENDING'
    ");

    $update->execute([
        ":description" => substr($uncertainDescription, 0, 255),
        ":id" => $transactionId
    ]);

    respond(502, [
        "success" => false,
        "message" => "The STK request outcome is uncertain. Your transaction remains PENDING. Do not send another request until its status has been investigated.",
        "transaction_id" => $transactionId,
        "http_code" => $stkHttpCode
    ]);
}

/*
 * Handle a clear Daraja rejection.
 *
 * Only a valid HTTP 200 Daraja response with a non-zero
 * ResponseCode is treated as an explicit rejection here.
 */
if ($responseCode !== "0" || $checkoutId === "" || $merchantId === "") {

    $description = substr($responseDescription, 0, 255);

    $failed = $pdo->prepare("
        UPDATE mpesa_transactions
        SET status = 'FAILED',
            result_description = :description,
            updated_at = NOW()
        WHERE id = :id
          AND status = 'PENDING'
    ");

    $failed->execute([
        ":description" => $description,
        ":id" => $transactionId
    ]);

    respond(502, [
        "success" => false,
        "message" => "Daraja returned an unsuccessful STK response. Check the diagnostic log.",
        "transaction_id" => $transactionId,
        "response_code" => $responseCode,
        "response_description" => $description
    ]);
}

/*
 * Save the request identifiers for callback matching.
 */
$update = $pdo->prepare("
    UPDATE mpesa_transactions
    SET merchant_request_id = :merchant_id,
        checkout_request_id = :checkout_id,
        result_description = :description,
        updated_at = NOW()
    WHERE id = :id
      AND status = 'PENDING'
");

$update->execute([
    ":merchant_id" => $merchantId,
    ":checkout_id" => $checkoutId,
    ":description" => substr(
        $responseDescription,
        0,
        255
    ),
    ":id" => $transactionId
]);

mpesaLog([
    "event" => "STK_PUSH_ACCEPTED",
    "transaction_id" => $transactionId,
    "sale_id" => $saleId,
    "checkout_request_id" => $checkoutId,
    "merchant_request_id" => $merchantId,
    "recorded_at" => date("Y-m-d H:i:s")
]);

respond(200, [
    "success" => true,
    "message" => "Safaricom accepted the STK request. This does not yet confirm that the phone received the prompt. Ask the customer to check their phone.",
    "sale_id" => $saleId,
    "transaction_id" => $transactionId,
    "checkout_request_id" => $checkoutId,
    "status" => "PENDING"
]);
