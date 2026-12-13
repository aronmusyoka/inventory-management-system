<?php
require_once "../auth/check_auth.php";
require_once "../config/database.php";

$is_admin = isset($_SESSION["role"]) && $_SESSION["role"] === "admin";

$grn_id = filter_input(INPUT_GET, "id", FILTER_VALIDATE_INT);

if (!$grn_id) {
    die("Invalid Goods Received ID.");
}

/* =========================
   LOAD GRN
========================= */

$stmt = $pdo->prepare("
    SELECT
        gr.*,
        po.po_number,
        po.order_date,
        po.expected_date,
        s.supplier_name,
        s.contact_person,
        s.phone,
        s.email,
        u.full_name AS received_by_name,
        cb.full_name AS completed_by_name
    FROM goods_received gr
    INNER JOIN purchase_orders po
        ON po.id = gr.purchase_order_id
    INNER JOIN suppliers s
        ON s.id = gr.supplier_id
    INNER JOIN users u
        ON u.id = gr.received_by
    LEFT JOIN users cb
        ON cb.id = gr.completed_by
    WHERE gr.id = ?
    LIMIT 1
");

$stmt->execute([$grn_id]);
$grn = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$grn) {
    die("Goods Received Note not found.");
}

/* =========================
   CHECK PURCHASE INVOICE
========================= */

$existing_invoice = null;

try {

    $invoice_stmt = $pdo->prepare("
        SELECT
            id,
            invoice_number,
            status,
            total_amount,
            balance_due
        FROM purchase_invoices
        WHERE goods_received_id = ?
        AND status <> 'CANCELLED'
        ORDER BY id DESC
        LIMIT 1
    ");

    $invoice_stmt->execute([$grn_id]);

    $existing_invoice = $invoice_stmt->fetch(PDO::FETCH_ASSOC);

} catch (PDOException $e) {

    /*
     * Do not stop the GRN page if invoice checking fails.
     * The invoice module can still be completed separately.
     */
    $existing_invoice = null;
}

/* =========================
   LOAD ITEMS
========================= */

$stmt = $pdo->prepare("
    SELECT
        gri.*,
        p.product_name,
        p.sku,
        p.unit
    FROM goods_received_items gri
    INNER JOIN products p
        ON p.id = gri.product_id
    WHERE gri.goods_received_id = ?
    ORDER BY gri.id ASC
");

$stmt->execute([$grn_id]);
$items = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* =========================
   MESSAGES
========================= */

$message = "";

if (isset($_GET["created"])) {
    $message = "Goods Received Note created successfully.";
}

if (isset($_GET["completed"])) {
    $message = "Goods Received Note completed successfully and accepted goods were added to stock.";
}

if (isset($_GET["error"])) {
    $message = htmlspecialchars($_GET["error"]);
}

/* =========================
   STATUS CLASS
========================= */

$status_class = strtolower($grn["status"]);

?>
<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">

<meta name="viewport"
      content="width=device-width, initial-scale=1.0">

<title>
    Goods Received - <?= htmlspecialchars($grn["grn_number"]) ?>
</title>

<style>

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    font-family: Arial, sans-serif;
    background: #f4f6f9;
    color: #222;
}

.container {
    width: 95%;
    max-width: 1400px;
    margin: 30px auto;
}

.header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 20px;
}

.header h1 {
    margin: 0;
}

.buttons {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
}

.btn {
    display: inline-block;
    padding: 10px 16px;
    border-radius: 5px;
    text-decoration: none;
    border: none;
    cursor: pointer;
    font-size: 14px;
}

.btn-back {
    background: #6c757d;
    color: white;
}

.btn-complete {
    background: #198754;
    color: white;
}

.btn-print {
    background: #0d6efd;
    color: white;
}

.btn-invoice {
    background: #6f42c1;
    color: white;
    font-weight: bold;
}

.btn-invoice:hover {
    background: #59359a;
}

.btn-view-invoice {
    background: #0d6efd;
    color: white;
    font-weight: bold;
}

.alert {
    padding: 14px;
    border-radius: 5px;
    margin-bottom: 20px;
    background: #d1e7dd;
    color: #0f5132;
}

.card {
    background: white;
    border-radius: 8px;
    padding: 20px;
    margin-bottom: 20px;
    box-shadow: 0 2px 8px rgba(0,0,0,0.08);
}

.card h2 {
    margin-top: 0;
    font-size: 20px;
}

.info-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 15px;
}

.info-item {
    padding: 12px;
    background: #f8f9fa;
    border-radius: 5px;
}

.info-label {
    font-size: 12px;
    color: #666;
    margin-bottom: 5px;
}

.info-value {
    font-weight: bold;
}

.status {
    display: inline-block;
    padding: 6px 10px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: bold;
}

.status-draft {
    background: #fff3cd;
    color: #664d03;
}

.status-received {
    background: #d1e7dd;
    color: #0f5132;
}

.status-partially_accepted {
    background: #cff4fc;
    color: #055160;
}

.status-completed {
    background: #198754;
    color: white;
}

.status-cancelled {
    background: #f8d7da;
    color: #842029;
}

.table-wrapper {
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
}

th,
td {
    padding: 11px;
    border-bottom: 1px solid #ddd;
    text-align: left;
    vertical-align: top;
}

th {
    background: #f1f3f5;
}

.text-right {
    text-align: right;
}

.total-row td {
    font-weight: bold;
    background: #f8f9fa;
}

.unit-cell { font-weight: bold; }

.conversion-cell { color: #6f42c1; font-weight: bold; white-space: nowrap; }

.base-qty { color: #198754; font-weight: bold; white-space: nowrap; }

.unit-subtext { display: block; margin-top: 4px; font-size: 11px; color: #666; font-weight: normal; }

.notes {
    white-space: pre-wrap;
    background: #f8f9fa;
    padding: 15px;
    border-radius: 5px;
}

.invoice-info {
    padding: 12px 15px;
    background: #e7f1ff;
    border-left: 4px solid #0d6efd;
    border-radius: 5px;
    margin-top: 10px;
}

.invoice-info strong {
    color: #0d6efd;
}

@media (max-width: 900px) {

    .info-grid {
        grid-template-columns: 1fr;
    }

    .header {
        flex-direction: column;
        align-items: flex-start;
        gap: 15px;
    }

}

@media print {

    .no-print {
        display: none !important;
    }

    body {
        background: white;
    }

    .container {
        width: 100%;
        margin: 0;
    }

    .card {
        box-shadow: none;
        border: 1px solid #ddd;
    }

}

</style>

</head>

<body>

<div class="container">

    <!-- HEADER -->

    <div class="header">

        <div>

            <h1>
                Goods Received Note
            </h1>

            <div style="margin-top:8px;">

                <?= htmlspecialchars($grn["grn_number"]) ?>

            </div>

        </div>


        <div class="buttons no-print">

            <a
                href="goods_received.php"
                class="btn btn-back"
            >
                ← Back to GRNs
            </a>


            <button
                onclick="window.print()"
                class="btn btn-print"
            >
                Print
            </button>


            <?php if (
                $is_admin &&
                in_array(
                    $grn["status"],
                    ["RECEIVED", "PARTIALLY_ACCEPTED"],
                    true
                )
            ): ?>

                <form
                    method="POST"
                    action="goods_received_complete.php"
                    onsubmit="return confirm('Complete this GRN? Accepted goods will be added to stock.');"
                    style="display:inline;"
                >

                    <input
                        type="hidden"
                        name="grn_id"
                        value="<?= (int)$grn["id"] ?>"
                    >

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= htmlspecialchars(
                            $_SESSION["csrf_token"] ?? ''
                        ) ?>"
                    >

                    <button
                        type="submit"
                        class="btn btn-complete"
                    >
                        Complete GRN
                    </button>

                </form>

            <?php endif; ?>


            <!-- PURCHASE INVOICE BUTTON -->

            <?php if (
                $is_admin &&
                $grn["status"] === "COMPLETED"
            ): ?>

                <?php if (!$existing_invoice): ?>

                    <a
                        href="purchase_invoice_create.php?grn_id=<?= (int)$grn["id"] ?>"
                        class="btn btn-invoice"
                    >
                        🧾 Create Purchase Invoice
                    </a>

                <?php else: ?>

                    <a
                        href="purchase_invoice_view.php?id=<?= (int)$existing_invoice["id"] ?>"
                        class="btn btn-view-invoice"
                    >
                        🧾 View Purchase Invoice
                    </a>

                <?php endif; ?>

            <?php endif; ?>

        </div>

    </div>


    <!-- MESSAGE -->

    <?php if ($message): ?>

        <div class="alert no-print">
            <?= $message ?>
        </div>

    <?php endif; ?>


    <!-- GRN INFORMATION -->

    <div class="card">

        <h2>
            GRN Information
        </h2>

        <div class="info-grid">


            <div class="info-item">

                <div class="info-label">
                    GRN Number
                </div>

                <div class="info-value">

                    <?= htmlspecialchars(
                        $grn["grn_number"]
                    ) ?>

                </div>

            </div>


            <div class="info-item">

                <div class="info-label">
                    Purchase Order
                </div>

                <div class="info-value">

                    <?= htmlspecialchars(
                        $grn["po_number"]
                    ) ?>

                </div>

            </div>


            <div class="info-item">

                <div class="info-label">
                    Received Date
                </div>

                <div class="info-value">

                    <?= htmlspecialchars(
                        $grn["received_date"]
                    ) ?>

                </div>

            </div>


            <div class="info-item">

                <div class="info-label">
                    Delivery Note
                </div>

                <div class="info-value">

                    <?= htmlspecialchars(
                        $grn["supplier_delivery_note"] ?: "—"
                    ) ?>

                </div>

            </div>


            <div class="info-item">

                <div class="info-label">
                    Supplier Invoice
                </div>

                <div class="info-value">

                    <?= htmlspecialchars(
                        $grn["supplier_invoice_number"] ?: "—"
                    ) ?>

                </div>

            </div>


            <div class="info-item">

                <div class="info-label">
                    Status
                </div>

                <div class="info-value">

                    <span
                        class="status status-<?= htmlspecialchars(
                            $status_class
                        ) ?>"
                    >
                        <?= htmlspecialchars(
                            $grn["status"]
                        ) ?>
                    </span>

                </div>

            </div>


            <div class="info-item">

                <div class="info-label">
                    Received By
                </div>

                <div class="info-value">

                    <?= htmlspecialchars(
                        $grn["received_by_name"]
                    ) ?>

                </div>

            </div>


            <?php if ($grn["completed_by_name"]): ?>

                <div class="info-item">

                    <div class="info-label">
                        Completed By
                    </div>

                    <div class="info-value">

                        <?= htmlspecialchars(
                            $grn["completed_by_name"]
                        ) ?>

                    </div>

                </div>


                <div class="info-item">

                    <div class="info-label">
                        Completed At
                    </div>

                    <div class="info-value">

                        <?= htmlspecialchars(
                            $grn["completed_at"]
                        ) ?>

                    </div>

                </div>

            <?php endif; ?>

        </div>


        <!-- EXISTING INVOICE INFORMATION -->

        <?php if ($existing_invoice): ?>

            <div class="invoice-info no-print">

                <strong>
                    Purchase Invoice already exists:
                </strong>

                <?= htmlspecialchars(
                    $existing_invoice["invoice_number"]
                ) ?>

                &nbsp; | &nbsp;

                Status:

                <?= htmlspecialchars(
                    $existing_invoice["status"]
                ) ?>

                &nbsp; | &nbsp;

                Total:

                KES
                <?= number_format(
                    (float)$existing_invoice["total_amount"],
                    2
                ) ?>

            </div>

        <?php endif; ?>

    </div>


    <!-- SUPPLIER -->

    <div class="card">

        <h2>
            Supplier
        </h2>

        <div class="info-grid">


            <div class="info-item">

                <div class="info-label">
                    Supplier Name
                </div>

                <div class="info-value">

                    <?= htmlspecialchars(
                        $grn["supplier_name"]
                    ) ?>

                </div>

            </div>


            <div class="info-item">

                <div class="info-label">
                    Contact Person
                </div>

                <div class="info-value">

                    <?= htmlspecialchars(
                        $grn["contact_person"] ?: "—"
                    ) ?>

                </div>

            </div>


            <div class="info-item">

                <div class="info-label">
                    Phone
                </div>

                <div class="info-value">

                    <?= htmlspecialchars(
                        $grn["phone"] ?: "—"
                    ) ?>

                </div>

            </div>


            <div class="info-item">

                <div class="info-label">
                    Email
                </div>

                <div class="info-value">

                    <?= htmlspecialchars(
                        $grn["email"] ?: "—"
                    ) ?>

                </div>

            </div>

        </div>

    </div>


    <!-- ITEMS -->

    <div class="card">

        <h2>
            Received Items
        </h2>

        <div class="table-wrapper">

            <table>

                <thead>

                    <tr>

                        <th>#</th>

                        <th>Product</th>

                        <th>SKU</th>

                        <th>Batch</th>

                        <th>Expiry</th>

                        <th>
                            Purchase Unit
                        </th>

                        <th class="text-right">
                            Conversion
                        </th>

                        <th class="text-right">
                            Ordered
                        </th>

                        <th class="text-right">
                            Received
                        </th>

                        <th class="text-right">
                            Received Base
                        </th>

                        <th class="text-right">
                            Accepted
                        </th>

                        <th class="text-right">
                            Accepted Base
                        </th>

                        <th class="text-right">
                            Rejected
                        </th>

                        <th class="text-right">
                            Damaged
                        </th>

                        <th class="text-right">
                            Unit Cost
                        </th>

                        <th class="text-right">
                            Tax
                        </th>

                        <th class="text-right">
                            Line Total
                        </th>

                    </tr>

                </thead>


                <tbody>


                <?php if (!$items): ?>

                    <tr>

                        <td colspan="13">
                            No items found.
                        </td>

                    </tr>

                <?php else: ?>


                    <?php foreach (
                        $items as $index => $item
                    ): ?>

                        <tr>

                            <td>
                                <?= $index + 1 ?>
                            </td>


                            <td>

                                <strong>

                                    <?= htmlspecialchars(
                                        $item["product_name"]
                                    ) ?>

                                </strong>


                                <?php if ($item["notes"]): ?>

                                    <br>

                                    <small>

                                        <?= nl2br(
                                            htmlspecialchars(
                                                $item["notes"]
                                            )
                                        ) ?>

                                    </small>

                                <?php endif; ?>

                            </td>


                            <td>

                                <?= htmlspecialchars(
                                    $item["sku"]
                                ) ?>

                            </td>


                            <td>

                                <?= htmlspecialchars(
                                    $item["batch_number"]
                                ) ?>

                            </td>


                            <td>

                                <?= htmlspecialchars(
                                    $item["expiry_date"] ?: "—"
                                ) ?>

                            </td>


                            <?php
                                $unit_name = trim((string)($item["unit_name"] ?? ""));
                                if ($unit_name === "") { $unit_name = (string)$item["unit"]; }
                                $conversion_factor = (float)($item["conversion_factor"] ?? 1);
                                if ($conversion_factor <= 0) { $conversion_factor = 1; }
                                $received_base_quantity = (float)($item["received_base_quantity"] ?? ((float)$item["received_quantity"] * $conversion_factor));
                                $accepted_base_quantity = (float)($item["accepted_base_quantity"] ?? ((float)$item["accepted_quantity"] * $conversion_factor));
                            ?>

                            <td class="unit-cell">
                                <?= htmlspecialchars($unit_name) ?>
                                <span class="unit-subtext">Base: <?= htmlspecialchars($item["unit"]) ?></span>
                            </td>

                            <td class="text-right conversion-cell">
                                1 <?= htmlspecialchars($unit_name) ?> = <?= number_format($conversion_factor, 4) ?> <?= htmlspecialchars($item["unit"]) ?>
                            </td>

                            <td class="text-right">
                                <?= number_format((float)$item["ordered_quantity"], 2) ?>
                                <span class="unit-subtext"><?= htmlspecialchars($unit_name) ?></span>
                            </td>

                            <td class="text-right">
                                <?= number_format((float)$item["received_quantity"], 2) ?>
                                <span class="unit-subtext"><?= htmlspecialchars($unit_name) ?></span>
                            </td>

                            <td class="text-right base-qty">
                                <?= number_format($received_base_quantity, 4) ?>
                                <span class="unit-subtext"><?= htmlspecialchars($item["unit"]) ?></span>
                            </td>

                            <td class="text-right">
                                <?= number_format((float)$item["accepted_quantity"], 2) ?>
                                <span class="unit-subtext"><?= htmlspecialchars($unit_name) ?></span>
                            </td>

                            <td class="text-right base-qty">
                                <?= number_format($accepted_base_quantity, 4) ?>
                                <span class="unit-subtext"><?= htmlspecialchars($item["unit"]) ?></span>
                            </td>

                            <td class="text-right">
                                <?= number_format((float)$item["rejected_quantity"], 2) ?>
                                <span class="unit-subtext"><?= htmlspecialchars($unit_name) ?></span>
                            </td>

                            <td class="text-right">
                                <?= number_format((float)$item["damaged_quantity"], 2) ?>
                                <span class="unit-subtext"><?= htmlspecialchars($unit_name) ?></span>
                            </td>

                            <td class="text-right">

                                <?= number_format(
                                    (float)$item["unit_cost"],
                                    2
                                ) ?>

                            </td>


                            <td class="text-right">

                                <?= number_format(
                                    (float)$item["tax_amount"],
                                    2
                                ) ?>

                            </td>


                            <td class="text-right">

                                <?= number_format(
                                    (float)$item["line_total"],
                                    2
                                ) ?>

                            </td>

                        </tr>

                    <?php endforeach; ?>


                    <tr class="total-row">

                        <td
                            colspan="15"
                            class="text-right"
                        >
                            Total
                        </td>

                        <td class="text-right">

                            <?= number_format(
                                (float)$grn["tax_amount"],
                                2
                            ) ?>

                        </td>

                        <td class="text-right">

                            <?= number_format(
                                (float)$grn["total_amount"],
                                2
                            ) ?>

                        </td>

                    </tr>


                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>


    <!-- NOTES -->

    <?php if ($grn["notes"]): ?>

        <div class="card">

            <h2>
                Notes
            </h2>

            <div class="notes">

                <?= nl2br(
                    htmlspecialchars(
                        $grn["notes"]
                    )
                ) ?>

            </div>

        </div>

    <?php endif; ?>

</div>

</body>
</html>