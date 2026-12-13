
<?php
require_once "../auth/check_auth.php";
require_once "../config/database.php";

if (($_SESSION["role"] ?? "") !== "admin") {
    http_response_code(403);
    exit("Access denied. Only administrators can change system preferences.");
}

if (empty($_SESSION["preferences_csrf"])) {
    $_SESSION["preferences_csrf"] = bin2hex(random_bytes(32));
}

$message = "";
$error = "";

$stmt = $pdo->query("
    SELECT *
    FROM system_settings
    ORDER BY id ASC
    LIMIT 1
");
$settings = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$settings) {
    $pdo->exec("
        INSERT INTO system_settings (
            timezone,
            low_stock_alerts,
            low_stock_threshold,
            receipt_auto_print,
            date_format
        ) VALUES (
            'Africa/Nairobi', 1, 5, 0, 'd/m/Y'
        )
    ");

    $stmt = $pdo->query("
        SELECT *
        FROM system_settings
        ORDER BY id ASC
        LIMIT 1
    ");
    $settings = $stmt->fetch(PDO::FETCH_ASSOC);
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $csrf = $_POST["csrf_token"] ?? "";

    if (!hash_equals($_SESSION["preferences_csrf"], $csrf)) {
        $error = "Invalid request. Please refresh the page and try again.";
    } else {
        $timezone = trim($_POST["timezone"] ?? "");
        $threshold = filter_var(
            $_POST["low_stock_threshold"] ?? null,
            FILTER_VALIDATE_INT
        );
        $dateFormat = $_POST["date_format"] ?? "";
        $lowStockAlerts = isset($_POST["low_stock_alerts"]) ? 1 : 0;
        $receiptAutoPrint = isset($_POST["receipt_auto_print"]) ? 1 : 0;

        $allowedTimezones = [
            "Africa/Nairobi",
            "UTC"
        ];

        $allowedDateFormats = [
            "d/m/Y",
            "Y-m-d",
            "m/d/Y"
        ];

        if (!in_array($timezone, $allowedTimezones, true)) {
            $error = "Please select a valid time zone.";
        } elseif ($threshold === false || $threshold < 0 || $threshold > 1000000) {
            $error = "Low-stock threshold must be a number from 0 to 1,000,000.";
        } elseif (!in_array($dateFormat, $allowedDateFormats, true)) {
            $error = "Please select a valid date format.";
        } else {
            try {
                $stmt = $pdo->prepare("
                    UPDATE system_settings
                    SET timezone = ?,
                        low_stock_alerts = ?,
                        low_stock_threshold = ?,
                        receipt_auto_print = ?,
                        date_format = ?
                    WHERE id = ?
                ");

                $stmt->execute([
                    $timezone,
                    $lowStockAlerts,
                    $threshold,
                    $receiptAutoPrint,
                    $dateFormat,
                    $settings["id"]
                ]);

                date_default_timezone_set($timezone);

                $_SESSION["preferences_csrf"] = bin2hex(random_bytes(32));

                header("Location: system_preferences.php?saved=1");
                exit;
            } catch (PDOException $e) {
                $error = "Could not save preferences. Please check the database and try again.";
            }
        }

        // Keep the submitted values visible if validation fails.
        $settings["timezone"] = $timezone;
        $settings["low_stock_alerts"] = $lowStockAlerts;
        $settings["low_stock_threshold"] = $threshold === false
            ? ($_POST["low_stock_threshold"] ?? 5)
            : $threshold;
        $settings["receipt_auto_print"] = $receiptAutoPrint;
        $settings["date_format"] = $dateFormat;
    }
}

if (isset($_GET["saved"])) {
    $message = "System preferences saved successfully.";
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
    <title>System Preferences</title>
    <style>
        * { box-sizing: border-box; }

        body {
            margin: 0;
            padding: 24px;
            font-family: Arial, sans-serif;
            background: #f4f6f9;
            color: #222;
        }

        .container {
            max-width: 850px;
            margin: auto;
        }

        .header, .card {
            background: #fff;
            padding: 24px;
            margin-bottom: 20px;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0,0,0,.06);
        }

        h1 { margin-top: 0; }
        h2 { margin-top: 0; font-size: 20px; }

        .field { margin-bottom: 20px; }

        label {
            display: block;
            font-weight: bold;
            margin-bottom: 8px;
        }

        input[type="number"], select {
            width: 100%;
            padding: 11px;
            border: 1px solid #ccc;
            border-radius: 6px;
            background: white;
        }

        .check {
            display: flex;
            align-items: center;
            gap: 10px;
            margin: 16px 0;
        }

        .check label { margin: 0; }
        .check input { width: 18px; height: 18px; }

        .help {
            display: block;
            margin-top: 6px;
            color: #666;
            font-size: 13px;
        }

        .success {
            background: #e5f7e9;
            color: #17632b;
            padding: 12px;
            border-radius: 6px;
            margin-bottom: 16px;
        }

        .error {
            background: #fdeaea;
            color: #9b1c1c;
            padding: 12px;
            border-radius: 6px;
            margin-bottom: 16px;
        }

        .actions {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
        }

        button, .link {
            display: inline-block;
            padding: 12px 18px;
            border: 0;
            border-radius: 6px;
            text-decoration: none;
            cursor: pointer;
            font-size: 15px;
        }

        button {
            background: #1769aa;
            color: white;
        }

        .link {
            background: #e9ecef;
            color: #222;
        }

        button:hover { background: #125487; }

        @media (max-width: 600px) {
            body { padding: 12px; }
            .header, .card { padding: 16px; }
        }
    </style>
</head>
<body>
<div class="container">

    <div class="header">
        <h1>System Preferences</h1>
        <p>Manage general settings for your inventory system.</p>
    </div>

    <?php if ($message): ?>
        <div class="success"><?= h($message) ?></div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="error"><?= h($error) ?></div>
    <?php endif; ?>

    <form method="POST">
        <input
            type="hidden"
            name="csrf_token"
            value="<?= h($_SESSION["preferences_csrf"]) ?>"
        >

        <div class="card">
            <h2>Regional Settings</h2>

            <div class="field">
                <label for="timezone">System Time Zone</label>
                <select name="timezone" id="timezone" required>
                    <option value="Africa/Nairobi"
                        <?= $settings["timezone"] === "Africa/Nairobi" ? "selected" : "" ?>>
                        Kenya — Africa/Nairobi (UTC+3)
                    </option>
                    <option value="UTC"
                        <?= $settings["timezone"] === "UTC" ? "selected" : "" ?>>
                        Coordinated Universal Time (UTC)
                    </option>
                </select>
                <span class="help">
                    This preference is stored here. The application must load it
                    on each request for it to control all PHP pages.
                </span>
            </div>

            <div class="field">
                <label for="date_format">Date Format</label>
                <select name="date_format" id="date_format" required>
                    <option value="d/m/Y"
                        <?= $settings["date_format"] === "d/m/Y" ? "selected" : "" ?>>
                        DD/MM/YYYY (22/10/2026)
                    </option>
                    <option value="Y-m-d"
                        <?= $settings["date_format"] === "Y-m-d" ? "selected" : "" ?>>
                        YYYY-MM-DD (2026-10-22)
                    </option>
                    <option value="m/d/Y"
                        <?= $settings["date_format"] === "m/d/Y" ? "selected" : "" ?>>
                        MM/DD/YYYY (10/22/2026)
                    </option>
                </select>
                <span class="help">
                    Saving this option stores your preferred format; it does not
                    automatically change dates on every page yet.
                </span>
            </div>
        </div>

        <div class="card">
            <h2>Stock Alerts</h2>

            <div class="check">
                <input
                    type="checkbox"
                    id="low_stock_alerts"
                    name="low_stock_alerts"
                    value="1"
                    <?= (int)$settings["low_stock_alerts"] === 1 ? "checked" : "" ?>
                >
                <label for="low_stock_alerts">Enable low-stock alerts</label>
            </div>

            <div class="field">
                <label for="low_stock_threshold">
                    Default Low-Stock Threshold
                </label>
                <input
                    type="number"
                    id="low_stock_threshold"
                    name="low_stock_threshold"
                    min="0"
                    max="1000000"
                    step="1"
                    value="<?= h($settings["low_stock_threshold"]) ?>"
                    required
                >
                <span class="help">
                    This stores a system-wide default. Your existing per-product
                    minimum-stock values may still control the current low-stock
                    report until we connect this preference.
                </span>
            </div>
        </div>

        <div class="card">
            <h2>Receipt Preferences</h2>

            <div class="check">
                <input
                    type="checkbox"
                    id="receipt_auto_print"
                    name="receipt_auto_print"
                    value="1"
                    <?= (int)$settings["receipt_auto_print"] === 1 ? "checked" : "" ?>
                >
                <label for="receipt_auto_print">Enable receipt auto-print preference</label>
            </div>

            <span class="help">
                This saves your preference only. We will connect it to the POS
                receipt-printing flow in a later step.
            </span>
        </div>

        <div class="actions">
            <button type="submit">Save Preferences</button>
            <a class="link" href="index.php">Back to Business Details</a>
        </div>
    </form>

</div>
</body>
</html>
