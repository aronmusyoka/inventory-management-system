
<?php
require_once "../auth/check_auth.php";
require_once "../config/database.php";

$role = $_SESSION["role"] ?? "";

if (!in_array($role, ["admin", "cashier"], true)) {
    http_response_code(403);
    exit("Access denied.");
}

$search = trim($_GET["search"] ?? "");
$status = strtolower(trim($_GET["status"] ?? "active"));

if (!in_array($status, ["active", "inactive", "all"], true)) {
    $status = "active";
}

$sql = "
    SELECT
        id,
        customer_code,
        full_name,
        phone,
        email,
        customer_type,
        credit_limit,
        current_balance,
        status,
        created_at
    FROM customers
    WHERE 1 = 1
";

$params = [];

if ($search !== "") {
    $sql .= "
        AND (
            customer_code LIKE :code
            OR full_name LIKE :name
            OR phone LIKE :phone
            OR email LIKE :email
        )
    ";

    $term = "%" . $search . "%";

    $params[":code"] = $term;
    $params[":name"] = $term;
    $params[":phone"] = $term;
    $params[":email"] = $term;
}

if ($status !== "all") {
    $sql .= " AND status = :status";
    $params[":status"] = $status;
}

$sql .= " ORDER BY full_name ASC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$customers = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Customers</title>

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
    max-width: 1250px;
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
    margin-bottom: 20px;
    overflow: hidden;
}

.filters {
    display: grid;
    grid-template-columns: minmax(180px, 1fr) 180px auto;
    gap: 12px;
    align-items: end;
    padding: 18px;
}

label {
    display: block;
    font-weight: bold;
    font-size: 13px;
    margin-bottom: 7px;
}

input,
select {
    width: 100%;
    padding: 10px;
    min-height: 40px;
    border: 1px solid #ccd3dc;
    border-radius: 6px;
    background: white;
}

button,
.btn {
    display: inline-block;
    border: 0;
    border-radius: 6px;
    padding: 11px 15px;
    background: #155eef;
    color: white;
    font-weight: bold;
    text-decoration: none;
    cursor: pointer;
    font-size: 13px;
}

.btn:hover,
button:hover {
    opacity: 0.88;
}

.btn-secondary {
    background: #475467;
}

.btn-light {
    background: #e9eef5;
    color: #253247;
}

.btn-edit {
    background: #2563eb;
    padding: 7px 12px;
}

.actions {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    align-items: center;
}

.table-wrap {
    overflow-x: auto;
}

table {
    width: 100%;
    min-width: 1050px;
    border-collapse: collapse;
}

th,
td {
    padding: 13px 14px;
    border-bottom: 1px solid #edf0f4;
    text-align: left;
    font-size: 13px;
}

th {
    background: #f8fafc;
    color: #475467;
}

tbody tr:hover {
    background: #f8fafc;
}

.badge {
    display: inline-block;
    padding: 5px 9px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: bold;
}

.active {
    background: #dcfae6;
    color: #067647;
}

.inactive {
    background: #fee4e2;
    color: #b42318;
}

.empty {
    padding: 35px;
    text-align: center;
    color: #667085;
}

@media (max-width: 700px) {
    body {
        padding: 12px;
    }

    .filters {
        grid-template-columns: 1fr;
    }
}
</style>
</head>

<body>
<div class="container">

    <div class="header">
        <div>
            <h1>Customers</h1>
            <div class="muted">
                Search and manage your customer records.
            </div>
        </div>

        <div class="actions">
            <a class="btn btn-secondary" href="../pos/index.php">
                Back to POS
            </a>

            <a class="btn" href="add.php">
                + Add Customer
            </a>
        </div>
    </div>

    <?php if (isset($_GET["created"])): ?>
        <div class="panel" style="padding: 14px; color: #067647;">
            Customer added successfully.
        </div>
    <?php endif; ?>

    <?php if (isset($_GET["updated"])): ?>
        <div class="panel" style="padding: 14px; color: #067647;">
            Customer updated successfully.
        </div>
    <?php endif; ?>

    <form method="GET" class="panel filters">
        <div>
            <label for="search">Search customers</label>
            <input
                type="search"
                id="search"
                name="search"
                placeholder="Name, code, phone or email"
                value="<?= htmlspecialchars($search, ENT_QUOTES, "UTF-8") ?>"
            >
        </div>

        <div>
            <label for="status">Customer status</label>
            <select name="status" id="status">
                <option value="active"
                    <?= $status === "active" ? "selected" : "" ?>>
                    Active
                </option>

                <option value="inactive"
                    <?= $status === "inactive" ? "selected" : "" ?>>
                    Inactive
                </option>

                <option value="all"
                    <?= $status === "all" ? "selected" : "" ?>>
                    All customers
                </option>
            </select>
        </div>

        <div class="actions">
            <button type="submit">Search</button>
            <a class="btn btn-light" href="index.php">Reset</a>
        </div>
    </form>

    <section class="panel">
        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th>Customer Code</th>
                    <th>Full Name</th>
                    <th>Phone</th>
                    <th>Email</th>
                    <th>Type</th>
                    <th>Credit Limit (KES)</th>
                    <th>Current Balance (KES)</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
                </thead>

                <tbody>
                <?php if (!$customers): ?>
                    <tr>
                        <td colspan="9" class="empty">
                            No customers found. Click
                            <strong>Add Customer</strong> to register one.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($customers as $customer): ?>
                    <tr>
                        <td>
                            <?= htmlspecialchars(
                                $customer["customer_code"],
                                ENT_QUOTES,
                                "UTF-8"
                            ) ?>
                        </td>

                        <td>
                            <?= htmlspecialchars(
                                $customer["full_name"],
                                ENT_QUOTES,
                                "UTF-8"
                            ) ?>
                        </td>

                        <td>

                         <a
                                href="view.php?id=<?= (int)$customer["id"] ?>"
                               style="color:#155eef;font-weight:bold;text-decoration:none;"
                          >
                            <?= htmlspecialchars(
                                $customer["phone"] ?? "-",
                                ENT_QUOTES,
                                "UTF-8"
                            ) ?>
                            </a>
                        </td>

                        <td>
                            <?= htmlspecialchars(
                                $customer["email"] ?? "-",
                                ENT_QUOTES,
                                "UTF-8"
                            ) ?>
                        </td>

                        <td>
                            <?= htmlspecialchars(
                                $customer["customer_type"],
                                ENT_QUOTES,
                                "UTF-8"
                            ) ?>
                        </td>

                        <td>
                            <?= number_format(
                                (float)$customer["credit_limit"],
                                2
                            ) ?>
                        </td>

                        <td>
                            <?= number_format(
                                (float)$customer["current_balance"],
                                2
                            ) ?>
                        </td>

                        <td>
                            <span class="badge <?= strtolower($customer["status"]) ?>">
                                <?= htmlspecialchars(
                                    ucfirst($customer["status"]),
                                    ENT_QUOTES,
                                    "UTF-8"
                                ) ?>
                            </span>
                        </td>

                        <td>
                            <a
                                class="btn btn-edit"
                                href="edit.php?id=<?= (int)$customer["id"] ?>"
                            >
                                Edit
                            </a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <div class="muted">
        <?= count($customers) ?> customer(s) displayed.
    </div>

</div>
</body>
</html>

