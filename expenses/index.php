
<?php
require_once "../auth/check_auth.php";
require_once "../config/database.php";

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$isAdmin = ($_SESSION["role"] ?? "") === "admin";
$userId = $_SESSION["user_id"] ?? null;

$errors = [];
$success = "";

$categories = [
    "Rent",
    "Electricity",
    "Water",
    "Transport",
    "Salaries",
    "Internet",
    "Repairs and Maintenance",
    "Packaging",
    "Cleaning",
    "Bank Charges",
    "Other"
];

$paymentMethods = [
    "CASH" => "Cash",
    "MPESA" => "M-Pesa",
    "BANK_TRANSFER" => "Bank Transfer",
    "CARD" => "Card",
    "OTHER" => "Other"
];

$today = date("Y-m-d");
$fromDate = $_GET["from_date"] ?? date("Y-m-01");
$toDate = $_GET["to_date"] ?? $today;

// Save expense
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    if (!$isAdmin) {
        $errors[] = "Only administrators can record expenses.";
    } else {
        $expenseDate = $_POST["expense_date"] ?? $today;
        $category = trim($_POST["category"] ?? "");
        $description = trim($_POST["description"] ?? "");

        $serviceProviderName = trim(
            $_POST["service_provider_name"] ?? ""
        );
        $serviceProviderPhone = trim(
            $_POST["service_provider_phone"] ?? ""
        );
        $serviceProvided = trim(
            $_POST["service_provided"] ?? ""
        );

        $amount = $_POST["amount"] ?? "";
        $paymentMethod = $_POST["payment_method"] ?? "CASH";
        $reference = trim($_POST["reference_number"] ?? "");
        $notes = trim($_POST["notes"] ?? "");

        $dateObject = DateTime::createFromFormat(
            "!Y-m-d",
            $expenseDate
        );

        if (
            !$dateObject ||
            $dateObject->format("Y-m-d") !== $expenseDate
        ) {
            $errors[] = "Please enter a valid expense date.";
        }

        if (!in_array($category, $categories, true)) {
            $errors[] = "Please select a valid expense category.";
        }

        if ($description === "") {
            $errors[] = "Please enter an expense description.";
        }

        if (!is_numeric($amount) || (float)$amount <= 0) {
            $errors[] = "Amount must be greater than zero.";
        }

        if (strlen($serviceProviderName) > 150) {
            $errors[] = "Service provider name is too long.";
        }

        if (strlen($serviceProviderPhone) > 20) {
            $errors[] = "Service provider phone number is too long.";
        }

        if (
            $serviceProviderPhone !== "" &&
            !preg_match('/^[0-9+()\-\s]{7,20}$/', $serviceProviderPhone)
        ) {
            $errors[] = "Please enter a valid service provider phone number.";
        }

        if (strlen($serviceProvided) > 255) {
            $errors[] = "Service description is too long.";
        }

        if (!array_key_exists($paymentMethod, $paymentMethods)) {
            $errors[] = "Please select a valid payment method.";
        }

        if (!$errors) {
            try {
                $stmt = $pdo->prepare("
                    INSERT INTO expenses (
                        expense_date,
                        category,
                        description,
                        service_provider_name,
                        service_provider_phone,
                        service_provided,
                        amount,
                        payment_method,
                        reference_number,
                        notes,
                        created_by
                    ) VALUES (
                        :expense_date,
                        :category,
                        :description,
                        :service_provider_name,
                        :service_provider_phone,
                        :service_provided,
                        :amount,
                        :payment_method,
                        :reference_number,
                        :notes,
                        :created_by
                    )
                ");

                $stmt->execute([
                    ":expense_date" => $expenseDate,
                    ":category" => $category,
                    ":description" => $description,
                    ":service_provider_name" =>
                        $serviceProviderName !== ""
                            ? $serviceProviderName : null,
                    ":service_provider_phone" =>
                        $serviceProviderPhone !== ""
                            ? $serviceProviderPhone : null,
                    ":service_provided" =>
                        $serviceProvided !== ""
                            ? $serviceProvided : null,
                    ":amount" => round((float)$amount, 2),
                    ":payment_method" => $paymentMethod,
                    ":reference_number" =>
                        $reference !== "" ? $reference : null,
                    ":notes" => $notes !== "" ? $notes : null,
                    ":created_by" => $userId
                ]);

                header("Location: index.php?saved=1");
                exit;
            } catch (PDOException $e) {
                $errors[] =
                    "Could not save the expense. Please check the database and try again.";
            }
        }
    }
}

if (isset($_GET["saved"])) {
    $success = "Expense recorded successfully.";
}

// Load expense history
try {
    $stmt = $pdo->prepare("
        SELECT
            id,
            expense_date,
            category,
            description,
            service_provider_name,
            service_provider_phone,
            service_provided,
            amount,
            payment_method,
            reference_number,
            notes,
            created_at
        FROM expenses
        WHERE expense_date BETWEEN :from_date AND :to_date
        ORDER BY expense_date DESC, id DESC
    ");

    $stmt->execute([
        ":from_date" => $fromDate,
        ":to_date" => $toDate
    ]);

    $expenses = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(amount), 0)
        FROM expenses
        WHERE expense_date BETWEEN :from_date AND :to_date
    ");

    $stmt->execute([
        ":from_date" => $fromDate,
        ":to_date" => $toDate
    ]);

    $totalExpenses = (float)$stmt->fetchColumn();
} catch (PDOException $e) {
    $expenses = [];
    $totalExpenses = 0;
    $errors[] =
        "Could not load expenses. Please verify that the expenses table and new columns exist.";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Expenses | Inventory Management System</title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 24px;
            background: #f3f6fb;
            color: #1e293b;
            font-family: Arial, sans-serif;
        }

        .container {
            max-width: 1400px;
            margin: auto;
        }

        .header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            flex-wrap: wrap;
            margin-bottom: 22px;
        }

        h1 {
            margin: 0 0 8px;
        }

        .muted {
            color: #64748b;
            margin: 0;
        }

        .back {
            color: #2563eb;
            text-decoration: none;
            font-weight: bold;
        }

        .card {
            background: white;
            border-radius: 12px;
            padding: 22px;
            margin-bottom: 22px;
            box-shadow: 0 3px 14px rgba(0,0,0,.05);
        }

        .total-card {
            background: #ecfdf5;
            border: 1px solid #bbf7d0;
        }

        .total {
            font-size: 28px;
            font-weight: bold;
            color: #047857;
            margin-top: 8px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 16px;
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
            font-weight: bold;
            font-size: 14px;
        }

        input, select, textarea {
            width: 100%;
            padding: 11px;
            border: 1px solid #cbd5e1;
            border-radius: 7px;
            font-size: 14px;
            background: white;
        }

        textarea {
            resize: vertical;
            min-height: 75px;
        }

        button {
            border: none;
            border-radius: 7px;
            padding: 12px 18px;
            cursor: pointer;
            background: #2563eb;
            color: white;
            font-weight: bold;
        }

        button:hover {
            background: #1d4ed8;
        }

        .message {
            padding: 12px 15px;
            border-radius: 7px;
            margin-bottom: 15px;
        }

        .success {
            background: #dcfce7;
            color: #166534;
        }

        .error {
            background: #fee2e2;
            color: #991b1b;
        }

        .filter {
            display: flex;
            gap: 12px;
            align-items: end;
            flex-wrap: wrap;
        }

        .filter .field {
            min-width: 170px;
        }

        .table-wrap {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 1150px;
        }

        th, td {
            padding: 12px;
            border-bottom: 1px solid #e2e8f0;
            text-align: left;
            vertical-align: top;
        }

        th {
            background: #f8fafc;
            font-size: 13px;
        }

        .amount {
            text-align: right;
            font-weight: bold;
            white-space: nowrap;
        }

        .empty {
            text-align: center;
            color: #64748b;
            padding: 25px;
        }

        @media (max-width: 650px) {
            body {
                padding: 12px;
            }

            .form-grid {
                grid-template-columns: 1fr;
            }

            .full {
                grid-column: auto;
            }

            .card {
                padding: 16px;
            }
        }
    </style>
</head>
<body>
<div class="container">

    <div class="header">
        <div>
            <h1>💰 Expense Management</h1>
            <p class="muted">Record and track business expenses.</p>
        </div>

        <a class="back" href="../dashboard/index.php">
            ← Back to Dashboard
        </a>
    </div>

    <?php if ($success): ?>
        <div class="message success">
            <?= htmlspecialchars($success) ?>
        </div>
    <?php endif; ?>

    <?php foreach ($errors as $error): ?>
        <div class="message error">
            <?= htmlspecialchars($error) ?>
        </div>
    <?php endforeach; ?>

    <div class="card total-card">
        <div>Total Expenses for Selected Period</div>
        <div class="total">
            KSh <?= number_format($totalExpenses, 2) ?>
        </div>
        <p class="muted">
            <?= htmlspecialchars($fromDate) ?> to
            <?= htmlspecialchars($toDate) ?>
        </p>
    </div>

    <?php if ($isAdmin): ?>
        <div class="card">
            <h2>Record New Expense</h2>
            <p class="muted">
                Enter the expense details and service provider information if applicable.
            </p>
            <br>

            <form method="POST">
                <div class="form-grid">

                    <div class="field">
                        <label for="expense_date">Expense Date *</label>
                        <input
                            type="date"
                            id="expense_date"
                            name="expense_date"
                            value="<?= htmlspecialchars($today) ?>"
                            required
                        >
                    </div>

                    <div class="field">
                        <label for="category">Category *</label>
                        <select id="category" name="category" required>
                            <option value="">Select category</option>
                            <?php foreach ($categories as $category): ?>
                                <option value="<?= htmlspecialchars($category) ?>">
                                    <?= htmlspecialchars($category) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="field full">
                        <label for="description">Description *</label>
                        <input
                            type="text"
                            id="description"
                            name="description"
                            maxlength="255"
                            placeholder="e.g. Repair of shop equipment"
                            required
                        >
                    </div>

                    <div class="field">
                        <label for="service_provider_name">
                            Service Provider Name
                        </label>
                        <input
                            type="text"
                            id="service_provider_name"
                            name="service_provider_name"
                            maxlength="150"
                            placeholder="Name of the person"
                        >
                    </div>

                    <div class="field">
                        <label for="service_provider_phone">
                            Service Provider Phone
                        </label>
                        <input
                            type="tel"
                            id="service_provider_phone"
                            name="service_provider_phone"
                            maxlength="20"
                            placeholder="e.g. 0712345678"
                        >
                    </div>

                    <div class="field full">
                        <label for="service_provided">Service Provided</label>
                        <input
                            type="text"
                            id="service_provided"
                            name="service_provided"
                            maxlength="255"
                            placeholder="e.g. Electrical repair, plumbing, transport"
                        >
                    </div>

                    <div class="field">
                        <label for="amount">Amount (KSh) *</label>
                        <input
                            type="number"
                            id="amount"
                            name="amount"
                            min="0.01"
                            step="0.01"
                            placeholder="0.00"
                            required
                        >
                    </div>

                    <div class="field">
                        <label for="payment_method">Payment Method *</label>
                        <select id="payment_method" name="payment_method" required>
                            <?php foreach ($paymentMethods as $value => $label): ?>
                                <option value="<?= htmlspecialchars($value) ?>">
                                    <?= htmlspecialchars($label) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="field">
                        <label for="reference_number">Reference Number</label>
                        <input
                            type="text"
                            id="reference_number"
                            name="reference_number"
                            maxlength="100"
                            placeholder="Receipt or transaction number"
                        >
                    </div>

                    <div class="field full">
                        <label for="notes">Notes</label>
                        <textarea
                            id="notes"
                            name="notes"
                            placeholder="Additional information (optional)"
                        ></textarea>
                    </div>

                    <div class="field full">
                        <button type="submit">Save Expense</button>
                    </div>

                </div>
            </form>
        </div>
    <?php endif; ?>

    <div class="card">
        <h2>Expense History</h2>

        <form method="GET" class="filter">
            <div class="field">
                <label for="from_date">From Date</label>
                <input
                    type="date"
                    id="from_date"
                    name="from_date"
                    value="<?= htmlspecialchars($fromDate) ?>"
                    required
                >
            </div>

            <div class="field">
                <label for="to_date">To Date</label>
                <input
                    type="date"
                    id="to_date"
                    name="to_date"
                    value="<?= htmlspecialchars($toDate) ?>"
                    required
                >
            </div>

            <button type="submit">Filter</button>
        </form>

        <br>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Category</th>
                        <th>Description</th>
                        <th>Service Provider</th>
                        <th>Phone Number</th>
                        <th>Service Provided</th>
                        <th>Payment Method</th>
                        <th>Reference</th>
                        <th class="amount">Amount (KSh)</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$expenses): ?>
                    <tr>
                        <td colspan="9" class="empty">
                            No expenses found for this period.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($expenses as $expense): ?>
                        <tr>
                            <td>
                                <?= htmlspecialchars($expense["expense_date"]) ?>
                            </td>
                            <td>
                                <?= htmlspecialchars($expense["category"]) ?>
                            </td>
                            <td>
                                <?= htmlspecialchars($expense["description"]) ?>
                            </td>
                            <td>
                                <?= htmlspecialchars(
                                    $expense["service_provider_name"] ?? "-"
                                ) ?>
                            </td>
                            <td>
                                <?= htmlspecialchars(
                                    $expense["service_provider_phone"] ?? "-"
                                ) ?>
                            </td>
                            <td>
                                <?= htmlspecialchars(
                                    $expense["service_provided"] ?? "-"
                                ) ?>
                            </td>
                            <td>
                                <?= htmlspecialchars(
                                    $paymentMethods[$expense["payment_method"]]
                                    ?? $expense["payment_method"]
                                ) ?>
                            </td>
                            <td>
                                <?= htmlspecialchars(
                                    $expense["reference_number"] ?? "-"
                                ) ?>
                            </td>
                            <td class="amount">
                                <?= number_format(
                                    (float)$expense["amount"],
                                    2
                                ) ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

</div>
</body>
</html>
