
<?php
require_once "../auth/check_auth.php";
require_once "../config/database.php";

$role = $_SESSION["role"] ?? "";

if (!in_array($role, ["admin", "cashier"], true)) {
    http_response_code(403);
    exit("Access denied.");
}

$errors = [];

$customerCode = "";
$fullName = "";
$phone = "";
$email = "";
$address = "";
$taxPin = "";
$customerType = "RETAIL";
$creditLimit = "0.00";
$paymentTerms = "";
$notes = "";
$status = "active";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $customerCode = trim($_POST["customer_code"] ?? "");
    $fullName = trim($_POST["full_name"] ?? "");
    $phone = trim($_POST["phone"] ?? "");
    $email = trim($_POST["email"] ?? "");
    $address = trim($_POST["address"] ?? "");
    $taxPin = trim($_POST["tax_pin"] ?? "");
    $customerType = $_POST["customer_type"] ?? "RETAIL";
    $creditLimit = trim($_POST["credit_limit"] ?? "0");
    $paymentTerms = trim($_POST["payment_terms"] ?? "");
    $notes = trim($_POST["notes"] ?? "");
    $status = $_POST["status"] ?? "active";

    if ($customerCode === "") {
        $errors[] = "Customer code is required.";
    }

    if ($fullName === "") {
        $errors[] = "Customer full name is required.";
    }

    if ($email !== "" && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = "Enter a valid email address.";
    }

    if (!in_array($customerType, ["RETAIL", "WHOLESALE", "CREDIT"], true)) {
        $errors[] = "Select a valid customer type.";
    }

    if (!in_array($status, ["active", "inactive"], true)) {
        $errors[] = "Select a valid customer status.";
    }

    if (!is_numeric($creditLimit) || (float)$creditLimit < 0) {
        $errors[] = "Credit limit must be zero or greater.";
    }

    if ($customerType !== "CREDIT" && (float)$creditLimit > 0) {
        $errors[] = "A credit limit can only be set for a credit customer.";
    }

    if (!$errors) {
        try {
            $stmt = $pdo->prepare("
                INSERT INTO customers (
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
                    status
                ) VALUES (
                    :customer_code,
                    :full_name,
                    :phone,
                    :email,
                    :address,
                    :tax_pin,
                    :customer_type,
                    :credit_limit,
                    0,
                    :payment_terms,
                    :notes,
                    :status
                )
            ");

            $stmt->execute([
                ":customer_code" => $customerCode,
                ":full_name" => $fullName,
                ":phone" => $phone !== "" ? $phone : null,
                ":email" => $email !== "" ? $email : null,
                ":address" => $address !== "" ? $address : null,
                ":tax_pin" => $taxPin !== "" ? $taxPin : null,
                ":customer_type" => $customerType,
                ":credit_limit" => number_format((float)$creditLimit, 2, ".", ""),
                ":payment_terms" => $paymentTerms !== "" ? $paymentTerms : null,
                ":notes" => $notes !== "" ? $notes : null,
                ":status" => $status
            ]);

            header("Location: index.php?created=1");
            exit;

        } catch (PDOException $e) {
            if ($e->getCode() === "23000") {
                $errors[] = "That customer code already exists. Please use a different code.";
            } else {
                error_log("Add customer error: " . $e->getMessage());
                $errors[] = "Unable to save the customer. Check the PHP error log.";
            }
        }
    }
}

function customerEscape($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Add Customer</title>

<style>
* { box-sizing: border-box; }

body {
    margin: 0;
    padding: 24px;
    background: #f4f6f9;
    color: #202938;
    font-family: Arial, sans-serif;
}

.container { max-width: 1000px; margin: auto; }

.header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    margin-bottom: 20px;
}

h1 { margin: 0 0 6px; }

.panel {
    background: white;
    border: 1px solid #e1e6ed;
    border-radius: 10px;
    padding: 24px;
}

.form-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 18px;
}

.field.full { grid-column: 1 / -1; }

label {
    display: block;
    font-size: 13px;
    font-weight: bold;
    margin-bottom: 7px;
}

input, select, textarea {
    width: 100%;
    padding: 11px;
    border: 1px solid #ccd3dc;
    border-radius: 6px;
    font: inherit;
    background: white;
}

textarea { min-height: 90px; resize: vertical; }

.hint { color: #667085; font-size: 12px; margin-top: 6px; }

.actions {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-top: 24px;
}

button, .btn {
    display: inline-block;
    border: 0;
    border-radius: 6px;
    padding: 12px 16px;
    background: #155eef;
    color: white;
    text-decoration: none;
    font-weight: bold;
    cursor: pointer;
}

.btn-secondary { background: #475467; }

.errors {
    background: #fee4e2;
    color: #b42318;
    border-radius: 6px;
    padding: 14px 18px;
    margin-bottom: 18px;
}

.errors ul { margin-bottom: 0; }

@media (max-width: 650px) {
    body { padding: 12px; }
    .panel { padding: 16px; }
    .form-grid { grid-template-columns: 1fr; }
    .field.full { grid-column: auto; }
}
</style>
</head>
<body>

<div class="container">
    <div class="header">
        <div>
            <h1>Add Customer</h1>
            <div class="hint">Register a new customer.</div>
        </div>

        <a class="btn btn-secondary" href="index.php">Back to Customers</a>
    </div>

    <?php if ($errors): ?>
        <div class="errors">
            <strong>Please correct the following:</strong>
            <ul>
                <?php foreach ($errors as $error): ?>
                    <li><?= customerEscape($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <form method="POST" class="panel">
        <div class="form-grid">

            <div class="field">
                <label for="customer_code">Customer Code *</label>
                <input
                    id="customer_code"
                    name="customer_code"
                    maxlength="50"
                    value="<?= customerEscape($customerCode) ?>"
                    required
                >
                <div class="hint">Example: CUS-0001. Must be unique.</div>
            </div>

            <div class="field">
                <label for="full_name">Full Name *</label>
                <input
                    id="full_name"
                    name="full_name"
                    maxlength="150"
                    value="<?= customerEscape($fullName) ?>"
                    required
                >
            </div>

            <div class="field">
                <label for="phone">Phone Number</label>
                <input
                    id="phone"
                    name="phone"
                    type="tel"
                    maxlength="30"
                    value="<?= customerEscape($phone) ?>"
                >
            </div>

            <div class="field">
                <label for="email">Email Address</label>
                <input
                    id="email"
                    name="email"
                    type="email"
                    maxlength="100"
                    value="<?= customerEscape($email) ?>"
                >
            </div>

            <div class="field">
                <label for="customer_type">Customer Type *</label>
                <select id="customer_type" name="customer_type" required>
                    <option value="RETAIL" <?= $customerType === "RETAIL" ? "selected" : "" ?>>Retail</option>
                    <option value="WHOLESALE" <?= $customerType === "WHOLESALE" ? "selected" : "" ?>>Wholesale</option>
                    <option value="CREDIT" <?= $customerType === "CREDIT" ? "selected" : "" ?>>Credit</option>
                </select>
            </div>

            <div class="field">
                <label for="credit_limit">Credit Limit (KES)</label>
                <input
                    id="credit_limit"
                    name="credit_limit"
                    type="number"
                    min="0"
                    step="0.01"
                    value="<?= customerEscape($creditLimit) ?>"
                >
                <div class="hint">Applies only to credit customers.</div>
            </div>

            <div class="field">
                <label for="tax_pin">Tax PIN</label>
                <input
                    id="tax_pin"
                    name="tax_pin"
                    maxlength="50"
                    value="<?= customerEscape($taxPin) ?>"
                >
            </div>

            <div class="field">
                <label for="payment_terms">Payment Terms</label>
                <input
                    id="payment_terms"
                    name="payment_terms"
                    maxlength="100"
                    placeholder="Example: Due in 30 days"
                    value="<?= customerEscape($paymentTerms) ?>"
                >
            </div>

            <div class="field">
                <label for="status">Status *</label>
                <select id="status" name="status">
                    <option value="active" <?= $status === "active" ? "selected" : "" ?>>Active</option>
                    <option value="inactive" <?= $status === "inactive" ? "selected" : "" ?>>Inactive</option>
                </select>
            </div>

            <div class="field full">
                <label for="address">Address</label>
                <textarea id="address" name="address"><?= customerEscape($address) ?></textarea>
            </div>

            <div class="field full">
                <label for="notes">Notes</label>
                <textarea id="notes" name="notes"><?= customerEscape($notes) ?></textarea>
            </div>

        </div>

        <div class="actions">
            <button type="submit">Save Customer</button>
            <a class="btn btn-secondary" href="index.php">Cancel</a>
        </div>
    </form>
</div>

<script>
const customerType = document.getElementById("customer_type");
const creditLimit = document.getElementById("credit_limit");

function updateCreditLimit() {
    if (customerType.value !== "CREDIT") {
        creditLimit.value = "0.00";
        creditLimit.readOnly = true;
    } else {
        creditLimit.readOnly = false;
    }
}

customerType.addEventListener("change", updateCreditLimit);
updateCreditLimit();
</script>

</body>
</html>