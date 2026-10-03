<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";


// =====================================================
// HANDLE ADD CATEGORY
// =====================================================

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["add_category"])) {

    // Only admin can add categories
    if ($_SESSION["role"] !== "admin") {
        header("Location: index.php?error=permission");
        exit;
    }

    $name = trim($_POST["name"] ?? "");
    $description = trim($_POST["description"] ?? "");

    if ($name === "") {
        header("Location: index.php?error=empty");
        exit;
    }

    // Check if category already exists
    $check = $pdo->prepare(
        "SELECT id FROM categories WHERE name = :name LIMIT 1"
    );

    $check->execute([
        ":name" => $name
    ]);

    if ($check->fetch()) {
        header("Location: index.php?error=exists");
        exit;
    }

    // Insert category
    $stmt = $pdo->prepare(
        "INSERT INTO categories (name, description)
         VALUES (:name, :description)"
    );

    $stmt->execute([
        ":name" => $name,
        ":description" => $description !== "" ? $description : null
    ]);

    header("Location: index.php?success=added");
    exit;
}


// =====================================================
// HANDLE EDIT CATEGORY
// =====================================================

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["edit_category"])) {

    // Only admin can edit categories
    if ($_SESSION["role"] !== "admin") {
        header("Location: index.php?error=permission");
        exit;
    }

    $id = (int) ($_POST["id"] ?? 0);
    $name = trim($_POST["name"] ?? "");
    $description = trim($_POST["description"] ?? "");
    $status = $_POST["status"] ?? "active";

    if ($id <= 0 || $name === "") {
        header("Location: index.php?error=invalid");
        exit;
    }

    if (!in_array($status, ["active", "inactive"], true)) {
        $status = "active";
    }

    // Check duplicate category name
    $check = $pdo->prepare(
        "SELECT id
         FROM categories
         WHERE name = :name
         AND id != :id
         LIMIT 1"
    );

    $check->execute([
        ":name" => $name,
        ":id" => $id
    ]);

    if ($check->fetch()) {
        header("Location: index.php?error=exists");
        exit;
    }

    // Update category
    $stmt = $pdo->prepare(
        "UPDATE categories
         SET name = :name,
             description = :description,
             status = :status
         WHERE id = :id"
    );

    $stmt->execute([
        ":name" => $name,
        ":description" => $description !== "" ? $description : null,
        ":status" => $status,
        ":id" => $id
    ]);

    header("Location: index.php?success=updated");
    exit;
}


// =====================================================
// HANDLE DELETE CATEGORY
// =====================================================

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["delete_category"])) {

    // Only admin can delete categories
    if ($_SESSION["role"] !== "admin") {
        header("Location: index.php?error=permission");
        exit;
    }

    $id = (int) ($_POST["id"] ?? 0);

    if ($id <= 0) {
        header("Location: index.php?error=invalid");
        exit;
    }

    $stmt = $pdo->prepare(
        "DELETE FROM categories WHERE id = :id"
    );

    $stmt->execute([
        ":id" => $id
    ]);

    header("Location: index.php?success=deleted");
    exit;
}


// =====================================================
// SEARCH CATEGORIES
// =====================================================

$search = trim($_GET["search"] ?? "");

if ($search !== "") {

    $stmt = $pdo->prepare(
        "SELECT *
         FROM categories
         WHERE name LIKE :search
            OR description LIKE :search
         ORDER BY id DESC"
    );

    $stmt->execute([
        ":search" => "%" . $search . "%"
    ]);

} else {

    $stmt = $pdo->query(
        "SELECT *
         FROM categories
         ORDER BY id DESC"
    );
}

$categories = $stmt->fetchAll();


// =====================================================
// GET CATEGORY FOR EDITING
// =====================================================

$editCategory = null;

if (isset($_GET["edit"])) {

    $editId = (int) $_GET["edit"];

    if ($editId > 0) {

        $stmt = $pdo->prepare(
            "SELECT *
             FROM categories
             WHERE id = :id
             LIMIT 1"
        );

        $stmt->execute([
            ":id" => $editId
        ]);

        $editCategory = $stmt->fetch();
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Categories | Inventory Management System</title>

    <style>

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: Arial, sans-serif;
            background: #f4f6f8;
            color: #333;
        }

        .page-container {
            min-height: 100vh;
        }

        .topbar {
            background: #ffffff;
            padding: 20px 30px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-bottom: 1px solid #e5e7eb;
        }

        .topbar h1 {
            font-size: 25px;
            color: #222;
            margin-bottom: 5px;
        }

        .topbar p {
            color: #777;
            font-size: 14px;
        }

        .user-info {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .user-avatar {
            width: 42px;
            height: 42px;
            background: #4f46e5;
            color: white;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: bold;
        }

        .user-details strong {
            display: block;
            font-size: 14px;
        }

        .user-details span {
            font-size: 12px;
            color: #777;
        }

        .content {
            padding: 30px;
        }

        .page-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 25px;
        }

        .page-header h2 {
            font-size: 22px;
        }

        .page-header p {
            color: #777;
            margin-top: 5px;
        }

        .btn {
            border: none;
            padding: 11px 18px;
            border-radius: 6px;
            cursor: pointer;
            font-size: 14px;
            text-decoration: none;
            display: inline-block;
        }

        .btn-primary {
            background: #4f46e5;
            color: white;
        }

        .btn-primary:hover {
            background: #4338ca;
        }

        .btn-secondary {
            background: #6b7280;
            color: white;
        }

        .btn-edit {
            background: #2563eb;
            color: white;
        }

        .btn-delete {
            background: #dc2626;
            color: white;
        }

        .btn:hover {
            opacity: 0.9;
        }

        .message {
            padding: 14px 18px;
            border-radius: 6px;
            margin-bottom: 20px;
            font-size: 14px;
        }

        .success {
            background: #dcfce7;
            color: #166534;
        }

        .error {
            background: #fee2e2;
            color: #991b1b;
        }

        .form-card {
            background: white;
            padding: 25px;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.06);
            margin-bottom: 25px;
        }

        .form-card h3 {
            margin-bottom: 20px;
            font-size: 18px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: 1fr 2fr 150px auto;
            gap: 15px;
            align-items: end;
        }

        .form-group label {
            display: block;
            margin-bottom: 7px;
            font-weight: bold;
            font-size: 13px;
        }

        .form-group input,
        .form-group textarea,
        .form-group select {
            width: 100%;
            padding: 11px;
            border: 1px solid #d1d5db;
            border-radius: 6px;
            font-size: 14px;
            outline: none;
        }

        .form-group input:focus,
        .form-group textarea:focus,
        .form-group select:focus {
            border-color: #4f46e5;
        }

        .search-card {
            background: white;
            padding: 20px;
            border-radius: 10px;
            margin-bottom: 20px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.06);
        }

        .search-form {
            display: flex;
            gap: 10px;
        }

        .search-form input {
            flex: 1;
            padding: 12px;
            border: 1px solid #d1d5db;
            border-radius: 6px;
            outline: none;
        }

        .table-card {
            background: white;
            border-radius: 10px;
            overflow: hidden;
            box-shadow: 0 2px 8px rgba(0,0,0,0.06);
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        th {
            background: #f9fafb;
            text-align: left;
            padding: 15px;
            font-size: 13px;
            color: #555;
            border-bottom: 1px solid #e5e7eb;
        }

        td {
            padding: 15px;
            border-bottom: 1px solid #f0f0f0;
            font-size: 14px;
        }

        tr:last-child td {
            border-bottom: none;
        }

        .status {
            padding: 5px 10px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
        }

        .status-active {
            background: #dcfce7;
            color: #166534;
        }

        .status-inactive {
            background: #fee2e2;
            color: #991b1b;
        }

        .actions {
            display: flex;
            gap: 7px;
        }

        .empty {
            text-align: center;
            padding: 50px;
            color: #777;
        }

        .back-link {
            display: inline-block;
            margin-bottom: 20px;
            color: #4f46e5;
            text-decoration: none;
            font-size: 14px;
        }

        @media (max-width: 900px) {

            .form-grid {
                grid-template-columns: 1fr;
            }

            .topbar {
                flex-direction: column;
                align-items: flex-start;
                gap: 15px;
            }

            .search-form {
                flex-direction: column;
            }

            .table-card {
                overflow-x: auto;
            }

            table {
                min-width: 750px;
            }

            .content {
                padding: 20px;
            }

        }

    </style>

</head>


<body>


<div class="page-container">


    <!-- TOP BAR -->

    <header class="topbar">

        <div>

            <h1>Categories</h1>

            <p>
                Manage your product categories
            </p>

        </div>


        <div class="user-info">

            <div class="user-avatar">

                <?php
                echo strtoupper(
                    substr($_SESSION["full_name"], 0, 1)
                );
                ?>

            </div>


            <div class="user-details">

                <strong>
                    <?php
                    echo htmlspecialchars(
                        $_SESSION["full_name"]
                    );
                    ?>
                </strong>

                <span>
                    <?php
                    echo ucfirst(
                        htmlspecialchars($_SESSION["role"])
                    );
                    ?>
                </span>

            </div>

        </div>

    </header>



    <!-- CONTENT -->

    <main class="content">


        <a href="../dashboard/index.php" class="back-link">
            ← Back to Dashboard
        </a>


        <!-- MESSAGES -->

        <?php if (isset($_GET["success"])): ?>

            <div class="message success">

                <?php if ($_GET["success"] === "added"): ?>

                    Category added successfully.

                <?php elseif ($_GET["success"] === "updated"): ?>

                    Category updated successfully.

                <?php elseif ($_GET["success"] === "deleted"): ?>

                    Category deleted successfully.

                <?php endif; ?>

            </div>

        <?php endif; ?>


        <?php if (isset($_GET["error"])): ?>

            <div class="message error">

                <?php if ($_GET["error"] === "empty"): ?>

                    Please enter a category name.

                <?php elseif ($_GET["error"] === "exists"): ?>

                    A category with this name already exists.

                <?php elseif ($_GET["error"] === "permission"): ?>

                    You do not have permission to perform this action.

                <?php else: ?>

                    Invalid request.

                <?php endif; ?>

            </div>

        <?php endif; ?>



        <!-- ADD / EDIT FORM -->

        <?php if ($_SESSION["role"] === "admin"): ?>

            <div class="form-card">

                <?php if ($editCategory): ?>

                    <h3>Edit Category</h3>

                    <form method="POST" action="index.php">

                        <input
                            type="hidden"
                            name="id"
                            value="<?php echo $editCategory["id"]; ?>"
                        >

                        <div class="form-grid">


                            <div class="form-group">

                                <label>
                                    Category Name
                                </label>

                                <input
                                    type="text"
                                    name="name"
                                    value="<?php echo htmlspecialchars($editCategory["name"]); ?>"
                                    required
                                >

                            </div>


                            <div class="form-group">

                                <label>
                                    Description
                                </label>

                                <input
                                    type="text"
                                    name="description"
                                    value="<?php echo htmlspecialchars($editCategory["description"] ?? ""); ?>"
                                >

                            </div>


                            <div class="form-group">

                                <label>
                                    Status
                                </label>

                                <select name="status">

                                    <option
                                        value="active"
                                        <?php echo $editCategory["status"] === "active" ? "selected" : ""; ?>
                                    >
                                        Active
                                    </option>

                                    <option
                                        value="inactive"
                                        <?php echo $editCategory["status"] === "inactive" ? "selected" : ""; ?>
                                    >
                                        Inactive
                                    </option>

                                </select>

                            </div>


                            <div>

                                <button
                                    type="submit"
                                    name="edit_category"
                                    class="btn btn-primary"
                                >
                                    Update
                                </button>

                                <a
                                    href="index.php"
                                    class="btn btn-secondary"
                                >
                                    Cancel
                                </a>

                            </div>


                        </div>

                    </form>


                <?php else: ?>


                    <h3>Add New Category</h3>


                    <form method="POST" action="index.php">

                        <div class="form-grid">


                            <div class="form-group">

                                <label>
                                    Category Name
                                </label>

                                <input
                                    type="text"
                                    name="name"
                                    placeholder="e.g. Beverages"
                                    required
                                >

                            </div>


                            <div class="form-group">

                                <label>
                                    Description
                                </label>

                                <input
                                    type="text"
                                    name="description"
                                    placeholder="Category description"
                                >

                            </div>


                            <div></div>


                            <div>

                                <button
                                    type="submit"
                                    name="add_category"
                                    class="btn btn-primary"
                                >
                                    + Add Category
                                </button>

                            </div>


                        </div>

                    </form>

                <?php endif; ?>

            </div>

        <?php endif; ?>



        <!-- SEARCH -->

        <div class="search-card">

            <form
                method="GET"
                action="index.php"
                class="search-form"
            >

                <input
                    type="text"
                    name="search"
                    placeholder="Search categories..."
                    value="<?php echo htmlspecialchars($search); ?>"
                >

                <button
                    type="submit"
                    class="btn btn-primary"
                >
                    🔍 Search
                </button>


                <?php if ($search !== ""): ?>

                    <a
                        href="index.php"
                        class="btn btn-secondary"
                    >
                        Clear
                    </a>

                <?php endif; ?>

            </form>

        </div>



        <!-- CATEGORY TABLE -->

        <div class="table-card">

            <?php if (count($categories) > 0): ?>

                <table>

                    <thead>

                        <tr>

                            <th>
                                #
                            </th>

                            <th>
                                Category Name
                            </th>

                            <th>
                                Description
                            </th>

                            <th>
                                Status
                            </th>

                            <th>
                                Created
                            </th>

                            <?php if ($_SESSION["role"] === "admin"): ?>

                                <th>
                                    Actions
                                </th>

                            <?php endif; ?>

                        </tr>

                    </thead>


                    <tbody>

                        <?php foreach ($categories as $category): ?>

                            <tr>

                                <td>
                                    <?php echo $category["id"]; ?>
                                </td>


                                <td>

                                    <strong>
                                        <?php
                                        echo htmlspecialchars(
                                            $category["name"]
                                        );
                                        ?>
                                    </strong>

                                </td>


                                <td>

                                    <?php

                                    echo htmlspecialchars(
                                        $category["description"] ?? "-"
                                    );

                                    ?>

                                </td>


                                <td>

                                    <?php if ($category["status"] === "active"): ?>

                                        <span class="status status-active">
                                            Active
                                        </span>

                                    <?php else: ?>

                                        <span class="status status-inactive">
                                            Inactive
                                        </span>

                                    <?php endif; ?>

                                </td>


                                <td>

                                    <?php
                                    echo date(
                                        "d M Y",
                                        strtotime($category["created_at"])
                                    );
                                    ?>

                                </td>


                                <?php if ($_SESSION["role"] === "admin"): ?>

                                    <td>

                                        <div class="actions">


                                            <a
                                                href="index.php?edit=<?php echo $category["id"]; ?>"
                                                class="btn btn-edit"
                                            >
                                                Edit
                                            </a>


                                            <form
                                                method="POST"
                                                action="index.php"
                                                onsubmit="return confirm('Are you sure you want to delete this category?');"
                                            >

                                                <input
                                                    type="hidden"
                                                    name="id"
                                                    value="<?php echo $category["id"]; ?>"
                                                >

                                                <button
                                                    type="submit"
                                                    name="delete_category"
                                                    class="btn btn-delete"
                                                >
                                                    Delete
                                                </button>

                                            </form>


                                        </div>

                                    </td>

                                <?php endif; ?>


                            </tr>

                        <?php endforeach; ?>

                    </tbody>

                </table>


            <?php else: ?>

                <div class="empty">

                    <h3>No Categories Found</h3>

                    <p>
                        Add your first category to get started.
                    </p>

                </div>

            <?php endif; ?>

        </div>


    </main>

</div>


</body>

</html>