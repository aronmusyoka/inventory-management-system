```php
<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";

$is_admin = isset($_SESSION["role"]) && $_SESSION["role"] === "admin";

$message = "";
$message_type = "";

/*
|--------------------------------------------------------------------------
| CSRF TOKEN
|--------------------------------------------------------------------------
*/

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$csrf_token = $_SESSION["csrf_token"];


/*
|--------------------------------------------------------------------------
| HELPER FUNCTIONS
|--------------------------------------------------------------------------
*/

function valid_supplier_status($status)
{
    return in_array($status, ["active", "inactive"], true);
}


/*
|--------------------------------------------------------------------------
| ADD SUPPLIER
|--------------------------------------------------------------------------
*/

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["add_supplier"])) {

    if (!$is_admin) {
        die("Access denied.");
    }

    if (!hash_equals($csrf_token, $_POST["csrf_token"] ?? "")) {
        $message = "Invalid security token. Please try again.";
        $message_type = "error";
    } else {

        $supplier_name = trim($_POST["supplier_name"] ?? "");
        $contact_person = trim($_POST["contact_person"] ?? "");
        $phone = trim($_POST["phone"] ?? "");
        $email = trim($_POST["email"] ?? "");
        $address = trim($_POST["address"] ?? "");
        $tax_pin = trim($_POST["tax_pin"] ?? "");
        $payment_terms = trim($_POST["payment_terms"] ?? "");
        $description = trim($_POST["description"] ?? "");
        $status = $_POST["status"] ?? "active";

        if ($supplier_name === "") {

            $message = "Supplier name is required.";
            $message_type = "error";

        } elseif (!valid_supplier_status($status)) {

            $message = "Invalid supplier status.";
            $message_type = "error";

        } elseif ($email !== "" && !filter_var($email, FILTER_VALIDATE_EMAIL)) {

            $message = "Please enter a valid email address.";
            $message_type = "error";

        } else {

            try {

                /*
                | Check for duplicate supplier name
                */
                $check = $pdo->prepare(
                    "SELECT id
                     FROM suppliers
                     WHERE LOWER(TRIM(supplier_name)) = LOWER(TRIM(:supplier_name))
                     LIMIT 1"
                );

                $check->execute([
                    ":supplier_name" => $supplier_name
                ]);

                if ($check->fetch()) {

                    $message = "A supplier with this name already exists.";
                    $message_type = "error";

                } else {

                    $sql = "INSERT INTO suppliers
                            (
                                supplier_name,
                                contact_person,
                                phone,
                                email,
                                address,
                                tax_pin,
                                payment_terms,
                                description,
                                status
                            )
                            VALUES
                            (
                                :supplier_name,
                                :contact_person,
                                :phone,
                                :email,
                                :address,
                                :tax_pin,
                                :payment_terms,
                                :description,
                                :status
                            )";

                    $stmt = $pdo->prepare($sql);

                    $stmt->execute([
                        ":supplier_name" => $supplier_name,
                        ":contact_person" => $contact_person,
                        ":phone" => $phone,
                        ":email" => $email !== "" ? $email : null,
                        ":address" => $address !== "" ? $address : null,
                        ":tax_pin" => $tax_pin !== "" ? $tax_pin : null,
                        ":payment_terms" => $payment_terms !== "" ? $payment_terms : null,
                        ":description" => $description !== "" ? $description : null,
                        ":status" => $status
                    ]);

                    $message = "Supplier added successfully.";
                    $message_type = "success";
                }

            } catch (PDOException $e) {

                $message = "Error adding supplier.";
                $message_type = "error";
            }
        }
    }
}


/*
|--------------------------------------------------------------------------
| UPDATE SUPPLIER
|--------------------------------------------------------------------------
*/

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["update_supplier"])) {

    if (!$is_admin) {
        die("Access denied.");
    }

    if (!hash_equals($csrf_token, $_POST["csrf_token"] ?? "")) {

        $message = "Invalid security token. Please try again.";
        $message_type = "error";

    } else {

        $id = (int)($_POST["id"] ?? 0);

        $supplier_name = trim($_POST["supplier_name"] ?? "");
        $contact_person = trim($_POST["contact_person"] ?? "");
        $phone = trim($_POST["phone"] ?? "");
        $email = trim($_POST["email"] ?? "");
        $address = trim($_POST["address"] ?? "");
        $tax_pin = trim($_POST["tax_pin"] ?? "");
        $payment_terms = trim($_POST["payment_terms"] ?? "");
        $description = trim($_POST["description"] ?? "");
        $status = $_POST["status"] ?? "active";

        if ($id <= 0) {

            $message = "Invalid supplier.";
            $message_type = "error";

        } elseif ($supplier_name === "") {

            $message = "Supplier name is required.";
            $message_type = "error";

        } elseif (!valid_supplier_status($status)) {

            $message = "Invalid supplier status.";
            $message_type = "error";

        } elseif ($email !== "" && !filter_var($email, FILTER_VALIDATE_EMAIL)) {

            $message = "Please enter a valid email address.";
            $message_type = "error";

        } else {

            try {

                /*
                | Confirm supplier exists
                */
                $check_supplier = $pdo->prepare(
                    "SELECT id
                     FROM suppliers
                     WHERE id = :id
                     LIMIT 1"
                );

                $check_supplier->execute([
                    ":id" => $id
                ]);

                if (!$check_supplier->fetch()) {

                    $message = "Supplier not found.";
                    $message_type = "error";

                } else {

                    /*
                    | Check duplicate supplier name excluding current supplier
                    */
                    $check_duplicate = $pdo->prepare(
                        "SELECT id
                         FROM suppliers
                         WHERE LOWER(TRIM(supplier_name)) = LOWER(TRIM(:supplier_name))
                         AND id <> :id
                         LIMIT 1"
                    );

                    $check_duplicate->execute([
                        ":supplier_name" => $supplier_name,
                        ":id" => $id
                    ]);

                    if ($check_duplicate->fetch()) {

                        $message = "Another supplier already uses this name.";
                        $message_type = "error";

                    } else {

                        $sql = "UPDATE suppliers
                                SET
                                    supplier_name = :supplier_name,
                                    contact_person = :contact_person,
                                    phone = :phone,
                                    email = :email,
                                    address = :address,
                                    tax_pin = :tax_pin,
                                    payment_terms = :payment_terms,
                                    description = :description,
                                    status = :status
                                WHERE id = :id";

                        $stmt = $pdo->prepare($sql);

                        $stmt->execute([
                            ":supplier_name" => $supplier_name,
                            ":contact_person" => $contact_person,
                            ":phone" => $phone,
                            ":email" => $email !== "" ? $email : null,
                            ":address" => $address !== "" ? $address : null,
                            ":tax_pin" => $tax_pin !== "" ? $tax_pin : null,
                            ":payment_terms" => $payment_terms !== "" ? $payment_terms : null,
                            ":description" => $description !== "" ? $description : null,
                            ":status" => $status,
                            ":id" => $id
                        ]);

                        $message = "Supplier updated successfully.";
                        $message_type = "success";
                    }
                }

            } catch (PDOException $e) {

                $message = "Error updating supplier.";
                $message_type = "error";
            }
        }
    }
}


/*
|--------------------------------------------------------------------------
| DELETE SUPPLIER
|--------------------------------------------------------------------------
*/

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["delete_supplier"])) {

    if (!$is_admin) {
        die("Access denied.");
    }

    if (!hash_equals($csrf_token, $_POST["csrf_token"] ?? "")) {

        $message = "Invalid security token. Please try again.";
        $message_type = "error";

    } else {

        $id = (int)($_POST["id"] ?? 0);

        if ($id <= 0) {

            $message = "Invalid supplier.";
            $message_type = "error";

        } else {

            try {

                /*
                | Confirm supplier exists
                */
                $check = $pdo->prepare(
                    "SELECT id, supplier_name
                     FROM suppliers
                     WHERE id = :id
                     LIMIT 1"
                );

                $check->execute([
                    ":id" => $id
                ]);

                $supplier_to_delete = $check->fetch(PDO::FETCH_ASSOC);

                if (!$supplier_to_delete) {

                    $message = "Supplier not found.";
                    $message_type = "error";

                } else {

                    $stmt = $pdo->prepare(
                        "DELETE FROM suppliers
                         WHERE id = :id"
                    );

                    $stmt->execute([
                        ":id" => $id
                    ]);

                    $message = "Supplier deleted successfully.";
                    $message_type = "success";
                }

            } catch (PDOException $e) {

                /*
                | Usually caused by a foreign-key relationship
                | from purchasing records or another module.
                */
                if ($e->getCode() === "23000") {

                    $message = "This supplier cannot be deleted because it is already being used by another record. Deactivate the supplier instead.";
                    $message_type = "error";

                } else {

                    $message = "Error deleting supplier.";
                    $message_type = "error";
                }
            }
        }
    }
}


/*
|--------------------------------------------------------------------------
| SEARCH
|--------------------------------------------------------------------------
*/

$search = trim($_GET["search"] ?? "");

if ($search !== "") {

    $stmt = $pdo->prepare(
        "SELECT *
         FROM suppliers
         WHERE supplier_name LIKE :search
            OR contact_person LIKE :search
            OR phone LIKE :search
            OR email LIKE :search
            OR tax_pin LIKE :search
            OR payment_terms LIKE :search
            OR address LIKE :search
         ORDER BY id DESC"
    );

    $stmt->execute([
        ":search" => "%" . $search . "%"
    ]);

} else {

    $stmt = $pdo->query(
        "SELECT *
         FROM suppliers
         ORDER BY id DESC"
    );
}

$suppliers = $stmt->fetchAll(PDO::FETCH_ASSOC);

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Suppliers - Inventory Management System</title>

    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, sans-serif;
            background: #f4f6f9;
            color: #333;
        }

        .container {
            width: 95%;
            max-width: 1400px;
            margin: 30px auto;
        }

        .header {
            background: #ffffff;
            padding: 20px;
            border-radius: 10px;
            margin-bottom: 20px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
        }

        .header h1 {
            margin: 0;
            font-size: 28px;
        }

        .header p {
            margin: 5px 0 0;
            color: #777;
        }

        .back-btn {
            text-decoration: none;
            background: #333;
            color: white;
            padding: 10px 15px;
            border-radius: 6px;
        }

        .message {
            padding: 14px;
            border-radius: 6px;
            margin-bottom: 20px;
        }

        .success {
            background: #d4edda;
            color: #155724;
        }

        .error {
            background: #f8d7da;
            color: #721c24;
        }

        .card {
            background: white;
            padding: 20px;
            border-radius: 10px;
            margin-bottom: 20px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.05);
        }

        .card h2 {
            margin-top: 0;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 15px;
        }

        .form-group {
            display: flex;
            flex-direction: column;
        }

        .form-group.full {
            grid-column: 1 / -1;
        }

        label {
            margin-bottom: 6px;
            font-weight: bold;
        }

        input,
        select,
        textarea {
            padding: 11px;
            border: 1px solid #ccc;
            border-radius: 6px;
            font-size: 14px;
        }

        textarea {
            min-height: 90px;
            resize: vertical;
        }

        .btn {
            border: none;
            padding: 10px 15px;
            border-radius: 6px;
            cursor: pointer;
            font-size: 14px;
        }

        .btn-primary {
            background: #007bff;
            color: white;
        }

        .btn-warning {
            background: #ffc107;
            color: #212529;
        }

        .btn-danger {
            background: #dc3545;
            color: white;
        }

        .btn-secondary {
            background: #6c757d;
            color: white;
        }

        .search-box {
            display: flex;
            gap: 10px;
            margin-bottom: 20px;
        }

        .search-box input {
            flex: 1;
        }

        .table-container {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 1100px;
        }

        th,
        td {
            padding: 12px;
            border-bottom: 1px solid #eee;
            text-align: left;
            vertical-align: top;
        }

        th {
            background: #f8f9fa;
        }

        .status {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
        }

        .status-active {
            background: #d4edda;
            color: #155724;
        }

        .status-inactive {
            background: #f8d7da;
            color: #721c24;
        }

        .actions {
            display: flex;
            gap: 6px;
        }

        .actions form {
            display: inline;
        }

        .modal {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(0,0,0,0.6);
            padding: 30px;
            overflow: auto;
            z-index: 9999;
        }

        .modal-content {
            background: white;
            max-width: 800px;
            margin: 30px auto;
            padding: 25px;
            border-radius: 10px;
        }

        .modal-content h2 {
            margin-top: 0;
        }

        @media (max-width: 900px) {

            .form-grid {
                grid-template-columns: 1fr;
            }

            .header {
                flex-direction: column;
                align-items: flex-start;
            }

            .search-box {
                flex-direction: column;
            }
        }

    </style>

</head>

<body>

<div class="container">

    <div class="header">

        <div>

            <h1>🚚 Suppliers</h1>

            <p>
                Manage your suppliers and supplier information.
            </p>

        </div>

        <a
            href="../dashboard/index.php"
            class="back-btn"
        >
            ← Dashboard
        </a>

    </div>


    <?php if ($message !== ""): ?>

        <div class="message <?= htmlspecialchars($message_type) ?>">

            <?= htmlspecialchars($message) ?>

        </div>

    <?php endif; ?>


    <?php if ($is_admin): ?>

    <div class="card">

        <h2>➕ Add Supplier</h2>

        <form method="POST">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= htmlspecialchars($csrf_token) ?>"
            >

            <div class="form-grid">

                <div class="form-group">

                    <label>Supplier Name *</label>

                    <input
                        type="text"
                        name="supplier_name"
                        maxlength="150"
                        required
                    >

                </div>


                <div class="form-group">

                    <label>Contact Person</label>

                    <input
                        type="text"
                        name="contact_person"
                        maxlength="100"
                    >

                </div>


                <div class="form-group">

                    <label>Phone Number</label>

                    <input
                        type="text"
                        name="phone"
                        maxlength="50"
                    >

                </div>


                <div class="form-group">

                    <label>Email</label>

                    <input
                        type="email"
                        name="email"
                        maxlength="100"
                    >

                </div>


                <div class="form-group">

                    <label>Tax / PIN Number</label>

                    <input
                        type="text"
                        name="tax_pin"
                        maxlength="100"
                    >

                </div>


                <div class="form-group">

                    <label>Payment Terms</label>

                    <select name="payment_terms">

                        <option value="">
                            Select Terms
                        </option>

                        <option value="Cash">
                            Cash
                        </option>

                        <option value="7 Days">
                            7 Days
                        </option>

                        <option value="14 Days">
                            14 Days
                        </option>

                        <option value="30 Days">
                            30 Days
                        </option>

                        <option value="60 Days">
                            60 Days
                        </option>

                        <option value="90 Days">
                            90 Days
                        </option>

                    </select>

                </div>


                <div class="form-group full">

                    <label>Address</label>

                    <input
                        type="text"
                        name="address"
                        maxlength="255"
                    >

                </div>


                <div class="form-group">

                    <label>Status</label>

                    <select name="status">

                        <option value="active">
                            Active
                        </option>

                        <option value="inactive">
                            Inactive
                        </option>

                    </select>

                </div>


                <div class="form-group full">

                    <label>Description</label>

                    <textarea
                        name="description"
                    ></textarea>

                </div>

            </div>

            <br>

            <button
                type="submit"
                name="add_supplier"
                class="btn btn-primary"
            >
                Add Supplier
            </button>

        </form>

    </div>

    <?php endif; ?>


    <div class="card">

        <h2>🔍 Search Suppliers</h2>

        <form
            method="GET"
            class="search-box"
        >

            <input
                type="text"
                name="search"
                placeholder="Search by supplier, contact, phone, email, PIN, terms or address..."
                value="<?= htmlspecialchars($search) ?>"
            >

            <button
                type="submit"
                class="btn btn-primary"
            >
                Search
            </button>

            <a
                href="index.php"
                class="btn btn-secondary"
                style="text-decoration:none;"
            >
                Clear
            </a>

        </form>


        <div class="table-container">

            <table>

                <thead>

                    <tr>

                        <th>ID</th>

                        <th>Supplier</th>

                        <th>Contact Person</th>

                        <th>Phone</th>

                        <th>Email</th>

                        <th>Tax/PIN</th>

                        <th>Payment Terms</th>

                        <th>Address</th>

                        <th>Status</th>

                        <?php if ($is_admin): ?>

                            <th>Actions</th>

                        <?php endif; ?>

                    </tr>

                </thead>


                <tbody>

                <?php if (count($suppliers) > 0): ?>

                    <?php foreach ($suppliers as $supplier): ?>

                        <tr>

                            <td>
                                <?= (int)$supplier["id"] ?>
                            </td>

                            <td>

                                <strong>
                                    <?= htmlspecialchars($supplier["supplier_name"]) ?>
                                </strong>

                            </td>

                            <td>
                                <?= htmlspecialchars($supplier["contact_person"] ?? "") ?>
                            </td>

                            <td>
                                <?= htmlspecialchars($supplier["phone"] ?? "") ?>
                            </td>

                            <td>
                                <?= htmlspecialchars($supplier["email"] ?? "") ?>
                            </td>

                            <td>
                                <?= htmlspecialchars($supplier["tax_pin"] ?? "") ?>
                            </td>

                            <td>
                                <?= htmlspecialchars($supplier["payment_terms"] ?? "") ?>
                            </td>

                            <td>
                                <?= htmlspecialchars($supplier["address"] ?? "") ?>
                            </td>

                            <td>

                                <?php if ($supplier["status"] === "active"): ?>

                                    <span class="status status-active">
                                        Active
                                    </span>

                                <?php else: ?>

                                    <span class="status status-inactive">
                                        Inactive
                                    </span>

                                <?php endif; ?>

                            </td>


                            <?php if ($is_admin): ?>

                            <td>

                                <div class="actions">

                                    <button
                                        type="button"
                                        class="btn btn-warning"
                                        onclick='editSupplier(
                                            <?= (int)$supplier["id"] ?>,
                                            <?= json_encode($supplier["supplier_name"]) ?>,
                                            <?= json_encode($supplier["contact_person"] ?? "") ?>,
                                            <?= json_encode($supplier["phone"] ?? "") ?>,
                                            <?= json_encode($supplier["email"] ?? "") ?>,
                                            <?= json_encode($supplier["address"] ?? "") ?>,
                                            <?= json_encode($supplier["tax_pin"] ?? "") ?>,
                                            <?= json_encode($supplier["payment_terms"] ?? "") ?>,
                                            <?= json_encode($supplier["description"] ?? "") ?>,
                                            <?= json_encode($supplier["status"]) ?>
                                        )'
                                    >
                                        Edit
                                    </button>


                                    <form
                                        method="POST"
                                        onsubmit="return confirm('Are you sure you want to delete this supplier?');"
                                    >

                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= htmlspecialchars($csrf_token) ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="id"
                                            value="<?= (int)$supplier["id"] ?>"
                                        >

                                        <button
                                            type="submit"
                                            name="delete_supplier"
                                            class="btn btn-danger"
                                        >
                                            Delete
                                        </button>

                                    </form>

                                </div>

                            </td>

                            <?php endif; ?>

                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>

                        <td
                            colspan="<?= $is_admin ? 10 : 9 ?>"
                            style="text-align:center;"
                        >

                            No suppliers found.

                        </td>

                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

</div>


<?php if ($is_admin): ?>

<div
    id="editModal"
    class="modal"
>

    <div class="modal-content">

        <h2>✏️ Edit Supplier</h2>

        <form method="POST">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= htmlspecialchars($csrf_token) ?>"
            >

            <input
                type="hidden"
                name="id"
                id="edit_id"
            >

            <div class="form-grid">

                <div class="form-group">

                    <label>Supplier Name *</label>

                    <input
                        type="text"
                        name="supplier_name"
                        id="edit_supplier_name"
                        maxlength="150"
                        required
                    >

                </div>


                <div class="form-group">

                    <label>Contact Person</label>

                    <input
                        type="text"
                        name="contact_person"
                        id="edit_contact_person"
                        maxlength="100"
                    >

                </div>


                <div class="form-group">

                    <label>Phone Number</label>

                    <input
                        type="text"
                        name="phone"
                        id="edit_phone"
                        maxlength="50"
                    >

                </div>


                <div class="form-group">

                    <label>Email</label>

                    <input
                        type="email"
                        name="email"
                        id="edit_email"
                        maxlength="100"
                    >

                </div>


                <div class="form-group">

                    <label>Tax / PIN Number</label>

                    <input
                        type="text"
                        name="tax_pin"
                        id="edit_tax_pin"
                        maxlength="100"
                    >

                </div>


                <div class="form-group">

                    <label>Payment Terms</label>

                    <select
                        name="payment_terms"
                        id="edit_payment_terms"
                    >

                        <option value="">
                            Select Terms
                        </option>

                        <option value="Cash">
                            Cash
                        </option>

                        <option value="7 Days">
                            7 Days
                        </option>

                        <option value="14 Days">
                            14 Days
                        </option>

                        <option value="30 Days">
                            30 Days
                        </option>

                        <option value="60 Days">
                            60 Days
                        </option>

                        <option value="90 Days">
                            90 Days
                        </option>

                    </select>

                </div>


                <div class="form-group full">

                    <label>Address</label>

                    <input
                        type="text"
                        name="address"
                        id="edit_address"
                        maxlength="255"
                    >

                </div>


                <div class="form-group">

                    <label>Status</label>

                    <select
                        name="status"
                        id="edit_status"
                    >

                        <option value="active">
                            Active
                        </option>

                        <option value="inactive">
                            Inactive
                        </option>

                    </select>

                </div>


                <div class="form-group full">

                    <label>Description</label>

                    <textarea
                        name="description"
                        id="edit_description"
                    ></textarea>

                </div>

            </div>

            <br>

            <button
                type="submit"
                name="update_supplier"
                class="btn btn-primary"
            >
                Update Supplier
            </button>

            <button
                type="button"
                class="btn btn-secondary"
                onclick="closeEdit()"
            >
                Cancel
            </button>

        </form>

    </div>

</div>


<script>

function editSupplier(
    id,
    supplierName,
    contactPerson,
    phone,
    email,
    address,
    taxPin,
    paymentTerms,
    description,
    status
) {

    document.getElementById("edit_id").value = id;

    document.getElementById("edit_supplier_name").value =
        supplierName || "";

    document.getElementById("edit_contact_person").value =
        contactPerson || "";

    document.getElementById("edit_phone").value =
        phone || "";

    document.getElementById("edit_email").value =
        email || "";

    document.getElementById("edit_address").value =
        address || "";

    document.getElementById("edit_tax_pin").value =
        taxPin || "";

    document.getElementById("edit_payment_terms").value =
        paymentTerms || "";

    document.getElementById("edit_description").value =
        description || "";

    document.getElementById("edit_status").value =
        status || "active";

    document.getElementById("editModal").style.display = "block";
}


function closeEdit() {

    document.getElementById("editModal").style.display = "none";
}


/*
|--------------------------------------------------------------------------
| CLOSE MODAL WHEN CLICKING OUTSIDE
|--------------------------------------------------------------------------
*/

window.onclick = function(event) {

    const modal = document.getElementById("editModal");

    if (event.target === modal) {

        closeEdit();
    }
};


/*
|--------------------------------------------------------------------------
| ESCAPE KEY CLOSES MODAL
|--------------------------------------------------------------------------
*/

document.addEventListener("keydown", function(event) {

    if (event.key === "Escape") {

        closeEdit();
    }
});

</script>

<?php endif; ?>

</body>

</html>
```
