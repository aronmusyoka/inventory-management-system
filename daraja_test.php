
<?php


header('Content-Type: text/plain; charset=utf-8');

// Load credentials stored outside the public web directory.
$configFile = 'C:/xampp/private_config/daraja.php';

if (!is_file($configFile)) {
    exit("ERROR: Daraja configuration file was not found.");
}

$config = require $configFile;

$key = trim($config['consumer_key'] ?? '');
$secret = trim($config['consumer_secret'] ?? '');

if (
    $key === '' ||
    $secret === '' ||
    str_contains($key, 'PASTE_') ||
    str_contains($secret, 'PASTE_')
) {
    exit("ERROR: Check the Consumer Key and Consumer Secret in your private configuration file.");
}

if (!extension_loaded('curl')) {
    exit("ERROR: PHP cURL is not enabled in XAMPP.");
}

$url = 'https://sandbox.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials';

$ch = curl_init($url);

curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
    CURLOPT_USERPWD => $key . ':' . $secret,
    CURLOPT_CONNECTTIMEOUT => 15,
    CURLOPT_TIMEOUT => 30,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
]);

$response = curl_exec($ch);
$httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curlError = curl_error($ch);

curl_close($ch);

if ($response === false) {
    exit("ERROR: Connection failed. Check your internet connection and PHP cURL configuration.\n");
}

$data = json_decode($response, true);

if (
    $httpCode === 200 &&
    is_array($data) &&
    !empty($data['access_token'])
) {
    exit("SUCCESS: Daraja Sandbox authentication is working.\n");
}

echo "Authentication was not successful.\n";
echo "HTTP status: " . $httpCode . "\n";

if (is_array($data) && !empty($data['errorMessage'])) {
    echo "Message: " . $data['errorMessage'] . "\n";
} else {
    echo "Check the app credentials, Sandbox environment and API response.\n";
}
