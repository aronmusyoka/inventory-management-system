```php
<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";


/*
|--------------------------------------------------------------------------
| FILTERS
|--------------------------------------------------------------------------
*/

$movement_type = trim($_GET["movement_type"] ?? "");
$product_id    = (int)($_GET["product_id"] ?? 0);
$batch_id      = (int)($_GET["batch_id"] ?? 0);
$date_from     = trim($_GET["date_from"] ?? "");
$date_to       = trim($_GET["date_to"] ?? "");
$search        = trim($_GET["search"] ?? "");


/*
|--------------------------------------------------------------------------
| PAGINATION
|--------------------------------------------------------------------------
*/

$perPage = 50;

$page = (int)($_GET["page"] ?? 1);

if ($page < 1) {
    $page = 1;
}


/*
|--------------------------------------------------------------------------
| MOVEMENT TYPES
|--------------------------------------------------------------------------
*/

$movementTypes = [
    "IN"               => "Stock In",
    "OUT"              => "Stock Out",
    "ADJUSTMENT"       => "Stock Adjustment",
    "DAMAGED"          => "Damaged Goods",
    "EXPIRED"          => "Expired Goods",
    "LOST"             => "Lost Goods",
    "CUSTOMER_RETURN"  => "Customer Return",
    "SUPPLIER_RETURN"  => "Supplier Return",
    "OPENING_STOCK"    => "Opening Stock",
    "STOCK_COUNT"      => "Stock Count",
    "RECONCILIATION"   => "Stock Reconciliation"
];


/*
|--------------------------------------------------------------------------
| PRODUCTS FOR FILTER
|--------------------------------------------------------------------------
*/

$productStmt = $pdo->query(
    "SELECT
        id,
        product_name,
        sku
     FROM products
     ORDER BY product_name ASC"
);

$products = $productStmt->fetchAll();


/*
|--------------------------------------------------------------------------
| BATCHES FOR FILTER
|--------------------------------------------------------------------------
*/

$batchStmt = $pdo->query(
    "SELECT
        pe.id,
        pe.product_id,
        pe.batch_number,
        pe.expiry_date,
        p.product_name,
        p.sku
     FROM product_expiry pe
     INNER JOIN products p
        ON pe.product_id = p.id
     ORDER BY
        p.product_name ASC,
        pe.batch_number ASC"
);

$batches = $batchStmt->fetchAll();


/*
|--------------------------------------------------------------------------
| BUILD WHERE CLAUSE
|--------------------------------------------------------------------------
*/

$where = "WHERE 1 = 1";

$params = [];


/*
|--------------------------------------------------------------------------
| MOVEMENT TYPE
|--------------------------------------------------------------------------
*/

if (
    $movement_type !== ""
    && isset($movementTypes[$movement_type])
) {

    $where .= "
        AND sm.movement_type = :movement_type
    ";

    $params[":movement_type"] = $movement_type;
}


/*
|--------------------------------------------------------------------------
| PRODUCT
|--------------------------------------------------------------------------
*/

if ($product_id > 0) {

    $where .= "
        AND sm.product_id = :product_id
    ";

    $params[":product_id"] = $product_id;
}


/*
|--------------------------------------------------------------------------
| BATCH
|--------------------------------------------------------------------------
*/

if ($batch_id > 0) {

    $where .= "
        AND sm.batch_id = :batch_id
    ";

    $params[":batch_id"] = $batch_id;
}


/*
|--------------------------------------------------------------------------
| DATE FROM
|--------------------------------------------------------------------------
*/

if ($date_from !== "") {

    $where .= "
        AND DATE(sm.created_at) >= :date_from
    ";

    $params[":date_from"] = $date_from;
}


/*
|--------------------------------------------------------------------------
| DATE TO
|--------------------------------------------------------------------------
*/

if ($date_to !== "") {

    $where .= "
        AND DATE(sm.created_at) <= :date_to
    ";

    $params[":date_to"] = $date_to;
}


/*
|--------------------------------------------------------------------------
| GENERAL SEARCH
|--------------------------------------------------------------------------
|
| Searches:
| - Reference number
| - Product name
| - SKU
| - Batch number
| - Reason
| - Notes
| - User
|
*/

if ($search !== "") {

    $where .= "
        AND (
            sm.reference_number LIKE :search_reference
            OR p.product_name LIKE :search_product
            OR p.sku LIKE :search_sku
            OR pe.batch_number LIKE :search_batch
            OR sm.reason LIKE :search_reason
            OR sm.notes LIKE :search_notes
            OR u.full_name LIKE :search_user
        )
    ";

    $searchValue = "%" . $search . "%";

    $params[":search_reference"] = $searchValue;
    $params[":search_product"]   = $searchValue;
    $params[":search_sku"]       = $searchValue;
    $params[":search_batch"]     = $searchValue;
    $params[":search_reason"]    = $searchValue;
    $params[":search_notes"]     = $searchValue;
    $params[":search_user"]      = $searchValue;
}


/*
|--------------------------------------------------------------------------
| COUNT TOTAL RECORDS
|--------------------------------------------------------------------------
*/

$countSql = "
    SELECT COUNT(*)
    FROM stock_movements sm

    INNER JOIN products p
        ON sm.product_id = p.id

    INNER JOIN users u
        ON sm.created_by = u.id

    LEFT JOIN product_expiry pe
        ON sm.batch_id = pe.id

    $where
";

$countStmt = $pdo->prepare($countSql);

$countStmt->execute($params);

$totalRecords = (int)$countStmt->fetchColumn();


/*
|--------------------------------------------------------------------------
| PAGINATION CALCULATION
|--------------------------------------------------------------------------
*/

$totalPages = max(
    1,
    (int)ceil($totalRecords / $perPage)
);

if ($page > $totalPages) {
    $page = $totalPages;
}

$offset = ($page - 1) * $perPage;


/*
|--------------------------------------------------------------------------
| FETCH HISTORY
|--------------------------------------------------------------------------
*/

$sql = "
    SELECT
        sm.id,
        sm.movement_type,
        sm.quantity,
        sm.stock_before,
        sm.stock_after,
        sm.reason,
        sm.notes,
        sm.reference_number,
        sm.created_at,

        p.product_name,
        p.sku,

        pe.id AS batch_id,
        pe.batch_number,
        pe.expiry_date,
        pe.status AS batch_status,

        u.full_name

    FROM stock_movements sm

    INNER JOIN products p
        ON sm.product_id = p.id

    INNER JOIN users u
        ON sm.created_by = u.id

    LEFT JOIN product_expiry pe
        ON sm.batch_id = pe.id

    $where

    ORDER BY sm.id DESC

    LIMIT :limit OFFSET :offset
";


$stmt = $pdo->prepare($sql);


/*
|--------------------------------------------------------------------------
| BIND FILTER PARAMETERS
|--------------------------------------------------------------------------
*/

foreach ($params as $key => $value) {

    $stmt->bindValue(
        $key,
        $value
    );
}


/*
|--------------------------------------------------------------------------
| BIND PAGINATION
|--------------------------------------------------------------------------
*/

$stmt->bindValue(
    ":limit",
    $perPage,
    PDO::PARAM_INT
);

$stmt->bindValue(
    ":offset",
    $offset,
    PDO::PARAM_INT
);


$stmt->execute();

$history = $stmt->fetchAll();


/*
|--------------------------------------------------------------------------
| MOVEMENT LABEL
|--------------------------------------------------------------------------
*/

function movementLabel($type)
{
    $labels = [
        "IN"              => "Stock In",
        "OUT"             => "Stock Out",
        "ADJUSTMENT"      => "Stock Adjustment",
        "DAMAGED"         => "Damaged Goods",
        "EXPIRED"         => "Expired Goods",
        "LOST"            => "Lost Goods",
        "CUSTOMER_RETURN" => "Customer Return",
        "SUPPLIER_RETURN" => "Supplier Return",
        "OPENING_STOCK"   => "Opening Stock",
        "STOCK_COUNT"     => "Stock Count",
        "RECONCILIATION"  => "Stock Reconciliation"
    ];

    return $labels[$type] ?? $type;
}


/*
|--------------------------------------------------------------------------
| MOVEMENT CSS CLASS
|--------------------------------------------------------------------------
*/

function movementClass($type)
{
    $classes = [
        "IN"              => "movement-in",
        "OUT"             => "movement-out",
        "ADJUSTMENT"      => "movement-adjustment",
        "DAMAGED"         => "movement-danger",
        "EXPIRED"         => "movement-danger",
        "LOST"            => "movement-danger",
        "CUSTOMER_RETURN" => "movement-return",
        "SUPPLIER_RETURN" => "movement-return",
        "OPENING_STOCK"   => "movement-opening",
        "STOCK_COUNT"     => "movement-count",
        "RECONCILIATION"  => "movement-reconciliation"
    ];

    return $classes[$type] ?? "";
}


/*
|--------------------------------------------------------------------------
| PAGINATION URL
|--------------------------------------------------------------------------
*/

function pageUrl($page)
{
    $query = $_GET;

    $query["page"] = $page;

    return "stock_history.php?" .
        http_build_query($query);
}

?>

<!DOCTYPE html>

<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Stock History</title>


    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, Helvetica, sans-serif;
            background: #f4f6f8;
            color: #222;
        }

        .container {
            width: 95%;
            max-width: 1600px;
            margin: 30px auto;
        }


        /* HEADER */

        .header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 25px;
        }

        .header h1 {
            margin: 0;
        }

        .header p {
            margin-top: 8px;
            color: #666;
        }

        .back-btn {
            text-decoration: none;
            background: #222;
            color: white;
            padding: 10px 18px;
            border-radius: 5px;
        }


        /* FILTER */

        .filter-section {
            background: white;
            padding: 25px;
            border-radius: 8px;
            margin-bottom: 25px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
        }

        .filter-section h2 {
            margin-top: 0;
        }

        .filter-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 15px;
        }

        .form-group {
            display: flex;
            flex-direction: column;
        }

        .form-group label {
            margin-bottom: 7px;
            font-weight: bold;
            font-size: 14px;
        }

        .form-group input,
        .form-group select {
            padding: 10px;
            border: 1px solid #ccc;
            border-radius: 5px;
            font-size: 14px;
            width: 100%;
        }

        .filter-actions {
            margin-top: 18px;
            display: flex;
            gap: 10px;
        }

        .btn {
            display: inline-block;
            border: none;
            padding: 10px 18px;
            border-radius: 5px;
            cursor: pointer;
            text-decoration: none;
            font-size: 14px;
        }

        .btn-search {
            background: #222;
            color: white;
        }

        .btn-reset {
            background: #e9ecef;
            color: #222;
        }


        /* SUMMARY */

        .summary {
            background: white;
            padding: 18px 25px;
            border-radius: 8px;
            margin-bottom: 25px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
        }

        .summary strong {
            font-size: 18px;
        }


        /* HISTORY */

        .section {
            background: white;
            padding: 25px;
            border-radius: 8px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
        }

        .section h2 {
            margin-top: 0;
        }

        .table-wrapper {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 1500px;
        }

        th,
        td {
            padding: 12px;
            border-bottom: 1px solid #eee;
            text-align: left;
            vertical-align: top;
        }

        th {
            background: #f7f7f7;
            white-space: nowrap;
        }


        /* BADGES */

        .movement-badge {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
            white-space: nowrap;
        }

        .movement-in {
            background: #d4edda;
            color: #155724;
        }

        .movement-out {
            background: #f8d7da;
            color: #721c24;
        }

        .movement-adjustment {
            background: #fff3cd;
            color: #856404;
        }

        .movement-danger {
            background: #f5c6cb;
            color: #721c24;
        }

        .movement-return {
            background: #d1ecf1;
            color: #0c5460;
        }

        .movement-opening {
            background: #e2e3e5;
            color: #383d41;
        }

        .movement-count {
            background: #cce5ff;
            color: #004085;
        }

        .movement-reconciliation {
            background: #d6d8db;
            color: #343a40;
        }


        /* BATCH */

        .batch-number {
            font-weight: bold;
            white-space: nowrap;
        }

        .batch-expiry {
            display: block;
            font-size: 12px;
            color: #777;
            margin-top: 4px;
        }

        .batch-none {
            color: #999;
            font-style: italic;
        }


        /* OTHER */

        .reference {
            font-weight: bold;
            white-space: nowrap;
        }

        .notes {
            max-width: 250px;
            white-space: normal;
            color: #666;
        }

        .no-records {
            text-align: center;
            padding: 30px;
            color: #666;
        }


        /* PAGINATION */

        .pagination {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-top: 20px;
            flex-wrap: wrap;
            gap: 15px;
        }

        .pagination-info {
            color: #666;
            font-size: 14px;
        }

        .pagination-links {
            display: flex;
            gap: 5px;
            flex-wrap: wrap;
        }

        .pagination-links a,
        .pagination-links span {
            display: inline-block;
            padding: 8px 12px;
            border: 1px solid #ddd;
            border-radius: 4px;
            text-decoration: none;
            color: #222;
            background: white;
        }

        .pagination-links .active {
            background: #222;
            color: white;
            border-color: #222;
        }

        .pagination-links .disabled {
            color: #aaa;
            background: #f5f5f5;
        }


        /* RESPONSIVE */

        @media (max-width: 1000px) {

            .filter-grid {
                grid-template-columns: repeat(2, 1fr);
            }

        }

        @media (max-width: 600px) {

            .filter-grid {
                grid-template-columns: 1fr;
            }

            .header {
                flex-direction: column;
                align-items: flex-start;
                gap: 15px;
            }

            .filter-actions {
                flex-direction: column;
            }

            .pagination {
                flex-direction: column;
                align-items: flex-start;
            }

        }

    </style>

</head>


<body>

<div class="container">


    <!-- HEADER -->

    <div class="header">

        <div>

            <h1>Stock History</h1>

            <p>
                View and search all stock movements recorded in the system.
            </p>

        </div>


        <a
            href="index.php"
            class="back-btn"
        >
            Back to Stock Management
        </a>

    </div>


    <!-- FILTERS -->

    <div class="filter-section">

        <h2>Search Stock History</h2>


        <form method="GET">

            <div class="filter-grid">


                <!-- MOVEMENT TYPE -->

                <div class="form-group">

                    <label for="movement_type">
                        Movement Type
                    </label>

                    <select
                        name="movement_type"
                        id="movement_type"
                    >

                        <option value="">
                            All Movement Types
                        </option>

                        <?php foreach ($movementTypes as $key => $label): ?>

                            <option
                                value="<?= htmlspecialchars($key) ?>"
                                <?= $movement_type === $key ? "selected" : "" ?>
                            >

                                <?= htmlspecialchars($label) ?>

                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>


                <!-- PRODUCT -->

                <div class="form-group">

                    <label for="product_id">
                        Product
                    </label>

                    <select
                        name="product_id"
                        id="product_id"
                    >

                        <option value="">
                            All Products
                        </option>

                        <?php foreach ($products as $product): ?>

                            <option
                                value="<?= (int)$product["id"] ?>"
                                <?= $product_id === (int)$product["id"] ? "selected" : "" ?>
                            >

                                <?= htmlspecialchars(
                                    $product["product_name"]
                                ) ?>

                                -

                                <?= htmlspecialchars(
                                    $product["sku"]
                                ) ?>

                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>


                <!-- BATCH -->

                <div class="form-group">

                    <label for="batch_id">
                        Batch
                    </label>

                    <select
                        name="batch_id"
                        id="batch_id"
                    >

                        <option value="">
                            All Batches
                        </option>

                        <?php foreach ($batches as $batch): ?>

                            <option
                                value="<?= (int)$batch["id"] ?>"
                                <?= $batch_id === (int)$batch["id"] ? "selected" : "" ?>
                            >

                                <?= htmlspecialchars(
                                    $batch["batch_number"]
                                ) ?>

                                -

                                <?= htmlspecialchars(
                                    $batch["product_name"]
                                ) ?>

                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>


                <!-- DATE FROM -->

                <div class="form-group">

                    <label for="date_from">
                        Date From
                    </label>

                    <input
                        type="date"
                        name="date_from"
                        id="date_from"
                        value="<?= htmlspecialchars($date_from) ?>"
                    >

                </div>


                <!-- DATE TO -->

                <div class="form-group">

                    <label for="date_to">
                        Date To
                    </label>

                    <input
                        type="date"
                        name="date_to"
                        id="date_to"
                        value="<?= htmlspecialchars($date_to) ?>"
                    >

                </div>


                <!-- GENERAL SEARCH -->

                <div class="form-group">

                    <label for="search">
                        Search
                    </label>

                    <input
                        type="text"
                        name="search"
                        id="search"
                        placeholder="Reference, product, SKU, batch, reason..."
                        value="<?= htmlspecialchars($search) ?>"
                    >

                </div>

            </div>


            <!-- ACTIONS -->

            <div class="filter-actions">

                <button
                    type="submit"
                    class="btn btn-search"
                >
                    Search
                </button>


                <a
                    href="stock_history.php"
                    class="btn btn-reset"
                >
                    Reset Filters
                </a>

            </div>

        </form>

    </div>


    <!-- SUMMARY -->

    <div class="summary">

        <strong>
            <?= number_format($totalRecords) ?>
        </strong>

        stock movement record(s) found.

        <?php if ($totalPages > 1): ?>

            &nbsp;

            Page
            <strong><?= $page ?></strong>
            of
            <strong><?= $totalPages ?></strong>.

        <?php endif; ?>

    </div>


    <!-- HISTORY -->

    <div class="section">

        <h2>Stock Movement History</h2>


        <div class="table-wrapper">

            <table>

                <thead>

                    <tr>

                        <th>Date</th>

                        <th>Reference</th>

                        <th>Product</th>

                        <th>SKU</th>

                        <th>Batch</th>

                        <th>Movement Type</th>

                        <th>Quantity</th>

                        <th>Stock Before</th>

                        <th>Stock After</th>

                        <th>Reason</th>

                        <th>User</th>

                        <th>Notes</th>

                    </tr>

                </thead>


                <tbody>

                <?php if ($history): ?>

                    <?php foreach ($history as $row): ?>

                        <tr>


                            <!-- DATE -->

                            <td>

                                <?= htmlspecialchars(
                                    $row["created_at"]
                                ) ?>

                            </td>


                            <!-- REFERENCE -->

                            <td class="reference">

                                <?= htmlspecialchars(
                                    $row["reference_number"] ?? ""
                                ) ?>

                            </td>


                            <!-- PRODUCT -->

                            <td>

                                <?= htmlspecialchars(
                                    $row["product_name"]
                                ) ?>

                            </td>


                            <!-- SKU -->

                            <td>

                                <?= htmlspecialchars(
                                    $row["sku"]
                                ) ?>

                            </td>


                            <!-- BATCH -->

                            <td>

                                <?php if (!empty($row["batch_number"])): ?>

                                    <span class="batch-number">

                                        <?= htmlspecialchars(
                                            $row["batch_number"]
                                        ) ?>

                                    </span>


                                    <?php if (!empty($row["expiry_date"])): ?>

                                        <span class="batch-expiry">

                                            Exp:
                                            <?= htmlspecialchars(
                                                $row["expiry_date"]
                                            ) ?>

                                        </span>

                                    <?php endif; ?>


                                <?php else: ?>

                                    <span class="batch-none">
                                        No batch
                                    </span>

                                <?php endif; ?>

                            </td>


                            <!-- MOVEMENT -->

                            <td>

                                <span
                                    class="movement-badge <?= htmlspecialchars(
                                        movementClass(
                                            $row["movement_type"]
                                        )
                                    ) ?>"
                                >

                                    <?= htmlspecialchars(
                                        movementLabel(
                                            $row["movement_type"]
                                        )
                                    ) ?>

                                </span>

                            </td>


                            <!-- QUANTITY -->

                            <td>

                                <?= number_format(
                                    (float)$row["quantity"],
                                    2
                                ) ?>

                            </td>


                            <!-- STOCK BEFORE -->

                            <td>

                                <?= number_format(
                                    (float)$row["stock_before"],
                                    2
                                ) ?>

                            </td>


                            <!-- STOCK AFTER -->

                            <td>

                                <?= number_format(
                                    (float)$row["stock_after"],
                                    2
                                ) ?>

                            </td>


                            <!-- REASON -->

                            <td>

                                <?= htmlspecialchars(
                                    $row["reason"] ?? ""
                                ) ?>

                            </td>


                            <!-- USER -->

                            <td>

                                <?= htmlspecialchars(
                                    $row["full_name"]
                                ) ?>

                            </td>


                            <!-- NOTES -->

                            <td class="notes">

                                <?= htmlspecialchars(
                                    $row["notes"] ?? ""
                                ) ?>

                            </td>

                        </tr>

                    <?php endforeach; ?>


                <?php else: ?>

                    <tr>

                        <td
                            colspan="12"
                            class="no-records"
                        >

                            No stock movement records found.

                        </td>

                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>


        <!-- PAGINATION -->

        <?php if ($totalRecords > 0): ?>

            <div class="pagination">


                <div class="pagination-info">

                    Showing

                    <strong>
                        <?= number_format($offset + 1) ?>
                    </strong>

                    to

                    <strong>
                        <?= number_format(
                            min(
                                $offset + $perPage,
                                $totalRecords
                            )
                        ) ?>
                    </strong>

                    of

                    <strong>
                        <?= number_format($totalRecords) ?>
                    </strong>

                    records.

                </div>


                <div class="pagination-links">


                    <!-- PREVIOUS -->

                    <?php if ($page > 1): ?>

                        <a
                            href="<?= htmlspecialchars(
                                pageUrl($page - 1)
                            ) ?>"
                        >
                            Previous
                        </a>

                    <?php else: ?>

                        <span class="disabled">
                            Previous
                        </span>

                    <?php endif; ?>


                    <!-- PAGE NUMBERS -->

                    <?php

                    $startPage = max(
                        1,
                        $page - 2
                    );

                    $endPage = min(
                        $totalPages,
                        $page + 2
                    );

                    ?>


                    <?php for (
                        $i = $startPage;
                        $i <= $endPage;
                        $i++
                    ): ?>

                        <?php if ($i === $page): ?>

                            <span class="active">
                                <?= $i ?>
                            </span>

                        <?php else: ?>

                            <a
                                href="<?= htmlspecialchars(
                                    pageUrl($i)
                                ) ?>"
                            >
                                <?= $i ?>
                            </a>

                        <?php endif; ?>

                    <?php endfor; ?>


                    <!-- NEXT -->

                    <?php if ($page < $totalPages): ?>

                        <a
                            href="<?= htmlspecialchars(
                                pageUrl($page + 1)
                            ) ?>"
                        >
                            Next
                        </a>

                    <?php else: ?>

                        <span class="disabled">
                            Next
                        </span>

                    <?php endif; ?>

                </div>

            </div>

        <?php endif; ?>

    </div>

</div>


<script>

/*
|--------------------------------------------------------------------------
| PRODUCT → BATCH FILTER
|--------------------------------------------------------------------------
|
| This only improves the filter UI.
| The server-side batch filter remains authoritative.
|
*/

const productSelect = document.getElementById("product_id");
const batchSelect = document.getElementById("batch_id");

if (productSelect && batchSelect) {

    const allBatchOptions = Array.from(
        batchSelect.options
    ).map(option => ({
        value: option.value,
        text: option.text,
        productId: option.value === ""
            ? ""
            : <?=
                json_encode(
                    array_column(
                        $batches,
                        "product_id",
                        "id"
                    )
                )
            ?>[option.value] ?? ""
    }));


    productSelect.addEventListener(
        "change",
        function () {

            const selectedProduct =
                this.value;

            batchSelect.innerHTML = "";


            const allOption =
                document.createElement("option");

            allOption.value = "";

            allOption.textContent =
                "All Batches";

            batchSelect.appendChild(
                allOption
            );


            allBatchOptions.forEach(
                function (item) {

                    if (
                        item.value === ""
                        ||
                        selectedProduct === ""
                        ||
                        String(item.productId)
                            === String(selectedProduct)
                    ) {

                        const option =
                            document.createElement("option");

                        option.value =
                            item.value;

                        option.textContent =
                            item.text;

                        batchSelect.appendChild(
                            option
                        );

                    }

                }
            );

        }
    );

}

</script>

</body>

</html>
```
