```php
<?php
require_once "../auth/check_auth.php";
require_once "../config/database.php";

$role = $_SESSION["role"] ?? "";

if (!in_array($role, ["admin", "cashier"], true)) {
    http_response_code(403);
    exit("Access denied.");
}

function e($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

$customerId = filter_input(INPUT_GET, "id", FILTER_VALIDATE_INT);

if (!$customerId || $customerId < 1) {
    header("Location: index.php");
    exit;
}

try {
    $stmt = $pdo->prepare("
        SELECT
            id,
            customer_code,
            full_name,
            phone,
            email,
            address,
            tax_pin,
            customer_type,
            credit_limit,
            current_balance,
            payment_terms,
            notes,
            status,
            created_at,
            updated_at
        FROM customers
        WHERE id = ?
        LIMIT 1
    ");

    $stmt->execute([$customerId]);
    $customer = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$customer) {
        header("Location: index.php");
        exit;
    }
} catch (PDOException $e) {
    error_log("View customer error: " . $e->getMessage());
    http_response_code(500);
    exit("Unable to load customer details.");
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Customer Details</title>

<style>
* {
    box-sizing: border-box;
}

body {
    margin: 0;
    padding: 24px;
    font-family: Arial, sans-serif;
    background: #f4f6f9;
    color: #202938;
}

.container {
    max-width: 950px;
    margin: auto;
}

.header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    margin-bottom: 20px;
}

h1 {
    margin: 0 0 6px;
}

.muted {
    color: #667085;
    font-size: 13px;
}

.panel {
    background: white;
    border: 1px solid #e1e6ed;
    border-radius: 10px;
    padding: 22px;
    margin-bottom: 20px;
}

.grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 20px;
}

.field {
    border-bottom: 1px solid #edf0f4;
    padding-bottom: 12px;
    min-width: 0;
}

.field-label {
    display: block;
    color: #667085;
    font-size: 12px;
    margin-bottom: 7px;
}

.field-value {
    font-size: 15px;
    font-weight: 600;
    overflow-wrap: anywhere;
    white-space: pre-wrap;
}

.actions {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
}

.btn {
    display: inline-block;
    padding: 10px 15px;
    border-radius: 6px;
    background: #155eef;
    color: white;
    text-decoration: none;
    font-weight: bold;
    font-size: 13px;
}

.btn-secondary {
    background: #475467;
}

.badge {
    display: inline-block;
    padding: 5px 10px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: bold;
}

.badge-active {
    background: #dcfae6;
    color: #067647;
}

.badge-inactive {
    background: #fee4e2;
    color: #b42318;
}

.balance-positive {
    color: #b42318;
}

.balance-zero {
    color: #067647;
}

@media (max-width: 600px) {
    body {
        padding: 12px;
    }

    .panel {
        padding: 16px;
    }

    .grid {
        grid-template-columns: 1fr;
    }
}
</style>
</head>

<body>
<div class="container">

    <div class="header">
        <div>
            <h1>Customer Details</h1>
            <div class="muted">
                Complete information for this customer.
            </div>
        </div>

        <div class="actions">
            <a class="btn btn-secondary" href="index.php">
                Back to Customers
            </a>

            <a class="btn" href="edit.php?id=<?= (int)$customer["id"] ?>">
                Edit Customer
            </a>
        </div>
    </div>

    <section class="panel">
        <h2>Basic Information</h2>

        <div class="grid">
            <div class="field">
                <span class="field-label">Customer Code</span>
                <div class="field-value"><?= e($customer["customer_code"]) ?></div>
            </div>

            <div class="field">
                <span class="field-label">Full Name</span>
                <div class="field-value"><?= e($customer["full_name"]) ?></div>
            </div>

            <div class="field">
                <span class="field-label">Phone Number</span>
                <div class="field-value"><?= e($customer["phone"] ?: "Not provided") ?></div>
            </div>

            <div class="field">
                <span class="field-label">Email Address</span>
                <div class="field-value"><?= e($customer["email"] ?: "Not provided") ?></div>
            </div>

            <div class="field">
                <span class="field-label">Address</span>
                <div class="field-value"><?= e($customer["address"] ?: "Not provided") ?></div>
            </div>

            <div class="field">
                <span class="field-label">Tax PIN</span>
                <div class="field-value"><?= e($customer["tax_pin"] ?: "Not provided") ?></div>
            </div>
        </div>
    </section>

    <section class="panel">
        <h2>Customer Account</h2>

        <div class="grid">
            <div class="field">
                <span class="field-label">Customer Type</span>
                <div class="field-value"><?= e($customer["customer_type"]) ?></div>
            </div>

            <div class="field">
                <span class="field-label">Account Status</span>
                <div>
                    <span class="badge <?= $customer["status"] === "active" ? "badge-active" : "badge-inactive" ?>">
                        <?= e(ucfirst($customer["status"])) ?>
                    </span>
                </div>
            </div>

            <div class="field">
                <span class="field-label">Credit Limit</span>
                <div class="field-value">
                    KSh <?= number_format((float)$customer["credit_limit"], 2) ?>
                </div>
            </div>

            <div class="field">
                <span class="field-label">Current Balance</span>
                <div class="field-value <?= (float)$customer["current_balance"] > 0 ? "balance-positive" : "balance-zero" ?>">
                    KSh <?= number_format((float)$customer["current_balance"], 2) ?>
                </div>
            </div>

            <div class="field">
                <span class="field-label">Payment Terms</span>
                <div class="field-value"><?= e($customer["payment_terms"] ?: "Not specified") ?></div>
            </div>

            <div class="field">
                <span class="field-label">Registered On</span>
                <div class="field-value">
                    <?= e(date("d M Y, H:i", strtotime($customer["created_at"]))) ?>
                </div>
            </div>

            <div class="field">
                <span class="field-label">Last Updated</span>
                <div class="field-value">
                    <?= e(date("d M Y, H:i", strtotime($customer["updated_at"]))) ?>
                </div>
            </div>

            <div class="field">
                <span class="field-label">Notes</span>
                <div class="field-value"><?= e($customer["notes"] ?: "No notes") ?></div>
            </div>
        </div>
    </section>

    <div class="muted">
        Note: The current balance is displayed from the customers table.
        It will only be accurate if your sales and customer-payment processes
        keep that balance updated.
    </div>

</div>
</body>
</html>
```
