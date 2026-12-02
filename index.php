<?php
require __DIR__ . "/config/db_connection.php";
require __DIR__ . "/includes/expense_tags.php";

function getOrCreateCategoryId($con, $categoryName)
{
    $stmt = mysqli_prepare(
        $con,
        "SELECT category_id FROM categories WHERE category_name = ?"
    );
    mysqli_stmt_bind_param($stmt, "s", $categoryName);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_bind_result($stmt, $categoryId);

    if (mysqli_stmt_fetch($stmt)) {
        mysqli_stmt_close($stmt);
        return (int)$categoryId;
    }

    mysqli_stmt_close($stmt);

    $stmt = mysqli_prepare(
        $con,
        "INSERT INTO categories (category_name) VALUES (?)"
    );
    mysqli_stmt_bind_param($stmt, "s", $categoryName);
    mysqli_stmt_execute($stmt);
    $newId = mysqli_insert_id($con);
    mysqli_stmt_close($stmt);

    return (int)$newId;
}

function bindDynamic($stmt, $types, &$params)
{
    if ($types === "") {
        return;
    }

    $arguments = [$types];

    foreach ($params as $key => &$value) {
        $arguments[] = &$value;
    }

    call_user_func_array([$stmt, "bind_param"], $arguments);
}

$activeTab = $_GET["tab"] ?? "view";

if (!in_array($activeTab, ["add", "view", "summary", "budgets"], true)) {
    $activeTab = "view";
}

$error = "";

// Add an expense
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["description"])) {
    $description = trim($_POST["description"] ?? "");
    $amount = $_POST["amount"] ?? "";
    $expenseDate = $_POST["expense_date"] ?? "";
    $categoryId = $_POST["category_id"] ?? "";
    $customCategory = trim($_POST["custom_category"] ?? "");
    $paymentMethodId = $_POST["payment_method_id"] ?? "";
    $tagInput = trim($_POST["tags"] ?? "");

    try {
        $tagNames = parseTagNames($tagInput);
    } catch (InvalidArgumentException $exception) {
        $tagNames = [];
        $error = $exception->getMessage();
    }

    if (
        $error !== "" ||
        $description === "" ||
        strlen($description) > 255 ||
        !is_numeric($amount) ||
        (float)$amount <= 0 ||
        $expenseDate === "" ||
        !ctype_digit((string)$categoryId) ||
        !ctype_digit((string)$paymentMethodId)
    ) {
        if ($error === "") {
            $error = "Please enter valid information in every field.";
        }
        $activeTab = "add";
    } else {
        $stmt = mysqli_prepare(
            $con,
            "SELECT category_name FROM categories WHERE category_id = ?"
        );
        mysqli_stmt_bind_param($stmt, "i", $categoryId);
        mysqli_stmt_execute($stmt);

        $selectedCategoryName = "";
        mysqli_stmt_bind_result($stmt, $selectedCategoryName);
        $categoryFound = mysqli_stmt_fetch($stmt);
        mysqli_stmt_close($stmt);

        if (!$categoryFound) {
            $error = "Please select a valid category.";
        } elseif (strcasecmp((string)$selectedCategoryName, "Other") === 0) {
            if ($customCategory === "" || strlen($customCategory) > 100) {
                $error = "Enter a custom category name (up to 100 characters).";
            } else {
                $categoryId = getOrCreateCategoryId($con, $customCategory);
            }
        }

        if ($error === "") {
            mysqli_begin_transaction($con);
            try {
                $stmt = mysqli_prepare(
                    $con,
                    "INSERT INTO expenses
                        (description, amount, expense_date, category_id, payment_method_id)
                     VALUES (?, ?, ?, ?, ?)"
                );
                mysqli_stmt_bind_param(
                    $stmt,
                    "sdsii",
                    $description,
                    $amount,
                    $expenseDate,
                    $categoryId,
                    $paymentMethodId
                );
                mysqli_stmt_execute($stmt);
                $newExpenseId = mysqli_insert_id($con);
                mysqli_stmt_close($stmt);

                replaceExpenseTags($con, $newExpenseId, $tagNames);
                mysqli_commit($con);

                header("Location: index.php?tab=view&saved=1");
                exit;
            } catch (Throwable $exception) {
                mysqli_rollback($con);
                $error = "Could not save the expense. Confirm the database migration was run.";
                $activeTab = "add";
            }
        }

        $activeTab = "add";
    }
}

// Save or update one category's monthly budget.
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["save_monthly_budget"])) {
    $budgetCategoryId = $_POST["budget_category_id"] ?? "";
    $budgetAmount = $_POST["budget_amount"] ?? "";
    $submittedBudgetMonth = trim($_POST["budget_month"] ?? "");
    $budgetMonthDate = DateTime::createFromFormat("!Y-m", $submittedBudgetMonth);

    if (
        !ctype_digit((string)$budgetCategoryId) ||
        !is_numeric($budgetAmount) ||
        (float)$budgetAmount <= 0 ||
        !$budgetMonthDate ||
        $budgetMonthDate->format("Y-m") !== $submittedBudgetMonth
    ) {
        header("Location: index.php?tab=budgets&budget_error=1");
        exit;
    }

    $budgetMonthStart = $budgetMonthDate->format("Y-m-01");
    $budgetAmount = (float)$budgetAmount;
    $budgetStmt = mysqli_prepare(
        $con,
        "INSERT INTO monthly_budgets (category_id, month_start, budget_amount)
         VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE budget_amount = VALUES(budget_amount)"
    );
    mysqli_stmt_bind_param(
        $budgetStmt,
        "isd",
        $budgetCategoryId,
        $budgetMonthStart,
        $budgetAmount
    );
    mysqli_stmt_execute($budgetStmt);
    mysqli_stmt_close($budgetStmt);

    header(
        "Location: index.php?tab=budgets&budget_month=" .
        urlencode($submittedBudgetMonth) . "&budget_saved=1"
    );
    exit;
}

// Read filters for the View Expenses tab
$search = trim($_GET["search"] ?? "");
$minAmount = trim($_GET["min_amount"] ?? "");
$maxAmount = trim($_GET["max_amount"] ?? "");
$dateFrom = trim($_GET["date_from"] ?? "");
$dateTo = trim($_GET["date_to"] ?? "");
$month = trim($_GET["month"] ?? "");
$filterCategory = trim($_GET["category_id"] ?? "");

// Selected month for the category budget comparison.
$budgetMonth = trim($_GET["budget_month"] ?? date("Y-m"));
$budgetMonthDate = DateTime::createFromFormat("!Y-m", $budgetMonth);
if (!$budgetMonthDate || $budgetMonthDate->format("Y-m") !== $budgetMonth) {
    $budgetMonth = date("Y-m");
    $budgetMonthDate = DateTime::createFromFormat("!Y-m", $budgetMonth);
}
$budgetMonthStart = $budgetMonthDate->format("Y-m-01");
$budgetMonthEnd = (clone $budgetMonthDate)->modify("+1 month")->format("Y-m-01");

// Build filter conditions and prepared-statement values
$where = [];
$params = [];
$types = "";

if ($search !== "") {
    $where[] = "(e.description LIKE ? OR c.category_name LIKE ?)";
    $term = "%" . $search . "%";
    $params[] = $term;
    $params[] = $term;
    $types .= "ss";
}

if ($minAmount !== "" && is_numeric($minAmount)) {
    $where[] = "e.amount >= ?";
    $params[] = (float)$minAmount;
    $types .= "d";
}

if ($maxAmount !== "" && is_numeric($maxAmount)) {
    $where[] = "e.amount <= ?";
    $params[] = (float)$maxAmount;
    $types .= "d";
}

if ($dateFrom !== "") {
    $where[] = "e.expense_date >= ?";
    $params[] = $dateFrom;
    $types .= "s";
}

if ($dateTo !== "") {
    $where[] = "e.expense_date <= ?";
    $params[] = $dateTo;
    $types .= "s";
}

if ($month !== "") {
    $monthDate = DateTime::createFromFormat("!Y-m", $month);

    if ($monthDate && $monthDate->format("Y-m") === $month) {
        $monthStart = $monthDate->format("Y-m-01");
        $monthEnd = (clone $monthDate)->modify("+1 month")->format("Y-m-01");

        $where[] = "e.expense_date >= ? AND e.expense_date < ?";
        $params[] = $monthStart;
        $params[] = $monthEnd;
        $types .= "ss";
    }
}

if ($filterCategory !== "" && ctype_digit($filterCategory)) {
    $where[] = "e.category_id = ?";
    $params[] = (int)$filterCategory;
    $types .= "i";
}

$whereSql = $where ? " WHERE " . implode(" AND ", $where) : "";

// Pagination: display 10 matching expenses per page
$perPage = 10;
$page = isset($_GET["page"]) && ctype_digit((string)$_GET["page"])
    ? max(1, (int)$_GET["page"])
    : 1;

$countSql = "
    SELECT COUNT(*)
    FROM expenses e
    JOIN categories c ON c.category_id = e.category_id
    $whereSql
";

$countStmt = mysqli_prepare($con, $countSql);
$countParams = $params;
bindDynamic($countStmt, $types, $countParams);
mysqli_stmt_execute($countStmt);
mysqli_stmt_bind_result($countStmt, $totalRows);
mysqli_stmt_fetch($countStmt);
mysqli_stmt_close($countStmt);

$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$listSql = "
    SELECT e.expense_id, e.description, e.amount, e.expense_date,
           e.category_id, c.category_name, pm.method_name,
           GROUP_CONCAT(DISTINCT t.tag_name ORDER BY t.tag_name SEPARATOR ', ') AS tag_names
    FROM expenses e
    JOIN categories c ON c.category_id = e.category_id
    JOIN payment_methods pm ON pm.payment_method_id = e.payment_method_id
    LEFT JOIN expense_tags et ON et.expense_id = e.expense_id
    LEFT JOIN tags t ON t.tag_id = et.tag_id
    $whereSql
    GROUP BY e.expense_id, e.description, e.amount, e.expense_date,
             e.category_id, c.category_name, pm.method_name
    ORDER BY e.expense_date DESC, e.expense_id DESC
    LIMIT ? OFFSET ?
";

$listStmt = mysqli_prepare($con, $listSql);

$listParams = $params;
$listParams[] = $perPage;
$listParams[] = $offset;
$listTypes = $types . "ii";

bindDynamic($listStmt, $listTypes, $listParams);
mysqli_stmt_execute($listStmt);
$expensesResult = mysqli_stmt_get_result($listStmt);

// Categories for forms and category filtering
$categoriesResult = mysqli_query(
    $con,
    "SELECT category_id, category_name
     FROM categories
     ORDER BY category_name"
);
$categories = mysqli_fetch_all($categoriesResult, MYSQLI_ASSOC);

$paymentMethodsResult = mysqli_query(
    $con,
    "SELECT payment_method_id, method_name
     FROM payment_methods
     ORDER BY method_name"
);
$paymentMethods = mysqli_fetch_all($paymentMethodsResult, MYSQLI_ASSOC);

// Dashboard summary cards
$statsResult = mysqli_query(
    $con,
    "SELECT
        COUNT(*) AS expense_count,
        COALESCE(SUM(amount), 0) AS total_spent,
        COALESCE(SUM(
            CASE
                WHEN expense_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01')
                 AND expense_date < DATE_ADD(
                     DATE_FORMAT(CURDATE(), '%Y-%m-01'),
                     INTERVAL 1 MONTH
                 )
                THEN amount ELSE 0
            END
        ), 0) AS month_spent
     FROM expenses"
);
$stats = mysqli_fetch_assoc($statsResult);

// Summary chart: totals for each category
$categoryChartResult = mysqli_query(
    $con,
    "SELECT c.category_name, SUM(e.amount) AS total
     FROM expenses e
     JOIN categories c ON c.category_id = e.category_id
     GROUP BY c.category_id, c.category_name
     ORDER BY total DESC"
);
$categoryChart = mysqli_fetch_all($categoryChartResult, MYSQLI_ASSOC);

// Summary chart: totals for the last six months
$monthlyChartResult = mysqli_query(
    $con,
    "SELECT DATE_FORMAT(months.month_start, '%b %Y') AS month_label,
            COALESCE(SUM(e.amount), 0) AS total
     FROM (
         SELECT DATE_SUB(
             DATE_FORMAT(CURDATE(), '%Y-%m-01'),
             INTERVAL seq.month_offset MONTH
         ) AS month_start
         FROM (
             SELECT 0 AS month_offset UNION ALL SELECT 1 UNION ALL SELECT 2
             UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5
         ) AS seq
     ) AS months
     LEFT JOIN expenses e
       ON e.expense_date >= months.month_start
      AND e.expense_date < DATE_ADD(months.month_start, INTERVAL 1 MONTH)
     GROUP BY months.month_start
     ORDER BY months.month_start"
);
$monthlyChart = mysqli_fetch_all($monthlyChartResult, MYSQLI_ASSOC);

// Compare each category's selected-month budget with actual expenses.
$budgetCompareStmt = mysqli_prepare(
    $con,
    "SELECT c.category_id, c.category_name, b.budget_amount,
            COALESCE(
                (
                    SELECT SUM(e.amount)
                    FROM expenses e
                    WHERE e.category_id = c.category_id
                      AND DATE_FORMAT(e.expense_date, '%Y-%m') = ?
                ),
                0
            ) AS actual_spent
     FROM categories c
     LEFT JOIN monthly_budgets b
       ON b.category_id = c.category_id
      AND b.month_start = ?
     GROUP BY c.category_id, c.category_name, b.budget_amount
     ORDER BY c.category_name"
);
mysqli_stmt_bind_param(
    $budgetCompareStmt,
    "ss",
    $budgetMonth,
    $budgetMonthStart
);
mysqli_stmt_execute($budgetCompareStmt);
$budgetCompareResult = mysqli_stmt_get_result($budgetCompareStmt);
$budgetComparison = mysqli_fetch_all($budgetCompareResult, MYSQLI_ASSOC);
mysqli_stmt_close($budgetCompareStmt);

// Calculate totals and maximum values for chart sizes
$categoryChartTotal = 0;
$categoryChartMax = 0;

foreach ($categoryChart as $row) {
    $categoryChartTotal += (float)$row["total"];
    $categoryChartMax = max($categoryChartMax, (float)$row["total"]);
}

$monthlyChartMax = 0;

foreach ($monthlyChart as $row) {
    $monthlyChartMax = max($monthlyChartMax, (float)$row["total"]);
}

// Category count for the dashboard summary
$categoryCountResult = mysqli_query(
    $con,
    "SELECT COUNT(*) AS total FROM categories"
);
$categoryCount = mysqli_fetch_assoc($categoryCountResult)["total"];

$pageTitle = "Personal Expense Tracker";
require __DIR__ . "/includes/header.php";
?>

<section class="stats">
    <div class="stat-card">
        <div class="stat-label">Total spent</div>
        <div class="stat-value">
            $<?= number_format((float)$stats["total_spent"], 2) ?>
        </div>
    </div>

    <div class="stat-card">
        <div class="stat-label">Spent this month</div>
        <div class="stat-value">
            $<?= number_format((float)$stats["month_spent"], 2) ?>
        </div>
    </div>

    <div class="stat-card">
        <div class="stat-label">Expenses · Categories</div>
        <div class="stat-value">
            <?= (int)$stats["expense_count"] ?> · <?= (int)$categoryCount ?>
        </div>
    </div>
</section>

<main class="main-card">
    <div class="content">
        <?php if ($error !== ""): ?>
            <div class="notice error">
                <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <?php if (isset($_GET["saved"])): ?>
            <div class="notice">Expense saved successfully.</div>
        <?php endif; ?>

        <?php if (isset($_GET["updated"])): ?>
            <div class="notice">Expense updated successfully.</div>
        <?php endif; ?>

        <?php if (isset($_GET["deleted"])): ?>
            <div class="notice">Expense deleted.</div>
        <?php endif; ?>

        <?php if (isset($_GET["budget_saved"])): ?>
            <div class="notice">Monthly budget saved successfully.</div>
        <?php endif; ?>

        <?php if (isset($_GET["budget_error"])): ?>
            <div class="notice error">
                Enter a valid category, month, and budget amount greater than zero.
            </div>
        <?php endif; ?>

        <?php if ($activeTab === "add"): ?>
            <h2>Add a new expense</h2>
            <p class="hint">Enter the details below to record a purchase.</p>

            <form method="post" action="index.php?tab=add">
                <div class="grid">
                    <div class="field full">
                        <label for="description">What was it for?</label>
                        <input
                            id="description"
                            name="description"
                            maxlength="255"
                            placeholder="For example, groceries"
                            required
                        >
                    </div>

                    <div class="field">
                        <label for="amount">Amount</label>
                        <input
                            id="amount"
                            type="number"
                            name="amount"
                            min="0.01"
                            step="0.01"
                            placeholder="0.00"
                            required
                        >
                    </div>

                    <div class="field">
                        <label for="expense_date">Date</label>
                        <input
                            id="expense_date"
                            type="date"
                            name="expense_date"
                            value="<?= date("Y-m-d") ?>"
                            required
                        >
                    </div>

                    <div class="field full">
                        <label for="category_id">Category</label>
                        <select id="category_id" name="category_id" required>
                            <option value="">Choose a category</option>

                            <?php foreach ($categories as $category): ?>
                                <option
                                    value="<?= (int)$category["category_id"] ?>"
                                    data-category="<?= htmlspecialchars(
                                        $category["category_name"],
                                        ENT_QUOTES
                                    ) ?>"
                                >
                                    <?= htmlspecialchars($category["category_name"]) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>

                        <div class="custom-category" id="customCategoryWrap">
                            <label for="custom_category">New category name</label>
                            <input
                                id="custom_category"
                                name="custom_category"
                                maxlength="100"
                                placeholder="For example, Pet care"
                            >
                        </div>
                    </div>

                    <div class="field">
                        <label for="payment_method_id">Payment method</label>
                        <select id="payment_method_id" name="payment_method_id" required>
                            <option value="">Choose a payment method</option>
                            <?php foreach ($paymentMethods as $paymentMethod): ?>
                                <option value="<?= (int)$paymentMethod["payment_method_id"] ?>">
                                    <?= htmlspecialchars($paymentMethod["method_name"]) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="field">
                        <label for="tags">Tags (optional)</label>
                        <input id="tags" name="tags" maxlength="600"
                               placeholder="For example: work, travel, urgent">
                        <small class="field-help">Separate tags with commas; up to 10 tags per expense.</small>
                    </div>
                </div>

                <div class="form-actions">
                    <button type="submit">Save Expense</button>
                </div>
            </form>

        <?php elseif ($activeTab === "summary"): ?>
            <h2>Expense Summary Charts</h2>
            <p class="hint">
                Explore your spending by category and month.
            </p>

            <?php if ($categoryChartTotal <= 0): ?>
                <div class="empty">
                    Add an expense to see your summary charts.
                </div>
            <?php else: ?>
                <div class="chart-grid">
                    <section class="chart-card">
                        <h3>Spending by category</h3>
                        <p class="chart-caption">
                            Total spent:
                            $<?= number_format($categoryChartTotal, 2) ?>
                        </p>

                        <?php foreach ($categoryChart as $row): ?>
                            <?php
                            $amount = (float)$row["total"];
                            $width = ($amount / $categoryChartMax) * 100;
                            $percent = ($amount / $categoryChartTotal) * 100;
                            ?>

                            <div class="category-chart-row">
                                <div class="chart-row-heading">
                                    <span>
                                        <?= htmlspecialchars($row["category_name"]) ?>
                                    </span>
                                    <span>
                                        $<?= number_format($amount, 2) ?>
                                        (<?= number_format($percent, 1) ?>%)
                                    </span>
                                </div>

                                <div class="bar-track">
                                    <div
                                        class="bar-fill"
                                        style="width: <?= number_format($width, 2) ?>%"
                                    ></div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </section>

                    <section class="chart-card">
                        <h3>Monthly spending</h3>
                        <p class="chart-caption">Your last six months</p>

                        <div class="monthly-chart">
                            <?php foreach ($monthlyChart as $row): ?>
                                <?php
                                $amount = (float)$row["total"];

                                $height = $monthlyChartMax > 0
                                    ? max(4, ($amount / $monthlyChartMax) * 100)
                                    : 4;
                                ?>

                                <div class="month-column">
                                    <span class="month-value">
                                        $<?= number_format($amount, 0) ?>
                                    </span>

                                    <div class="month-bar-area">
                                        <div
                                            class="month-bar"
                                            style="height: <?= number_format($height, 2) ?>%"
                                        ></div>
                                    </div>

                                    <span class="month-label">
                                        <?= htmlspecialchars($row["month_label"]) ?>
                                    </span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </section>
                </div>
            <?php endif; ?>

        <?php elseif ($activeTab === "budgets"): ?>
            <section class="budget-section">
                <h3>Monthly budgets by category</h3>
                <p class="hint">
                    Set a category limit and compare it with what you spent in that month.
                </p>

                <form method="post" action="index.php?tab=budgets" class="budget-form">
                    <input type="hidden" name="save_monthly_budget" value="1">
                    <div class="field">
                        <label for="budget_month_input">Month</label>
                        <input id="budget_month_input" type="month" name="budget_month"
                               value="<?= htmlspecialchars($budgetMonth) ?>" required>
                    </div>
                    <div class="field">
                        <label for="budget_category_id">Category</label>
                        <select id="budget_category_id" name="budget_category_id" required>
                            <option value="">Choose a category</option>
                            <?php foreach ($categories as $category): ?>
                                <option value="<?= (int)$category["category_id"] ?>">
                                    <?= htmlspecialchars($category["category_name"]) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label for="budget_amount">Monthly limit</label>
                        <input id="budget_amount" type="number" name="budget_amount"
                               min="0.01" step="0.01" placeholder="For example, 300.00" required>
                    </div>
                    <div class="budget-form-action">
                        <button type="submit">Save budget</button>
                    </div>
                </form>

                <form method="get" action="index.php" class="budget-month-filter">
                    <input type="hidden" name="tab" value="budgets">
                    <div class="field">
                        <label for="budget_month_filter">View budget month</label>
                        <input id="budget_month_filter" type="month" name="budget_month"
                               value="<?= htmlspecialchars($budgetMonth) ?>">
                    </div>
                    <button class="button teal" type="submit">Show month</button>
                </form>

                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Category</th>
                                <th>Budget</th>
                                <th>Spent</th>
                                <th>Remaining / status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($budgetComparison as $budgetRow): ?>
                                <?php
                                $actualSpent = (float)$budgetRow["actual_spent"];
                                $hasBudget = $budgetRow["budget_amount"] !== null;
                                $budgetLimit = $hasBudget ? (float)$budgetRow["budget_amount"] : 0;
                                $spentPercent = $budgetLimit > 0
                                    ? min(100, ($actualSpent / $budgetLimit) * 100)
                                    : 0;
                                $isOverBudget = $hasBudget && $actualSpent > $budgetLimit;
                                ?>
                                <tr>
                                    <td><?= htmlspecialchars($budgetRow["category_name"]) ?></td>
                                    <td><?= $hasBudget ? "$" . number_format($budgetLimit, 2) : "Not set" ?></td>
                                    <td>$<?= number_format($actualSpent, 2) ?></td>
                                    <td>
                                        <?php if (!$hasBudget): ?>
                                            Set a budget above
                                        <?php elseif ($isOverBudget): ?>
                                            <span class="budget-over">
                                                Over by $<?= number_format($actualSpent - $budgetLimit, 2) ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="budget-ok">
                                                $<?= number_format($budgetLimit - $actualSpent, 2) ?> left
                                            </span>
                                        <?php endif; ?>
                                        <?php if ($hasBudget): ?>
                                            <div class="budget-progress">
                                                <span class="<?= $isOverBudget ? "over" : "" ?>"
                                                      style="width: <?= number_format($spentPercent, 2, ".", "") ?>%"></span>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>

        <?php else: ?>
            <h2>Your expenses</h2>
            <p class="hint">
                Search, filter, edit, or remove your recorded expenses.
            </p>

            <form method="get" action="index.php">
                <input type="hidden" name="tab" value="view">

                <div class="filter-grid">
                    <div class="field">
                        <label for="search">Search</label>
                        <input
                            id="search"
                            name="search"
                            value="<?= htmlspecialchars($search) ?>"
                            placeholder="Description or category"
                        >
                    </div>

                    <div class="field">
                        <label for="category_filter">Category</label>
                        <select id="category_filter" name="category_id">
                            <option value="">All categories</option>

                            <?php foreach ($categories as $category): ?>
                                <option
                                    value="<?= (int)$category["category_id"] ?>"
                                    <?= $filterCategory == $category["category_id"]
                                        ? "selected"
                                        : "" ?>
                                >
                                    <?= htmlspecialchars($category["category_name"]) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="field">
                        <label for="month">Month</label>
                        <input
                            id="month"
                            type="month"
                            name="month"
                            value="<?= htmlspecialchars($month) ?>"
                        >
                    </div>

                    <div class="field">
                        <label for="min_amount">Minimum amount</label>
                        <input
                            id="min_amount"
                            type="number"
                            name="min_amount"
                            min="0"
                            step="0.01"
                            value="<?= htmlspecialchars($minAmount) ?>"
                        >
                    </div>

                    <div class="field">
                        <label for="max_amount">Maximum amount</label>
                        <input
                            id="max_amount"
                            type="number"
                            name="max_amount"
                            min="0"
                            step="0.01"
                            value="<?= htmlspecialchars($maxAmount) ?>"
                        >
                    </div>

                    <div class="field">
                        <label for="date_from">Date from</label>
                        <input
                            id="date_from"
                            type="date"
                            name="date_from"
                            value="<?= htmlspecialchars($dateFrom) ?>"
                        >
                    </div>

                    <div class="field">
                        <label for="date_to">Date to</label>
                        <input
                            id="date_to"
                            type="date"
                            name="date_to"
                            value="<?= htmlspecialchars($dateTo) ?>"
                        >
                    </div>
                </div>

                <div class="filter-actions">
                    <button type="submit">Apply filters</button>
                    <a class="button teal" href="index.php?tab=view">
                        Clear filters
                    </a>
                </div>
            </form>

            <p>
                Showing <?= mysqli_num_rows($expensesResult) ?>
                of <?= (int)$totalRows ?> matching expenses.
            </p>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Description</th>
                            <th>Amount</th>
                            <th>Date</th>
                            <th>Category</th>
                            <th>Payment method</th>
                            <th>Tags</th>
                            <th>Actions</th>
                        </tr>
                    </thead>

                    <tbody>
                        <?php if (mysqli_num_rows($expensesResult) > 0): ?>
                            <?php while ($expense = mysqli_fetch_assoc($expensesResult)): ?>
                                <tr>
                                    <td>
                                        <?= htmlspecialchars($expense["description"]) ?>
                                    </td>
                                    <td>
                                        $<?= number_format((float)$expense["amount"], 2) ?>
                                    </td>
                                    <td>
                                        <?= htmlspecialchars($expense["expense_date"]) ?>
                                    </td>
                                    <td>
                                        <span class="pill">
                                            <?= htmlspecialchars($expense["category_name"]) ?>
                                        </span>
                                    </td>
                                    <td><?= htmlspecialchars($expense["method_name"]) ?></td>
                                    <td>
                                        <?php if (!empty($expense["tag_names"])): ?>
                                            <?= htmlspecialchars($expense["tag_names"]) ?>
                                        <?php else: ?>
                                            <span class="muted">No tags</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="row-actions">
                                            <a
                                                class="edit-link"
                                                href="edit_expense.php?id=<?= (int)$expense["expense_id"] ?>"
                                            >
                                                Edit
                                            </a>

                                            <form
                                                method="post"
                                                action="delete_expense.php"
                                                onsubmit="return confirm('Delete this expense?');"
                                            >
                                                <input
                                                    type="hidden"
                                                    name="expense_id"
                                                    value="<?= (int)$expense["expense_id"] ?>"
                                                >
                                                <button class="delete" type="submit">
                                                    Delete
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="7">
                                    No expenses match these filters.
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($totalPages > 1): ?>
                <?php
                $paginationFilters = $_GET;
                unset($paginationFilters["page"]);
                ?>

                <nav class="pagination">
                    <?php if ($page > 1): ?>
                        <?php
                        $previousFilters = $paginationFilters;
                        $previousFilters["page"] = $page - 1;
                        ?>

                        <a href="index.php?<?= htmlspecialchars(
                            http_build_query($previousFilters)
                        ) ?>">
                            Previous
                        </a>
                    <?php endif; ?>

                    <span class="current">
                        Page <?= $page ?> of <?= $totalPages ?>
                    </span>

                    <?php if ($page < $totalPages): ?>
                        <?php
                        $nextFilters = $paginationFilters;
                        $nextFilters["page"] = $page + 1;
                        ?>

                        <a href="index.php?<?= htmlspecialchars(
                            http_build_query($nextFilters)
                        ) ?>">
                            Next
                        </a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</main>

<?php require __DIR__ . "/includes/footer.php"; ?>