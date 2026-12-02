<?php
function parseTagNames($rawTags)
{
    $parts = explode(',', (string)$rawTags);
    $names = [];
    $seen = [];

    foreach ($parts as $part) {
        $name = trim($part);
        if ($name === '') {
            continue;
        }
        if (strlen($name) > 50) {
            throw new InvalidArgumentException('Each tag must be 50 characters or fewer.');
        }

        $key = strtolower($name);
        if (!isset($seen[$key])) {
            $seen[$key] = true;
            $names[] = $name;
        }
    }

    if (count($names) > 10) {
        throw new InvalidArgumentException('Add no more than 10 tags to one expense.');
    }

    return $names;
}

function replaceExpenseTags($con, $expenseId, array $tagNames)
{
    $deleteStmt = mysqli_prepare(
        $con,
        'DELETE FROM expense_tags WHERE expense_id = ?'
    );
    mysqli_stmt_bind_param($deleteStmt, 'i', $expenseId);
    mysqli_stmt_execute($deleteStmt);
    mysqli_stmt_close($deleteStmt);

    foreach ($tagNames as $tagName) {
        $tagStmt = mysqli_prepare(
            $con,
            'INSERT INTO tags (tag_name) VALUES (?)
             ON DUPLICATE KEY UPDATE tag_id = LAST_INSERT_ID(tag_id)'
        );
        mysqli_stmt_bind_param($tagStmt, 's', $tagName);
        mysqli_stmt_execute($tagStmt);
        $tagId = mysqli_insert_id($con);
        mysqli_stmt_close($tagStmt);

        $linkStmt = mysqli_prepare(
            $con,
            'INSERT INTO expense_tags (expense_id, tag_id) VALUES (?, ?)'
        );
        mysqli_stmt_bind_param($linkStmt, 'ii', $expenseId, $tagId);
        mysqli_stmt_execute($linkStmt);
        mysqli_stmt_close($linkStmt);
    }
}

function getExpenseTagNames($con, $expenseId)
{
    $stmt = mysqli_prepare(
        $con,
        'SELECT t.tag_name
         FROM tags t
         JOIN expense_tags et ON et.tag_id = t.tag_id
         WHERE et.expense_id = ?
         ORDER BY t.tag_name'
    );
    mysqli_stmt_bind_param($stmt, 'i', $expenseId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $names = [];
    while ($row = mysqli_fetch_assoc($result)) {
        $names[] = $row['tag_name'];
    }
    mysqli_stmt_close($stmt);
    return $names;
}
