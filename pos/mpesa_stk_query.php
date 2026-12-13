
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

// Read request.
$input = json_decode(file_get_contents("php://input"), true);

if (!is_array($input)) {
    respond(400, [
        "success" => false,
        "message" => "Invalid JSON request."
    ]);
}

$transactionId = filter_var(
    $input["transaction_id"] ?? null,
    FILTER_VALIDATE_INT
);

if (!$transactionId || $transactionId < 1) {
    respond(422, [
        "success" => false,
        "message" => "Invalid transaction ID."
    ]);
}

// Find transaction.
// Admin can query any transaction.
// Cashier can query only their own transactions.
$sql = "
    SELECT id, checkout_request_id, cashier_id, status
    FROM mpesa_transactions
    WHERE id = :id
";

$params = [":id" => $transactionId];

if ($role !== "admin") {
    $sql .= " AND cashier_id = :cashier_id";
    $params[":cashier_id"] = $userId;
}

$sql .= " LIMIT 1";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);

$transaction = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$transaction || empty($transaction["checkout_request_id"])) {
    respond(404, [
        "success" => false,
        "message" => "Transaction or Checkout Request ID not found."
    ]);
}

// Do not query Safaricom again if the POS already has a final status.
$currentStatus = strtoupper((string)$transaction["status"]);

if (in_array($currentStatus, ["SUCCESS", "CANCELLED", "FAILED"], true)) {
    respond(200, [
        "success" => true,
        "transaction_id" => (int)$transaction["id"],
        "previous_status" => $currentStatus,
        "message" => "This transaction already has a final POS status. No new query was sent."
    ]);
}

if (!function_exists("curl_init")) {
    respond(500, [
        "success" => false,
        "message" => "PHP cURL is not enabled."
    ]);
}

// Load private Daraja configuration.
$configPath = "C:/xampp/private_config/daraja.php";

if (!is_file($configPath)) {
    respond(500, [
        "success" => false,
        "message" => "Daraja configuration file not found."
    ]);
}

$config = require $configPath;

if (
    !is_array($config) ||
    ($config["environment"] ?? "") !== "sandbox"
) {
    respond(400, [
        "success" => false,
        "message" => "Sandbox configuration is required."
    ]);
}

foreach ([
    "consumer_key",
    "consumer_secret",
    "business_shortcode",
    "passkey"
] as $key) {
    if (empty($config[$key])) {
        respond(500, [
            "success" => false,
            "message" => "Missing Daraja configuration: " . $key
        ]);
    }
}

$baseUrl = "https://sandbox.safaricom.co.ke";

// -------------------------------------
// STEP 1: Obtain OAuth access token
// -------------------------------------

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

curl_close($curl);

$tokenData = is_string($tokenResponse)
    ? json_decode($tokenResponse, true)
    : null;

$accessToken = is_array($tokenData)
    ? (string)($tokenData["access_token"] ?? "")
    : "";

if ($tokenResponse === false || $tokenHttpCode !== 200 || $accessToken === "") {

    error_log(
        "Daraja STK Query OAuth failed. HTTP " .
        $tokenHttpCode . " | " . $tokenError .
        " | Body: " . substr((string)$tokenResponse, 0, 1000)
    );

    respond(502, [
        "success" => false,
        "message" => "Could not authenticate with Daraja Sandbox. Please try again later."
    ]);
}

// -------------------------------------
// STEP 2: Generate STK query password
// -------------------------------------

$timestamp = date("YmdHis");
$shortcode = (string)$config["business_shortcode"];
error_log(
    "MPESA_QUERY_DIAGNOSTIC: Timezone=" .
    date_default_timezone_get() .
    " | Timestamp=" . $timestamp .
    " | Shortcode=" . $shortcode
);

$password = base64_encode(
    $shortcode . $config["passkey"] . $timestamp
);

// -------------------------------------
// STEP 3: Prepare STK Push Query
// -------------------------------------

$requestBody = [
    "BusinessShortCode" => $shortcode,
    "Password" => $password,
    "Timestamp" => $timestamp,
    "CheckoutRequestID" =>
        $transaction["checkout_request_id"]
];

// -------------------------------------
// STEP 4: Send query to Safaricom
// -------------------------------------

$curl = curl_init(
    $baseUrl . "/mpesa/stkpushquery/v1/query"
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

$queryResponse = curl_exec($curl);
$queryHttpCode = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
$queryError = curl_error($curl);

curl_close($curl);

// Log response for troubleshooting.
error_log(
    "Daraja STK Query HTTP response: " .
    $queryHttpCode . " | Body: " .
    substr((string)$queryResponse, 0, 2000) .
    " | cURL error: " . $queryError
);

// -------------------------------------
// STEP 5: Handle Safaricom errors
// -------------------------------------

if ($queryResponse === false) {
    respond(502, [
        "success" => false,
        "message" => "Could not reach Safaricom. Your transaction remains PENDING. Please try again later."
    ]);
}

$queryData = json_decode($queryResponse, true);

// Too many requests.
if ($queryHttpCode === 429) {
    respond(429, [
        "success" => false,
        "message" => "Safaricom is receiving too many status queries. Wait at least 60 seconds before checking again. Your transaction remains PENDING."
    ]);
}

// Temporary Safaricom server error.
if ($queryHttpCode >= 500) {
    respond(502, [
        "success" => false,
        "message" => "Safaricom is temporarily unable to process the status query. Your transaction remains PENDING. Please try again later."
    ]);
}

// Other unsuccessful HTTP responses.
if ($queryHttpCode !== 200 || !is_array($queryData)) {
    respond(502, [
        "success" => false,
        "message" => "Safaricom could not complete the status query. Your transaction remains PENDING.",
        "http_code" => $queryHttpCode
    ]);
}

// -------------------------------------
// STEP 6: Return Safaricom response
// -------------------------------------

// Important:
// This endpoint does NOT update sales or payment records.
// The validated M-Pesa callback handles payment recording.

$resultCode = (string)($queryData["ResultCode"] ?? "");

if ($resultCode === "4999") {
    $message = "The transaction is still being processed by Safaricom. Your POS transaction remains PENDING.";
} elseif ($resultCode === "0") {
    $message = "Safaricom reports successful processing. Waiting for the callback to record the payment in your POS.";
} elseif ($resultCode !== "") {
    $message = "Safaricom has returned a final transaction result. Your callback will handle the payment status.";
} else {
    $message = "Safaricom accepted the status query, but no final transaction result is available yet.";
}

respond(200, [
    "success" => true,
    "transaction_id" => (int)$transaction["id"],
    "previous_status" => $transaction["status"],
    "message" => $message,
    "daraja_response" => $queryData
]);
