<?php

require_once __DIR__ . '/../utils/categoryLearning.php';
require_once __DIR__ . '/../utils/merchantSubscriptionDetector.php';
require_once __DIR__ . '/groupController.php';
require_once __DIR__ . '/manualGroupController.php';

function handleTransactionRoutes($uri, $method)
{
  // Require authentication
  $tokenData = JWTHandler::requireAuth();
  $userId = $tokenData['userId'];

  if ($uri === '/transactions' && $method === 'GET') {
    getTransactions($userId);
  } elseif ($uri === '/transactions/duplicates' && $method === 'GET') {
    getDuplicateTransactions($userId);
  } elseif ($uri === '/transactions' && $method === 'POST') {
    createTransaction($userId);
  } elseif (preg_match('/^\/transactions\/(\d+)\/manual-groups$/', $uri, $matches) && $method === 'GET') {
    getTransactionManualGroups($userId, (int)$matches[1]);
  } elseif (preg_match('/^\/transactions\/(\d+)\/manual-groups$/', $uri, $matches) && ($method === 'PUT' || $method === 'PATCH')) {
    updateTransactionManualGroups($userId, (int)$matches[1]);
  } elseif (preg_match('/^\/transactions\/(\d+)\/splits$/', $uri, $matches) && $method === 'GET') {
    getTransactionSplits($userId, (int)$matches[1]);
  } elseif (preg_match('/^\/transactions\/(\d+)\/splits$/', $uri, $matches) && ($method === 'PUT' || $method === 'PATCH')) {
    updateTransactionSplits($userId, (int)$matches[1]);
  } elseif (preg_match('/^\/transactions\/(\d+)\/refund-allocations$/', $uri, $matches) && $method === 'GET') {
    getTransactionRefundAllocations($userId, (int)$matches[1]);
  } elseif (preg_match('/^\/transactions\/(\d+)\/refund-allocations$/', $uri, $matches) && ($method === 'PUT' || $method === 'PATCH')) {
    updateTransactionRefundAllocations($userId, (int)$matches[1]);
  } elseif (preg_match('/^\/transactions\/(\d+)\/category$/', $uri, $matches) && ($method === 'PATCH' || $method === 'PUT')) {
    updateTransactionCategory($userId, $matches[1]);
  } elseif (preg_match('/^\/transactions\/(\d+)\/exclude-from-cap$/', $uri, $matches) && ($method === 'PATCH' || $method === 'PUT')) {
    updateTransactionCapExclusion($userId, (int)$matches[1]);
  } elseif (preg_match('/^\/transactions\/(\d+)$/', $uri, $matches) && ($method === 'PUT' || $method === 'PATCH')) {
    updateTransaction($userId, (int)$matches[1]);
  } elseif (preg_match('/^\/transactions\/(\d+)$/', $uri, $matches) && $method === 'DELETE') {
    deleteTransaction($userId, $matches[1]);
  } else {
    Response::error('Route not found', 404);
  }
}

/**
 * Shared filter fragment for the summary/category-breakdown queries below.
 * $effectiveAlias carries category_id/amount/transaction_date/exclude_from_cap
 * (either v_effective_debit_lines, or the raw transactions table when there's
 * no split-resolution involved); $parentAlias carries account_id/merchant/
 * description/transaction_type (always the real transactions row -- min/max
 * amount and keyword describe the real transaction, not an internal split
 * line, and group-membership is keyed on the real transaction id too).
 */
function buildEffectiveDebitFilterSql(
  string $effectiveAlias,
  string $parentAlias,
  bool $respectCapExclusions,
  ?string $startDate,
  ?string $endDate,
  $accountId,
  array $categoryIds,
  $categoryId,
  $type,
  ?string $keyword,
  ?float $minAmount,
  ?float $maxAmount,
  ?int $groupId,
  ?int $manualGroupId,
  array &$params
): string {
  $sql = '';
  if ($respectCapExclusions) {
    $sql .= " AND {$effectiveAlias}.exclude_from_cap = 0";
  }
  if ($startDate) {
    $sql .= " AND {$effectiveAlias}.transaction_date >= ?";
    $params[] = $startDate;
  }
  if ($endDate) {
    $sql .= " AND {$effectiveAlias}.transaction_date <= ?";
    $params[] = $endDate . ' 23:59:59';
  }
  if ($accountId) {
    $sql .= " AND {$parentAlias}.account_id = ?";
    $params[] = $accountId;
  }
  if (!empty($categoryIds)) {
    $sql .= " AND {$effectiveAlias}.category_id IN (" . implode(',', array_fill(0, count($categoryIds), '?')) . ")";
    array_push($params, ...$categoryIds);
  } elseif ($categoryId) {
    $sql .= " AND {$effectiveAlias}.category_id = ?";
    $params[] = $categoryId;
  }
  if ($type) {
    $sql .= " AND {$parentAlias}.transaction_type = ?";
    $params[] = $type;
  }
  if ($keyword !== null) {
    $pattern = '%' . $keyword . '%';
    $sql .= " AND (COALESCE({$parentAlias}.merchant, '') LIKE ?
                   OR COALESCE({$parentAlias}.description, '') LIKE ?
                   OR COALESCE(ba.account_name, '') LIKE ?
                   OR COALESCE(ba.bank, '') LIKE ?)";
    array_push($params, $pattern, $pattern, $pattern, $pattern);
  }
  if ($minAmount !== null) {
    $sql .= " AND {$parentAlias}.amount >= ?";
    $params[] = $minAmount;
  }
  if ($maxAmount !== null) {
    $sql .= " AND {$parentAlias}.amount <= ?";
    $params[] = $maxAmount;
  }
  $sql .= buildGroupFilterSql($groupId, $params, $parentAlias);
  $sql .= buildManualGroupFilterSql($manualGroupId, $params, $parentAlias);
  return $sql;
}

function getTransactions($userId)
{
  try {
    $db = getDB();

    // Get query parameters
    $startDate = $_GET['start_date'] ?? date('Y-m-01'); // First day of current month
    $endDate = $_GET['end_date'] ?? date('Y-m-t');     // Last day of current month
    $accountId = $_GET['account_id'] ?? null;
    $categoryId = $_GET['category_id'] ?? null;
    $categoryIds = [];
    if (!empty($_GET['category_ids'])) {
      $categoryIds = array_values(array_filter(array_map('intval', explode(',', (string)$_GET['category_ids']))));
    }
    $groupId = isset($_GET['group_id']) ? (int)$_GET['group_id'] : null;
    $manualGroupId = isset($_GET['manual_group_id']) ? (int)$_GET['manual_group_id'] : null;
    $type = $_GET['type'] ?? null;
    $keyword = normalizeTransactionSearchKeyword($_GET['keyword'] ?? null);
    $minAmount = parseOptionalTransactionAmountFilter($_GET['min_amount'] ?? null, 'min_amount');
    $maxAmount = parseOptionalTransactionAmountFilter($_GET['max_amount'] ?? null, 'max_amount');
    $limit = $_GET['limit'] ?? 100;
    $offset = isset($_GET['offset']) ? (int)$_GET['offset'] : 0;
    // Opt-in only -- set when drilling in from the Spend Cap card, so what's
    // shown matches what actually counted toward the cap (a transaction
    // flagged exclude_from_cap is real spend and stays visible everywhere
    // else -- Dashboard/Widget/Analytics/normal browsing here -- just not
    // when the user is specifically looking at "what made up this cap").
    $respectCapExclusions = !empty($_GET['respect_cap_exclusions']);
    // Transfer-type rows (card bill payments, self transfers, payment reminders,
    // card-EMI principal -- utils/nonSpendRules.php) aren't spending, so the list
    // leaves them out unless asked: include_transfers=1, or a category or account
    // filter, which should show everything in that category or account.
    $hideTransfers = empty($_GET['include_transfers']) && empty($categoryIds) && !$categoryId && !$accountId;
    $transferFilterSql = " AND t.category_id NOT IN (SELECT id FROM categories WHERE type = 'transfer')";

    if ((int)$limit <= 0) {
      Response::error('Invalid limit', 422);
    }

    if ($offset < 0) {
      Response::error('Invalid offset', 422);
    }

    if ($minAmount !== null && $maxAmount !== null && $minAmount > $maxAmount) {
      Response::error('min_amount cannot be greater than max_amount', 422);
    }

    if ($groupId) {
      $group = $db->fetchOne(
        "SELECT id FROM transaction_groups WHERE id = ? AND user_id = ?",
        [$groupId, $userId]
      );

      if (!$group) {
        Response::error('Invalid group_id', 422);
      }
    }

    if ($manualGroupId) {
      if (!manualGroupTableExists($db, 'manual_transaction_groups')) {
        Response::error('Invalid manual_group_id', 422);
      }

      $manualGroup = $db->fetchOne(
        "SELECT id FROM manual_transaction_groups WHERE id = ? AND user_id = ? AND deleted_at IS NULL",
        [$manualGroupId, $userId]
      );

      if (!$manualGroup) {
        Response::error('Invalid manual_group_id', 422);
      }
    }

    $params = [$userId];
    $sql = "SELECT t.*, c.name as category_name, c.color as category_color, c.icon as category_icon,
                   ba.bank, ba.account_type, ba.account_name
            FROM transactions t
            JOIN categories c ON t.category_id = c.id
            JOIN bank_accounts ba ON t.account_id = ba.id
            WHERE t.user_id = ? AND t.deleted_at IS NULL";

    if ($respectCapExclusions) {
      $sql .= " AND t.exclude_from_cap = 0";
    }
    if ($hideTransfers) {
      $sql .= $transferFilterSql;
    }
    if ($startDate) {
      $sql .= " AND t.transaction_date >= ?";
      $params[] = $startDate;
    }
    if ($endDate) {
      $sql .= " AND t.transaction_date <= ?";
      $params[] = $endDate . ' 23:59:59';
    }
    if ($accountId) {
      $sql .= " AND t.account_id = ?";
      $params[] = $accountId;
    }
    if (!empty($categoryIds)) {
      $sql .= " AND t.category_id IN (" . implode(',', array_fill(0, count($categoryIds), '?')) . ")";
      array_push($params, ...$categoryIds);
    } elseif ($categoryId) {
      $sql .= " AND t.category_id = ?";
      $params[] = $categoryId;
    }
    if ($type) {
      $sql .= " AND t.transaction_type = ?";
      $params[] = $type;
    }
    if ($keyword !== null) {
      $keywordPattern = '%' . $keyword . '%';
      $sql .= " AND (COALESCE(t.merchant, '') LIKE ?
                     OR COALESCE(t.description, '') LIKE ?
                     OR COALESCE(ba.account_name, '') LIKE ?
                     OR COALESCE(ba.bank, '') LIKE ?)";
      $params[] = $keywordPattern;
      $params[] = $keywordPattern;
      $params[] = $keywordPattern;
      $params[] = $keywordPattern;
    }
    if ($minAmount !== null) {
      $sql .= " AND t.amount >= ?";
      $params[] = $minAmount;
    }
    if ($maxAmount !== null) {
      $sql .= " AND t.amount <= ?";
      $params[] = $maxAmount;
    }

    $sql .= buildGroupFilterSql($groupId, $params, 't');
    $sql .= buildManualGroupFilterSql($manualGroupId, $params, 't');

    $sql .= " ORDER BY t.transaction_date DESC, t.id DESC LIMIT ? OFFSET ?";
    $params[] = (int)$limit;
    $params[] = $offset;

    $transactions = $db->fetchAll($sql, $params);
    enrichTransactionsWithOverlayMeta($db, (int)$userId, $transactions);
    enrichTransactionsWithManualGroups($db, (int)$userId, $transactions);
    enrichTransactionsWithSubscriptionMeta($db, (int)$userId, $transactions);
    normalizeTransactionDateFields($transactions);

    // Summary + category breakdown. Debit figures are split-aware
    // (v_effective_debit_lines resolves a split transaction -- e.g. a 5000
    // cash withdrawal split 3000 Household Help / 2000 Miscellaneous -- into
    // its per-line categories) and exclude Transfer-type categories (e.g. a
    // credit card bill payment, which settles debt already counted via the
    // card's own line items). Refund/reimbursement allocations are netted
    // out via a separate query merged in PHP, not a JOIN, since a JOIN would
    // repeat (and over-subtract) the same allocation once per split line on
    // a transaction that's both split and refunded.

    // total_count must reflect real transaction rows (the main list query
    // above returns one row per transaction, not per split line) since the
    // client uses it for pagination's hasMore check -- matches that query's
    // WHERE exactly, independent of the split/refund-aware figures below.
    $countParams = [$userId];
    $countSQL = "SELECT COUNT(*) as total_count FROM transactions t";
    if ($keyword !== null) {
      $countSQL .= " JOIN bank_accounts ba ON t.account_id = ba.id";
    }
    $countSQL .= " WHERE t.user_id = ? AND t.deleted_at IS NULL";
    $countSQL .= buildEffectiveDebitFilterSql('t', 't', $respectCapExclusions, $startDate, $endDate, $accountId, $categoryIds, $categoryId, $type, $keyword, $minAmount, $maxAmount, $groupId, $manualGroupId, $countParams);
    $hiddenTransferCount = 0;
    if ($hideTransfers) {
      // Same filters, only the transfers left out, so a client can offer "Show N transfers".
      $hiddenParams = $countParams;
      $hiddenSQL = str_replace(" WHERE t.user_id = ? AND t.deleted_at IS NULL", " WHERE t.user_id = ? AND t.deleted_at IS NULL AND t.category_id IN (SELECT id FROM categories WHERE type = 'transfer')", $countSQL);
      $hiddenTransferCount = (int)($db->fetchOne($hiddenSQL, $hiddenParams)['total_count'] ?? 0);
      $countSQL .= $transferFilterSql;
    }
    $totalCount = (int)($db->fetchOne($countSQL, $countParams)['total_count'] ?? 0);

    // Credit total (credits are never split, so no view needed).
    $creditParams = [$userId];
    $creditSQL = "SELECT SUM(t.amount) as total_credit FROM transactions t";
    if ($keyword !== null) {
      $creditSQL .= " JOIN bank_accounts ba ON t.account_id = ba.id";
    }
    $creditSQL .= " WHERE t.user_id = ? AND t.deleted_at IS NULL AND t.transaction_type = 'credit'";
    $creditSQL .= buildEffectiveDebitFilterSql('t', 't', $respectCapExclusions, $startDate, $endDate, $accountId, $categoryIds, $categoryId, $type, $keyword, $minAmount, $maxAmount, $groupId, $manualGroupId, $creditParams);
    // Transfer credits (a card bill payment arriving on the card, money from your own
    // account) are never income, whether or not the rows are shown.
    $creditSQL .= $transferFilterSql;
    $totalCredit = (float)($db->fetchOne($creditSQL, $creditParams)['total_credit'] ?? 0);

    // Gross debit spend per category, split-aware.
    $grossParams = [$userId];
    $grossSQL = "SELECT ed.category_id, c.name as category_name, c.color as category_color, c.icon as category_icon,
                        SUM(ed.amount) as amount, COUNT(*) as line_count
                 FROM v_effective_debit_lines ed
                 JOIN categories c ON c.id = ed.category_id
                 JOIN transactions t ON t.id = ed.transaction_id";
    if ($keyword !== null) {
      $grossSQL .= " JOIN bank_accounts ba ON t.account_id = ba.id";
    }
    $grossSQL .= " WHERE ed.user_id = ? AND ed.deleted_at IS NULL AND c.type != 'transfer'";
    $grossSQL .= buildEffectiveDebitFilterSql('ed', 't', $respectCapExclusions, $startDate, $endDate, $accountId, $categoryIds, $categoryId, $type, $keyword, $minAmount, $maxAmount, $groupId, $manualGroupId, $grossParams);
    $grossSQL .= " GROUP BY ed.category_id, c.name, c.color, c.icon";
    $grossRows = $db->fetchAll($grossSQL, $grossParams);

    // Refund/reimbursement adjustment per category, applied against the
    // expense transaction's own original category_id, not split-resolved --
    // same accepted simplification as goalController.php's
    // computeSpendCapProgress for the rare split+refund combo.
    $refundParams = [$userId];
    $refundSQL = "SELECT e.category_id, c.name as category_name, c.color as category_color, c.icon as category_icon,
                         SUM(a.amount) as allocated
                  FROM transaction_refund_allocations a
                  JOIN transactions e ON e.id = a.expense_transaction_id
                  JOIN categories c ON c.id = e.category_id";
    if ($keyword !== null) {
      $refundSQL .= " JOIN bank_accounts ba ON e.account_id = ba.id";
    }
    $refundSQL .= " WHERE a.user_id = ? AND a.deleted_at IS NULL AND e.deleted_at IS NULL AND e.transaction_type = 'debit' AND c.type != 'transfer'";
    $refundSQL .= buildEffectiveDebitFilterSql('e', 'e', $respectCapExclusions, $startDate, $endDate, $accountId, $categoryIds, $categoryId, $type, $keyword, $minAmount, $maxAmount, $groupId, $manualGroupId, $refundParams);
    $refundSQL .= " GROUP BY e.category_id, c.name, c.color, c.icon";
    $refundRows = $db->fetchAll($refundSQL, $refundParams);

    $categoryTotals = [];
    foreach ($grossRows as $row) {
      $categoryTotals[(int)$row['category_id']] = [
        'category_name' => $row['category_name'],
        'category_color' => $row['category_color'],
        'category_icon' => $row['category_icon'],
        'amount' => round((float)$row['amount'], 2),
        'transaction_count' => (int)$row['line_count'],
      ];
    }
    foreach ($refundRows as $row) {
      $catId = (int)$row['category_id'];
      if (!isset($categoryTotals[$catId])) {
        $categoryTotals[$catId] = [
          'category_name' => $row['category_name'],
          'category_color' => $row['category_color'],
          'category_icon' => $row['category_icon'],
          'amount' => 0.0,
          'transaction_count' => 0,
        ];
      }
      $categoryTotals[$catId]['amount'] = round($categoryTotals[$catId]['amount'] - (float)$row['allocated'], 2);
    }

    // Credit amount per category (credits are never split; matches the
    // previous behavior of excluding Transfer-type categories here too).
    $creditByCategoryParams = [$userId];
    $creditByCategorySQL = "SELECT t.category_id, SUM(t.amount) as credit_amount, COUNT(*) as line_count
                            FROM transactions t
                            JOIN categories c ON c.id = t.category_id";
    if ($keyword !== null) {
      $creditByCategorySQL .= " JOIN bank_accounts ba ON t.account_id = ba.id";
    }
    $creditByCategorySQL .= " WHERE t.user_id = ? AND t.deleted_at IS NULL AND t.transaction_type = 'credit' AND c.type != 'transfer'";
    $creditByCategorySQL .= buildEffectiveDebitFilterSql('t', 't', $respectCapExclusions, $startDate, $endDate, $accountId, $categoryIds, $categoryId, $type, $keyword, $minAmount, $maxAmount, $groupId, $manualGroupId, $creditByCategoryParams);
    $creditByCategorySQL .= " GROUP BY t.category_id";
    $creditByCategoryRows = $db->fetchAll($creditByCategorySQL, $creditByCategoryParams);

    $creditByCategory = [];
    foreach ($creditByCategoryRows as $row) {
      $creditByCategory[(int)$row['category_id']] = [
        'credit_amount' => round((float)$row['credit_amount'], 2),
        'line_count' => (int)$row['line_count'],
      ];
    }

    $totalDebit = round(array_sum(array_column($categoryTotals, 'amount')), 2);
    $summary = [
      'total_debit' => $totalDebit,
      'total_credit' => round($totalCredit, 2),
      'total_count' => $totalCount,
      'hidden_transfer_count' => $hiddenTransferCount,
    ];

    $byCategory = [];
    foreach ($categoryTotals as $catId => $data) {
      $creditInfo = $creditByCategory[$catId] ?? ['credit_amount' => 0.0, 'line_count' => 0];
      $byCategory[] = [
        'category_id' => $catId,
        'category' => $data['category_name'],
        'color' => $data['category_color'],
        'icon' => $data['category_icon'],
        'amount' => $data['amount'],
        'credit_amount' => $creditInfo['credit_amount'],
        'percentage' => $totalDebit > 0 ? round($data['amount'] / $totalDebit * 100, 2) : 0,
        'transaction_count' => $data['transaction_count'] + $creditInfo['line_count'],
      ];
    }
    usort($byCategory, static fn($a, $b) => $b['amount'] <=> $a['amount']);

    Response::success([
      'transactions' => $transactions,
      'summary' => $summary,
      'by_category' => $byCategory
    ], 'Transactions retrieved successfully');
  } catch (Exception $e) {
    Response::error('Failed to fetch transactions: ' . $e->getMessage(), 500);
  }
}

function normalizeTransactionSearchKeyword($keyword)
{
  if ($keyword === null) {
    return null;
  }

  $normalized = trim((string)$keyword);
  return $normalized === '' ? null : $normalized;
}

function parseOptionalTransactionAmountFilter($value, $fieldName)
{
  if ($value === null || $value === '') {
    return null;
  }

  if (!is_numeric($value)) {
    Response::error($fieldName . ' must be a valid number', 422);
  }

  $amount = (float)$value;
  if (!is_finite($amount) || $amount < 0) {
    Response::error($fieldName . ' must be a non-negative number', 422);
  }

  return round($amount, 2);
}

function createTransaction($userId)
{
  try {
    $input = getJsonInput();

    // Validate required fields
    $errors = validateRequired($input, ['account_id', 'category_id', 'transaction_type', 'amount', 'transaction_date']);
    if (!empty($errors)) {
      Response::error('Validation failed', 422, $errors);
    }

    $db = getDB();

    // Currency: amount is stored in INR (home currency). original_amount /
    // original_currency preserve the foreign figure for foreign transactions.
    $currency = strtoupper(trim((string)($input['currency'] ?? 'INR'))) ?: 'INR';
    $originalCurrency = isset($input['original_currency']) && trim((string)$input['original_currency']) !== ''
      ? strtoupper(trim((string)$input['original_currency'])) : null;
    $originalAmount = $originalCurrency !== null && isset($input['original_amount']) && is_numeric($input['original_amount'])
      ? round((float)$input['original_amount'], 2) : null;

    $sql = "INSERT INTO transactions (user_id, account_id, category_id, transaction_type, amount,
              currency, original_amount, original_currency,
              merchant, description, transaction_date, reference_number, source, source_data, notes)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";

    $id = $db->insert($sql, [
      $userId,
      $input['account_id'],
      $input['category_id'],
      $input['transaction_type'],
      $input['amount'],
      $currency,
      $originalAmount,
      $originalCurrency,
      $input['merchant'] ?? null,
      $input['description'] ?? null,
      $input['transaction_date'],
      $input['reference_number'] ?? null,
      $input['source'] ?? 'manual',
      isset($input['source_data']) ? json_encode($input['source_data']) : null,
      $input['notes'] ?? null
    ]);

    MerchantSubscriptionDetector::evaluateTransaction($db, (int)$userId, (int)$id);

    Response::success(['id' => $id], 'Transaction created successfully', 201);
  } catch (Exception $e) {
    Response::error('Failed to create transaction: ' . $e->getMessage(), 500);
  }
}

function updateTransaction($userId, $id)
{
  try {
    $input = getJsonInput();

    if (!array_key_exists('merchant', $input)) {
      Response::error('merchant is required', 422);
    }

    $merchant = trim((string)$input['merchant']);
    if ($merchant === '') {
      Response::error('merchant cannot be empty', 422);
    }

    if (strlen($merchant) > 500) {
      Response::error('merchant must be 500 characters or less', 422);
    }

    $db = getDB();

    $existing = $db->fetchOne(
      "SELECT id FROM transactions WHERE id = ? AND user_id = ? AND deleted_at IS NULL",
      [$id, $userId]
    );

    if (!$existing) {
      Response::error('Transaction not found', 404);
    }

    $db->execute(
      "UPDATE transactions SET merchant = ? WHERE id = ? AND user_id = ? AND deleted_at IS NULL",
      [$merchant, $id, $userId]
    );

    Response::success([
      'id' => (int)$id,
      'merchant' => $merchant,
    ], 'Transaction name updated successfully');
  } catch (Exception $e) {
    Response::error('Failed to update transaction: ' . $e->getMessage(), 500);
  }
}

function deleteTransaction($userId, $id)
{
  try {
    $db = getDB();
    $db->beginTransaction();

    // Soft delete: mark deleted_at so SMS re-sync won't recreate this transaction
    $affected = $db->execute(
      "UPDATE transactions SET deleted_at = NOW() WHERE id = ? AND user_id = ? AND deleted_at IS NULL",
      [$id, $userId]
    );

    if ($affected <= 0) {
      $db->rollback();
      Response::error('Transaction not found', 404);
    }

    if (overlayTableExists($db, 'transaction_splits')) {
      $db->execute(
        "UPDATE transaction_splits
         SET deleted_at = NOW()
         WHERE user_id = ? AND parent_transaction_id = ? AND deleted_at IS NULL",
        [$userId, $id]
      );
    }

    if (overlayTableExists($db, 'transaction_refund_allocations')) {
      $db->execute(
        "UPDATE transaction_refund_allocations
         SET deleted_at = NOW()
         WHERE user_id = ?
           AND deleted_at IS NULL
           AND (refund_transaction_id = ? OR expense_transaction_id = ?)",
        [$userId, $id, $id]
      );
    }

    $db->commit();
    Response::success(null, 'Transaction deleted successfully');
  } catch (Exception $e) {
    if (isset($db)) {
      $db->rollback();
    }
    Response::error('Failed to delete transaction: ' . $e->getMessage(), 500);
  }
}

function getDuplicateTransactions($userId)
{
  try {
    $db = getDB();

    // Get query parameter for minimum duplicate score threshold
    $minScore = $_GET['min_score'] ?? 51; // Default: 51% (possible duplicates)
    $limit = $_GET['limit'] ?? 100;

    $sql = "SELECT t.*, c.name as category_name, c.color as category_color, c.icon as category_icon,
                   ba.bank, ba.account_type, ba.account_name
            FROM transactions t
            JOIN categories c ON t.category_id = c.id
            JOIN bank_accounts ba ON t.account_id = ba.id
            WHERE t.user_id = ? AND t.deleted_at IS NULL AND t.duplicate_score >= ?
            ORDER BY t.duplicate_score DESC, t.transaction_date DESC
            LIMIT ?";

    $transactions = $db->fetchAll($sql, [$userId, (int)$minScore, (int)$limit]);

    // Group by duplicate score ranges for better UX
    $grouped = [
      'high_confidence' => [], // 76-100
      'medium_confidence' => [], // 51-75
      'low_confidence' => [] // 21-50
    ];

    foreach ($transactions as &$txn) {
      $score = $txn['duplicate_score'];
      if (!empty($txn['transaction_date'])) {
        $txn['transaction_date'] = normalizeIstDateTimeString($txn['transaction_date']);
      }
      if ($score >= 76) {
        $grouped['high_confidence'][] = $txn;
      } elseif ($score >= 51) {
        $grouped['medium_confidence'][] = $txn;
      } else {
        $grouped['low_confidence'][] = $txn;
      }
    }

    Response::success([
      'transactions' => $transactions,
      'grouped' => $grouped,
      'summary' => [
        'total' => count($transactions),
        'high_confidence' => count($grouped['high_confidence']),
        'medium_confidence' => count($grouped['medium_confidence']),
        'low_confidence' => count($grouped['low_confidence'])
      ]
    ], 'Duplicate transactions retrieved successfully');
  } catch (Exception $e) {
    Response::error('Failed to fetch duplicate transactions: ' . $e->getMessage(), 500);
  }
}

function getTransactionManualGroups($userId, $transactionId)
{
  try {
    $db = getDB();
    $txn = getOwnedTransactionOrNull($db, (int)$userId, (int)$transactionId);

    if (!$txn) {
      Response::error('Transaction not found', 404);
    }

    if (!manualGroupTableExists($db, 'manual_transaction_groups') || !manualGroupTableExists($db, 'manual_transaction_group_transactions')) {
      Response::success([
        'transaction_id' => (int)$transactionId,
        'manual_groups' => [],
      ], 'Manual groups are not initialized yet');
    }

    $rows = $db->fetchAll(
      "SELECT g.id, g.name, g.icon, g.color
       FROM manual_transaction_group_transactions mgt
       JOIN manual_transaction_groups g ON g.id = mgt.manual_group_id
       WHERE mgt.user_id = ?
         AND mgt.transaction_id = ?
         AND g.deleted_at IS NULL
       ORDER BY g.name ASC",
      [(int)$userId, (int)$transactionId]
    );

    foreach ($rows as &$row) {
      $row['id'] = (int)$row['id'];
    }

    Response::success([
      'transaction_id' => (int)$transactionId,
      'manual_groups' => $rows,
    ], 'Transaction manual groups retrieved successfully');
  } catch (Exception $e) {
    Response::error('Failed to fetch transaction manual groups: ' . $e->getMessage(), 500);
  }
}

function updateTransactionManualGroups($userId, $transactionId)
{
  try {
    $db = getDB();
    $txn = getOwnedTransactionOrNull($db, (int)$userId, (int)$transactionId);

    if (!$txn) {
      Response::error('Transaction not found', 404);
    }

    if (!manualGroupTableExists($db, 'manual_transaction_groups') || !manualGroupTableExists($db, 'manual_transaction_group_transactions')) {
      Response::error('Manual groups are not initialized yet. Run latest migration.', 409);
    }

    $input = getJsonInput();
    $incoming = $input['group_ids'] ?? [];
    if (!is_array($incoming)) {
      Response::error('group_ids must be an array', 422);
    }

    $normalized = [];
    foreach ($incoming as $groupId) {
      $id = (int)$groupId;
      if ($id > 0) {
        $normalized[$id] = true;
      }
    }
    $targetIds = array_keys($normalized);

    if (!empty($targetIds)) {
      $in = implode(',', array_fill(0, count($targetIds), '?'));
      $owned = $db->fetchAll(
        "SELECT id FROM manual_transaction_groups
         WHERE user_id = ? AND deleted_at IS NULL AND id IN ($in)",
        array_merge([(int)$userId], $targetIds)
      );

      if (count($owned) !== count($targetIds)) {
        Response::error('One or more manual groups are invalid', 422);
      }
    }

    $db->beginTransaction();

    $db->execute(
      "DELETE FROM manual_transaction_group_transactions
       WHERE user_id = ? AND transaction_id = ?",
      [(int)$userId, (int)$transactionId]
    );

    foreach ($targetIds as $manualGroupId) {
      $db->insert(
        "INSERT INTO manual_transaction_group_transactions (user_id, manual_group_id, transaction_id)
         VALUES (?, ?, ?)",
        [(int)$userId, (int)$manualGroupId, (int)$transactionId]
      );
    }

    $db->commit();

    getTransactionManualGroups($userId, $transactionId);
  } catch (Exception $e) {
    if (isset($db)) {
      $db->rollback();
    }
    Response::error('Failed to save transaction manual groups: ' . $e->getMessage(), 500);
  }
}

function updateTransactionCategory($userId, $transactionId)
{
  try {
    $input = getJsonInput();

    if (empty($input['category_id'])) {
      Response::error('category_id is required', 422);
    }

    $db = getDB();

    // Verify transaction belongs to user and is not deleted
    $txn = $db->fetchOne(
      "SELECT id, merchant, description, category_id FROM transactions WHERE id = ? AND user_id = ? AND deleted_at IS NULL",
      [$transactionId, $userId]
    );
    if (!$txn) {
      Response::error('Transaction not found', 404);
    }

    if (overlayTableExists($db, 'transaction_splits')) {
      $splitCount = (int)($db->fetchOne(
        "SELECT COUNT(*) as count
         FROM transaction_splits
         WHERE user_id = ? AND parent_transaction_id = ? AND deleted_at IS NULL",
        [$userId, $transactionId]
      )['count'] ?? 0);

      if ($splitCount > 0) {
        Response::error('Cannot update parent category on a split transaction. Update split lines instead.', 409);
      }
    }

    // Verify category exists and belongs to user (or is system)
    $cat = $db->fetchOne(
      "SELECT id, name, icon, color FROM categories WHERE id = ? AND (user_id IS NULL OR user_id = ?)",
      [$input['category_id'], $userId]
    );
    if (!$cat) {
      Response::error('Category not found', 404);
    }

    $newCategoryId = (int)$input['category_id'];
    $oldCategoryId = (int)$txn['category_id'];

    // Update the transaction category
    $db->execute(
      "UPDATE transactions SET category_id = ? WHERE id = ? AND user_id = ?",
      [$newCategoryId, $transactionId, $userId]
    );

    $learning = [
      'learned' => false,
      'reason' => 'unchanged_category'
    ];

    // Learn only when user changed category so future similar transactions auto-match.
    if ($newCategoryId !== $oldCategoryId) {
      $learning = CategoryLearning::learnFromTransaction(
        $db,
        (int)$userId,
        $txn,
        $newCategoryId,
        (int)$transactionId
      );
    }

    Response::success([
      'id' => (int)$transactionId,
      'category_id' => $newCategoryId,
      'category_name' => $cat['name'],
      'category_color' => $cat['color'],
      'category_icon' => $cat['icon'],
      'learning_applied' => (bool)($learning['learned'] ?? false),
      'learning_pattern' => $learning['pattern'] ?? null,
      'learning_reason' => $learning['reason'] ?? null
    ], 'Transaction category updated successfully');
  } catch (Exception $e) {
    Response::error('Failed to update transaction category: ' . $e->getMessage(), 500);
  }
}

// Excludes a single transaction from the Monthly Discretionary Cap without
// affecting the overall "Spent" figures shown on Dashboard/Widget/Analytics --
// e.g. a one-off large purchase the user doesn't want to count against this
// month's cap.
function updateTransactionCapExclusion($userId, $transactionId)
{
  try {
    $input = getJsonInput();

    if (!array_key_exists('exclude_from_cap', $input)) {
      Response::error('exclude_from_cap is required', 422);
    }

    $exclude = (bool)$input['exclude_from_cap'];

    $db = getDB();

    $txn = $db->fetchOne(
      "SELECT id FROM transactions WHERE id = ? AND user_id = ? AND deleted_at IS NULL",
      [$transactionId, $userId]
    );
    if (!$txn) {
      Response::error('Transaction not found', 404);
    }

    $db->execute(
      "UPDATE transactions SET exclude_from_cap = ? WHERE id = ? AND user_id = ?",
      [$exclude ? 1 : 0, $transactionId, $userId]
    );

    Response::success([
      'id' => (int)$transactionId,
      'exclude_from_cap' => $exclude,
    ], 'Transaction cap exclusion updated successfully');
  } catch (Exception $e) {
    Response::error('Failed to update transaction: ' . $e->getMessage(), 500);
  }
}

function getTransactionSplits($userId, $transactionId)
{
  try {
    $db = getDB();
    $txn = getOwnedTransactionOrNull($db, (int)$userId, (int)$transactionId);

    if (!$txn) {
      Response::error('Transaction not found', 404);
    }

    if (!overlayTableExists($db, 'transaction_splits')) {
      Response::success([
        'transaction_id' => (int)$transactionId,
        'parent_amount' => round((float)$txn['amount'], 2),
        'is_split' => false,
        'split_count' => 0,
        'split_total' => 0,
        'splits' => [],
      ]);
    }

    $splits = $db->fetchAll(
      "SELECT s.id, s.category_id, s.amount, s.display_order, s.notes,
              c.name as category_name, c.color as category_color, c.icon as category_icon
       FROM transaction_splits s
       JOIN categories c ON c.id = s.category_id
       WHERE s.user_id = ? AND s.parent_transaction_id = ? AND s.deleted_at IS NULL
       ORDER BY s.display_order ASC, s.id ASC",
      [$userId, $transactionId]
    );

    $splitTotal = 0.0;
    foreach ($splits as &$split) {
      $split['id'] = (int)$split['id'];
      $split['category_id'] = (int)$split['category_id'];
      $split['display_order'] = (int)$split['display_order'];
      $split['amount'] = round((float)$split['amount'], 2);
      $splitTotal += (float)$split['amount'];
    }

    Response::success([
      'transaction_id' => (int)$transactionId,
      'parent_amount' => round((float)$txn['amount'], 2),
      'is_split' => count($splits) > 0,
      'split_count' => count($splits),
      'split_total' => round($splitTotal, 2),
      'splits' => $splits,
    ], 'Transaction splits retrieved successfully');
  } catch (Exception $e) {
    Response::error('Failed to fetch transaction splits: ' . $e->getMessage(), 500);
  }
}

function updateTransactionSplits($userId, $transactionId)
{
  try {
    $db = getDB();

    if (!overlayTableExists($db, 'transaction_splits')) {
      Response::error('Transaction split feature is not enabled. Please run database migration 012.', 409);
    }

    $txn = getOwnedTransactionOrNull($db, (int)$userId, (int)$transactionId);
    if (!$txn) {
      Response::error('Transaction not found', 404);
    }

    if (($txn['transaction_type'] ?? '') !== 'debit') {
      Response::error('Only debit transactions can be split.', 422);
    }

    $input = getJsonInput();
    $splitInput = $input['splits'] ?? null;
    if (!is_array($splitInput)) {
      Response::error('splits array is required', 422);
    }

    $validatedSplits = [];
    $splitTotal = 0.0;

    foreach ($splitInput as $index => $split) {
      if (!is_array($split)) {
        Response::error('Each split entry must be an object', 422);
      }

      $categoryId = (int)($split['category_id'] ?? 0);
      if ($categoryId <= 0) {
        Response::error('Each split requires category_id', 422);
      }

      $amount = normalizeMoney((float)($split['amount'] ?? 0));
      if ($amount <= 0) {
        Response::error('Each split requires a positive amount', 422);
      }

      $category = $db->fetchOne(
        "SELECT id FROM categories WHERE id = ? AND (user_id IS NULL OR user_id = ?)",
        [$categoryId, $userId]
      );
      if (!$category) {
        Response::error('Invalid category_id in split entry', 422);
      }

      $validatedSplits[] = [
        'category_id' => $categoryId,
        'amount' => $amount,
        'display_order' => $index,
        'notes' => isset($split['notes']) ? trim((string)$split['notes']) : null,
      ];
      $splitTotal += $amount;
    }

    $parentAmount = normalizeMoney((float)$txn['amount']);

    // Allow empty array to clear splits.
    if (!empty($validatedSplits) && abs($splitTotal - $parentAmount) > 0.01) {
      Response::error('Split amounts must sum to the parent amount exactly.', 422, [
        'parent_amount' => $parentAmount,
        'split_total' => round($splitTotal, 2),
      ]);
    }

    $db->beginTransaction();

    $db->execute(
      "UPDATE transaction_splits
       SET deleted_at = NOW()
       WHERE user_id = ? AND parent_transaction_id = ? AND deleted_at IS NULL",
      [$userId, $transactionId]
    );

    foreach ($validatedSplits as $split) {
      $db->insert(
        "INSERT INTO transaction_splits (user_id, parent_transaction_id, category_id, amount, display_order, notes)
         VALUES (?, ?, ?, ?, ?, ?)",
        [
          $userId,
          $transactionId,
          $split['category_id'],
          $split['amount'],
          $split['display_order'],
          $split['notes'],
        ]
      );
    }

    $db->commit();

    $fresh = buildSplitPayload($db, (int)$userId, (int)$transactionId, (float)$txn['amount']);
    Response::success($fresh, 'Transaction splits saved successfully');
  } catch (Exception $e) {
    if (isset($db)) {
      $db->rollback();
    }
    Response::error('Failed to save transaction splits: ' . $e->getMessage(), 500);
  }
}

function getTransactionRefundAllocations($userId, $transactionId)
{
  try {
    $db = getDB();
    $txn = getOwnedTransactionOrNull($db, (int)$userId, (int)$transactionId);

    if (!$txn) {
      Response::error('Transaction not found', 404);
    }

    if (!overlayTableExists($db, 'transaction_refund_allocations')) {
      Response::success([
        'transaction_id' => (int)$transactionId,
        'transaction_type' => $txn['transaction_type'],
        'mode' => ($txn['transaction_type'] === 'credit') ? 'from_refund' : 'to_expense',
        'total_allocated' => 0,
        'remaining_refundable' => ($txn['transaction_type'] === 'credit') ? round((float)$txn['amount'], 2) : null,
        'allocations' => [],
      ]);
    }

    if ($txn['transaction_type'] === 'credit') {
      $rows = $db->fetchAll(
        "SELECT a.id, a.refund_transaction_id, a.expense_transaction_id, a.amount, a.notes,
                e.merchant as expense_merchant, e.description as expense_description,
                e.transaction_date as expense_transaction_date,
                c.name as expense_category_name
         FROM transaction_refund_allocations a
         JOIN transactions e ON e.id = a.expense_transaction_id
         LEFT JOIN categories c ON c.id = e.category_id
         WHERE a.user_id = ?
           AND a.refund_transaction_id = ?
           AND a.deleted_at IS NULL
           AND e.deleted_at IS NULL
         ORDER BY a.id ASC",
        [$userId, $transactionId]
      );

      $totalAllocated = 0.0;
      foreach ($rows as &$row) {
        $row['id'] = (int)$row['id'];
        $row['refund_transaction_id'] = (int)$row['refund_transaction_id'];
        $row['expense_transaction_id'] = (int)$row['expense_transaction_id'];
        $row['amount'] = round((float)$row['amount'], 2);
        $totalAllocated += (float)$row['amount'];
      }

      $refundAmount = round((float)$txn['amount'], 2);
      Response::success([
        'transaction_id' => (int)$transactionId,
        'transaction_type' => 'credit',
        'mode' => 'from_refund',
        'refund_amount' => $refundAmount,
        'total_allocated' => round($totalAllocated, 2),
        'remaining_refundable' => round(max(0, $refundAmount - $totalAllocated), 2),
        'allocations' => $rows,
      ], 'Refund allocations retrieved successfully');
    }

    if ($txn['transaction_type'] === 'debit') {
      $rows = $db->fetchAll(
        "SELECT a.id, a.refund_transaction_id, a.expense_transaction_id, a.amount, a.notes,
                r.merchant as refund_merchant, r.description as refund_description,
                r.transaction_date as refund_transaction_date
         FROM transaction_refund_allocations a
         JOIN transactions r ON r.id = a.refund_transaction_id
         WHERE a.user_id = ?
           AND a.expense_transaction_id = ?
           AND a.deleted_at IS NULL
           AND r.deleted_at IS NULL
         ORDER BY a.id ASC",
        [$userId, $transactionId]
      );

      $totalAllocated = 0.0;
      foreach ($rows as &$row) {
        $row['id'] = (int)$row['id'];
        $row['refund_transaction_id'] = (int)$row['refund_transaction_id'];
        $row['expense_transaction_id'] = (int)$row['expense_transaction_id'];
        $row['amount'] = round((float)$row['amount'], 2);
        $totalAllocated += (float)$row['amount'];
      }

      Response::success([
        'transaction_id' => (int)$transactionId,
        'transaction_type' => 'debit',
        'mode' => 'to_expense',
        'total_allocated' => round($totalAllocated, 2),
        'allocations' => $rows,
      ], 'Refund allocations retrieved successfully');
    }

    Response::error('Refund allocations are supported only for debit/credit transactions.', 422);
  } catch (Exception $e) {
    Response::error('Failed to fetch refund allocations: ' . $e->getMessage(), 500);
  }
}

function updateTransactionRefundAllocations($userId, $transactionId)
{
  try {
    $db = getDB();

    if (!overlayTableExists($db, 'transaction_refund_allocations')) {
      Response::error('Refund allocation feature is not enabled. Please run database migration 012.', 409);
    }

    $refundTxn = getOwnedTransactionOrNull($db, (int)$userId, (int)$transactionId);
    if (!$refundTxn) {
      Response::error('Transaction not found', 404);
    }

    if (($refundTxn['transaction_type'] ?? '') !== 'credit') {
      Response::error('Refund allocations can only be edited on credit transactions.', 422);
    }

    $input = getJsonInput();
    $allocInput = $input['allocations'] ?? null;
    if (!is_array($allocInput)) {
      Response::error('allocations array is required', 422);
    }

    $validated = [];
    $seenExpenseIds = [];
    $totalAllocated = 0.0;

    foreach ($allocInput as $entry) {
      if (!is_array($entry)) {
        Response::error('Each allocation entry must be an object', 422);
      }

      $expenseId = (int)($entry['expense_transaction_id'] ?? 0);
      if ($expenseId <= 0) {
        Response::error('Each allocation requires expense_transaction_id', 422);
      }

      if (isset($seenExpenseIds[$expenseId])) {
        Response::error('Duplicate expense_transaction_id is not allowed in allocations', 422);
      }
      $seenExpenseIds[$expenseId] = true;

      $amount = normalizeMoney((float)($entry['amount'] ?? 0));
      if ($amount <= 0) {
        Response::error('Each allocation requires a positive amount', 422);
      }

      $expenseTxn = $db->fetchOne(
        "SELECT id, transaction_type, amount
         FROM transactions
         WHERE id = ? AND user_id = ? AND deleted_at IS NULL",
        [$expenseId, $userId]
      );
      if (!$expenseTxn) {
        Response::error('Invalid expense_transaction_id in allocation', 422);
      }
      if (($expenseTxn['transaction_type'] ?? '') !== 'debit') {
        Response::error('Allocations must target debit transactions only', 422);
      }

      $validated[] = [
        'expense_transaction_id' => $expenseId,
        'amount' => $amount,
        'notes' => isset($entry['notes']) ? trim((string)$entry['notes']) : null,
      ];
      $totalAllocated += $amount;
    }

    $refundAmount = normalizeMoney((float)$refundTxn['amount']);
    if ($totalAllocated - $refundAmount > 0.01) {
      Response::error('Allocated refund amount exceeds the refund transaction amount.', 422, [
        'refund_amount' => $refundAmount,
        'allocated_total' => round($totalAllocated, 2),
      ]);
    }

    $db->beginTransaction();

    $db->execute(
      "UPDATE transaction_refund_allocations
       SET deleted_at = NOW()
       WHERE user_id = ? AND refund_transaction_id = ? AND deleted_at IS NULL",
      [$userId, $transactionId]
    );

    foreach ($validated as $entry) {
      $db->insert(
        "INSERT INTO transaction_refund_allocations (user_id, refund_transaction_id, expense_transaction_id, amount, notes)
         VALUES (?, ?, ?, ?, ?)",
        [
          $userId,
          $transactionId,
          $entry['expense_transaction_id'],
          $entry['amount'],
          $entry['notes'],
        ]
      );
    }

    $db->commit();

    $freshRows = $db->fetchAll(
      "SELECT a.id, a.refund_transaction_id, a.expense_transaction_id, a.amount, a.notes,
              e.merchant as expense_merchant, e.description as expense_description,
              e.transaction_date as expense_transaction_date,
              c.name as expense_category_name
       FROM transaction_refund_allocations a
       JOIN transactions e ON e.id = a.expense_transaction_id
       LEFT JOIN categories c ON c.id = e.category_id
       WHERE a.user_id = ?
         AND a.refund_transaction_id = ?
         AND a.deleted_at IS NULL
         AND e.deleted_at IS NULL
       ORDER BY a.id ASC",
      [$userId, $transactionId]
    );

    $allocatedTotal = 0.0;
    foreach ($freshRows as &$row) {
      $row['id'] = (int)$row['id'];
      $row['refund_transaction_id'] = (int)$row['refund_transaction_id'];
      $row['expense_transaction_id'] = (int)$row['expense_transaction_id'];
      $row['amount'] = round((float)$row['amount'], 2);
      $allocatedTotal += (float)$row['amount'];
    }

    Response::success([
      'transaction_id' => (int)$transactionId,
      'transaction_type' => 'credit',
      'mode' => 'from_refund',
      'refund_amount' => round($refundAmount, 2),
      'total_allocated' => round($allocatedTotal, 2),
      'remaining_refundable' => round(max(0, $refundAmount - $allocatedTotal), 2),
      'allocations' => $freshRows,
    ], 'Refund allocations saved successfully');
  } catch (Exception $e) {
    if (isset($db)) {
      $db->rollback();
    }
    Response::error('Failed to save refund allocations: ' . $e->getMessage(), 500);
  }
}

function enrichTransactionsWithOverlayMeta($db, int $userId, array &$transactions): void
{
  if (empty($transactions)) {
    return;
  }

  $ids = array_values(array_map(static fn($txn) => (int)$txn['id'], $transactions));
  $ids = array_values(array_filter($ids, static fn($id) => $id > 0));
  if (empty($ids)) {
    return;
  }

  $splitMap = [];
  if (overlayTableExists($db, 'transaction_splits')) {
    $in = implode(',', array_fill(0, count($ids), '?'));
    $rows = $db->fetchAll(
      "SELECT parent_transaction_id, COUNT(*) as split_count, COALESCE(SUM(amount), 0) as split_total
       FROM transaction_splits
       WHERE user_id = ?
         AND deleted_at IS NULL
         AND parent_transaction_id IN ($in)
       GROUP BY parent_transaction_id",
      array_merge([$userId], $ids)
    );

    foreach ($rows as $row) {
      $splitMap[(int)$row['parent_transaction_id']] = [
        'split_count' => (int)$row['split_count'],
        'split_total' => round((float)$row['split_total'], 2),
      ];
    }
  }

  $incomingRefundMap = [];
  $outgoingRefundMap = [];

  if (overlayTableExists($db, 'transaction_refund_allocations')) {
    $in = implode(',', array_fill(0, count($ids), '?'));

    $incoming = $db->fetchAll(
      "SELECT expense_transaction_id, COUNT(*) as allocation_count, COALESCE(SUM(amount), 0) as allocated_amount
       FROM transaction_refund_allocations
       WHERE user_id = ?
         AND deleted_at IS NULL
         AND expense_transaction_id IN ($in)
       GROUP BY expense_transaction_id",
      array_merge([$userId], $ids)
    );

    foreach ($incoming as $row) {
      $incomingRefundMap[(int)$row['expense_transaction_id']] = [
        'allocation_count' => (int)$row['allocation_count'],
        'allocated_amount' => round((float)$row['allocated_amount'], 2),
      ];
    }

    $outgoing = $db->fetchAll(
      "SELECT refund_transaction_id, COUNT(*) as allocation_count, COALESCE(SUM(amount), 0) as allocated_amount
       FROM transaction_refund_allocations
       WHERE user_id = ?
         AND deleted_at IS NULL
         AND refund_transaction_id IN ($in)
       GROUP BY refund_transaction_id",
      array_merge([$userId], $ids)
    );

    foreach ($outgoing as $row) {
      $outgoingRefundMap[(int)$row['refund_transaction_id']] = [
        'allocation_count' => (int)$row['allocation_count'],
        'allocated_amount' => round((float)$row['allocated_amount'], 2),
      ];
    }
  }

  foreach ($transactions as &$txn) {
    $id = (int)$txn['id'];

    $splitMeta = $splitMap[$id] ?? ['split_count' => 0, 'split_total' => 0.0];
    $incomingRefundMeta = $incomingRefundMap[$id] ?? ['allocation_count' => 0, 'allocated_amount' => 0.0];
    $outgoingRefundMeta = $outgoingRefundMap[$id] ?? ['allocation_count' => 0, 'allocated_amount' => 0.0];

    $txn['has_split'] = $splitMeta['split_count'] > 0;
    $txn['split_count'] = (int)$splitMeta['split_count'];
    $txn['split_total'] = round((float)$splitMeta['split_total'], 2);

    $txn['refund_allocation_count'] = (int)$incomingRefundMeta['allocation_count'];
    $txn['refund_allocated_amount'] = round((float)$incomingRefundMeta['allocated_amount'], 2);

    $txn['refund_targets_count'] = (int)$outgoingRefundMeta['allocation_count'];
    $txn['refund_allocated_out'] = round((float)$outgoingRefundMeta['allocated_amount'], 2);
  }
}

function enrichTransactionsWithSubscriptionMeta($db, int $userId, array &$transactions): void
{
  if (empty($transactions)) {
    return;
  }

  if (!overlayTableExists($db, 'merchant_subscriptions')) {
    return;
  }

  $subscriptionIds = array_values(array_unique(array_filter(
    array_map(static fn($txn) => isset($txn['merchant_subscription_id']) ? (int)$txn['merchant_subscription_id'] : 0, $transactions),
    static fn($id) => $id > 0
  )));
  if (empty($subscriptionIds)) {
    return;
  }

  $in = implode(',', array_fill(0, count($subscriptionIds), '?'));
  $rows = $db->fetchAll(
    "SELECT id, display_name, billing_cycle FROM merchant_subscriptions WHERE user_id = ? AND id IN ($in)",
    array_merge([$userId], $subscriptionIds)
  );

  $map = [];
  foreach ($rows as $row) {
    $map[(int)$row['id']] = $row;
  }

  foreach ($transactions as &$txn) {
    $subId = isset($txn['merchant_subscription_id']) ? (int)$txn['merchant_subscription_id'] : 0;
    $meta = $subId > 0 ? ($map[$subId] ?? null) : null;
    $txn['subscription_name'] = $meta['display_name'] ?? null;
    $txn['subscription_billing_cycle'] = $meta['billing_cycle'] ?? null;
  }
}

function enrichTransactionsWithManualGroups($db, int $userId, array &$transactions): void
{
  if (empty($transactions)) {
    return;
  }

  if (!manualGroupTableExists($db, 'manual_transaction_group_transactions') || !manualGroupTableExists($db, 'manual_transaction_groups')) {
    foreach ($transactions as &$txn) {
      $txn['manual_groups'] = [];
    }
    return;
  }

  $ids = array_values(array_map(static fn($txn) => (int)$txn['id'], $transactions));
  $ids = array_values(array_filter($ids, static fn($id) => $id > 0));

  if (empty($ids)) {
    return;
  }

  $in = implode(',', array_fill(0, count($ids), '?'));
  $rows = $db->fetchAll(
    "SELECT mgt.transaction_id, g.id, g.name, g.icon, g.color
     FROM manual_transaction_group_transactions mgt
     JOIN manual_transaction_groups g ON g.id = mgt.manual_group_id
     WHERE mgt.user_id = ?
       AND g.deleted_at IS NULL
       AND mgt.transaction_id IN ($in)
     ORDER BY g.name ASC",
    array_merge([(int)$userId], $ids)
  );

  $map = [];
  foreach ($rows as $row) {
    $txnId = (int)$row['transaction_id'];
    if (!isset($map[$txnId])) {
      $map[$txnId] = [];
    }
    $map[$txnId][] = [
      'id' => (int)$row['id'],
      'name' => $row['name'],
      'icon' => $row['icon'],
      'color' => $row['color'],
    ];
  }

  foreach ($transactions as &$txn) {
    $txnId = (int)$txn['id'];
    $txn['manual_groups'] = $map[$txnId] ?? [];
  }
}

function buildManualGroupFilterSql($manualGroupId, &$params, $transactionAlias = 't')
{
  if (!$manualGroupId) {
    return '';
  }

  $params[] = (int)$manualGroupId;

  return "
    AND EXISTS (
      SELECT 1
      FROM manual_transaction_group_transactions mgt
      JOIN manual_transaction_groups mg ON mg.id = mgt.manual_group_id
      WHERE mgt.user_id = {$transactionAlias}.user_id
        AND mgt.transaction_id = {$transactionAlias}.id
        AND mg.deleted_at IS NULL
        AND mgt.manual_group_id = ?
    )
  ";
}

function normalizeTransactionDateFields(array &$transactions): void
{
  foreach ($transactions as &$txn) {
    if (!empty($txn['transaction_date'])) {
      $txn['transaction_date'] = normalizeIstDateTimeString($txn['transaction_date']);
    }
  }
}

function normalizeIstDateTimeString(?string $value): ?string
{
  if ($value === null || trim($value) === '') {
    return $value;
  }

  try {
    $indiaTz = new DateTimeZone('Asia/Kolkata');

    if (preg_match('/(Z|[+\-]\d{2}:?\d{2})$/', $value)) {
      $dt = new DateTime($value);
      $dt->setTimezone($indiaTz);
      return $dt->format('Y-m-d\\TH:i:sP');
    }

    // Legacy rows were saved without timezone context; treat them as UTC so
    // India display adds +05:30 correctly instead of showing times 5h30 behind.
    $utcTz = new DateTimeZone('UTC');
    $dt = DateTime::createFromFormat('Y-m-d H:i:s', $value, $utcTz);
    if ($dt instanceof DateTime) {
      return $dt->format('Y-m-d\\TH:i:s\\Z');
    }

    $fallback = new DateTime($value, $utcTz);
    return $fallback->format('Y-m-d\\TH:i:s\\Z');
  } catch (Exception $e) {
    return $value;
  }
}

function buildSplitPayload($db, int $userId, int $transactionId, float $parentAmount): array
{
  $splits = $db->fetchAll(
    "SELECT s.id, s.category_id, s.amount, s.display_order, s.notes,
            c.name as category_name, c.color as category_color, c.icon as category_icon
     FROM transaction_splits s
     JOIN categories c ON c.id = s.category_id
     WHERE s.user_id = ? AND s.parent_transaction_id = ? AND s.deleted_at IS NULL
     ORDER BY s.display_order ASC, s.id ASC",
    [$userId, $transactionId]
  );

  $splitTotal = 0.0;
  foreach ($splits as &$split) {
    $split['id'] = (int)$split['id'];
    $split['category_id'] = (int)$split['category_id'];
    $split['display_order'] = (int)$split['display_order'];
    $split['amount'] = round((float)$split['amount'], 2);
    $splitTotal += (float)$split['amount'];
  }

  return [
    'transaction_id' => $transactionId,
    'parent_amount' => round($parentAmount, 2),
    'is_split' => count($splits) > 0,
    'split_count' => count($splits),
    'split_total' => round($splitTotal, 2),
    'splits' => $splits,
  ];
}

function getOwnedTransactionOrNull($db, int $userId, int $transactionId): ?array
{
  $txn = $db->fetchOne(
    "SELECT id, user_id, account_id, category_id, transaction_type, amount, transaction_date, merchant, description
     FROM transactions
     WHERE id = ? AND user_id = ? AND deleted_at IS NULL",
    [$transactionId, $userId]
  );

  return $txn ?: null;
}

function overlayTableExists($db, string $table): bool
{
  static $cache = [];

  if (array_key_exists($table, $cache)) {
    return $cache[$table];
  }

  if (!preg_match('/^[a-zA-Z0-9_]+$/', $table)) {
    $cache[$table] = false;
    return false;
  }

  try {
    $result = $db->fetchOne(
      "SELECT COUNT(*) as table_count
       FROM information_schema.tables
       WHERE table_schema = DATABASE()
         AND table_name = ?",
      [$table]
    );

    $cache[$table] = ((int)($result['table_count'] ?? 0)) > 0;
  } catch (Exception $e) {
    try {
      // Fallback probe for environments where information_schema visibility is restricted.
      $db->fetchOne("SELECT 1 FROM `{$table}` LIMIT 1");
      $cache[$table] = true;
    } catch (Exception $inner) {
      $cache[$table] = false;
    }
  }

  return $cache[$table];
}

function normalizeMoney(float $amount): float
{
  return round($amount, 2);
}
