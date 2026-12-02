<?php
require __DIR__ . "/config/db_connection.php";
require __DIR__ . "/includes/expense_tags.php";

function getOrCreateEditCategoryId($con, $name)
{
    $stmt = mysqli_prepare($con, "SELECT category_id FROM categories WHERE category_name = ?");
    mysqli_stmt_bind_param($stmt, "s", $name);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_bind_result($stmt, $categoryId);
    if (mysqli_stmt_fetch($stmt)) {
        mysqli_stmt_close($stmt);
        return (int)$categoryId;
    }
    mysqli_stmt_close($stmt);
    $stmt = mysqli_prepare($con, "INSERT INTO categories (category_name) VALUES (?)");
    mysqli_stmt_bind_param($stmt, "s", $name);
    mysqli_stmt_execute($stmt);
    $categoryId = mysqli_insert_id($con);
    mysqli_stmt_close($stmt);
    return (int)$categoryId;
}

$id = $_GET["id"] ?? $_POST["expense_id"] ?? "";
if (!ctype_digit((string)$id)) {
    header("Location: index.php?tab=view");
    exit;
}
$id = (int)$id;
$error = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $description = trim($_POST["description"] ?? "");
    $amount = $_POST["amount"] ?? "";
    $expenseDate = $_POST["expense_date"] ?? "";
    $categoryId = $_POST["category_id"] ?? "";
    $customCategory = trim($_POST["custom_category"] ?? "");
    $paymentMethodId = $_POST["payment_method_id"] ?? "";

    try {
        $tagNames = parseTagNames($_POST["tags"] ?? "");
    } catch (InvalidArgumentException $exception) {
        $tagNames = [];
        $error = $exception->getMessage();
    }

    if (
        $error !== "" || $description === "" || strlen($description) > 255 ||
        !is_numeric($amount) || (float)$amount <= 0 || $expenseDate === "" ||
        !ctype_digit((string)$categoryId) || !ctype_digit((string)$paymentMethodId)
    ) {
        if ($error === "") $error = "Please enter valid information in every field.";
    } else {
        $check = mysqli_prepare($con, "SELECT category_name FROM categories WHERE category_id = ?");
        mysqli_stmt_bind_param($check, "i", $categoryId);
        mysqli_stmt_execute($check);
        mysqli_stmt_bind_result($check, $selectedCategoryName);
        $categoryFound = mysqli_stmt_fetch($check);
        mysqli_stmt_close($check);

        if (!$categoryFound) {
            $error = "Please choose a valid category.";
        } elseif (strcasecmp((string)$selectedCategoryName, "Other") === 0) {
            if ($customCategory === "" || strlen($customCategory) > 100) {
                $error = "Enter a custom category name (up to 100 characters).";
            } else {
                $categoryId = getOrCreateEditCategoryId($con, $customCategory);
            }
        }

        if ($error === "") {
            mysqli_begin_transaction($con);
            try {
                $stmt = mysqli_prepare(
                    $con,
                    "UPDATE expenses
                     SET description = ?, amount = ?, expense_date = ?,
                         category_id = ?, payment_method_id = ?
                     WHERE expense_id = ?"
                );
                mysqli_stmt_bind_param(
                    $stmt,
                    "sdsiii",
                    $description,
                    $amount,
                    $expenseDate,
                    $categoryId,
                    $paymentMethodId,
                    $id
                );
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);
                replaceExpenseTags($con, $id, $tagNames);
                mysqli_commit($con);
                header("Location: index.php?tab=view&updated=1");
                exit;
            } catch (Throwable $exception) {
                mysqli_rollback($con);
                $error = "Could not update the expense. Confirm the database migration was run.";
            }
        }
    }
}

$stmt = mysqli_prepare(
    $con,
    "SELECT expense_id, description, amount, expense_date,
            category_id, payment_method_id
     FROM expenses WHERE expense_id = ?"
);
mysqli_stmt_bind_param($stmt, "i", $id);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);
$expense = mysqli_fetch_assoc($result);
mysqli_stmt_close($stmt);
if (!$expense) {
    header("Location: index.php?tab=view");
    exit;
}

$categoriesResult = mysqli_query($con, "SELECT category_id, category_name FROM categories ORDER BY category_name");
$categories = mysqli_fetch_all($categoriesResult, MYSQLI_ASSOC);
$methodsResult = mysqli_query($con, "SELECT payment_method_id, method_name FROM payment_methods ORDER BY method_name");
$paymentMethods = mysqli_fetch_all($methodsResult, MYSQLI_ASSOC);
$tagNames = getExpenseTagNames($con, $id);
$tagText = implode(", ", $tagNames);

$pageTitle = "Edit Expense";
$activeTab = "view";
require __DIR__ . "/includes/header.php";
?>
<main class="main-card">
    <div class="content">
        <h2>Edit expense</h2>
        <p class="hint">Update the expense details, payment method, or tags.</p>
        <?php if ($error !== ""): ?>
            <div class="notice error"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <form method="post" action="edit_expense.php?id=<?= $id ?>">
            <input type="hidden" name="expense_id" value="<?= $id ?>">
            <div class="grid">
                <div class="field full">
                    <label for="description">Description</label>
                    <input id="description" name="description" maxlength="255" required
                           value="<?= htmlspecialchars($_POST["description"] ?? $expense["description"]) ?>">
                </div>
                <div class="field">
                    <label for="amount">Amount</label>
                    <input id="amount" type="number" name="amount" min="0.01" step="0.01" required
                           value="<?= htmlspecialchars($_POST["amount"] ?? $expense["amount"]) ?>">
                </div>
                <div class="field">
                    <label for="expense_date">Date</label>
                    <input id="expense_date" type="date" name="expense_date" required
                           value="<?= htmlspecialchars($_POST["expense_date"] ?? $expense["expense_date"]) ?>">
                </div>
                <div class="field">
                    <label for="category_id">Category</label>
                    <select id="category_id" name="category_id" required>
                        <?php foreach ($categories as $category): ?>
                            <option value="<?= (int)$category["category_id"] ?>"
                                data-category="<?= htmlspecialchars($category["category_name"], ENT_QUOTES) ?>"
                                <?= (string)($_POST["category_id"] ?? $expense["category_id"]) === (string)$category["category_id"] ? "selected" : "" ?>>
                                <?= htmlspecialchars($category["category_name"]) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="custom-category" id="customCategoryWrap">
                        <label for="custom_category">New category name</label>
                        <input id="custom_category" name="custom_category" maxlength="100"
                               value="<?= htmlspecialchars($_POST["custom_category"] ?? "") ?>">
                    </div>
                </div>
                <div class="field">
                    <label for="payment_method_id">Payment method</label>
                    <select id="payment_method_id" name="payment_method_id" required>
                        <?php foreach ($paymentMethods as $method): ?>
                            <option value="<?= (int)$method["payment_method_id"] ?>"
                                <?= (string)($_POST["payment_method_id"] ?? $expense["payment_method_id"]) === (string)$method["payment_method_id"] ? "selected" : "" ?>>
                                <?= htmlspecialchars($method["method_name"]) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field full">
                    <label for="tags">Tags (comma-separated)</label>
                    <input id="tags" name="tags" maxlength="600"
                           value="<?= htmlspecialchars($_POST["tags"] ?? $tagText) ?>"
                           placeholder="work, travel, urgent">
                    <small class="field-help">Use up to 10 tags, each 50 characters or fewer.</small>
                </div>
            </div>
            <div class="form-actions">
                <button type="submit">Update Expense</button>
                <a class="button teal" href="index.php?tab=view">Cancel</a>
            </div>
        </form>
    </div>
</main>
<?php require __DIR__ . "/includes/footer.php"; ?>
