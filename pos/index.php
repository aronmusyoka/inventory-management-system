
<?php
require_once "../auth/check_auth.php";
require_once "../config/database.php";

$role = $_SESSION["role"] ?? "";

if (!in_array($role, ["admin", "cashier"], true)) {
    http_response_code(403);
    exit("Access denied.");
}

$userId = (int)($_SESSION["user_id"] ?? 0);
$userName = $_SESSION["full_name"] ?? $_SESSION["username"] ?? "User";

/* Find the current user's open till session */
$stmt = $pdo->prepare("
    SELECT id, session_number, opening_cash, opened_at, status
    FROM pos_sessions
    WHERE cashier_id = :cashier_id
      AND status = 'OPEN'
    ORDER BY id DESC
    LIMIT 1
");
$stmt->execute([":cashier_id" => $userId]);
$openSession = $stmt->fetch(PDO::FETCH_ASSOC);

/* Load active customers */
$customers = [];

try {
    $customerStmt = $pdo->query("
        SELECT id, customer_code, full_name, phone, customer_type
        FROM customers
        WHERE status = 'active'
        ORDER BY full_name ASC
    ");
    $customers = $customerStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $customers = [];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Point of Sale | Inventory System</title>
    <link rel="stylesheet" href="pos.css">

    <style>
        .add-to-cart-button {
            display: block;
            width: 100%;
            margin-top: 12px;
            padding: 12px 16px;
            background: #1769aa;
            color: #fff;
            border: 0;
            border-radius: 6px;
            font-weight: 700;
            font-size: 15px;
            cursor: pointer;
        }
        .add-to-cart-button:hover { background: #0f5187; }
        .add-to-cart-button:disabled {
            opacity: .5;
            cursor: not-allowed;
        }
        .product-result-card {
            border: 1px solid #ddd;
            border-radius: 8px;
            padding: 15px;
            margin-bottom: 14px;
            background: #fff;
        }
        .product-unit-select {
            width: 100%;
            padding: 10px;
            margin-top: 6px;
            box-sizing: border-box;
        }
        .product-unit-label {
            display: block;
            margin-top: 12px;
            font-weight: 600;
        }
        .selected-unit-info {
            margin-top: 8px;
            font-size: 13px;
        }
        .cart-item {
            border-bottom: 1px solid #ddd;
            padding: 12px 0;
        }
        .cart-item-name {
            display: block;
            margin-bottom: 6px;
        }
        .cart-item-controls {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
            margin-top: 10px;
        }
        .cart-quantity-input {
            width: 90px;
            padding: 7px;
            margin-left: 5px;
        }
        .empty-products, .empty-cart, .search-error {
            padding: 15px;
        }
        .session-badge {
            display: inline-block;
            padding: 8px 10px;
            border-radius: 5px;
            background: #e7f3ff;
        }
        .pricing-type-section {
            margin: 15px 0;
            padding: 12px;
            border: 1px solid #ddd;
            border-radius: 7px;
            background: #f8fafc;
        }
        .pricing-type-section label {
            display: block;
            font-weight: 700;
            margin-bottom: 7px;
        }
        .pricing-type-section select {
            width: 100%;
            padding: 10px;
            box-sizing: border-box;
            border: 1px solid #ccc;
            border-radius: 5px;
        }
        .pricing-type-help {
            font-size: 12px;
            color: #555;
            margin-bottom: 0;
        }
        .price-type-badge {
            display: inline-block;
            margin-top: 5px;
            padding: 3px 7px;
            border-radius: 4px;
            background: #e7f3ff;
            font-size: 12px;
            font-weight: 700;
        }
        .payment-lines {
            display: flex;
            flex-direction: column;
            gap: 12px;
            margin: 12px 0;
        }
        .payment-line {
            border: 1px solid #ddd;
            border-radius: 8px;
            padding: 12px;
            background: #fff;
        }
        .payment-line-grid {
            display: grid;
            grid-template-columns: 1fr;
            gap: 10px;
        }
        .payment-line label {
            display: block;
            font-weight: 600;
            margin-bottom: 5px;
        }
        .payment-line input, .payment-line select {
            box-sizing: border-box;
            width: 100%;
            padding: 10px;
            border: 1px solid #ccc;
            border-radius: 5px;
        }
        .payment-line-actions {
            display: flex;
            justify-content: flex-end;
            margin-top: 10px;
        }
        .remove-payment-button {
            border: 0;
            border-radius: 5px;
            padding: 8px 12px;
            color: #fff;
            background: #b42318;
            cursor: pointer;
        }
        .remove-payment-button:disabled,
        .add-payment-button:disabled {
            opacity: .45;
            cursor: not-allowed;
        }
        .add-payment-button {
            width: 100%;
            padding: 10px 12px;
            border: 1px solid #1769aa;
            border-radius: 5px;
            color: #1769aa;
            background: #fff;
            font-weight: 700;
            cursor: pointer;
        }
        .payment-summary {
            margin-top: 12px;
            padding: 12px;
            background: #f5f7fa;
            border-radius: 6px;
        }
        .payment-summary-row {
            display: flex;
            justify-content: space-between;
            gap: 12px;
            margin: 8px 0;
        }
        .payment-notice {
            margin-top: 10px;
            font-size: 13px;
            line-height: 1.5;
        }
        .payment-notice.warning { color: #b42318; }
        .payment-notice.success { color: #067647; }
        @media (min-width: 520px) {
            .payment-line-grid {
                grid-template-columns: 1fr 1fr;
            }
            .payment-reference-field {
                grid-column: 1 / -1;
            }
        }
    </style>
</head>

<body>
<div class="pos-page">
    <header class="pos-header">
        <div class="pos-title">
            <h1>Point of Sale</h1>
            <p>Cashier: <strong><?= htmlspecialchars($userName) ?></strong></p>
        </div>
         <button
    type="button"
    class="btn btn-primary"
    onclick="window.open(
        'reports.php',
        'SalesReport',
        'width=1400,height=850,resizable=yes,scrollbars=yes'
    );">
    Sales Report 
</button>
<a href="mpesa_transactions.php" class="btn btn-primary">
    M-Pesa Transactions
</a>
        <div class="pos-header-actions">
            <?php if ($openSession): ?>
                <span class="session-badge">
                    Session: <?= htmlspecialchars($openSession["session_number"]) ?>
                </span>
                <a href="cash_movement.php" class="btn btn-primary">Cash In / Cash Out</a>
                <a href="close_session.php?id=<?= (int)$openSession["id"] ?>" class="btn btn-danger">Close Till</a>
            <?php else: ?>
                <a href="open_session.php" class="btn btn-success">Open Till</a>
            <?php endif; ?>

            <a href="../dashboard/index.php" class="btn btn-dark">← Dashboard</a>
        </div>
    </header>

    <?php if (!$openSession): ?>
        <div class="session-warning">
            <strong>No open cashier session.</strong>
            <span>Open a till session before processing sales.</span>
            <a href="open_session.php" class="btn btn-success">Open Till</a>
        </div>
    <?php endif; ?>

    <main class="pos-workspace">
        <!-- PRODUCTS -->
        <section class="products-panel">
            <div class="panel-header">
                <div>
                    <h2>Products</h2>
                    <p>Search products by name, SKU or barcode.</p>
                </div>
            </div>
     
            <div class="product-search">
                <input
                    type="text"
                    id="productSearch"
                    placeholder="Search product, SKU or scan barcode..."
                    autocomplete="off"
                    <?= !$openSession ? "disabled" : "" ?>
                >
                <button
                    type="button"
                    id="searchButton"
                    class="btn btn-primary"
                    <?= !$openSession ? "disabled" : "" ?>
                >Search</button>
            </div>

            <div id="productResults" class="product-results">
                <div class="empty-products">
                    <div class="empty-icon">🛒</div>
                    <h3>Start a Sale</h3>
                    <p>Search for a product to add it to the cart.</p>
                </div>
            </div>
        </section>

        <!-- CART -->
        <section class="cart-panel">
            <div class="panel-header">
                <div>
                    <h2>Current Sale</h2>
                    <p>Review items before payment.</p>
                </div>
                <button
                    type="button"
                    id="clearCartButton"
                    class="btn btn-secondary"
                    <?= !$openSession ? "disabled" : "" ?>
                >Clear</button>
            </div>

            <!-- CUSTOMER -->
            <div class="customer-section">
                <label for="customerSelect">
                    Customer <span class="optional">Optional</span>
                </label>

                <select id="customerSelect" <?= !$openSession ? "disabled" : "" ?>>
                    <option value="" data-customer-type="RETAIL">Walk-in Customer</option>

                    <?php foreach ($customers as $customer): ?>
                        <option
                            value="<?= (int)$customer["id"] ?>"
                            data-customer-type="<?= htmlspecialchars(strtoupper($customer["customer_type"] ?? "RETAIL")) ?>"
                        >
                            <?= htmlspecialchars($customer["full_name"]) ?>
                            <?php if (!empty($customer["phone"])): ?>
                                — <?= htmlspecialchars($customer["phone"]) ?>
                            <?php endif; ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- PRICE TYPE -->
            <div class="pricing-type-section">
                <label for="pricingType">Price Type</label>
                <select id="pricingType" <?= !$openSession ? "disabled" : "" ?>>
                    <option value="RETAIL">Retail Price</option>
                    <option value="WHOLESALE">Wholesale Price</option>
                </select>
                <p class="pricing-type-help">
                    Choose the pricing for this sale. Prices update when you change this selection.
                </p>
            </div>

            <div id="cartItems" class="cart-items">
                <div class="empty-cart">
                    <div class="empty-icon">🛍️</div>
                    <p>No items in the cart.</p>
                </div>
            </div>

            <!-- TOTALS -->
            <div class="sale-summary">
                <div class="summary-row">
                    <span>Subtotal</span>
                    <strong id="subtotal">KSh 0.00</strong>
                </div>
                <div class="summary-row">
                    <span>Discount</span>
                    <strong id="discount">KSh 0.00</strong>
                </div>
                <div class="summary-row">
                    <span>Tax</span>
                    <strong id="tax">KSh 0.00</strong>
                </div>
                <div class="summary-row total-row">
                    <span>Total</span>
                    <strong id="total">KSh 0.00</strong>
                </div>
            </div>

            <!-- SPLIT PAYMENT -->
            <div class="payment-section">
                <h3>Payment</h3>
                <p>Add one or more payment methods, for example cash plus M-Pesa.</p>

                <div id="paymentLines" class="payment-lines"></div>

                <button
                    type="button"
                    id="addPaymentButton"
                    class="add-payment-button"
                    <?= !$openSession ? "disabled" : "" ?>
                >+ Add Another Payment</button>

                <div class="payment-summary">
                    <div class="payment-summary-row">
                        <span>Total sale</span>
                        <strong id="paymentSaleTotal">KSh 0.00</strong>
                    </div>
                    <div class="payment-summary-row">
                        <span>Amount entered</span>
                        <strong id="combinedPaid">KSh 0.00</strong>
                    </div>
                    <div class="payment-summary-row">
                        <span>Remaining balance</span>
                        <strong id="remainingAmount">KSh 0.00</strong>
                    </div>
                    <div class="payment-summary-row change-row">
                        <span>Cash change</span>
                        <strong id="changeAmount">KSh 0.00</strong>
                    </div>
                    <p id="paymentNotice" class="payment-notice" aria-live="polite"></p>
                    <div id="mpesaStatusArea" class="payment-notice" aria-live="polite"></div>
                </div>

                <button
                    type="button"
                    id="completeSaleButton"
                    class="complete-sale"
                    <?= !$openSession ? "disabled" : "" ?>
                >Complete Sale</button>
            </div>
        </section>
    </main>
</div>

<script>
"use strict";

/* ELEMENTS */
const totalElement = document.getElementById("total");
const changeElement = document.getElementById("changeAmount");
const searchButton = document.getElementById("searchButton");
const productSearch = document.getElementById("productSearch");
const productResults = document.getElementById("productResults");
const cartItemsContainer = document.getElementById("cartItems");
const clearCartButton = document.getElementById("clearCartButton");
const completeSaleButton = document.getElementById("completeSaleButton");
const paymentLinesContainer = document.getElementById("paymentLines");
const addPaymentButton = document.getElementById("addPaymentButton");
const paymentNotice = document.getElementById("paymentNotice");
const mpesaStatusArea = document.getElementById("mpesaStatusArea");
const customerSelect = document.getElementById("customerSelect");
const pricingTypeSelect = document.getElementById("pricingType");

/* CART AND PAYMENTS */
const cart = [];
let nextPaymentId = 1;
let searchRequestId = 0;

let paymentLines = [{
    id: nextPaymentId++,
    method: "CASH",
    amount: "",
    reference: "",
    phone:""
}];

/* HELPERS */
function formatMoney(amount) {
    return "KSh " + Number(amount || 0).toLocaleString("en-KE", {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2
    });
}

function createTextElement(tag, className, text) {
    const element = document.createElement(tag);
    if (className) element.className = className;
    element.textContent = text;
    return element;
}

function getTotal() {
    const text = totalElement.textContent
        .replace("KSh", "")
        .replace(/,/g, "")
        .trim();
    const value = parseFloat(text);
    return Number.isFinite(value) ? value : 0;
}

function getPricingType() {
    return pricingTypeSelect.value === "WHOLESALE" ? "WHOLESALE" : "RETAIL";
}

function getUnitPrice(unit) {
    return getPricingType() === "WHOLESALE"
        ? Number(unit.wholesale_price || 0)
        : Number(unit.selling_price || 0);
}

function roundMoney(value) {
    return Math.round((value + Number.EPSILON) * 100) / 100;
}


function getEnteredPayments() {
    return paymentLines.map(function(line) {
        return {
            method: line.method,
            amount: line.amount === "" ? 0 : Number(line.amount),
            reference: line.reference.trim(),
            phone: line.method === "MPESA"
                ? (line.phone || "").trim()
                : ""
        };
    }).filter(function(line) {
        return Number.isFinite(line.amount) && line.amount > 0;
    });
}


/*
 * Applies the selected price type to all cart items.
 * Wholesale pricing is rejected if any item has no positive wholesale price.
 */
function applyPricingTypeToCart(showAlert = true) {
    const type = getPricingType();

    if (type === "WHOLESALE") {
        const missingPrice = cart.find(function(item) {
            return !Number.isFinite(item.wholesalePrice) ||
                item.wholesalePrice <= 0;
        });

        if (missingPrice) {
            pricingTypeSelect.value = "RETAIL";

            cart.forEach(function(item) {
                item.unitPrice = item.retailPrice;
            });

            renderCart();

            if (showAlert) {
                alert(
                    "Wholesale price is missing or zero for " +
                    missingPrice.productName + " (" + missingPrice.unitName +
                    "). Configure its wholesale price before using wholesale pricing."
                );
            }
            return false;
        }
    }

    cart.forEach(function(item) {
        item.unitPrice = type === "WHOLESALE"
            ? item.wholesalePrice
            : item.retailPrice;
    });

    renderCart();
    refreshDisplayedUnitPrices();
    return true;
}

/* UPDATE PRICE INFORMATION IN EXISTING SEARCH RESULTS */
function refreshDisplayedUnitPrices() {
    document.querySelectorAll(".product-result-card").forEach(function(card) {
        const info = card.querySelector(".selected-unit-info");
        const unitSelect = card.querySelector(".product-unit-select");

        if (info && unitSelect) {
            unitSelect.dispatchEvent(new Event("change"));
        }
    });
}

/* PAYMENT SUMMARY */
function updatePaymentSummary() {
    const total = getTotal();
    const enteredPayments = getEnteredPayments();

    const enteredTotal = roundMoney(enteredPayments.reduce(function(sum, payment) {
        return sum + payment.amount;
    }, 0));

    const isSingleCashPayment =
        enteredPayments.length === 1 &&
        enteredPayments[0].method === "CASH";

    let change = 0;
    let remaining = total - enteredTotal;

    if (isSingleCashPayment && enteredTotal > total) {
        change = enteredTotal - total;
        remaining = 0;
    }

    document.getElementById("paymentSaleTotal").textContent = formatMoney(total);
    document.getElementById("combinedPaid").textContent = formatMoney(enteredTotal);
    document.getElementById("remainingAmount").textContent =
        formatMoney(Math.max(remaining, 0));

    changeElement.textContent = formatMoney(change);
    paymentNotice.className = "payment-notice";

    if (enteredPayments.length === 0) {
        paymentNotice.textContent =
            "Enter a payment amount. Unpaid balances require a CREDIT customer.";
    } else if (enteredTotal > total && !isSingleCashPayment) {
        paymentNotice.textContent =
            "Payments exceed the sale total. Change is available only for a single cash payment.";
        paymentNotice.classList.add("warning");
    } else if (remaining > 0.009) {
        paymentNotice.textContent =
            "The remaining balance can be recorded only for a CREDIT customer with sufficient available credit.";
        paymentNotice.classList.add("warning");
    } else if (isSingleCashPayment && change > 0) {
        paymentNotice.textContent = "Cash change will be " + formatMoney(change) + ".";
        paymentNotice.classList.add("success");
    } else {
        paymentNotice.textContent = "Payment amounts are within the sale total.";
        paymentNotice.classList.add("success");
    }
}

/* RENDER PAYMENT LINES */
function renderPaymentLines() {
    paymentLinesContainer.replaceChildren();

    paymentLines.forEach(function(line, index) {
        const card = document.createElement("div");
        card.className = "payment-line";
        card.appendChild(createTextElement("strong", "", "Payment " + (index + 1)));

        const grid = document.createElement("div");
        grid.className = "payment-line-grid";

        const methodWrapper = document.createElement("div");
        const methodLabel = document.createElement("label");
        const methodSelect = document.createElement("select");

        methodLabel.htmlFor = "paymentMethod_" + line.id;
        methodLabel.textContent = "Payment Method";
        methodSelect.id = "paymentMethod_" + line.id;

        [
            ["CASH", "Cash"],
            ["MPESA", "M-Pesa"],
            ["CARD", "Card"],
            ["BANK_TRANSFER", "Bank Transfer"],
            ["OTHER", "Other"]
        ].forEach(function(method) {
            const option = document.createElement("option");
            option.value = method[0];
            option.textContent = method[1];
            option.selected = line.method === method[0];
            methodSelect.appendChild(option);
        });

        methodSelect.addEventListener("change", function() {
            line.method = methodSelect.value;
            renderPaymentLines();
            /*updatePaymentSummary();*/
        });

        methodWrapper.append(methodLabel, methodSelect);
        grid.appendChild(methodWrapper);

        const amountWrapper = document.createElement("div");
        const amountLabel = document.createElement("label");
        const amountInput = document.createElement("input");

        amountLabel.htmlFor = "paymentAmount_" + line.id;
        amountLabel.textContent = "Amount";
        amountInput.id = "paymentAmount_" + line.id;
        amountInput.type = "number";
        amountInput.min = "0";
        amountInput.step = "0.01";
        amountInput.inputMode = "decimal";
        amountInput.placeholder = "0.00";
        amountInput.value = line.amount;

        amountInput.addEventListener("input", function() {
            line.amount = amountInput.value;
            updatePaymentSummary();
        });

        amountWrapper.append(amountLabel, amountInput);
        grid.appendChild(amountWrapper);

        const referenceWrapper = document.createElement("div");
        referenceWrapper.className = "payment-reference-field";

        const referenceLabel = document.createElement("label");
        const referenceInput = document.createElement("input");

        referenceLabel.htmlFor = "paymentReference_" + line.id;
        referenceLabel.textContent = "Payment Reference (Optional)";
        referenceInput.id = "paymentReference_" + line.id;
        referenceInput.type = "text";
        referenceInput.maxLength = 100;
        referenceInput.placeholder = "M-Pesa receipt or transaction reference";
        referenceInput.value = line.reference;

        referenceInput.addEventListener("input", function() {
            line.reference = referenceInput.value;
        });

        referenceWrapper.append(referenceLabel, referenceInput);
        
grid.appendChild(referenceWrapper);

// Show a phone-number field only for M-Pesa.
if (line.method === "MPESA") {
    const phoneWrapper = document.createElement("div");
    phoneWrapper.className = "payment-phone-field";

    const phoneLabel = document.createElement("label");
    const phoneInput = document.createElement("input");

    phoneLabel.htmlFor = "paymentPhone_" + line.id;
    phoneLabel.textContent = "M-Pesa Phone Number";

    phoneInput.id = "paymentPhone_" + line.id;
    phoneInput.type = "tel";
    phoneInput.inputMode = "numeric";
    phoneInput.autocomplete = "tel";
    phoneInput.placeholder = "e.g. 0712345678";
    phoneInput.maxLength = 12;
    phoneInput.value = line.phone || "";

    phoneInput.addEventListener("input", function() {
        line.phone = phoneInput.value.trim();
    });

    phoneWrapper.append(phoneLabel, phoneInput);
    grid.appendChild(phoneWrapper);
}

card.appendChild(grid);

        /*grid.appendChild(referenceWrapper);
        card.appendChild(grid);*/

        const actions = document.createElement("div");
        actions.className = "payment-line-actions";

        const removeButton = document.createElement("button");
        removeButton.type = "button";
        removeButton.className = "remove-payment-button";
        removeButton.textContent = "Remove Payment";
        removeButton.disabled = paymentLines.length <= 1;

        removeButton.addEventListener("click", function() {
            if (paymentLines.length <= 1) return;

            paymentLines = paymentLines.filter(function(existingLine) {
                return existingLine.id !== line.id;
            });

            renderPaymentLines();
        });

        actions.appendChild(removeButton);
        card.appendChild(actions);
        paymentLinesContainer.appendChild(card);
    });

    addPaymentButton.disabled = paymentLines.length >= 10;
    updatePaymentSummary();
}

addPaymentButton.addEventListener("click", function() {
    if (paymentLines.length >= 10) {
        alert("You can add a maximum of 10 payment lines.");
        return;
    }

    paymentLines.push({
        id: nextPaymentId++,
        method: "MPESA",
        amount: "",
        reference: "",
        phone:""
    });

    renderPaymentLines();
});

/* TOTALS */
function updateTotals() {
    let subtotal = 0;
    let tax = 0;

    cart.forEach(function(item) {
        const lineSubtotal = item.quantity * item.unitPrice;
        subtotal += lineSubtotal;
        tax += lineSubtotal * item.taxRate / 100;
    });

    document.getElementById("subtotal").textContent = formatMoney(subtotal);
    document.getElementById("discount").textContent = formatMoney(0);
    document.getElementById("tax").textContent = formatMoney(tax);
    document.getElementById("total").textContent = formatMoney(subtotal + tax);

    updatePaymentSummary();
}

/* DISPLAY CART */
function renderCart() {
    cartItemsContainer.replaceChildren();

    if (cart.length === 0) {
        const empty = document.createElement("div");
        empty.className = "empty-cart";
        empty.appendChild(createTextElement("div", "empty-icon", "🛍️"));
        empty.appendChild(createTextElement("p", "", "No items in the cart."));
        cartItemsContainer.appendChild(empty);
        updateTotals();
        return;
    }

    const priceTypeLabel = getPricingType() === "WHOLESALE" ? "Wholesale" : "Retail";

    cart.forEach(function(item, index) {
        const row = document.createElement("div");
        row.className = "cart-item";

        row.appendChild(createTextElement("strong", "cart-item-name", item.productName));
        row.appendChild(createTextElement("span", "price-type-badge", priceTypeLabel + " price"));

        row.appendChild(createTextElement(
            "p",
            "cart-item-details",
            item.unitName + " × " + item.quantity +
            " @ " + formatMoney(item.unitPrice) +
            " = " + formatMoney(item.quantity * item.unitPrice)
        ));

        const controls = document.createElement("div");
        controls.className = "cart-item-controls";

        const qtyLabel = createTextElement("label", "", "Quantity ");
        const qtyInput = document.createElement("input");

        qtyInput.type = "number";
        qtyInput.min = "0.0001";
        qtyInput.step = "0.0001";
        qtyInput.value = String(item.quantity);
        qtyInput.className = "cart-quantity-input";

        qtyInput.addEventListener("change", function() {
            const newQuantity = Number(qtyInput.value);

            if (!Number.isFinite(newQuantity) || newQuantity <= 0) {
                alert("Quantity must be greater than zero.");
                qtyInput.value = String(item.quantity);
                return;
            }

            if (newQuantity * item.conversionFactor > item.availableBaseStock + 0.000001) {
                alert("The requested quantity exceeds available stock.");
                qtyInput.value = String(item.quantity);
                return;
            }

            item.quantity = newQuantity;
            renderCart();
        });

        qtyLabel.appendChild(qtyInput);
        controls.appendChild(qtyLabel);

        const removeButton = document.createElement("button");
        removeButton.type = "button";
        removeButton.className = "btn btn-secondary";
        removeButton.textContent = "Remove";

        removeButton.addEventListener("click", function() {
            cart.splice(index, 1);
            renderCart();
        });

        controls.appendChild(removeButton);
        row.appendChild(controls);
        cartItemsContainer.appendChild(row);
    });

    updateTotals();
}

/* ADD PRODUCT TO CART */
function addUnitToCart(product, unit) {
    const factor = Number(unit.conversion_factor || 1);
    const stock = Number(product.current_stock || 0);

    if (!Number.isFinite(factor) || factor <= 0) {
        alert("This product has an invalid unit conversion.");
        return;
    }

    if (!Number.isFinite(stock) || stock <= 0) {
        alert("This product is out of stock.");
        return;
    }

    const retailPrice = Number(unit.selling_price || 0);
    const wholesalePrice = Number(unit.wholesale_price || 0);
    const pricingType = getPricingType();

    if (pricingType === "WHOLESALE" && wholesalePrice <= 0) {
        alert(
            "This selling unit has no valid wholesale price. " +
            "Configure its wholesale price or choose Retail Price."
        );
        return;
    }

    const selectedPrice = pricingType === "WHOLESALE"
        ? wholesalePrice
        : retailPrice;

    if (!Number.isFinite(selectedPrice) || selectedPrice < 0) {
        alert("This unit has an invalid price.");
        return;
    }

    const key = String(product.product_id) + "|" +
        String(unit.unit_id ?? "base") + "|" +
        String(unit.unit_name || "unit") + "|" +
        String(factor);

    const existing = cart.find(function(item) {
        return item.key === key;
    });

    if (existing) {
        if ((existing.quantity + 1) * factor > existing.availableBaseStock + 0.000001) {
            alert("There is not enough stock to add another unit.");
            return;
        }
        existing.quantity += 1;
        existing.unitPrice = selectedPrice;
        existing.retailPrice = retailPrice;
        existing.wholesalePrice = wholesalePrice;
    } else {
        cart.push({
            key: key,
            productId: Number(product.product_id),
            unitId: unit.unit_id === null || unit.unit_id === undefined
                ? null
                : Number(unit.unit_id),
            productName: product.product_name,
            sku: product.sku || "",
            barcode: unit.barcode || product.barcode || "",
            unitName: unit.unit_name || product.base_unit || "Unit",
            conversionFactor: factor,
            availableBaseStock: stock,
            retailPrice: retailPrice,
            wholesalePrice: wholesalePrice,
            unitPrice: selectedPrice,
            taxRate: Number(product.tax_rate || 0),
            quantity: 1
        });
    }

    renderCart();
}

/* SEARCH PRODUCTS */
async function searchProducts() {
    const search = productSearch.value.trim();

    if (!search) {
        productResults.replaceChildren(
            createTextElement("p", "empty-products", "Enter a product name, SKU or barcode.")
        );
        productSearch.focus();
        return;
    }

    const thisRequestId = ++searchRequestId;
    searchButton.disabled = true;
    searchButton.textContent = "Searching...";
    productResults.replaceChildren(createTextElement("p", "empty-products", "Searching products..."));

    try {
        const response = await fetch(
            "search_products.php?q=" + encodeURIComponent(search),
            {
                method: "GET",
                headers: { "Accept": "application/json" }
            }
        );

        let data;

        try {
            data = await response.json();
        } catch (error) {
            throw new Error("Search did not return valid JSON. Check search_products.php for PHP errors.");
        }

        if (!response.ok || !data.success) {
            throw new Error(data.message || "Product search failed.");
        }

        if (thisRequestId !== searchRequestId) return;

        productResults.replaceChildren();

        if (!Array.isArray(data.products) || data.products.length === 0) {
            productResults.appendChild(
                createTextElement("p", "empty-products", "No matching products found.")
            );
            return;
        }

        data.products.forEach(function(product) {
            const card = document.createElement("div");
            card.className = "product-result-card";

            card.appendChild(createTextElement(
                "h3", "product-result-name", product.product_name || "Unnamed product"
            ));

            card.appendChild(createTextElement(
                "p",
                "product-result-details",
                "SKU: " + (product.sku || "N/A") +
                " | Base unit: " + (product.base_unit || "N/A")
            ));

            card.appendChild(createTextElement(
                "p",
                "product-result-stock",
                "Stock available: " +
                Number(product.current_stock || 0).toLocaleString("en-KE") +
                " " + (product.base_unit || "")
            ));

            card.appendChild(createTextElement(
                "label", "product-unit-label", "Selling unit and prices"
            ));

            const unitSelect = document.createElement("select");
            unitSelect.className = "product-unit-select";

            const units = Array.isArray(product.units) ? product.units : [];

            units.forEach(function(unit, index) {
                const option = document.createElement("option");
                option.value = String(index);
                option.textContent =
                    (unit.unit_label || unit.unit_name || "Unit") +
                    " — Retail: " + formatMoney(unit.selling_price) +
                    " | Wholesale: " + formatMoney(unit.wholesale_price) +
                    " | Available: " +
                    Number(unit.available_quantity || 0).toLocaleString("en-KE");
                unitSelect.appendChild(option);
            });

            if (units.length === 0) {
                const option = document.createElement("option");
                option.value = "";
                option.textContent = "No selling units configured";
                unitSelect.appendChild(option);
                unitSelect.disabled = true;
            }

            card.appendChild(unitSelect);

            const info = createTextElement("p", "selected-unit-info", "");
            card.appendChild(info);

            function updateUnitInfo() {
                const unit = units[Number(unitSelect.value)];

                if (!unit) {
                    info.textContent = "No sales unit available.";
                    return;
                }

                const type = getPricingType();
                const price = getUnitPrice(unit);

                info.textContent =
                    "Selected price (" + type + "): " + formatMoney(price) +
                    " | Retail: " + formatMoney(unit.selling_price) +
                    " | Wholesale: " + formatMoney(unit.wholesale_price) +
                    " | Conversion: " + Number(unit.conversion_factor || 1) +
                    " " + (product.base_unit || "") +
                    " per " + (unit.unit_name || "unit");
            }

            unitSelect.addEventListener("change", updateUnitInfo);

            const addButton = document.createElement("button");
            addButton.type = "button";
            addButton.className = "btn btn-primary add-to-cart-button";
            addButton.textContent = "＋ Add to Cart";
            addButton.disabled = units.length === 0 || Number(product.current_stock || 0) <= 0;

            if (addButton.disabled) {
                addButton.textContent = units.length === 0 ? "No Selling Unit" : "Out of Stock";
            }

            addButton.addEventListener("click", function() {
                const unit = units[Number(unitSelect.value)];
                if (!unit) {
                    alert("Please select a valid selling unit.");
                    return;
                }
                addUnitToCart(product, unit);
            });

            card.appendChild(addButton);
            productResults.appendChild(card);
            updateUnitInfo();
        });
    } catch (error) {
        if (thisRequestId !== searchRequestId) return;

        console.error("POS product search error:", error);
        productResults.replaceChildren(
            createTextElement("p", "search-error", error.message || "Unable to search products.")
        );
    } finally {
        if (thisRequestId === searchRequestId) {
            searchButton.disabled = false;
            searchButton.textContent = "Search";
        }
    }
}

/* PRICE TYPE CHANGE */
pricingTypeSelect.addEventListener("change", function() {
    if (applyPricingTypeToCart()) {
        refreshDisplayedUnitPrices();
    }
});

/* AUTOMATIC PRICING TYPE BASED ON CUSTOMER */
customerSelect.addEventListener("change", function() {
    const selectedOption = customerSelect.selectedOptions[0];
    const customerType = selectedOption
        ? String(selectedOption.dataset.customerType || "").toUpperCase()
        : "RETAIL";

    if (customerType === "WHOLESALE") {
        pricingTypeSelect.value = "WHOLESALE";
    } else {
        pricingTypeSelect.value = "RETAIL";
    }

    applyPricingTypeToCart();
});

/* SEARCH BUTTON AND ENTER KEY */
searchButton.addEventListener("click", searchProducts);

productSearch.addEventListener("keydown", function(event) {
    if (event.key === "Enter") {
        event.preventDefault();
        searchProducts();
    }
});

/* CLEAR CART */
clearCartButton.addEventListener("click", function() {
    if (cart.length === 0) return;

    if (!confirm("Are you sure you want to clear the cart?")) return;

    cart.length = 0;
    renderCart();

    paymentLines = [{
        id: nextPaymentId++,
        method: "CASH",
        amount: "",
        reference: ""
    }];

    renderPaymentLines();
});

/* COMPLETE SALE */
completeSaleButton.addEventListener("click", async function() {
    if (cart.length === 0) {
        alert("Please add at least one product to the cart.");
        return;
    }

    const pricingType = getPricingType();

    if (pricingType === "WHOLESALE") {
        const missingPrice = cart.find(function(item) {
            return !Number.isFinite(item.wholesalePrice) || item.wholesalePrice <= 0;
        });

        if (missingPrice) {
            alert(
                "Cannot complete the sale. The wholesale price for " +
                missingPrice.productName + " (" + missingPrice.unitName +
                ") is missing or zero."
            );
            return;
        }
    }

    const customerId = customerSelect.value;
    const total = getTotal();
    const payments = getEnteredPayments();

    const paymentTotal = roundMoney(payments.reduce(function(sum, payment) {
        return sum + payment.amount;
    }, 0));

    const isSingleCashPayment =
        payments.length === 1 &&
        payments[0].method === "CASH";

    if (payments.length === 0) {
        alert("Enter at least one payment amount greater than zero.");
        return;
    }

    if (payments.length > 10) {
        alert("You can add a maximum of 10 payment lines.");
        return;
    }

    for (const payment of payments) {
        if (!Number.isFinite(payment.amount) || payment.amount <= 0) {
            alert("Each payment amount must be greater than zero.");
            return;
        }

        if (payment.reference.length > 100) {
            alert("A payment reference cannot exceed 100 characters.");
            return;
        }
    }

    if (paymentTotal > total + 0.009 && !isSingleCashPayment) {
        alert(
            "Payments exceed the sale total. Reduce the payment amounts. " +
            "Cash change is supported only for a single cash payment."
        );
        return;
    }

    if (paymentTotal < total - 0.009 && !customerId) {
        alert(
            "The sale is not fully paid. Select a CREDIT customer " +
            "to record the outstanding balance."
        );
        return;
    }
           const mpesaPayments = payments.filter(function(payment) {
    return payment.method === "MPESA";
});

if (mpesaPayments.length > 1) {
    alert("Please use only one M-Pesa payment line per sale.");
    return;
}

const mpesaPayment = mpesaPayments.length === 1
    ? mpesaPayments[0]
    : null;

if (mpesaPayment) {
    const mpesaPhone = (mpesaPayment.phone || "").replace(/[\s+\-()]/g, "");
    if (!/^(254[17][0-9]{8}|0[17][0-9]{8})$/.test(mpesaPhone)) {
        alert("Enter a valid Kenyan M-Pesa phone number before completing the sale.");
        return;
    }

    if (!Number.isInteger(Number(mpesaPayment.amount))) {
        alert("The M-Pesa amount must be a whole number of shillings.");
        return;
    }
}

const requestData = {
    cart: cart.map(function(item) {
        return {
            productId: item.productId,
            unitId: item.unitId,
            quantity: item.quantity
        };
    }),

    customer_id: customerId || null,
    pricing_type: pricingType,

    // Only confirmed payment methods go to complete_sale.php.
    payments: payments
        .filter(function(payment) {
            return payment.method !== "MPESA";
        })
        .map(function(payment) {
            return {
                method: payment.method,
                amount: payment.amount,
                reference: payment.reference
            };
        }),

    // M-Pesa is pending until Safaricom confirms it.
    mpesa_pending_amount: mpesaPayment
        ? Number(mpesaPayment.amount)
        : 0,

    mpesa_phone: mpesaPayment
        ? (mpesaPayment.phone || "").trim()
        : ""
};
    
    completeSaleButton.disabled = true;
    const originalButtonText = completeSaleButton.textContent;
    completeSaleButton.textContent = "Processing Sale...";

    try {
        const response = await fetch("complete_sale.php", {
            method: "POST",
            headers: {
                "Content-Type": "application/json",
                "Accept": "application/json"
            },
            body: JSON.stringify(requestData)
        });

        let data;

        try {
            data = await response.json();
        } catch (error) {
            throw new Error("The server did not return valid JSON. Check complete_sale.php for PHP errors.");
        }

        if (!response.ok || !data.success) {
            throw new Error(data.message || "The sale could not be completed.");
        }
    
        /*
         * The sale is now saved. If M-Pesa was entered, initiate STK Push
         * separately. Never submit complete_sale.php again if STK fails.
         */
        let mpesaMessage = "";

        if (Number(requestData.mpesa_pending_amount || 0) > 0) {
            completeSaleButton.textContent = "Requesting M-Pesa...";

            try {
                const stkResponse = await fetch("mpesa_stk_push.php", {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                        "Accept": "application/json"
                    },
                    body: JSON.stringify({
                        sale_id: data.sale_id,
                        amount: requestData.mpesa_pending_amount,
                        phone: requestData.mpesa_phone
                    })
                });

                let stkData;
                try {
                    stkData = await stkResponse.json();
                } catch (stkJsonError) {
                    throw new Error("The STK endpoint returned an invalid response.");
                }

                if (!stkResponse.ok || !stkData.success) {
                    throw new Error(
                        stkData.message || "The STK request was not accepted."
                    );
                }

                mpesaMessage =
                    "\nM-Pesa: STK request sent to " +
                    requestData.mpesa_phone +
                    ". Await payment confirmation.";

                    // Display a button for checking the Safaricom transaction status.
const transactionId = Number(stkData.transaction_id);

mpesaStatusArea.replaceChildren();

const statusMessage = createTextElement(
    "p",
    "payment-notice",
    "M-Pesa request sent. Ask the customer to complete the prompt, then check its status."
);

const checkStatusButton = document.createElement("button");
checkStatusButton.type = "button";
checkStatusButton.className = "btn btn-secondary";
checkStatusButton.textContent = "Check M-Pesa Status";

checkStatusButton.addEventListener("click", async function() {
    if (!Number.isInteger(transactionId) || transactionId <= 0) {
        statusMessage.textContent = "Invalid M-Pesa transaction ID.";
        return;
    }

    checkStatusButton.disabled = true;
    checkStatusButton.textContent = "Checking...";

    statusMessage.textContent = "Contacting Safaricom. Please wait.";

    try {
        const queryResponse = await fetch("mpesa_stk_query.php", {
            method: "POST",
            headers: {
                "Content-Type": "application/json",
                "Accept": "application/json"
            },
            body: JSON.stringify({
                transaction_id: transactionId
            })
        });

        const queryData = await queryResponse.json();

        if (!queryResponse.ok || !queryData.success) {
            throw new Error(
                queryData.message || "Unable to check M-Pesa status."
            );
        }

        const result = queryData.daraja_response || {};
        const resultCode = String(result.ResultCode ?? "");
        const resultDescription =
            result.ResultDesc ||
            result.ResponseDescription ||
            "No final result returned.";

        if (resultCode === "0") {
            statusMessage.textContent =
                "Safaricom reports the request was successful. " +
                "We are still waiting for the payment callback to confirm and record the payment.";
        } else if (resultCode !== "") {
            statusMessage.textContent =
                "Safaricom result: " + resultDescription +
                ". Transaction status in your POS: " +
                queryData.previous_status + ".";
        } else {
            statusMessage.textContent =
                "Safaricom has accepted the status query, but no final payment result is available yet. Check again shortly.";
        }

    } catch (error) {
        console.error("M-Pesa status query error:", error);
        statusMessage.textContent =
            error.message || "Could not check M-Pesa status.";
    } finally {
        checkStatusButton.disabled = false;
        checkStatusButton.textContent = "Check M-Pesa Status";
    }
});

mpesaStatusArea.append(statusMessage, checkStatusButton);
            } catch (stkError) {
                console.error("M-Pesa STK request error:", stkError);
                mpesaMessage =
                    "\nM-Pesa request was not confirmed: " +
                    (stkError.message || "Unknown error.") +
                    "\nThe sale is already saved. Do NOT submit it again. " +
                    "Check the M-Pesa transaction status before retrying.";
            }
        }

        // Keep the completed sale details for receipt printing.
        const completedSale = {
            sale_id: data.sale_id,
            sale_number: data.sale_number,
            pricing_type: data.pricing_type || pricingType,
            subtotal: data.subtotal,
            tax: data.tax,
            total: data.total,
            amount_paid: data.amount_paid,
            change: data.change,
            balance_due: data.balance_due,
            payments: data.payments || [],
            payment_status: data.payment_status
        };

        const printNow = confirm(
            "Sale completed successfully!\n\n" +
            "Receipt number: " + (data.sale_number || "N/A") + "\n" +
            "Total: " + formatMoney(data.total) + "\n" +
            "Confirmed paid: " + formatMoney(data.amount_paid) + "\n" +
            "Change: " + formatMoney(data.change) +
            mpesaMessage + "\n\n" +
            "Would you like to print the receipt now?"
        );

        if (mpesaMessage && mpesaMessage.indexOf("not confirmed") !== -1) {
            alert(mpesaMessage.replace(/^\n/, ""));
        }

        if (printNow) {
            const receiptUrl =
                "receipt.php?sale_id=" +
                encodeURIComponent(completedSale.sale_id);

            window.location.href = receiptUrl;
        }

        /* Clear cart only after the server confirms success. */
        cart.length = 0;
        renderCart();

        paymentLines = [{
            id: nextPaymentId++,
            method: "CASH",
            amount: "",
            reference: ""
        }];

        renderPaymentLines();

        customerSelect.value = "";
        pricingTypeSelect.value = "RETAIL";
        productSearch.value = "";

        productResults.replaceChildren(
            createTextElement(
                "p",
                "empty-products",
                "Sale completed. Search for the next product when ready."
            )
        );
    } catch (error) {
        console.error("POS checkout error:", error);
        alert(error.message || "Unable to complete the sale.");
    } finally {
        completeSaleButton.disabled = false;
        completeSaleButton.textContent = originalButtonText;
    }
});

/* INITIAL DISPLAY */
renderCart();
renderPaymentLines();
</script>
</body>
</html>

