# Personal Expense Tracker

A local web application for recording, organizing, and reviewing personal expenses. The project demonstrates relational database design through category, payment-method, budget, and tag relationships.

## Features

- Add, view, edit, search, filter, paginate, and delete expenses.
- Categorize expenses and create a custom category using the **Other** option.
- Record a payment method for every expense.
- Apply up to 10 comma-separated tags to an expense; existing tag records are reused.
- View total spending, current-month spending, category spending charts, and a six-month spending chart.
- Set one monthly budget per category and compare it with actual spending for the selected month.

## Technologies

- PHP (plain PHP; no PHP framework)
- MySQL and MySQLi
- HTML and CSS
- XAMPP for local Apache, PHP, and MySQL
- MySQL Workbench for database setup and inspection

## Database design

| Table | Purpose |
|---|---|
| `categories` | Stores unique expense category names. |
| `expenses` | Stores descriptions, amounts, dates, and foreign keys to a category and payment method. |
| `payment_methods` | Stores reusable payment types such as Cash or Credit Card. |
| `monthly_budgets` | Stores a monthly spending limit for a category. |
| `tags` | Stores reusable labels such as work, travel, or urgent. |
| `expense_tags` | Junction table linking expenses and tags. |

Relationships:

- `categories` 1-to-many `expenses`: one category can be used by many expenses.
- `payment_methods` 1-to-many `expenses`: one payment method can be used by many expenses.
- `categories` 1-to-many `monthly_budgets`: a category can have a budget for multiple months. A unique constraint permits only one budget per category and month.
- `expenses` many-to-many `tags`, implemented through `expense_tags`: an expense can have several tags, and a tag can be used for several expenses.

The junction table has a composite primary key `(expense_id, tag_id)`, preventing the same tag from being attached to an expense more than once. Foreign keys protect relationships; deleting an expense also removes its tag links.

## Requirements

- XAMPP with Apache, PHP, and MySQL
- MySQL Workbench
- A web browser

## New installation

1. Copy the project folder into XAMPP's `htdocs` directory. The folder should be named `expense_tracker` for the URL below to work.
2. Start MySQL in XAMPP and connect to that same local MySQL server from MySQL Workbench.
3. Open `database/schema.sql` in Workbench and run it. This creates the `expense_tracker` database, all six tables, and starter categories and payment methods.
4. Copy `config/db_connection.example.php` to `config/db_connection.php` and set the local MySQL username and password in the copied file.
5. Start Apache in XAMPP.
6. Open `http://localhost/expense_tracker/` in a browser.

## Upgrading an existing database

Run the applicable migration scripts in MySQL Workbench against `expense_tracker`:

1. Run `database/add_monthly_budgets.sql` only if the database does not already contain the `monthly_budgets` table.
2. Run `database/add_payment_methods_and_tags.sql` once. It creates `payment_methods`, `tags`, and `expense_tags`, adds a payment-method foreign key to `expenses`, and assigns existing expenses to Cash.

The payment-method/tag migration changes the existing `expenses` table and is a one-time script; do not run it again after it succeeds. After migration, copy the updated PHP and CSS files into their matching locations under `htdocs/expense_tracker/`. Keep the existing `config/db_connection.php` unchanged.

## Using the new features

### Payment methods and tags

On **Add Expense**, choose a payment method and optionally enter comma-separated tags, for example `work, travel`. The app saves the expense and its tag links. Editing an expense lets you update its payment method and tags. The expense list displays both.

### Monthly budgets

Open **Monthly Budgets**, choose a month and category, and enter a positive limit. Saving another amount for the same category and month updates the existing budget. The comparison shows actual spending, the remaining amount, or the amount over budget.

## Project structure

```text
expense_tracker/
├── assets/
│   └── style.css
├── config/
│   └── db_connection.example.php
├── database/
│   ├── add_monthly_budgets.sql
│   ├── add_payment_methods_and_tags.sql
│   └── schema.sql
├── includes/
│   ├── expense_tags.php
│   ├── footer.php
│   └── header.php
├── delete_expense.php
├── edit_expense.php
├── index.php
└── README.md
```

- `index.php` handles expense entry, listing, filters, charts, and budget comparisons.
- `edit_expense.php` updates an expense and its related payment method and tags.
- `delete_expense.php` deletes an expense; the foreign key cascades deletion to its tag links.
- `includes/expense_tags.php` validates tag names and manages tag associations.
- `database/schema.sql` is for a fresh installation; the `add_*.sql` files upgrade an existing database.

## Git and credentials

Do not commit `config/db_connection.php` or a real database password. Keep that file ignored by Git and commit only `config/db_connection.example.php` with placeholder credentials. The included `.gitignore` excludes the local connection file and common macOS/editor files.

## Screenshots and testing evidence

Add screenshots of the running app to a `screenshots/` directory and reference them here. Useful evidence includes the Add Expense form, View Expenses list, Expense Summary Charts, Monthly Budgets comparison, and the Workbench EER diagram. Capture actual results; do not present a screenshot as proof of behavior that has not been checked.
