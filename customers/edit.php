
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

$errors = [];

try {
    $stmt = $pdo->prepare("SELECT * FROM customers WHERE id = ?");
    $stmt->execute([$customerId]);
    $customer = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$customer) {
        header("Location: index.php");
        exit;
    }
} catch (PDOException $e) {
    error_log("Load customer error: " . $e->getMessage());
    exit("Unable to load customer details.");
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $customerCode = trim($_POST["customer_code"] ?? "");
    $fullName = trim($_POST["full_name"] ?? "");
    $phone = trim($_POST["phone"] ?? "");
    $email = trim($_POST["email"] ?? "");
    $address = trim($_POST["address"] ?? "");
    $taxPin = trim($_POST["tax_pin"] ?? "");
    $customerType = $_POST["customer_type"] ?? "RETAIL";
    $creditLimit = $_POST["credit_limit"] ?? "0";
    $paymentTerms = trim($_POST["payment_terms"] ?? "");
    $notes = trim($_POST["notes"] ?? "");
    $status = $_POST["status"] ?? "active";

    if ($customerCode === "") {
        $errors[] = "Customer code is required.";
    }

    if ($fullName === "") {
        $errors[] = "Customer name is required.";
    }

    if ($email !== "" && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = "Enter a valid email address.";
    }

    if (!in_array($customerType, ["RETAIL", "WHOLESALE", "CREDIT"], true)) {
        $errors[] = "Invalid customer type.";
    }

    if (!in_array($status, ["active", "inactive"], true)) {
        $errors[] = "Invalid customer status.";
    }

    if (!is_numeric($creditLimit) || (float)$creditLimit < 0) {
        $errors[] = "Credit limit must be zero or greater.";
    }

    if ($customerType !== "CREDIT") {
        $creditLimit = "0";
    }

    if (!$errors) {
        try {
            $stmt = $pdo->prepare("
                UPDATE customers
                SET customer_code = ?,
                    full_name = ?,
                    phone = ?,
                    email = ?,
                    address = ?,
                    tax_pin = ?,
                    customer_type = ?,
                    credit_limit = ?,
                    payment_terms = ?,
                    notes = ?,
                    status = ?
                WHERE id = ?
            ");

            $stmt->execute([
                $customerCode,
                $fullName,
                $phone !== "" ? $phone : null,
                $email !== "" ? $email : null,
                $address !== "" ? $address : null,
                $taxPin !== "" ? $taxPin : null,
                $customerType,
                (float)$creditLimit,
                $paymentTerms !== "" ? $paymentTerms : null,
                $notes !== "" ? $notes : null,
                $status,
                $customerId
            ]);

            header("Location: index.php?updated=1");
            exit;

        } catch (PDOException $e) {
            error_log("Update customer error: " . $e->getMessage());

            if ($e->getCode() === "23000") {
                $errors[] = "That customer code is already in use.";
            } else {
                $errors[] = "Unable to update customer. Please try again.";
            }
        }
    }

    $customer = array_merge($customer, [
        "customer_code" => $customerCode,
        "full_name" => $fullName,
        "phone" => $phone,
        "email" => $email,
        "address" => $address,
        "tax_pin" => $taxPin,
        "customer_type" => $customerType,
        "credit_limit" => $creditLimit,
        "payment_terms" => $paymentTerms,
        "notes" => $notes,
        "status" => $status
    ]);
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Customer</title>
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 25px;
            background: #f3f4f6;
            color: #1f2937;
            font-family: Arial, sans-serif;
        }
        .container {
            max-width: 850px;
            margin: auto;
            padding: 25px;
            background: #fff;
            border-radius: 10px;
            box-shadow: 0 3px 12px rgba(0,0,0,.08);
        }
        h2 { margin-top: 0; }
        .grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 16px;
        }
        .field { margin-bottom: 14px; }
        label {
            display: block;
            margin-bottom: 6px;
            font-weight: bold;
        }
        input, select, textarea {
            width: 100%;
            padding: 10px;
            border: 1px solid #d1d5db;
            border-radius: 5px;
            font: inherit;
        }
        textarea { min-height: 80px; resize: vertical; }
        .full { grid-column: 1 / -1; }
        .errors {
            padding: 12px 18px;
            background: #fee2e2;
            border-radius: 6px;
            color: #991b1b;
            margin-bottom: 18px;
        }
        .actions {
            display: flex;
            gap: 10px;
            margin-top: 20px;
        }
        .btn {
            display: inline-block;
            border: 0;
            border-radius: 5px;
            padding: 11px 16px;
            text-decoration: none;
            cursor: pointer;
            font-weight: bold;
        }
        .save { background: #2563eb; color: #fff; }
        .cancel { background: #e5e7eb; color: #111827; }
        @media (max-width: 600px) {
            body { padding: 10px; }
            .container { padding: 16px; }
            .grid { grid-template-columns: 1fr; }
            .full { grid-column: auto; }
        }
    </style>
</head>
<body>
<div class="container">
    <h2>Edit Customer</h2>
    <p>Update the customer details below.</p>

    <?php if ($errors): ?>
        <div class="errors">
            <ul>
                <?php foreach ($errors as $error): ?>
                    <li><?= e($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <form method="POST">
        <div class="grid">
            <div class="field">
                <label for="customer_code">Customer Code *</label>
                <input id="customer_code" name="customer_code"
                       value="<?= e($customer["customer_code"]) ?>" required>
            </div>

            <div class="field">
                <label for="full_name">Customer Name *</label>
                <input id="full_name" name="full_name"
                       value="<?= e($customer["full_name"]) ?>" required>
            </div>

            <div class="field">
                <label for="phone">Phone</label>
                <input id="phone" name="phone"
                       value="<?= e($customer["phone"]) ?>">
            </div>

            <div class="field">
                <label for="email">Email</label>
                <input id="email" type="email" name="email"
                       value="<?= e($customer["email"]) ?>">
            </div>

            <div class="field full">
                <label for="address">Address</label>
                <input id="address" name="address"
                       value="<?= e($customer["address"]) ?>">
            </div>

            <div class="field">
                <label for="tax_pin">Tax PIN</label>
                <input id="tax_pin" name="tax_pin"
                       value="<?= e($customer["tax_pin"]) ?>">
            </div>

            <div class="field">
                <label for="customer_type">Customer Type</label>
                <select id="customer_type" name="customer_type">
                    <?php foreach (["RETAIL", "WHOLESALE", "CREDIT"] as $type): ?>
                        <option value="<?= e($type) ?>"
                            <?= $customer["customer_type"] === $type ? "selected" : "" ?>>
                            <?= e($type) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="field">
                <label for="credit_limit">Credit Limit (KSh)</label>
                <input id="credit_limit" type="number" step="0.01" min="0"
                       name="credit_limit"
                       value="<?= e($customer["credit_limit"]) ?>">
            </div>

            <div class="field">
                <label for="payment_terms">Payment Terms</label>
                <input id="payment_terms" name="payment_terms"
                       placeholder="e.g. 30 days"
                       value="<?= e($customer["payment_terms"]) ?>">
            </div>

            <div class="field full">
                <label for="notes">Notes</label>
                <textarea id="notes" name="notes"><?= e($customer["notes"]) ?></textarea>
            </div>

            <div class="field">
                <label for="status">Status</label>
                <select id="status" name="status">
                    <option value="active"
                        <?= $customer["status"] === "active" ? "selected" : "" ?>>
                        Active
                    </option>
                    <option value="inactive"
                        <?= $customer["status"] === "inactive" ? "selected" : "" ?>>
                        Inactive
                    </option>
                </select>
            </div>
        </div>

        <div class="actions">
            <button class="btn save" type="submit">Update Customer</button>
            <a class="btn cancel" href="index.php">Cancel</a>
        </div>
    </form>
</div>

<script>
const typeSelect = document.getElementById("customer_type");
const creditLimit = document.getElementById("credit_limit");

function updateCreditLimit() {
    const isCredit = typeSelect.value === "CREDIT";
    creditLimit.readOnly = !isCredit;

    if (!isCredit) {
        creditLimit.value = "0.00";
    }
}

typeSelect.addEventListener("change", updateCreditLimit);
updateCreditLimit();
</script>
</body>
</html>

