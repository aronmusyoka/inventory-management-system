```php
<?php

require_once "../auth/check_auth.php";
require_once "../config/database.php";

$is_admin = isset($_SESSION["role"]) && $_SESSION["role"] === "admin";

/* =========================
   PURCHASE ORDER COUNTS
========================= */

$po_counts = [
    "total" => 0,
    "draft" => 0,
    "pending" => 0,
    "approved" => 0,
    "partially_received" => 0,
    "received" => 0
];

$stmt = $pdo->query("
    SELECT
        COUNT(*) AS total,
        SUM(status = 'DRAFT') AS draft,
        SUM(status = 'PENDING') AS pending,
        SUM(status = 'APPROVED') AS approved,
        SUM(status = 'PARTIALLY_RECEIVED') AS partially_received,
        SUM(status = 'RECEIVED') AS received
    FROM purchase_orders
");

$row = $stmt->fetch(PDO::FETCH_ASSOC);

if ($row) {

    foreach ($po_counts as $key => $value) {

        $po_counts[$key] =
            (int)($row[$key] ?? 0);

    }
}


/* =========================
   GOODS RECEIVED COUNTS
========================= */

$grn_counts = [
    "total" => 0,
    "received" => 0,
    "partially_accepted" => 0,
    "completed" => 0,
    "cancelled" => 0
];

$stmt = $pdo->query("
    SELECT
        COUNT(*) AS total,
        SUM(status = 'RECEIVED') AS received,
        SUM(status = 'PARTIALLY_ACCEPTED') AS partially_accepted,
        SUM(status = 'COMPLETED') AS completed,
        SUM(status = 'CANCELLED') AS cancelled
    FROM goods_received
");

$row = $stmt->fetch(PDO::FETCH_ASSOC);

if ($row) {

    foreach ($grn_counts as $key => $value) {

        $grn_counts[$key] =
            (int)($row[$key] ?? 0);

    }
}


/* =========================
   PURCHASE INVOICE COUNTS
========================= */

$invoice_counts = [
    "total" => 0,
    "draft" => 0,
    "unpaid" => 0,
    "partially_paid" => 0,
    "paid" => 0,
    "overdue" => 0,
    "cancelled" => 0
];

$stmt = $pdo->query("
    SELECT
        COUNT(*) AS total,

        SUM(status = 'DRAFT') AS draft,

        SUM(status = 'UNPAID') AS unpaid,

        SUM(status = 'PARTIALLY_PAID') AS partially_paid,

        SUM(status = 'PAID') AS paid,

        SUM(status = 'OVERDUE') AS overdue,

        SUM(status = 'CANCELLED') AS cancelled

    FROM purchase_invoices
");

$row = $stmt->fetch(PDO::FETCH_ASSOC);

if ($row) {

    foreach ($invoice_counts as $key => $value) {

        $invoice_counts[$key] =
            (int)($row[$key] ?? 0);

    }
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

<title>Purchasing Dashboard</title>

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
    margin-bottom: 25px;
}

.header h1 {
    margin: 0;
}

.header p {
    margin: 6px 0 0;
    color: #666;
}

.back-link {
    text-decoration: none;
    background: #6c757d;
    color: white;
    padding: 10px 16px;
    border-radius: 5px;
}

.section {
    margin-bottom: 30px;
}

.section h2 {
    margin-bottom: 15px;
}

.cards {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 15px;
}

.card {
    background: white;
    padding: 20px;
    border-radius: 8px;
    box-shadow:
        0 2px 8px
        rgba(0,0,0,0.08);
}

.card-title {
    color: #666;
    font-size: 14px;
}

.card-number {
    font-size: 30px;
    font-weight: bold;
    margin-top: 8px;
}

.navigation {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 20px;
}

.nav-card {
    background: white;
    padding: 25px;
    border-radius: 8px;
    text-decoration: none;
    color: #222;
    box-shadow:
        0 2px 8px
        rgba(0,0,0,0.08);
    transition: 0.2s;
}

.nav-card:hover {
    transform: translateY(-2px);
    box-shadow:
        0 4px 14px
        rgba(0,0,0,0.12);
}

.nav-icon {
    font-size: 32px;
    margin-bottom: 12px;
}

.nav-title {
    font-size: 19px;
    font-weight: bold;
    margin-bottom: 7px;
}

.nav-description {
    color: #666;
    line-height: 1.5;
}

.badge {
    display: inline-block;
    margin-top: 12px;
    padding: 5px 9px;
    background: #e9ecef;
    border-radius: 15px;
    font-size: 12px;
}

.admin-note {
    margin-top: 25px;
    padding: 15px;
    background: #fff3cd;
    border: 1px solid #ffecb5;
    border-radius: 6px;
    color: #664d03;
}

@media (max-width: 1000px) {

    .cards {
        grid-template-columns: repeat(2, 1fr);
    }

    .navigation {
        grid-template-columns: repeat(2, 1fr);
    }

}

@media (max-width: 650px) {

    .cards,
    .navigation {
        grid-template-columns: 1fr;
    }

    .header {
        flex-direction: column;
        align-items: flex-start;
        gap: 15px;
    }

}

</style>

</head>

<body>

<div class="container">


    <!-- =====================================================
         HEADER
    ====================================================== -->

    <div class="header">

        <div>

            <h1>
                Purchasing Dashboard
            </h1>

            <p>
                Manage purchase orders, goods received,
                invoices, payments and supplier returns.
            </p>

        </div>

        <a
            href="../dashboard/index.php"
            class="back-link"
        >
            ← Main Dashboard
        </a>

    </div>


    <!-- =====================================================
         PURCHASE ORDER SUMMARY
    ====================================================== -->

    <div class="section">

        <h2>
            Purchase Orders
        </h2>

        <div class="cards">


            <div class="card">

                <div class="card-title">
                    Total Purchase Orders
                </div>

                <div class="card-number">
                    <?= $po_counts["total"] ?>
                </div>

            </div>


            <div class="card">

                <div class="card-title">
                    Pending Approval
                </div>

                <div class="card-number">
                    <?= $po_counts["pending"] ?>
                </div>

            </div>


            <div class="card">

                <div class="card-title">
                    Approved
                </div>

                <div class="card-number">
                    <?= $po_counts["approved"] ?>
                </div>

            </div>


            <div class="card">

                <div class="card-title">
                    Partially Received
                </div>

                <div class="card-number">
                    <?= $po_counts["partially_received"] ?>
                </div>

            </div>

        </div>

    </div>


    <!-- =====================================================
         GOODS RECEIVED SUMMARY
    ====================================================== -->

    <div class="section">

        <h2>
            Goods Received
        </h2>

        <div class="cards">


            <div class="card">

                <div class="card-title">
                    Total GRNs
                </div>

                <div class="card-number">
                    <?= $grn_counts["total"] ?>
                </div>

            </div>


            <div class="card">

                <div class="card-title">
                    Awaiting Completion
                </div>

                <div class="card-number">

                    <?= 
                        $grn_counts["received"]
                        +
                        $grn_counts["partially_accepted"]
                    ?>

                </div>

            </div>


            <div class="card">

                <div class="card-title">
                    Completed
                </div>

                <div class="card-number">
                    <?= $grn_counts["completed"] ?>
                </div>

            </div>


            <div class="card">

                <div class="card-title">
                    Cancelled
                </div>

                <div class="card-number">
                    <?= $grn_counts["cancelled"] ?>
                </div>

            </div>

        </div>

    </div>


    <!-- =====================================================
         PURCHASING NAVIGATION
    ====================================================== -->

    <div class="section">

        <h2>
            Purchasing Modules
        </h2>

        <div class="navigation">


            <!-- =================================================
                 PURCHASE ORDERS
            ================================================== -->

            <a
                href="purchase_orders.php"
                class="nav-card"
            >

                <div class="nav-icon">
                    📋
                </div>

                <div class="nav-title">
                    Purchase Orders
                </div>

                <div class="nav-description">

                    Create, view, edit, submit
                    and approve purchase orders.

                </div>

                <span class="badge">

                    <?= $po_counts["total"] ?>
                    orders

                </span>

            </a>


            <!-- =================================================
                 GOODS RECEIVED
            ================================================== -->

            <a
                href="goods_received.php"
                class="nav-card"
            >

                <div class="nav-icon">
                    📦
                </div>

                <div class="nav-title">
                    Goods Received
                </div>

                <div class="nav-description">

                    Record deliveries from suppliers,
                    review GRNs and complete
                    accepted receipts.

                </div>

                <span class="badge">

                    <?= $grn_counts["total"] ?>
                    GRNs

                </span>

            </a>


            <!-- =================================================
                 CREATE GOODS RECEIVED
            ================================================== -->

            <?php if ($is_admin): ?>

                <a
                    href="purchase_orders.php?grn=1"
                    class="nav-card"
                >

                    <div class="nav-icon">
                        ➕
                    </div>

                    <div class="nav-title">
                        Create Goods Received
                    </div>

                    <div class="nav-description">

                        Select an approved purchase order
                        and create a Goods Received Note.

                    </div>

                    <span class="badge">
                        Admin
                    </span>

                </a>

            <?php endif; ?>


            <!-- =================================================
                 SUPPLIERS
            ================================================== -->

            <a
                href="../suppliers/index.php"
                class="nav-card"
            >

                <div class="nav-icon">
                    🏢
                </div>

                <div class="nav-title">
                    Suppliers
                </div>

                <div class="nav-description">

                    Manage supplier information,
                    contacts and supplier status.

                </div>

            </a>


            <!-- =================================================
                 PURCHASE INVOICES
            ================================================== -->

            <a
                href="purchase_invoices.php"
                class="nav-card"
            >

                <div class="nav-icon">
                    🧾
                </div>

                <div class="nav-title">
                    Purchase Invoices
                </div>

                <div class="nav-description">

                    Create, view and manage supplier
                    purchase invoices and balances.

                </div>

                <span class="badge">

                    <?= $invoice_counts["total"] ?>
                    invoices

                </span>

            </a>


            <!-- =================================================
                 SUPPLIER PAYMENTS
            ================================================== -->

            <a
                href="purchase_payments.php"
                class="nav-card"
            >

                <div class="nav-icon">
                    💳
                </div>

                <div class="nav-title">
                    Supplier Payments
                </div>

                <div class="nav-description">

                    Record and manage payments made
                    against supplier invoices.

                </div>

                <span class="badge">
                    Coming next
                </span>

            </a>


            <!-- =================================================
                 PURCHASE RETURNS
            ================================================== -->

            <a
                href="purchase_returns.php"
                class="nav-card"
            >

                <div class="nav-icon">
                    ↩️
                </div>

                <div class="nav-title">
                    Purchase Returns
                </div>

                <div class="nav-description">

                    Manage goods returned to suppliers
                    and return quantities.

                </div>

                <span class="badge">
                    Coming next
                </span>

            </a>


            <!-- =================================================
                 PURCHASE AUDIT
            ================================================== -->

            <a
                href="purchase_audit.php"
                class="nav-card"
            >

                <div class="nav-icon">
                    🔎
                </div>

                <div class="nav-title">
                    Purchase Audit Trail
                </div>

                <div class="nav-description">

                    Review purchasing actions and
                    transaction history.

                </div>

                <span class="badge">
                    Coming next
                </span>

            </a>


        </div>

    </div>


    <!-- =====================================================
         ADMIN NOTE
    ====================================================== -->

    <?php if (!$is_admin): ?>

        <div class="admin-note">

            Some purchasing functions are restricted
            to administrators.

            You can still view available purchasing
            records according to your permissions.

        </div>

    <?php endif; ?>


</div>

</body>

</html>
```
