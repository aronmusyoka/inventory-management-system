
<?php
require_once "../auth/check_auth.php";
require_once "../config/database.php";

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$isAdmin = ($_SESSION["role"] ?? "") === "admin";
$userName = $_SESSION["full_name"] ?? $_SESSION["username"] ?? "User";

$today = date("Y-m-d");
$startDate = date("Y-m-d", strtotime("-6 days"));
$monthStart = date("Y-m-01");
$weekStart = date("Y-m-d", strtotime("monday this week"));
$weekEnd = date("Y-m-d", strtotime("sunday this week"));
$monthEnd = date("Y-m-t");

function h($value): string
{
    return htmlspecialchars((string)($value ?? ""), ENT_QUOTES, "UTF-8");
}

function money($amount): string
{
    return "KSh " . number_format((float)$amount, 2);
}

function fetchValue(PDO $pdo, string $sql, array $params = [])
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchColumn();
}

function fetchRows(PDO $pdo, string $sql, array $params = []): array
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

try {
    // SUMMARY CARDS
    $totalProducts = (int) fetchValue(
        $pdo,
        "SELECT COUNT(*) FROM products WHERE status = 'Active'"
    );

    $stockItems = (float) fetchValue(
        $pdo,
        "SELECT COALESCE(SUM(current_stock), 0)
         FROM products
         WHERE status = 'Active'"
    );

    $todaySales = (float) fetchValue(
        $pdo,
        "SELECT COALESCE(SUM(total_amount), 0)
         FROM sales
         WHERE DATE(sale_date) = ?
           AND sale_status = 'COMPLETED'",
        [$today]
    );

    $creditBalance = (float) fetchValue(
        $pdo,
        "SELECT COALESCE(SUM(balance_due), 0)
         FROM sales
         WHERE sale_status = 'COMPLETED'
           AND balance_due > 0"
           
    );
           // PURCHASE TOTALS - RECEIVED PURCHASE ORDERS ONLY

    $purchasesToday = (float) fetchValue(
        $pdo,
        "SELECT COALESCE(SUM(total_amount), 0)
         FROM purchase_orders
         WHERE status = 'RECEIVED'
           AND order_date = ?",
        [$today]
    );

    $purchasesThisWeek = (float) fetchValue(
        $pdo,
        "SELECT COALESCE(SUM(total_amount), 0)
         FROM purchase_orders
         WHERE status = 'RECEIVED'
           AND order_date BETWEEN ? AND ?",
        [$weekStart, $weekEnd]
    );

    $purchasesThisMonth = (float) fetchValue(
        $pdo,
        "SELECT COALESCE(SUM(total_amount), 0)
         FROM purchase_orders
         WHERE status = 'RECEIVED'
           AND order_date BETWEEN ? AND ?",
        [$monthStart, $monthEnd]
    );
         
    // MONTHLY PURCHASES GRAPH - JANUARY TO DECEMBER 2026

    $monthlyPurchases = fetchRows(
        $pdo,
        "SELECT MONTH(order_date) AS purchase_month,
                COALESCE(SUM(total_amount), 0) AS total
         FROM purchase_orders
         WHERE status = 'RECEIVED'
           AND order_date >= '2026-01-01'
           AND order_date <= '2026-12-31'
         GROUP BY MONTH(order_date)
         ORDER BY purchase_month"
    );

    $purchasesByMonth = [];

    foreach ($monthlyPurchases as $row) {
        $purchasesByMonth[(int)$row["purchase_month"]] =
            (float)$row["total"];
    }

    $purchaseLabels = [];
    $purchaseValues = [];

    for ($month = 1; $month <= 12; $month++) {
        $purchaseLabels[] = date("M", mktime(0, 0, 0, $month, 1, 2026));
        $purchaseValues[] = $purchasesByMonth[$month] ?? 0;
    }


    // AMOUNT PAID - COMPLETED PAYMENTS FOR RECEIVED PURCHASE ORDERS

    $paidToday = (float) fetchValue(
        $pdo,
        "SELECT COALESCE(SUM(pp.amount), 0)
         FROM purchase_payments pp
         INNER JOIN purchase_invoices pi
             ON pi.id = pp.purchase_invoice_id
         INNER JOIN purchase_orders po
             ON po.id = pi.purchase_order_id
         WHERE pp.status = 'COMPLETED'
           AND po.status = 'RECEIVED'
           AND pp.payment_date = ?",
        [$today]
    );

    $paidThisWeek = (float) fetchValue(
        $pdo,
        "SELECT COALESCE(SUM(pp.amount), 0)
         FROM purchase_payments pp
         INNER JOIN purchase_invoices pi
             ON pi.id = pp.purchase_invoice_id
         INNER JOIN purchase_orders po
             ON po.id = pi.purchase_order_id
         WHERE pp.status = 'COMPLETED'
           AND po.status = 'RECEIVED'
           AND pp.payment_date BETWEEN ? AND ?",
        [$weekStart, $weekEnd]
    );

    $paidThisMonth = (float) fetchValue(
        $pdo,
        "SELECT COALESCE(SUM(pp.amount), 0)
         FROM purchase_payments pp
         INNER JOIN purchase_invoices pi
             ON pi.id = pp.purchase_invoice_id
         INNER JOIN purchase_orders po
             ON po.id = pi.purchase_order_id
         WHERE pp.status = 'COMPLETED'
           AND po.status = 'RECEIVED'
           AND pp.payment_date BETWEEN ? AND ?",
        [$monthStart, $monthEnd]
    );

    // ==========================================
// EXPENSE OVERVIEW
// ==========================================

$yearStart = date("Y-01-01");

$expensesToday = (float) fetchValue(
    $pdo,
    "SELECT COALESCE(SUM(amount), 0)
     FROM expenses
     WHERE expense_date = :today",
    [":today" => $today]
);

$expensesThisMonth = (float) fetchValue(
    $pdo,
    "SELECT COALESCE(SUM(amount), 0)
     FROM expenses
     WHERE expense_date >= :month_start
       AND expense_date <= :today",
    [
        ":month_start" => $monthStart,
        ":today" => $today
    ]
);

$expensesThisYear = (float) fetchValue(
    $pdo,
    "SELECT COALESCE(SUM(amount), 0)
     FROM expenses
     WHERE expense_date >= :year_start
       AND expense_date <= :today",
    [
        ":year_start" => $yearStart,
        ":today" => $today
    ]
);

   // =====================================================
// CUSTOMER PAYMENTS OVERVIEW
// Cash, M-Pesa and Other
// =====================================================

$customerPayments = $pdo->query("
    SELECT
        COALESCE(SUM(
            CASE
                WHEN payment_method = 'CASH'
                AND DATE(payment_date) = CURDATE()
                THEN amount ELSE 0
            END
        ), 0) AS cash_today,

        COALESCE(SUM(
            CASE
                WHEN payment_method = 'CASH'
                AND YEARWEEK(payment_date, 1) = YEARWEEK(CURDATE(), 1)
                THEN amount ELSE 0
            END
        ), 0) AS cash_week,

        COALESCE(SUM(
            CASE
                WHEN payment_method = 'CASH'
                AND YEAR(payment_date) = YEAR(CURDATE())
                AND MONTH(payment_date) = MONTH(CURDATE())
                THEN amount ELSE 0
            END
        ), 0) AS cash_month,

        COALESCE(SUM(
            CASE
                WHEN payment_method = 'MPESA'
                AND DATE(payment_date) = CURDATE()
                THEN amount ELSE 0
            END
        ), 0) AS mpesa_today,

        COALESCE(SUM(
            CASE
                WHEN payment_method = 'MPESA'
                AND YEARWEEK(payment_date, 1) = YEARWEEK(CURDATE(), 1)
                THEN amount ELSE 0
            END
        ), 0) AS mpesa_week,

        COALESCE(SUM(
            CASE
                WHEN payment_method = 'MPESA'
                AND YEAR(payment_date) = YEAR(CURDATE())
                AND MONTH(payment_date) = MONTH(CURDATE())
                THEN amount ELSE 0
            END
        ), 0) AS mpesa_month,

        COALESCE(SUM(
            CASE
                WHEN payment_method NOT IN ('CASH', 'MPESA')
                AND DATE(payment_date) = CURDATE()
                THEN amount ELSE 0
            END
        ), 0) AS other_today,

        COALESCE(SUM(
            CASE
                WHEN payment_method NOT IN ('CASH', 'MPESA')
                AND YEARWEEK(payment_date, 1) = YEARWEEK(CURDATE(), 1)
                THEN amount ELSE 0
            END
        ), 0) AS other_week,

        COALESCE(SUM(
            CASE
                WHEN payment_method NOT IN ('CASH', 'MPESA')
                AND YEAR(payment_date) = YEAR(CURDATE())
                AND MONTH(payment_date) = MONTH(CURDATE())
                THEN amount ELSE 0
            END
        ), 0) AS other_month

    FROM sale_payments
")->fetch(PDO::FETCH_ASSOC);
    // STOCK STATUS
    $inStock = (int) fetchValue(
        $pdo,
        "SELECT COUNT(*)
         FROM products
         WHERE status = 'Active'
           AND current_stock > minimum_stock"
    );

    $lowStock = (int) fetchValue(
        $pdo,
        "SELECT COUNT(*)
         FROM products
         WHERE status = 'Active'
           AND current_stock > 0
           AND current_stock <= minimum_stock"
    );

    $outOfStock = (int) fetchValue(
        $pdo,
        "SELECT COUNT(*)
         FROM products
         WHERE status = 'Active'
           AND current_stock <= 0"
    );

    // SALES OVERVIEW: LAST SEVEN DAYS
    $dailySales = fetchRows(
        $pdo,
        "SELECT DATE(sale_date) AS sale_day,
                COALESCE(SUM(total_amount), 0) AS total
         FROM sales
         WHERE DATE(sale_date) BETWEEN ? AND ?
           AND sale_status = 'COMPLETED'
         GROUP BY DATE(sale_date)
         ORDER BY sale_day",
        [$startDate, $today]
    );

    $salesByDay = [];
    foreach ($dailySales as $row) {
        $salesByDay[$row["sale_day"]] = (float)$row["total"];
    }

    $salesLabels = [];
    $salesValues = [];

    for ($i = 6; $i >= 0; $i--) {
        $day = date("Y-m-d", strtotime("-" . $i . " days"));
        $salesLabels[] = date("D, d", strtotime($day));
        $salesValues[] = $salesByDay[$day] ?? 0;
    }

    // TOP-SELLING ITEMS: LAST 30 DAYS
    $topProducts = fetchRows(
        $pdo,
        "SELECT si.product_id,
                COALESCE(p.product_name, si.product_name) AS product_name,
                COALESCE(SUM(si.base_quantity), SUM(si.quantity)) AS quantity_sold
         FROM sale_items si
         INNER JOIN sales s ON s.id = si.sale_id
         LEFT JOIN products p ON p.id = si.product_id
         WHERE s.sale_status = 'COMPLETED'
           AND DATE(s.sale_date) >= DATE_SUB(CURDATE(), INTERVAL 29 DAY)
           AND DATE(s.sale_date) <= CURDATE()
         GROUP BY si.product_id, p.product_name, si.product_name
         ORDER BY quantity_sold DESC
         LIMIT 5"
    );

    // RECENT COMPLETED SALES
    $recentSales = fetchRows(
        $pdo,
        "SELECT s.id,
                s.sale_number,
                s.sale_date,
                s.total_amount,
                s.payment_status,
                COALESCE(u.full_name, u.username, 'Cashier') AS cashier_name
         FROM sales s
         LEFT JOIN users u ON u.id = s.cashier_id
         WHERE s.sale_status = 'COMPLETED'
         ORDER BY s.sale_date DESC, s.id DESC
         LIMIT 5"
    );

    // LOW STOCK PRODUCTS
    $lowStockProducts = fetchRows(
        $pdo,
        "SELECT id, product_name, sku, current_stock, minimum_stock, unit
         FROM products
         WHERE status = 'Active'
           AND current_stock <= minimum_stock
         ORDER BY current_stock ASC, product_name ASC
         LIMIT 5"
    );

    $topProductLabels = array_column($topProducts, "product_name");
    $topProductValues = array_map(
        "floatval",
        array_column($topProducts, "quantity_sold")
    );

} catch (PDOException $e) {
    error_log("Dashboard database error: " . $e->getMessage());
    http_response_code(500);
    exit(
        "The dashboard could not load because of a database error. " .
        "Check the PHP error log and confirm that the dashboard table columns exist."
    );
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard | Inventory Management System</title>

    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

    <style>
        * {
            box-sizing: border-box;
        }

        :root {
            --primary: #2563eb;
            --primary-dark: #1d4ed8;
            --background: #f4f7fb;
            --card: #ffffff;
            --text: #172033;
            --muted: #64748b;
            --border: #e5eaf2;
            --green: #16a34a;
            --orange: #ea580c;
            --red: #dc2626;
            --sidebar: #111827;
        }

        body {
            margin: 0;
            font-family: Arial, Helvetica, sans-serif;
            background: var(--background);
            color: var(--text);
            font-size: 14px;
        }

        a {
            text-decoration: none;
        }

        .app-layout {
            min-height: 100vh;
        }

        .sidebar {
            position: fixed;
            inset: 0 auto 0 0;
            width: 235px;
            padding: 22px 14px;
            background: var(--sidebar);
            color: #fff;
            overflow-y: auto;
            z-index: 1000;
        }

        .brand {
            padding: 0 10px 25px;
            font-size: 19px;
            font-weight: 800;
            line-height: 1.4;
        }

        .brand span {
            display: block;
            color: #93c5fd;
            font-size: 12px;
            font-weight: 500;
            margin-top: 4px;
        }

        .nav-label {
            margin: 15px 10px 8px;
            color: #9ca3af;
            font-size: 10px;
            text-transform: uppercase;
            letter-spacing: 1.3px;
        }

        .nav-link {
            display: flex;
            align-items: center;
            gap: 11px;
            padding: 11px 12px;
            margin: 3px 0;
            border-radius: 8px;
            color: #d1d5db;
            font-size: 13px;
            transition: background .2s ease;
        }

        .nav-link:hover,
        .nav-link.active {
            color: #fff;
            background: #263449;
        }

        .nav-link.active {
            border-left: 3px solid #60a5fa;
        }

        .nav-icon {
            width: 21px;
            text-align: center;
            font-size: 16px;
        }

        .main-content {
            margin-left: 235px;
            padding: 25px;
            min-width: 0;
        }

        .topbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;
            margin-bottom: 22px;
        }

        .page-title h1 {
            margin: 0 0 7px;
            font-size: 25px;
            font-weight: 800;
        }

        .page-title p {
            margin: 0;
            color: var(--muted);
            font-size: 13px;
        }

        .user-info {
            padding: 10px 14px;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: #fff;
            color: var(--muted);
            white-space: nowrap;
        }

        .user-info strong {
            color: var(--text);
        }

        /* FOUR SUMMARY CARDS */
        .summary-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 16px;
            margin-bottom: 22px;
        }

        .summary-card {
            position: relative;
            min-width: 0;
            padding: 19px;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 13px;
            box-shadow: 0 3px 12px rgba(15, 23, 42, .035);
            overflow: hidden;
        }

        .summary-card::after {
            content: "";
            position: absolute;
            top: 0;
            left: 0;
            width: 4px;
            height: 100%;
            background: var(--primary);
        }

        .summary-card.green::after {
            background: var(--green);
        }

        .summary-card.orange::after {
            background: var(--orange);
        }

        .summary-card.red::after {
            background: var(--red);
        }

        .summary-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
        }

        .summary-label {
            color: var(--muted);
            font-size: 12px;
            font-weight: 600;
        }

        .summary-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            width: 38px;
            height: 38px;
            border-radius: 10px;
            background: #eff6ff;
            font-size: 19px;
        }

        .summary-card.green .summary-icon {
            background: #dcfce7;
        }

        .summary-card.orange .summary-icon {
            background: #ffedd5;
        }

        .summary-card.red .summary-icon {
            background: #fee2e2;
        }

        .summary-value {
            margin-top: 13px;
            font-size: clamp(20px, 1.7vw, 28px);
            font-weight: 800;
            line-height: 1.25;
            overflow-wrap: anywhere;
        }

        .summary-note {
            margin-top: 7px;
            color: var(--muted);
            font-size: 11px;
        }
            /* PURCHASE OVERVIEW */
.purchase-section {
    margin-bottom: 22px;
    
}

.purchase-section-title {
    margin: 0 0 14px;
    font-size: 17px;
    font-weight: 800;
}

.purchase-grid {
    display: grid;
    grid-template-columns: repeat(6, minmax(0, 1fr));
    gap: 10px;
}

.purchase-card {
    min-width: 0;
    padding: 14px 12px;
    background: var(--card);
    border: 1px solid var(--border);
    border-radius: 12px;
    box-shadow: 0 3px 12px rgba(15, 23, 42, .035);
}

.purchase-card.paid {
    border-top: 3px solid var(--green);
}

.purchase-card.received {
    border-top: 3px solid var(--primary);
}

.purchase-card-label {
    color: var(--muted);
    font-size: 11px;
    font-weight: 700;
    line-height: 1.4;
}

.purchase-card-value {
    margin-top: 9px;
    font-size: clamp(14px, 1.2vw, 20px);
    font-weight: 800;
    overflow-wrap: anywhere;
}

.purchase-card-note {
    margin-top: 6px;
    color: var(--muted);
    font-size: 10px;
    line-height: 1.4;
}

@media (max-width: 1200px) {
   
}
    .purchase-grid {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }


@media (max-width: 600px) {
    .purchase-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

        /* FOUR MAIN COLUMNS */
        .dashboard-columns {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            align-items: start;
            gap: 16px;
        }

        .dashboard-column {
            display: flex;
            flex-direction: column;
            gap: 16px;
            min-width: 0;
        }

        .dashboard-panel {
            min-width: 0;
            padding: 17px;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 12px;
            box-shadow: 0 3px 12px rgba(15, 23, 42, .035);
        }

        .panel-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            margin-bottom: 16px;
        }

        .panel-header h2 {
            margin: 0;
            font-size: 14px;
            font-weight: 800;
        }

        .panel-link {
            color: var(--primary);
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
        }

        .chart-container {
            position: relative;
            width: 100%;
            height: 220px;
        }

        .chart-container.small {
            height: 190px;
        }

        .chart-message {
            display: none;
            padding: 15px 0;
            color: var(--muted);
            font-size: 12px;
            text-align: center;
        }

        .stock-status-list {
            display: flex;
            flex-direction: column;
            gap: 15px;
        }

        .stock-status-item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
        }

        .stock-status-left {
            display: flex;
            align-items: center;
            gap: 9px;
            min-width: 0;
        }

        .status-dot {
            width: 10px;
            height: 10px;
            border-radius: 50%;
            flex-shrink: 0;
        }

        .status-dot.green {
            background: var(--green);
        }

        .status-dot.orange {
            background: #f59e0b;
        }

        .status-dot.red {
            background: var(--red);
        }

        .stock-status-name {
            font-size: 12px;
            color: #475569;
        }

        .stock-status-count {
            font-weight: 800;
            font-size: 14px;
        }

        .status-bar {
            height: 7px;
            margin-top: 7px;
            background: #eef2f7;
            border-radius: 20px;
            overflow: hidden;
        }

        .status-bar span {
            display: block;
            height: 100%;
            border-radius: 20px;
        }

        .table-wrap {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 11px;
        }

        th {
            padding: 10px 7px;
            color: var(--muted);
            text-align: left;
            background: #f8fafc;
            font-size: 10px;
            font-weight: 700;
            white-space: nowrap;
        }

        td {
            padding: 11px 7px;
            border-bottom: 1px solid #edf0f5;
            vertical-align: middle;
        }

        tbody tr:last-child td {
            border-bottom: none;
        }

        .table-primary {
            display: block;
            color: var(--text);
            font-weight: 700;
            line-height: 1.4;
            overflow-wrap: anywhere;
        }

        .table-secondary {
            display: block;
            margin-top: 3px;
            color: var(--muted);
            font-size: 10px;
            overflow-wrap: anywhere;
        }

        .amount {
            font-weight: 800;
            white-space: nowrap;
        }

        .badge {
            display: inline-block;
            padding: 5px 7px;
            border-radius: 6px;
            background: #eff6ff;
            color: #1d4ed8;
            font-size: 10px;
            font-weight: 700;
            white-space: nowrap;
        }

        .badge.warning {
            background: #fff7ed;
            color: #c2410c;
        }

        .badge.danger {
            background: #fef2f2;
            color: #b91c1c;
        }

        .empty-state {
            padding: 20px 8px;
            color: var(--muted);
            font-size: 12px;
            text-align: center;
        }

        /* QUICK ACTIONS: HORIZONTAL GRID IN COLUMN FOUR */
        .quick-actions {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 10px;
        }

        .quick-action {
            display: flex;
            flex-direction: column;
            align-items: flex-start;
            gap: 9px;
            min-width: 0;
            min-height: 112px;
            padding: 12px;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: #f8faff;
            color: var(--text);
            transition: background .2s ease, transform .2s ease;
        }

        .quick-action:hover {
            background: #edf3ff;
            transform: translateY(-2px);
        }

        .quick-icon {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 34px;
            height: 34px;
            flex-shrink: 0;
            border-radius: 9px;
            background: #e0eaff;
            font-size: 18px;
        }

        .quick-action-text {
            display: flex;
            flex-direction: column;
            gap: 4px;
            min-width: 0;
        }

        .quick-action-text strong {
            font-size: 12px;
            line-height: 1.4;
            overflow-wrap: anywhere;
        }

        .quick-action-text small {
            color: var(--muted);
            font-size: 10px;
            line-height: 1.4;
        }

        .menu-toggle,
        .sidebar-overlay {
            display: none;
        }

        @media (min-width: 1600px) {
            .dashboard-columns {
                gap: 20px;
            }

            .dashboard-panel {
                padding: 20px;
            }

            .quick-actions {
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }
        }

        @media (max-width: 1350px) {
            .dashboard-columns {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .main-content {
                padding: 20px;
            }
        }

        @media (max-width: 850px) {
            .sidebar {
                transform: translateX(-100%);
                transition: transform .25s ease;
            }

            .sidebar.open {
                transform: translateX(0);
            }

            .main-content {
                margin-left: 0;
                padding: 17px;
            }

            .menu-toggle {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                width: 40px;
                height: 40px;
                border: 1px solid var(--border);
                border-radius: 9px;
                background: #fff;
                font-size: 20px;
                cursor: pointer;
            }

            .sidebar-overlay.show {
                display: block;
                position: fixed;
                inset: 0;
                background: rgba(15, 23, 42, .45);
                z-index: 900;
            }

            .topbar {
                align-items: flex-start;
            }

            .user-info {
                display: none;
            }

            .summary-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 12px;
            }
        }

        @media (max-width: 550px) {
            .dashboard-columns {
                grid-template-columns: 1fr;
            }

            .page-title h1 {
                font-size: 21px;
            }

            .summary-card {
                padding: 14px;
            }

            .summary-value {
                font-size: 21px;
            }

            .chart-container {
                height: 210px;
            }

            .quick-actions {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        /* PURCHASE OVERVIEW POSITION */
.purchase-section {
    grid-column: 3 / 5;
    width: 100%;
    min-width: 0;
    margin-top: 0;
}

/* PURCHASE CARDS */
.purchase-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 12px;
}

.purchase-card {
    min-width: 0;
    padding: 16px;
}

.purchase-card-value {
    font-size: 18px;
    white-space: nowrap;
}

/* RESPONSIVE LAYOUT */
@media (max-width: 1350px) {
    .purchase-section {
        grid-column: 1 / -1;
    }
}

@media (max-width: 600px) {
    .purchase-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

 /* EXPENSE OVERVIEW */
.expense-section {
    grid-column: 1 / 3;
    grid-row: 2;
    background: #ffffff;
    border-radius: 12px;
    padding: 18px;
    box-shadow: 0 2px 8px rgba(0, 0, 0, 0.06);
}
/* CUSTOMER PAYMENTS OVERVIEW */
.customer-payments-section {
    grid-column: 1 / 3;
    grid-row: 3;
    background: #0c6f9a;
    border-radius: 12px;
    padding: 18px;
    box-shadow: 0 2px 8px rgba(0, 0, 0, 0.06);
    min-width: 0;
}

.expense-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 12px;
}

.expense-card {
    background: #fff5f5;
    border: 1px solid #f1dddd;
    border-radius: 10px;
    padding: 16px;
}

.expense-card-label {
    color: #666;
    font-size: 13px;
    margin-bottom: 10px;
}

.expense-card-value {
    color: #b42318;
    font-size: 21px;
    font-weight: 700;
}

@media (max-width: 1350px) {
    .expense-section {
        grid-column: 1 / -1;
        grid-row: auto;
    }
}

@media (max-width: 600px) {
    .expense-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}
    </style>
</head>
<body>

<div class="sidebar-overlay" id="sidebarOverlay"></div>

<aside class="sidebar" id="sidebar">
    <div class="brand">
        INVENTORY SYSTEM
        <span>Management Dashboard</span>
    </div>

    <div class="nav-label">Main Menu</div>

    <a href="index.php" class="nav-link active">
        <span class="nav-icon">▦</span> Dashboard
    </a>

    <a href="../categories/index.php" class="nav-link">
        <span class="nav-icon">▤</span> Categories
    </a>

    <a href="../products/index.php" class="nav-link">
        <span class="nav-icon">📦</span> Products
    </a>

    <a href="../stock/index.php" class="nav-link">
        <span class="nav-icon">⇅</span> Stock Management
    </a>

    <a href="../pos/index.php" class="nav-link">
        <span class="nav-icon">🛒</span> Point of Sale
    </a>

    <a href="../credit/index.php" class="nav-link">
        <span class="nav-icon">💳</span> Credit Sales
    </a>

    <a href="../purchasing/purchase_orders.php" class="nav-link">
        <span class="nav-icon">🚚</span> Purchases
    </a>

    <a href="../suppliers/index.php" class="nav-link">
        <span class="nav-icon">🏭</span> Suppliers
    </a>

    <a href="../customers/index.php" class="nav-link">
        <span class="nav-icon">👥</span> Customers
    </a>

    <a href="../expenses/index.php" class="nav-link">
        <span class="nav-icon">💸</span> Expenses
    </a>

    <a href="../reports/index.php" class="nav-link">
        <span class="nav-icon">📊</span> Reports
    </a>
     <a href="../profit_analysis/index.php" class="nav-link">
        <span class="nav-icon">📊</span> profit analysis
    </a>


    <?php if ($isAdmin): ?>
        <div class="nav-label">Administration</div>

        <a href="../users/index.php" class="nav-link">
            <span class="nav-icon">👤</span> Users
        </a>

        <a href="../settings/index.php" class="nav-link">
            <span class="nav-icon">⚙</span> Settings
        </a>
    <?php endif; ?>

    <div class="nav-label">Account</div>

    <a href="../auth/logout.php" class="nav-link">
        <span class="nav-icon">↪</span> Logout
    </a>
</aside>

<main class="main-content">

    <header class="topbar">
        <div style="display:flex;align-items:center;gap:12px;">
            <button class="menu-toggle" id="menuToggle" aria-label="Open menu">☰</button>

            <div class="page-title">
                <h1>Dashboard</h1>
                <p>Welcome back, <?= h($userName) ?>. Here is your business overview.</p>
            </div>
        </div>

        <div class="user-info">
            Logged in as <strong><?= h(ucfirst($_SESSION["role"] ?? "user")) ?></strong>
        </div>
    </header>

    <!-- FOUR SUMMARY CARDS -->
    <section class="summary-grid">

        <div class="summary-card">
            <div class="summary-top">
                <span class="summary-label">Total Products</span>
                <span class="summary-icon">📦</span>
            </div>
            <div class="summary-value"><?= number_format($totalProducts) ?></div>
            <div class="summary-note">Active products in the system</div>
        </div>

        <div class="summary-card green">
            <div class="summary-top">
                <span class="summary-label">Stock Items</span>
                <span class="summary-icon">🗃️</span>
            </div>
            <div class="summary-value"><?= number_format($stockItems, 2) ?></div>
            <div class="summary-note">Total recorded stock quantity</div>
        </div>

        <div class="summary-card orange">
            <div class="summary-top">
                <span class="summary-label">Today's Sales</span>
                <span class="summary-icon">💰</span>
            </div>
            <div class="summary-value"><?= h(money($todaySales)) ?></div>
            <div class="summary-note">Completed sales today</div>
        </div>

        <div class="summary-card red">
            <div class="summary-top">
                <span class="summary-label">Credit Balance</span>
                <span class="summary-icon">💳</span>
            </div>
            <div class="summary-value"><?= h(money($creditBalance)) ?></div>
            <div class="summary-note">Outstanding customer balances</div>
        </div>

    </section>

    <!-- FOUR CONTENT COLUMNS -->
    <section class="dashboard-columns">

        <!-- COLUMN 1: SALES OVERVIEW + CREDIT SALES -->
        <div class="dashboard-column">

            <section class="dashboard-panel">
                <div class="panel-header">
                    <h2>Sales Overview</h2>
                    <span class="badge">7 Days</span>
                </div>

                <div class="chart-container">
                    <canvas id="salesChart"></canvas>
                </div>
                <div class="chart-message" id="salesChartMessage">
                    No sales data is available for this period.
                </div>
                    
            </section>

            <section class="dashboard-panel">
                <div class="panel-header">
                    <h2>Credit Sales</h2>
                    <a href="../credit/index.php" class="panel-link">Open →</a>
                </div>

                <p style="color:var(--muted);font-size:12px;line-height:1.7;margin:0 0 15px;">
                    Review customer credit sales and follow up on outstanding balances.
                </p>

                <div style="font-size:12px;color:var(--muted);">Outstanding Balance</div>
                <div style="font-size:23px;font-weight:800;margin:8px 0 16px;">
                    <?= h(money($creditBalance)) ?>
                </div>

                <a href="../credit/index.php"
                   style="display:block;text-align:center;padding:11px;background:var(--primary);color:white;border-radius:8px;font-weight:700;font-size:12px;">
                    Manage Credit Sales
                </a>
            </section>

        </div>

        <!-- COLUMN 2: STOCK STATUS +   -->
        <div class="dashboard-column">

            <section class="dashboard-panel">
                <div class="panel-header">
                    <h2>Stock Status</h2>
                    <a href="../stock/index.php" class="panel-link">View Stock →</a>
                </div>

                <?php
                $stockTotal = max(1, $inStock + $lowStock + $outOfStock);
                ?>

                <div class="stock-status-list">

                    <div>
                        <div class="stock-status-item">
                            <div class="stock-status-left">
                                <span class="status-dot green"></span>
                                <span class="stock-status-name">In Stock</span>
                            </div>
                            <span class="stock-status-count"><?= number_format($inStock) ?></span>
                        </div>
                        <div class="status-bar">
                            <span style="width:<?= min(100, $inStock / $stockTotal * 100) ?>%;background:var(--green);"></span>
                        </div>
                    </div>

                    <div>
                        <div class="stock-status-item">
                            <div class="stock-status-left">
                                <span class="status-dot orange"></span>
                                <span class="stock-status-name">Low Stock</span>
                            </div>
                            <span class="stock-status-count"><?= number_format($lowStock) ?></span>
                        </div>
                        <div class="status-bar">
                            <span style="width:<?= min(100, $lowStock / $stockTotal * 100) ?>%;background:#f59e0b;"></span>
                        </div>
                    </div>

                    <div>
                        <div class="stock-status-item">
                            <div class="stock-status-left">
                                <span class="status-dot red"></span>
                                <span class="stock-status-name">Out of Stock</span>
                            </div>
                            <span class="stock-status-count"><?= number_format($outOfStock) ?></span>
                        </div>
                        <div class="status-bar">
                            <span style="width:<?= min(100, $outOfStock / $stockTotal * 100) ?>%;background:var(--red);"></span>
                        </div>
                    </div>

                </div>
            </section>

            <section class="dashboard-panel">
                <div class="panel-header">
                    <h2>Recent Sales</h2>
                    <a href="../reports/index.php" class="panel-link">Reports →</a>
                </div>

                <?php if (empty($recentSales)): ?>
                    <div class="empty-state">No completed sales recorded yet.</div>
                <?php else: ?>
                    <div class="table-wrap">
                        <table>
                            <thead>
                            <tr>
                                <th>Sale</th>
                                <th>Total</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($recentSales as $sale): ?>
                                <tr>
                                    <td>
                                        <span class="table-primary">
                                            <?= h($sale["sale_number"] ?: ("SALE-" . $sale["id"])) ?>
                                        </span>
                                        <span class="table-secondary">
                                            <?= h(date("d M, H:i", strtotime($sale["sale_date"]))) ?>
                                        </span>
                                    </td>
                                    <td class="amount">
                                        <?= h(money($sale["total_amount"])) ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>

        </div>

        <!-- COLUMN 3: TOP-SELLING ITEMS + LOW STOCK -->
        <div class="dashboard-column">

            <section class="dashboard-panel">
                <div class="panel-header">
                    <h2>Top-Selling Items</h2>
                    <span class="badge">30 Days</span>
                </div>

                <?php if (empty($topProducts)): ?>
                    <div class="empty-state">No product sales recorded for this period.</div>
                <?php else: ?>
                    <div class="chart-container small">
                        <canvas id="topProductsChart"></canvas>
                    </div>
                    <div class="chart-message" id="topProductsMessage">
                        No product sales data is available.
                    </div>
                <?php endif; ?>
            </section>

            <section class="dashboard-panel">
                <div class="panel-header">
                    <h2>Low Stock</h2>
                    <a href="../stock/low_stock.php" class="panel-link">View All →</a>
                </div>

                <?php if (empty($lowStockProducts)): ?>
                    <div class="empty-state">No low-stock products at the moment.</div>
                <?php else: ?>
                    <div class="table-wrap">
                        <table>
                            <thead>
                            <tr>
                                <th>Product</th>
                                <th>Stock</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($lowStockProducts as $product): ?>
                                <tr>
                                    <td>
                                        <span class="table-primary">
                                            <?= h($product["product_name"]) ?>
                                        </span>
                                        <span class="table-secondary">
                                            <?= h($product["sku"]) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <span class="badge <?= (float)$product["current_stock"] <= 0 ? "danger" : "warning" ?>">
                                            <?= h($product["current_stock"]) ?>
                                            <?= h($product["unit"]) ?>
                                        </span>
                                        <span class="table-secondary">
                                            Minimum: <?= h($product["minimum_stock"]) ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>

        
             
    </div> 
</div>
        <!-- COLUMN 4: QUICK ACTIONS, HORIZONTAL GRID -->
        <div class="dashboard-column">

            <section class="dashboard-panel">
                <div class="panel-header">
                    <h2>Quick Actions</h2>
                </div>

                <div class="quick-actions">

                    <a href="../categories/index.php" class="quick-action">
                        <span class="quick-icon">▤</span>
                        <span class="quick-action-text">
                            <strong>Categories</strong>
                            <small>Organise products</small>
                        </span>
                    </a>

                    <a href="../products/index.php" class="quick-action">
                        <span class="quick-icon">📦</span>
                        <span class="quick-action-text">
                            <strong>Products</strong>
                            <small>Add or edit items</small>
                        </span>
                    </a>

                    <a href="../stock/index.php" class="quick-action">
                        <span class="quick-icon">⇅</span>
                        <span class="quick-action-text">
                            <strong>Stock</strong>
                            <small>Manage inventory</small>
                        </span>
                    </a>

                    <a href="../pos/index.php" class="quick-action">
                        <span class="quick-icon">🛒</span>
                        <span class="quick-action-text">
                            <strong>Point of Sale</strong>
                            <small>Record a sale</small>
                        </span>
                    </a>

                    <a href="../credit/index.php" class="quick-action">
                        <span class="quick-icon">💳</span>
                        <span class="quick-action-text">
                            <strong>Credit Sales</strong>
                            <small>Manage balances</small>
                        </span>
                    </a>

                    <a href="../reports/index.php" class="quick-action">
                        <span class="quick-icon">📊</span>
                        <span class="quick-action-text">
                            <strong>Reports</strong>
                            <small>View business reports</small>
                        </span>
                    </a>

                </div>
            </section>
                 
            <!-- MONTHLY PURCHASES GRAPH -->
            <section class="dashboard-panel">
                <div class="panel-header">
                    <h2>Monthly Purchases</h2>
                    <span class="badge">2026</span>
                </div>

                <div class="chart-container">
                    <canvas id="monthlyPurchasesChart"></canvas>
                </div>

                <div class="chart-message" id="monthlyPurchasesMessage">
                    No received purchases recorded for 2026.
                </div>
            </section>
            <!-- END MONTHLY PURCHASES GRAPH -->
    
        </div>
           <!-- PURCHASE OVERVIEW -->
    <section class="purchase-section">

        <h2 class="purchase-section-title">Purchase Overview</h2>

        <div class="purchase-grid">

            <div class="purchase-card received">
                <div class="purchase-card-label">Purchases Today</div>
                <div class="purchase-card-value">
                    <?= h(money($purchasesToday)) ?>
                </div>
                <div class="purchase-card-note">Received purchase orders today</div>
            </div>

            <div class="purchase-card received">
                <div class="purchase-card-label">Purchases This Week</div>
                <div class="purchase-card-value">
                    <?= h(money($purchasesThisWeek)) ?>
                </div>
                <div class="purchase-card-note">Received purchase orders this week</div>
            </div>

            <div class="purchase-card received">
                <div class="purchase-card-label">Purchases This Month</div>
                <div class="purchase-card-value">
                    <?= h(money($purchasesThisMonth)) ?>
                </div>
                <div class="purchase-card-note">Received purchase orders this month</div>
            </div>

            <div class="purchase-card paid">
                <div class="purchase-card-label">Amount Paid Today</div>
                <div class="purchase-card-value">
                    <?= h(money($paidToday)) ?>
                </div>
                <div class="purchase-card-note">Completed payments for received orders</div>
            </div>

            <div class="purchase-card paid">
                <div class="purchase-card-label">Amount Paid This Week</div>
                <div class="purchase-card-value">
                    <?= h(money($paidThisWeek)) ?>
                </div>
                <div class="purchase-card-note">Completed payments for received orders</div>
            </div>

            <div class="purchase-card paid">
                <div class="purchase-card-label">Amount Paid This Month</div>
                <div class="purchase-card-value">
                    <?= h(money($paidThisMonth)) ?>
                </div>
                <div class="purchase-card-note">Completed payments for received orders</div>
            </div>

        </div>
    </section>
            <!-- EXPENSE OVERVIEW -->
<section class="expense-section">
    <div class="section-heading">
        <h3>Expense Overview</h3>
    </div>

    <div class="expense-grid">
        <div class="expense-card">
            <div class="expense-card-label">Expenses Today</div>
            <div class="expense-card-value">
                <?= money($expensesToday) ?>
            </div>
        </div>

        <div class="expense-card">
            <div class="expense-card-label">Expenses This Month</div>
            <div class="expense-card-value">
                <?= money($expensesThisMonth) ?>
            </div>
        </div>

        <div class="expense-card">
            <div class="expense-card-label">Expenses This Year</div>
            <div class="expense-card-value">
                <?= money($expensesThisYear) ?>
            </div>
        </div>
    </div>
</section>
<!-- END EXPENSE OVERVIEW -->
     <!-- CUSTOMER PAYMENTS OVERVIEW -->
<section class="customer-payments-section">

    <div class="section-heading">
        <h3>Customer Payments Overview</h3>
    </div>

    <div class="expense-grid">

        <div class="expense-card">
            <div class="expense-card-label">Cash Received</div>
            <div class="expense-card-value">
                Today: <?= money($customerPayments["cash_today"]) ?>
            </div>
            <div class="expense-card-value">
                This Week: <?= money($customerPayments["cash_week"]) ?>
            </div>
            <div class="expense-card-value">
                This Month: <?= money($customerPayments["cash_month"]) ?>
            </div>
        </div>

        <div class="expense-card">
            <div class="expense-card-label">M-Pesa Received</div>
            <div class="expense-card-value">
                Today: <?= money($customerPayments["mpesa_today"]) ?>
            </div>
            <div class="expense-card-value">
                This Week: <?= money($customerPayments["mpesa_week"]) ?>
            </div>
            <div class="expense-card-value">
                This Month: <?= money($customerPayments["mpesa_month"]) ?>
            </div>
        </div>

        <div class="expense-card">
            <div class="expense-card-label">Other Payments</div>
            <div class="expense-card-value">
                Today: <?= money($customerPayments["other_today"]) ?>
            </div>
            <div class="expense-card-value">
                This Week: <?= money($customerPayments["other_week"]) ?>
            </div>
            <div class="expense-card-value">
                This Month: <?= money($customerPayments["other_month"]) ?>
            </div>
        </div>

    </div>
</section>
<!-- END CUSTOMER PAYMENTS OVERVIEW -->
    </section>

    <footer style="padding:25px 0 10px;text-align:center;color:var(--muted);font-size:11px;">
        Inventory Management System &copy; <?= date("Y") ?>
    </footer>

</main>

<script>
    // MOBILE SIDEBAR
    const sidebar = document.getElementById("sidebar");
    const menuToggle = document.getElementById("menuToggle");
    const sidebarOverlay = document.getElementById("sidebarOverlay");

    function closeSidebar() {
        sidebar.classList.remove("open");
        sidebarOverlay.classList.remove("show");
    }

    if (menuToggle) {
        menuToggle.addEventListener("click", function () {
            sidebar.classList.toggle("open");
            sidebarOverlay.classList.toggle("show");
        });
    }

    sidebarOverlay.addEventListener("click", closeSidebar);

    // SALES CHART
    const salesLabels = <?= json_encode($salesLabels) ?>;
    const salesValues = <?= json_encode($salesValues) ?>;

    const salesCanvas = document.getElementById("salesChart");
    const salesMessage = document.getElementById("salesChartMessage");

    if (salesCanvas) {
        if (salesValues.every(value => Number(value) === 0)) {
            salesCanvas.style.display = "none";
            salesMessage.style.display = "block";
        } else {
            new Chart(salesCanvas, {
                type: "line",
                data: {
                    labels: salesLabels,
                    datasets: [{
                        label: "Sales (KSh)",
                        data: salesValues,
                        borderColor: "#2563eb",
                        backgroundColor: "rgba(37, 99, 235, 0.12)",
                        borderWidth: 2,
                        fill: true,
                        tension: 0.35,
                        pointRadius: 3,
                        pointHoverRadius: 5
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: { display: false },
                        tooltip: {
                            callbacks: {
                                label: function (context) {
                                    return "KSh " +
                                        Number(context.parsed.y).toLocaleString();
                                }
                            }
                        }
                    },
                    scales: {
                        y: {
                            beginAtZero: true,
                            ticks: {
                                maxTicksLimit: 5,
                                callback: function (value) {
                                    return "KSh " + Number(value).toLocaleString();
                                }
                            },
                            grid: { color: "#eef2f7" }
                        },
                        x: {
                            grid: { display: false },
                            ticks: { maxRotation: 0 }
                        }
                    }
                }
            });
        }
    }

    // TOP-SELLING PRODUCTS CHART
    const topLabels = <?= json_encode($topProductLabels) ?>;
    const topValues = <?= json_encode($topProductValues) ?>;

    const topCanvas = document.getElementById("topProductsChart");
    const topMessage = document.getElementById("topProductsMessage");

    if (topCanvas) {
        if (topValues.length === 0) {
            topCanvas.style.display = "none";
            if (topMessage) {
                topMessage.style.display = "block";
            }
        } else {
            new Chart(topCanvas, {
                type: "bar",
                data: {
                    labels: topLabels,
                    datasets: [{
                        label: "Quantity Sold",
                        data: topValues,
                        backgroundColor: [
                            "#2563eb",
                            "#16a34a",
                            "#f59e0b",
                            "#8b5cf6",
                            "#06b6d4"
                        ],
                        borderRadius: 5,
                        maxBarThickness: 30
                    }]
                },
                options: {
                    indexAxis: "y",
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: { display: false },
                        tooltip: {
                            callbacks: {
                                label: function (context) {
                                    return "Quantity sold: " + context.parsed.x;
                                }
                            }
                        }
                    },
                    scales: {
                        x: {
                            beginAtZero: true,
                            ticks: { precision: 0, maxTicksLimit: 5 },
                            grid: { color: "#eef2f7" }
                        },
                        y: {
                            grid: { display: false },
                            ticks: {
                                font: { size: 10 }
                            }
                        }
                    }
                }
            });
        }
    }
     
    // MONTHLY PURCHASES CHART - 2026
    const purchaseLabels = <?= json_encode($purchaseLabels) ?>;
    const purchaseValues = <?= json_encode($purchaseValues) ?>;

    const purchaseCanvas = document.getElementById("monthlyPurchasesChart");
    const purchaseMessage = document.getElementById("monthlyPurchasesMessage");

    if (purchaseCanvas) {
        if (purchaseValues.every(value => Number(value) === 0)) {
            purchaseCanvas.style.display = "none";
            purchaseMessage.style.display = "block";
        } else {
            new Chart(purchaseCanvas, {
                type: "bar",
                data: {
                    labels: purchaseLabels,
                    datasets: [{
                        label: "Purchases (KSh)",
                        data: purchaseValues,
                        backgroundColor: "#2563eb",
                        borderRadius: 5,
                        maxBarThickness: 35
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            display: false
                        },
                        tooltip: {
                            callbacks: {
                                label: function (context) {
                                    return "Purchases: KSh " +
                                        Number(context.parsed.y).toLocaleString();
                                }
                            }
                        }
                    },
                    scales: {
                        y: {
                            beginAtZero: true,
                            ticks: {
                                maxTicksLimit: 5,
                                callback: function (value) {
                                    return "KSh " + Number(value).toLocaleString();
                                }
                            },
                            grid: {
                                color: "#eef2f7"
                            }
                        },
                        x: {
                            grid: {
                                display: false
                            },
                            ticks: {
                                maxRotation: 0
                            }
                        }
                    }
                }
            });
        }
    }

</script>

</body>
</html>
