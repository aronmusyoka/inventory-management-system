
<?php
require_once "../auth/check_auth.php";
require_once "../config/database.php";

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Only administrators can change business settings.
if (($_SESSION["role"] ?? "") !== "admin") {
    http_response_code(403);
    exit("Access denied. Only administrators can change business settings.");
}

if (empty($_SESSION["settings_csrf"])) {
    $_SESSION["settings_csrf"] = bin2hex(random_bytes(32));
}

$success = "";
$error = "";

// Default values for the form.
$settings = [
    "business_name" => "My Shop",
    "phone" => "",
    "email" => "",
    "address" => "",
    "tax_pin" => "",
    "currency" => "KES",
    "tax_enabled" => 0,
    "default_tax_rate" => "0.00",
    "receipt_footer" => "Thank you for shopping with us!"
];

try {
    // Load the existing settings record, if one exists.
    $stmt = $pdo->query(
        "SELECT * FROM business_settings ORDER BY id ASC LIMIT 1"
    );

    $savedSettings = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($savedSettings) {
        $settings = array_merge($settings, $savedSettings);
    }
} catch (PDOException $e) {
    error_log("Settings load error: " . $e->getMessage());
    $error = "Could not load business settings. Please check the database table.";
}

// Save submitted settings.
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $token = $_POST["csrf_token"] ?? "";

    if (!hash_equals($_SESSION["settings_csrf"], $token)) {
        $error = "Your session token is invalid. Refresh the page and try again.";
    } else {
        $businessName = trim($_POST["business_name"] ?? "");
        $phone = trim($_POST["phone"] ?? "");
        $email = trim($_POST["email"] ?? "");
        $address = trim($_POST["address"] ?? "");
        $taxPin = trim($_POST["tax_pin"] ?? "");
        $currency = trim($_POST["currency"] ?? "KES");
        $taxEnabled = isset($_POST["tax_enabled"]) ? 1 : 0;
        $taxRateInput = trim($_POST["default_tax_rate"] ?? "0");
        $receiptFooter = trim($_POST["receipt_footer"] ?? "");

        $allowedCurrencies = ["KES", "USD", "UGX", "TZS"];

        if ($businessName === "") {
            $error = "Business name is required.";
        } elseif (strlen($businessName) > 150) {
            $error = "Business name must not exceed 150 characters.";
        } elseif ($email !== "" && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = "Please enter a valid email address.";
        } elseif (!in_array($currency, $allowedCurrencies, true)) {
            $error = "Please select a valid currency.";
        } elseif (!is_numeric($taxRateInput) || (float)$taxRateInput < 0 || (float)$taxRateInput > 100) {
            $error = "Tax rate must be between 0 and 100.";
        } elseif (strlen($phone) > 30 || strlen($email) > 150 ||
                  strlen($address) > 255 || strlen($taxPin) > 50 ||
                  strlen($receiptFooter) > 255) {
            $error = "One or more fields exceed the permitted length.";
        } else {
            $taxRate = number_format((float)$taxRateInput, 2, ".", "");

            try {
                $pdo->beginTransaction();

                // Update the existing record or create the first one.
                $check = $pdo->query(
                    "SELECT id FROM business_settings ORDER BY id ASC LIMIT 1"
                );
                $existing = $check->fetch(PDO::FETCH_ASSOC);

                if ($existing) {
                    $stmt = $pdo->prepare("
                        UPDATE business_settings
                        SET business_name = ?,
                            phone = ?,
                            email = ?,
                            address = ?,
                            tax_pin = ?,
                            currency = ?,
                            tax_enabled = ?,
                            default_tax_rate = ?,
                            receipt_footer = ?
                        WHERE id = ?
                    ");

                    $stmt->execute([
                        $businessName,
                        $phone !== "" ? $phone : null,
                        $email !== "" ? $email : null,
                        $address !== "" ? $address : null,
                        $taxPin !== "" ? $taxPin : null,
                        $currency,
                        $taxEnabled,
                        $taxRate,
                        $receiptFooter !== "" ? $receiptFooter : null,
                        $existing["id"]
                    ]);
                } else {
                    $stmt = $pdo->prepare("
                        INSERT INTO business_settings
                        (
                            business_name, phone, email, address, tax_pin,
                            currency, tax_enabled, default_tax_rate, receipt_footer
                        )
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ");

                    $stmt->execute([
                        $businessName,
                        $phone !== "" ? $phone : null,
                        $email !== "" ? $email : null,
                        $address !== "" ? $address : null,
                        $taxPin !== "" ? $taxPin : null,
                        $currency,
                        $taxEnabled,
                        $taxRate,
                        $receiptFooter !== "" ? $receiptFooter : null
                    ]);
                }

                $pdo->commit();

                // Refresh the CSRF token after a successful save.
                $_SESSION["settings_csrf"] = bin2hex(random_bytes(32));

                // Redirect to avoid saving again if the page is refreshed.
                header("Location: index.php?saved=1");
                exit;
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log("Settings save error: " . $e->getMessage());
                $error = "Could not save settings. Please check the database and try again.";
            }
        }

        // Keep submitted values in the form if validation fails.
        $settings = array_merge($settings, [
            "business_name" => $businessName,
            "phone" => $phone,
            "email" => $email,
            "address" => $address,
            "tax_pin" => $taxPin,
            "currency" => $currency,
            "tax_enabled" => $taxEnabled,
            "default_tax_rate" => $taxRateInput,
            "receipt_footer" => $receiptFooter
        ]);
    }
}

if (isset($_GET["saved"]) && $_GET["saved"] === "1") {
    $success = "Business settings saved successfully.";
}

function h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Business Settings</title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 24px;
            background: #f4f6f9;
            color: #263238;
            font-family: Arial, sans-serif;
        }

        .container {
            max-width: 900px;
            margin: 0 auto;
        }

        .header {
            margin-bottom: 22px;
        }

        .header h1 {
            margin: 0 0 8px;
            font-size: 27px;
        }

        .header p {
            margin: 0;
            color: #667085;
        }

        .card {
            background: #fff;
            border-radius: 12px;
            padding: 26px;
            box-shadow: 0 3px 14px rgba(0, 0, 0, 0.06);
        }

        .section-title {
            margin: 0 0 20px;
            padding-bottom: 12px;
            border-bottom: 1px solid #e5e7eb;
            font-size: 18px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 18px;
        }

        .field {
            display: flex;
            flex-direction: column;
            gap: 7px;
        }

        .full {
            grid-column: 1 / -1;
        }

        label {
            font-size: 14px;
            font-weight: 600;
        }

        input, select, textarea {
            width: 100%;
            padding: 11px 12px;
            border: 1px solid #cbd5e1;
            border-radius: 7px;
            font-size: 15px;
            background: #fff;
        }

        input:focus, select:focus, textarea:focus {
            outline: none;
            border-color: #2563eb;
            box-shadow: 0 0 0 2px rgba(37, 99, 235, 0.12);
        }

        textarea {
            resize: vertical;
            min-height: 85px;
        }

        .checkbox-row {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-top: 4px;
        }

        .checkbox-row input {
            width: auto;
        }

        .notice {
            padding: 13px 15px;
            border-radius: 7px;
            margin-bottom: 18px;
        }

        .success {
            background: #dcfce7;
            color: #166534;
        }

        .error {
            background: #fee2e2;
            color: #991b1b;
        }

        .help {
            color: #667085;
            font-size: 12px;
            line-height: 1.5;
        }

        .actions {
            display: flex;
            justify-content: flex-end;
            gap: 12px;
            margin-top: 25px;
        }

        .button {
            display: inline-block;
            padding: 12px 19px;
            border: none;
            border-radius: 7px;
            background: #2563eb;
            color: white;
            font-size: 15px;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
        }

        .button:hover {
            background: #1d4ed8;
        }

        .secondary {
            background: #e5e7eb;
            color: #263238;
        }

        .secondary:hover {
            background: #d1d5db;
        }

        @media (max-width: 650px) {
            body {
                padding: 12px;
            }

            .card {
                padding: 18px;
            }

            .form-grid {
                grid-template-columns: 1fr;
            }

            .full {
                grid-column: auto;
            }
        }
    </style>
</head>

<body>
<div class="container">

    <div class="header">
        <h1>Business Settings</h1>
        <p>Manage the business information displayed throughout your inventory system.</p>
    </div>

    <?php if ($success !== ""): ?>
        <div class="notice success"><?= h($success) ?></div>
    <?php endif; ?>

    <?php if ($error !== ""): ?>
        <div class="notice error"><?= h($error) ?></div>
    <?php endif; ?>

    <div class="card">
        <h2 class="section-title">Business Information</h2>

        <form method="POST" action="index.php">
            <input
                type="hidden"
                name="csrf_token"
                value="<?= h($_SESSION["settings_csrf"]) ?>"
            >

            <div class="form-grid">

                <div class="field full">
                    <label for="business_name">Business / Shop Name *</label>
                    <input
                        type="text"
                        id="business_name"
                        name="business_name"
                        maxlength="150"
                        required
                        value="<?= h($settings["business_name"]) ?>"
                    >
                </div>

                <div class="field">
                    <label for="phone">Business Phone</label>
                    <input
                        type="text"
                        id="phone"
                        name="phone"
                        maxlength="30"
                        value="<?= h($settings["phone"]) ?>"
                        placeholder="e.g. 07XXXXXXXX"
                    >
                </div>

                <div class="field">
                    <label for="email">Business Email</label>
                    <input
                        type="email"
                        id="email"
                        name="email"
                        maxlength="150"
                        value="<?= h($settings["email"]) ?>"
                        placeholder="e.g. shop@example.com"
                    >
                </div>

                <div class="field full">
                    <label for="address">Physical Address</label>
                    <input
                        type="text"
                        id="address"
                        name="address"
                        maxlength="255"
                        value="<?= h($settings["address"]) ?>"
                        placeholder="Town, building or location"
                    >
                </div>

                <div class="field">
                    <label for="tax_pin">KRA PIN</label>
                    <input
                        type="text"
                        id="tax_pin"
                        name="tax_pin"
                        maxlength="50"
                        value="<?= h($settings["tax_pin"]) ?>"
                    >
                </div>

                <div class="field">
                    <label for="currency">Currency</label>
                    <select id="currency" name="currency">
                        <option value="KES" <?= $settings["currency"] === "KES" ? "selected" : "" ?>>
                            Kenyan Shilling (KES)
                        </option>
                        <option value="USD" <?= $settings["currency"] === "USD" ? "selected" : "" ?>>
                            US Dollar (USD)
                        </option>
                        <option value="UGX" <?= $settings["currency"] === "UGX" ? "selected" : "" ?>>
                            Ugandan Shilling (UGX)
                        </option>
                        <option value="TZS" <?= $settings["currency"] === "TZS" ? "selected" : "" ?>>
                            Tanzanian Shilling (TZS)
                        </option>
                    </select>
                    <span class="help">
                        This saves the preferred currency setting. It will not automatically convert existing prices.
                    </span>
                </div>

                <div class="field full">
                    <label>Tax Settings</label>

                    <div class="checkbox-row">
                        <input
                            type="checkbox"
                            id="tax_enabled"
                            name="tax_enabled"
                            value="1"
                            <?= (int)$settings["tax_enabled"] === 1 ? "checked" : "" ?>
                        >
                        <label for="tax_enabled">Enable tax for the business</label>
                    </div>

                    <span class="help">
                        This setting stores your preference; it does not change POS tax calculations yet.
                        Ensure your tax configuration matches your actual tax obligations.
                    </span>
                </div>

                <div class="field">
                    <label for="default_tax_rate">Default Tax Rate (%)</label>
                    <input
                        type="number"
                        id="default_tax_rate"
                        name="default_tax_rate"
                        min="0"
                        max="100"
                        step="0.01"
                        value="<?= h($settings["default_tax_rate"]) ?>"
                    >
                </div>

                <div class="field full">
                    <label for="receipt_footer">Receipt Footer Message</label>
                    <textarea
                        id="receipt_footer"
                        name="receipt_footer"
                        maxlength="255"
                        placeholder="Message printed at the bottom of receipts"
                    ><?= h($settings["receipt_footer"]) ?></textarea>
                </div>

            </div>

            <div class="actions">
                <a href="../dashboard/index.php" class="button secondary">Back</a>
                <button type="submit" class="button">Save Settings</button>
            </div>
            <div class="settings-card">
                 <h3>System Preferences</h3>
                 <p>Manage time zone, stock alerts, date format and receipt preferences.</p>
                 <a href="system_preferences.php" class="btn btn-primary">
                 Open System Preferences
                 </a>
            </div>
        </form>
    </div>
</div>
</body>
</html>
