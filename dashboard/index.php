<?php

require_once "../auth/check_auth.php";

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Dashboard | Inventory Management System</title>

    <link rel="stylesheet" href="dashboard.css">
</head>

<body>

    <div class="dashboard-container">

        <!-- =========================
             SIDEBAR
        ========================== -->
        <aside class="sidebar">

            <!-- Logo -->
            <div class="sidebar-header">

                <div class="sidebar-logo">
                    📦
                </div>

                <div>
                    <h2>Inventory</h2>
                    <span>Management System</span>
                </div>

            </div>


            <!-- Navigation -->
            <nav class="sidebar-menu">

                <!-- Dashboard -->
                <a href="index.php" class="menu-item active">
                    <span class="menu-icon">🏠</span>
                    <span>Dashboard</span>
                </a>


                <!-- Categories -->
                <a href="../categories/index.php" class="menu-item">
                    <span class="menu-icon">📁</span>
                    <span>Categories</span>
                </a>


                <!-- Products -->
                <a href="../products/index.php" class="menu-item">
                    <span class="menu-icon">📦</span>
                    <span>Products</span>
                </a>


                <!-- Stock Management -->
                <a href="../stock/index.php" class="menu-item">
                    <span class="menu-icon">📊</span>
                    <span>Stock Management</span>
                </a>


                <!-- Point of Sale -->
                <a href="../pos/index.php" class="menu-item">
                    <span class="menu-icon">🛒</span>
                    <span>Point of Sale</span>
                </a>


                <!-- Credit Sales -->
                <a href="../credit/index.php" class="menu-item">
                    <span class="menu-icon">💳</span>
                    <span>Credit Sales</span>
                </a>


                <!-- Returns -->
                <a href="../returns/index.php" class="menu-item">
                    <span class="menu-icon">↩️</span>
                    <span>Returns</span>
                </a>


                 <a href="../purchasing/purchase_orders.php" class="menu-item">
    <span class="menu-icon">🧾</span>
    <span>Purchases</span>
</a>


                <!-- Suppliers -->
                <a href="../suppliers/index.php" class="menu-item">
                    <span class="menu-icon">🚚</span>
                    <span>Suppliers</span>
                </a>


                <!-- Customers -->
                <a href="../customers/index.php" class="menu-item">
                    <span class="menu-icon">👥</span>
                    <span>Customers</span>
                </a>


                <!-- Expenses -->
                <a href="../expenses/index.php" class="menu-item">
                    <span class="menu-icon">💰</span>
                    <span>Expenses</span>
                </a>


                <!-- Reports -->
                <a href="../reports/index.php" class="menu-item">
                    <span class="menu-icon">📈</span>
                    <span>Reports</span>
                </a>


                <!-- Users -->
                <a href="../users/index.php" class="menu-item">
                    <span class="menu-icon">👤</span>
                    <span>Users</span>
                </a>


                <!-- Settings -->
                <a href="../settings/index.php" class="menu-item">
                    <span class="menu-icon">⚙️</span>
                    <span>Settings</span>
                </a>


                <!-- Logout -->
                <a href="../auth/logout.php" class="menu-item logout-item">
                    <span class="menu-icon">🚪</span>
                    <span>Logout</span>
                </a>

            </nav>

        </aside>


        <!-- =========================
             MAIN CONTENT
        ========================== -->
        <main class="main-content">


            <!-- TOP BAR -->
            <header class="topbar">

                <div>
                    <h1>Dashboard</h1>
                    <p>Welcome to your inventory management system</p>
                </div>


                <div class="user-info">

                    <div class="user-avatar">
                        <?php echo strtoupper(substr($_SESSION["full_name"], 0, 1)); ?>
                    </div>

                    <div class="user-details">

                        <strong>
                            <?php echo htmlspecialchars($_SESSION["full_name"]); ?>
                        </strong>

                        <span>
                            <?php echo ucfirst(htmlspecialchars($_SESSION["role"])); ?>
                        </span>

                    </div>

                </div>

            </header>


            <!-- =========================
                 DASHBOARD CONTENT
            ========================== -->
            <section class="dashboard-content">


                <!-- STAT CARDS -->
                <div class="stats-grid">


                    <!-- Products -->
                    <div class="stat-card">

                        <div class="stat-icon">
                            📦
                        </div>

                        <div class="stat-info">

                            <span class="stat-title">
                                Total Products
                            </span>

                            <strong class="stat-value">
                                0
                            </strong>

                        </div>

                    </div>


                    <!-- Stock -->
                    <div class="stat-card">

                        <div class="stat-icon">
                            📊
                        </div>

                        <div class="stat-info">

                            <span class="stat-title">
                                Stock Items
                            </span>

                            <strong class="stat-value">
                                0
                            </strong>

                        </div>

                    </div>


                    <!-- Sales -->
                    <div class="stat-card">

                        <div class="stat-icon">
                            🛒
                        </div>

                        <div class="stat-info">

                            <span class="stat-title">
                                Today's Sales
                            </span>

                            <strong class="stat-value">
                                KSh 0.00
                            </strong>

                        </div>

                    </div>


                    <!-- Credit -->
                    <div class="stat-card">

                        <div class="stat-icon">
                            💳
                        </div>

                        <div class="stat-info">

                            <span class="stat-title">
                                Credit Balance
                            </span>

                            <strong class="stat-value">
                                KSh 0.00
                            </strong>

                        </div>

                    </div>


                </div>


                <!-- =========================
                     LOWER DASHBOARD
                ========================== -->
                <div class="dashboard-grid">


                    <!-- RECENT SALES -->
                    <div class="dashboard-panel">

                        <div class="panel-header">

                            <div>
                                <h2>Recent Sales</h2>
                                <p>Latest transactions</p>
                            </div>

                            <a href="../pos/index.php">
                                View POS
                            </a>

                        </div>


                        <div class="empty-state">

                            <div class="empty-icon">
                                🛒
                            </div>

                            <h3>No Sales Yet</h3>

                            <p>
                                Sales transactions will appear here.
                            </p>

                        </div>

                    </div>


                    <!-- LOW STOCK -->
                    <div class="dashboard-panel">

                        <div class="panel-header">

                            <div>
                                <h2>Low Stock</h2>
                                <p>Products that need attention</p>
                            </div>

                            <a href="../stock/index.php">
                                View Stock
                            </a>

                        </div>


                        <div class="empty-state">

                            <div class="empty-icon">
                                📦
                            </div>

                            <h3>No Low Stock Items</h3>

                            <p>
                                Low-stock products will appear here.
                            </p>

                        </div>

                    </div>


                </div>


                <!-- =========================
                     QUICK ACTIONS
                ========================== -->
                <div class="quick-actions-panel">

                    <div class="panel-header">

                        <div>
                            <h2>Quick Actions</h2>
                            <p>Frequently used functions</p>
                        </div>

                    </div>


                    <div class="quick-actions">


                        <a href="../categories/index.php" class="quick-action">
                            <span>📁</span>
                            <strong>Categories</strong>
                            <small>Manage categories</small>
                        </a>


                        <a href="../products/index.php" class="quick-action">
                            <span>📦</span>
                            <strong>Products</strong>
                            <small>Manage products</small>
                        </a>


                        <a href="../stock/index.php" class="quick-action">
                            <span>📊</span>
                            <strong>Stock</strong>
                            <small>Manage inventory</small>
                        </a>


                        <a href="../pos/index.php" class="quick-action">
                            <span>🛒</span>
                            <strong>POS</strong>
                            <small>Make a sale</small>
                        </a>


                        <a href="../customers/index.php" class="quick-action">
                            <span>👥</span>
                            <strong>Customers</strong>
                            <small>Manage customers</small>
                        </a>


                        <a href="../reports/index.php" class="quick-action">
                            <span>📈</span>
                            <strong>Reports</strong>
                            <small>View reports</small>
                        </a>


                    </div>

                </div>


            </section>


        </main>

    </div>

</body>

</html>